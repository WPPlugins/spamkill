<?php
if (!defined('ABSPATH')) {
    die('-1');
}

/**
 * Free-mode upgrade notice (wp-admin).
 *
 * Shown on the Plugins screen only — the SpamKill settings page carries its
 * own permanent upsell panel instead of a stacked notice. The native X
 * snoozes the notice for 30 days; the "don't show this again" link dismisses
 * it permanently. Both are stored per-user in user meta.
 */
class SpamKillFreemiumNotice
{
    const SNOOZE_META  = 'spamkill_upsell_snooze_until';
    const DISMISS_META = 'spamkill_upsell_dismissed';
    const SNOOZE_DAYS  = 30;

    /**
     * "You recently activated X" stops being true: cap the personalized
     * pitch to two weeks (and to builders still active).
     */
    const REARM_MAX_AGE_DAYS = 14;

    /**
     * Site option recording the most recent supported form builder
     * activated while in free mode — the single strongest upsell moment.
     * A re-arm event newer than a user's snooze overrides the snooze
     * (never the permanent dismissal).
     */
    const REARM_OPTION = 'spamkill_upsell_rearm';

    /**
     * Memoized should_show() verdict for this request. The dismiss handlers
     * are attached on admin_enqueue_scripts and the notice is printed later
     * on admin_notices; one verdict keeps them from disagreeing, which would
     * surface as a "don't show this again" link that does nothing.
     */
    private $show = null;

    function __construct()
    {
        add_action('admin_enqueue_scripts', array($this, 'enqueue_notice_script'));
        add_action('admin_notices', array($this, 'maybe_show_notice'));
        add_action('wp_ajax_spamkill_dismiss_upsell', array($this, 'ajax_dismiss'));
        add_action('activated_plugin', array($this, 'maybe_rearm'));
    }

    function maybe_rearm($plugin_file)
    {
        if (!SpamKill::is_free_mode()) return;

        $builder = SpamKillOtherPlugins::builder_name_for_file($plugin_file);
        if (!$builder) return;

        update_option(self::REARM_OPTION, array('name' => $builder, 'file' => $plugin_file, 'time' => time()), false);
    }

    private function rearm_event()
    {
        $rearm = get_option(self::REARM_OPTION);
        if (!is_array($rearm) || empty($rearm['name']) || empty($rearm['time'])) return null;

        if ((int) $rearm['time'] < time() - self::REARM_MAX_AGE_DAYS * DAY_IN_SECONDS) return null;

        // Never name a builder the user has since deactivated or deleted.
        if (!empty($rearm['file']) && function_exists('is_plugin_active') && !is_plugin_active($rearm['file'])) return null;

        return $rearm;
    }

    private function should_show()
    {
        if ($this->show !== null) return $this->show;

        $this->show = $this->evaluate_should_show();
        return $this->show;
    }

    private function evaluate_should_show()
    {
        if (!SpamKill::is_free_mode()) return false;
        if (!current_user_can('manage_options')) return false;

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || 'plugins' !== $screen->id) return false;

        $user_id = get_current_user_id();
        if (get_user_meta($user_id, self::DISMISS_META, true)) return false;

        $snooze_until = (int) get_user_meta($user_id, self::SNOOZE_META, true);
        if ($snooze_until > time() && !$this->rearm_overrides_snooze($snooze_until)) return false;

        /**
         * Never stack two SpamKill banners on the Plugins screen — when
         * the milestone review prompt is due, it wins this page load (the
         * upsell returns on the next visit; no state is consumed).
         */
        global $spamkill_review_prompt;
        if ($spamkill_review_prompt instanceof SpamKillReviewPrompt && $spamkill_review_prompt->should_show()) {
            return false;
        }

        return true;
    }

    /**
     * A builder activated after the snooze started is new information the
     * snooze never saw. Snoozing again after the re-armed notice silences
     * it as usual (the new snooze starts after the event).
     */
    private function rearm_overrides_snooze($snooze_until)
    {
        $rearm = $this->rearm_event();
        if (!$rearm) return false;

        $snooze_started = $snooze_until - self::SNOOZE_DAYS * DAY_IN_SECONDS;
        return (int) $rearm['time'] > $snooze_started;
    }

    /**
     * The notice's dismiss handlers, attached to jquery rather than printed
     * as a tag next to the markup. Both are delegated from document, so head
     * or footer placement works either way — and the X (.notice-dismiss) is
     * injected by WordPress after DOM ready, which delegation was already
     * required for.
     */
    function enqueue_notice_script()
    {
        if (!$this->should_show()) return;

        wp_enqueue_script('jquery');
        wp_add_inline_script('jquery', sprintf(
            'jQuery(function($) {
    function spamkillDismissUpsell(forever) {
        $.post(ajaxurl, { action: "spamkill_dismiss_upsell", forever: forever ? 1 : 0, _wpnonce: %s });
    }
    $(document).on("click", ".spamkill-freemium-notice .notice-dismiss", function() {
        spamkillDismissUpsell(false);
    });
    $(document).on("click", ".spamkill-freemium-notice .spamkill-upsell-dismiss-forever", function(e) {
        e.preventDefault();
        spamkillDismissUpsell(true);
        $(this).closest(".spamkill-freemium-notice").fadeOut();
    });
});',
            wp_json_encode(wp_create_nonce('spamkill_dismiss_upsell'))
        ));
    }

    function maybe_show_notice()
    {
        if (!$this->should_show()) return;

        $settings_url = admin_url('admin.php?page=spamkill&tab=configuration');
        $upgrade_url  = SpamKill::upgrade_url('admin_notice');

        $blocked = SpamKillStats::get_blocked_total();
        if ($blocked > 0) {
            $lead = '<strong>SpamKill Free</strong> has blocked ' . number_format_i18n($blocked) . ' spam attempts on your comment &amp; review forms.';
        } else {
            $lead = '<strong>SpamKill Free</strong> is guarding your comment and WooCommerce review forms.';
        }

        $rearm = $this->rearm_event();
        if ($rearm) {
            $pitch = 'You recently activated <strong>' . esc_html($rearm['name']) . '</strong> — SpamKill Free doesn\'t cover it. Pro protects it the same invisible, captcha-free way.';
        } else {
            $pitch = 'Spam bots can still reach you through Elementor, Divi, Gravity Forms, WPForms and other form builders — Pro covers them all.';
        }
?>
        <div class="notice notice-info is-dismissible spamkill-freemium-notice">
            <p>
                <?php echo wp_kses_post($lead); ?>
                <?php echo wp_kses_post($pitch); ?>
                &nbsp;<a href="<?php echo esc_url($upgrade_url); ?>" target="_blank" rel="noopener"><strong>Start Free Trial</strong></a> |
                <a href="<?php echo esc_url($settings_url); ?>">Enter license key</a> |
                <a href="#" class="spamkill-upsell-dismiss-forever">Don't show this again</a>
            </p>
        </div>
<?php
    }

    function ajax_dismiss()
    {
        check_ajax_referer('spamkill_dismiss_upsell');

        $user_id = get_current_user_id();
        if (!$user_id || !current_user_can('manage_options')) {
            wp_send_json_error();
        }

        if (!empty($_POST['forever'])) {
            update_user_meta($user_id, self::DISMISS_META, 1);
        } else {
            update_user_meta($user_id, self::SNOOZE_META, time() + self::SNOOZE_DAYS * DAY_IN_SECONDS);
        }
        wp_send_json_success();
    }
}
