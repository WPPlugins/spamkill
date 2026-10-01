/**
 * Makes Contact Form 7's own client-side validation work on a converted
 * form.
 *
 * CF7 (6.x) validates on every field change from a schema it fetches per
 * form, keyed by the form's ORIGINAL field names (your-name, your-email).
 * The conversion API renames every real field to an sk_* name and adds
 * decoys, hidden by position — one of which may carry the original name,
 * empty. So on a converted form CF7 judged every touched field empty and
 * printed "Please fill out this field." under each one.
 *
 * What CF7's validate() does, read from its served script: copy the
 * schema synchronously from wpcf7.schemas.get(form.wpcf7.id); build a
 * FormData from the controls inside every .wpcf7-form-control-wrap; run
 * the swv rules; match the results back to wraps by data-name. So two
 * things are enough, and nothing else is touched:
 *
 *   - once per form, each wrap's data-name is pointed at the real control
 *     inside it (the one not hidden by position), so results land on the
 *     right wrap;
 *   - for the duration of each validate() call the schema's rules are
 *     pointed at the same names, then the fetched schema is put back —
 *     it is shared by every instance of the same form on the page, and
 *     each instance was converted separately with different names.
 *
 * Native forms are never touched. Loads before or after CF7's script
 * depending on enqueue order, so it waits for wpcf7 briefly.
 */
(function () {
    var PROXY = /protect\.spamkill\.dev/;
    var SKIP_TYPES = ['button', 'image', 'reset', 'submit'];

    function converted(form) {
        return !!form && form.nodeName === 'FORM' && PROXY.test(form.getAttribute('action') || '');
    }

    /**
     * The real control inside a wrap. The API hides its decoys with an
     * inline position, and CF7's own class survives only on the real one.
     */
    function realControl(wrap) {
        var controls = wrap.querySelectorAll('input, textarea, select');
        var fallback = null;
        for (var i = 0; i < controls.length; i++) {
            var control = controls[i];
            if (!control.name || SKIP_TYPES.indexOf(control.type) !== -1) continue;
            if (/position\s*:\s*absolute/i.test(control.getAttribute('style') || '')) continue;
            if (control.classList.contains('wpcf7-form-control')) return control;
            if (!fallback) fallback = control;
        }
        return fallback;
    }

    function fieldName(control) {
        return control.name.replace(/\[\]$/, '');
    }

    /** Original name -> renamed, and the wraps re-pointed; once per form. */
    function remap(form) {
        if (form.spamkillCf7Map) return form.spamkillCf7Map;

        var map = {};
        var wraps = form.querySelectorAll('.wpcf7-form-control-wrap[data-name]');
        for (var i = 0; i < wraps.length; i++) {
            var control = realControl(wraps[i]);
            if (!control) continue;

            var original = wraps[i].getAttribute('data-name');
            var renamed = fieldName(control);
            if (renamed === '' || renamed === original) continue;

            map[original] = renamed;
            wraps[i].setAttribute('data-name', renamed);
        }

        form.spamkillCf7Map = map;
        return map;
    }

    function copyOf(object) {
        var copy = {};
        for (var key in object) {
            if (Object.prototype.hasOwnProperty.call(object, key)) copy[key] = object[key];
        }
        return copy;
    }

    /** New rule objects with renamed fields; composite rules (all/any) recurse. */
    function remapRules(rules, map) {
        return rules.map(function (rule) {
            var copy = copyOf(rule);
            if (copy.field && map[copy.field]) copy.field = map[copy.field];
            if (Array.isArray(copy.rules)) copy.rules = remapRules(copy.rules, map);
            return copy;
        });
    }

    function install() {
        if (typeof wpcf7 === 'undefined' || typeof wpcf7.validate !== 'function' || !wpcf7.schemas) return false;
        if (wpcf7.validate.spamkill) return true;

        var original = wpcf7.validate;

        var patched = function (form, options) {
            if (!converted(form) || !form.wpcf7) return original.apply(this, arguments);

            var id = form.wpcf7.id;
            var schema = wpcf7.schemas.get(id);
            if (!schema || !Array.isArray(schema.rules)) return original.apply(this, arguments);

            var swapped = copyOf(schema);
            swapped.rules = remapRules(schema.rules, remap(form));

            // validate() copies the schema synchronously, so it can be put back right after the call.
            wpcf7.schemas.set(id, swapped);
            try {
                return original.apply(this, arguments);
            } finally {
                wpcf7.schemas.set(id, schema);
            }
        };
        patched.spamkill = true;

        wpcf7.validate = patched;

        // Forms already on the page are re-pointed now; one inserted later is handled at its first validation.
        var forms = document.querySelectorAll('form.wpcf7-form');
        for (var i = 0; i < forms.length; i++) {
            if (converted(forms[i])) remap(forms[i]);
        }
        return true;
    }

    if (!install()) {
        var attempts = 0;
        var timer = setInterval(function () {
            if (install() || ++attempts >= 40) clearInterval(timer);
        }, 250);
    }
})();
