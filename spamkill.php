<?php

/**
 * Plugin Name:       SpamKill – Anti-Spam for Comments & Reviews for WooCommerce
 * Plugin URI:        https://www.spamkill.co
 * Description:       Free Akismet alternative: invisible anti-spam for comments & WooCommerce reviews. No CAPTCHA, no signup, no API key. Free for commercial sites.
 * Version:           3.0.1
 * Requires at least: 5.9
 * Requires PHP:      7.2
 * Author:            SpamKill
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       spamkill
 */

/**
 * Die if not defined ABSPATH.
 *
 * This has to sit above the defines and the re-entry bail-out below.
 * Those are executable statements, so a direct request to this file
 * would already have run them before a guard placed further down
 * could stop it.
 */
if (!defined('ABSPATH')) {
	die('-1');
}

if (defined('SPAMKILL_VERSION')) return;

/**
 * Useful Definitions.
 */
define('SPAMKILL_VERSION', '3.0.1');
define('SPAMKILL_DIR', __DIR__);
define('SPAMKILL_URI', plugin_dir_url(__FILE__));
define('SPAMKILL_BASE', plugin_basename(__FILE__));

define('SPAMKILL_VERIFY_URL', 'https://api.spamkill.dev/verifyapikey.php');
define('SPAMKILL_API_WPAPI_URL', 'https://api.spamkill.dev/wpjson.php?skipjs');
define('SPAMKILL_VERSION_URL', 'https://api.spamkill.dev/checkversion.php');
define('SPAMKILL_BLOCKED_COUNT_URL', 'https://console.spamkill.co/api/plugin/v1/blocked-count');
define('SPAMKILL_UPGRADE_URL', 'https://www.spamkill.co/small-business');

$spamkill_notice = [
	'protected' => '<div style="border: 1px solid green; padding: 10px 20px; display: block; border-radius: 10px; margin: 20px auto;" >Admin Notice: {{string}} (Admin notice is only visible to logged in admin users)</div>',
	'can_be_protected' => '<div style="border: 2px solid #dba617; padding: 10px 20px; display: block; border-radius: 10px; margin: 20px auto;" >Admin Notice: {{string}} (Admin notice is only visible to logged in admin users)</div>',
	'not_protected' => '<div style="border: 1px solid red; padding: 10px 20px; display: block; border-radius: 10px; margin: 20px auto;" >Admin Notice: {{string}} (Admin notice is only visible to logged in admin users)</div>',
];

/**
 * License mode (free/paid) and domain-key helpers.
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill-license.php');

/**
 * Installed plugin/theme detection.
 *
 * The class file must always be loaded: front-end builder integrations
 * (Divi, Elementor) and the activated_plugin hook in SpamKillFreemiumNotice
 * reference this class outside the admin, and the plugin has no autoloader.
 * Loading the file is cheap — it only defines a class. The expensive part is
 * constructing it, which SpamKillOtherPlugins::instance() defers and shares.
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill-other-plugins.php');

/**
 * Let's add a SpamKill Instance.
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill.php');
$spamkill = new SpamKill();

/**
 * Database Table Creation and Transactions.
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill-table.php');
$spamkill_table = new SpamKillTable();

/**
 * Settings Page.
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill-options.php');
$spamkill_settings = new SpamKill_Settings();

/**
 * Free-mode upgrade notice.
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill-freemium-notice.php');
$spamkill_freemium_notice = new SpamKillFreemiumNotice();

/**
 * First-run welcome (activation redirect + panel).
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill-welcome.php');
$spamkill_welcome = new SpamKillWelcome();

/**
 * Milestone review request (10 / 100 / 1,000 blocked).
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill-review-prompt.php');
$spamkill_review_prompt = new SpamKillReviewPrompt();

/**
 * Dashboard widget + Comments-screen counter.
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill-dashboard.php');
$spamkill_dashboard = new SpamKillDashboard();

/**
 * Local counters (API calls, blocked spam).
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill-stats.php');
$spamkill_stats = new SpamKillStats();

/**
 * The SpamKill cloud's blocked count for this site (Console API, fetched in
 * WP-Cron). Constructed unconditionally: the cron callback has to be
 * registered on wp-cron requests, not only in wp-admin.
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill-server-count.php');
$spamkill_server_count = new SpamKillServerCount();

/**
 * Wording for the two blocked counts (widget, status line, review prompt).
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill-blocked-counts.php');

/**
 * WordPress Native Comment Form Protection
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill-wp-comment-protect.php');
$spamkill_wp_comment_protector = new SpamKillWPCommentProtect();

/**
 * SpamKill WP AJAX API (troubleshooting — available in both modes).
 */
require_once(SPAMKILL_DIR . '/api/class-spamkill-api.php');
$spamkill_ajax_api = new SpamKillAPI();

/**
 * Pro-only subsystems: form-builder helpers, checkbox/AJAX/any-form
 * protection. A free install only needs comment/review protection —
 * don't load (and hook) the whole Pro stack on every request for it.
 * "This plugin slowed my site" is the top first-session uninstall
 * trigger on the shared hosting the free tier targets.
 */
if (SpamKill::is_paid_mode()) {
	/**
	 * SpamKill Plugin Helpers
	 */
	require_once(SPAMKILL_DIR . '/plugins/class-spamkill-plugins.php');
	$spamkill_plugin_helpers = new SpamKillPlugins();

	/**
	 * Forms Plugin Block Protection
	 */
	require_once(SPAMKILL_DIR . '/inc/class-spamkill-checkbox-protection.php');
	$spamkill_checkbox_protection = new SpamKillCheckboxProtection();

	/**
	 * SpamKill WP AJAX Form Protection
	 */
	require_once(SPAMKILL_DIR . '/inc/class-spamkill-ajax-protection.php');
	$spamkill_ajax_protection = new SpamKillAjaxProtection();

	/**
	 * SpamKill Any Form Protection
	 */
	require_once(SPAMKILL_DIR . '/inc/class-spamkill-any-form-protection.php');
	$spamkill_any_form = new SpamKillAnyFormProtection();

	/**
	 * Auto-protect known builder shortcodes placed in classic content
	 * (respecting each integration toggle).
	 */
	require_once(SPAMKILL_DIR . '/inc/class-spamkill-shortcode-protection.php');
	$spamkill_shortcode_protection = new SpamKillShortcodeProtection();
} else {
	/**
	 * The gate above also took away the yellow "this form is not protected —
	 * upgrade" hint, because every surface that emits it (blocks, classic
	 * shortcodes, Elementor, Divi, Bricks) ships inside the Pro stack. Free
	 * sites are the ones that hint is written for, so load those surfaces
	 * back — for admins only, on 'init', where the current user is known.
	 * Visitors still load nothing extra, which is what the gate was for.
	 */
	require_once(SPAMKILL_DIR . '/inc/class-spamkill-free-notices.php');
	add_action('init', array('SpamKillFreeNotices', 'load'));
}

/**
 * SpamKill POST Handler 
 */
require_once(SPAMKILL_DIR . '/inc/class-spamkill-request-handler.php');
$spamkill_request_handler = new SpamKillRequestHandler();

/**
 * On Uninstall
 * 
 * https://developer.wordpress.org/reference/functions/register_uninstall_hook/
 */
register_uninstall_hook(__FILE__, 'spamkill_uninstall');

function spamkill_uninstall()
{
	/**
	 * Options, the cache table and post meta are all per-site, so on a
	 * network install each site has to be cleaned in its own context —
	 * otherwise every subsite keeps its wp_N_spamkill table and options.
	 * User meta is global, so it is cleared once at the end.
	 */
	if (is_multisite()) {
		foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $blog_id) {
			switch_to_blog($blog_id);
			spamkill_uninstall_site();
			restore_current_blog();
		}
	} else {
		spamkill_uninstall_site();
	}

	wp_clear_scheduled_hook('spamkill_verify_key_event');

	// Global (network-wide) user meta.
	delete_metadata('user', 0, SpamKillReviewPrompt::DONE_META, '', true);
	delete_metadata('user', 0, SpamKillReviewPrompt::LATER_META, '', true);
	delete_metadata('user', 0, SpamKillReviewPrompt::LATER_TIME_META, '', true);
	delete_metadata('user', 0, SpamKillReviewPrompt::LATER_COUNT_META, '', true);
	delete_metadata('user', 0, SpamKillFreemiumNotice::SNOOZE_META, '', true);
	delete_metadata('user', 0, SpamKillFreemiumNotice::DISMISS_META, '', true);
	delete_metadata('user', 0, SpamKillDashboard::COMMENTS_DISMISS_META, '', true);
}

/**
 * Per-site teardown. Runs once per site, inside switch_to_blog() on a
 * network install.
 */
function spamkill_uninstall_site()
{
	/**
	 * Static calls on purpose — both methods are static and self-contained.
	 * Constructing either class here ran a constructor mid-uninstall:
	 * SpamKill_Settings registers admin hooks and can schedule a
	 * key-verification cron event (stranded on subsites, where the
	 * wp_clear_scheduled_hook() below never looks), and SpamKillTable can
	 * create the very table the next line drops.
	 */
	SpamKillTable::drop_table();
	SpamKill_Settings::delete_settings();

	/**
	 * Cron is per-site storage: a verify-key event scheduled during a
	 * subsite's normal operation lives in that subsite's cron option,
	 * where the network-level wp_clear_scheduled_hook() in
	 * spamkill_uninstall() (which runs in the initiating site's context)
	 * never looks. Clear it here, inside switch_to_blog().
	 */
	wp_clear_scheduled_hook('spamkill_verify_key_event');
	wp_clear_scheduled_hook(SpamKillServerCount::CRON_HOOK);

	delete_option('spamkill_comment_protect_live');
	delete_option(SpamKillStats::BLOCKED_TOTAL_OPTION);
	delete_option(SpamKillStats::BLOCKED_DAILY_OPTION);
	delete_option(SpamKillStats::INSTALLED_AT_OPTION);
	delete_option(SpamKillServerCount::LAST_GOOD_OPTION);
	delete_option(SpamKillFreemiumNotice::REARM_OPTION);
	delete_option('spamkill_admin_message');
	delete_option('spamkill_scripts');
	delete_option('spamkill_cache_cleared');
	delete_option('spamkill_verify_fail_count');
	delete_transient(SPAMKILL_VALID_API_KEY);
	// Named as well as swept below: the LIKE sweep only reaches the options table, not an external object cache.
	delete_transient(SpamKillServerCount::CACHE_TRANSIENT);
	delete_transient(SpamKillServerCount::BACKOFF_TRANSIENT);

	/**
	 * Sweep every remaining SpamKill transient. These use per-day /
	 * per-id / per-user keys generated at runtime — forms-version and
	 * remote-response caches, daily API counts, the rate-limit counters,
	 * notification-closed flags, the pro-activated hand-off and the
	 * activation-redirect flag — so a name-by-name delete_transient() list
	 * can't cover them. Clear both the value and timeout rows.
	 */
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- LIKE sweep over option_name has no API equivalent; runs once at uninstall, and the object cache is irrelevant to a teardown.
	$wpdb->query(
		"DELETE FROM $wpdb->options WHERE option_name LIKE '_transient_spamkill_%' OR option_name LIKE '_transient_timeout_spamkill_%'"
	);

	/**
	 * Post meta written by the any-form protection meta box. Without this,
	 * one row per opted-in post/page survives uninstall permanently.
	 */
	delete_metadata('post', 0, '_spamclean_any_form_key', '', true);
}

register_activation_hook(__FILE__, 'spamkill_activation');

/**
 * Options are per-site, so a network activation has to seed every site in
 * the network. WordPress passes $network_wide = true in that case; ignoring
 * it left every subsite with no spamkill_settings row at all, which reads as
 * "comment protection off" — the free tier's only feature, silently disabled
 * on every site but one.
 */
function spamkill_activation($network_wide = false)
{
	if (is_multisite() && $network_wide) {
		foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $blog_id) {
			switch_to_blog($blog_id);
			spamkill_activate_site();
			restore_current_blog();
		}
		return;
	}

	spamkill_activate_site();

	/**
	 * One-time welcome redirect; SpamKillWelcome::maybe_redirect consumes
	 * it on the next admin page load (and skips bulk/CLI activations).
	 * Single-site only — there is no one screen to redirect to after a
	 * network activation.
	 */
	set_transient(SpamKillWelcome::REDIRECT_TRANSIENT, 1, 60);
}

/**
 * Per-site activation work. Runs once per site, inside switch_to_blog() on a
 * network activation.
 */
function spamkill_activate_site()
{
	/**
	 * Fresh install: free-tier defaults — comment/review protection on.
	 * Existing installs keep whatever the site owner configured.
	 */
	if (get_option('spamkill_settings') === false) {
		add_option('spamkill_settings', array(
			'api_key' => '',
			'enable_comment_form_protection' => 1,
		));
	}

	/**
	 * Anchor for "blocked N spam attempts since <date>" displays.
	 * add_option is a no-op on reactivation, so the original date sticks.
	 */
	add_option(SpamKillStats::INSTALLED_AT_OPTION, time());

	SpamKill_Settings::validate_api_key();
}

/**
 * Seed sites created after a network activation. spamkill_activation() only
 * sees sites that exist at activation time; a site added later would start
 * with no spamkill_settings row at all, which reads as "comment protection
 * off" — the free tier's only feature, silently disabled on that site.
 */
add_action('wp_initialize_site', 'spamkill_initialize_new_site', 900);

function spamkill_initialize_new_site($new_site)
{
	if (!function_exists('is_plugin_active_for_network')) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if (!is_plugin_active_for_network(plugin_basename(__FILE__))) {
		return;
	}

	switch_to_blog($new_site->blog_id);
	spamkill_activate_site();
	restore_current_blog();
}
