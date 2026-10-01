<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * Various Form Plugin Blocks Protection by SpamKill
 * 
 * @since 1.1.1
 */
class SpamKillCheckboxProtection
{
    function __construct()
    {
        if (defined('DOING_AJAX') && DOING_AJAX) return;

        add_filter('pre_render_block', array($this, 'pre_render'), 10, 3);
        add_filter('render_block', array($this, 'render'), 10, 3);
    }

    /**
     * Supported form-builder block name => [ protection setting key,
     * display name ]. Shared by the render() not-protected hint.
     */
    private static function block_map()
    {
        return [
            'gravityforms/form'                    => ['enable_gravity_form_protection', 'Gravity'],
            'fluentfom/guten-block'                => ['enable_fluent_form_protection', 'Fluent'],
            'everest-forms/form-selector'          => ['enable_everest_form_protection', 'Everest'],
            'forminator/forms'                     => ['enable_forminator_form_protection', 'Forminator'],
            'formidable/simple-form'               => ['enable_formidable_form_protection', 'Formidable'],
            'mailerlite/form-block'                => ['enable_mailerlite_form_protection', 'Mailerlite'],
            'wpforms/form-selector'                => ['enable_wpforms_form_protection', 'WPForms'],
            'contact-form-7/contact-form-selector' => ['enable_cf7_form_protection', 'Contact Form 7'],
            'thrive/leads-block'                   => ['enable_thrive_form_protection', 'Thrive'],
        ];
    }

    /**
     * Handle block notice
     */
    function render($block_content, $block, $instance)
    {
        /**
         * Don't display notice on admin screens
         */
        if (is_admin() || (defined('REST_REQUEST') && REST_REQUEST)) return $block_content;

        /**
         * Read the saved toggles. Without this every isset($options[...])
         * below evaluated an undefined variable (always false), so the
         * "This form is NOT protected" notice was appended to logged-in
         * views even when protection was enabled and the block had already
         * been converted by pre_render().
         */
        $options = get_option('spamkill_settings');

        /**
         * block name => [ protection setting, display name ]. Appends the
         * shared not-protected hint when the builder is off and an admin is
         * viewing (blocks whose protection is on are converted by
         * pre_render() and never reach here as raw markup).
         */
        $builders = self::block_map();
        $block_name = isset($block['blockName']) ? $block['blockName'] : '';

        if (isset($builders[$block_name])) {
            list($setting, $name) = $builders[$block_name];
            if (!isset($options[$setting]) && current_user_can('manage_options')) {
                /**
                 * The block's native render and the hint under it leave as
                 * one escaped fragment (round 6); a Gravity render keeps
                 * its inline-handler fallback like any native serve.
                 */
                SpamKillRequestHandler::keep_gravity_inline_behaviour($block_content);
                return SpamKillFormEscaper::escape_output($block_content . SpamKill::builder_not_protected_notice($name));
            }
        }

        return $block_content;
    }

    /**
     * Every replacement returned below is the [spamkill] shortcode's output
     * and leaves through SpamKillFormEscaper::escape_output() on the same
     * line it is returned — the final escaping step, visible at the
     * callback (wordpress.org review round 6).
     */
    function pre_render($pre_render, $parsed_block, $parent_block)
    {
        if (is_admin() || defined('REST_REQUEST') && REST_REQUEST) return;

        /**
         * A block saved before its form was picked has no id attribute, and
         * pre_render_block fires before core applies block-type defaults — so
         * every attribute read has to be guarded. When the id is missing there
         * is no form to protect: fall through to the normal render instead of
         * warning and building a shortcode with an empty id.
         */
        $block_name = isset($parsed_block['blockName']) ? $parsed_block['blockName'] : '';
        $attrs = isset($parsed_block['attrs']) && is_array($parsed_block['attrs']) ? $parsed_block['attrs'] : array();

        $options = get_option('spamkill_settings');

        $gravity_protect = isset($options['enable_gravity_form_protection']);
        if ($gravity_protect && $block_name === 'gravityforms/form' && isset($attrs['formId'])) {
            $id = $attrs['formId'];
            $content = '[spamkill][gravityform id="' . $id . '" title="" description="false" ajax="false"][/spamkill]';
            return SpamKillFormEscaper::escape_output(do_shortcode($content));
        }

        $fluent_protect = isset($options['enable_fluent_form_protection']);
        if ($fluent_protect && $block_name === 'fluentfom/guten-block' && isset($attrs['formId'])) {
            $id = $attrs['formId'];
            $content = '[spamkill][fluentform id="' . $id . '"][/spamkill]';
            return SpamKillFormEscaper::escape_output(do_shortcode($content));
        }

        $everest_protect = isset($options['enable_everest_form_protection']);
        if ($everest_protect && $block_name === 'everest-forms/form-selector' && isset($attrs['formId'])) {
            $id = $attrs['formId'];
            $content = '[spamkill][everest_form id="' . $id . '"][/spamkill]';
            return SpamKillFormEscaper::escape_output(do_shortcode($content));
        }

        $forminator_protect = isset($options['enable_forminator_form_protection']);
        if ($forminator_protect && $block_name === 'forminator/forms' && isset($attrs['module_id'])) {
            $id = $attrs['module_id'];
            $content = '[spamkill][forminator_form id="' . $id . '"][/spamkill]';
            return SpamKillFormEscaper::escape_output(do_shortcode($content));
        }

        $formidable_protect = isset($options['enable_formidable_form_protection']);
        if ($formidable_protect && $block_name === 'formidable/simple-form' && isset($attrs['formId'])) {
            $id = $attrs['formId'];
            $content = '[spamkill][formidable id=' . $id . '][/spamkill]';
            return SpamKillFormEscaper::escape_output(do_shortcode($content));
        }

        $mailerlite_protect = isset($options['enable_mailerlite_form_protection']);
        if ($mailerlite_protect && $block_name === 'mailerlite/form-block' && isset($attrs['form_id'])) {
            $id = $attrs['form_id'];
            $content = '[spamkill][mailerlite_form form_id=' . $id . '][/spamkill]';
            return SpamKillFormEscaper::escape_output(do_shortcode($content));
        }

        $wpforms_protect = isset($options['enable_wpforms_form_protection']);
        if ($wpforms_protect && $block_name === 'wpforms/form-selector' && isset($attrs['formId'])) {
            $id = $attrs['formId'];
            $content = '[spamkill][wpforms id="' . $id . '" title="false"][/spamkill]';
            return SpamKillFormEscaper::escape_output(do_shortcode($content));
        }

        $cf7_protect = isset($options['enable_cf7_form_protection']);
        if ($cf7_protect && $block_name === 'contact-form-7/contact-form-selector' && isset($attrs['id'])) {
            $id = $attrs['id'];
            $content = '[spamkill][contact-form-7 id="' . $id . '" title="false"][/spamkill]';
            return SpamKillFormEscaper::escape_output(do_shortcode($content));
        }

        $thrive_protect = isset($options['enable_thrive_form_protection']);
        if ($thrive_protect && $block_name === 'thrive/leads-block' && isset($attrs['selectedBlock'])) {
            $id = $attrs['selectedBlock'];

            /**
             * Thrive's own render callback (TVE_Leads_Blocks::render_block)
             * hides the block from any visitor carrying the
             * tl_conversion_<id> cookie. Expanding the shortcode here would
             * skip that callback and hand a converted visitor the opt-in
             * again, so defer to Thrive whenever its gate would close —
             * falling through also lets it show an "already subscribed"
             * state where one is defined.
             */
            if (function_exists('tve_leads_check_conversion_cookie') && tve_leads_check_conversion_cookie($id)) {
                return $pre_render;
            }
            $content = '[spamkill][thrive_leads id=\'' . $id . '\'][/spamkill]';
            return SpamKillFormEscaper::escape_output(do_shortcode($content));
        }

        return $pre_render;
    }
}
