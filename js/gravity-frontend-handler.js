document.addEventListener('DOMContentLoaded', domcontentloaded);

function domcontentloaded() {
    if (spamkill_gravity.status === 'before_submit') {
        gravity_before_submit();
    } else {
        gravity_post_handler();
    }
};

function gravity_before_submit() {
    let gravityforms = document.querySelectorAll('.gform_wrapper form');
    for (let i = 0; i < gravityforms.length; i++) {
        spamkill_front.create_and_add_hidden_field('version_hash', gf_global.version_hash, gravityforms[i])
        spamkill_front.create_and_add_hidden_field('plugin_identifier', 'gravity', gravityforms[i])
    }

    jQuery(document).on('change keyup', '.gfield input, .gfield select, .gfield textarea', function (event) {
        /**
         * Defined by js/gravity-overrides.js, which gravity-overrides-init.js
         * injects only once a conversion has a cached fieldmap. After a
         * failed conversion this handler is enqueued but the overrides never
         * are, and an unguarded call here threw on every keystroke — inside
         * jQuery's dispatch, which also aborts Gravity's own listeners queued
         * behind it for the same event.
         */
        if (typeof sk_gf_raw_input_change === 'function') sk_gf_raw_input_change(event, this);
    });

    /**
     * Required-field enforcement for converted forms.
     *
     * Gravity has no client-side required check of its own: it renders the
     * form with `novalidate` and leans on server-side validation
     * re-rendering the page. Unprotected that costs one same-page POST. On
     * a protected form the submission instead leaves the site for
     * protect.spamkill.dev and only reaches Gravity once the proxy has sent
     * the visitor back, so an empty required field bought a full off-site
     * round trip before anything told them.
     *
     * Capture phase, on document, is the only workable hook: the
     * conversion API appends its own capture-phase submit listener to the
     * form that calls stopPropagation(), so bubble-phase and delegated
     * listeners never see the event. Capture runs top-down, so document
     * gets it first.
     */
    document.addEventListener('submit', sk_gf_required_guard, true);

    /**
     * Retract a message as soon as the visitor answers it. Without this the
     * only thing that clears an error is the next submit attempt, so a
     * field the visitor has already filled goes on being flagged — and on a
     * page where several fields were flagged at once, all of them do.
     *
     * Both event types are needed and neither is redundant: 'input' covers
     * typing, 'change' covers selects, checkboxes, radios and file inputs.
     */
    document.addEventListener('input', sk_gf_revalidate_field);
    document.addEventListener('change', sk_gf_revalidate_field);

    /**
     * Multi-page paging and the link-style submit control live in inline
     * onclick handlers that the output escape strips. Their fallback is
     * js/gravity-inline-fallback.js — standalone, because a Gravity form
     * served natively through the shortcode loses the same handlers
     * without ever loading this file; PHP enqueues it alongside.
     */
}

/** Host of the submission proxy — the marker for "this form was converted". */
const SK_GF_PROXY_HOST = 'protect.spamkill.dev';

function sk_gf_required_guard(event) {
    let form = event.target;
    if (!form || form.nodeName !== 'FORM') return;

    /**
     * Only converted forms. A form still posting to its own page keeps
     * Gravity's native behaviour, which this must not change.
     */
    if (String(form.action || '').indexOf(SK_GF_PROXY_HOST) === -1) return;

    /**
     * Only Gravity's. This listener sits on document, and another builder's
     * form on the same page is just as likely to be converted — CF7 also
     * marks required fields with aria-required, but has no .gfield to hang
     * a message off, so it would be blocked with nothing to show for it.
     */
    if (!form.closest || !form.closest('.gform_wrapper')) return;

    sk_gf_clear_required_errors(form);

    let empty = sk_gf_empty_required_fields(form);
    if (empty.length === 0) return;

    event.preventDefault();
    event.stopPropagation();

    sk_gf_release_submit_lock(form);
    sk_gf_mark_required_errors(form, empty);
}

/**
 * Undo Gravity's in-flight submission flag after cancelling a submit.
 *
 * Gravity guards against double submissions from the button itself:
 *
 *   onclick='if(window["gf_submitting_1"]){return false;} window["gf_submitting_1"]=true;'
 *
 * It clears that flag on a page load or an ajax response — neither of which
 * happens when the guard above cancels the event. So the first click set the
 * flag, the submit was blocked, and every click after that returned false at
 * the onclick and never dispatched a submit event at all: the button was
 * dead, and since this guard is the only thing that clears its own messages,
 * they were stranded on the page for good.
 *
 * Unprotected Gravity never hits this — nothing cancels a submit client-side
 * there, and the full page reload resets the flag.
 */
function sk_gf_release_submit_lock(form) {
    let formId = sk_gf_submitting_form_id(form);
    if (formId !== '') window['gf_submitting_' + formId] = false;
}

/**
 * The form id the gf_submitting_ flag is keyed on.
 *
 * data-formid and the gform_<id> id both survive the conversion, so they are
 * the primary source. The button's own onclick is the fallback: it names the
 * exact flag we have to undo, so it stays right even if a Gravity release
 * changes where the id is published. A locked button is a form nobody can
 * submit, which is worth the second lookup.
 */
function sk_gf_submitting_form_id(form) {
    let attr = form.getAttribute('data-formid');
    if (attr) return attr;

    let fromId = /^gform_(\d+)$/.exec(form.getAttribute('id') || '');
    if (fromId) return fromId[1];

    let button = form.querySelector('.gform_button, [type="submit"]');
    let onclick = button ? String(button.getAttribute('onclick') || '') : '';
    let fromOnclick = /gf_submitting_(\w+)/.exec(onclick);

    return fromOnclick ? fromOnclick[1] : '';
}

/**
 * Clear a field's error once it is answered.
 *
 * Scoped by the .spamkill-gfield-error marker, so — like
 * sk_gf_clear_required_errors — this only ever removes what the guard added
 * and leaves a server-side validation error from a previous attempt alone.
 *
 * The whole .gfield is the unit, not the single input that fired the event:
 * a checkbox or radio group is one required field spread over many inputs,
 * and it is answered when any one of them is.
 */
function sk_gf_revalidate_field(event) {
    let field = event.target;
    if (!field || !field.closest) return;

    let container = field.closest('.spamkill-gfield-error');
    if (!container) return;

    let form = field.closest('form');
    if (!form) return;

    let required = container.querySelectorAll(
        'input[aria-required="true"], select[aria-required="true"], textarea[aria-required="true"]'
    );

    for (let i = 0; i < required.length; i++) {
        if (required[i].disabled || !sk_gf_is_rendered(required[i])) continue;
        if (sk_gf_field_is_empty(form, required[i])) return;
    }

    sk_gf_clear_field_error(container);
}

function sk_gf_clear_field_error(container) {
    let messages = container.querySelectorAll('.spamkill-validation-message');
    for (let i = 0; i < messages.length; i++) messages[i].remove();

    container.classList.remove('spamkill-gfield-error');
    container.classList.remove('gfield_error');

    /**
     * aria-invalid too, or the field stays in error for a screen reader
     * after the message a sighted visitor reads has gone.
     */
    let flagged = container.querySelectorAll('[aria-invalid="true"]');
    for (let j = 0; j < flagged.length; j++) flagged[j].removeAttribute('aria-invalid');
}

/**
 * The fields Gravity would reject as empty.
 *
 * `aria-required="true"` is the marker: the conversion preserves it on the
 * real fields and never sets it on the decoy inputs it injects alongside
 * them, so it selects exactly the fields Gravity will insist on. Anything
 * that can't be positively read as empty is left alone — a false positive
 * here would block a legitimate submission, which is far worse than the
 * round trip this saves.
 */
function sk_gf_empty_required_fields(form) {
    let empty = [], seen_groups = {};
    let fields = form.querySelectorAll(
        'input[aria-required="true"], select[aria-required="true"], textarea[aria-required="true"]'
    );

    for (let i = 0; i < fields.length; i++) {
        let field = fields[i];

        /**
         * Skip anything not rendered. That covers the inactive pages of a
         * multi-page form and, now that conditional logic works again,
         * fields their rules have hidden — Gravity does not validate
         * either server-side.
         */
        if (field.disabled || !sk_gf_is_rendered(field)) continue;

        /**
         * Never block a field we cannot annotate — a submission stopped
         * with no visible reason is worse than one that goes through.
         */
        if (!field.closest || !field.closest('.gfield')) continue;

        let type = String(field.type || '').toLowerCase();

        if (type === 'checkbox' || type === 'radio') {
            if (seen_groups[field.name]) continue;
            seen_groups[field.name] = true;
        }

        if (sk_gf_field_is_empty(form, field)) empty.push(field);
    }

    return empty;
}

/**
 * Whether one field reads as unanswered. Shared with the revalidation above
 * so a field can never be flagged by one rule and cleared by another.
 */
function sk_gf_field_is_empty(form, field) {
    let type = String(field.type || '').toLowerCase();

    if (type === 'checkbox' || type === 'radio') return !sk_gf_group_has_selection(form, field);
    if (type === 'file') return !field.files || field.files.length === 0;

    return String(field.value).trim() === '';
}

function sk_gf_is_rendered(element) {
    return !!(element.offsetWidth || element.offsetHeight || element.getClientRects().length);
}

function sk_gf_group_has_selection(form, field) {
    let inputs = form.querySelectorAll('input');
    for (let i = 0; i < inputs.length; i++) {
        if (inputs[i].name === field.name && inputs[i].checked) return true;
    }
    return false;
}

/**
 * Only ever clears what this guard added, so a validation error Gravity
 * rendered server-side on a previous attempt survives untouched.
 */
function sk_gf_clear_required_errors(form) {
    let flagged = form.querySelectorAll('.spamkill-gfield-error');
    for (let i = 0; i < flagged.length; i++) sk_gf_clear_field_error(flagged[i]);
}

function sk_gf_mark_required_errors(form, fields) {
    let message = (typeof spamkill_gravity_overrides !== 'undefined'
        && spamkill_gravity_overrides.required_message)
        ? spamkill_gravity_overrides.required_message
        : 'This field is required.';

    for (let i = 0; i < fields.length; i++) {
        let field = fields[i];
        field.setAttribute('aria-invalid', 'true');

        let container = field.closest ? field.closest('.gfield') : null;
        if (!container) continue;

        container.classList.add('gfield_error');
        container.classList.add('spamkill-gfield-error');

        /**
         * Gravity's own classes, so the theme styles this exactly like the
         * message its server-side validation would have rendered.
         */
        let note = document.createElement('div');
        note.className = 'gfield_validation_message gfield_description validation_message spamkill-validation-message';
        note.textContent = message;
        container.appendChild(note);
    }

    fields[0].focus();
    if (typeof fields[0].scrollIntoView === 'function') {
        fields[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
}

function post_to_url(path, data, method) {
    method = method || "post";

    var form = document.createElement("form");
    form.setAttribute("method", method);
    form.setAttribute("action", path);

    for (var id in data) {
        if (typeof data[id] === 'object' && data[id] !== null) {
            for (const nested_id in data[id]) {
                let new_id = id + '[' + nested_id + ']';

                var hiddenField = document.createElement("input");
                hiddenField.setAttribute("type", "hidden");
                hiddenField.setAttribute("name", new_id);
                hiddenField.setAttribute("value", data[id][nested_id]);
                form.appendChild(hiddenField);
            }
        } else {
            var hiddenField = document.createElement("input");
            hiddenField.setAttribute("type", "hidden");
            hiddenField.setAttribute("name", id);
            hiddenField.setAttribute("value", data[id]);

            form.appendChild(hiddenField);
        }
    }

    /**
     * Add the plugin identifier to the form
     */
    var hiddenField = document.createElement("input");
    hiddenField.setAttribute("type", "hidden");
    hiddenField.setAttribute("name", "plugin_identifier");
    hiddenField.setAttribute("value", "gravity");
    form.appendChild(hiddenField);

    /**
     * After POST indication
     */
    var hiddenField = document.createElement("input");
    hiddenField.setAttribute("type", "hidden");
    hiddenField.setAttribute("name", "gravity_post_status");
    hiddenField.setAttribute("value", "post_submit");
    form.appendChild(hiddenField);

    document.body.appendChild(form);
    form.submit();
}

function gravity_post_handler() {
    gravity_show_loading()
    post_to_url(spamkill_gravity.current_url, spamkill_gravity, 'POST');
    spamkill_front.prevent_resubmit();
}

function gravity_show_loading() {
    let spinner_src = gf_global.spinnerUrl;
    let spinner = document.createElement('img')
    spinner.src = spinner_src;
    spinner.classList.add('gform_ajax_spinner');

    let submit_button = document.querySelector('.gform_button');
    submit_button.parentNode.insertBefore(spinner, submit_button.nextSibling)
}