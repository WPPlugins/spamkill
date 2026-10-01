<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;
class SpamKillAPI{

    private $debug_result = '';

    function __construct(){
        add_action('init', array($this, 'init'));
    }

    function init(){
        /**
         * Handle troubleshooting request
         */
        add_action( 'wp_ajax_spamkill_troubleshoot', array($this, 'troubleshoot') );
    }

    /**
     * Run troubleshooting button results
     */
    function troubleshoot(){
        /**
         * Security Checks
         */
        $result = check_ajax_referer('spamkill_troubleshoot', 'spamkill_secure_id');
        if(!$result || !current_user_can('manage_options')) die('Invalid Request');

        add_action( "http_api_debug", array($this, "http_api_debug_event_handler") , 10, 5);

        $this->do_troubleshooting_requests();
        echo wp_kses_post($this->debug_result);
        exit();
    }

    /**
     * Diagnostic dump of a live API round trip, shown in the Troubleshooting
     * tab. Every part is escaped as it is collected — the response body is
     * whatever the remote returned, so it must never reach the page as
     * markup. The var_export() calls are the point of the feature, not
     * leftover debug code: this runs only for a manage_options user who
     * clicked "Run Troubleshooting", behind a nonce.
     */
    function http_api_debug_event_handler($response, $context, $class, $parsed_args, $url){
        // phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- deliberate: this is a user-invoked support diagnostic, not debug output.
        $this->debug_result .= 'Request URL: ' . esc_html(var_export($url, true)) . PHP_EOL;
        $this->debug_result .= 'Parsed Args: ' . esc_html(var_export($parsed_args, true)) . PHP_EOL;
        $this->debug_result .= 'Request Response: ' . esc_html(var_export($response, true)) . PHP_EOL;
        // phpcs:enable WordPress.PHP.DevelopmentFunctions.error_log_var_export
    }

    /**
     * Shared transport for every SpamKill service call — one place for the
     * timeout and content type so the call sites can't drift.
     *
     * No 'sslcertificates' override: WP_Http already defaults it to core's
     * own bundle (ABSPATH . WPINC . '/certificates/ca-bundle.crt') and passes
     * it explicitly, so hosts with a missing or broken system CA store are
     * already covered. Core's bundle also tracks root rotations, which a
     * bundled snapshot cannot.
     */
    static function remote_post_args($body){
        return array(
            'body' => $body,
            'timeout' => 10,
            'headers' => array(
                'Content-Type' => 'application/x-www-form-urlencoded'
            ),
            'sslverify' => true,
        );
    }

    /**
     * Request args for verifying a license key.
     */
    static function license_verify_args($api_key){
        return self::remote_post_args(array(
            'fkey' => $api_key
        ));
    }

    /**
     * Request args for the connectivity probe: a minimal hard-coded test
     * form sent through the normal conversion endpoint.
     */
    static function connectivity_probe_args($api_key){
        return self::remote_post_args(array(
            'fname' => '',
            'fdata' => '<form method="post" action="?"><label for="email">Email</label><input type="text" name="email" id="email"></form>',
            'fkey' => $api_key,
            'fextra' => '',
            'femailfieldname' => 'email',
            'pluginversion' => SPAMKILL_VERSION,
        ));
    }

    function do_troubleshooting_requests(){
        $api_key = 'troubleshooting';

        /**
         * API Key Verify
         */
        $remote = wp_remote_post(SPAMKILL_VERIFY_URL, self::license_verify_args($api_key));

        /**
         * WP API Call
         */
        $remote = wp_remote_post(SPAMKILL_API_WPAPI_URL, self::connectivity_probe_args($api_key));
    }
}