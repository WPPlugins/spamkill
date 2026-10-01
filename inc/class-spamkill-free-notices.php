<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * Free-mode "this form is not protected" surfaces.
 *
 * spamkill.php loads the Pro stack only in paid mode, because a free install
 * needs comment/review protection and nothing else, and hooking the whole
 * stack on every request is what makes people uninstall on shared hosting.
 *
 * But the classes that emit SpamKill::builder_not_protected_notice() — the
 * yellow hint an admin sees under an unprotected builder form — all live
 * inside that stack. Gating them on the licence therefore took the hint away
 * from exactly the sites it is written for: free ones. TESTING.md F7 asserts
 * it, and it could not pass.
 *
 * This loads just those surfaces, and only for a user who can see what they
 * produce. The hint is admin-only at every emitter, so a visitor on a free
 * install still loads nothing extra and the reason for the original gate
 * survives intact.
 *
 * @since 2.3.1
 */
class SpamKillFreeNotices
{
    /**
     * Constructed surfaces. Held so an instance that registered no hooks
     * (its builder isn't active) is not collected mid-request.
     */
    private static $instances = array();

    /**
     * Notice-emitting surface file => class. Every placement route an
     * unprotected builder form can arrive by:
     *
     *   Gutenberg block    SpamKillCheckboxProtection
     *   classic shortcode  SpamKillShortcodeProtection
     *   Elementor widget   SpamKillElementor
     *   Divi / Bloom       SpamKillDivi
     *   Bricks             SpamKillBricks
     *   Thrive Leads       SpamKillThrive
     *
     * Paths are derived from this file's own location rather than
     * SPAMKILL_DIR so the registry can be checked without booting the plugin.
     * SpamKillFreeNoticesTest re-derives this list from the source and fails
     * if a further emitter is ever added without being registered here.
     */
    public static function surfaces()
    {
        $root = dirname(__DIR__);

        return array(
            $root . '/inc/class-spamkill-checkbox-protection.php'  => 'SpamKillCheckboxProtection',
            $root . '/inc/class-spamkill-shortcode-protection.php' => 'SpamKillShortcodeProtection',
            $root . '/plugins/class-spamkill-bricks.php'           => 'SpamKillBricks',
            $root . '/plugins/class-spamkill-divi.php'             => 'SpamKillDivi',
            $root . '/plugins/class-spamkill-elementor.php'        => 'SpamKillElementor',
            $root . '/plugins/class-spamkill-thrive.php'           => 'SpamKillThrive',
        );
    }

    /**
     * Construct the surfaces for the current user. Returns the class names
     * loaded, empty for anyone who would not be shown a notice.
     *
     * Must run on 'init' or later: current_user_can() is not usable while
     * plugins load — the current user is set up immediately before the init
     * action fires. Every hook these constructors register (render_block,
     * pre_do_shortcode_tag, the_content, elementor/widget/render_content,
     * bricks/frontend/render_data) fires during rendering, so init is early
     * enough for all of them.
     */
    public static function load()
    {
        if (!current_user_can('manage_options')) return array();

        $loaded = array();

        foreach (self::surfaces() as $file => $class) {
            require_once($file);
            self::$instances[] = new $class();
            $loaded[] = $class;
        }

        return $loaded;
    }
}
