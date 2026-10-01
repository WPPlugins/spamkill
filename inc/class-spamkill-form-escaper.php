<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * Escapes and validates a converted-form fragment before it is returned
 * into the page — review finding 6 (unescaped callback return values).
 *
 * The fragment the conversion API returns is form markup plus, typically,
 * two script elements: a JSON-LD schema block and the per-form submit
 * listener (plus, optionally, the typo-suggestions src tag appended by the
 * pipeline, and any style/script the site's own form carried through the
 * conversion). Escaping that whole string with an HTML allowlist would
 * strip the scripts and quietly ship an unprotected form, so the fragment
 * is SPLIT and each part is made safe the way its content type demands:
 *
 *   - The form MARKUP goes through wp_kses() with the allowlist below —
 *     built from what every supported builder's frontend handler actually
 *     needs in the converted document (buttons, selects, data-* tokens,
 *     aria state, wrapper elements), not from one sample response. For
 *     the duration of that call the safe_style_css list is widened with
 *     the visibility properties (display, visibility, position, ...):
 *     core's list has NEVER contained display/visibility on any release,
 *     and stripping them would make every inline-hidden element — the
 *     comment form's cancel-reply link, decoy fields — visible.
 *
 *   - The SCRIPT elements are validated and rebuilt, never trusted:
 *       * application/ld+json is data, not code — its body is
 *         json_decode()d and re-encoded, which is a complete sanitization.
 *         The element is composed by hand because wp_json_encode() escapes
 *         "/" (no "</script" can survive) and the CDATA comment wrap
 *         wp_get_inline_script_tag() applies on non-html5 themes (6.4+)
 *         would corrupt JSON for structured-data consumers.
 *       * other declared non-JavaScript types (text/template,
 *         application/json, ...) are inert data blocks: kept with their
 *         type (so they STAY non-executable) and id (how consumers look
 *         them up), capped, and refused on "</script".
 *       * a src must be https on a SpamKill host (the same allowlist the
 *         accepted platform_script validation uses) — or already present,
 *         byte-identical, as a real script element in the site's own
 *         markup: the provenance rule that keeps a captcha loader the
 *         site owner put inside their form and a builder's own in-form
 *         asset (https anywhere, same-site http(s), or a relative path),
 *         while the API remains unable to introduce a script.
 *         defer/async survive; everything else about the tag is discarded
 *         and rebuilt with wp_get_script_tag().
 *       * an inline JavaScript body is refused outright if it contains
 *         "</script" (the only way inline content can break out into
 *         markup), length-capped unless the site's own markup already
 *         carried that exact body (site-own code is not capped), and
 *         re-emitted with wp_get_inline_script_tag() — collapsed back to
 *         one physical line when the body has no newlines of its own,
 *         because these tags ride inside the_content where a late
 *         nl2br()/wpautop() would inject <br /> into a multi-line
 *         script element.
 *
 * escape_output() is the same pass with the output itself as the
 * provenance reference — the final, visible step every output callback
 * applies to what it returns or echoes, on converted and native markup
 * alike. See its docblock.
 *
 *   - STYLE elements are split out the same way and re-emitted verbatim
 *     after a cap and a "</style" breakout check — running CSS text
 *     through kses entity-encodes ">" and kills every child combinator.
 *
 * The caller runs this BEFORE stubs_to_original() restores the ####n####
 * segments, and that ordering carries a further guarantee: every restored
 * segment is markup captured from the site's OWN current render of the
 * form (nonces, honeypots, the ays survey's script/style pair) — local
 * content this review finding does not cover, which must not be re-judged
 * by an allowlist tuned for the remote response. Placeholders that sit in
 * text position survive wp_kses untouched; the few that sit in attribute
 * position (WPForms tokens, MailerLite/Forminator ids, the comment
 * cancel-reply link) would be dropped as invalid attributes, so they are
 * shielded as data-spamkill-stub-N attributes across the kses pass and
 * put back afterwards.
 */
class SpamKillFormEscaper
{
    /**
     * Per-element ceiling for an inline script or style kept from the
     * response. A hard bound on what one response can put on the page;
     * the known payloads (submit listener, JSON-LD, per-form CSS) sit far
     * below it, and typojs is a src tag, not inline.
     */
    const MAX_INLINE_SCRIPT = 20000;

    /**
     * The final escaping step for OUTPUT: what every callback of this
     * plugin that returns or echoes form markup applies last, on the
     * exact value it hands to WordPress.
     *
     * Same split-and-escape as sanitize_fragment(), with the output
     * itself as the provenance reference. That is "site-own content
     * mode": the markup goes through the wp_kses() allowlist (inline
     * event handlers, unknown elements and unsafe attributes are gone),
     * and the script and style elements the output already carries are
     * validated and rebuilt as the site's own — a form the host plugin
     * rendered natively (a bypass or a failed conversion) keeps the
     * assets it shipped with, under the site-provenance rules described
     * on rebuild_script(). A converted fragment reaching this step has
     * already been through sanitize_fragment() against its
     * pre-conversion markup; this pass is a no-op on it by construction
     * (pinned per builder in the unit suite).
     *
     * Accepts a string or a stringable object (Gravity's multi-page check
     * hands the shortcode a SimpleHtmlDom document); anything else yields
     * an empty string rather than raw output.
     */
    public static function escape_output($html)
    {
        if (is_object($html) && method_exists($html, '__toString')) $html = (string) $html;
        if (!is_string($html) || $html === '') return '';

        return self::sanitize_fragment($html, $html);
    }

    /**
     * Escape/validate one converted fragment. $html is the raw API (or
     * cached) formcode, still carrying its stub placeholders; $original
     * is the site's own pre-conversion markup (stubbed), used only for
     * the script provenance rule. Output is kses'd markup followed by the
     * rebuilt style and script elements.
     */
    public static function sanitize_fragment($html, $original = '')
    {
        if (!is_string($html) || $html === '') return '';
        if (!is_string($original)) $original = '';

        /**
         * The shield attribute prefix is reserved: nothing in a response
         * may pre-supply one, or unshielding would later rewrite it into
         * a ####n#### the restore then fills with a site-local segment —
         * and a forged iframe-src shield would smuggle a src past the
         * allowlist.
         */
        $cleaned = preg_replace('/\sdata-spamkill-(?:stub-\d+|iframe-src)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]*)/i', '', $html);
        if ($cleaned !== null) $html = $cleaned;

        /**
         * Comments go first: the script split below would otherwise see
         * through <!-- --> and resurrect a commented-out script as live
         * code appended after the markup.
         */
        $cleaned = preg_replace('/<!--.*?-->/s', '', $html);
        if ($cleaned !== null) $html = $cleaned;

        /**
         * What the site's own markup already loaded, as element-level
         * facts rather than a substring test — see rebuild_script().
         */
        $provenance = self::text_level_sources($original);

        list($markup, $scripts, $styles) = self::split_elements($html, $provenance);

        /**
         * kses rewrites javascript: URLs to RELATIVE ones ("void(0)"), and
         * builder state/close anchors (Thrive) are .click()ed by their
         * handlers — a relative navigation mid-replay abandons the
         * submission. Neutralise the one conventional spelling to the
         * equally inert "#" before the pass.
         */
        $markup = str_ireplace(
            array('href="javascript:void(0)"', "href='javascript:void(0)'", 'href="javascript:;"', "href='javascript:;'"),
            array('href="#"', "href='#'", 'href="#"', "href='#'"),
            $markup
        );

        $markup = self::shield_provenance_iframe_src($markup, $provenance);
        $markup = self::shield_stub_attributes($markup);

        /**
         * Scoped to this one call: core's safe_style_css has never
         * included the visibility properties, and losing display:none
         * turns every inline-hidden element in the fragment visible
         * (cancel-reply link, decoy fields — a honeypot a human can see
         * is a honeypot a human will fill).
         */
        $style_props = function ($props) {
            return array_merge($props, array(
                'display', 'visibility', 'opacity', 'position',
                'top', 'left', 'right', 'bottom', 'z-index',
                'clip', 'overflow',
            ));
        };
        add_filter('safe_style_css', $style_props);
        $markup = wp_kses($markup, self::allowed_html(), self::allowed_protocols());
        remove_filter('safe_style_css', $style_props);

        $markup = self::unshield_stub_attributes($markup);
        $markup = self::unshield_iframe_src($markup);

        /**
         * Styles then scripts, after the markup. In the response they
         * interleave with it, but CSS applies document-wide regardless of
         * position and every kept script either binds by id at execution
         * or is inert data, so "after the form exists" is the only
         * ordering they need.
         */
        /**
         * Idempotent by construction: a further pass over already-escaped
         * output must return it unchanged. The tags re-emitted by the
         * previous pass end in newlines that the walk above leaves behind
         * as trailing text, and without this trim each pass grew the
         * output by one newline forever. The Bloom widget echo runs this
         * over a buffer that already holds an escaped fragment.
         */
        $markup = rtrim($markup, "\r\n");

        return $markup . $styles . $scripts;
    }

    /**
     * Split script and style ELEMENTS out of the fragment, leaving every
     * other byte where it was.
     *
     * This walks the fragment rather than running a regex over it, and the
     * distinction is a security boundary, not a style preference. A
     * "<script>…</script>" sequence sitting inside an attribute value or
     * inside a raw-text element is DATA there — the browser renders it as
     * the literal characters of a field value, and it never executes. A
     * regex sweep cannot tell that position from an element and would lift
     * the sequence out of its quotes into the extracted-script pile, where
     * this class would then validate and re-emit it as a real script
     * element: input a visitor typed, promoted to executing code by the
     * very pass that exists to prevent exactly that.
     *
     * So: only a "<script" or "<style" that begins at TEXT level starts an
     * element. Inside any other tag the bytes are copied through untouched
     * (and kses escapes them afterwards, which is the correct handling for
     * a value); inside textarea/title — where HTML defines the content as
     * raw text — the content is copied through as well.
     *
     * Returns array($markup, $scripts, $styles).
     */
    private static function split_elements($html, $provenance)
    {
        $markup  = '';
        $scripts = '';
        $styles  = '';

        $len = strlen($html);
        $i   = 0;

        while ($i < $len) {
            $lt = strpos($html, '<', $i);
            if ($lt === false) {
                $markup .= substr($html, $i);
                break;
            }

            $markup .= substr($html, $i, $lt - $i);

            // A "<" that starts no tag is literal text.
            if (!preg_match('#<(/?)([a-zA-Z][a-zA-Z0-9-]*)#A', $html, $m, 0, $lt)) {
                $markup .= '<';
                $i = $lt + 1;
                continue;
            }

            $name    = strtolower($m[2]);
            $closing = $m[1] === '/';
            $tag_end = self::tag_end($html, $lt);

            // An unterminated tag: drop the remainder rather than let kses
            // strip the tag and leave its contents as visible page text.
            if ($tag_end === false) break;

            if (!$closing && ($name === 'script' || $name === 'style')) {
                $attrs = substr($html, $lt + 1 + strlen($name), $tag_end - $lt - 1 - strlen($name));
                $close = self::closing_tag($html, $name, $tag_end + 1);

                // Unterminated element — same posture as above.
                if ($close === false) break;

                $body = substr($html, $tag_end + 1, $close[0] - $tag_end - 1);

                if ($name === 'script') {
                    $scripts .= self::rebuild_script($attrs, $body, $provenance);
                } else {
                    $styles .= self::rebuild_style($attrs, $body);
                }

                $i = $close[1];
                continue;
            }

            /**
             * textarea and title hold raw text: a "<script" inside them is
             * content, not an element, so copy through to the close tag.
             */
            if (!$closing && ($name === 'textarea' || $name === 'title')) {
                $close = self::closing_tag($html, $name, $tag_end + 1);
                if ($close === false) {
                    $markup .= substr($html, $lt);
                    break;
                }
                $markup .= substr($html, $lt, $close[1] - $lt);
                $i = $close[1];
                continue;
            }

            // Any other tag: copied verbatim, attribute values included.
            $markup .= substr($html, $lt, $tag_end + 1 - $lt);
            $i = $tag_end + 1;
        }

        return array($markup, $scripts, $styles);
    }

    /**
     * The src values the site's own markup already loads, taken from real
     * elements at text level.
     *
     * This is the reference the provenance rules check against, and it is
     * built by walking rather than by substring search for the reason
     * spelled out in rebuild_script(): text a visitor typed can be echoed
     * back into an attribute value by a builder that repopulates fields,
     * and a substring test would then accept the visitor's own text as
     * proof that the site loads that script.
     *
     * Inline script BODIES are recorded too (as hashes, under 'inline'):
     * a body the site's own markup already executes is site-own code,
     * which rebuild_script() exempts from the cap tuned for the API's
     * two known blocks.
     *
     * Returns array('script' => array(...), 'iframe' => array(...),
     * 'inline' => array(...)).
     */
    public static function text_level_sources($html)
    {
        $found = array('script' => array(), 'iframe' => array(), 'inline' => array());
        if (!is_string($html) || $html === '') return $found;

        $len = strlen($html);
        $i   = 0;

        while ($i < $len) {
            $lt = strpos($html, '<', $i);
            if ($lt === false) break;

            if (substr($html, $lt, 4) === '<!--') {
                $end = strpos($html, '-->', $lt);
                if ($end === false) break;
                $i = $end + 3;
                continue;
            }

            if (!preg_match('#<(/?)([a-zA-Z][a-zA-Z0-9-]*)#A', $html, $m, 0, $lt)) {
                $i = $lt + 1;
                continue;
            }

            $name    = strtolower($m[2]);
            $closing = $m[1] === '/';
            $tag_end = self::tag_end($html, $lt);
            if ($tag_end === false) break;

            $tag = substr($html, $lt, $tag_end + 1 - $lt);

            $has_src = false;
            if (!$closing && ($name === 'script' || $name === 'iframe')) {
                if (preg_match('#(?<![\w-])src\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#is', $tag, $src)) {
                    $found[$name][] = trim($src[1], "\"'");
                    $has_src = true;
                }
            }

            /**
             * Skip raw-text content wholesale: a "<script src=…>" written
             * inside a textarea is the literal text of a field value, not
             * something the site loads.
             */
            if (!$closing && ($name === 'script' || $name === 'textarea' || $name === 'title' || $name === 'style')) {
                $close = self::closing_tag($html, $name, $tag_end + 1);
                if ($close === false) break;
                if ($name === 'script' && !$has_src) {
                    $found['inline'][] = md5(substr($html, $tag_end + 1, $close[0] - $tag_end - 1));
                }
                $i = $close[1];
                continue;
            }

            $i = $tag_end + 1;
        }

        return $found;
    }

    /**
     * Offset of the ">" that ends the tag opening at $start, honouring
     * quoted attribute values so a ">" inside one does not end it early.
     */
    private static function tag_end($html, $start)
    {
        $len   = strlen($html);
        $quote = '';

        for ($i = $start + 1; $i < $len; $i++) {
            $c = $html[$i];

            if ($quote !== '') {
                if ($c === $quote) $quote = '';
                continue;
            }
            if ($c === '"' || $c === "'") { $quote = $c; continue; }
            if ($c === '>') return $i;
        }

        return false;
    }

    /**
     * Locate "</$name ... >" at or after $from. Returns array(offset of
     * "<", offset just past ">"), or false when the element is unclosed.
     */
    private static function closing_tag($html, $name, $from)
    {
        $len = strlen($html);

        for ($i = $from; $i < $len; $i++) {
            $lt = strpos($html, '</', $i);
            if ($lt === false) return false;

            if (preg_match('#</' . $name . '\s*>#Ai', $html, $m, 0, $lt)) {
                return array($lt, $lt + strlen($m[0]));
            }
            $i = $lt + 1;
        }

        return false;
    }

    /**
     * Validate one style element and re-emit it. Split rather than
     * allowlisted because kses entity-encodes ">" in text, which would
     * kill every CSS child combinator in the rule set.
     */
    private static function rebuild_style($attrs, $body)
    {
        if (trim($body) === '') return '';
        if (strlen($body) > self::MAX_INLINE_SCRIPT) return '';
        if (stripos($body, '</style') !== false) return '';

        $media = preg_match('/\bmedia\s*=\s*["\']([A-Za-z0-9,\s():-]+)["\']/i', $attrs, $m) ? $m[1] : '';

        return '<style' . ($media !== '' ? ' media="' . esc_attr($media) . '"' : '') . '>' . $body . '</style>';
    }

    /**
     * Validate one script element from the response and rebuild it, or
     * return '' to drop it.
     *
     * Two sets of rules, chosen by provenance. A script the site's own
     * markup already carried as a real element ($original, see
     * text_level_sources()) is site-own code: its src may be relative or
     * same-site http(s) as well as https-anywhere, and its inline body is
     * not capped — a native form's own assets must survive the final
     * escape intact. Anything else is judged as remote content: https on
     * a SpamKill host, or capped inline. The "</script" refusal applies
     * to every inline body regardless, because it is the one way inline
     * content can break out into markup.
     */
    private static function rebuild_script($attrs, $body, $original = array('script' => array(), 'iframe' => array(), 'inline' => array()))
    {
        $type = '';
        if (preg_match('#\btype\s*=\s*["\']?\s*([a-z0-9.+\/-]+)#i', $attrs, $type_match)) {
            $type = strtolower(trim($type_match[1]));
        }

        /**
         * Site-own inline body: present as a real script element in the
         * provenance reference (hashed before the CDATA strip below, the
         * way text_level_sources() recorded it).
         */
        $site_inline = isset($original['inline']) && in_array(md5($body), $original['inline'], true);

        /**
         * On a non-html5 theme wp_get_inline_script_tag() wraps the body
         * in core's CDATA comment pair. A body that already carries that
         * exact wrap is one this class emitted on a previous pass; strip
         * it here so core adds it once, not once per pass, and the served
         * bytes converge.
         */
        $body = self::strip_cdata_wrap($body);

        /**
         * JSON-LD: data, not code, and fully sanitizable — decode and
         * re-encode, emit nothing unless it parses.
         */
        if ($type === 'application/ld+json') {
            if (strlen($body) > self::MAX_INLINE_SCRIPT) return '';
            $decoded = json_decode($body);
            if (json_last_error() !== JSON_ERROR_NONE) return '';

            return '<script type="application/ld+json">' . wp_json_encode($decoded) . '</script>';
        }

        $js_types = array('', 'text/javascript', 'application/javascript', 'application/ecmascript', 'text/ecmascript', 'module');

        /**
         * Any other declared type is an inert data block (text/template,
         * application/json config, ...). Re-emitting it as a bare
         * <script> would turn it into EXECUTED classic JavaScript, so the
         * type is kept — that is what keeps it data — along with the id
         * consumers use to look it up.
         */
        if (!in_array($type, $js_types, true)) {
            if (trim($body) === '') return '';
            if (!$site_inline && strlen($body) > self::MAX_INLINE_SCRIPT) return '';
            if (stripos($body, '</script') !== false) return '';

            $id = preg_match('/\bid\s*=\s*["\']([A-Za-z0-9_.:-]+)["\']/i', $attrs, $id_match) ? $id_match[1] : '';

            return '<script type="' . esc_attr($type) . '"'
                . ($id !== '' ? ' id="' . esc_attr($id) . '"' : '')
                . '>' . $body . '</script>';
        }

        // Quoted or unquoted; (?<![\w-]) keeps data-src variants out.
        if (preg_match('#(?<![\w-])src\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#is', $attrs, $src_match)) {
            $raw = trim($src_match[1], "\"'");
            $url = html_entity_decode(trim($raw), ENT_QUOTES);
            $parts = wp_parse_url($url);
            if (!is_array($parts)) return '';

            $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
            $host   = isset($parts['host']) ? strtolower($parts['host']) : '';

            $host_ok = $scheme === 'https' && $host !== '' && SpamKill::allowed_script_host($host);

            /**
             * Provenance: a script that is not on a SpamKill host survives
             * ONLY when the site's own markup ALREADY LOADED that exact
             * URL as a script element — a captcha loader the owner put
             * inside their form, a builder's own in-form asset. The API
             * cannot introduce a script this way; it can only fail to
             * remove one the site already runs.
             *
             * The reference is the set of src values taken from real,
             * text-level script elements — deliberately not a substring
             * test over the whole markup. A substring test is satisfiable
             * by anything that merely APPEARS in the markup, including a
             * value attribute holding text a visitor typed: on a builder
             * that repopulates a field server-side, a visitor could type
             * a script tag, have it echoed back into the value, and use
             * its own presence as proof of provenance.
             *
             * What a site-provenance src may look like: https on any host
             * (the captcha case), http(s) on the site's own host, or a
             * relative path — the shape every builder enqueues its
             * in-form assets with. A foreign http src stays out even with
             * provenance (mixed content on an https site), as does any
             * other scheme.
             */
            $provenance_ok = $raw !== '' && in_array($raw, $original['script'], true);

            if (!$host_ok) {
                if (!$provenance_ok) return '';

                $https_anywhere = $scheme === 'https' && $host !== '';
                $same_site      = $host !== '' && in_array($host, self::site_hosts(), true) && in_array($scheme, array('http', 'https', ''), true);
                $relative       = $scheme === '' && $host === '';

                if (!$https_anywhere && !$same_site && !$relative) return '';
            }

            $tag_attrs = array('src' => $url);

            /**
             * defer/async are the two attributes with load-order meaning;
             * the API sends its shared frontend script with defer, and
             * dropping it would turn that into a blocking fetch
             * mid-content. The leading \s keeps data-defer etc. out.
             */
            if (preg_match('/\sdefer(?=[\s=\/>"\']|$)/i', $attrs)) $tag_attrs['defer'] = true;
            if (preg_match('/\sasync(?=[\s=\/>"\']|$)/i', $attrs)) $tag_attrs['async'] = true;

            return wp_get_script_tag($tag_attrs);
        }

        if (trim($body) === '') return '';
        if (!$site_inline && strlen($body) > self::MAX_INLINE_SCRIPT) return '';
        if (stripos($body, '</script') !== false) return '';

        /**
         * One physical line whenever the body permits it. These tags ride
         * inside the_content, where a late nl2br() or re-added wpautop()
         * above the protection filters' priority injects <br /> between
         * newlines — a SyntaxError inside a script element, and the form
         * renders but never binds (the same hazard the Bloom collector
         * guards against). The API's real submit listener arrives
         * multi-line, so this is the payload's normal path, not an edge.
         */
        $collapsed = self::collapse_inline_js($body);
        $emit_body = ($collapsed !== null) ? $collapsed : $body;

        $tag = ($type === 'module')
            ? wp_get_inline_script_tag($emit_body, array('type' => 'module'))
            : wp_get_inline_script_tag($emit_body);

        if (strpos($emit_body, "\n") === false && strpos($emit_body, "\r") === false) {
            $tag = str_replace(array("\r", "\n"), '', $tag);
        }

        return $tag;
    }

    /**
     * Remove core's own CDATA comment wrap from an inline body, if it is
     * there — exactly the pair wp_get_inline_script_tag() adds on a
     * non-html5 theme, nothing looser. Anything else is returned as is.
     */
    private static function strip_cdata_wrap($body)
    {
        $open  = '/* <![CDATA[ */';
        $close = '/* ]]> */';

        $trimmed = trim($body, "\n\r ");
        if (strpos($trimmed, $open) !== 0) return $body;
        if (substr($trimmed, -strlen($close)) !== $close) return $body;

        return trim(substr($trimmed, strlen($open), -strlen($close)), "\n\r ");
    }

    /**
     * The host names this site answers on (home and site URL), for the
     * same-site branch of the src provenance rule.
     */
    private static function site_hosts()
    {
        static $hosts = null;
        if ($hosts !== null) return $hosts;

        $hosts = array();
        foreach (array('home_url', 'site_url') as $fn) {
            if (!function_exists($fn)) continue;
            $host = wp_parse_url((string) call_user_func($fn), PHP_URL_HOST);
            if (is_string($host) && $host !== '') $hosts[] = strtolower($host);
        }
        $hosts = array_values(array_unique($hosts));

        return $hosts;
    }

    /**
     * Join a multi-line JavaScript body onto one line, or return null when
     * that cannot be proven safe:
     *
     *   - any "//" means a line comment could swallow the rest of the
     *     joined line (a URL's "//" also declines, which only costs the
     *     collapse, never correctness);
     *   - every line that gets joined must end in a character that cannot
     *     take an ASI semicolon ( ; { } ( , : ) — code that relies on
     *     newline-inserted semicolons must keep its newlines.
     */
    private static function collapse_inline_js($body)
    {
        if (strpos($body, "\n") === false && strpos($body, "\r") === false) return $body;
        if (strpos($body, '//') !== false) return null;

        $lines = array();
        foreach (preg_split('/\R/', $body) as $line) {
            $line = trim($line);
            if ($line !== '') $lines[] = $line;
        }
        if (count($lines) === 0) return null;

        for ($i = 0; $i < count($lines) - 1; $i++) {
            if (!preg_match('/[;{}(,:]$/', $lines[$i])) return null;
        }

        return implode(' ', $lines);
    }

    /**
     * Carry attribute-position stub placeholders across wp_kses().
     *
     * A ####n#### standing where an attribute would be (WPForms
     * data-token, MailerLite data-temp-id, Forminator data-uid, the
     * comment cancel-reply id+href pair) is an invalid attribute to kses
     * and would be dropped, orphaning the restore. Rewrite each to a
     * data-spamkill-stub-N attribute — kept by the data-* wildcard — and
     * reverse it after the pass.
     *
     * Only standalone placeholders inside a tag are shielded (whitespace
     * before, whitespace / "/" / ">" after). A placeholder embedded in an
     * attribute VALUE (Forminator's random field suffix, always joined
     * with "_") does not match and needs no help: attribute values pass
     * through kses as-is. Known-latent limit: a whitespace-delimited
     * placeholder INSIDE a quoted value would be shielded wrongly — no
     * capture pattern in class-spamkill-field-replace.php produces that
     * shape (they emit whole-tag, whole-attribute, or "_"-joined value
     * stubs); revisit here before adding one that does.
     */
    public static function shield_stub_attributes($markup)
    {
        if (strpos($markup, '####') === false) return $markup;

        $shielded = preg_replace_callback('/<[^>]+>/', function ($tag) {
            return preg_replace('/(?<=\s)####(\d+)####(?=[\s\/>])/', 'data-spamkill-stub-$1="1"', $tag[0]);
        }, $markup);

        return $shielded === null ? $markup : $shielded;
    }

    public static function unshield_stub_attributes($markup)
    {
        $restored = preg_replace('/\sdata-spamkill-stub-(\d+)="1"/', ' ####$1####', $markup);
        return $restored === null ? $markup : $restored;
    }

    /**
     * Carry a SITE-SUPPLIED iframe src across the kses pass.
     *
     * The API rewrites the form it is given and echoes back whatever the
     * site's own markup contained — including an embed's iframe. The
     * allowlist keeps iframe src-less on purpose (the response must not
     * be able to embed third-party content), so the same provenance rule
     * the scripts use applies here: an https src the site's own markup
     * already embedded AS AN IFRAME is shielded as a data attribute
     * across the pass and restored after; any other src simply stays
     * stripped. Element-level for the same reason as the script rule —
     * a src that merely appears somewhere in the markup, e.g. inside a
     * repopulated field value, is not evidence the site embeds it.
     * Forged shield attributes in the input are removed before this runs
     * (see sanitize_fragment).
     */
    public static function shield_provenance_iframe_src($markup, $provenance)
    {
        $allowed = isset($provenance['iframe']) ? $provenance['iframe'] : array();
        if (empty($allowed) || stripos($markup, '<iframe') === false) return $markup;

        $shielded = preg_replace_callback('/<iframe\b[^>]*>/i', function ($tag) use ($allowed) {
            return preg_replace_callback(
                '/\ssrc\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i',
                function ($attr) use ($allowed) {
                    $raw = trim($attr[1], "\"'");
                    if ($raw === '' || !in_array($raw, $allowed, true)) return '';
                    if (stripos($raw, 'https://') !== 0) return '';
                    return ' data-spamkill-iframe-src="' . $raw . '"';
                },
                $tag[0]
            );
        }, $markup);

        return $shielded === null ? $markup : $shielded;
    }

    public static function unshield_iframe_src($markup)
    {
        $restored = preg_replace('/\sdata-spamkill-iframe-src=("[^"]*")/', ' src=$1', $markup);
        return $restored === null ? $markup : $restored;
    }

    /**
     * The kses allowlist for converted form markup.
     *
     * Built from what the frontend handlers in js/ and the supported
     * builders' own scripts read back out of the converted document — not
     * from any single API response. The load-bearing entries, with the
     * integration that requires them:
     *
     *   button            every builder's submit (wpforms-submit,
     *                     et_pb_contact_submit, et_bloom_submit_subscription, …)
     *   select/option     Woo review rating, Divi dropdown fields
     *   a                 Thrive's submit control is an anchor; comment
     *                     cancel-reply link
     *   data-* wildcard   WPForms data-token (server-rejected without it),
     *                     Bloom data-optin_id, Thrive data-settings-id,
     *                     Divi data-original_id/-type, Everest
     *                     data-ajax_submission, captcha data-sitekey
     *   aria-…, literal   Gravity's required/invalid state machine keys on
     *                     input[aria-required="true"]. Enumerated one by
     *                     one because wp_kses has exactly ONE wildcard,
     *                     data-* — an "aria-*" entry is inert on every
     *                     WordPress release, and each name below must be
     *                     listed to survive.
     *   img/svg           submit spinners and Thrive icons (kses checks
     *                     attribute names lowercased but re-emits the
     *                     original spelling, so viewBox survives intact)
     *   iframe, src-less  Gravity's ajax=true embed posts into a named
     *                     hidden iframe that carries no src of its own —
     *                     the name is what matters. src is deliberately
     *                     NOT in this list: an iframe src survives ONLY
     *                     via the provenance shield (the site's own embed,
     *                     echoed back by the API — see
     *                     shield_provenance_iframe_src), never from the
     *                     response alone.
     *   div/p/span/label  every builder's field wrappers; handler
     *                     selectors target them inside the form
     *
     * Style ELEMENTS never reach this list — they are split out and
     * re-emitted (see split_styles). Style ATTRIBUTES pass through
     * safecss_filter_attr() with the visibility properties added for the
     * duration of the call (see sanitize_fragment).
     */
    public static function allowed_html()
    {
        static $allowed = null;
        if ($allowed !== null) return $allowed;

        $aria = array(
            'aria-atomic', 'aria-autocomplete', 'aria-busy', 'aria-checked',
            'aria-controls', 'aria-current', 'aria-describedby',
            'aria-details', 'aria-disabled', 'aria-errormessage',
            'aria-expanded', 'aria-haspopup', 'aria-hidden', 'aria-invalid',
            'aria-label', 'aria-labelledby', 'aria-live', 'aria-modal',
            'aria-multiline', 'aria-multiselectable', 'aria-owns',
            'aria-placeholder', 'aria-pressed', 'aria-readonly',
            'aria-relevant', 'aria-required', 'aria-selected',
            'aria-valuemax', 'aria-valuemin', 'aria-valuenow',
            'aria-valuetext',
        );

        $global_attrs = array_merge(
            array(
                'id' => true, 'class' => true, 'style' => true, 'title' => true,
                'role' => true, 'tabindex' => true, 'hidden' => true, 'dir' => true,
                'lang' => true, 'name' => true, 'data-*' => true,
            ),
            array_fill_keys($aria, true)
        );

        $tags = array(
            'form'     => array('action', 'method', 'enctype', 'novalidate', 'target', 'accept-charset', 'autocomplete'),
            'input'    => array('type', 'value', 'placeholder', 'required', 'checked', 'disabled', 'readonly', 'min', 'max', 'step', 'minlength', 'maxlength', 'size', 'pattern', 'multiple', 'accept', 'autocomplete', 'autofocus', 'inputmode', 'list', 'form'),
            'textarea' => array('rows', 'cols', 'placeholder', 'required', 'disabled', 'readonly', 'maxlength', 'minlength', 'wrap', 'autocomplete'),
            'select'   => array('multiple', 'required', 'size', 'disabled', 'autocomplete'),
            'option'   => array('value', 'selected', 'disabled', 'label'),
            'optgroup' => array('label', 'disabled'),
            'button'   => array('type', 'value', 'disabled'),
            'label'    => array('for'),
            'fieldset' => array('disabled', 'form'),
            'legend'   => array(),
            'datalist' => array(),
            'output'   => array('for'),
            'progress' => array('value', 'max'),
            'a'        => array('href', 'target', 'rel', 'rev'),
            'img'      => array('src', 'srcset', 'sizes', 'alt', 'width', 'height', 'loading', 'decoding'),
            'iframe'   => array('width', 'height', 'title', 'loading', 'frameborder'),
            'div'      => array(),
            'p'        => array(),
            'span'     => array(),
            'strong'   => array(),
            'em'       => array(),
            'b'        => array(),
            'i'        => array(),
            'u'        => array(),
            'small'    => array(),
            'sub'      => array(),
            'sup'      => array(),
            'br'       => array(),
            'hr'       => array(),
            'ul'       => array(),
            'ol'       => array(),
            'li'       => array(),
            'h1'       => array(),
            'h2'       => array(),
            'h3'       => array(),
            'h4'       => array(),
            'h5'       => array(),
            'h6'       => array(),
            'table'    => array(),
            'thead'    => array(),
            'tbody'    => array(),
            'tr'       => array(),
            'td'       => array('colspan', 'rowspan'),
            'th'       => array('colspan', 'rowspan', 'scope'),
            'noscript' => array(),
            /**
             * Sectioning elements: inert structure that site markup around
             * and inside forms commonly uses (any-form fragments, Elementor
             * HTML widgets, theme wrappers). Global attributes only.
             */
            'aside'      => array(),
            'section'    => array(),
            'article'    => array(),
            'header'     => array(),
            'footer'     => array(),
            'nav'        => array(),
            'main'       => array(),
            'figure'     => array(),
            'figcaption' => array(),
            'svg'      => array('xmlns', 'viewbox', 'width', 'height', 'fill', 'stroke', 'stroke-width', 'preserveaspectratio', 'focusable'),
            'path'     => array('d', 'fill', 'stroke', 'stroke-width', 'fill-rule', 'clip-rule', 'stroke-linecap', 'stroke-linejoin'),
            'g'        => array('fill', 'stroke', 'transform'),
            'circle'   => array('cx', 'cy', 'r', 'fill', 'stroke'),
            'rect'     => array('x', 'y', 'width', 'height', 'rx', 'ry', 'fill'),
            'line'     => array('x1', 'y1', 'x2', 'y2', 'stroke'),
            'polyline' => array('points', 'fill', 'stroke'),
            'polygon'  => array('points', 'fill', 'stroke'),
        );

        $allowed = array();
        foreach ($tags as $tag => $attrs) {
            $allowed[$tag] = array_merge($global_attrs, array_fill_keys($attrs, true));
        }

        return $allowed;
    }

    public static function allowed_protocols()
    {
        return array('http', 'https', 'mailto', 'tel', 'sms');
    }
}

/**
 * SpamKillFormEscaper::escape_output(), spelled as a function.
 *
 * The WordPress coding-standards escaping sniff recognises escaping
 * functions by plain function name (customEscapingFunctions in
 * .phpcs.xml.dist) and flags every static method call it sees in an
 * echo — so the sites that echo a fragment directly use this name, and
 * the sites that return one use the method. Same step either way.
 */
function spamkill_escape_output($html)
{
    return SpamKillFormEscaper::escape_output($html);
}
