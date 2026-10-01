<?php
if (!defined('ABSPATH')) {
    die('-1');
}

// Escapes/validates every converted fragment before it is returned into
// the page; see get_converted_form().
require_once __DIR__ . '/class-spamkill-form-escaper.php';

class SpamKill
{
    /**
     * endpoint.
     * 
     * Set SpamKill endpoint.
     */
    private $endpoint;

    /**
     * Form field replacement helper.
     */
    private $field_replacer;

    /**
     * Admin notice after the content.
     */
    private $admin_notice;
    private $admin_notice_type;

    /**
     * Admin notice texts.
     */
    private $admin_notice_default_text = 'This form is protected by Spamkill';

    /**
     * Script option name
     */
    public $script_option = 'spamkill_scripts';

    /**
     * Set by dont_allow() when the free-tier upgrade hint should be
     * appended to the current (blocked) shortcode output; consumed once
     * per invocation so a notice never leaks under unrelated forms.
     */
    private $free_upsell_pending = false;

    /**
     * True while a [spamkill] conversion is running. Every conversion path
     * (blocks, Elementor, Divi/Bloom/Bricks, manual wrapping, and the
     * classic-shortcode auto-protector) routes through spamkill_shortcode,
     * so this flag lets the auto-protector tell "a builder shortcode the
     * site owner placed in content" apart from "the inner shortcode SpamKill
     * is itself rendering mid-conversion" — and skip the latter, which would
     * otherwise double-wrap.
     */
    private static $converting = false;

    public static function is_converting()
    {
        return self::$converting;
    }

    /**
     * 'spamkill' Construction.
     */
    function __construct()
    {
        /**
         * Let's add spamkill to WordPress.
         *
         * Everything the shortcode callback returns goes through
         * SpamKillFormEscaper::escape_output() as its last step — see
         * spamkill_shortcode(). Converted fragments are additionally
         * escaped against their pre-conversion markup inside
         * get_converted_form().
         */
        add_shortcode('spamkill', array($this, 'spamkill_shortcode'));

        /**
         * Setup endpoint.
         */
        $this->endpoint = SPAMKILL_API_WPAPI_URL;

        /**
         * Plugin action links.
         */
        add_filter('plugin_action_links_' . SPAMKILL_BASE, array($this, 'plugin_action_links'));

        /**
         * Add the field replacer.
         */
        require_once(SPAMKILL_DIR . '/inc/class-spamkill-field-replace.php');
        $this->field_replacer = new SpamKillFieldReplace();

        /**
         * Emit SpamKill universal scripts
         */
        add_action('wp_footer', array($this, 'spamkill_scripts'), 9999);
    }

    /**
     * License mode — single source of truth.
     *
     * Paid mode means the stored key matches the paid key format; everything
     * else (no key, malformed key) is free mode. Side-effect free: called on
     * the hot path, must never write to the DB or hit the network.
     */
    public static function get_license_mode()
    {
        $options = get_option('spamkill_settings');
        $api_key = is_array($options) && isset($options['api_key']) ? $options['api_key'] : '';
        return SpamKillLicense::is_valid_key_format($api_key) ? 'paid' : 'free';
    }

    public static function is_free_mode()
    {
        return self::get_license_mode() === 'free';
    }

    public static function is_paid_mode()
    {
        return self::get_license_mode() === 'paid';
    }

    /**
     * A paid-format key that the license server authoritatively rejected
     * (lapsed subscription, revoked key) — as opposed to 'unreachable',
     * which is a transport failure and not a verdict.
     *
     * Such a site must degrade to the FREE tier, not to no protection at
     * all: readme.txt promises "Comment and review protection never
     * expires, never degrades". Callers use this to keep the free-tier
     * surfaces working while Pro features stop.
     */
    public static function is_license_rejected()
    {
        if (!self::is_paid_mode()) return false;
        return get_transient(SPAMKILL_VALID_API_KEY) === 'no';
    }

    /**
     * Whether the site should behave as free tier for protection purposes:
     * either no paid key at all, or a paid key that was rejected.
     */
    public static function use_free_tier_behaviour()
    {
        return self::is_free_mode() || self::is_license_rejected();
    }

    /**
     * Whether a Referer header actually originates from the proxy.
     *
     * A substring test ('protect.spamkill.dev' anywhere in the value) was
     * satisfied by https://attacker.example/?protect.spamkill.dev and by
     * https://protect.spamkill.dev.evil.com/, so match the scheme and host
     * properly. NOTE: this only rejects malformed values — Referer is still
     * a client-supplied header and remains forgeable by design. See the
     * KNOWN LIMITATION note on dont_allow().
     */
    public static function referer_is_proxy($referer)
    {
        if (!is_string($referer) || $referer === '') return false;
        return (bool) preg_match('#^https?://([a-z0-9-]+\.)*protect\.spamkill\.dev(/|$|\?)#i', $referer);
    }

    /**
     * Single builder for every upgrade/trial link so funnel analytics can
     * tell the surfaces apart. $medium identifies the surface (admin_notice,
     * settings_page, badge, frontend_notice, plugins_list, ...); $content
     * optionally disambiguates within a surface (tab, builder name).
     */
    public static function upgrade_url($medium, $content = '')
    {
        $args = array(
            'utm_source'   => 'wordpress',
            'utm_medium'   => $medium,
            'utm_campaign' => 'free_tier',
        );
        if ($content !== '') {
            $args['utm_content'] = $content;
        }
        return add_query_arg($args, SPAMKILL_UPGRADE_URL);
    }

    /**
     * Wrap a message in the yellow "this form could be protected" admin
     * template ($spamkill_notice['can_be_protected']). Single source for the
     * markup the block/Elementor/Divi/Bricks integrations used to each
     * rebuild inline.
     */
    public static function protection_hint_notice($message)
    {
        global $spamkill_notice;
        $type = 'can_be_protected';
        $template = isset($spamkill_notice[$type]) ? $spamkill_notice[$type] : $spamkill_notice['protected'];
        return str_replace('{{string}}', $message, $template);
    }

    /**
     * The free tier's upgrade hint.
     *
     * Single source of truth: it is shown both by dont_allow() (forms that
     * reach the [spamkill] pipeline) and by the not-protected helpers below
     * (forms that never get that far because their integration toggle is
     * unset — which, in free mode, is every one of them).
     */
    public static function free_upsell_message()
    {
        return sprintf(
            /* translators: %s: linked "start a free SpamKill Pro trial" call to action. */
            __('This form is not protected. SpamKill Free covers comment and review forms only — %s to protect all your forms.', 'spamkill'),
            '<a href="' . esc_url(self::upgrade_url('frontend_notice')) . '">'
                . __('start a free SpamKill Pro trial', 'spamkill')
                . '</a>'
        );
    }

    /**
     * Hint shown under an unprotected supported-builder form.
     *
     * In paid mode this points at the Integrations tab, which is where the
     * fix actually is. In free mode that advice is wrong twice over: the
     * integration toggles are Pro-only and rendered disabled, so following
     * it leads to a locked control, and no toggle would have helped anyway
     * because the free tier covers comment/review forms only. Free sites get
     * the upgrade hint instead — the same text dont_allow() uses, so the
     * message does not depend on which surface happened to catch the form.
     */
    public static function builder_not_protected_notice($plugin_name)
    {
        if (self::is_free_mode()) {
            return self::protection_hint_notice(self::free_upsell_message());
        }

        $message = sprintf(
            /* translators: %s: form builder name, e.g. Gravity or Elementor. */
            __('This form is NOT protected by SpamKill. To protect this form, go to SpamKill->Integrations and enable %s integration', 'spamkill'),
            $plugin_name
        );
        return self::protection_hint_notice($message);
    }

    /**
     * Hint shown under an unprotected custom form, pointing at the "any form"
     * toggle on the Advanced tab. Same free-mode caveat as above — that tab
     * is locked without a key.
     */
    public static function anyform_not_protected_notice()
    {
        if (self::is_free_mode()) {
            return self::protection_hint_notice(self::free_upsell_message());
        }

        $message = __('This form is NOT protected by SpamKill. To protect this form, go to SpamKill->Advanced and enable any form protection', 'spamkill');
        return self::protection_hint_notice($message);
    }

    /**
     * Add admin notice at the end of content.
     */
    function admin_notice()
    {
        $content = '';

        if ($this->admin_notice && current_user_can('manage_options')) {
            $content = $this->format_notice($this->admin_notice, $this->admin_notice_type);
        }
        return $content;
    }

    /**
     * Hosts this plugin will execute JavaScript from. The conversion API is
     * the only thing that ever supplies a script URL, and it only ever
     * points at SpamKill infrastructure.
     */
    private static $script_hosts = array(
        'protect.spamkill.dev',
        'cdn.spamkill.co',
        'api.spamkill.dev',
    );

    /**
     * Whether a host may serve script to the page. One list for every
     * consumer — the platform_script validation below and the per-fragment
     * script rebuild in SpamKillFormEscaper.
     */
    public static function allowed_script_host($host)
    {
        return in_array(strtolower((string) $host), self::$script_hosts, true);
    }

    /**
     * Reduce the API's platform_script blob to a known-safe shape.
     *
     * The blob is remote markup that ends up in the page footer, so it was
     * the one place an unexpected API response — or anything that could sit
     * in front of it — could put arbitrary HTML on the front end. Rather
     * than escape it (which would print JavaScript as visible text) or trust
     * it, this rebuilds it from the parts it recognises and drops the rest:
     *
     *   - only <script> elements survive; text, images, iframes and stray
     *     attributes between them are discarded.
     *   - a src must be https and must resolve to a host in $script_hosts,
     *     so the blob cannot point the page at a third party.
     *   - an inline block is kept as-is (it is our own helper, and there is
     *     no way to validate JavaScript semantically) but is length-capped
     *     and rejected outright if it contains "</script", which is the only
     *     way inline content can break out of its element into markup.
     *
     * In the normal case the output is what came in. It differs only when
     * the response is not what the API is supposed to send, which is exactly
     * when we would rather emit nothing.
     */
    public static function validate_platform_script($blob)
    {
        if (!is_string($blob) || $blob === '') return '';
        if (strlen($blob) > 20000) return '';

        if (!preg_match_all('#<script\b([^>]*)>(.*?)</script\s*>#is', $blob, $matches, PREG_SET_ORDER)) {
            return '';
        }

        $out = '';
        foreach ($matches as $match) {
            $attrs = $match[1];
            $body  = $match[2];

            if (preg_match('#\bsrc\s*=\s*([\'"])(.*?)\1#is', $attrs, $src_match)) {
                $url   = html_entity_decode(trim($src_match[2]), ENT_QUOTES);
                $parts = wp_parse_url($url);

                if (empty($parts['scheme']) || strtolower($parts['scheme']) !== 'https') continue;
                if (empty($parts['host']) || !self::allowed_script_host($parts['host'])) continue;

                /**
                 * wp_get_script_tag()/wp_get_inline_script_tag() rather than
                 * hand-built markup. This blob is emitted from wp_footer at
                 * priority 9999, long after WordPress has flushed the footer
                 * queue, so wp_enqueue_script() cannot reach it — these are
                 * core's supported way to emit a tag outside the queue, they
                 * escape the attributes for us, and they keep the output on
                 * the wp_script_attributes filter other plugins expect.
                 * Available since WP 5.7; the plugin requires 5.9.
                 */
                $out .= wp_get_script_tag(array('src' => $url));
                continue;
            }

            if (trim($body) === '') continue;
            if (strlen($body) > 8000) continue;
            if (stripos($body, '</script') !== false) continue;

            $out .= wp_get_inline_script_tag($body);
        }

        return $out;
    }

    /**
     * SpamKill Scripts
     */
    function spamkill_scripts()
    {
        if ($this->admin_notice) {
            /**
             * Validated on the way out as well as on the way in: sites that
             * upgraded already hold an unvalidated blob in the option, and
             * it is never rewritten until the next fresh conversion.
             */
            $scripts = self::validate_platform_script(get_option($this->script_option));
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rebuilt above from validated <script> elements only; escaping it would print the JavaScript as visible text.
            echo $scripts;
        }
    }

    /**
     * Add plugin action links.
     */
    function plugin_action_links($actions)
    {
        $mylinks = array(
            '<a href="' . esc_url(admin_url('admin.php?page=spamkill')) . '">Settings</a>',
        );
        if (self::is_free_mode()) {
            $mylinks[] = '<a href="' . esc_url(self::upgrade_url('plugins_list')) . '" target="_blank" rel="noopener" style="font-weight: 600;">Start Free Trial</a>';
        }
        $actions = array_merge($actions, $mylinks);
        return $actions;
    }

    /**
     * 'spamkill' shortcode handler. Thin wrapper around the real handler
     * that does two things on EVERY path out of it:
     *
     *   - flags the conversion as in-progress (see self::$converting) for
     *     the duration, restoring the previous value so nested calls stay
     *     correct;
     *   - applies the final escaping step to whatever is returned —
     *     SpamKillFormEscaper::escape_output(): the converted fragment,
     *     the native form a bypass or a failed conversion hands back, the
     *     admin hint, the free badge. It lives here rather than on each
     *     return inside handle_shortcode() precisely so that no path can
     *     be added later without it.
     */
    function spamkill_shortcode($atts = array(), $nested_content = null)
    {
        $previous = self::$converting;
        self::$converting = true;
        try {
            $output = $this->handle_shortcode($atts, $nested_content);
        } finally {
            self::$converting = $previous;
        }

        // Gravity's multi-page check hands back a SimpleHtmlDom document.
        if (is_object($output) && method_exists($output, '__toString')) $output = (string) $output;

        /**
         * The one thing the final escape costs a form: Gravity keeps its
         * multi-page paging and its link-style submit control in inline
         * onclick handlers, and no kses configuration keeps those. A
         * standalone script restores exactly that behaviour where the
         * inline handler is absent (js/gravity-inline-fallback.js);
         * this enqueues it whenever a Gravity form leaves the shortcode,
         * converted or served natively.
         */
        SpamKillRequestHandler::keep_gravity_inline_behaviour($output);

        return SpamKillFormEscaper::escape_output($output);
    }

    private function handle_shortcode($atts = array(), $nested_content = null)
    {
        if ($this->dont_allow($nested_content, $atts)) {
            $show_upsell_hint = $this->free_upsell_pending;
            $this->free_upsell_pending = false;
            $output = do_shortcode($nested_content);
            return $show_upsell_hint ? $output . $this->admin_notice() : $output;
        }

        $contains_htmlform = preg_match('/<form.*<\/form>/is', $nested_content, $matches_htmlform);

        /**
         * NOTE: the \s after the tag name is deliberate and load-bearing —
         * it is what stops bracketed HTML field names (form_fields[email],
         * wpforms[nonce]) from being mistaken for shortcodes and routing raw
         * builder markup into the shortcode branch. Do not relax it.
         *
         * The cost is that an attribute-less shortcode ([sibwp_form],
         * [ays_survey]) matches neither branch; the fallback below expands it
         * rather than returning it as literal text.
         */
        $contains_shortcode = preg_match_all("/\[([\w\-]*)\s.*?\]/", $nested_content, $matches_shortcode);

        if ($contains_shortcode || isset($atts['shortcode'])) {
            $converted_form = $this->process_shortcode_content($atts, $nested_content);
        } else if ($contains_htmlform) {
            $converted_form = $this->process_htmlform_content($atts, $nested_content);
        } else {
            /**
             * Nothing matched — an attribute-less wrapped shortcode lands
             * here. Expand it so the visitor gets the rendered form instead
             * of the literal text "[sibwp_form]". It goes out unprotected,
             * which is the pre-existing behaviour for these tags.
             */
            return do_shortcode($nested_content);
        }

        $badge = $this->free_badge($converted_form);
        $this->update_comment_protect_flag($atts, $converted_form);
        $converted_form .= $this->admin_notice() . $badge;
        return $converted_form;
    }

    /**
     * Track whether the comment form was actually served proxied. The
     * submit-side referer enforcement (SpamKillWPCommentProtect) fails
     * open when it wasn't — otherwise a single failed conversion (API
     * outage, cached failure) would hard-reject every legitimate
     * logged-out comment posted from the native fallback form.
     *
     * Only the conversion path writes this flag. Blocked/guard paths
     * must not: a request-specific guard (e.g. ?spamkill_gravity=...)
     * is not evidence the form is unprotected, and letting it lower the
     * flag would hand anonymous visitors a way to disarm enforcement.
     */
    private function update_comment_protect_flag($atts, $output)
    {
        if (!$this->is_free_tier_form($atts)) return;

        $deployed = strpos($output, 'protect.spamkill.dev') !== false;
        update_option('spamkill_comment_protect_live', $deployed ? '1' : '0');
    }

    /**
     * Small "Protected by SpamKill" badge under free-tier protected forms.
     * Strictly opt-in (wordpress.org requires explicit permission for
     * frontend credit links); the welcome panel and settings page carry
     * the enable checkbox.
     */
    private function free_badge($converted_form)
    {
        if (!self::is_free_mode()) return '';
        if (strpos($converted_form, 'protect.spamkill.dev') === false) return '';

        $options = get_option('spamkill_settings');
        if (empty($options['free_badge_enabled'])) return '';

        $badge_url = self::upgrade_url('badge');
        return '<div class="spamkill-badge" style="margin: 4px 0; font-size: 11px; line-height: 1.4; opacity: 0.7;">Protected by <a href="' . esc_url($badge_url) . '" target="_blank" rel="noopener nofollow">SpamKill</a></div>';
    }

    private function process_shortcode_content($atts, $nested_content)
    {
        if (isset($atts['shortcode'])) {
            $shortcode_word = $atts['shortcode'];
            $full_shortcode = $shortcode_word . ' id=' . (isset($atts['id']) ? $atts['id'] : '');
        } else {
            preg_match_all("/\[([^\]]*)\]/", $nested_content, $matches);
            $full_shortcode = $matches[1][0];
            $shortcode_word = explode(' ', $full_shortcode)[0];
        }

        // alias gravityforms to gravityform
        if ($shortcode_word == 'gravityforms') {
            $shortcode_word = 'gravityform';
        }

        $implemented_shortcodes = [
            "contact-form-7",
            "gravityform",
            "formidable",
            "wpforms",
            "mailerlite_form",
            "sibwp_form",
            "fluentform",
            "everest_form",
            "forminator_form",
            "thrive_leads",
            "thrive_all",
            "divi",
            "bloom",
            "ays_survey",
        ];

        $is_supported_shortcode = in_array($shortcode_word, $implemented_shortcodes);

        if (!$is_supported_shortcode && !isset($atts['emailfieldname'])) {
            $atts['emailfieldname'] = '';
        }

        if ($shortcode_word === 'thrive_leads') $shortcode_word = 'thrive_all';

        /**
         * Gravity is a Pro integration; its helper class (and the
         * $spamkill_plugin_helpers global) isn't loaded in free mode.
         *
         * One render, reused below. Gravity prepends its `gform` hooks
         * bootstrap to the FIRST form string rendered in a request whose
         * hooks are not printed yet (every form on a block theme, where the
         * content renders before wp_head) and marks them printed for the
         * rest of the request: a second render comes back without it. The
         * conversion API drops a script ahead of the wrapper, so the
         * bootstrap is split off here and put back after the conversion,
         * where the final escape keeps it as the site's own script.
         */
        $rendered     = null;
        $lead_scripts = '';
        if ($shortcode_word === 'gravityform' && self::is_paid_mode()) {
            global $spamkill_plugin_helpers;
            $rendered = do_shortcode($nested_content);

            $gravity = $spamkill_plugin_helpers->gravity::checkMultiPageForm($rendered);
            if ($gravity) return $gravity;

            list($lead_scripts, $rendered) = $spamkill_plugin_helpers->gravity::detach_leading_scripts($rendered);
        }

        list($form, $data) = $this->get_shortcode_data($shortcode_word, $full_shortcode, $atts, $nested_content, $rendered);

        if (!preg_match('/<form.*<\/form>/s', $form, $matches)) return $lead_scripts . $form; // not a form, but a message

        $converted_form = $this->get_converted_form($form, $data, $shortcode_word);

        global $spamkill_request_handler;
        $spamkill_request_handler->send_frontend_script($shortcode_word);

        return $lead_scripts . $converted_form;
    }

    private function process_htmlform_content($atts, $nested_content)
    {
        if (!isset($atts['emailfieldname'])) {
            $this->admin_notice = "This form is not protected by SpamKill. The attribute 'emailfieldname' is required.";
            $this->admin_notice_type = 'not_protected';
            return $nested_content;
        }

        if (isset($atts['fname'])) {
            $fname = $atts['fname'];
        } else {
            $fname = '';
        }

        $data = [
            'fname' => $fname,
            'fdata' => $nested_content,
            'fextra' => 'custom',
            'femailfieldname' => $atts['emailfieldname'] == 'keepempty' ? '' : $atts['emailfieldname'],
        ];
        $converted_form = $this->get_converted_form($nested_content, $data, $fname);

        return $converted_form;
    }

    private function get_converted_form($form, $data, $shortcode_word)
    {
        preg_match('/action[="\'\s]*https:\/\/protect.spamkill.dev/', $form, $matches);
        if ($matches) return $form; // already protected

        /**
         * Use 'spamkill_before_convert_form' filter to mofify the form
         * for prevent further processing for the form by SpamKill.
         */
        $filtered = apply_filters('spamkill_before_convert_' . $shortcode_word, $form, $data);

        /**
         * if the 'return' key is set, the form shouldn't be processed further.
         * otherwise use the filtered form from here onwards.
         */
        if (is_array($filtered) && array_key_exists('return', $filtered)) {
            return $filtered['form'];
        } else {
            $form = $filtered;
        }

        $form = $this->field_replacer->original_to_stubs($data, $form);
        $converted_form = $this->convert_form($form, $data);

        if ($shortcode_word === 'gravityform' && self::is_paid_mode()) {
            /**
             * Send javascript function overrides for Gravity conditional
             * forms. Gravity's helper class isn't loaded in free mode.
             */
            global $spamkill_plugin_helpers;
            $spamkill_plugin_helpers->gravity::enqueueFunctionOverrides($form, $data);
        }

        /**
         * Escape/validate the fragment against its pre-conversion markup —
         * only a fragment the pipeline actually converted takes this pass.
         * On a failed conversion convert_form() hands back the native form
         * unchanged; that still leaves through the shortcode's final
         * escape_output() step like every other return, judged as the
         * site's own content (its own scripts kept, inline handlers not).
         *
         * This runs BEFORE stubs_to_original() on purpose: the restored
         * ####n#### segments are captured from the site's own current
         * render (nonces, honeypots, the ays survey's script/style pair),
         * so they are local content that must not be re-judged by an
         * allowlist tuned for the remote response. See the escaper's
         * docblock for how attribute-position placeholders are carried
         * across the kses pass.
         *
         * $form travels along as the provenance reference: an external
         * script in the response survives only when the site's own
         * pre-conversion markup already loaded it as a script element.
         *
         * Every surface takes this pass — the AJAX buffer path included.
         * There, $form is the form plugin's whole buffered response, which
         * makes it both the conversion input and the provenance reference,
         * so that plugin's own scripts and styles survive the escape as
         * validated re-emissions; its hydrator (js/spamclean-js-hydrator.js)
         * arms itself on the wrapper marker instead of needing an inline
         * trigger in this output. No surface can exempt itself.
         */
        if ($converted_form !== $form) {
            $converted_form = SpamKillFormEscaper::sanitize_fragment($converted_form, $form);
        }

        $converted_form = $this->field_replacer->stubs_to_original($data, $converted_form);
        return $converted_form;
    }

    /**
     * Convert/Protect the given HTML form
     */
    private function convert_form($form, $data)
    {
        $converted_form = $this->get_cached_converted_form($form, $data);
        if ($converted_form) {
            $this->admin_notice = $this->admin_notice_default_text;
            $this->admin_notice_type = 'protected';
            return $converted_form;
        }

        $converted_form = $this->call_api($form, $data);
        if (array_key_exists('formcode', $converted_form)) {
            $this->cache_converted_form($converted_form, $form, $data);
            $options = get_option('spamkill_settings');
            if (isset($options['typo_suggestions']) && $options['typo_suggestions'] && isset($converted_form['typojs'])) {
                return $converted_form['formcode'] . $converted_form['typojs'];
            }
            return $converted_form['formcode'];
        } else {
            return $form;
        }
    }

    /**
     * Get the cached from the database
     */
    private function get_cached_converted_form($form, $data)
    {
        global $spamkill_table;
        $data_content_hash = md5($form);
        $search_result = $spamkill_table->search_record($data['fname'], $data_content_hash);

        /**
         * No cached form found
         */
        if (!$search_result) return false;

        /**
         * Check if the form is expired
         */
        $expired = $this->check_expired($search_result->version);
        if ($expired) return false;

        /**
         * Check type suggestions should be attached
         */
        $options = get_option('spamkill_settings');
        if (isset($options['typo_suggestions']) && $options['typo_suggestions']) {
            $output_data = $search_result->output_data . $search_result->typojs;
        } else {
            $output_data = $search_result->output_data;
        }
        return $output_data;
    }

    /**
     * Checks whether the converted and cached form is expired
     */
    private function check_expired($current_version)
    {
        $today_version = $this->today_version($current_version);
        $expired = trim($today_version) !== trim($current_version);
        return $expired;
    }

    /**
     * Get today forms version
     */
    private function today_version($current_version)
    {
        $today = gmdate('Y-m-d');
        $transient_id = 'spamkill_forms_version_' . $today;
        $transient = get_transient($transient_id);

        if ($transient) return $transient;

        /**
         * Back off after a failed probe. This runs on the form-render path,
         * so without a negative cache every page view containing a cached
         * form retries the blocking remote GET while the API is unreachable
         * — turning an outage into a sitewide +5s TTFB. The flag is kept
         * separate from the version cache above: storing a single record's
         * version under the shared daily key would let one form's version
         * answer for every other form.
         */
        $backoff_id = 'spamkill_forms_version_backoff';
        if (get_transient($backoff_id)) return $current_version;

        $version = $this->get_today_version();

        if ($version) {
            set_transient($transient_id, $version, DAY_IN_SECONDS);
            return $version;
        }

        set_transient($backoff_id, 1, MINUTE_IN_SECONDS * 15);
        return $current_version;
    }

    /**
     * Get today forms version from the API
     */
    private function get_today_version()
    {
        /**
         * Explicit short timeout: this is on the render path, so it must not
         * inherit a long default and stall the page.
         */
        $response = wp_remote_get(SPAMKILL_VERSION_URL, array('timeout' => 3));

        if (
            is_array($response)
            && !is_wp_error($response)
            && wp_remote_retrieve_response_code($response) === 200
        ) {
            $headers = $response['headers']; // array of http header lines
            $body    = $response['body']; // use the content
            return $body;
        } else {
            return false;
        }
    }

    /**
     * Save the converted form in the database
     */
    private function cache_converted_form($converted_form, $form, $data)
    {
        if (!array_key_exists('formcode', $converted_form) || !array_key_exists('fieldmap', $converted_form)) return false;

        if (array_key_exists('platform_script', $converted_form)) {
            /**
             * Validated before it is stored, so the option can only ever
             * hold script elements we recognise — not whatever the response
             * happened to contain.
             *
             * autoload=false: this blob is only read on the few page loads
             * that rendered a converted form, so it must not be pulled into
             * alloptions on every admin, AJAX, REST and form-free request.
             */
            update_option($this->script_option, self::validate_platform_script($converted_form['platform_script']), false);
        }

        $data_output = $converted_form['formcode'];

        /**
         * typojs and version are optional in the API response — the guard
         * above only requires formcode and fieldmap — so read them defensively
         * rather than warning and caching null on the hot render path.
         */
        $fieldmap = serialize($converted_form['fieldmap']);
        $typojs = isset($converted_form['typojs']) ? $converted_form['typojs'] : '';
        $version = isset($converted_form['version']) ? $converted_form['version'] : '';
        $data_content_hash = md5($form);

        global $spamkill_table;
        $result = $spamkill_table->add_record($data['fname'], $data_content_hash, $data_output, $fieldmap, $typojs, $version);

        /**
         * if the $result is false,  then maybe an old record already exist, try updating it.
         */
        if (!$result) {
            $result = $spamkill_table->update_record($data['fname'], $data_content_hash, $data_output, $fieldmap, $typojs, $version);
        }

        return $result;
    }

    /**
     * Call the API and convert the HTML Form
     */
    private function call_api($form, $data)
    {
        $form = str_replace('&#91;', '[', $form);
        $form = str_replace('&#93;', ']', $form);
        $options = get_option('spamkill_settings');

        /**
         * Free mode authenticates with the site's domain instead of a key.
         *
         * A rejected paid key falls back to the same domain-key auth so the
         * free-tier comment/review form keeps being protected instead of
         * failing conversion with a key the server has already refused.
         * Sending the refused key here is what previously left lapsed sites
         * with no protection at all. If the API declines the domain key for
         * a site it knows holds a paid key, behaviour is no worse than
         * before this change (conversion fails, form renders native).
         */
        if (self::use_free_tier_behaviour()) {
            $fkey = SpamKillLicense::get_domain_key();
        } else {
            $fkey = isset($options['api_key']) ? $options['api_key'] : '';
        }

        $args = SpamKillAPI::remote_post_args(array(
            'fname' => $data['fname'],
            'fdata' => $form,
            'fkey' => $fkey,
            'fextra' => $data['fextra'],
            'femailfieldname' => $data['femailfieldname'],
            'pluginversion' => SPAMKILL_VERSION,
            'fdomain' => get_site_url(),
        ));

        $transient_id = 'spamkill_remote_' . md5($form);
        $remote = get_transient($transient_id);

        if ($remote) {
            $response_code = $remote['response_code'];
            $response_body = $remote['response_body'];
        } else {
            $remote = wp_remote_post($this->endpoint, $args);

            /**
             * Update api call counter
             */
            global $spamkill_stats;
            $spamkill_stats->update_daily_count(1);

            $response_code = wp_remote_retrieve_response_code($remote);
            $response_body = wp_remote_retrieve_body($remote);

            /**
             * If not 200-SUCCESS, cache the response — but a transport
             * failure is not a verdict. wp_remote_retrieve_response_code()
             * returns '' for a WP_Error, so a single DNS blip or timeout used
             * to be cached for four hours exactly like a permanent 403,
             * leaving the form unprotected for that whole window with no
             * retry. Give transport failures a short backoff so the next
             * render can recover; keep the long cache for real HTTP
             * rejections, which will not fix themselves.
             */
            if ($response_code !== 200) {
                $expiration = is_wp_error($remote) || $response_code === ''
                    ? MINUTE_IN_SECONDS * 5
                    : HOUR_IN_SECONDS * 4;

                set_transient($transient_id, [
                    'response_code' => $response_code,
                    'response_body' => $response_body,
                ], $expiration);
            }
        }


        if ($response_code == 200) {
            $decoded_body = json_decode($response_body, true);
            if (!is_array($decoded_body)) {
                /**
                 * 200 with a non-JSON body (proxy/CDN error page) —
                 * convert_form expects an array; returning null would
                 * fatal array_key_exists on PHP 8.
                 */
                $this->admin_notice = "Unable to protect your form (API communication error | invalid response body). Please get in touch with support@spamkill.co.";
                $this->admin_notice_type = 'not_protected';
                return [];
            }
            $this->admin_notice = $this->admin_notice_default_text;
            $this->admin_notice_type = 'protected';
            return $decoded_body;
        } else {
            $this->admin_notice = "Unable to protect your form (API communication error | HTTP Code: " . $response_code . "). Please get in touch with support@spamkill.co.";
            $this->admin_notice_type = 'not_protected';
            return [];
        }
    }

    /**
     * KNOWN LIMITATION — protection is render-side only.
     *
     * SpamKill rewrites a form's markup so it posts through
     * protect.spamkill.dev, but it does not validate anything at submit
     * time. Every form builder's own endpoint stays open and still accepts
     * the original field names, so a bot that posts directly to it —
     * admin-ajax.php?action=wpforms_submit, gform_submit, CF7's
     * /wp-json/contact-form-7/v1/... route, fluentform_submit, etc. —
     * bypasses SpamKill entirely. The builder's real nonce is restored into
     * the served page by SpamKillFieldReplace, so it is readable by anyone
     * fetching the page. This stops commodity bots that scrape the visible
     * action URL; it does not stop a bot targeting the native endpoint.
     *
     * Closing it requires server-verified evidence that the submission came
     * back through the proxy — the API returning a signed token (HMAC over
     * form id + timestamp, short expiry) that the plugin verifies inside each
     * builder's submit-side hook:
     *
     *   wpforms_process, gform_validation, wpcf7_spam,
     *   fluentform_before_insert_submission, frm_validate_entry,
     *   everest_forms_process, forminator_custom_form_submit_before_set_fields
     *
     * HTTP_REFERER is NOT a substitute — it is attacker-controlled (see the
     * same weakness in SpamKillWPCommentProtect::preprocess_comment).
     * Deferred: needs the SaaS side to issue the token first.
     *
     * return true MEANS don't allow
     */
    private function dont_allow($nested_content, $atts = array())
    {
        if (self::is_free_mode()) {
            /**
             * The free tier protects the native comment/review form only.
             * Other forms render untouched (no API call); admins see an
             * upgrade hint via the front-end admin notice.
             */
            if (!$this->is_free_tier_form($atts)) {
                $this->admin_notice = self::free_upsell_message();
                $this->admin_notice_type = 'can_be_protected';
                $this->free_upsell_pending = true;
                return true;
            }
        } else if (!SpamKill_Settings::validate_api_key()) {
            /**
             * A rejected paid key degrades the site to the free tier, it does
             * not switch protection off. Free-tier forms (comment / review)
             * carry on through the domain-key path in call_api(); only the
             * Pro surfaces stop, with the notice explaining why.
             *
             * Previously this branch returned early for every form and
             * lowered spamkill_comment_protect_live, which also stood down
             * the submit-side gate — leaving a lapsed customer with less
             * protection than a site that never had a key.
             */
            if (!$this->is_free_tier_form($atts)) {
                $this->admin_notice = "Unable to protect your form (" . get_option('spamkill_admin_message') . "). Please get in touch with support@spamkill.co.";
                $this->admin_notice_type = 'not_protected';
                return true;
            }
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence-only check on our own post-submit redirect marker, deciding whether to re-convert a form; nothing is written.
        if (isset($_GET['spamkill_thrive_all'])) return true;

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
        if (isset($_GET['spamkill_gravity'])) return true;

        if (preg_match('/postvar.php/', $nested_content, $output_array)) {
            return true;
        }

        if (preg_match('/adminbar-search/', $nested_content, $output_array)) { // Don't allow admin search bar
            return true;
        }

        /**
         * Skip REST-rendered content. $wp->request has no leading slash
         * (e.g. "wp-json/wp/v2/posts"), so the old '/\/wp-json\//' pattern
         * never matched and this guard was dead — a [spamkill]-wrapped form
         * in post content was converted during REST rendering, firing a
         * remote API call and injecting notice markup into content.rendered.
         * REST_REQUEST is what the rest of the codebase checks; use it, and
         * keep a path check for the ?rest_route= form where the constant is
         * set but the request is not routed through /wp-json/.
         */
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return true;
        }

        global $wp;
        $wp_request = isset($wp->request) ? (string) $wp->request : '';
        if ($wp_request !== '' && preg_match('#(^|/)wp-json/#', $wp_request)) {
            return true;
        }

        return false;
    }

    /**
     * Forms the free tier is allowed to protect: the native comment form
     * (which also renders WooCommerce product reviews).
     */
    private function is_free_tier_form($atts)
    {
        return is_array($atts) && isset($atts['fname']) && $atts['fname'] === 'wp-comment-form';
    }

    /**
     * Whether this markup is WordPress's own comment form — which is also
     * how WooCommerce renders product reviews.
     *
     * SpamKillWPCommentProtect owns these, from its own render hooks. Nothing
     * that scans the_content for stray <form> tags may claim one: doing so
     * converts it a second way, through a pipeline that adds no comment
     * fields and enqueues no handler.
     *
     * A builder is what puts a comment form in front of those scanners in the
     * first place — Divi's Comments and Woo Product Review modules, and the
     * Elementor equivalents, all render comment_form() into the_content. It
     * arrives *unconverted* only for a logged-in user, because the comment
     * hooks attach for anonymous visitors alone
     * (class-spamkill-wp-comment-protect.php:144) — and core omits the
     * author, email and url fields for a logged-in user. So the form the
     * scanners saw had no email field at all, and the conversion API refuses
     * an email-less form with HTTP 432. The visible result was "Unable to
     * protect your form (API communication error)" under a review form, for
     * admins only, cached four hours by call_api().
     *
     * Three markers, any one of which is enough:
     *
     *   wp-comments-post.php  the form action core always points at
     *   comment_post_ID       hidden field, emitted by comment_id_fields()
     *   id="commentform"      survives conversion, so an already-protected
     *                         form stays recognisable on a later pass
     *
     * Deliberately not matched on a `comment`/`comments` field name: plenty
     * of ordinary contact forms carry one, and a false positive here reads as
     * "somebody else protects this" and silently leaves a form unprotected.
     */
    public static function is_native_comment_form($form)
    {
        return (bool) preg_match(
            '/wp-comments-post\.php|name=["\']?comment_post_ID|id=["\']?commentform/',
            $form
        );
    }

    private function format_notice($string, $type)
    {
        global $spamkill_notice;
        $notice = isset($spamkill_notice[$type]) ? $spamkill_notice[$type] : $spamkill_notice['protected'];
        return str_replace('{{string}}', $string, $notice);
    }

    /**
     * Pull the numeric form id out of a builder shortcode, tolerating
     * double-quoted, single-quoted, or bare ids (id="1" / id='1' / id=1).
     * Returns 0 when there is no id — callers pass it to a %d-bound query,
     * which safely finds nothing rather than warning on undefined offsets.
     */
    private function extract_form_id($full_shortcode)
    {
        if (preg_match('/id=["\']?(\d+)/', (string) $full_shortcode, $m)) {
            return (int) $m[1];
        }
        return 0;
    }

    private function get_shortcode_data($shortcode_word, $full_shortcode, $atts, $nested_content, $rendered = null)
    {
        global $spamkill_table;

        // A caller that already rendered the shortcode passes the result in (see the Gravity note above).
        $form = $rendered !== null ? $rendered : do_shortcode($nested_content);

        /**
         * Defaults so every branch (including ones that only transform
         * $form or $full_shortcode) leaves these defined.
         */
        $fextra = '';
        $femailfieldname = '';

        switch ($shortcode_word) {
            case "contact-form-7":
                break;

            case "gravityform":
                $fextra = $spamkill_table->get_gravityform_request_data($this->extract_form_id($full_shortcode));
                break;

            case "formidable":
                $fextra = $spamkill_table->get_formidable_forms_data($this->extract_form_id($full_shortcode));
                break;

            case "wpforms":
                $fextra = $spamkill_table->get_wpforms_request_data($this->extract_form_id($full_shortcode));
                break;

            case "mailerlite_form":
                $fextra = $spamkill_table->get_mailerlite_request_data($this->extract_form_id($full_shortcode));
                break;

            case "fluentform":
                $fextra = $spamkill_table->get_fluentform_request_data($this->extract_form_id($full_shortcode));
                break;

            case "everest_form":
                $fextra = $spamkill_table->get_everest_request_data($this->extract_form_id($full_shortcode));
                break;

            case "forminator_form":
                $fextra = $spamkill_table->get_forminator_request_data($this->extract_form_id($full_shortcode));
                break;

            case "sibwp_form":
                break;

            case "thrive_all":
                $fextra = $spamkill_table->get_thrive_leads_request_data($this->extract_form_id($full_shortcode));
                break;

            case "divi":
                $full_shortcode = 'divi';
                break;

            case "bloom":
                $full_shortcode = 'bloom';
                break;

            case "memb_registration_form":
                if (preg_match('/atob\((.*?)\)/s', $form, $matches)) {
                    $form = base64_decode($matches[1]);
                }
                break;

            case "ays_survey":
                $full_shortcode = 'ays_survey';
                break;

            default:
                $femailfieldname = isset($atts['emailfieldname']) ? $atts['emailfieldname'] : '';
                break;
        }

        $data = [
            'fname' => $full_shortcode,
            'fdata' => $form,
            'fextra' => $fextra,
            'femailfieldname' => $femailfieldname
        ];

        return [$form, $data];
    }
}
