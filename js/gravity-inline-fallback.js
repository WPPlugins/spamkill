/**
 * Restores what Gravity Forms' inline onclick handlers do — when, and only
 * when, those handlers are absent.
 *
 * Gravity keeps two behaviours in inline event handlers on its buttons:
 * multi-page paging (Next/Previous set the target page number and submit)
 * and the link-style submit control (a type="button", or an anchor in
 * legacy markup, that submits through its onclick). SpamKill's output
 * escape strips every on* attribute — from a converted form and from a
 * form served natively through the shortcode alike — so without this those
 * buttons would render and do nothing.
 *
 * Scope, deliberately narrow: only inside .gform_wrapper; only a button
 * whose onclick is genuinely absent, so a form Gravity rendered untouched
 * keeps its own handlers and this never fires; paging is linear ±1, which
 * is what Gravity's generated handlers do on a standard form (conditional
 * page routing is evaluated server-side after the post, for Gravity too).
 * Submits the way the stripped handler did: jQuery .trigger('submit', [true])
 * - except Previous on a converted page, which posts straight to the site
 * (see postToSite).
 *
 * Loads standalone — no localized data, no spamkill_front — because it is
 * enqueued in the footer by every path that serves a Gravity form through
 * the shortcode, including the native ones the frontend handler never
 * joins.
 */
(function () {
    if (window.sk_gf_inline_fallback_armed) return;
    window.sk_gf_inline_fallback_armed = true;

    function submitForm(form) {
        if (window.jQuery) {
            window.jQuery(form).trigger('submit', [true]);
        } else if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
    }

    /**
     * data-formid and the gform_<id> id both survive the escape and the
     * conversion, so the paging inputs can be found by id.
     */
    function formId(form) {
        var attr = form.getAttribute('data-formid');
        if (attr) return attr;

        var fromId = /^gform_(\d+)$/.exec(form.getAttribute('id') || '');
        return fromId ? fromId[1] : '';
    }

    function pageNumber(container) {
        var m = container ? /^gform_page_\d+_(\d+)$/.exec(container.id || '') : null;
        return m ? parseInt(m[1], 10) : 0;
    }

    /**
     * The page the visitor is on, from the markup Gravity renders for it
     * — NOT from the gform_source_page_number_N hidden input. On a
     * converted form the conversion API moves hidden inputs that carry a
     * value into its encrypted blob, so that input is simply absent from
     * the served page (seen live 2026-09-11: converted page 2, no source
     * input, Previous dead). The .gform_page container the button sits
     * in is rendered for every page and its id ends in the page number;
     * the visible page is the second choice, the source input the last.
     */
    function currentPage(button, form, id) {
        var own = pageNumber(button.closest('.gform_page'));
        if (own) return own;

        var pages = form.querySelectorAll('.gform_page');
        for (var i = 0; i < pages.length; i++) {
            if (pages[i].style.display !== 'none') {
                var visible = pageNumber(pages[i]);
                if (visible) return visible;
            }
        }

        var source = form.querySelector('#gform_source_page_number_' + id);
        return source ? (parseInt(source.value, 10) || 1) : 0;
    }

    /**
     * Gravity reads gform_target_page_number_N from the POST; the same
     * blob rule can have removed that input too (its value is 0 only on
     * the last page), so it is recreated when missing.
     */
    function targetInput(form, id) {
        var target = form.querySelector('#gform_target_page_number_' + id);
        if (target) return target;

        target = document.createElement('input');
        target.type = 'hidden';
        target.className = 'gform_hidden';
        target.name = 'gform_target_page_number_' + id;
        target.id = 'gform_target_page_number_' + id;
        form.appendChild(target);
        return target;
    }

    /**
     * A hidden field, created on first use.
     *
     * For the intent fields: fields the conversion API never saw travel
     * through the proxy verbatim — that is how plugin_identifier reaches
     * the replay — whereas Gravity's own paging inputs come back from the
     * blob the API built at render time (target 0 on the last page), so a
     * Next click on a converted page would replay with the wrong target.
     * The Gravity replay filter (SpamKillGravity::apply_paging_intent)
     * writes these over Gravity's fields before the replay POST.
     */
    function record(form, name, value) {
        var input = form.querySelector('input[name="' + name + '"]');
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            form.appendChild(input);
        }
        input.value = value;
    }

    /** A converted form posts to the proxy; a natively served one to the site. */
    function isConverted(form) {
        return String(form.getAttribute('action') || '').indexOf('protect.spamkill.dev') !== -1;
    }

    /**
     * Gravity name -> converted name, localized by
     * SpamKillGravity::enqueueFunctionOverrides() for conditional logic on
     * every converted render. wp_localize_script keeps one per page, so on
     * a page with two converted forms one of them sees the other's map:
     * a map is applied only where it names controls actually in the form.
     */
    function fieldMap() {
        var localized = window.spamkill_gravity_overrides;
        var map = localized && localized.fieldmap;
        return map && typeof map === 'object' ? map : null;
    }

    function byName(form, name) {
        return form.querySelectorAll('[name="' + String(name).replace(/["\\]/g, '\\$&') + '"]');
    }

    /**
     * Previous on a converted page: post straight to the site, as Gravity's
     * own handler does on a native page.
     *
     * The converted form's action is the proxy, and the proxy checks the
     * email on every post it receives: a Previous click with the page's
     * email field still empty came back as Error 2003 (sandbox,
     * 2026-09-11), and that is exactly the state a visitor is in when they
     * want to go back. Gravity never validates a backwards step, so the
     * proxy has nothing to add to one. The controls the API renamed get
     * their Gravity names back from the field map; the empty decoy the API
     * left under each Gravity name is disabled (it sits after the real
     * control, so PHP would otherwise keep its empty value); the hidden
     * inputs the API moved into its blob, which Gravity reads from the
     * post, are rebuilt from what the page knows; the proxy's own fields
     * stay home. Submitted with the native method, so no submit event is
     * raised: neither the proxy's page script nor Gravity's double-submit
     * latch sees it. Returns false when the map cannot be applied, and the
     * caller keeps the proxy round trip.
     *
     * Known cost: hidden inputs the API moved into its blob that the page
     * cannot rebuild - gform_unique_id, gform_uploaded_files, a Hidden
     * field's value - are not in this post. Gravity issues a fresh unique
     * id; a file uploaded on an earlier page has to be chosen again.
     */
    function postToSite(form, id, current, target) {
        var map = fieldMap();
        if (!map) return false;

        var pairs = [];
        for (var original in map) {
            if (!Object.prototype.hasOwnProperty.call(map, original)) continue;
            var renamed = byName(form, map[original]);
            if (renamed.length) pairs.push({ original: original, controls: renamed });
        }
        if (!pairs.length) return false;

        var i, j;
        for (i = 0; i < pairs.length; i++) {
            var decoys = byName(form, pairs[i].original);
            for (j = 0; j < decoys.length; j++) decoys[j].disabled = true;
            for (j = 0; j < pairs[i].controls.length; j++) pairs[i].controls[j].name = pairs[i].original;
        }

        var ours = form.querySelectorAll('[name^="sk_"], [name^="spamkill_"], [name="plugin_identifier"], [name="formdata"], [name="formid"], [name="formname"], [name="version_hash"]');
        for (i = 0; i < ours.length; i++) ours[i].disabled = true;

        record(form, 'gform_submit', id);
        record(form, 'is_submit_' + id, '1');
        record(form, 'gform_source_page_number_' + id, String(current));
        targetInput(form, id).value = target;

        form.setAttribute('action', window.location.href.split('#')[0] + '#gf_' + id);
        HTMLFormElement.prototype.submit.call(form);
        return true;
    }

    function page(button, form, event) {
        var id = formId(form);
        if (id === '') return;

        var current = currentPage(button, form, id);
        if (!current) return;

        var backwards = button.className.indexOf('gform_previous_button') !== -1;
        var target = backwards ? Math.max(current - 1, 1) : current + 1;

        event.preventDefault();

        if (backwards && isConverted(form) && postToSite(form, id, current, target)) return;

        targetInput(form, id).value = target;
        record(form, 'spamkill_gf_form_id', id);
        record(form, 'spamkill_gf_target_page', target);
        record(form, 'spamkill_gf_source_page', current);

        submitForm(form);
    }

    document.addEventListener('click', function (event) {
        var origin = event.target;
        if (!origin || !origin.closest) return;

        var button = origin.closest('.gform_next_button, .gform_previous_button, .gform_button');
        if (!button || button.getAttribute('onclick')) return;

        var form = button.closest('.gform_wrapper form');
        if (!form) return;

        if (button.className.indexOf('gform_next_button') !== -1 || button.className.indexOf('gform_previous_button') !== -1) {
            page(button, form, event);
            return;
        }

        /**
         * The link-style submit control submits only through its onclick.
         * A real type="submit" control submits on its own and is left to
         * the browser.
         */
        var type = String(button.getAttribute('type') || '').toLowerCase();
        if (button.tagName === 'A' || type === 'button') {
            event.preventDefault();
            submitForm(form);
        }
    });
})();
