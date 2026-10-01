<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

class SpamKillGravity
{
    function __construct()
    {
        add_filter('spamkill_request_handler_gravity', array($this, 'request_handler'));
    }

    function request_handler($data)
    {
        /**
         * Length-capped read of the request body (this is the current
         * request's own POST body, not a remote file). The body is only
         * mined for values that replace fields already present in the
         * bounded capture, so reading more than three times the total
         * replay budget (percent-encoding inflates at most 3x) serves no
         * realistic submission; a body over the cap loses at most its
         * final key=value pair, at a margin the downstream budgets were
         * going to truncate anyway.
         */
        $phpinput = file_get_contents('php://input', false, null, 0, 3 * SpamKillRequestHandler::REPLAY_MAX_BYTES);
        $rawpost = [];
        foreach (explode('&', $phpinput) as $param) {
            if ($param === '') continue;
            /**
             * Split on the first '=' only, and URL-decode both sides — the
             * raw body is percent-encoded, so without this an email arrived
             * as "user%40example.com". Guard valueless params too. We keep
             * the manual parse (not parse_str) because Gravity field names
             * contain dots that parse_str would rewrite to underscores.
             */
            $parts = explode('=', $param, 2);
            $key = urldecode($parts[0]);
            $rawpost[$key] = isset($parts[1]) ? urldecode($parts[1]) : '';
        }

        foreach ($data as $item => $value) {
            if (preg_match('/([a-z]*_\d+)_(\d+)/', $item, $matches) && empty($value)) {
                $check = "$matches[1].$matches[2]";
                if (array_key_exists($check, $rawpost) && !empty($rawpost[$check])) {
                    /**
                     * Same per-value sanitizer the bounded capture applies:
                     * string-normalised, size-capped, UTF-8-validated. The
                     * merge only ever replaces values of keys already
                     * present in the bounded capture, and the request
                     * handler re-runs the full sanitizer, with a fresh
                     * budget, on this filter's return value — so the total
                     * size caps hold for these substitutions too.
                     */
                    $data[$item] = SpamKillRequestHandler::sanitize_replay_value($rawpost[$check]);
                }
            }
        }

        return self::apply_paging_intent($data);
    }

    /**
     * Apply the paging intent js/gravity-inline-fallback.js recorded.
     *
     * On a converted multi-page form the proxy replays Gravity's own
     * gform_target_page_number_N / gform_source_page_number_N from the
     * blob the conversion API built at render time — target 0 on the last
     * page — not from the values the Next/Previous click wrote into the
     * DOM, so Previous on the last page came back as a final submission
     * (sandbox, 2026-09-11). A field the API never saw is forwarded
     * verbatim (plugin_identifier is the proof), so the fallback records
     * the intent in three fields of its own and this writes them over
     * Gravity's before the replay POST. Ids and pages must be plain
     * integers; anything else leaves the payload untouched.
     */
    public static function apply_paging_intent($data)
    {
        if (!is_array($data) || !isset($data['spamkill_gf_form_id'], $data['spamkill_gf_target_page'])) return $data;

        $form_id = $data['spamkill_gf_form_id'];
        $target  = $data['spamkill_gf_target_page'];
        if (!is_scalar($form_id) || !preg_match('/^\d{1,9}$/', (string) $form_id)) return $data;
        if (!is_scalar($target) || !preg_match('/^\d{1,4}$/', (string) $target)) return $data;

        $data['gform_target_page_number_' . (int) $form_id] = (string) (int) $target;

        if (isset($data['spamkill_gf_source_page']) && is_scalar($data['spamkill_gf_source_page'])
            && preg_match('/^\d{1,4}$/', (string) $data['spamkill_gf_source_page'])
        ) {
            $data['gform_source_page_number_' . (int) $form_id] = (string) (int) $data['spamkill_gf_source_page'];
        }

        return $data;
    }

    /**
     * Split the scripts Gravity puts AHEAD of the form wrapper off the
     * rendered string, so the conversion can carry them around the API.
     *
     * Gravity prepends its `gform` hooks bootstrap to the first form
     * string rendered in a request whose hooks are not printed yet
     * (GFForms::maybe_prepend_hooks_js_script on gform_get_form_filter)
     * and marks the hooks printed for the rest of the request. On a block
     * theme the post content renders before wp_head, so that first string
     * is the one SpamKill hands to the conversion API — which drops a
     * script ahead of the wrapper — and nothing prints the bootstrap
     * again: the converted page had no `gform` at all and every Gravity
     * script on it threw (sandbox, 2026-09-11). Returns array($lead, $rest).
     */
    static function detach_leading_scripts($rendered)
    {
        if (!is_string($rendered) || !preg_match('/^\s*((?:<script\b[^>]*>.*?<\/script>\s*)+)/is', $rendered, $m)) {
            return array('', $rendered);
        }

        return array($m[1], substr($rendered, strlen($m[0])));
    }

    static function checkMultiPageForm($html)
    {
        require_once SPAMKILL_DIR . '/lib/simplehtmldom/simple_html_dom.php';
        $html = \SpamKill\SimpleHtmlDom\str_get_html($html);

        /**
         * str_get_html() returns false for empty input or input over
         * MAX_FILE_SIZE (600KB). Gravity renders an inactive, trashed or
         * schedule-expired form as an empty string for non-admins, and this
         * runs before the caller's <form> sanity check — so without this
         * guard ->find() fataled the whole page.
         */
        if (!$html) return false;

        $pages = $html->find('.gform_page');

        if (!$pages) return false;

        foreach ($pages as $page) {
            if (
                $page->hasAttribute('style')
                && preg_match('/display:none/', $page->getAttribute('style'), $matches)
            ) {
                // this page not displayed no need to check
            } else {
                // this page displayed - check for email field
                $email_pattern = '/type\=[\'"]email[\'"]/';
                if (preg_match($email_pattern, $page->innertext, $matches)) {
                    // protect the form
                    return false;
                } else {
                    return $html;
                }
            }
        }
    }

    static function enqueueFunctionOverrides($form, $data)
    {
        $handle = 'spamkill-override-handler';
        $uri = SPAMKILL_URI . 'js/gravity-overrides-init.js';
        $json_id = 'spamkill_gravity_overrides';

        wp_enqueue_script(
            $handle,
            $uri,
            array('jquery'),
            SPAMKILL_VERSION,
            true
        );

        global $spamkill_table;
        $data_content_hash = md5($form);
        $search_result = $spamkill_table->search_record($data['fname'], $data_content_hash);

        /**
         * No cached row (e.g. the conversion API just failed) — there is no
         * fieldmap to localize, so bail rather than dereference false.
         */
        if (!$search_result || !isset($search_result->fieldmap)) return;
        $fieldmap = unserialize($search_result->fieldmap);

        $data = [
            'fieldmap' => $fieldmap,
            'overrides_url' => SPAMKILL_URI . 'js/gravity-overrides.js',
            /**
             * Deliberately our own string under our own domain.
             *
             * This used to reuse Gravity Forms' own translated string via
             * its text domain, so the client-side check echoed Gravity's wording
             * verbatim on translated sites. wordpress.org does not allow a
             * plugin to load another plugin's text domain, so the string is
             * ours now. The English wording is kept identical to Gravity's;
             * on a translated site the two can differ until SpamKill itself
             * is translated.
             */
            'required_message' => __('This field is required.', 'spamkill'),
        ];

        wp_localize_script($handle, $json_id, $data);
    }

    /**
     * Handle the post request
     * 
     * Otherwise handling will be ingored because the following referer check will fail
     * preg_match('/protect.spamkill.dev/', $_SERVER['HTTP_REFERER'], $matches)
     */
    static function handlePostRequest()
    {
        /**
         * Specifically check for Gravity POST request
         * 
         * 1. plugin_identifier = gravity
         * 2. gravity_post_status = post_submit
         * 
         * If the above conditions are met, then enqueue the success message handler
         */
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- markers on the submission coming back from the SpamKill proxy, used only to decide whether to enqueue the success-message script; Gravity's own nonce still gates the submission itself.
        $identifier  = isset($_POST['plugin_identifier']) ? sanitize_key(wp_unslash($_POST['plugin_identifier'])) : '';
        $post_status = isset($_POST['gravity_post_status']) ? sanitize_key(wp_unslash($_POST['gravity_post_status'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        /**
         * sanitize_key() lowercases, which both markers already are, so
         * the comparisons below are unaffected. Reading them into locals
         * first keeps the unslash/sanitize on a single line each — a
         * multi-line condition is what slipped past the ignore comments
         * here before.
         */
        if ($identifier === 'gravity' && $post_status === 'post_submit') {
            /**
             * Deferred to the hook WordPress allows. This runs at plugin
             * load, and enqueueing here drew a _doing_it_wrong notice —
             * printed before the doctype on a site that displays errors,
             * which sends headers early and flips Gravity into printing
             * its scripts inline on the replay render.
             */
            add_action('wp_enqueue_scripts', array('SpamKillGravity', 'enqueue_success_message'));
        }
    }

    /**
     * Scroll to Gravity's confirmation after the replay.
     */
    public static function enqueue_success_message()
    {
        wp_enqueue_script(
            'spamkill-gravity-post-success-handler',
            SPAMKILL_URI . 'js/gravity-success-message.js',
            array('jquery'),
            SPAMKILL_VERSION,
            true
        );
    }
}
