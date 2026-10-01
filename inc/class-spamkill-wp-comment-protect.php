<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * WordPress Native Comment Form Protection by SpamKill
 * 
 * @since 1.1.0
 */
class SpamKillWPCommentProtect
{

    /**
     * Shortcode name
     */
    private $shortcode = 'spamkill';

    /**
     * Protection enable
     */
    private $protect = true;

    public function __construct()
    {
        add_action('init', array($this, 'init'));
        add_filter('preprocess_comment', array($this, 'preprocess_comment'));
    }

    /**
     * Check receiving comment for validity
     */
    function preprocess_comment($comment_data)
    {
        /**
         * Check the settings for WP comment form protection
         */
        $options = get_option('spamkill_settings');
        $protect = isset($options['enable_comment_form_protection']);

        if ($protect && !is_user_logged_in()) {
            /**
             * Channels that bypass the comment form entirely. No human
             * commenter is on these paths, so the fail-open live-flag
             * logic below must NOT apply — these are rejected outright.
             */
            $comment_type = isset($comment_data['comment_type']) ? $comment_data['comment_type'] : '';
            if ('pingback' === $comment_type || 'trackback' === $comment_type) {
                SpamKillStats::record_blocked();
                wp_die('Invalid Request!');
            }

            if ((defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) || (defined('REST_REQUEST') && REST_REQUEST)) {
                SpamKillStats::record_blocked();
                wp_die('Invalid Request!');
            }

            /**
             * Fail open unless the comment form was actually served
             * proxied (flag maintained at render time by SpamKill) —
             * if the visitor got the native fallback form, a hard block
             * would reject legitimate comments.
             */
            if (get_option('spamkill_comment_protect_live') !== '1') {
                return $comment_data;
            }

            /**
             * NOTE: there is deliberately no licence-verdict bail-out here.
             * A rejected paid key no longer stops the comment form from being
             * proxied — it degrades to the free tier and keeps converting via
             * the domain key (see SpamKill::use_free_tier_behaviour), so the
             * live flag above is the only authority. Failing open on the
             * verdict would disarm enforcement on a protected form.
             */
            $referer = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '';

            /**
             * No Referer at all is not evidence of spam. Browsers omit the
             * header legitimately — Referrer-Policy: no-referrer, privacy
             * extensions, and any HTTPS->HTTP downgrade (which is exactly
             * what the proxy's return POST is on a plain-http site). Hard
             * blocking here rejected real commenters and counted them as
             * blocked spam. Send these to the moderation queue instead: the
             * comment is never lost and never auto-published.
             */
            if ($referer === '') {
                add_filter('pre_comment_approved', array($this, 'hold_for_moderation'), 99);
                return $comment_data;
            }

            if (!SpamKill::referer_is_proxy($referer)) {
                /**
                 * A direct POST to wp-comments-post.php that never went
                 * through the proxied form — the classic comment-bot path.
                 * Count it: this is a genuinely blocked spam attempt.
                 */
                SpamKillStats::record_blocked();
                wp_die('Invalid Request!');
            }
        }

        return $comment_data;
    }

    /**
     * Force a comment into the moderation queue.
     *
     * Only ever attached for the missing-Referer case above, and never
     * overrides a 'spam' verdict another plugin has already reached.
     */
    function hold_for_moderation($approved)
    {
        return ('spam' === $approved || 'trash' === $approved) ? $approved : 0;
    }

    function init()
    {
        if (defined('DOING_AJAX') && DOING_AJAX) return;

        /**
         * Check the settings for WP comment form protection
         */
        $options = get_option('spamkill_settings');
        $this->protect = isset($options['enable_comment_form_protection']);

        if ($this->protect) {
            /**
             * Comment spam that never touches the form. Anonymous REST/
             * XML-RPC comment creation is off in core by default but any
             * plugin can re-enable it via these filters — force it off so
             * nothing bypasses the proxied form. Pingbacks are open by
             * default on every install and are overwhelmingly spam;
             * stop serving the XML-RPC methods that accept them.
             */
            add_filter('rest_allow_anonymous_comments', '__return_false', PHP_INT_MAX);
            add_filter('xmlrpc_allow_anonymous_comments', '__return_false', PHP_INT_MAX);
            add_filter('xmlrpc_methods', array($this, 'remove_pingback_methods'));
        }

        /**
         * Attach before and after comment form.
         *
         * For all available actions and filters
         * @see wp-includes/comment-template.php
         */
        if ($this->protect && !is_user_logged_in()) {
            add_action('comment_form_before', array($this, 'comment_form_before'));
            add_action('comment_form_after', array($this, 'comment_form_after'));
        }
    }

    function remove_pingback_methods($methods)
    {
        unset($methods['pingback.ping'], $methods['pingback.extensions.getPingbacks']);
        return $methods;
    }

    function comment_form_before()
    {
        $emailfieldname = 'email';
        ob_start();
        echo '[' . esc_html($this->shortcode) . ' emailfieldname=' . esc_html($emailfieldname) . ' fname="wp-comment-form"]';
    }

    function comment_form_after()
    {
        echo '[/' . esc_html($this->shortcode) . ']';
        $comment_form = ob_get_clean();
        $comment_form = do_shortcode($comment_form);
        /**
         * The final escaping step, on the echo itself: form markup through
         * the wp_kses() allowlist, the response's scripts validated and
         * rebuilt (SpamKillFormEscaper::escape_output, as a function) —
         * not esc_html(), which would print the form as text.
         */
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- spamkill_escape_output() is the escaping function described above; it is registered in .phpcs.xml.dist, which Plugin Check does not load.
        echo spamkill_escape_output($comment_form);
    }
}
