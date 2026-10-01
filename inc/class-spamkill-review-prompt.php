<?php
if (!defined('ABSPATH')) {
    die('-1');
}

/**
 * Milestone-triggered review request. Fires when the blocked counts
 * prove real value (50 blocks — the SpamKill cloud's floor plus the local
 * counter, see SpamKillBlockedCounts::combined_minimum()), and exactly
 * once more at 500 for users who chose "maybe later". Never on a timer;
 * "I already did" and a completed review silence it permanently.
 * Per-user state.
 */
class SpamKillReviewPrompt
{
    const DONE_META  = 'spamkill_review_done';
    const LATER_META = 'spamkill_review_later_stage';

    const REVIEW_URL = 'https://wordpress.org/support/plugin/spamkill/reviews/#new-post';

    private static $milestones = array(50, 500);

    /**
     * Memoized should_show() verdict for this request.
     *
     * Three callers now ask within one page load — the script attach on
     * admin_enqueue_scripts, the render on admin_notices, and
     * SpamKillFreemiumNotice, which stands down when this prompt is due.
     * They must all get the same answer: if the script and the notice
     * disagreed, the buttons would render and do nothing.
     */
    private $show = null;

    function __construct()
    {
        add_action('admin_enqueue_scripts', array($this, 'enqueue_notice_script'));
        add_action('admin_notices', array($this, 'maybe_show'));
        add_action('wp_ajax_spamkill_review_prompt', array($this, 'ajax_respond'));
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
        if (!$screen || !in_array($screen->id, array('plugins', 'toplevel_page_spamkill'), true)) return false;

        $user_id = get_current_user_id();
        if (get_user_meta($user_id, self::DONE_META, true)) return false;

        $stage = $this->current_stage();
        if ($stage === 0) return false;

        /**
         * "Maybe later" (and the native X) record the stage they were
         * shown at — the prompt only returns when the next milestone
         * is reached, never on a timer.
         */
        $later_stage = (int) get_user_meta($user_id, self::LATER_META, true);
        return $stage > $later_stage;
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
                If it's saved you some cleanup time, a quick review helps other site owners find the free plugin.
            </p>
            <p>
                <a href="<?php echo esc_url(self::REVIEW_URL); ?>" target="_blank" rel="noopener" class="button button-primary spamkill-review-respond" data-response="done">OK, you deserve it</a>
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
        } else {
            update_user_meta($user_id, self::LATER_META, $this->current_stage());
        }
        wp_send_json_success();
    }
}
