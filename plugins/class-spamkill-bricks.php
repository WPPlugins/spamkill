<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

class SpamKillBricks
{
    function __construct()
    {
        add_filter('bricks/frontend/render_data', array($this, 'render_handler'), 10, 3);
    }

    function render_handler($content, $post, $area)
    {
        if ($area == 'content') {
            $content = $this->protect_forms($content);
        }

        return $content;
    }

    function protect_forms($content)
    {
        /**
         * Every form on the page, not just the first — a Bricks page with a
         * hero opt-in above a contact form would otherwise leave the second
         * one submitting natively.
         */
        $pattern = '/<form.*?<\/form>/s';
        if (!preg_match_all($pattern, $content, $matches)) {
            return $content;
        }

        $options = get_option('spamkill_settings');
        $bricks_protect = isset($options['enable_bricks_form_protection']) && $options['enable_bricks_form_protection'];

        foreach ($matches[0] as $form) {
            /**
             * Already proxied — skip this form but keep going, so one
             * protected form doesn't abort the rest of the page.
             */
            if (preg_match('/action=.*protect\.spamkill\.dev/', $form)) {
                continue;
            }

            /**
             * The native comment/review form, rendered here by the Post
             * Comments element. SpamKillWPCommentProtect owns it, and it
             * reaches this scan unconverted only for a logged-in user —
             * whose comment form core strips the email field from, which the
             * conversion API refuses with HTTP 432. Same gap Divi had; see
             * SpamKill::is_native_comment_form().
             */
            if (SpamKill::is_native_comment_form($form)) {
                continue;
            }

            /**
             * What goes back into the content area is escaped where it is
             * built (round 6): the converted form through the final
             * escaping step, and, with the toggle off, the native form
             * together with the admin hint under it. The content around
             * the form is the site's own; a visitor with the toggle off
             * gets the form exactly as Bricks rendered it.
             */
            if ($bricks_protect) {
                /**
                 * The any-form toggle is deliberately not consulted for
                 * Bricks: the Bricks toggle alone decides.
                 */
                $protected_form = SpamKillFormEscaper::escape_output($this->protect_form($form));
            } else if (current_user_can('manage_options')) {
                SpamKillRequestHandler::keep_gravity_inline_behaviour($form);
                $protected_form = SpamKillFormEscaper::escape_output($form . SpamKill::builder_not_protected_notice('Bricks'));
            } else {
                $protected_form = $form;
            }

            $content = str_replace($form, $protected_form, $content);
        }

        return $content;
    }

    function protect_form($form)
    {
        $start =  '[spamkill shortcode="bricks" emailfieldname="" ]';
        $end = '[/spamkill]';
        $content = $start . $form . $end;
        $protected_form = do_shortcode($content);
        return $protected_form;
    }
}
