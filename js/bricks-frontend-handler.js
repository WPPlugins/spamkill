document.addEventListener('DOMContentLoaded', domcontentloaded);

function domcontentloaded() {
    if (spamkill_bricks.status === 'before_submit') {
        bricks_before_submit();
    } else {
        bricks_post_handler();
    }
}

function bricks_before_submit() {
    let bricks_forms = document.querySelectorAll('.brxe-form');
    bricks_forms.forEach(bricks_form => {
        spamkill_front.create_and_add_hidden_field('plugin_identifier', 'bricks', bricks_form);

        let bricks_id = bricks_form.id;

        bricks_form.addEventListener('submit', function () {
            spamkill_create_cookie('spamkill_bricks_id', bricks_id);
        });

        let submit = bricks_form.querySelector('.bricks-button');
        if (submit) {
            submit.addEventListener('click', function () {
                spamkill_create_cookie('spamkill_bricks_id', bricks_id);
            });
        }

    });
}

function bricks_post_handler() {

    let bricks_id = spamkill_read_cookie('spamkill_bricks_id');

    let data = spamkill_bricks;
    data['action'] = 'bricks_form_submit';
    /**
     * spamkill_read_cookie returns null when the cookie is missing (blocked,
     * cleared, or suppressed by a consent manager). Reading .substring on it
     * before the null check below threw and silently dropped the whole
     * submission, so guard it here.
     */
    if (bricks_id) {
        data['formId'] = bricks_id.substring(5);
    }
    data['nonce'] = bricksData.formNonce;
    data['postId'] = bricksData.postId;

    // Fall back to the document-wide lookup if the id doesn't resolve.
    let bricks_form = (bricks_id && document.getElementById(bricks_id)) || null;
    let bricks_loading_indicator = bricks_form
        ? bricks_form.getElementsByClassName('loading')[0]
        : document.getElementsByClassName('loading')[0];

    /**
     * Bricks sends these alongside the form fields and its server-side
     * actions read them back. The Redirect action in particular resolves
     * dynamic tags — {url_parameter:...} and form-field tags — against
     * them, so without them a custom redirect URL built from a query
     * parameter resolves empty. Our own round-trip marker is dropped so it
     * can't leak into a redirect target.
     */
    data['loopId'] = (bricks_form && bricks_form.dataset.loopObjectId)
        ? bricks_form.dataset.loopObjectId
        : bricksData.postId;
    data['referrer'] = spamkill_bricks.current_url || location.toString();
    data['urlParams'] = JSON.stringify(bricks_url_params());

    function show_bricks_loading() {
        if (bricks_loading_indicator) bricks_loading_indicator.style.display = 'block';
    }

    function hide_bricks_loading() {
        if (bricks_loading_indicator) bricks_loading_indicator.style.display = 'none';
    }

    show_bricks_loading();
    jQuery.post(spamkill_bricks.ajax_url, data, function (response) {
        hide_bricks_loading();

        let success = !!(response && response.success);
        let payload = (response && response.data) ? response.data : {};

        /**
         * Bricks' own handler fires these, and site code, Bricks
         * Interactions and third-party integrations hang post-submit
         * behaviour off them. SpamKill replaces that handler wholesale on a
         * protected form, so nothing fired them here.
         */
        document.dispatchEvent(new CustomEvent(
            success && payload.type === 'success' ? 'bricks/form/success' : 'bricks/form/error',
            { detail: { elementId: data['formId'] || '', formData: data, res: response } }
        ));

        show_message(payload.message, payload.type || (success ? 'success' : 'error'));

        /**
         * Post-submit navigation. Bricks resolves the Redirect action
         * server-side and returns the target as data.redirectTo, with an
         * optional data.redirectTimeout in milliseconds; data.refreshPage
         * is the sibling directive for "reload instead".
         *
         * This handler only ever rendered data.message, so on a protected
         * form the Redirect action — custom URL or confirmation page — ran
         * server-side and then silently did nothing in the browser.
         */
        if (success && payload.redirectTo) {
            setTimeout(function () {
                window.location.href = payload.redirectTo;
            }, parseInt(payload.redirectTimeout) || 0);
            return;
        }

        if (success && payload.refreshPage) {
            setTimeout(function () {
                window.location.reload();
            }, 1000);
            return;
        }

        // Only worth doing when we're staying on this page.
        if (success) spamkill_front.prevent_resubmit();
    });

    function show_message(content, type) {
        // Nothing to attach to — the form was removed or never resolved.
        let form = bricks_form || document.querySelector('.brxe-form');
        if (!form) return;

        let existing = form.querySelector('.message');
        if (existing) existing.remove();

        var outerDiv = document.createElement("div");
        outerDiv.className = "message " + (type || 'success');

        var innerDiv = document.createElement("div");
        innerDiv.className = "text";

        /**
         * Bricks returns per-field validation failures as
         * data.message.errors — an object of arrays, not a string. Assigning
         * that straight to textContent rendered "[object Object]".
         */
        if (content && content.errors) {
            innerDiv.innerHTML = Object.keys(content.errors)
                .map(function (key) { return content.errors[key][0]; })
                .join('<br>');
        } else {
            innerDiv.textContent = content == null ? '' : content;
        }

        outerDiv.appendChild(innerDiv);
        form.appendChild(outerDiv);
    }
}

/**
 * The current page's query parameters, minus SpamKill's own transient id —
 * that only exists because the submission came back through the proxy and
 * is meaningless to Bricks.
 */
function bricks_url_params() {
    let params = {};
    location.search.substring(1).split('&').forEach(function (pair) {
        if (!pair) return;
        let parts = pair.split('=');
        if (parts[0] === 'spamkill_bricks') return;
        params[parts[0]] = decodeURIComponent(parts[1] || '');
    });
    return params;
}

/**
 * https://www.quirksmode.org/js/cookies.html 
 */
if (typeof spamkill_create_cookie === 'undefined') {
    function spamkill_create_cookie(name, value, days) {
        if (days) {
            var date = new Date();
            date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
            var expires = "; expires=" + date.toGMTString();
        }
        else var expires = "";
        document.cookie = name + "=" + value + expires + "; path=/";
    }
}

/**
 * https://www.quirksmode.org/js/cookies.html 
 */
if (typeof spamkill_read_cookie === 'undefined') {
    function spamkill_read_cookie(name) {
        var nameEQ = name + "=";
        var ca = document.cookie.split(';');
        for (var i = 0; i < ca.length; i++) {
            var c = ca[i];
            while (c.charAt(0) == ' ') c = c.substring(1, c.length);
            if (c.indexOf(nameEQ) == 0) return c.substring(nameEQ.length, c.length);
        }
        return null;
    }
}