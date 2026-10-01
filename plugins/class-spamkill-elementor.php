<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * Protect Elementor Forms
 */
class SpamKillElementor
{
    function __construct()
    {
        add_action('elementor/widget/render_content', array($this, 'protect_form'), 10, 2);
    }

    /**
     * Form builders that ship a *native* Elementor widget, keyed by
     * $widget->get_name() (the part before the dot in data-widget_type).
     *
     * These are distinct from the legacy WordPress widgets handled by
     * get_protected_widget_content() below, which are wrapped in
     * Elementor\Widget_WordPress and matched off their wp-widget-* ids. A
     * native widget's class is the builder's own, so it never reaches that
     * branch — before this map those forms rendered raw, with no conversion
     * and no not-protected notice.
     *
     * `id_keys` is a candidate list rather than a single key because the
     * control name is the builder's choice and differs between them; the
     * first numeric match wins. When none matches we fall back to the admin
     * notice rather than rendering silently, so a builder that renames its
     * control surfaces as "unprotected" instead of quietly doing nothing.
     */
    private static function native_form_widgets()
    {
        return array(
            'wpforms' => array(
                'setting'   => 'enable_wpforms_form_protection',
                'label'     => 'WPForms',
                'id_keys'   => array('form_id', 'form', 'wpforms_form'),
                'shortcode' => '[wpforms id="%d" title="false"]',
            ),
            'formidable' => array(
                'setting'   => 'enable_formidable_form_protection',
                'label'     => 'Formidable',
                'id_keys'   => array('form_id', 'form', 'formidable_form'),
                'shortcode' => '[formidable id=%d]',
            ),
        );
    }

    /**
     * Whether this request is Elementor editing rather than a visitor
     * viewing the page.
     *
     * Elementor edits through *front-end* requests, so `is_admin()` is false
     * inside the preview iframe and every conversion branch below would
     * otherwise fire while someone is building the page: an API call per
     * preview render, protect.spamkill.dev markup in the editor canvas, and
     * the risk of that markup being saved back into the stored content.
     * TESTING.md ED-1 exists to catch exactly this.
     *
     * Checks the cheap request markers before touching Elementor's classes,
     * and probes those defensively — this runs on a hook Elementor owns, but
     * its internals are not a stable API. Ordinary admin and REST contexts
     * are folded in so callers need no separate check.
     */
    private static function is_editor_request()
    {
        if (is_admin()) return true;
        if (defined('REST_REQUEST') && REST_REQUEST) return true;

        // Editor preview iframe.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence-only check on Elementor's own editor marker, used to skip conversion in the editor; nothing is written.
        if (isset($_GET['elementor-preview'])) return true;

        // Editor AJAX renders (elementor_ajax, elementor_render_widget, …).
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- as above; Elementor verifies its own AJAX nonces.
        if (
            isset($_REQUEST['action'])
            && is_string($_REQUEST['action'])
            && strpos(sanitize_text_field(wp_unslash($_REQUEST['action'])), 'elementor') === 0
        ) {
            return true;
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if (class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance)) {
            $plugin = \Elementor\Plugin::$instance;

            if (
                isset($plugin->editor)
                && method_exists($plugin->editor, 'is_edit_mode')
                && $plugin->editor->is_edit_mode()
            ) {
                return true;
            }

            if (
                isset($plugin->preview)
                && method_exists($plugin->preview, 'is_preview_mode')
                && $plugin->preview->is_preview_mode()
            ) {
                return true;
            }
        }

        return false;
    }

    function protect_form($widget_content, $widget)
    {
        /**
         * One gate for every branch below, including the not-protected
         * notices — the editor canvas should show the form as authored, not
         * a converted copy and not an admin hint.
         */
        if (self::is_editor_request()) return $widget_content;

        $native = self::native_form_widgets();
        $widget_name = $widget->get_name();
        if (isset($native[$widget_name])) {
            return $this->protect_native_widget($widget_content, $widget, $native[$widget_name]);
        }

        $options = get_option('spamkill_settings');
        $elementor_protect = isset($options['enable_elementor_form_protection']);
        /**
         * Round 6: everything this callback builds goes through
         * SpamKillFormEscaper::escape_output() on the line it is built — a
         * converted widget, and, with the toggle off, the widget's native
         * render together with the hint the admin gets under it. A widget
         * this callback does not act on is returned as Elementor produced
         * it.
         */
        if ('form' === $widget->get_name()) {
            if ($elementor_protect) {
                $widget_content = '[spamkill emailfieldname="" fname="elementor"]' . $widget_content . '[/spamkill]';
                $widget_content = SpamKillFormEscaper::escape_output(do_shortcode($widget_content));

                global $spamkill_request_handler;
                $spamkill_request_handler->send_frontend_script('elementor');
            } else if (current_user_can('manage_options') && !is_admin()) {
                /**
                 * Capability first: the detector is expensive and the notice
                 * is admin-only, so visitors never pay for either.
                 */
                $elementor = SpamKillOtherPlugins::instance()->plugin_info('elementor_form');
                if ($elementor['activated']) {
                    $widget_content = SpamKillFormEscaper::escape_output($widget_content . SpamKill::builder_not_protected_notice('Elementor'));
                }
            }
        } else if ('html' === $widget->get_name()) {

            $pattern = '/<form.*?<\/form>/s';
            $formFound = preg_match($pattern, $widget_content, $matches);

            if (!$formFound) { // only handle forms in elementor html widget
                return $widget_content;
            }

            if ($elementor_protect) {
                $widget_content = '[spamkill emailfieldname=""]' . $widget_content . '[/spamkill]';
                $widget_content = SpamKillFormEscaper::escape_output(do_shortcode($widget_content));

                global $spamkill_request_handler;
                $spamkill_request_handler->send_frontend_script('elementor');
            } else if (current_user_can('manage_options') && !is_admin()) {
                $elementor = SpamKillOtherPlugins::instance()->plugin_info('elementor_form');
                if ($elementor['activated']) {
                    $widget_content = SpamKillFormEscaper::escape_output($widget_content . SpamKill::builder_not_protected_notice('Elementor'));
                }
            }
        }

        if ("Elementor\Widget_WordPress" == get_class($widget) || "EVF_Widget" == get_class($widget)) {
            $default_widget_args = [
                'widget_id' => $widget->get_name(),
                'before_widget' => '',
                'after_widget' => '',
                'before_title' => '<h5>',
                'after_title' => '</h5>',
            ];

            /**
             * WordPress widget args.
             *
             * Filters the WordPress widget arguments when they are rendered in Elementor panel.
             *
             * @since 1.0.0
             *
             * @param array            $default_widget_args Default widget arguments.
             * @param Widget_WordPress $this                The WordPress widget.
             */
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Elementor's own filter, re-fired here because this method stands in for Elementor's Widget_WordPress::render(); renaming it would silently drop third-party callbacks.
            $default_widget_args = apply_filters('elementor/widgets/wordpress/widget_args', $default_widget_args, $this);

            /**
             * The gallery-widget branch here added a wp_get_attachment_link
             * filter pointing at $this->add_lightbox_data_to_image_link — a
             * method that does not exist on this class (leftover from
             * Elementor Pro's own Widget_WordPress code), which fataled the
             * first time a media-gallery WP widget rendered through Elementor.
             * SpamKill only protects form widgets here (get_protected_widget_content
             * returns null for galleries), so the lightbox handling was dead
             * weight; removed.
             */
            $settings = $widget->get_settings('wp');
            $new_widget_content = $this->get_protected_widget_content($default_widget_args, $settings, $widget);

            if ($new_widget_content) $widget_content = $new_widget_content;
        }

        return $widget_content;
    }

    /**
     * Convert (or annotate) a builder's native Elementor widget.
     *
     * Rebuilds the builder shortcode rather than wrapping the widget's
     * rendered HTML: the conversion API is given builder-specific data keyed
     * by form id (SpamKillTable::get_wpforms_request_data and friends), and
     * SpamKillFieldReplace picks its security-field stub list off the same
     * shortcode name. Wrapping raw HTML would lose both — quietly, which is
     * exactly the failure mode of OF-3.
     */
    private function protect_native_widget($widget_content, $widget, $spec)
    {
        // Editor/admin/REST contexts are already gated by protect_form().
        $options = get_option('spamkill_settings');
        $enabled = is_array($options) && isset($options[$spec['setting']]);

        $form_id = $this->native_widget_form_id($widget, $spec['id_keys']);

        /**
         * Capability first: the notice is admin-only and conversion costs a
         * remote call, so a visitor on an unprotected widget pays nothing.
         */
        if (!$enabled || !$form_id) {
            if (!current_user_can('manage_options')) return $widget_content;
            SpamKillRequestHandler::keep_gravity_inline_behaviour($widget_content);
            return SpamKillFormEscaper::escape_output($widget_content . $this->adminNotice($spec['label']));
        }

        return SpamKillFormEscaper::escape_output(do_shortcode('[spamkill]' . sprintf($spec['shortcode'], $form_id) . '[/spamkill]'));
    }

    /**
     * First numeric value among the candidate control names, or 0.
     */
    private function native_widget_form_id($widget, $id_keys)
    {
        if (!method_exists($widget, 'get_settings')) return 0;

        $settings = $widget->get_settings();
        if (!is_array($settings)) return 0;

        foreach ($id_keys as $key) {
            if (isset($settings[$key]) && is_numeric($settings[$key]) && (int) $settings[$key] > 0) {
                return (int) $settings[$key];
            }
        }
        return 0;
    }

    /**
     * Legacy WordPress form widgets rendered through Elementor. Each
     * protected branch returns the [spamkill] shortcode's output through
     * SpamKillFormEscaper::escape_output() on the return line; each notice
     * branch returns the builder's native render and the appended hint as
     * one escaped fragment (a Gravity render keeps its inline-handler
     * fallback like any native serve).
     */
    function get_protected_widget_content($default_args, $settings, $widget)
    {
        if (is_admin() || defined('REST_REQUEST') && REST_REQUEST) return;

        $options = get_option('spamkill_settings');
        $widget_id = $default_args['widget_id'];
        preg_match('/wp-widget-(.*)/', $widget_id, $matches);
        $widget_name = isset($matches[1]) ? $matches[1] : false;
        if (!$widget_name) $widget_name = $widget_id;

        switch ($widget_name) {
            case 'gform_widget':
                $gravity_protect = isset($options['enable_gravity_form_protection']);
                if ($gravity_protect) {
                    $id = $settings['form_id'];
                    $content = '[spamkill][gravityform id="' . $id . '" title="" description="false" ajax="false"][/spamkill]';
                    return SpamKillFormEscaper::escape_output(do_shortcode($content));
                } else if (current_user_can('manage_options')) {
                    $id = $settings['form_id'];
                    $content = '[gravityform id="' . $id . '" title="" description="false" ajax="false"]';
                    $content = do_shortcode($content);
                    SpamKillRequestHandler::keep_gravity_inline_behaviour($content);
                    return SpamKillFormEscaper::escape_output($content . $this->adminNotice('Gravity'));
                }
                break;

            case 'fluentform_widget':
                $fluent_protect = isset($options['enable_fluent_form_protection']);
                if ($fluent_protect) {
                    $id = $widget->get_id();
                    $content = '[spamkill][fluentform id="' . $id . '"][/spamkill]';
                    return SpamKillFormEscaper::escape_output(do_shortcode($content));
                } else if (current_user_can('manage_options')) {
                    $id = $widget->get_id();
                    $content = '[fluentform id="' . $id . '"]';
                    $content = do_shortcode($content);
                    SpamKillRequestHandler::keep_gravity_inline_behaviour($content);
                    return SpamKillFormEscaper::escape_output($content . $this->adminNotice('Fluent'));
                }
                break;

            case 'wpforms-widget':
                $wpforms_protect = isset($options['enable_wpforms_form_protection']);
                if ($wpforms_protect) {
                    $id = $settings['form_id'];
                    $content = '[spamkill][wpforms id="' . $id . '" title="false"][/spamkill]';
                    return SpamKillFormEscaper::escape_output(do_shortcode($content));
                } else if (current_user_can('manage_options')) {
                    $id = $settings['form_id'];
                    $content = '[wpforms id="' . $id . '" title="false"]';
                    $content = do_shortcode($content);
                    SpamKillRequestHandler::keep_gravity_inline_behaviour($content);
                    return SpamKillFormEscaper::escape_output($content . $this->adminNotice('WpForms'));
                }
                break;

            case 'frm_show_form': // formidable
                $formidable_protect = isset($options['enable_formidable_form_protection']);
                if ($formidable_protect) {
                    $id = $settings['form'];
                    $content = '[spamkill][formidable id=' . $id . '][/spamkill]';
                    return SpamKillFormEscaper::escape_output(do_shortcode($content));
                } else if (current_user_can('manage_options')) {
                    $id = $settings['form'];
                    $content = '[formidable id=' . $id . ']';
                    $content = do_shortcode($content);
                    SpamKillRequestHandler::keep_gravity_inline_behaviour($content);
                    return SpamKillFormEscaper::escape_output($content . $this->adminNotice('Formidable'));
                }
                break;

            case 'forminator_widget':
                $forminator_protect = isset($options['enable_forminator_form_protection']);
                if ($forminator_protect) {
                    $id = $settings['form_id'];
                    $content = '[spamkill][forminator_form id="' . $id . '"][/spamkill]';
                    return SpamKillFormEscaper::escape_output(do_shortcode($content));
                } else if (current_user_can('manage_options')) {
                    $id = $settings['form_id'];
                    $content = '[forminator_form id="' . $id . '"]';
                    $content = do_shortcode($content);
                    SpamKillRequestHandler::keep_gravity_inline_behaviour($content);
                    return SpamKillFormEscaper::escape_output($content . $this->adminNotice('Forminator'));
                }
                break;

            case 'everest-forms':
                $everest_protect = isset($options['enable_everest_form_protection']);
                $settings = $widget->get_settings();
                if ($everest_protect) {
                    $id = $settings['everest_form'];
                    $content = '[spamkill][everest_form id="' . $id . '"][/spamkill]';
                    return SpamKillFormEscaper::escape_output(do_shortcode($content));
                } else if (current_user_can('manage_options')) {
                    $id = $settings['everest_form'];
                    $content = '[everest_form id="' . $id . '"]';
                    $content = do_shortcode($content);
                    SpamKillRequestHandler::keep_gravity_inline_behaviour($content);
                    return SpamKillFormEscaper::escape_output($content . $this->adminNotice('Everest'));
                }
                break;

            case 'mailerlite_widget':
                $mailerlite_protect = isset($options['enable_mailerlite_form_protection']);
                if ($mailerlite_protect) {
                    $id = $settings['mailerlite_form_id'];
                    $content = '[spamkill][mailerlite_form form_id=' . $id . '][/spamkill]';
                    return SpamKillFormEscaper::escape_output(do_shortcode($content));
                } else if (current_user_can('manage_options')) {
                    $id = $settings['mailerlite_form_id'];
                    $content = '[mailerlite_form form_id=' . $id . ']';
                    $content = do_shortcode($content);
                    SpamKillRequestHandler::keep_gravity_inline_behaviour($content);
                    return SpamKillFormEscaper::escape_output($content . $this->adminNotice('Mailerlite'));
                }
                break;
        }
    }

    /**
     * Prepare admin notice
     */
    function adminNotice($pluginName)
    {
        return SpamKill::builder_not_protected_notice($pluginName);
    }
}
