<?php
if (!defined('ABSPATH')) {
    die('-1');
}

/**
 * Local counters: daily API call counts (troubleshooting) and
 * blocked-spam counts (value display, review/upgrade prompts).
 *
 * The API call counts were previously part of SpamKillUpdater; they moved
 * here when the self-hosted updater was removed for wordpress.org
 * distribution.
 */
class SpamKillStats
{
    /**
     * Lifetime blocked-spam total. Non-autoloaded (it changes on every
     * anonymous blocked request — autoloading would churn the alloptions
     * cache under a spam flood; it is only read on admin screens).
     * Persistent — never a transient, the lifetime number must survive.
     */
    const BLOCKED_TOTAL_OPTION = 'spamkill_blocked_total';

    /**
     * Per-day blocked counts, a single option holding a date => count map
     * pruned on write. Powers the "N this week" trend.
     */
    const BLOCKED_DAILY_OPTION = 'spamkill_blocked_daily';

    const BLOCKED_DAILY_KEEP_DAYS = 14;

    const INSTALLED_AT_OPTION = 'spamkill_installed_at';

    /**
     * Record spam attempts the plugin itself blocked (direct comment-POST
     * bots, XML-RPC/REST submissions). Spam rejected off-site at the proxy
     * never reaches the plugin, so this is a floor, not the full number.
     */
    public static function record_blocked($amount = 1)
    {
        global $wpdb;

        /**
         * Atomic increment. This runs precisely when traffic is concurrent —
         * a spam burst — where read-add-write from several PHP workers means
         * the last write wins and most of the burst is lost. The lifetime
         * total also gates the review prompt, so undercounting delays it.
         */
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- an atomic UPDATE is the point (see above); update_option() would reintroduce the lost-update race. The object cache for this key is invalidated immediately below.
        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE $wpdb->options SET option_value = option_value + %d WHERE option_name = %s",
                $amount,
                self::BLOCKED_TOTAL_OPTION
            )
        );

        if (!$updated) {
            // First ever increment: no row to bump yet.
            add_option(self::BLOCKED_TOTAL_OPTION, $amount, '', false);
        }

        wp_cache_delete(self::BLOCKED_TOTAL_OPTION, 'options');

        /**
         * The per-day map stays read-modify-write: it is a whole serialised
         * array, so it can't be incremented in place. Losing a count here
         * only softens a sparkline, and the authoritative total above is
         * now exact.
         */
        $daily = get_option(self::BLOCKED_DAILY_OPTION);
        if (!is_array($daily)) $daily = array();

        $today = gmdate('Y-m-d');
        $daily[$today] = (isset($daily[$today]) ? (int) $daily[$today] : 0) + $amount;

        if (count($daily) > self::BLOCKED_DAILY_KEEP_DAYS) {
            krsort($daily);
            $daily = array_slice($daily, 0, self::BLOCKED_DAILY_KEEP_DAYS, true);
        }

        update_option(self::BLOCKED_DAILY_OPTION, $daily, false);
    }

    public static function get_blocked_total()
    {
        return (int) get_option(self::BLOCKED_TOTAL_OPTION, 0);
    }

    public static function get_blocked_week()
    {
        $daily = get_option(self::BLOCKED_DAILY_OPTION);
        if (!is_array($daily)) return 0;

        $sum = 0;
        for ($i = 0; $i < 7; $i++) {
            $date_string = gmdate('Y-m-d', strtotime("-$i days"));
            if (isset($daily[$date_string])) {
                $sum += (int) $daily[$date_string];
            }
        }
        return $sum;
    }

    /**
     * When counting started on this site. Written at activation; lazily
     * backfilled for installs that upgraded from a version without it.
     */
    public static function get_installed_at()
    {
        $installed_at = (int) get_option(self::INSTALLED_AT_OPTION, 0);
        if (!$installed_at) {
            $installed_at = time();
            add_option(self::INSTALLED_AT_OPTION, $installed_at);
        }
        return $installed_at;
    }

    /**
     * Update daily count transient
     */
    public function update_daily_count($amount, $date_string = null)
    {
        if (!$date_string) {
            $date_string = gmdate('Y-m-d');
        }

        $transient_name = 'spamkill_daily_count_' . $date_string;

        $existing_transient = get_transient($transient_name);

        if ($existing_transient) {
            $value = $existing_transient + $amount;
        } else {
            $value = $amount;
        }

        set_transient($transient_name, $value, DAY_IN_SECONDS * 8);
    }

    /**
     * Get past week total call counts
     */
    public function get_past_week_counts()
    {
        $date_format = 'Y-m-d';

        $data = [];
        for ($i = 0; $i < 7; $i++) {
            $date_descriptor = "-$i days";
            $date_string = gmdate($date_format, strtotime($date_descriptor));

            $transient_name = 'spamkill_daily_count_' . $date_string;
            $count = get_transient($transient_name);

            $day = [
                'index' => $i,
                'date' => $date_string,
                'count' => $count,
            ];
            $data[] = $day;
        }

        return $data;
    }
}
