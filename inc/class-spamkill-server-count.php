<?php
if (!defined('ABSPATH')) {
    die('-1');
}

/**
 * The SpamKill cloud's blocked count for this site.
 *
 * SpamKillStats only sees what the plugin rejects itself — pingbacks,
 * XML-RPC/REST attempts, bots posting straight to wp-comments-post.php.
 * Spam stopped at the proxy never reaches WordPress, so that number is a
 * small fraction of the real one. The Console's public blocked-count API
 * (Console/docs/PLUGIN_BLOCKED_COUNT_INTEGRATION.md) answers with the rest:
 * a floor on a 1-2-5 ladder (0 = "fewer than 100"), never an exact count.
 *
 * Only a validated integer, tagged with the host it was fetched for, is
 * ever stored. Nothing the server sends as a string is kept or printed.
 */
class SpamKillServerCount
{
    /** Last successful answer, array('floor' => int, 'host' => string), for 12 hours. */
    const CACHE_TRANSIENT = 'spamkill_server_count';

    /** Set after a failed fetch; no new request until it expires. */
    const BACKOFF_TRANSIENT = 'spamkill_server_count_backoff';

    /** Copy of the last successful answer, kept when the cache expires or a fetch fails. */
    const LAST_GOOD_OPTION = 'spamkill_server_count_last_good';

    const CRON_HOOK = 'spamkill_refresh_server_count';

    /** The contract asks for 5 seconds or less. */
    const TIMEOUT = 5;

    /** The answer is ~70 bytes; anything past this is not the API talking. */
    const MAX_BODY_BYTES = 4096;

    function __construct()
    {
        add_action('admin_init', array($this, 'maybe_schedule_refresh'));
        add_action(self::CRON_HOOK, array($this, 'refresh'));
    }

    /**
     * Queue a fetch for WP-Cron when the cached answer has run out. Pages
     * only ever read the cache: a network call here could stall wp-admin
     * for up to TIMEOUT seconds. admin_init also fires for every
     * admin-ajax.php request, including front-end ones, hence the AJAX and
     * capability checks.
     */
    public function maybe_schedule_refresh()
    {
        if (wp_doing_ajax()) return;
        if (!current_user_can('manage_options')) return;

        $host = self::site_host();
        if ($host === null || !self::is_service_in_use()) return;

        // Valid for THIS host, not merely present: after a host change the old value must not hold off a refetch.
        if (self::stored_floor(get_transient(self::CACHE_TRANSIENT), $host) !== null) return;
        if (false !== get_transient(self::BACKOFF_TRANSIENT)) return;
        if (wp_next_scheduled(self::CRON_HOOK)) return;

        wp_schedule_single_event(time(), self::CRON_HOOK);
    }

    /**
     * The WP-Cron fetch. One request, never retried within the run: a
     * success is cached for 12 hours and kept as the last good value; any
     * other outcome backs off for 1–24 hours and leaves the last good value
     * in place.
     */
    public function refresh()
    {
        // Re-checked: the event may have been queued before either changed.
        if (!self::is_service_in_use()) return;
        if (false !== get_transient(self::BACKOFF_TRANSIENT)) return;

        $host = self::site_host();
        if ($host === null) return;

        // Two queued events must not fetch twice.
        if (self::stored_floor(get_transient(self::CACHE_TRANSIENT), $host) !== null) return;

        $response = wp_remote_get(
            add_query_arg('domain', rawurlencode($host), SPAMKILL_BLOCKED_COUNT_URL),
            array(
                'timeout'             => self::TIMEOUT,
                'limit_response_size' => self::MAX_BODY_BYTES,
                'headers'             => array('Accept' => 'application/json'),
            )
        );

        $floor = self::floor_from_response($response);
        if ($floor !== null) {
            $value = array('floor' => $floor, 'host' => $host);
            set_transient(self::CACHE_TRANSIENT, $value, 12 * HOUR_IN_SECONDS);
            update_option(self::LAST_GOOD_OPTION, $value, false);
            return;
        }

        set_transient(self::BACKOFF_TRANSIENT, 1, self::backoff_seconds($response));
    }

    /**
     * A ladder floor from untrusted input — a response body, or a row read
     * back from the database: a non-negative int, or a digits-only string
     * (an object cache may hand either back), that sits on the ladder.
     */
    public static function parse_floor($raw)
    {
        // preg_match, not ctype_digit(): ctype is an optional extension. \z, not $, so "500\n" stays rejected.
        if (is_string($raw) && preg_match('/^[0-9]+\z/', $raw)) {
            $raw = (int) $raw;
        }
        if (!is_int($raw) || !self::is_on_ladder($raw)) return null;
        return $raw;
    }

    /** 0, or d × 10^k with d in {1, 2, 5} and a value of at least 100. */
    public static function is_on_ladder($n)
    {
        if (!is_int($n)) return false;
        if ($n === 0) return true;
        if ($n < 100) return false;

        while ($n % 10 === 0) {
            $n = intdiv($n, 10);
        }
        return in_array($n, array(1, 2, 5), true);
    }

    /**
     * The host to ask about, or null when the API could only answer 422.
     */
    public static function api_host($host)
    {
        $host = (string) $host;

        /**
         * domain_key_for_host() already lowercases, drops a trailing dot,
         * converts IDN to punycode and maps localhost, IP addresses and bare
         * names onto a '.local' pseudo-domain — exactly the hosts to skip.
         */
        $key = SpamKillLicense::domain_key_for_host($host, '');
        if (substr($key, -6) === '.local') return null;

        // An IDN host that could not be converted (no intl, or invalid) comes back mangled, not as punycode.
        if (preg_match('/[^\x20-\x7e]/', $host) && strpos($key, 'xn--') === false) return null;

        // The API wants a letters-only TLD; this also skips punycode TLDs (xn--…), which it rejects.
        if (!preg_match('/\.[a-z]+$/', $key)) return null;

        return $key;
    }

    public static function site_host()
    {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        return self::api_host(is_string($host) ? $host : '');
    }

    /**
     * The server's floor for this site: 0 ("fewer than 100") or a ladder
     * step, or null when there is no usable answer. Fresh cache first, then
     * the last good value. Never touches the network.
     */
    public static function get_floor()
    {
        $host = self::site_host();
        if ($host === null) return null;

        $floor = self::stored_floor(get_transient(self::CACHE_TRANSIENT), $host);
        if ($floor === null) {
            $floor = self::stored_floor(get_option(self::LAST_GOOD_OPTION), $host);
        }
        return $floor;
    }

    /**
     * The floor when it is a real count (100+); null for "<100" and for no
     * answer. For the review prompt, which should lead with a real count;
     * the widget and status line show "<100" too (never "0 blocked" — the
     * contract forbids that reading of a floor of 0).
     */
    public static function headline_floor()
    {
        $floor = self::get_floor();
        return ($floor !== null && $floor >= 100) ? $floor : null;
    }

    /**
     * Whether this site is using SpamKill at all. The readme ties consent to
     * the data flow to turning protection on (or to holding a Pro key), so a
     * site with neither never contacts the API.
     */
    public static function is_service_in_use()
    {
        $options = get_option('spamkill_settings');
        $protection_on = is_array($options) && isset($options['enable_comment_form_protection']);
        return $protection_on || SpamKill::is_paid_mode();
    }

    /**
     * blocked_floor from a 200 whose body is a JSON object, validated; null
     * for anything else. blocked_label and domain are deliberately ignored:
     * the display is built locally from the integer.
     */
    private static function floor_from_response($response)
    {
        if (is_wp_error($response)) return null;
        if (200 !== (int) wp_remote_retrieve_response_code($response)) return null;

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || !array_key_exists('blocked_floor', $body)) return null;

        return self::parse_floor($body['blocked_floor']);
    }

    /**
     * At least an hour; longer if Retry-After asks, capped at a day so a
     * malformed header cannot stop refreshes for good. An HTTP-date
     * Retry-After is not parsed and falls to the hour.
     */
    private static function backoff_seconds($response)
    {
        $retry_after = absint(wp_remote_retrieve_header($response, 'retry-after'));
        return min(DAY_IN_SECONDS, max(HOUR_IN_SECONDS, $retry_after));
    }

    /**
     * A stored value's floor if it was fetched for $host and still
     * validates. A copied database brings another host's value along.
     */
    private static function stored_floor($value, $host)
    {
        if (!is_array($value) || !isset($value['floor'], $value['host'])) return null;
        if ($value['host'] !== $host) return null;
        return self::parse_floor($value['floor']);
    }
}
