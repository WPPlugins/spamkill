<?php
if (!defined('ABSPATH')) {
    die('-1');
}

/**
 * Passive value display: a dashboard widget re-seen at every wp-admin
 * login, and a counter line on the Comments screen — the highest-intent
 * surface a comment-spam victim visits.
 */
class SpamKillDashboard
{
    const COMMENTS_DISMISS_META = 'spamkill_comments_notice_dismissed';

    /**
     * Memoized should_show() verdict for this request. The dismiss script is
     * attached on admin_enqueue_scripts and the notice is printed later on
     * admin_notices; deciding twice would let the two disagree, and the way
     * that shows up is a dismissible notice whose X silently does nothing.
     */
    private $show_comments_notice = null;

    function __construct()
    {
        add_action('wp_dashboard_setup', array($this, 'register_widget'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_comments_notice_script'));
        add_action('admin_notices', array($this, 'comments_screen_notice'));
        add_action('wp_ajax_spamkill_dismiss_comments_notice', array($this, 'ajax_dismiss'));
    }

    function register_widget()
    {
        if (!current_user_can('manage_options')) return;
        wp_add_dashboard_widget('spamkill_dashboard_widget', 'SpamKill', array($this, 'render_widget'));
    }

    function render_widget()
    {
        global $spamkill_review_prompt;

        echo wp_kses_post(SpamKillBlockedCounts::widget_html());
        echo wp_kses_post(SpamKill_Settings::protection_status_html(false, false));
?>
        <?php if ($spamkill_review_prompt instanceof SpamKillReviewPrompt && $spamkill_review_prompt->widget_link_due()) : ?>
            <p style="margin: 8px 0 0; color: #646970;">
                Enjoying SpamKill? <a href="<?php echo esc_url(SpamKillReviewPrompt::REVIEW_URL); ?>" target="_blank" rel="noopener">Leave a review on WordPress.org</a>.
            </p>
        <?php endif; ?>
        <?php if (SpamKill::is_free_mode()) : ?>
            <p style="margin: 12px 0 0; padding-top: 12px; border-top: 1px solid #f0f0f1;">
                Comments &amp; reviews are covered free.
                <a href="<?php echo esc_url(SpamKill::upgrade_url('dashboard_widget')); ?>" target="_blank" rel="noopener">Protect your other forms</a> — free 30-day trial.
            </p>
        <?php endif; ?>
<?php
    }

    /**
     * Whether the Comments-screen notice is due: only once there is a
     * number worth showing, permanently dismissible per user.
     */
    private function should_show_comments_notice()
    {
        if ($this->show_comments_notice !== null) return $this->show_comments_notice;

        $this->show_comments_notice = false;

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || 'edit-comments' !== $screen->id) return false;
        if (!current_user_can('manage_options')) return false;
        if (get_user_meta(get_current_user_id(), self::COMMENTS_DISMISS_META, true)) return false;
        if (SpamKillStats::get_blocked_total() < 1) return false;

        $this->show_comments_notice = true;
        return true;
    }

    /**
     * The notice's dismiss handler, attached to jquery rather than printed
     * as a tag next to the markup.
     *
     * Position does not matter here: the handler is delegated from document,
     * so it binds whether it runs in the admin head or the footer, and it
     * keeps working against the .notice-dismiss button that WordPress only
     * injects after DOM ready.
     */
    function enqueue_comments_notice_script()
    {
        if (!$this->should_show_comments_notice()) return;

        wp_enqueue_script('jquery');
        wp_add_inline_script('jquery', sprintf(
            'jQuery(function($) {
    $(document).on("click", ".spamkill-comments-notice .notice-dismiss", function() {
        $.post(ajaxurl, { action: "spamkill_dismiss_comments_notice", _wpnonce: %s });
    });
});',
            wp_json_encode(wp_create_nonce('spamkill_dismiss_comments_notice'))
        ));
    }

    /**
     * Contextual proof on the Comments screen.
     */
    function comments_screen_notice()
    {
        if (!$this->should_show_comments_notice()) return;

        $total = SpamKillStats::get_blocked_total();
        $week  = SpamKillStats::get_blocked_week();
?>
        <div class="notice notice-info is-dismissible spamkill-comments-notice">
            <p>
                <strong>SpamKill</strong> has blocked <?php echo esc_html(number_format_i18n($total)); ?> spam comment attempts<?php echo $week > 0 ? esc_html(' (' . number_format_i18n($week) . ' this week)') : ''; ?> — they never reached this screen.
            </p>
        </div>
<?php
    }

    function ajax_dismiss()
    {
        check_ajax_referer('spamkill_dismiss_comments_notice');

        $user_id = get_current_user_id();
        if (!$user_id || !current_user_can('manage_options')) {
            wp_send_json_error();
        }

        update_user_meta($user_id, self::COMMENTS_DISMISS_META, 1);
        wp_send_json_success();
    }
}
