<?php
if (!defined('ABSPATH')) {
    die('-1');
}

/**
 * First-run experience: a one-time redirect from activation to the
 * settings page topped with a "You're protected" panel, and the opt-in
 * ask for the frontend badge.
 */
class SpamKillWelcome
{
    const REDIRECT_TRANSIENT = 'spamkill_activation_redirect';

    function __construct()
    {
        add_action('admin_init', array($this, 'maybe_redirect'));
        add_action('admin_post_spamkill_enable_badge', array($this, 'enable_badge'));
    }

    /**
     * Redirect once after single-plugin activation. Never on bulk
     * activation, WP-CLI, or the network admin — forced redirects in
     * those contexts are a wordpress.org review flag.
     */
    function maybe_redirect()
    {
        if (!get_transient(self::REDIRECT_TRANSIENT)) return;

        /**
         * Deferrable contexts must NOT consume the one-time redirect:
         * admin_init also fires on admin-ajax.php (a Heartbeat ping from
         * another tab would silently eat the welcome) and for requests by
         * lower-capability users.
         */
        if (wp_doing_ajax()) return;
        if (!current_user_can('manage_options')) return;

        delete_transient(self::REDIRECT_TRANSIENT);

        /**
         * Deliberate skips consume the redirect so it can't fire on a
         * later, unrelated admin page load.
         */
        if (defined('WP_CLI') && WP_CLI) return;
        if (is_network_admin()) return;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence-only check on WordPress's own bulk-activation marker, used to suppress the welcome redirect.
        if (isset($_GET['activate-multi'])) return;

        wp_safe_redirect(admin_url('admin.php?page=spamkill&spamkill_welcome=1'));
        exit;
    }

    /**
     * One-click badge opt-in from the welcome panel.
     */
    function enable_badge()
    {
        check_admin_referer('spamkill_enable_badge');
        if (!current_user_can('manage_options')) {
            wp_die('-1');
        }

        $options = get_option('spamkill_settings');
        if (!is_array($options)) $options = array();
        $options['free_badge_enabled'] = 1;
        update_option('spamkill_settings', $options);

        wp_safe_redirect(admin_url('admin.php?page=spamkill&spamkill_welcome=1'));
        exit;
    }

    /**
     * The panel itself; rendered at the top of the settings page when
     * arriving via the activation redirect.
     */
    public static function render_panel()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence-only check on our own post-activation redirect marker; this method only renders, and manage_options is required below.
        if (!isset($_GET['spamkill_welcome'])) return;
        if (!current_user_can('manage_options')) return;

        $options = get_option('spamkill_settings');
        $badge_on = is_array($options) && !empty($options['free_badge_enabled']);
        $protection_on = is_array($options) && isset($options['enable_comment_form_protection']);
?>
        <div style="border: 1px solid #c3c4c7; border-left: 4px solid <?php echo $protection_on ? '#00a32a' : '#dba617'; ?>; background: #fff; padding: 16px 20px; margin: 16px 0; max-width: 720px;">
            <?php if ($protection_on) : ?>
                <h2 style="margin: 0 0 8px;">You're protected</h2>
                <p style="margin: 0 0 8px;">
                    SpamKill is now guarding your <strong>WordPress comments</strong> and
                    <strong>WooCommerce product reviews</strong> — free, with nothing to configure.
                    No captchas, no puzzles, nothing for your visitors to solve.
                </p>
            <?php else : ?>
                <h2 style="margin: 0 0 8px;">Welcome back to SpamKill</h2>
                <p style="margin: 0 0 8px;">
                    Comment &amp; review protection is currently turned off — re-enable it below and
                    SpamKill will guard your <strong>WordPress comments</strong> and
                    <strong>WooCommerce product reviews</strong> again, free.
                </p>
            <?php endif; ?>
            <?php echo wp_kses_post(SpamKill_Settings::protection_status_html()); ?>
            <?php if ($protection_on) : ?>
            <p style="margin: 8px 0 12px; color: #646970;">
                Want to see it working? Open one of your posts in a private/incognito window —
                logged-in admins always see the standard form, but your visitors get the protected version.
            </p>
            <?php endif; ?>
            <?php if ($badge_on) : ?>
                <p style="margin: 0 0 12px;"><span class="dashicons dashicons-heart" style="color: #d63638;"></span> Badge enabled — thank you for helping keep SpamKill free!</p>
            <?php else : ?>
                <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" style="margin: 0 0 12px;">
                    <input type="hidden" name="action" value="spamkill_enable_badge">
                    <?php wp_nonce_field('spamkill_enable_badge'); ?>
                    <button type="submit" class="button">Show the badge</button>
                    <span style="margin-left: 8px;">Help keep SpamKill free — show a small &quot;Protected by SpamKill&quot; badge under protected forms.</span>
                </form>
            <?php endif; ?>
            <?php if (SpamKill::is_free_mode()) : ?>
                <p style="margin: 0; border-top: 1px solid #f0f0f1; padding-top: 12px;">
                    Got contact or lead-gen forms too? SpamKill Pro protects Elementor, Divi, Gravity Forms,
                    WPForms and every other supported builder the same invisible way.
                    <a href="<?php echo esc_url(SpamKill::upgrade_url('welcome')); ?>" target="_blank" rel="noopener">Start a free 30-day trial</a> — no card needed.
                </p>
            <?php endif; ?>
        </div>
<?php
    }
}
