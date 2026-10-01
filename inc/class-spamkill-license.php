<?php
if (!defined('ABSPATH')) {
    die('-1');
}

/**
 * License-format and free-mode domain-key helpers.
 *
 * Paid mode is decided purely by the stored key matching the paid key format;
 * free mode authenticates to the SpamKill API with the site's domain as the
 * key instead. The string logic is dependency-free static methods so it can
 * be unit-tested without WordPress; get_domain_key() is the thin WP wrapper.
 */
class SpamKillLicense
{
    /**
     * A paid SpamKill key is exactly 32 alphanumeric characters.
     */
    public static function is_valid_key_format($api_key)
    {
        if (!is_string($api_key)) return false;
        return preg_match('/^[A-Za-z0-9]{32}$/', trim($api_key)) === 1;
    }

    /**
     * The domain used as 'fkey' in API calls when no paid key is configured.
     */
    public static function get_domain_key()
    {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        return self::domain_key_for_host(is_string($host) ? $host : '', site_url());
    }

    /**
     * Reduce a hostname to a clean, stable, ASCII domain key.
     *
     * @param string $host hostname taken from the site URL
     * @param string $seed stable per-site string used when the hostname is
     *                     unusable (empty / localhost / IP address) so that
     *                     dev sites don't all collide on the same key.
     */
    public static function domain_key_for_host($host, $seed)
    {
        $host = strtolower(trim((string) $host));
        $host = rtrim($host, '.');

        // IDN hostnames: use the punycode form so the key is unambiguous ASCII.
        if ($host !== '' && preg_match('/[^\x20-\x7e]/', $host) && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($ascii !== false) {
                $host = $ascii;
            }
        }

        $is_ip = filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false;

        if ($host === '' || $host === 'localhost' || $is_ip) {
            return 'wp-' . substr(md5((string) $seed), 0, 8) . '.local';
        }

        $host = preg_replace('/[^a-z0-9.\-]/', '-', $host);
        if (strpos($host, '.') === false) {
            $host .= '.local';
        }

        return $host;
    }
}
