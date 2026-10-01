<?php
if (!defined('ABSPATH')) {
    die('-1');
}

define('SPAMKILL_VALID_API_KEY', 'spamkill_valid_api_key');

/**
 * This class adds a separate setting page.
 */
class SpamKill_Settings
{
    /**
     * SpamKill API Key Verification Link.
     */
    private static $verify_apikey_url = SPAMKILL_VERIFY_URL;

    private $page_hook_suffix, $run_troubleshooting_button;

    private $other_plugins;

    function __construct()
    {
        add_action('admin_init', array($this, 'spamkill_settings_init'));
        add_action('admin_menu', array($this, 'spamkill_options_page'));
        add_action('spamkill_verify_key_event', array(__CLASS__, 'cron_verify'));
        add_action('admin_init', array($this, 'maybe_forward_to_integrations'));
        add_action('admin_init', array($this, 'register_privacy_policy_content'));
        add_action('admin_post_spamkill_enable_detected', array($this, 'enable_detected_builders'));

        self::validate_api_key();

        /**
         * Add SpamKill Version
         */
        add_filter('update_footer', array($this, 'footer_version'), 11);

        /**
         * The plugin/theme detector calls get_plugins() and wp_get_theme()
         * in its constructor — too heavy to run on every front-end request.
         * It is only consulted from admin, admin-ajax and admin-post handlers
         * (all is_admin()), so build it only there. On the front end
         * $this->other_plugins stays null and is never touched.
         */
        if (is_admin()) {
            $this->other_plugins = SpamKillOtherPlugins::instance();
        }
    }

    /**
     * Validates the API Key
     * 
     * and displays red notice in admin area if invalid.
     */
    public static function validate_api_key($new_api_key = false)
    {
        if (defined('DOING_CRON') && DOING_CRON) return;


        if ($new_api_key) delete_transient(SPAMKILL_VALID_API_KEY);

        /**
         * Free mode: no paid-format key, so there is nothing to verify
         * remotely. Valid by definition — must never block page render with
         * a remote call and must not raise the "invalid key" admin notice.
         * ($new_api_key === true is the sentinel for "key was just cleared".)
         */
        if ($new_api_key === true) {
            $check_key = '';
        } else if ($new_api_key) {
            $check_key = $new_api_key;
        } else {
            $options = get_option('spamkill_settings');
            $check_key = is_array($options) && isset($options['api_key']) ? $options['api_key'] : '';
        }

        if (!SpamKillLicense::is_valid_key_format($check_key)) {
            return true;
        }

        $valid_api_key = get_transient(SPAMKILL_VALID_API_KEY);
        if ($valid_api_key === 'yes') {
            return true;
        } else if ($valid_api_key === 'no') {
            // Authoritative rejection.
            add_action('admin_notices', array(__CLASS__, 'display_admin_notice'));
            return false;
        } else if ($valid_api_key === 'unreachable') {
            /**
             * Transport failure is not a verdict. Keep the last-known
             * state (protect) and let the scheduled retry decide — a
             * network blip must never silently unprotect a paying site.
             */
            return true;
        }

        /**
         * No cached verdict. Verify inline only when the user just
         * submitted a key and is waiting for an answer; on ordinary page
         * loads never block the request on a remote call — verify in the
         * background and keep protecting in the meantime.
         */
        if ($new_api_key) {
            return self::verify_key_now($check_key);
        }

        self::schedule_background_verify();
        return true;
    }

    /**
     * Synchronous verification against the license server. Only called
     * when someone is waiting for the verdict (key save) or from cron.
     */
    private static function verify_key_now($api_key)
    {
        $remote = wp_remote_post(self::$verify_apikey_url, SpamKillAPI::license_verify_args($api_key));

        if (is_wp_error($remote) || 200 !== wp_remote_retrieve_response_code($remote)) {
            /**
             * Capped exponential backoff: 5m, 10m, 20m … 12h. Without it
             * a persistent failure (WAF 403, moved endpoint) retries every
             * 5 minutes forever.
             */
            $fails = (int) get_option('spamkill_verify_fail_count', 0) + 1;
            update_option('spamkill_verify_fail_count', $fails, false);
            $delay = (int) min(5 * MINUTE_IN_SECONDS * pow(2, $fails - 1), 12 * HOUR_IN_SECONDS);

            $detail = is_wp_error($remote) ? $remote->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code($remote);
            update_option('spamkill_admin_message', 'Cannot verify the SpamKill license key right now (' . $detail . ') — retrying in the background.');
            set_transient(SPAMKILL_VALID_API_KEY, 'unreachable', $delay + 15 * MINUTE_IN_SECONDS);
            self::schedule_background_verify($delay);
            return true;
        }

        delete_option('spamkill_verify_fail_count');

        if (trim(wp_remote_retrieve_body($remote)) == "1") {
            set_transient(SPAMKILL_VALID_API_KEY, 'yes', WEEK_IN_SECONDS);
            return true;
        }

        /**
         * Authoritative rejection: invalid or expired (the verifier
         * cannot yet tell us which). Expired customers are warm leads —
         * the message offers a renewal path, never blames configuration.
         */
        $message = 'This key was not accepted by the license server — it may have expired or been mistyped. Your forms are not protected. <a href="' . esc_url(SpamKill::upgrade_url('expiry_notice')) . '" target="_blank" rel="noopener">Renew or manage your license</a>, or re-check the key on the <a href="' . admin_url('admin.php?page=spamkill') . '">settings page</a>.';
        update_option('spamkill_admin_message', $message);
        add_action('admin_notices', array(__CLASS__, 'display_admin_notice'));
        set_transient(SPAMKILL_VALID_API_KEY, 'no', DAY_IN_SECONDS);

        /**
         * A rejected license means dont_allow() short-circuits before
         * update_comment_protect_flag() can ever run, so the comment form
         * is guaranteed to be served native — submit-side enforcement must
         * fail open or every legitimate logged-out comment gets rejected.
         * The verdict is server-side state, not attacker-controlled request
         * input, so lowering the flag here cannot be abused to disarm
         * enforcement.
         */
        update_option('spamkill_comment_protect_live', '0');

        return false;
    }

    public static function schedule_background_verify($delay = MINUTE_IN_SECONDS)
    {
        if (!wp_next_scheduled('spamkill_verify_key_event')) {
            wp_schedule_single_event(time() + $delay, 'spamkill_verify_key_event');
        }
    }

    public static function cron_verify()
    {
        $options = get_option('spamkill_settings');
        $api_key = is_array($options) && isset($options['api_key']) ? $options['api_key'] : '';
        if (!SpamKillLicense::is_valid_key_format($api_key)) return;
        if (get_transient(SPAMKILL_VALID_API_KEY) === 'yes') return;
        self::verify_key_now($api_key);
    }

    /**
     * Display a red notice in admin.
     * 
     * https://developer.wordpress.org/reference/hooks/admin_notices/
     */
    static function display_admin_notice()
    {
        $screen = get_current_screen();

        /**
         * On SpamKill's own settings page the key field already explains
         * the verdict inline — a third differently-worded red banner on
         * top reads as a malfunction.
         */
        if ($screen && 'toplevel_page_spamkill' === $screen->id) return;

        $message = get_option('spamkill_admin_message');

        /**
         * notice-error for error message.
         * 
         * remove 'is-dismissable' to more aggressive red notice.
         */
        $class = 'notice notice-error is-dismissible';
        printf('<div class="%1$s"><p>%2$s</p></div>', esc_attr($class), esc_html($message));
    }

    /**
     * Clear the conversion cache when the "Delete Cache" button was used.
     *
     * Called from the settings sanitize callback, which WordPress runs only
     * after options.php has verified both the settings nonce and the
     * manage_options capability. This deliberately replaces the old
     * option_page_capability_spamkill filter hook, which fired *before*
     * either check — letting any logged-in user trigger the wipe with a
     * forged request and no nonce.
     */
    private function maybe_clear_cache_on_save()
    {
        if (!current_user_can('manage_options')) return;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php verified the settings nonce before calling the sanitize callback that reaches this method (see the docblock above).
        if (!isset($_POST['submit']) || !is_array($_POST['submit'])) return;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
        if (!isset($_POST['submit']['delete_spamkill_cache'])) return;

        global $spamkill_table, $wpdb;

        /**
         * Delete all cached conversions.
         */
        if ($spamkill_table) $spamkill_table->delete_all_records();
        update_option('spamkill_cache_cleared', true);

        /**
         * Delete failed-response cache (both the value and timeout rows).
         */
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a LIKE sweep over option_name has no API equivalent, and this is itself the cache purge.
        $wpdb->query(
            "DELETE FROM $wpdb->options WHERE option_name LIKE '_transient_spamkill_remote_%' OR option_name LIKE '_transient_timeout_spamkill_remote_%'"
        );
    }

    function sanitize_spamkill_settings($new)
    {
        $old = get_option('spamkill_settings');
        if (!is_array($new)) $new = array();

        /**
         * The "Delete Cache" button posts through the settings form; run the
         * wipe here, where the nonce and capability are already verified.
         */
        $this->maybe_clear_cache_on_save();

        $old_api_key = is_array($old) && isset($old['api_key']) ? $old['api_key'] : null;

        /**
         * Keys get pasted from emails on phones — strip ALL whitespace
         * and invisible characters (zero-width spaces, BOM, nbsp), not
         * just outer whitespace, before judging the format. preg_replace
         * with /u returns null on invalid UTF-8 (and an array input would
         * fatal strlen later) — keep api_key a string in every path.
         */
        $raw_key = isset($new['api_key']) && is_string($new['api_key']) ? $new['api_key'] : '';
        $cleaned = preg_replace('/[\s\x{200B}-\x{200D}\x{FEFF}\x{00A0}]+/u', '', $raw_key);
        if (!is_string($cleaned)) {
            $cleaned = preg_replace('/\s+/', '', $raw_key);
        }
        $new['api_key'] = is_string($cleaned) ? $cleaned : '';

        /**
         * Re-verify on save whenever a well-formed key lacks a cached
         * 'yes' — a renewed customer re-saving the SAME key must get a
         * fresh verdict, not a day of stale rejection behind a generic
         * "Settings Saved". The cache purge stays restricted to actual
         * key changes (the key is the conversion identity).
         */
        $key_changed = !is_array($old) || $old_api_key !== $new['api_key'];
        $needs_recheck = $new['api_key'] !== ''
            && SpamKillLicense::is_valid_key_format($new['api_key'])
            && get_transient(SPAMKILL_VALID_API_KEY) !== 'yes';

        if ($key_changed || $needs_recheck) {
            $verified = self::validate_api_key($new['api_key'] == "" ? true : $new['api_key']);
            $this->add_key_save_feedback($new['api_key'], $verified);

            if ($key_changed) {
                /**
                 * The key is the identity the API converted forms under —
                 * conversions and failure transients cached for the previous
                 * identity must not be reused for the new one.
                 */
                global $spamkill_table, $wpdb;
                if ($spamkill_table) $spamkill_table->delete_all_records();
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a LIKE sweep over option_name has no API equivalent, and this is itself the cache purge.
                $wpdb->query(
                    "DELETE FROM $wpdb->options WHERE option_name LIKE '_transient_spamkill_remote_%' OR option_name LIKE '_transient_timeout_spamkill_remote_%'"
                );
            }
        }

        /**
         * If the submitted form was rendered in free mode, the Pro toggles
         * were disabled controls (never posted) — the previously saved
         * values are the only source of truth, so carry them forward. This
         * must be decided by the OLD stored key's mode (the mode the form
         * was rendered in), not the key being saved now, or entering a
         * valid key would wipe a lapsed Pro site's preserved settings.
         */
        if (!SpamKillLicense::is_valid_key_format((string) $old_api_key)) {
            foreach (array_keys($new) as $key) {
                if (self::is_pro_setting($key)) unset($new[$key]);
            }
            if (is_array($old)) {
                foreach ($old as $key => $value) {
                    if (self::is_pro_setting($key)) $new[$key] = $value;
                }
            }
        } else if (is_array($old)) {
            /**
             * Paid mode: a form-builder whose plugin is deactivated renders
             * its integration checkbox disabled, so it is never posted —
             * indistinguishable from an unchecked box by POST alone. Carry
             * the saved value forward only for builders that aren't currently
             * active, so temporarily deactivating a builder no longer wipes
             * its toggle on the next save. Always-editable Pro toggles
             * (any-form, AJAX) post normally and are intentionally left alone.
             */
            $supported = include(SPAMKILL_DIR . '/plugins/supported-plugins.php');
            foreach ($supported as $bid => $plugin) {
                if ($bid === 'comment_form') continue;
                $key = 'enable_' . $bid . '_protection';
                if (isset($new[$key])) continue;   // control was enabled and posted
                if (!isset($old[$key])) continue;  // nothing saved to preserve
                $info = $this->other_plugins->plugin_info($bid);
                if (!$info['activated']) {
                    $new[$key] = $old[$key];
                }
            }
        }

        return $new;
    }

    /**
     * Suggested privacy-policy text, surfaced by WordPress on the
     * Settings > Privacy policy guide. Form submissions transit the
     * SpamKill cloud — the site owner is the data controller and needs
     * this in their policy.
     */
    function register_privacy_policy_content()
    {
        if (!function_exists('wp_add_privacy_policy_content')) return;

        $content = '<p>' . __('This site uses SpamKill to block spam on comment, review, and contact forms. When a protected form is displayed, its HTML structure is sent to the SpamKill service (api.spamkill.dev) to generate the protected version. When a visitor submits a protected form, the submitted content — including any name, email address, IP address, and message — is transmitted through SpamKill\'s servers (protect.spamkill.dev) to be screened for spam before it reaches this site. SpamKill processes this data solely to determine whether the submission is spam. For details, see SpamKill\'s privacy policy at https://www.spamkill.co/privacy.', 'spamkill') . '</p>';

        wp_add_privacy_policy_content('SpamKill', wp_kses_post($content));
    }

    /**
     * Explicit, verdict-driven feedback for the moment of purchase —
     * a green "Settings Saved" next to a silently failed activation is
     * how paying customers end up on Free without knowing.
     */
    private function add_key_save_feedback($api_key, $verified)
    {
        if ($api_key === '') return;

        if (!SpamKillLicense::is_valid_key_format($api_key)) {
            add_settings_error(
                'spamkill_messages',
                'spamkill_key_format',
                sprintf("That doesn't look like a SpamKill license key — expected 32 letters/numbers, yours has %d characters. The plugin stays in Free mode.", strlen($api_key)),
                'error'
            );
            return;
        }

        $verdict = get_transient(SPAMKILL_VALID_API_KEY);
        if ($verified && $verdict === 'yes') {
            add_settings_error(
                'spamkill_messages',
                'spamkill_key_verified',
                'Pro activated — your license key was verified.',
                'success'
            );
            set_transient('spamkill_pro_activated_' . get_current_user_id(), 1, 5 * MINUTE_IN_SECONDS);
        } else if ($verdict === 'unreachable') {
            add_settings_error(
                'spamkill_messages',
                'spamkill_key_unverified',
                "Your key was saved, but we couldn't reach the license server to verify it — we'll keep retrying in the background.",
                'warning'
            );
        } else {
            add_settings_error(
                'spamkill_messages',
                'spamkill_key_rejected',
                'This key was not accepted by the license server — it may have expired or been mistyped. Your forms are not protected. Re-check the key, or contact support@spamkill.co.',
                'error'
            );
        }
    }

    /**
     * After a key verifies on save, land the new Pro customer on the
     * Integrations tab (the settings redirect goes back to the
     * Configuration tab, where nothing visibly changes).
     */
    function maybe_forward_to_integrations()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading WordPress's own post-save redirect markers to decide which tab to land on; no state is changed here.
        if (!isset($_GET['settings-updated'], $_GET['page']) || $_GET['page'] !== 'spamkill') return;

        $flag = 'spamkill_pro_activated_' . get_current_user_id();
        if (!get_transient($flag)) return;
        delete_transient($flag);

        /**
         * Keep settings-updated=true so the "Pro activated" settings
         * error (persisted in the settings_errors transient) is loaded
         * and displayed on the forwarded page; loop-safe because the
         * flag transient is already consumed.
         */
        wp_safe_redirect(admin_url('admin.php?page=spamkill&tab=integrations&spamkill_pro_activated=1&settings-updated=true'));
        exit;
    }

    /**
     * One-click "enable protection for everything we detected" from the
     * post-activation banner. Suggest-then-confirm: toggles stay off
     * until the customer clicks this.
     */
    function enable_detected_builders()
    {
        check_admin_referer('spamkill_enable_detected');
        if (!current_user_can('manage_options')) {
            wp_die('-1');
        }
        if (!SpamKill::is_paid_mode()) {
            wp_safe_redirect(admin_url('admin.php?page=spamkill&tab=integrations'));
            exit;
        }

        $options = get_option('spamkill_settings');
        if (!is_array($options)) $options = array();

        $supported = include(SPAMKILL_DIR . '/plugins/supported-plugins.php');
        $enabled = 0;
        foreach ($supported as $id => $plugin) {
            if ($id === 'comment_form') continue;
            $info = $this->other_plugins->plugin_info($id);
            if ($info['activated']) {
                $options['enable_' . $id . '_protection'] = 1;
                $enabled++;
            }
        }
        update_option('spamkill_settings', $options);

        wp_safe_redirect(admin_url('admin.php?page=spamkill&tab=integrations&spamkill_enabled_detected=' . $enabled));
        exit;
    }

    /**
     * Settings keys that only have an effect in paid mode.
     */
    private static function is_pro_setting($key)
    {
        if ($key === 'enable_comment_form_protection') return false;
        if ($key === 'ajax_action_details') return true;
        return preg_match('/^enable_[a-z0-9_]+_protection$/', $key) === 1;
    }

    function spamkill_settings_init()
    {
        register_setting(
            'spamkill',
            'spamkill_settings',
            array(
                'sanitize_callback' => array(
                    $this,
                    'sanitize_spamkill_settings'
                ),
            )
        );

        add_settings_section(
            'spamkill_settings_api',
            'API Configuration',
            array($this, 'spamkill_settings_api_callback'),
            'spamkill'
        );

        add_settings_section(
            'spamkill_settings_free',
            'Comment & Review Protection',
            array($this, 'spamkill_settings_free_callback'),
            'spamkill'
        );

        add_settings_section(
            'spamkill_settings_section',
            'SpamKill Configuration',
            array($this, 'spamkill_settings_section_callback'),
            'spamkill'
        );

        add_settings_section(
            'spamkill_settings_advanced',
            'Advanced Settings',
            array($this, 'spamkill_settings_advanced_callback'),
            'spamkill'
        );

        /**
         * Add a settings field for SpamKill API Key.
         */
        add_settings_field(
            'spamkill_settings_api_key',
            'License key',
            array($this, 'spamkill_settings_api_key_callback'),
            'spamkill',
            'spamkill_settings_api',
            array(
                'label_for'         => 'api_key',
                'class'             => 'spamkill_row',
            )
        );

        /**
         * Add a settings field for Typo Suggestions.
         */
        /**
         * Free-tier fields, in render order: the master comment/review
         * protection toggle leads the section, then the badge opt-in,
         * then the cosmetic typo-suggestions sub-feature.
         */
        add_settings_field(
            'spamkill_settings_comment_form_protection',
            'Comment Form Protection',
            array($this, 'spamkill_settings_comment_protection_callback'),
            'spamkill',
            'spamkill_settings_free',
            array(
                'label_for'         => 'enable_comment_form_protection',
                'class'             => 'spamkill_row',
            )
        );

        add_settings_field(
            'spamkill_settings_free_badge',
            'SpamKill Badge',
            array($this, 'spamkill_settings_free_badge_callback'),
            'spamkill',
            'spamkill_settings_free',
            array(
                'label_for'         => 'free_badge_enabled',
                'class'             => 'spamkill_row',
            )
        );

        add_settings_field(
            'spamkill_settings_typo_suggestions',
            'Email Typo Suggestions',
            array($this, 'spamkill_settings_typo_suggestions_callback'),
            'spamkill',
            'spamkill_settings_free',
            array(
                'label_for'         => 'typo_suggestions',
                'class'             => 'spamkill_row',
            )
        );

        /**
         * Add a settings field per supported form-builder plugin
         * (the comment form lives in the free section above).
         */
        $options = get_option('spamkill_settings');
        $supported_plugins = include(SPAMKILL_DIR . '/plugins/supported-plugins.php');

        foreach ($supported_plugins as $id => $plugin) {
            if ($id === 'comment_form') continue;
            if ($plugin['description'] == 'template') {
                if (SpamKill::is_free_mode()) {
                    /**
                     * Locked rows are a sales surface: outcome copy only.
                     * The experimental/tested-up-to qualifiers are for
                     * owners enabling the toggle, not for prospects
                     * deciding whether to pay.
                     */
                    $description = 'Stop spam submissions on ' . $plugin['name'] . ' — the same invisible protection as your comments';
                } else {
                    $description = 'Use SpamKill to protect ' . $plugin['name'] . ' on all pages/posts';
                    if (isset($plugin['experimental']) && $plugin['experimental']) {
                        $description .= ' (experimental)';
                    }
                    if (isset($plugin['test_status'])) {
                        $description .= ' ' . $plugin['test_status'];
                    }
                }
            } else {
                $description = $plugin['description'];
            }
            add_settings_field(
                'spamkill_settings_' . $id . '_protection',
                $plugin['name'],
                array($this, 'spamkill_settings_form_protection_callback'),
                'spamkill',
                'spamkill_settings_section',
                array(
                    'label_for'         => 'enable_' . $id . '_protection',
                    'class'             => 'spamkill_row',
                    'options'           => $options,
                    'description'       => $description,
                    'installed'         => $this->other_plugins->plugin_info($id)['installed'],
                    'activated'         => $this->other_plugins->plugin_info($id)['activated'],
                )
            );
        }

        /**
         * Add a settings field for any form form protection.
         */
        add_settings_field(
            'spamkill_settings_enable_anyform_protection',
            'Enable Any Form Protection',
            array($this, 'spamkill_settings_enable_any_form_protection_callback'),
            'spamkill',
            'spamkill_settings_advanced',
            array(
                'label_for'         => 'enable_any_form_protection',
                'class'             => 'spamkill_row',
            )
        );

        /**
         * Add a settings field for Ajax form protection.
         */
        add_settings_field(
            'spamkill_settings_enable_ajax_protection',
            'Enable AJAX Form Protection',
            array($this, 'spamkill_settings_enable_ajax_protection_callback'),
            'spamkill',
            'spamkill_settings_advanced',
            array(
                'label_for'         => 'enable_ajax_protection',
                'class'             => 'spamkill_row',
            )
        );

        /**
         * Add a settings field for AJAX action data.
         */
        add_settings_field(
            'spamkill_settings_enable_ajax_data',
            'AJAX Action Details',
            array($this, 'spamkill_settings_ajax_action_details_callback'),
            'spamkill',
            'spamkill_settings_advanced',
            array(
                'label_for'         => 'ajax_action_details',
                'class'             => 'spamkill_row',
            )
        );
    }

    function spamkill_settings_api_callback() {}

    function spamkill_settings_free_callback()
    {
        echo '<p>Protection for the WordPress comment form and WooCommerce product reviews. Free forever — working the moment the plugin is active.</p>';
    }

    function spamkill_settings_section_callback() {}

    function spamkill_settings_advanced_callback() {}

    /**
     * Render the SpamKill API Key in WordPress Admin.
     */
    function spamkill_settings_api_key_callback($args)
    {
        $options = get_option('spamkill_settings');
        $api_key = isset($options[$args['label_for']]) ? $options[$args['label_for']] : '';
        if ($api_key === 'SPAMKILL API KEY') $api_key = ''; // legacy field placeholder saved as a value
?>
        <input class="regular-text" type="text" name="spamkill_settings[<?php echo esc_attr($args['label_for']); ?>]" value="<?php echo esc_attr($api_key); ?>" placeholder="Paste your 32-character license key">
        <p class="description">
            <?php esc_html_e('Have SpamKill Pro? Paste your license key here — you\'ll find it in your SpamKill dashboard. Trouble locating it? Email support@spamkill.co', 'spamkill'); ?>
        </p>
        <?php if (SpamKill::is_paid_mode()) : ?>
            <?php $verdict = get_transient(SPAMKILL_VALID_API_KEY); ?>
            <?php if ($verdict === 'yes') : ?>
                <p class="description" style="color: #00a32a;"><strong>Pro mode active</strong> — your key is verified and all form-builder integrations are available.</p>
            <?php elseif ($verdict === 'no') : ?>
                <p class="description" style="color: #d63638;"><strong>This key was not accepted by the license server</strong> — it may have expired. Your forms are not protected. <a href="<?php echo esc_url(SpamKill::upgrade_url('expiry_notice', 'key_field')); ?>" target="_blank" rel="noopener">Renew or manage your license</a>.</p>
            <?php else : ?>
                <p class="description"><strong>Verifying your key…</strong> your key is saved and we'll verify it in the background within a few minutes — no action needed.</p>
            <?php endif; ?>
        <?php elseif ($api_key !== '') : ?>
            <p class="description" style="color: #d63638;">This doesn't look like a valid SpamKill license key (expected 32 letters/numbers) — the plugin is running in <strong>Free mode</strong>.</p>
        <?php else : ?>
            <p class="description">No license key — the plugin is running in <strong>Free mode</strong> (comment &amp; review protection).</p>
        <?php endif; ?>
    <?php
    }

    /**
     * Render the comment/review protection checkbox (free tier).
     */
    function spamkill_settings_comment_protection_callback($args)
    {
        $options = get_option('spamkill_settings');
        $name = "spamkill_settings[" . esc_attr($args['label_for']) . "]";
    ?>
        <input type="checkbox" name="<?php echo esc_attr($name); ?>" value="1" <?php checked(isset($options[$args['label_for']])); ?> />
        <p class="description" style="display: inline-block;">
            Protect the WordPress comment form and WooCommerce product reviews from spam bots. Also blocks pingback/trackback spam and anonymous API comment submissions. Free — nothing to set up.<br>
            Submissions are screened through the SpamKill cloud (protect.spamkill.dev) before they reach your site — <a href="https://www.spamkill.co/privacy" target="_blank" rel="noopener">privacy policy</a>.
        </p>
    <?php
    }

    /**
     * Render the badge opt-in checkbox (free tier). Off by default —
     * wordpress.org requires explicit permission for frontend credit links.
     */
    function spamkill_settings_free_badge_callback($args)
    {
        $options = get_option('spamkill_settings');
        $name = "spamkill_settings[" . esc_attr($args['label_for']) . "]";
    ?>
        <input type="checkbox" name="<?php echo esc_attr($name); ?>" value="1" <?php checked(!empty($options[$args['label_for']])); ?> />
        <p class="description" style="display: inline-block;">
            Show a small &quot;Protected by SpamKill&quot; badge under protected forms. It helps other site owners discover the free plugin — thank you!
        </p>
    <?php
    }

    /**
     * Render Generic Form Protection Checkbox.
     */
    function spamkill_settings_form_protection_callback($args)
    {
        $check = 'activated';
        $name = "spamkill_settings[" . esc_attr($args['label_for']) . "]";
        $locked = SpamKill::is_free_mode();
        $usable = $args[$check] && !$locked;
        $disabled = $usable ? '' : 'disabled';
        $style = $usable ? "" : 'color:#ccc;';
    ?>
        <input type="checkbox" <?php echo esc_attr($disabled); ?> name="<?php echo esc_attr($name); ?>" value="1" <?php checked(isset($args['options'][$args['label_for']]) && $args[$check]); ?> />
        <p class="description" style="<?php echo esc_attr($style); ?> display: inline-block;">
            <?php echo esc_html($args['description']); ?>
            <?php if ($locked) : ?>
                <strong> — Pro feature.</strong>
                <?php if ($args['activated']) : ?>
                    <a href="<?php echo esc_url(SpamKill::upgrade_url('settings_page', $args['label_for'])); ?>" target="_blank" rel="noopener">Start Free Trial</a>
                <?php endif; ?>
            <?php endif; ?>
        </p>
    <?php
    }

    /**
     * Render Type Suggestion Checkbox.
     */
    function spamkill_settings_typo_suggestions_callback($args)
    {
        $options = get_option('spamkill_settings');
        $name = "spamkill_settings[" . esc_attr($args['label_for']) . "]";
    ?>
        <input type="checkbox" name="<?php echo esc_attr($name); ?>" value="1" <?php checked(isset($options[$args['label_for']])); ?> />
        <p class="description" style="display: inline-block;">
            Show corrective suggestions for common email typos (gmal.com, yaho.com, hotmaill.con) on protected forms.
        </p>
    <?php
    }

    /**
     * Render Enable any Protection Checkbox.
     */
    function spamkill_settings_enable_any_form_protection_callback($args)
    {
        $options = get_option('spamkill_settings');
        $name = "spamkill_settings[" . esc_attr($args['label_for']) . "]";
        $locked = SpamKill::is_free_mode();
    ?>
        <input type="checkbox" <?php echo $locked ? 'disabled' : ''; ?> name="<?php echo esc_attr($name); ?>" value="1" <?php checked(isset($options[$args['label_for']])); ?> />
        <p class="description" style="<?php echo $locked ? 'color:#ccc;' : ''; ?> display: inline-block;">
            Protect any custom or unsupported form on any post or page.
            <?php if ($locked) : ?><strong> — Pro feature.</strong><?php endif; ?>
        </p>
    <?php
    }

    /**
     * Render Enable Ajax Protection Checkbox.
     */
    function spamkill_settings_enable_ajax_protection_callback($args)
    {
        $options = get_option('spamkill_settings');
        $name = "spamkill_settings[" . esc_attr($args['label_for']) . "]";
        $locked = SpamKill::is_free_mode();
    ?>
        <input type="checkbox" <?php echo $locked ? 'disabled' : ''; ?> name="<?php echo esc_attr($name); ?>" value="1" <?php checked(isset($options[$args['label_for']])); ?> />
        <p class="description" style="<?php echo $locked ? 'color:#ccc;' : ''; ?> display: inline-block;">
            Protect forms loaded via AJAX — pop-ups and multi-step forms.
            <?php if ($locked) : ?><strong> — Pro feature.</strong><?php endif; ?>
        </p>
    <?php
    }

    /**
     * AJAX protection 'action' data
     */
    function spamkill_settings_ajax_action_details_callback($args)
    {
        $options = get_option('spamkill_settings');
    ?>
        <input class="regular-text" type="text" <?php echo SpamKill::is_free_mode() ? 'disabled' : ''; ?> name="spamkill_settings[<?php echo esc_attr($args['label_for']); ?>]" value="<?php echo isset($options[$args['label_for']]) ? esc_attr($options[$args['label_for']]) : ''; ?>">
        <p class="description">
            <?php esc_html_e('Enter AJAX actions data. format: action|emailfieldname e.g. action_one|email, action_two|customer_email', 'spamkill'); ?>
        </p>
    <?php
    }

    /**
     * Delete Settings.
     */
    static function delete_settings()
    {
        delete_option('spamkill_settings');
    }

    /**
     * Add the top level menu page.
     */
    function spamkill_options_page()
    {
        /**
         * No $position argument: WordPress appends the item to the end of
         * the menu. Position 2 used to sit it above Posts, ahead of every
         * core item, which the plugin review flagged as competing with
         * core rather than integrating with it. Omitting the argument also
         * avoids the collision an explicit integer risks: two plugins that
         * pick the same slot overwrite one another.
         *
         * The slug is unchanged, so existing admin.php?page=spamkill links
         * (notices, the welcome panel, upgrade CTAs) still resolve.
         */
        $this->page_hook_suffix = add_menu_page(
            'SpamKill: Configuration',
            'SpamKill',
            'manage_options',
            'spamkill',
            array($this, 'spamkill_options_page_html'),
            SPAMKILL_URI . 'images/spamkill-icon.png'
        );

        require_once(SPAMKILL_DIR . '/admin/components/run-troubleshooting-button.php');
        $this->run_troubleshooting_button = new SpamkillRunTroubleshootingButton($this->page_hook_suffix);
    }

    /**
     * Top level menu callback function
     */
    function spamkill_options_page_html()
    {
        // check user capabilities
        if (!current_user_can('manage_options')) {
            return;
        }

        // add error/update messages

        // check if the user have submitted the settings
        // WordPress will add the "settings-updated" $_GET parameter to the url
        if (isset($_GET['settings-updated'])) {
            // add settings saved message with the class of "updated"
            if (get_option('spamkill_cache_cleared')) {
                add_settings_error('spamkill_messages', 'spamkill_message', __('SpamKill Cache Cleared', 'spamkill'), 'updated');
                update_option('spamkill_cache_cleared', false);
            } else if (empty(get_settings_errors('spamkill_messages'))) {
                /**
                 * Only the generic confirmation when the save produced no
                 * specific verdict (key feedback comes from the sanitizer).
                 */
                add_settings_error('spamkill_messages', 'spamkill_message', __('Settings Saved', 'spamkill'), 'updated');
            }
        }

        // show error/update messages
        settings_errors('spamkill_messages');

        /**
         * SpamKill Tabs
         * - configuration
         * - troubleshooting
         */
        $active_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'configuration';

    ?>
        <div class="wrap">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>

            <?php SpamKillWelcome::render_panel(); ?>

            <h2 class="nav-tab-wrapper">
                <a href="?page=spamkill&tab=configuration" class="nav-tab <?php echo $active_tab == 'configuration' ? 'nav-tab-active' : ''; ?>">Configuration</a>
                <a href="?page=spamkill&tab=integrations" class="nav-tab <?php echo $active_tab == 'integrations' ? 'nav-tab-active' : ''; ?>">Integrations</a>
                <a href="?page=spamkill&tab=advanced" class="nav-tab <?php echo $active_tab == 'advanced' ? 'nav-tab-active' : ''; ?>">Advanced</a>
                <a href="?page=spamkill&tab=troubleshooting" class="nav-tab <?php echo $active_tab == 'troubleshooting' ? 'nav-tab-active' : ''; ?>">Troubleshooting</a>
            </h2>

            <?php if ('integrations' === $active_tab) $this->pro_activated_banner(); ?>

            <form action="options.php" method="post">
                <?php
                if ('configuration' === $active_tab) {
                    settings_fields('spamkill');

                    echo '<div style="display:none;" >';
                    do_settings_fields('spamkill', 'spamkill_settings_section');
                    echo '</div>';

                    echo '<div style="display:none;" >';
                    do_settings_fields('spamkill', 'spamkill_settings_advanced');
                    echo '</div>';

                    /**
                     * Status first, license key last: the first thing a
                     * free user sees must confirm value, not present a
                     * credential field they cannot fill. Skipped when the
                     * welcome panel is showing — it carries the same line.
                     */
                    if (!isset($_GET['spamkill_welcome'])) {
                        echo '<div style="border: 1px solid #c3c4c7; background: #fff; padding: 12px 16px; margin: 16px 0; max-width: 720px;">';
                        echo wp_kses_post(self::protection_status_html());
                        echo '</div>';
                    }

                    echo '<h2>Comment & Review Protection</h2>';
                    $this->spamkill_settings_free_callback();
                    echo '<table class="form-table" role="presentation">';
                    do_settings_fields('spamkill', 'spamkill_settings_free');
                    echo '</table>';

                    $this->free_mode_panel('configuration');

                    echo '<h2>License</h2>';
                    echo '<table class="form-table" role="presentation">';
                    do_settings_fields('spamkill', 'spamkill_settings_api');
                    echo '</table>';

                    submit_button('Save Settings');

                    echo '<hr />';
                    echo '<h2>SpamKill: Cache</h2>';
                    echo '<p>If you are having trouble displaying SpamKill protected forms OR your updated changes are not reflected on your pages, you may try deleting cache by clicking the button below.</p>';
                    echo '<input type="submit" name="submit[delete_spamkill_cache]" class="button button-secondary" value="Delete Cache" />';
                } else if ('integrations' === $active_tab) {
                    settings_fields('spamkill');

                    echo '<div style="display:none;" >';
                    do_settings_fields('spamkill', 'spamkill_settings_api');
                    echo '</div>';

                    echo '<div style="display:none;" >';
                    do_settings_fields('spamkill', 'spamkill_settings_free');
                    echo '</div>';

                    echo '<div style="display:none;" >';
                    do_settings_fields('spamkill', 'spamkill_settings_advanced');
                    echo '</div>';

                    $this->free_mode_panel('locked');

                    echo '<table class="form-table" role="presentation">';
                    do_settings_fields('spamkill', 'spamkill_settings_section');
                    echo '</table>';

                    $this->locked_tab_footer('integrations');
                } else if ('advanced' === $active_tab) {
                    settings_fields('spamkill');

                    echo '<div style="display:none;" >';
                    do_settings_fields('spamkill', 'spamkill_settings_api');
                    echo '</div>';

                    echo '<div style="display:none;" >';
                    do_settings_fields('spamkill', 'spamkill_settings_free');
                    echo '</div>';

                    echo '<div style="display:none;" >';
                    do_settings_fields('spamkill', 'spamkill_settings_section');
                    echo '</div>';

                    $this->free_mode_panel('locked');

                    echo '<table class="form-table" role="presentation">';
                    do_settings_fields('spamkill', 'spamkill_settings_advanced');
                    echo '</table>';

                    $this->locked_tab_footer('advanced');
                } else if ('troubleshooting' === $active_tab) {

                    /**
                     * Past API call counts table
                     */
                    global $spamkill_stats;
                    $counts = $spamkill_stats->get_past_week_counts();

                    $table = '<table class="widefat fixed stripped" cellspacing="0">';
                    $table .= '<thead>';
                    $table .= '<tr>';
                    $table .= '<th class="manage-column">';
                    $table .= 'Date';
                    $table .= '</th>';
                    $table .= '<th class="manage-column">';
                    $table .= 'Count';
                    $table .= '</th>';
                    $table .= '</tr>';
                    $table .= '</thead>';
                    $table .= '<tbody>';

                    foreach ($counts as $count) {
                        $table .= '<tr>';
                        $table .= '<td class="manage-column">';
                        $table .= esc_html($count['date']);
                        $table .= '</td>';
                        $table .= '<td class="manage-column">';
                        $table .= (int) ($count['count'] ? $count['count'] : 0);
                        $table .= '</td>';
                        $table .= '</tr>';
                    }

                    $table .= '</tbody>';
                    $table .= '</table>';

                    echo '<h2>API Calls Count</h2>';
                    echo wp_kses_post($table);
                    echo '<hr />';

                    /**
                     * The connectivity check makes live outbound requests
                     * (a cURL probe and an API POST), so run it only when the
                     * admin explicitly asks — not on every troubleshooting
                     * tab view.
                     */
                    echo '<h2>Connectivity Check</h2>';
                    /**
                     * Nonce-checked: this triggers live outbound requests, so
                     * it must not fire from a bare link an admin can be walked
                     * onto. The AJAX sibling in SpamKillAPI already requires a
                     * nonce for the same operation.
                     */
                    if (isset($_GET['spamkill_run_checks']) && check_admin_referer('spamkill_run_checks')) {
                        $this->spamkill_troubleshooting_info();
                    } else {
                        echo '<p>Check cURL availability and live connectivity to the SpamKill API. This sends an outbound request.</p>';
                        echo '<a href="' . esc_url(wp_nonce_url(add_query_arg('spamkill_run_checks', '1'), 'spamkill_run_checks')) . '" class="button button-secondary">Run connectivity check</a>';
                    }
                    echo '<hr />';
                    echo '<h2>Run API Calls</h2>';
                    echo '<button id="run_troubleshooting" class="button button-secondary">Run Troubleshooting</button>';
                    echo '<textarea id="troubleshooting-results"></textarea>';
                }
                ?>
            </form>
        </div>
<?php
    }

    /**
     * Post-activation banner on the Integrations tab: celebrate the
     * unlock and guide the customer to protection. Rendered outside the
     * settings <form> because it carries its own admin-post form.
     */
    private function pro_activated_banner()
    {
        if (SpamKill::is_free_mode()) return;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only banner state carried across our own redirect; the action that set it was nonce-checked.
        if (!isset($_GET['spamkill_pro_activated']) && !isset($_GET['spamkill_enabled_detected'])) return;

        echo '<div style="border: 1px solid #c3c4c7; border-left: 4px solid #00a32a; background: #fff; padding: 12px 16px; margin: 16px 0; max-width: 720px;">';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only; see above.
        if (isset($_GET['spamkill_enabled_detected'])) {
            /**
             * absint(), not (int) wp_unslash(): this is a count of builders
             * we just enabled, so it can never legitimately be negative, and
             * unslashing an integer is meaningless — no slash survives the
             * cast. Wrapping the superglobal in wp_unslash() also put a
             * non-sanitizing call between the cast and the input, which is
             * what WordPress.Security.ValidatedSanitizedInput flags.
             */
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only; see above.
            $enabled = absint($_GET['spamkill_enabled_detected']);
            if ($enabled > 0) {
                echo '<p style="margin: 0;"><strong>Done — protection is enabled for ' . esc_html(number_format_i18n($enabled)) . ' detected form builder' . ($enabled > 1 ? 's' : '') . '.</strong> Submit one of your forms in a private window to see it working.</p>';
            } else {
                echo '<p style="margin: 0;"><strong>No supported form builders were detected.</strong> Enable the integrations you need below — they apply as soon as you save.</p>';
            }
            echo '</div>';
            return;
        }

        $detected = $this->other_plugins->detected_builder_names();
        echo '<p style="margin: 0 0 8px;"><strong>SpamKill Pro is active.</strong></p>';
        if ($detected) {
            echo '<p style="margin: 0 0 8px;">We detected <strong>' . esc_html(implode(', ', $detected)) . '</strong> on this site — enable protection below, or in one click:</p>';
            echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post" style="margin: 0;">';
            echo '<input type="hidden" name="action" value="spamkill_enable_detected">';
            wp_nonce_field('spamkill_enable_detected');
            echo '<button type="submit" class="button button-primary">Enable protection for all detected builders</button>';
            echo '</form>';
        } else {
            echo '<p style="margin: 0;">Enable protection for your form builders below — each toggle applies as soon as you save.</p>';
        }
        echo '</div>';
    }

    /**
     * Whether any Pro-only setting was ever saved — distinguishes a
     * lapsed Pro customer (reassure: settings preserved) from a free
     * prospect (sell: protect your forms).
     */
    private function has_saved_pro_settings()
    {
        $options = get_option('spamkill_settings');
        if (!is_array($options)) return false;
        foreach ($options as $key => $value) {
            if (self::is_pro_setting($key)) return true;
        }
        return false;
    }

    /**
     * Bottom of a fully-locked tab: in free mode every visible control is
     * disabled, so a Save button would confirm a no-op ("Settings Saved"
     * for changing nothing reads as a bug). End in a conversion action
     * instead; paid mode keeps the normal Save.
     */
    private function locked_tab_footer($tab)
    {
        if (SpamKill::is_free_mode()) {
            echo '<p><a href="' . esc_url(SpamKill::upgrade_url('settings_page', $tab . '_bottom')) . '" target="_blank" rel="noopener" class="button button-primary">Start Free Trial</a></p>';
            return;
        }
        submit_button('Save Settings');
    }

    /**
     * One-line protection status: live / waiting / off, with the blocked
     * counts (SpamKillBlockedCounts) when there are any. Shared by the
     * welcome panel, the configuration tab and — without counts — the
     * dashboard widget.
     */
    public static function protection_status_html($with_counts = true, $on_settings_page = true)
    {
        $options = get_option('spamkill_settings');
        $protection_on = is_array($options) && isset($options['enable_comment_form_protection']);

        if (!$protection_on) {
            $action = $on_settings_page
                ? 'enable it below.'
                : 'enable it in <a href="' . esc_url(admin_url('admin.php?page=spamkill')) . '">SpamKill settings</a>.';
            return '<p style="margin: 0;"><span class="dashicons dashicons-warning" style="color: #dba617;"></span> Comment &amp; review protection is <strong>turned off</strong> — ' . $action . '</p>';
        }

        if (get_option('spamkill_comment_protect_live') === '1') {
            $html = '<p style="margin: 0;"><span class="dashicons dashicons-yes-alt" style="color: #00a32a;"></span> <strong>Live</strong> — your comment form is being served through SpamKill.';
        } else {
            $html = '<p style="margin: 0;"><span class="dashicons dashicons-clock" style="color: #2271b1;"></span> <strong>Active</strong> — protection finishes setting up the first time a visitor views a page with a comment form.';
        }

        if ($with_counts) {
            $html .= SpamKillBlockedCounts::status_counts_html();
        }

        return $html . '</p>';
    }

    /**
     * Permanent upsell panel / locked-feature banner on the settings page
     * (free mode only).
     */
    private function free_mode_panel($context)
    {
        if (!SpamKill::is_free_mode()) return;

        $upgrade_url = SpamKill::upgrade_url('settings_page', $context);
        $detected = $this->other_plugins->detected_builder_names();
        $detected_list = $detected ? implode(', ', $detected) : '';

        echo '<div style="border: 1px solid #c3c4c7; border-left: 4px solid #2271b1; background: #fff; padding: 12px 16px; margin: 16px 0; max-width: 720px;">';
        if ('configuration' === $context) {
            echo '<p style="margin: 0 0 8px;"><strong>You are using SpamKill Free</strong> — comment &amp; WooCommerce review protection is included.</p>';
            if ($detected) {
                echo '<p style="margin: 0 0 8px;">We found <strong>' . esc_html($detected_list) . '</strong> on this site — spam bots can still reach you through ' . (count($detected) > 1 ? 'those forms' : 'its forms') . '. SpamKill Pro stops them the same invisible way, with zero captchas.</p>';
            } else {
                echo '<p style="margin: 0 0 8px;">SpamKill Pro protects every supported form builder — Elementor, Divi, Gravity Forms, WPForms, Fluent Forms, Contact Form 7 and more — the same invisible way.</p>';
            }
            echo '<p style="margin: 0;"><a href="' . esc_url($upgrade_url) . '" target="_blank" rel="noopener" class="button button-primary">Start Free Trial</a> <span style="margin-left: 8px;">30 days, no card needed. Already have a license key? Paste it below and save.</span></p>';
        } else {
            if ($detected) {
                echo '<p style="margin: 0 0 8px;"><strong>We found ' . esc_html($detected_list) . ' on this site.</strong> ' . (count($detected) > 1 ? 'Their' : 'Its') . ' forms are not protected — SpamKill Pro stops spam on them with zero captchas, so real customers never get blocked.</p>';
            } else {
                echo '<p style="margin: 0 0 8px;"><strong>Protect every form on this site.</strong> Elementor, Divi, Gravity Forms, WPForms and ten more builders get the same invisible protection your comments already have.</p>';
            }
            if ($this->has_saved_pro_settings()) {
                echo '<p style="margin: 0 0 8px;">Your saved configuration is kept and will apply again as soon as a valid license key is entered.</p>';
            }
            echo '<p style="margin: 0;"><a href="' . esc_url($upgrade_url) . '" target="_blank" rel="noopener" class="button button-primary">Start Free Trial</a> <a href="' . esc_url(admin_url('admin.php?page=spamkill&tab=configuration')) . '" class="button" style="margin-left: 8px;">Enter license key</a></p>';
        }
        echo '</div>';
    }

    /**
     * SpamKill version information.
     */
    function footer_version($version)
    {
        $current_screen = get_current_screen();

        /**
         * If the current page is SpamKill admin page
         * then change the version.
         */
        if ('toplevel_page_spamkill' === $current_screen->id) {
            // wp_kses_post, not esc_html: core hands this filter markup when an update is pending (a linked "Get Version x"), and it must survive.
            $version = wp_kses_post('SpamKill Version: ' . SPAMKILL_VERSION . ' | WordPress ' . $version);
        }

        return $version;
    }

    /**
     * Display troubleshooting information
     */
    function spamkill_troubleshooting_info()
    {

        /**
         * Which HTTP transport WordPress has available. This used to fire its
         * own raw cURL request at the API, which duplicated the live
         * connectivity probe below and reached the network twice for one
         * answer. All the diagnostic needs is whether the transport exists —
         * whether it can actually reach us is what the probe below reports.
         */
        $curl_available = function_exists('curl_init') ? 'Yes' : 'No';
        echo '<h2>cURL Availability</h2><p>cURL available - ' . esc_html($curl_available) . '</p>';

        /**
         * Check SpamKill Connectivity
         */
        $remote = wp_remote_post(
            SPAMKILL_API_WPAPI_URL,
            SpamKillAPI::connectivity_probe_args('troubleshooting')
        );

        $spamkill_error_message = '';
        if (!is_wp_error($remote) && 200 === wp_remote_retrieve_response_code($remote)) {
            $spamkill_connectivity = true;
        } else if (is_wp_error($remote)) {
            $spamkill_error_message = $remote->get_error_message();
            $spamkill_connectivity = false;
        } else {
            $spamkill_connectivity = false;
        }

        $spamkill_connectivity = $spamkill_connectivity ? 'Yes' : 'No';
        echo '<h2>Connectivity</h2><p>SpamKill Connectivity - ' . esc_html($spamkill_connectivity) . '</p>';
        if ($spamkill_error_message !== '') {
            echo '<p style="color: red;"><b>Error Message</b>: ' . esc_html($spamkill_error_message) . '</p>';
        }
    }
}
