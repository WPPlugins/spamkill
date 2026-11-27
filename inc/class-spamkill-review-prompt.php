<?php
if (!defined('ABSPATH')) {
    die('-1');
}

/**
 * Milestone-triggered review request. Fires when the blocked counts
 * prove real value (10, 100 and 1,000 blocks — the SpamKill cloud's floor
 * plus the local counter, see SpamKillBlockedCounts::combined_minimum()),
 * and never in the first week after install. "Maybe later" and the X hide
 * it until the next milestone, with at most one repeat 30 days later at
 * the same one; "I already did" and a completed review silence it
 * permanently. Per-user state. Dismissible, shown sparingly, never
 * rewarded (wordpress.org guidelines 9 and 11).
 */
class SpamKillReviewPrompt
{
    const DONE_META        = 'spamkill_review_done';
    const LATER_META       = 'spamkill_review_later_stage';
    const LATER_TIME_META  = 'spamkill_review_later_time';
    const LATER_COUNT_META = 'spamkill_review_later_count';

    const REVIEW_URL = 'https://wordpress.org/support/plugin/spamkill/reviews/#new-post';

    const MIN_DAYS_INSTALLED    = 7;
    const REPEAT_AFTER_DAYS     = 30;
    const MAX_REPEATS_PER_STAGE = 1;

    private static $milestones = array(10, 100, 1000);
    private static $screens    = array('dashboard', 'plugins', 'toplevel_page_spamkill');

    /**
     * Memoized should_show() verdict for this request.
     *
     * Four callers now ask within one page load — the script attach on
     * admin_enqueue_scripts, the render on admin_notices,
     * SpamKillFreemiumNotice, which stands down when this prompt is due,
     * and the dashboard widget, which drops its own review line while this
     * prompt is up. They must all get the same answer: if the script and
     * the notice disagreed, the buttons would render and do nothing.
     */
    private $show = null;

    function __construct()
    {
        add_action('admin_enqueue_scripts', array($this, 'enqueue_notice_script'));
        add_action('admin_notices', array($this, 'maybe_show'));
        add_action('wp_ajax_spamkill_review_prompt', array($this, 'ajax_respond'));
        add_filter('plugin_row_meta', array($this, 'plugin_row_meta'), 10, 2);
    }

    /**
     * Highest milestone the blocked counts have reached: 0 = none yet.
     */
    private function current_stage()
    {
        $blocked = SpamKillBlockedCounts::combined_minimum();
        $stage = 0;
        foreach (self::$milestones as $i => $milestone) {
            if ($blocked >= $milestone) $stage = $i + 1;
        }
        return $stage;
    }

    public function should_show()
    {
        if ($this->show !== null) return $this->show;

        $this->show = $this->evaluate_should_show();
        return $this->show;
    }

    private function evaluate_should_show()
    {
        if (!current_user_can('manage_options')) return false;

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || !in_array($screen->id, self::$screens, true)) return false;

        /**
         * Never in the first week. get_installed_at() backfills "now" on
         * installs that predate the option, so there the week starts from
         * the first check.
         */
        if ((time() - SpamKillStats::get_installed_at()) < self::MIN_DAYS_INSTALLED * DAY_IN_SECONDS) return false;

        $user_id = get_current_user_id();
        if (get_user_meta($user_id, self::DONE_META, true)) return false;

        $stage = $this->current_stage();
        if ($stage === 0) return false;

        /**
         * "Maybe later" (and the native X) record the stage they were
         * shown at. The next milestone brings the prompt back; the same
         * milestone gets one repeat, once 30 days have passed.
         */
        $later_stage = (int) get_user_meta($user_id, self::LATER_META, true);
        if ($stage > $later_stage) return true;

        $later_time  = (int) get_user_meta($user_id, self::LATER_TIME_META, true);
        $later_count = (int) get_user_meta($user_id, self::LATER_COUNT_META, true);
        return $later_count < self::MAX_REPEATS_PER_STAGE
            && (time() - $later_time) > self::REPEAT_AFTER_DAYS * DAY_IN_SECONDS;
    }

    /**
     * Whether the dashboard widget may carry its quiet "Leave a review"
     * line: from the first milestone on, never for a user who has already
     * reviewed, and never on a load where this prompt is showing — so the
     * Dashboard asks at most once.
     */
    public function widget_link_due()
    {
        if ($this->current_stage() === 0) return false;
        if (get_user_meta(get_current_user_id(), self::DONE_META, true)) return false;
        return !$this->should_show();
    }

    /**
     * The prompt's button handlers, attached to jquery rather than printed
     * as a tag next to the markup. Both handlers are delegated from
     * document, so head or footer placement works either way — and the X
     * (.notice-dismiss) is injected by WordPress after DOM ready, which
     * delegation was already required for.
     */
    function enqueue_notice_script()
    {
        if (!$this->should_show()) return;

        wp_enqueue_script('jquery');
        wp_add_inline_script('jquery', sprintf(
            'jQuery(function($) {
    function spamkillReviewRespond(response) {
        $.post(ajaxurl, { action: "spamkill_review_prompt", response: response, _wpnonce: %s });
    }
    $(document).on("click", ".spamkill-review-notice .spamkill-review-respond", function(e) {
        if (!$(this).attr("href") || $(this).attr("href") === "#") e.preventDefault();
        spamkillReviewRespond($(this).data("response"));
        $(this).closest(".spamkill-review-notice").fadeOut();
    });
    $(document).on("click", ".spamkill-review-notice .notice-dismiss", function() {
        spamkillReviewRespond("later");
    });
});',
            wp_json_encode(wp_create_nonce('spamkill_review_prompt'))
        ));
    }

    function maybe_show()
    {
        if (!$this->should_show()) return;
?>
        <div class="notice notice-info is-dismissible spamkill-review-notice">
            <p>
                <strong><?php echo wp_kses_post(SpamKillBlockedCounts::review_sentence()); ?></strong>
                If that has saved you some cleanup time, an honest review on WordPress.org helps other site owners find the free plugin.
            </p>
            <p>
                <a href="<?php echo esc_url(self::REVIEW_URL); ?>" target="_blank" rel="noopener" class="button button-primary spamkill-review-respond" data-response="done">Sure, I'll leave a review</a>
                <a href="#" class="button spamkill-review-respond" data-response="later" style="margin-left: 4px;">Maybe later</a>
                <a href="#" class="spamkill-review-respond" data-response="done" style="margin-left: 8px;">I already did</a>
            </p>
        </div>
<?php
    }

    function ajax_respond()
    {
        check_ajax_referer('spamkill_review_prompt');

        $user_id = get_current_user_id();
        if (!$user_id || !current_user_can('manage_options')) {
            wp_send_json_error();
        }

        $response = isset($_POST['response']) ? sanitize_key(wp_unslash($_POST['response'])) : '';
        if ($response === 'done') {
            update_user_meta($user_id, self::DONE_META, 1);
            wp_send_json_success();
        }

        /**
         * "Later" at the stage already on record spends the one repeat;
         * at a new stage the repeat budget starts over.
         */
        $stage       = $this->current_stage();
        $later_stage = (int) get_user_meta($user_id, self::LATER_META, true);
        $later_count = ($stage === $later_stage) ? (int) get_user_meta($user_id, self::LATER_COUNT_META, true) + 1 : 0;

        update_user_meta($user_id, self::LATER_META, $stage);
        update_user_meta($user_id, self::LATER_TIME_META, time());
        update_user_meta($user_id, self::LATER_COUNT_META, $later_count);
        wp_send_json_success();
    }

    /**
     * "Leave a review" link in the plugin's row on the Plugins screen.
     */
    function plugin_row_meta($links, $file)
    {
        if ($file !== SPAMKILL_BASE) return $links;
        $links[] = '<a href="' . esc_url(self::REVIEW_URL) . '" target="_blank" rel="noopener">Leave a review</a>';
        return $links;
    }
}
