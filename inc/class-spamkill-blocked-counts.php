<?php
if (!defined('ABSPATH')) {
    die('-1');
}

/**
 * The two blocked counts, worded the way the admin surfaces print them.
 *
 * The SpamKill cloud's number (SpamKillServerCount, a bracketed floor) and
 * the plugin's own counter (SpamKillStats, exact) count different things —
 * spam stopped at the proxy vs bots that skipped the form — so they are
 * shown side by side rather than added into one falsely precise figure.
 * Only the review-prompt milestones use the sum, as a lower bound.
 *
 * Everything returned is already escaped: each number and phrase goes
 * through esc_html() where it is built. Callers still wrap the echo in
 * wp_kses_post() so the escaping is visible at the output line too.
 */
class SpamKillBlockedCounts
{
    const SERVER_PHRASE = "spam attempts stopped by SpamKill's advanced bot detection";

    const STYLE_NUMBER = 'font-size: 28px; line-height: 1.2; margin: 0; font-weight: 600;';
    const STYLE_NOTE   = 'margin: 4px 0 12px; color: #646970;';

    /**
     * Lower bound on everything blocked, for the review-prompt milestones.
     * Both terms are lower bounds of disjoint sets, so the sum is one too;
     * a server floor of 0 ("fewer than 100") adds nothing.
     */
    public static function combined_minimum()
    {
        return (int) SpamKillServerCount::get_floor() + SpamKillStats::get_blocked_total();
    }

    /**
     * The dashboard widget's number block. Any answer from the server leads,
     * "<100" included — always true, and it reads better than a
     * single-digit local count. Only with no answer at all (fresh install,
     * localhost, API down) does the local count stand alone.
     */
    public static function widget_html()
    {
        $floor = SpamKillServerCount::get_floor();
        $total = SpamKillStats::get_blocked_total();

        if ($floor === null && $total < 1) {
            return self::note(esc_html('SpamKill is screening your forms — your numbers will show here as spam comes in.'));
        }

        if ($floor === null) {
            return self::number(esc_html(number_format_i18n($total))) . self::note(self::local_since($total));
        }

        $html = self::number(self::server_number($floor)) . self::note(esc_html(self::SERVER_PHRASE));
        if ($total > 0) {
            $html .= self::note('+ ' . esc_html(number_format_i18n($total)) . ' ' . self::local_since($total));
        }
        return $html;
    }

    /**
     * The counts the settings status line appends after Live/Active, with a
     * leading space; '' when there is nothing to report.
     */
    public static function status_counts_html()
    {
        $floor = SpamKillServerCount::get_floor();
        $total = SpamKillStats::get_blocked_total();

        $local = '';
        if ($total > 0) {
            $week  = SpamKillStats::get_blocked_week();
            $local = '<strong>' . esc_html(number_format_i18n($total)) . '</strong> '
                . esc_html(self::local_noun($total) . ' blocked on this site')
                . ($week > 0 ? esc_html(' (' . number_format_i18n($week) . ' this week)') : '');
        }

        if ($floor !== null) {
            return ' <strong>' . self::server_number($floor) . '</strong> ' . esc_html(self::SERVER_PHRASE)
                . ($local !== '' ? ', plus ' . $local : '') . '.';
        }

        return $local !== '' ? ' ' . $local . '.' : '';
    }

    /**
     * The review prompt's opening sentence. Unlike the widget, a review ask
     * leads with a real count, so "<100" stays out of it (headline_floor()).
     */
    public static function review_sentence()
    {
        $floor = SpamKillServerCount::headline_floor();
        $total = SpamKillStats::get_blocked_total();
        $local = esc_html(number_format_i18n($total) . ' ' . self::local_noun($total));

        if ($floor === null) {
            return 'SpamKill has blocked ' . $local . ' on your site.';
        }
        if ($total > 0) {
            return 'SpamKill has stopped ' . self::server_number($floor) . ' spam attempts and blocked ' . $local . ' on your site.';
        }
        return 'SpamKill has stopped ' . self::server_number($floor) . ' spam attempts on your site.';
    }

    /**
     * "1,000+", or "<100" for a floor of 0 — built from the validated floor,
     * never from the API's own label.
     */
    private static function server_number($floor)
    {
        if ($floor < 100) return esc_html('<100');
        return esc_html(number_format_i18n($floor)) . '+';
    }

    private static function local_noun($count)
    {
        return 1 === $count ? 'direct bot attack' : 'direct bot attacks';
    }

    /** "direct bot attacks blocked on this site since Sep 1, 2026 — 4 this week", escaped. */
    private static function local_since($total)
    {
        $text = self::local_noun($total) . ' blocked on this site since '
            . date_i18n(get_option('date_format'), SpamKillStats::get_installed_at());

        $week = SpamKillStats::get_blocked_week();
        if ($week > 0) {
            $text .= ' — ' . number_format_i18n($week) . ' this week';
        }
        return esc_html($text);
    }

    private static function number($escaped)
    {
        return '<p style="' . self::STYLE_NUMBER . '">' . $escaped . '</p>';
    }

    private static function note($escaped)
    {
        return '<p style="' . self::STYLE_NOTE . '">' . $escaped . '</p>';
    }
}
