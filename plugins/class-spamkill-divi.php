<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * Protect Divi Forms
 */
class SpamKillDivi
{
    private $bloom_post_clue = false;

    /**
     * Whether the below-post/inline filter already stamped the not-protected
     * hint on the content the locked-forms filter is about to see.
     */
    private $bloom_notice_added = false;

    /**
     * Native Divi Forms
     */
    private $divi_form_enabled = false;

    /**
     * Bloom Divi Forms
     */
    private $divi_bloom_enabled = false;

    /**
     * Whether executing in footer
     */
    private $in_footer = false;

    /**
     * https://www.elegantthemes.com/documentation/developers/hooks/divi-template-hooks/
     */
    function __construct()
    {
        /**
         * Bloom uses priority 9999, We should add another 9
         * 
         * (in bloom.php line 5334 -> add_filter( 'the_content', array( $this, 'display_below_post' ), 9999 );)
         */
        $other_plugins = SpamKillOtherPlugins::instance();
        $options = get_option('spamkill_settings');

        $divi = $other_plugins->plugin_info('divi_form');
        if ($divi['activated']) {
            $divi_protect = isset($options['enable_divi_form_protection']);
            if ($divi_protect) {
                $this->divi_form_enabled = true;
            }

            /**
             * Every converted fragment this filter (and the two Bloom
             * filters below) inserts into the_content goes through
             * SpamKillFormEscaper::escape_output() at the line it is
             * substituted in — see find_and_protect(); with the toggle
             * off, the form and the admin hint under it go through it
             * together — see find_and_show_notice(). The post content
             * around them is the site's own and is not rewritten.
             */
            add_filter('the_content', array($this, 'filter_content'), 99999);
        }

        $bloom = $other_plugins->plugin_info('bloom_form');
        if ($bloom['activated']) {
            $bloom_protect = isset($options['enable_bloom_form_protection']);
            if ($bloom_protect) {
                $this->divi_bloom_enabled = true;
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence-only check on our own post-submit redirect marker, so a returning submission is not re-converted; nothing is written.
            $spamkill_divi = isset($_GET['spamkill_divi']); // do not run on SpamKill API return post/requests
            if (!$spamkill_divi) {
                add_action('wp_footer', array($this, 'footer_start'), 1);
                add_action('wp_footer', array($this, 'footer_end'), 99999);
            }
            if (defined('DOING_AJAX') && DOING_AJAX) return false;
            add_filter('the_content', array($this, 'bloom_below_post_and_inline_forms'), 99999);
            add_filter('the_content', array($this, 'bloom_locked_forms'), 99999);

            add_filter('widget_display_callback', array($this, 'widget_filter'), 99, 3);
        }
    }

    /**
     * For Bloom
     */
    function widget_filter($instance, $widget, $args)
    {
        if ($widget->name == 'Bloom') {
            ob_start();
            $widget->widget($args, $instance);
            $content = ob_get_clean();
            if ($this->divi_bloom_enabled) {
                $content = $this->replace_bloom_placeholders($content);
                $content = $this->find_and_protect($content, 'bloom', 'bloom');
            } else {
                $content = $this->find_and_show_notice($content, 'Bloom', 'bloom');
            }

            /**
             * Deliberately not escaped as a whole. This buffer is Bloom's
             * own rendered widget — its optin wrapper and the theme's widget
             * markup around it — with, on the protected branch, our
             * converted form substituted in. Everything we put into it is
             * escaped at the line it goes in: the converted form through
             * SpamKillFormEscaper::escape_output() in find_and_protect(),
             * the form-plus-hint likewise in find_and_show_notice().
             * Everything else here is the site's own output, which a form
             * allowlist is not entitled to rewrite. Same shape as the
             * the_content filters above.
             */
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Bloom's own widget output; every fragment SpamKill inserts into it is escaped by SpamKillFormEscaper::escape_output() at its injection line (find_and_protect / find_and_show_notice).
            echo $content;
            return false;
        }
        return $instance;
    }

    /**
     * For Bloom
     */
    function footer_start()
    {
        ob_start();
    }

    /**
     * For Bloom
     */
    function footer_end()
    {
        $this->in_footer = true;
        $footer = ob_get_clean();

        if ($this->divi_bloom_enabled) {
            $footer = $this->replace_bloom_placeholders($footer);
            $footer = $this->find_and_protect($footer, 'bloom', 'bloom');
        } else {
            $footer = $this->find_and_show_notice($footer, 'Bloom', 'bloom');
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the buffered page footer (Bloom renders its optins there); every fragment SpamKill inserts into it is escaped by SpamKillFormEscaper::escape_output() at its injection line (find_and_protect / find_and_show_notice). Escaping the whole footer would print it as text.
        echo $footer;

        /**
         * The handler script belongs to converted optins only. With the
         * toggle off nothing on the page is SpamKill's, and the script's
         * click handler used to take over Bloom's own subscribe buttons
         * anyway - a page-level submit on top of Bloom's AJAX call, which
         * reloaded the page mid-request: every native placement "did
         * nothing" after the click (sandbox, 2026-09-11).
         */
        if ($this->divi_bloom_enabled) $this->print_script_tag();
    }

    /**
     * For Bloom (Support)
     * 
     * this is called from 5 places
     */
    function replace_bloom_placeholders($html)
    {
        $placeholders = [
            'Name' => [
                'name' => 'first_name',
                'type' => 'text',
                'class' => 'et_bloom_subscribe_name',
            ],
            'First Name' => [
                'name' => 'first_name',
                'type' => 'text',
                'class' => 'et_bloom_subscribe_name',
            ],
            'Last Name' => [
                'name' => 'last_name',
                'type' => 'text',
                'class' => 'et_bloom_subscribe_last',
            ],
            'Email' => [
                'name' => 'email',
                'type' => 'email',
                'class' => 'et_bloom_subscribe_email',
            ],
        ];

        foreach ($placeholders as $placeholder => $field) {
            $search = 'placeholder="' . $placeholder . '"';
            $replace = 'name="' . $field["name"] . '" type="' . $field["type"] . '" placeholder="' . $placeholder . '" class="' . $field['class'] . '"';
            $html = str_replace($search, $replace, $html);
        }

        return $html;
    }

    function find_and_protect($content, $plugin_identifier = 'divi', $ignore = '')
    {
        $pattern = '/<form.*?<\/form>/s';
        preg_match($pattern, $content, $matches);

        if (sizeof($matches) > 0) {

            $bloom_inline_form_pattern = '/<div.*?class=["|\']et_bloom_inline_form.*?<\/div>/s';
            preg_match($bloom_inline_form_pattern, $content, $bloom_inline_matches);

            $elementor_pattern = '/data-elementor-type/s';
            preg_match($elementor_pattern, $content, $elementor_matches);

            /**
             * The inline-optin branch is Bloom's. It used to run for the
             * Divi caller too, so with Divi protection on and Bloom
             * protection OFF an inline or below-post optin still left as a
             * converted form - carrying plugin_identifier=divi, so its
             * replay went to the Divi handler and Bloom never subscribed
             * anyone (sandbox, 2026-09-11). The Divi caller now falls
             * through to the loop below, where owned_by() skips Bloom's
             * forms.
             */
            if ($plugin_identifier === 'bloom' && sizeof($bloom_inline_matches) > 0) {

                require_once SPAMKILL_DIR . '/lib/simplehtmldom/simple_html_dom.php';
                $html = \SpamKill\SimpleHtmlDom\str_get_html($content);

                /**
                 * str_get_html() returns false for empty input or anything
                 * over MAX_FILE_SIZE (600KB) — Divi builder pages routinely
                 * exceed that. Bail out rather than fatal on ->find().
                 */
                if (!$html) {
                    return $content;
                }

                $forms = $html->find('.et_bloom_inline_form');

                foreach ($forms as $formEl) {
                    $form = $formEl->innertext;

                    // Already proxied on an earlier pass: converting a converted form is never right.
                    if (preg_match('/action=.*protect\.spamkill\.dev/', $form)) continue;

                    $updated_form = $this->replace_bloom_placeholders($form);
                    $protected_form =  $this->protect_form($updated_form, $plugin_identifier); // protect bloom inline forms
                    $search = '/<\/form>/';
                    $replace = self::bloom_optin_field($updated_form)
                        . '<input type="hidden" name="plugin_identifier" value="' . $plugin_identifier . '" ></form>';
                    $protected_form = preg_replace($search, $replace, $protected_form, 1);

                    // Our fragment goes into Bloom's markup through the final escaping step.
                    $formEl->innertext = SpamKillFormEscaper::escape_output($protected_form);
                }

                $content = $html->save();
                $html->clear();
            } else if (sizeof($elementor_matches) > 0) {
                return $content; // do not handle elementor matches
            } else {
                preg_match_all($pattern, $content, $forms);
                $forms = $forms[0];
                foreach ($forms as $current_form) {
                    /**
                     * Skip this form, don't abandon the page: another
                     * caller's form, a known-builder form (handled by its
                     * own integration) or an already-proxied one must not
                     * stop the forms after it from being protected.
                     */
                    if (!self::owned_by($current_form, $plugin_identifier)) continue;

                    if (self::is_known_form($current_form, $ignore)) continue;

                    if (preg_match('/action=.*protect\.spamkill\.dev/', $current_form)) continue;

                    $protected_form =  $this->protect_form($current_form, $plugin_identifier);
                    $search = '/<\/form>/';
                    $replace = self::bloom_optin_field($current_form)
                        . '<input type="hidden" name="plugin_identifier" value="' . $plugin_identifier . '" ></form>';
                    $protected_form = preg_replace($search, $replace, $protected_form, 1);

                    // Our fragment goes into the site's content through the final escaping step.
                    $content = str_replace($current_form, SpamKillFormEscaper::escape_output($protected_form), $content);
                }
            }
        }

        return $content;
    }

    /**
     * Whether a form is the caller's to protect.
     *
     * Each toggle governs its own forms. The Bloom passes (below-post and
     * inline content, the widget, the buffered footer) protect Bloom's
     * optins and nothing else - the footer pass in particular used to sweep
     * up every other form printed there and convert it as a Bloom optin,
     * which no replay could complete. The Divi pass protects everything
     * except Bloom's optins, so turning Bloom protection off really leaves
     * them to Bloom, whatever the Divi toggle says. Bloom's markup carries
     * its et_bloom_ classes inside the form element itself.
     */
    private static function owned_by($form, $plugin_identifier)
    {
        $is_bloom = strpos($form, 'et_bloom') !== false;
        return $plugin_identifier === 'bloom' ? $is_bloom : !$is_bloom;
    }

    /**
     * Whether this form belongs to a builder that has its own integration.
     *
     * The test is pure markup matching, but it lives on
     * SpamKillAnyFormProtection — a Pro-only object, and therefore absent
     * now that this class also runs on free installs to emit the
     * not-protected hint (SpamKillFreeNotices). Without it there is no Pro
     * integration that could have claimed the form either, so "not known"
     * is the correct answer rather than a fatal; the free-mode hint is
     * builder-agnostic, so nothing gets mislabelled by saying so.
     *
     * With one exception, tested first because it holds in either mode: the
     * native comment/review form is claimed by SpamKillWPCommentProtect,
     * which is the *only* integration a free install ships. Falling through
     * to "not known" there was wrong precisely where free mode is right —
     * see SpamKill::is_native_comment_form().
     */
    private static function is_known_form($form, $ignore = '')
    {
        if (SpamKill::is_native_comment_form($form)) return true;

        global $spamkill_any_form;
        if (!$spamkill_any_form) return false;
        return $spamkill_any_form->is_known($form, $ignore);
    }

    /**
     * A hidden field carrying the optin's identity through the proxy round
     * trip.
     *
     * Bloom puts that identity on the submit button as data attributes, and
     * data attributes are not submitted. Without it the return page has no
     * way to tell which optin was used, so bloom_post_handler() fell back to
     * the first .et_bloom_submit_subscription in the DOM. On a page holding
     * several optins that is always the earliest one — the content optin
     * beats a widget, and popups and fly-ins render into wp_footer — so the
     * widget, popup and fly-in replays all completed the inline optin
     * instead of their own.
     *
     * Restricted to a conservative character class rather than escaped: the
     * value is interpolated into a preg_replace() replacement string, where
     * a stray backslash or dollar sign would be read as a backreference.
     * Anything that is not a Bloom optin yields an empty string, so the
     * Divi callers are unaffected.
     */
    private static function bloom_optin_field($form)
    {
        if (!preg_match('/data-(?:current_)?optin_id=["\']([A-Za-z0-9_-]+)["\']/', $form, $matches)) {
            return '';
        }

        return '<input type="hidden" name="spamkill_bloom_optin" value="' . esc_attr($matches[1]) . '" >';
    }

    /**
     * Find forms and show a notice below the form that they could be protected
     */
    function find_and_show_notice($content, $plugin_name = 'Divi', $ignore = '')
    {
        // The notice is admin-only; bail before any per-form work for everyone else.
        if (!current_user_can('manage_options')) return $content;

        /**
         * One pass, one notice per form.
         *
         * The old loop str_replace()d each match into the whole document, so
         * two byte-identical forms on a page — the same optin below the post
         * and again inside a locked container, say — each picked up a notice
         * on every iteration and came out carrying one per form on the page.
         */
        $replaced = preg_replace_callback(
            '/<form.*?<\/form>/s',
            function ($match) use ($plugin_name, $ignore) {
                $current_form = $match[0];

                // Known form — handled independently, same as in
                // find_and_protect() above.
                if (self::is_known_form($current_form, $ignore)) return $current_form;

                if (preg_match('/action=.*protect\.spamkill\.dev/', $current_form)) return $current_form;

                // The form and the hint under it leave as one escaped fragment (round 6).
                SpamKillRequestHandler::keep_gravity_inline_behaviour($current_form);
                return SpamKillFormEscaper::escape_output($current_form . SpamKill::builder_not_protected_notice($plugin_name));
            },
            $content
        );

        // preg_replace_callback returns null only on PCRE error — keep the
        // content untouched rather than blanking the post body.
        return $replaced === null ? $content : $replaced;
    }

    function bloom_below_post_and_inline_forms($content)
    {
        /**
         * Elegant Themes (ET) Core Checking
         */
        if (!defined('ET_CORE')) return $content;

        /**
         * Check bloom clue.
         *
         * Recomputed per pass, not latched: the_content runs once per post,
         * so a sticky true made every later post on an archive look like it
         * carried an optin.
         */
        $bloom_clue = '/\b(et_bloom_below_post|et_bloom_inline_form)\b/s';
        $this->bloom_post_clue = (bool) preg_match($bloom_clue, $content);
        $this->bloom_notice_added = false;

        if ($this->bloom_post_clue) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence-only check on our own post-submit redirect marker, so a returning submission is not re-converted; nothing is written.
            $spamkill_divi = isset($_GET['spamkill_divi']);
            if (!$spamkill_divi) {
                /**
                 * The enabled test belongs here, not on the guard above.
                 * While it gated the whole block the notice branch was
                 * unreachable, so this surface silently showed nothing when
                 * Bloom protection was off — unlike the widget and footer
                 * placements, which have always hinted.
                 */
                if ($this->divi_bloom_enabled) {
                    $content = $this->replace_bloom_placeholders($content);
                    $content = $this->find_and_protect($content, 'bloom', 'bloom');
                } else {
                    // Protection is off: hint, but leave the markup alone.
                    $content = $this->find_and_show_notice($content, 'Bloom', 'bloom');
                    $this->bloom_notice_added = true;
                }
            }
        }

        return $content;
    }

    function bloom_locked_forms($content)
    {
        /**
         * Elegant Themes (ET) Core Checking
         */
        if (!defined('ET_CORE')) return $content;

        /**
         * Check bloom clue
         */
        $bloom_clue = '/et_bloom_locked_container/s';
        if (preg_match($bloom_clue, $content)) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence-only check on our own post-submit redirect marker, so a returning submission is not re-converted; nothing is written.
            $spamkill_divi = isset($_GET['spamkill_divi']);
            if (!$spamkill_divi) {
                if ($this->divi_bloom_enabled) {
                    $content = $this->replace_bloom_placeholders($content);
                    $content = $this->find_and_protect($content, 'bloom', 'bloom');
                    // Only the protected path replays a submission, so only
                    // it needs the container snapshot to unlock afterwards.
                    $content = $this->get_locked_content($content);
                } else if (!$this->bloom_notice_added) {
                    /**
                     * Both bloom filters sit on the_content at the same
                     * priority and see the same string, so a page holding an
                     * inline optin *and* a locked container would otherwise
                     * get the hint stamped under every form twice.
                     */
                    $content = $this->find_and_show_notice($content, 'Bloom', 'bloom');
                }
            }
        }

        return $content;
    }

    /**
     * Snapshot the locked-content nodes so the unlock can restore them.
     *
     * This one stays inline deliberately; it is position-dependent, not
     * merely un-enqueued. The script captures live DOM node references to
     * .et_bloom_locked_content, and bloom_unlock_content() in
     * js/bloom-frontend-handler.js later puts those exact nodes back with
     * replaceWith() once the visitor has converted. It therefore has to run
     * at a point where the containers are already parsed but Bloom's own
     * scripts have not yet acted on them, which is exactly here — appended
     * to the content it is snapshotting, inside the_content.
     *
     * Neither enqueue window reproduces that. In the head the containers do
     * not exist yet, so querySelectorAll finds nothing. In the footer this
     * would be registered during the_content, later than Bloom's own
     * wp_enqueue_scripts registration, so it would print after Bloom's
     * script rather than before it.
     *
     * The failure mode if that ordering is lost is quiet and one-sided: the
     * page looks correct, the optin submits, and the content it was gating
     * simply never unlocks.
     *
     * The tag markup itself is built with wp_get_inline_script_tag() —
     * core's supported way to emit a script tag outside the enqueue queue —
     * but the position stays what it is: appended to the content string,
     * because the position is the point.
     */
    function get_locked_content($content)
    {
        $collect_js = 'var bloom_locked_containers = [];'
            . 'var et_bloom_locked_containers = document.querySelectorAll(".et_bloom_locked_container");'
            . 'if (et_bloom_locked_containers.length) {'
            . '    var i = 0;'
            . '    et_bloom_locked_containers.forEach(function (container) {'
            . '        var this_el = container,'
            . '            content = this_el.querySelector(".et_bloom_locked_content"),'
            . '            form = this_el.querySelector(".et_bloom_locked_form"),'
            . '            page_id = this_el.querySelector("page_id"),'
            . '            optin_id = this_el.querySelector("optin_id");'
            . '        this_el.dataset.container_id = i;'
            . '        bloom_locked_containers.push(content);'
            . '        i++;'
            . '    });'
            . '}';

        /**
         * Collapsed to a single physical line before the append. This tag
         * rides inside post content, and a late nl2br() or re-added
         * wpautop() above our 99999 priority injects <br /> between
         * newlines — including inside a script element, where it is a
         * SyntaxError and the unlock silently never happens. The old
         * hand-built tag was newline-free for exactly that reason;
         * wp_get_inline_script_tag()'s newline padding is cosmetic and safe
         * to strip (the JS body itself contains none).
         */
        $collect = str_replace(array("\r", "\n"), '', wp_get_inline_script_tag($collect_js));

        return $content . $collect;
    }

    function filter_content($content)
    {
        /**
         * Skip Divi processing during AJAX, but return the content
         * unchanged — this is a the_content filter, so returning false
         * blanks the post body in any AJAX render (quick view, infinite
         * scroll, builder previews).
         */
        if (defined('DOING_AJAX') && DOING_AJAX) return $content;

        /**
         * Elegant Themes (ET) Core Checking
         */
        if (!defined('ET_CORE')) return $content;

        if ($this->divi_form_enabled) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence-only check on our own post-submit redirect marker, so a returning submission is not re-converted; nothing is written.
            $spamkill_divi = isset($_GET['spamkill_divi']);
            if (!$spamkill_divi) {
                $content = $this->find_and_protect($content);
            }
        } else {
            $content = $this->find_and_show_notice($content);
        }

        return $content;
    }

    private function protect_form($current_form, $plugin_identifier)
    {
        /**
         * Don't handle Elementor Forms (Elementor and Divi are both page builders)
         *
         * strpos, not str_contains: the plugin declares "Requires PHP: 7.2"
         * and str_contains is PHP 8.0+, so every protected Divi/Bloom form
         * fatalled on a PHP 7.x site. Nothing covered protect_form() until
         * the Bloom widget test, which is why it went unnoticed.
         */
        if (strpos($current_form, 'elementor-form') !== false) return $current_form;

        $start =  '[spamkill shortcode="' . $plugin_identifier . '" ]';
        $end = '[/spamkill]';
        $content = $start . $current_form . $end;
        $protected_form = do_shortcode($content);
        if ($this->in_footer) {
            global $spamkill;
            // Same validation the footer echo applies; see SpamKill::validate_platform_script().
            $scripts = SpamKill::validate_platform_script(get_option($spamkill->script_option));
            $protected_form .= $scripts; // manually add the scripts if in footer execution

        }
        return $protected_form;
    }

    /**
     * Sometime it is too late when we need the script
     * 
     * WordPress enqueue scripts are already run
     */
    function print_script_tag()
    {
        SpamKillRequestHandler::print_dynamic_handler_script('spamkill_bloom', array(
            'status' => 'before_submit',
        ), 'bloom-frontend-handler.js');
    }
}
