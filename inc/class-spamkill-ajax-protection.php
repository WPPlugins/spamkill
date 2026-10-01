<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * Protect forms retrieved via AJAX calls
 * 
 * @since 2.1.1
 */
class SpamKillAjaxProtection
{
    private $action_emails = [];

    function __construct()
    {
        $options = get_option('spamkill_settings');
        if (isset($options['enable_ajax_protection']) && $options['enable_ajax_protection']) {
            /**
             * Enquque JS hydrator script
             * 
             * reason: innerHTML inserted scripts do not fire/execute
             * need a custom hydrator function to make them work
             */
            add_action('wp_enqueue_scripts', array($this, 'enqueue_and_localize_script'));

            /**
             * Only run on AJAX requests
             */
            if (!defined('DOING_AJAX') || !DOING_AJAX) return;

            /**
             * Get this action array from the admin
             */
            $actions = isset($options['ajax_action_details']) ? $options['ajax_action_details'] : '';
            $actions = explode(',', $actions);
            $action_array = [];
            foreach ($actions as $action) {
                $this_action = explode('|', $action);
                $action_array[] = trim($this_action[0]);
                $this->action_emails[trim($this_action[0])] = trim($this_action[1] ?? '');
            }


            /**
             * respond only to relevant actions
             */
            $action = self::posted_action();
            if ($action !== '' && in_array($action, $action_array)) {
                add_filter('admin_init', array($this, 'inspector'));
            }
        }
    }

    /**
     * Enquque JS hydrator script
     * 
     * reason: innerHTML inserted scripts do not fire/execute
     * need a custom hydrator function to make them work
     */
    function enqueue_and_localize_script()
    {
        $handle = 'spamclean-js-hydrator-handler';
        $uri = SPAMKILL_URI . 'js/spamclean-js-hydrator.js';
        $json_id = 'spamkill_js_hydrator';

        wp_enqueue_script(
            $handle,
            $uri,
            array('jquery'),
            SPAMKILL_VERSION,
            true
        );

        $data = [
            'hydrator_version' => 1.0,
        ];

        wp_localize_script($handle, $json_id, $data);
    }

    /**
     * The admin-ajax action being dispatched.
     *
     * Read-only routing: this only decides whether SpamKill should buffer
     * the response of an action the site's own AJAX handler is about to run,
     * so there is no nonce of ours to check here — the handler that owns the
     * action verifies its own.
     */
    private static function posted_action()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; see docblock.
        if (!isset($_POST['action'])) return '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; see docblock.
        return sanitize_text_field(wp_unslash($_POST['action']));
    }

    /**
     * Get the hook from action
     */
    function get_hook($action)
    {
        if (is_user_logged_in()) {
            $hook = 'wp_ajax_' . $action;
        } else {
            $hook = 'wp_ajax_nopriv_' . $action;
        }
        return $hook;
    }
    /**
     * Inspect the AJAX call for possible transformation
     */
    function inspector()
    {
        $action = self::posted_action();
        if ($action === '') return;

        /**
         * Buffer on the hook WordPress actually fires for this AJAX action
         * (wp_ajax_{action} / wp_ajax_nopriv_{action}). The old code added
         * the callback on the bare action name, which nothing dispatches, so
         * ob_start() never ran and die_handle()'s ob_get_clean() operated on
         * a buffer that was never opened — the whole feature silently did
         * nothing unless PHP's output_buffering happened to be on.
         */
        $hook = $this->get_hook($action);

        add_action($hook, array($this, 'start'), 1);
        add_filter('wp_die_ajax_handler', array($this, 'die_handle'), 100);
    }

    /**
     * Start collecting the output
     */
    function start()
    {
        global $wp_filter;
        ob_start();
    }

    function die_handle($html)
    {
        $action = self::posted_action();
        $emailfieldname = isset($this->action_emails[$action]) ? $this->action_emails[$action] : '';
        $content = ob_get_clean();

        $content = $this->protect_forms($content, $emailfieldname);

        /**
         * The wrapper is the hydrator's arming marker: js/spamclean-js-hydrator.js
         * watches for this id to enter the document and then re-creates the
         * script elements inside it, because markup a page inserts with
         * innerHTML never executes its scripts. It replaced the pixel that
         * used to ride in this output — an inline event handler on a data:
         * URI image, which an escaped response cannot carry.
         */
        echo '<div id="spamkill-ajax-protection" >';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the form plugin's own AJAX response, byte-identical except where each <form> element was replaced by its converted counterpart, and each of those goes through SpamKillFormEscaper::escape_output() at its substitution line in protect_forms().
        echo $content;
        echo '</div>';

        return $html;
    }

    /**
     * Convert each <form> element in the buffered response, in place.
     *
     * Forms are our turf; the rest of the response is not. The buffer is
     * whatever the site's own form plugin emitted for this AJAX action —
     * its modal chrome, its scripts, its styles — and none of that is ours
     * to judge or rewrite. So only the <form>…</form> segments go through
     * the conversion (and, inside it, the fragment escape); each converted
     * form is substituted back at the position its original occupied, and
     * every other byte of the response passes through untouched.
     *
     * Fail open, by construction: a response with no form, a form already
     * posting to the proxy, or a conversion that fails leaves the response
     * as the plugin produced it — unprotected, with the admin notice —
     * rather than altered. Breaking a plugin's own form or modal is the
     * one outcome this path must never produce. (Since round 6 the
     * shortcode escapes even the form it hands back on failure, so that
     * form comes back kses-normalised — inline event handlers gone — and
     * is substituted like any other; the chrome is still untouched.)
     */
    function protect_forms($content, $emailfieldname)
    {
        global $spamkill;

        preg_match_all('/<form\b.*?<\/form>/is', $content, $forms);
        if (empty($forms[0])) return $content;

        foreach (array_unique($forms[0]) as $form) {
            if (preg_match('/action=["\']?https:\/\/protect\.spamkill/i', $form)) continue; // already protected

            $protected = $spamkill->spamkill_shortcode([
                'emailfieldname' => $emailfieldname,
                'fname' => 'ajax_form',
            ], $form);

            /**
             * str_replace, not preg_replace: converted markup can contain
             * $n / \n sequences a replacement pattern would mangle. What
             * goes in goes through the final escaping step on this line.
             */
            $content = str_replace($form, SpamKillFormEscaper::escape_output($protected), $content);
        }

        return $content;
    }
}
