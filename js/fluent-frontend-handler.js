document.addEventListener('DOMContentLoaded', domcontentloaded);

function domcontentloaded() {
    if (spamkill_fluent.status === 'before_submit') {
        fluent_before_submit();
    } else {
        fluent_post_handler();
    }
};

function fluent_before_submit() {
    let fluent_forms = document.querySelectorAll('form.frm-fluent-form');
    fluent_forms.forEach(fluent_form => {
        spamkill_front.create_and_add_hidden_field('plugin_identifier', 'fluent', fluent_form);
        let fluent_id = fluent_form.id;

        fluent_form.addEventListener('submit', function () {
            set_fluent_cookie(fluent_id);
        });

        let submit = fluent_form.querySelector('[type=submit]');
        if (submit) {
            submit.addEventListener('click', function () {
                set_fluent_cookie(fluent_id);
            });
        }
    });
}

function set_fluent_cookie(fluent_id) {
    create_cookie('spamkill_fluent_id', fluent_id, 1);
}

/**
 * https://www.quirksmode.org/js/cookies.html 
 */
function create_cookie(name, value, days) {
    if (days) {
        var date = new Date();
        date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
        var expires = "; expires=" + date.toGMTString();
    }
    else var expires = "";
    document.cookie = name + "=" + value + expires + "; path=/";
}

/**
 * https://www.quirksmode.org/js/cookies.html 
 */
function read_cookie(name) {
    var nameEQ = name + "=";
    var ca = document.cookie.split(';');
    for (var i = 0; i < ca.length; i++) {
        var c = ca[i];
        while (c.charAt(0) == ' ') c = c.substring(1, c.length);
        if (c.indexOf(nameEQ) == 0) return c.substring(nameEQ.length, c.length);
    }
    return null;
}

function fluent_post_handler() {
    /**
     * Extract the form ID
     */
    let re = null;
    let form_id = null;
    for (const [key, value] of Object.entries(spamkill_fluent)) {
        re = /_fluentform_(.*)_fluentformnonce/g.exec(key);
        if (re !== null) {
            form_id = re[1];
        }
    }

    let serialize = function (obj) {
        var str = [];
        for (var p in obj)
            if (obj.hasOwnProperty(p) && typeof obj[p] !== 'object') {
                str.push(encodeURIComponent(p) + "=" + encodeURIComponent(obj[p]));
            } else {
                for (var pl2 in obj[p]) {
                    if (obj[p].hasOwnProperty(pl2) && typeof obj[p][pl2] !== 'object') {
                        var p2 = p + '[' + pl2 + ']';
                        str.push(encodeURIComponent(p2) + "=" + encodeURIComponent(obj[p][pl2]));
                    }
                }

            }
        return str.join("&");
    }
    let data_string = serialize(spamkill_fluent);
    let action_string = 'fluentform_submit';

    let data = {
        "data": data_string,
        "action": action_string,
        "form_id": form_id
    }

    let timestamp = Date.now();
    let url = spamkill_fluent.ajax_url + '?t=' + timestamp;

    function show_success_message(text, reset = false) {
        let fluent_id = read_cookie('spamkill_fluent_id');

        let fluent_form;
        if (fluent_id) {
            fluent_form = document.getElementById(fluent_id);
        } else {
            fluent_form = document.getElementsByClassName('frm-fluent-form')[0];
        }

        if (reset) {
            fluent_form.reset();
        } else {
            fluent_form.style.display = 'none';
        }

        const success_div = document.createElement('div');
        success_div.classList.add('ff-message-success');
        success_div.setAttribute('id', 'fluentform_success');
        success_div.textContent = text;

        fluent_form.parentNode.insertBefore(success_div, fluent_form.nextSibling);
        spamkill_front.prevent_resubmit();
        success_div.scrollIntoView({ behavior: 'smooth' });
    }

    function show_error_message(text) {
        let fluent_form = document.getElementsByClassName('frm-fluent-form')[0];
        fluent_form.style.display = 'none';

        let error_div = document.getElementsByClassName('ff-errors-in-stack')[0];
        error_div.style.display = 'block';

        let error_clear = document.createElement('span');
        error_clear.classList.add('error-clear');
        error_clear.innerHTML = 'x';

        let error_text = document.createElement('span');
        error_text.classList.add('error-text');
        error_text.innerHTML = text;

        let wrapper_div = document.createElement('div');
        wrapper_div.classList.add('error', 'text-danger');
        wrapper_div.setAttribute('role', 'alert');

        wrapper_div.appendChild(error_text);
        wrapper_div.appendChild(error_clear);

        error_div.appendChild(wrapper_div);
        error_div.scrollIntoView({ behavior: 'smooth' });
    }

    let fluent_button = document.getElementsByClassName('ff-btn')[0];

    function show_fluent_loading() {
        fluent_button.classList.add('ff-working');
    }

    function hide_fluent_loading() {
        fluent_button.classList.remove('ff-working');
    }

    show_fluent_loading();
    jQuery.post(url, data, function (response) {
        hide_fluent_loading();
        if (response.success) {
            if (response.data.result.action === 'hide_form') {
                show_success_message(response.data.result.message);
            } else if (response.data.result.action === 'reset_form') {
                show_success_message(response.data.result.message, true);
            } else {
                window.location.href = response.data.result.redirectUrl;
            }
        } else {
            show_error_message(response.data.error);
        }
    }).fail(function (jqXHR) {
        /**
         * responseJSON is undefined whenever the body wasn't JSON — an HTML
         * 500, a WAF page, a timeout. Dereferencing it threw before
         * show_error_message ran, so the button stayed stuck spinning with
         * no feedback at all.
         */
        hide_fluent_loading();

        let errors = (jqXHR && jqXHR.responseJSON) ? jqXHR.responseJSON.errors : null;
        let message;
        if (errors && typeof errors === 'object') {
            message = JSON.stringify(errors);
        } else if (errors) {
            message = errors;
        } else {
            message = 'Could not reach the server. Please try again.';
        }
        show_error_message(message);
    });

};
