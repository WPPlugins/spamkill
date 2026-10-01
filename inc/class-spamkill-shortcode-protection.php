<?php
if (!defined('ABSPATH')) {
    die('-1');
}

/**
 * Classic-editor / raw-shortcode protection.
 *
 * The block editor (SpamKillCheckboxProtection) and Elementor widgets
 * already auto-protect supported builders when their integration toggle is
 * on. A plain builder shortcode dropped into classic content — e.g.
 * [contact-form-7 id="1"] — had no such path: it was only protected if the
 * site owner manually wrapped it in [spamkill], which ignores the toggle.
 *
 * This closes that gap by short-circuiting each known builder shortcode
 * (via the pre_do_shortcode_tag filter) and routing it through the existing
 * [spamkill] pipeline when its toggle is enabled — so the shortcode renders
 * exactly once, already protected.
 *
 * @since 2.4.0
 */
class SpamKillShortcodeProtection
{
    /**
     * Builder shortcode tag => [ integration setting key, display name ].
     * Only builders that (a) have an integration toggle and (b) lack a
     * dedicated content/render handler of their own. Divi/Bloom/Bricks are
     * page-builder specific, Thrive has its own hooks, and SIB/ays have no
     * toggle — all excluded.
     *
     * Display names match SpamKillCheckboxProtection::block_map() so the same
     * form names the same builder whether it was placed as a block or as a
     * shortcode.
     */
    private static function tag_map()
    {
        return array(
            'contact-form-7'  => array('enable_cf7_form_protection', 'Contact Form 7'),
            'gravityform'     => array('enable_gravity_form_protection', 'Gravity'),
            'gravityforms'    => array('enable_gravity_form_protection', 'Gravity'), // legacy alias
            'wpforms'         => array('enable_wpforms_form_protection', 'WPForms'),
            'formidable'      => array('enable_formidable_form_protection', 'Formidable'),
            'fluentform'      => array('enable_fluent_form_protection', 'Fluent'),
            'everest_form'    => array('enable_everest_form_protection', 'Everest'),
            'forminator_form' => array('enable_forminator_form_protection', 'Forminator'),
            'mailerlite_form' => array('enable_mailerlite_form_protection', 'Mailerlite'),
        );
    }

    /**
     * Raised while rendering a builder shortcode natively so the notice
     * branch below does not re-enter this filter for the same tag.
     */
    private $rendering_natively = false;

    function __construct()
    {
        if (defined('DOING_AJAX') && DOING_AJAX) return;

        add_filter('pre_do_shortcode_tag', array($this, 'protect'), 10, 4);
    }

    /**
     * Short-circuit a supported builder shortcode with its protected form.
     *
     * @param false|string $return False to render normally; a string to use
     *                             instead (the pre_do_shortcode_tag contract).
     * @param string       $tag    Shortcode tag being rendered.
     * @param array        $attr   Parsed shortcode attributes.
     * @param array        $m      Full regex match; $m[0] is the shortcode text.
     */
    public function protect($return, $tag, $attr, $m)
    {
        // Another filter already decided; don't override it.
        if (false !== $return) return $return;

        /**
         * Skip the inner render SpamKill performs while converting — that
         * builder shortcode must render raw, not be wrapped again.
         */
        if (SpamKill::is_converting()) return $return;

        // Re-entry from the not-protected branch's own native render.
        if ($this->rendering_natively) return $return;

        // Admin/editor/REST renders are not visitor-facing form output.
        if (is_admin() || (defined('REST_REQUEST') && REST_REQUEST)) return $return;

        $map = self::tag_map();
        if (!isset($map[$tag])) return $return;

        list($setting, $label) = $map[$tag];

        $options = get_option('spamkill_settings');
        if (is_array($options) && isset($options[$setting])) {
            /**
             * $m[0] is the shortcode exactly as authored. Wrapping it and
             * running it through do_shortcode reuses the whole [spamkill]
             * pipeline (conversion, caching, frontend scripts).
             * SpamKill::$converting is raised for the duration, so the inner
             * render of this same tag does not re-enter here. What comes
             * back leaves through the final escaping step on this line.
             */
            return SpamKillFormEscaper::escape_output(do_shortcode('[spamkill]' . $m[0] . '[/spamkill]'));
        }

        /**
         * Integration off — the form renders natively either way, but an
         * admin should be told why it is unprotected. Every other placement
         * surface already does this (the Gutenberg block via
         * SpamKillCheckboxProtection::render, Elementor/Divi/Bricks via their
         * own handlers); the classic-shortcode surface was the one that
         * stayed silent, so the same form was annotated as a block and not as
         * a shortcode.
         *
         * Capability first: rendering the shortcode ourselves costs a full
         * form render, and the notice is admin-only, so visitors keep the
         * cheap short-circuit-free path.
         *
         * No "is the builder installed?" check is needed here (Elementor
         * needs one): pre_do_shortcode_tag only fires for a registered tag,
         * so the builder is active by definition.
         */
        if (!current_user_can('manage_options')) return $return;

        /**
         * The native render and the hint under it leave as one escaped
         * fragment (round 6); a Gravity render keeps its inline-handler
         * fallback like any native serve.
         */
        $native = $this->render_natively($m[0]);
        SpamKillRequestHandler::keep_gravity_inline_behaviour($native);
        return SpamKillFormEscaper::escape_output($native . SpamKill::builder_not_protected_notice($label));
    }

    /**
     * Render a builder shortcode without this filter short-circuiting it
     * again. Mirrors the SpamKill::$converting guard used by the protected
     * path above.
     */
    private function render_natively($shortcode)
    {
        $this->rendering_natively = true;
        try {
            return do_shortcode($shortcode);
        } finally {
            $this->rendering_natively = false;
        }
    }
}
