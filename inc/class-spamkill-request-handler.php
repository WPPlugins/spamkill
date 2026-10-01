<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;
class SpamKillRequestHandler
{
    private $transient_lifetime = HOUR_IN_SECONDS, $transient_id;
    private $data, $plugin;

    /** Whether spamkill_front has already been enqueued this request. */
    private $front_enqueued = false;

    /**
     * Per-IP ceiling on stored form-redirect transients. Each redirect
     * persists the whole POST body for an hour, so an anonymous flood is an
     * options-table growth vector. The cap is deliberately generous — a real
     * visitor working through even a long multi-step form stays far below
     * it — and only kicks in on abusive volumes.
     */
    const RATE_LIMIT_MAX = 200;
    const RATE_LIMIT_WINDOW = HOUR_IN_SECONDS;

    function __construct()
    {
        if (defined('DOING_AJAX') && DOING_AJAX) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence-only check on WordPress's own cron marker, used to stand this handler down.
        if (isset($_GET['doing_wp_cron'])) return;

        add_action('wp_enqueue_scripts', array($this, 'enqueue_spamkill_front'));

        $request_method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';

        if ($request_method == 'POST') {
            $this->handle_post_request();
        }

        if ($request_method == 'GET') {
            $this->handle_get_request();
        }
    }

    function handle_post_request()
    {
        /**
         * Prevent Form Resubmit on Page Reload or Back Button
         */
        /**
         * PHP parses a posted field named wpforms[nonce] into the nested
         * array $_POST['wpforms']['nonce'] — the flat string key can never
         * exist, so the old isset($_POST['wpforms[nonce]']) was always false
         * and native WPForms posts never got the resubmit guard.
         */
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- this handler exists to replay a submission that came back from the SpamKill proxy, so there is no nonce of ours in the body; authenticity comes from the proxy Referer check below and, for the builders themselves, from their own nonces.
        $is_wpforms_post = isset($_POST['wpforms']) && is_array($_POST['wpforms'])
            && isset($_POST['wpforms']['nonce']);

        if (isset($_POST['plugin_identifier']) || $is_wpforms_post) {
            add_action('wp_enqueue_scripts', array($this, 'enqueue_spamkill_front_prevent_resubmit'));
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        /**
         * Specific POST request Handler for Gravity POST request.
         * Gravity is a Pro integration; its helper class isn't loaded
         * in free mode.
         */
        if (SpamKill::is_paid_mode()) {
            global $spamkill_plugin_helpers;
            $spamkill_plugin_helpers->gravity::handlePostRequest();
        }

        /**
         * Everything below persists a visitor-supplied POST body into
         * wp_options for an hour. It exists only to replay Pro builder
         * submissions coming back from the proxy, so it must not run at all
         * on a free install — the Pro stack that renders those forms isn't
         * even loaded there, yet this handler is constructed unconditionally.
         * Without this gate an anonymous POST with a forged Referer and any
         * plugin_identifier could seed transients on a free site.
         *
         * The native comment form (the one surface free mode does protect)
         * never comes through here: it carries no plugin_identifier and posts
         * straight to wp-comments-post.php.
         */
        if (!SpamKill::is_paid_mode()) return false;

        $referer = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '';
        if (!SpamKill::referer_is_proxy($referer)) return false;

        $identifiables = [
            'thrive_all' => 'thrive_all',
            'forminator' => 'forminator',
            'formidable' => 'formidable',
            'everest' => 'everest',
            'elementor' => 'elementor',
            'wpforms_ajax' => 'wpforms',
            'fluent' => 'fluent',
            'mailerlite' => 'mailerlite',
            'sib' => 'sib',
            'gravity' => 'gravity',
            'divi' => 'divi',
            'bloom' => 'bloom',
            'bricks' => 'bricks',
            'ays' => 'ays',
        ];

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- proxy replay; see handle_post_request().
        $plugin_identifier = isset($_POST['plugin_identifier']) ? sanitize_key(wp_unslash($_POST['plugin_identifier'])) : '';

        if ($plugin_identifier !== '' && isset($identifiables[$plugin_identifier])) {
            if ($this->is_rate_limited()) return;

            $plugin = $identifiables[$plugin_identifier];
            $this->plugin = $plugin;
            $this->handle_plugin_post();
            $this->redirect();
        }
    }

    /**
     * Generous per-IP throttle on stored form-redirect transients.
     * Returns true (block) once an IP exceeds RATE_LIMIT_MAX within the
     * window. When the IP can't be determined we don't block — this guards
     * against floods, it must never reject a legitimate submission.
     */
    private function is_rate_limited()
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';

        /**
         * Behind a CDN or load balancer REMOTE_ADDR is the shared edge
         * address, so every visitor lands in one bucket and a busy site
         * throttles its own users. Proxy headers are client-supplied and
         * must not be trusted blindly, so expose a filter instead: site
         * owners who know their edge can return the real client IP
         * (most stacks already restore it into REMOTE_ADDR via
         * nginx realip / mod_remoteip, in which case nothing is needed).
         */
        $ip = (string) apply_filters('spamkill_client_ip', $ip);

        if ($ip === '') return false;

        $key = 'spamkill_rl_' . md5($ip);
        $count = (int) get_transient($key);
        if ($count >= self::RATE_LIMIT_MAX) return true;

        set_transient($key, $count + 1, self::RATE_LIMIT_WINDOW);
        return false;
    }

    /**
     * Generic POST Handler
     * 
     * set $this->plugin before calling this function
     */
    function handle_plugin_post()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the visitor's original submission on a public endpoint that has no nonce of ours to check; the builder's own nonce still travels inside the payload and is verified by the builder on replay. sanitize_replay_payload() sanitizes every leaf (scalar-only, UTF-8-validated, size-capped) before anything is stored.
        $data = self::sanitize_replay_payload($_POST);
        if (isset($data['status']) && $data['status'] == 'redirected') return;

        /**
         * REQUEST_URI is already the full path from the document root, so it
         * carries any subdirectory the site lives in. Concatenating it onto
         * get_site_url() (which also ends in that subdirectory) produced
         * /blog/blog/contact and 302'd every proxied submission to a 404.
         * Build the origin only — and take the host from home_url() rather
         * than HTTP_HOST so a client-supplied Host header can't steer it.
         */
        $request_uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        $home_parts = wp_parse_url(home_url());
        $scheme = isset($home_parts['scheme']) ? $home_parts['scheme'] : (is_ssl() ? 'https' : 'http');
        $host = isset($home_parts['host']) ? $home_parts['host'] : '';
        $port = isset($home_parts['port']) ? ':' . $home_parts['port'] : '';

        $current_url = $scheme . '://' . $host . $port . $request_uri;
        $current_url = rtrim($current_url, "/");

        /**
         * Builder-specific fixups (today only Gravity, which restores dotted
         * field names from the raw request body). A callback's output is as
         * untrusted as the original body — it can reintroduce values the
         * first pass capped — so it goes through the same sanitizer again,
         * with a fresh budget, before anything is stored. It runs before the
         * metadata below on purpose: our own fields stay typed and cannot be
         * clobbered or stringified by a callback.
         *
         * A callback that returns a non-array (a forgotten return, most
         * likely) must degrade the old way — keep the unfixed payload and
         * let the builder validate it on replay — not turn the capture into
         * an empty redirect that loses the visitor's submission.
         */
        $filtered = apply_filters('spamkill_request_handler_' . $this->plugin, $data);
        $data = self::sanitize_replay_payload(is_array($filtered) ? $filtered : $data);

        $data['ip'] = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $data['origin'] = isset($_SERVER['HTTP_ORIGIN']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_ORIGIN'])) : '';
        $data['timestamp'] = time();
        $data['current_url'] = $current_url;
        $data['ajax_url'] = admin_url('admin-ajax.php');
        $data['status'] = 'redirected';
        $this->data = $data;
    }

    /**
     * Ceilings for a captured submission. Every one of these sits far above
     * any real form — a long contact message is a couple of KB, and the
     * deepest builder payload we handle (wpforms[fields][n][value]) is four
     * levels. They exist to bound what an anonymous visitor can push into a
     * transient, not to shape legitimate input.
     */
    const REPLAY_MAX_BYTES  = 262144;
    const REPLAY_MAX_FIELDS = 500;
    const REPLAY_MAX_DEPTH  = 6;
    const REPLAY_MAX_VALUE  = 65536;

    /**
     * Sanitize one replayed value: scalars only, normalised to a string,
     * truncated to the per-value cap, and stripped of invalid UTF-8.
     *
     * The content of a legitimate field is deliberately not rewritten
     * beyond that. This is the visitor's own POST, replayed so the builder's
     * handler can validate it after the redirect, and a rewriting sanitizer
     * such as sanitize_text_field() would corrupt the very bytes it checks
     * (a nonce, a signed field, a serialized payload). Invalid UTF-8 is
     * different: no builder accepts it, wp_json_encode() inside
     * wp_localize_script() would reject or transcode it later anyway, and
     * stripping it here is sanitizing at the earliest possible point.
     *
     * NO wp_unslash(), on purpose: this class is constructed at plugin
     * include time, before wp_magic_quotes() has slashed the superglobals,
     * so the capture is already unslashed. Unslashing again would eat every
     * backslash the visitor actually typed.
     *
     * Returns null only for values that must not be stored at all — objects
     * and resources, which cannot arrive in a real $_POST, so their presence
     * means something upstream has been tampered with. (A literal null leaf
     * becomes '', exactly as PHP would cast it.)
     */
    public static function sanitize_replay_value($value)
    {
        if (!is_scalar($value) && !is_null($value)) return null;

        $value = (string) $value;
        if (strlen($value) > self::REPLAY_MAX_VALUE) {
            /**
             * Truncate before the UTF-8 pass: the cut can land inside a
             * multibyte sequence, and the pass below heals that edge.
             */
            $value = substr($value, 0, self::REPLAY_MAX_VALUE);
        }

        // Fast path: a valid string — every legitimate submission — passes
        // byte-for-byte. wp_check_invalid_utf8() memoises the PCRE check.
        if ($value === '' || wp_check_invalid_utf8($value) === $value) {
            return $value;
        }

        /**
         * Salvage path, reached only for ill-formed input. Deliberately not
         * wp_check_invalid_utf8($value, true): its iconv('//IGNORE') is
         * unreliable — glibc and win_iconv return false instead of
         * stripping, which would blank the entire field for one bad byte.
         * Keep every well-formed sequence (the WHATWG UTF-8 byte patterns)
         * and drop the rest; the result is always valid UTF-8.
         */
        preg_match_all(
            '/[\x00-\x7F]'
            . '|[\xC2-\xDF][\x80-\xBF]'
            . '|\xE0[\xA0-\xBF][\x80-\xBF]'
            . '|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
            . '|\xED[\x80-\x9F][\x80-\xBF]'
            . '|\xF0[\x90-\xBF][\x80-\xBF]{2}'
            . '|[\xF1-\xF3][\x80-\xBF]{3}'
            . '|\xF4[\x80-\x8F][\x80-\xBF]{2}/s',
            $value,
            $matches
        );

        // Every alternative is fixed-length, so the match cannot fail in
        // practice; if PCRE ever errors anyway, store nothing over garbage.
        return isset($matches[0]) ? implode('', $matches[0]) : '';
    }

    /**
     * Sanitize and bound the captured submission.
     *
     * Every leaf goes through sanitize_replay_value() — scalar-only,
     * string-normalised, size-capped, UTF-8-validated — and the shape is
     * enforced on top, so a single anonymous request cannot push megabytes
     * into wp_options via a transient (the endpoint is public by necessity,
     * and nothing used to bound what it stored):
     *
     *   - depth, field count and total size are capped;
     *   - keys are UTF-8-validated like values;
     *   - non-scalar leaves are dropped outright.
     *
     * Over a cap we truncate rather than reject. A replay that drops a field
     * fails visibly in the builder's own validation; refusing the whole
     * submission would lose it silently.
     */
    public static function sanitize_replay_payload($data, $depth = 0, &$budget = null)
    {
        if ($budget === null) {
            $budget = array('bytes' => self::REPLAY_MAX_BYTES, 'fields' => self::REPLAY_MAX_FIELDS);
        }

        if (!is_array($data) || $depth > self::REPLAY_MAX_DEPTH) return array();

        $out = array();
        foreach ($data as $key => $value) {
            if ($budget['fields'] <= 0 || $budget['bytes'] <= 0) break;

            $key = self::sanitize_replay_value($key);
            $budget['bytes'] -= strlen($key);

            if (is_array($value)) {
                $out[$key] = self::sanitize_replay_payload($value, $depth + 1, $budget);
                continue;
            }

            $value = self::sanitize_replay_value($value);
            if ($value === null) continue;

            $budget['bytes']  -= strlen($value);
            $budget['fields'] -= 1;
            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * Transient key for a stored redirect payload. The id travels in the URL
     * bare; the storage key is namespaced so cleanup can find it.
     */
    private static function transient_key($id)
    {
        return 'spamkill_rd_' . $id;
    }

    function redirect()
    {
        if (!$this->data) return;

        /**
         * Unpredictable 32-char lowercase-hex id (matches the
         * ^[a-f0-9]{32}$ shape handle_get_request enforces). The old
         * md5(rand(1000,9999).time()) had only ~9000 possibilities per
         * second and was guessable.
         */
        try {
            $id = bin2hex(random_bytes(16));
        } catch (Exception $e) {
            $id = md5(uniqid((string) wp_rand(), true));
        }

        /**
         * Namespace the key. These transients hold the submitted POST body
         * (name / email / message) plus the visitor IP, and an unprefixed
         * key is invisible to the uninstall sweep and to the settings-page
         * cache purge, which both match _transient_spamkill_%.
         */
        set_transient(self::transient_key($id), $this->data, $this->transient_lifetime);

        $url = add_query_arg("spamkill_" . $this->plugin, $id, $this->data['current_url']);
        header('Location: ' . $url, true, 302);
        exit;
    }

    function handle_get_request()
    {
        /**
         * All Plugins Array
         */
        $plugins = [
            'everest',
            'wpforms',
            'thrive_all',
            'forminator',
            'formidable',
            'sib',
            'fluent',
            'mailerlite',
            'gravity',
            'elementor',
            'divi',
            'bloom',
            'bricks',
            'ays',
        ];

        /**
         * Generic GET request Handler.
         *
         * The parameter is used as a transient key, so it MUST be
         * constrained to the plugin's own id format (32 lowercase hex,
         * generated by redirect() as md5(rand().time())) — otherwise an
         * anonymous visitor could disclose and delete arbitrary
         * transients by name.
         */
        foreach ($plugins as $plugin) {
            $spamkill_param = 'spamkill_' . $plugin;
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- our own redirect marker; constrained to the 32-hex id format below before it is used as a transient key.
            if (!isset($_GET[$spamkill_param])) continue;

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
            $candidate = is_string($_GET[$spamkill_param]) ? sanitize_text_field(wp_unslash($_GET[$spamkill_param])) : '';
            if (!preg_match('/^[a-f0-9]{32}$/', $candidate)) continue;

            $this->transient_id = self::transient_key($candidate);
            $data = get_transient($this->transient_id);
            if ($data) {
                $this->data = $data;
                $this->plugin = $plugin;
                return add_action('wp_enqueue_scripts', array($this, 'enqueue_and_localize_script'));
            }
        }
    }

    function send_frontend_script($shortcode, $data = [])
    {
        $ids = [
            'everest_form' => 'everest',
            'wpforms' => 'wpforms',
            'gravityform' => 'gravity',
            'elementor' => 'elementor',
            /**
             * CF7 has no replay of its own (the proxy posts straight back
             * to the page and CF7 handles it as a plain submission), but
             * its converted form needs js/cf7-frontend-handler.js: CF7
             * validates on the client against its original field names.
             */
            'contact-form-7' => 'cf7',
            /**
             * 'thrive_leads' is aliased to 'thrive_all' before this method is
             * reached, so the old 'thrive_leadshortcode' entry only ever
             * pointed at a js/ file that does not exist.
             */
            'thrive_all' => 'thrive_all',
            'forminator_form' => 'forminator',
            'formidable' => 'formidable',
            'fluentform' => 'fluent',
            'mailerlite_form' => 'mailerlite',
            'sibwp_form' => 'sib',
            'divi' => 'divi',
            'bloom' => 'bloom',
            'bricks' => 'bricks',
            'ays_survey' => 'ays',
        ];
        if (!isset($ids[$shortcode])) return;
        $this->plugin = $ids[$shortcode];

        if (!$this->data) {
            $this->data = array_merge($data, [
                'status' => 'before_submit',
            ]);
        }
        $this->enqueue_and_localize_script();
    }

    function enqueue_and_localize_script()
    {
        $handle = 'spamkill-' . $this->plugin . '-handler';
        $uri = SPAMKILL_URI . 'js/' . $this->plugin . '-frontend-handler.js';
        $json_id = 'spamkill_' . $this->plugin;

        /**
         * Every handler in js/ reaches for spamkill_front — usually on the
         * first statement of its before_submit loop
         * (create_and_add_hidden_field), and later for show_overlay /
         * prevent_resubmit. That is a hard dependency, but it used to be
         * declared nowhere: the enqueue named only jquery, so as far as
         * WordPress knew these were two unrelated handles, free to be
         * reordered, deferred or delayed independently. Any script optimiser
         * does exactly that, and the handler then throws ReferenceError
         * before adding the hidden identity field or binding the submit
         * listeners — losing the whole round trip rather than degrading.
         *
         * Enqueue it here as well as on wp_enqueue_scripts: handlers are
         * enqueued mid-render, and WordPress silently drops a script whose
         * dependency was never registered, which would turn a load-order bug
         * into a missing-script bug.
         */
        $this->enqueue_spamkill_front();

        $deps = array('jquery', 'spamkill_front');

        /**
         * The CF7 handler patches wpcf7.validate, so it must run after
         * CF7's own script when WordPress knows that script. A dependency
         * on an unregistered handle makes WordPress drop the dependant
         * silently, so it is declared only when registered; the handler
         * itself waits for wpcf7 briefly in the other case.
         */
        if ($this->plugin === 'cf7' && wp_script_is('contact-form-7', 'registered')) $deps[] = 'contact-form-7';

        wp_enqueue_script(
            $handle,
            $uri,
            $deps,
            SPAMKILL_VERSION,
            true
        );

        wp_localize_script($handle, $json_id, $this->data);

        if ($this->plugin === 'gravity') self::enqueue_gravity_inline_fallback();

        // Only the GET replay path has a stored payload to consume.
        if ($this->transient_id) {
            delete_transient($this->transient_id);
        }
    }

    /**
     * Gravity keeps multi-page paging and its link-style submit control
     * in inline onclick handlers, and the output escape strips every on*
     * attribute. js/gravity-inline-fallback.js restores exactly that
     * behaviour where the inline handler is absent. Enqueued for every
     * Gravity form that leaves the [spamkill] shortcode — converted or
     * served natively — and alongside the Gravity frontend handler.
     * Static and self-contained so the shortcode can call it without a
     * handler instance; wp_enqueue_script() makes repeats harmless.
     */
    public static function enqueue_gravity_inline_fallback()
    {
        wp_enqueue_script(
            'spamkill-gravity-inline-fallback',
            SPAMKILL_URI . 'js/gravity-inline-fallback.js',
            array('jquery'),
            SPAMKILL_VERSION,
            true
        );
    }

    /**
     * Enqueue that fallback whenever a Gravity form is about to leave a
     * SpamKill output path escaped — converted or served natively, by the
     * shortcode or by any other callback's admin-hint path. Matched on the
     * output itself rather than on the path, so no path can forget it; a
     * non-Gravity output costs one strpos.
     */
    public static function keep_gravity_inline_behaviour($output)
    {
        if (!is_string($output) || strpos($output, 'gform_wrapper') === false) return;

        self::enqueue_gravity_inline_fallback();
    }

    function enqueue_spamkill_front()
    {
        /**
         * Called both from wp_enqueue_scripts and from
         * enqueue_and_localize_script (which cannot assume the former ran).
         * wp_enqueue_script is idempotent, but wp_localize_script is not — it
         * concatenates, so a second call prints a duplicate
         * "var spamkill = {...}".
         */
        if ($this->front_enqueued) return;
        $this->front_enqueued = true;

        $handle = 'spamkill_front';
        $uri = SPAMKILL_URI . 'js/' . $handle . '.js';

        wp_enqueue_script(
            $handle,
            $uri,
            array('jquery'),
            SPAMKILL_VERSION,
            true
        );

        $data = [
            'version' => SPAMKILL_VERSION,
        ];
        wp_localize_script($handle, 'spamkill', $data);
    }

    /**
     * Prevent Form Resubmit on Page Reload or Back Button
     * 
     * after POST request
     */
    function enqueue_spamkill_front_prevent_resubmit()
    {
        $handle = 'resubmit-prevent';
        $uri = SPAMKILL_URI . 'js/' . $handle . '.js';

        wp_enqueue_script(
            $handle,
            $uri,
            array('jquery'),
            SPAMKILL_VERSION,
            true
        );
    }

    /**
     * Emit a self-guarding loader for a frontend handler when the normal
     * enqueue window has already passed. The guard variable doubles as the
     * handler's data object, mirroring what wp_localize_script produces on
     * the enqueue path.
     *
     * Both callers run after WordPress has flushed the footer script queue,
     * so wp_enqueue_script() here would be a no-op by construction:
     *
     *   SpamKillDivi::footer_end()      wp_footer, priority 99999
     *   SpamKillThrive::print_script_tag()  wp_print_footer_scripts
     *
     * core's print_footer_scripts() has already run in both cases —
     * wp_footer at 20 for the first, and _wp_footer_scripts registered
     * ahead of us on the same hook for the second.
     *
     * Which is also why the two scripts are chained by hand below rather
     * than by a declared dependency. Moving this into the dependency graph
     * would mean the handler is dropped without a word on any request where
     * spamkill_front was never registered, and the symptom of that is not a
     * broken page but a form that renders normally, never binds, and
     * submits unprotected. The loader fetches its dependency by URL, at
     * runtime, and cannot fail that way.
     *
     * The tag itself is emitted with wp_get_inline_script_tag() — core's
     * supported way to build a script tag the flushed queue can no longer
     * carry (the same emit the validated platform_script footer uses). It
     * escapes the tag and keeps it on the wp_inline_script_attributes
     * filter; what stays deliberate is only the by-URL loader above.
     *
     * Note this never runs during AJAX. Thrive's constructor returns in its
     * DOING_AJAX branch before reaching the hook above; the AJAX lightbox
     * goes through tve_dash_frontend_ajax_response and the hydrator instead.
     */
    static function print_dynamic_handler_script($json_id, $data, $handler_file)
    {
        $script_source = add_query_arg('ver', SPAMKILL_VERSION, SPAMKILL_URI . 'js/' . $handler_file);
        $front_source  = add_query_arg('ver', SPAMKILL_VERSION, SPAMKILL_URI . 'js/spamkill_front.js');

        /**
         * $json_id is emitted as a bare JavaScript identifier, not as a
         * value, so nothing that isn't identifier-legal may survive. Every
         * caller passes a hard-coded name; this keeps that a guarantee.
         */
        $json_id = preg_replace('/[^A-Za-z0-9_]/', '', (string) $json_id);

        /**
         * The handler calls into spamkill_front immediately, and this path
         * is outside WordPress's dependency graph — an appended <script>
         * loads asynchronously, so appending both and hoping they land in
         * order is a race. Chain them by hand instead.
         *
         * No onerror fallback: if spamkill_front cannot load, the handler
         * would only throw on its first statement, and a failed request is
         * a clearer signal than a stack trace.
         */
        $js = 'if (typeof ' . $json_id . " === 'undefined') {\n"
            . '    var ' . $json_id . ' = ' . wp_json_encode($data) . ";\n"
            . "    (function () {\n"
            . "        function load_handler() {\n"
            . "            let handler_script = document.createElement('script');\n"
            . "            handler_script.setAttribute('src', '" . esc_url($script_source) . "');\n"
            . "            document.head.appendChild(handler_script);\n"
            . "        }\n"
            . "        if (typeof spamkill_front !== 'undefined') return load_handler();\n"
            . "        let front_script = document.createElement('script');\n"
            . "        front_script.setAttribute('src', '" . esc_url($front_source) . "');\n"
            . "        front_script.onload = load_handler;\n"
            . "        document.head.appendChild(front_script);\n"
            . "    })();\n"
            . '}';

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_get_inline_script_tag() builds and escapes the tag; its body is composed above from an identifier-filtered name, wp_json_encode() and esc_url() only.
        echo wp_get_inline_script_tag($js);
    }
}
