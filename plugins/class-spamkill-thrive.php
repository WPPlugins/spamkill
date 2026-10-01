<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * Thrive Form Protection by SpamKill
 * 
 * @since 1.1.1
 */
class SpamKillThrive
{
    private $shortcode_lightbox;

    /** Whether the Integrations tab has Thrive protection switched on. */
    private $protect_enabled = false;

    function __construct()
    {
        /**
         * Check the settings for Thrive form protection
         */
        $options = get_option('spamkill_settings');
        $this->protect_enabled = isset($options['enable_thrive_form_protection']);

        if (defined('DOING_AJAX') && DOING_AJAX) {
            /**
             * The AJAX lightbox is a conversion-only route: the response is
             * re-inserted via innerHTML and revived by the hydrator, both of
             * which only exist once there is converted markup. With protection
             * off there is nothing to hydrate, so the filter stays unhooked and
             * Thrive's own response passes through untouched.
             */
            if ($this->protect_enabled) {
                add_filter('tve_dash_frontend_ajax_response', array($this, 'frontend_ajax'));
            }
            return;
        }

        /**
         * The render routes stay hooked whether or not protection is on. The
         * toggle decides what the callback *does*, not whether it runs —
         * with the toggle off these are the only code left on a Thrive form's
         * path, and so the only place the admin "not protected" hint can come
         * from. Returning early here instead is what made TESTING.md TL-2
         * fail: no hooks, no notice, and a Thrive Leads form rendered silently
         * while the same builder placed as a Gutenberg block was annotated by
         * SpamKillCheckboxProtection. Divi and Elementor have this shape too.
         */
        add_action('wp_print_footer_scripts', array($this, 'protect'));
        add_action('wp_head', array($this, 'protect_lead_forms_lightbox'));
        add_filter('tve_leads_variation_append_states', array($this, 'append_state_html'), 100, 2);

        add_filter('tcb_editor_get_editor_content', array($this, 'editor_content'), 11, 3);
        add_filter('tcb_clean_frontend_content', array($this, 'frontend_content'), 10, 1);

        if (!$this->protect_enabled) return;

        /**
         * Conversion-only wiring below. These scripts exist to drive converted
         * markup, so a disabled integration must not add them to every page.
         */
        add_action('wp_enqueue_scripts', array($this, 'enqueue_and_localize_script'));
        add_action('wp_print_footer_scripts', array($this, 'print_script_tag'));
    }

    /**
     * Append the admin-only "this form could be protected" hint.
     *
     * Returns the form untouched for anyone who would not be shown the hint,
     * so a visitor's page is identical to the plain unprotected render.
     *
     * Nothing to annotate means nothing to say: appending to empty content
     * does not add a hint under a form, it puts the hint *where the form was
     * going to go*. The callbacks below write their result back into Thrive's
     * globals, and wp_head runs before Thrive has filled form_output in, so
     * without this an admin got a notice and no form while logged-out
     * visitors saw the form fine — the write-back is a no-op for anyone the
     * hint is not shown to, so only admins lost it.
     */
    private function not_protected($form)
    {
        if (!is_string($form) || trim($form) === '') return $form;

        /**
         * A manual [spamkill] wrap ignores the toggle and renders its inner
         * [thrive_leads] with SpamKill::$converting raised. Stamping the hint
         * here would bake "NOT protected" into markup that is in the middle
         * of being protected — it got converted, cached, and shown alongside
         * the wrap's own green "protected" notice. Same guard the
         * classic-shortcode surface uses (SpamKillShortcodeProtection).
         */
        if (SpamKill::is_converting()) return $form;

        if (!current_user_can('manage_options')) return $form;

        // The native form and the hint under it leave as one escaped fragment (round 6).
        SpamKillRequestHandler::keep_gravity_inline_behaviour($form);
        return SpamKillFormEscaper::escape_output($form . SpamKill::builder_not_protected_notice('Thrive'));
    }

    /**
     * Enquque JS hydrator script
     * 
     * reason: innerHTML inserted scripts do not fire/execute
     * need a custom hydrator function to make them work
     */
    function enqueue_and_localize_script()
    {
        $handle = 'spamclean-thrive-js-hydrator-handler';
        $uri = SPAMKILL_URI . 'js/spamclean-thrive-js-hydrator.js';
        $front_handler = SPAMKILL_URI . 'js/thrive_all-frontend-handler.js';
        $json_id = 'spamkill_thrive_all';

        wp_enqueue_script(
            $handle,
            $uri,
            array('jquery'),
            SPAMKILL_VERSION,
            true
        );

        $data = [
            'hydrator_version' => 1.0,
            'front_handler' => $front_handler,
            'status' => 'before_submit',
        ];

        wp_localize_script($handle, $json_id, $data);
    }

    /**
     * Protect frontend AJAX requested forms
     */
    function frontend_ajax($response)
    {
        if (isset($response['tl_lazy_load']['html']['lightbox'])) {
            $html = $response['tl_lazy_load']['html']['lightbox'];

            $id = 'lightbox';
            $start =  '[spamkill shortcode="thrive_all" id="' . $id . '"]';
            $end = '[/spamkill]';
            $content = $start . $html . $end;
            $protected_form = do_shortcode($content);

            global $spamkill;

            $content = $spamkill->spamkill_shortcode([
                'emailfieldname' => '',
                'shortcode' => 'thrive_all',
            ], $protected_form);

            /**
             * The wrapper is the Thrive hydrator's arming marker
             * (js/spamclean-thrive-js-hydrator.js): it watches for this id
             * to enter the document, loads the SpamKill front handler by
             * URL and re-fires the page-load events Thrive's scripts bind
             * on. Its own id, distinct from the generic AJAX path's, so
             * each hydrator answers only its own delivery. The pixel that
             * used to sit here — an inline event handler on a data: URI
             * image — is gone; the converted fragment is already escaped
             * by the pipeline, and this wrapper carries nothing else.
             */
            /**
             * The proxy's return address. A page that lazy-loads its
             * lightbox (Thrive's ajax_load option) converts nothing at
             * render time, so SpamKill::spamkill_scripts() never prints
             * the platform script there: no sodium, no client script, and
             * no listener to fill the form's spamkill_formurl field. The
             * proxy then has no page to bounce the submission back to,
             * falls back to the site root, and the replay runs on a page
             * that has no Thrive form at all — polling for one forever,
             * lead lost. The same blob Divi appends to its footer-rendered
             * forms rides along inside the wrapper instead: Thrive inserts
             * the slice with jQuery, which runs the inline listener and
             * loads the two src scripts, and the hydrator's synthetic
             * DOMContentLoaded fires the listener. Validated on the way
             * out like every other emission of this option.
             *
             * Only when a conversion actually happened: a slice served
             * unprotected (fail-open) has no field to fill.
             */
            $scripts = '';
            if (strpos($content, 'spamkill_formurl') !== false) {
                $scripts = SpamKill::validate_platform_script(get_option($spamkill->script_option));
            }

            // The converted slice leaves through the final escaping step here; the blob is validated above.
            $protected = '<div id="spamkill-thrive-ajax-protection" >' . SpamKillFormEscaper::escape_output($content) . $scripts . '</div>';

            $response['tl_lazy_load']['html']['lightbox'] = $protected;
            return $response;
        } else {
            return $response;
        }
    }

    function editor_content($current_content, $post_id, $variation)
    {
        $this->shortcode_lightbox = [
            'post_id' => $post_id,
            'variation' => $variation
        ];
        return $current_content;
    }

    function frontend_content($form)
    {
        if ($this->shortcode_lightbox && isset($this->shortcode_lightbox['post_id'])) {
            if (!$this->protect_enabled) return $this->not_protected($form);

            $id = $this->shortcode_lightbox['post_id'];
            $start =  '[spamkill shortcode="thrive_all" id="' . $id . '"]';
            $end = '[/spamkill]';
            $content = $start . $form . $end;
            return SpamKillFormEscaper::escape_output(do_shortcode($content));
        } else {
            return $form;
        }
    }

    function print_script_tag()
    {
        if (!isset($GLOBALS['tve_leads_two_step'])) return;

        SpamKillRequestHandler::print_dynamic_handler_script('spamkill_thrive_all', array(
            'status' => 'before_submit',
        ), 'thrive_all-frontend-handler.js');
    }

    function protect_lead_forms_lightbox()
    {
        global $tve_lead_forms;
        if (!is_array($tve_lead_forms)) return false;

        foreach ($tve_lead_forms as $type => $form) {
            $this->protect_lead_form($type, $form);
        }
    }

    function protect_lead_form($type, $form)
    {
        if (!$this->protect_enabled) {
            /**
             * Nothing rendered yet — this runs on wp_head, which for a lead
             * form Thrive has only registered so far is before form_output
             * exists. Leave the slot alone rather than writing a hint into it;
             * not_protected() would decline anyway, but not touching the
             * global at all is the guarantee worth having here.
             */
            if (empty($form['form_output'])) return;

            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Thrive Leads' own global; see below.
            $GLOBALS['tve_lead_forms'][$type]['form_output'] = $this->not_protected($form['form_output']);
            return;
        }

        $id = $GLOBALS['tve_lead_group']->form_types[1]->ID;

        $start =  '[spamkill shortcode="thrive_all" id="' . $id . '"]';
        $end = '[/spamkill]';
        $content = $start . $form['form_output'] . $end;
        $content = SpamKillFormEscaper::escape_output(do_shortcode($content));
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Thrive Leads' own global; writing the protected markup back into it is how the integration works.
        $GLOBALS['tve_lead_forms'][$type]['form_output'] = $content;
    }

    function protect()
    {
        if (!isset($GLOBALS['tve_leads_two_step'])) return;

        $thrive = $GLOBALS['tve_leads_two_step'];
        foreach ($thrive as $id => $form) {
            $content = $form['form_output'];

            if ($content == "") continue;

            if (!$this->protect_enabled) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Thrive Leads' own global; see above.
                $GLOBALS['tve_leads_two_step'][$id]['form_output'] = $this->not_protected($content);
                continue;
            }

            $start =  '[spamkill shortcode="thrive_all" id="' . $id . '"]';
            $end = '[/spamkill]';
            $content = $start . $content . $end;
            $content = SpamKillFormEscaper::escape_output(do_shortcode($content));
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Thrive Leads' own global; see above.
            $GLOBALS['tve_leads_two_step'][$id]['form_output'] = $content;
        }
        return true;
    }

    function append_state_html($current_html, $variation)
    {
        if (is_array($this->shortcode_lightbox)) return $current_html; // already processed

        if ($current_html == "") return $current_html; // handle thrive_leads_two_step

        /**
         * One hint per variation rather than per matched state: the states
         * below are alternate renders of the same lead form and only one is
         * ever visible, so a hint inside each would read as several
         * unprotected forms where the admin sees one.
         */
        if (!$this->protect_enabled) return $this->not_protected($current_html);

        $forms = $current_html;
        preg_match_all('/<div[^<]*?data-state="(\d+)".*?<form/s', $forms, $matches);

        /**
         * send only one form when there are multiple forms for protection
         */
        if (sizeof($matches) === 2 && sizeof($matches[1]) >= 2) {
            foreach ($matches[1] as $form_id) {
                $pattern = '/(<div[^<]*?data-state="' . $form_id . '".*?)(<form.*?<\/form>)/s';
                if (!preg_match($pattern, $forms, $matches_forms)) continue;
                $current_form = $matches_forms[2];

                $protected_form =  $this->append_state_html_protect($current_form, $variation);
                $protected_form = preg_replace('/<\/form>/', '<input type="hidden" name="plugin_identifier" value="thrive_all" ></form>', $protected_form, 1);

                /**
                 * Swap the matched form for the protected one by literal
                 * string replacement. Interpolating the form HTML into a
                 * preg_replace replacement expanded any '$1'-style sequence
                 * in it as a backreference — Thrive lead copy ("Save $50")
                 * and minified inline JS both hit this and came out mangled.
                 * The state wrappers around it are Thrive's own markup; the
                 * form we put in goes through the final escaping step here.
                 */
                $forms = str_replace($current_form, SpamKillFormEscaper::escape_output($protected_form), $forms);
            }
            return $forms;
        } else {
            return SpamKillFormEscaper::escape_output($this->append_state_html_protect($current_html, $variation));
        }
    }

    function append_state_html_protect($current_html, $variation)
    {
        $id = $variation['post_parent'];
        $start =  '[spamkill shortcode="thrive_all" id="' . $id . '"]';
        $end = '[/spamkill]';
        $content = $start . $current_html . $end;
        $current_html = do_shortcode($content);
        return $current_html;
    }
}
