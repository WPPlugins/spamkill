document.addEventListener('DOMContentLoaded', domcontentloaded);

function domcontentloaded() {
    if (spamkill_divi.status === 'before_submit') {
        divi_checkbox_handler();
        divi_before_submit();
    } else {
        divi_post_handler();
    }
};

function divi_before_submit() {
    let divi_forms = document.querySelectorAll('div.et_pb_contact_form_container');
    divi_forms.forEach(divi_form => {
        let divi_id = divi_form.id;

        divi_form.addEventListener('submit', function () {
            spamkill_create_cookie('spamkill_divi_id', divi_id);
        });

        let submit = divi_form.querySelector('[type=submit]');
        if (submit) {
            submit.addEventListener('click', function () {
                spamkill_create_cookie('spamkill_divi_id', divi_id);
            });
        }
    });
}

/**
 * Update handler checkboxes when UI checkboxes change
 */
var divi_enabled_checkboxes = [];
function divi_checkbox_handler() {
    let checkboxes = document.querySelectorAll('.et_pb_contact_field[data-type="checkbox"]');

    for (let i = 0; i < checkboxes.length; i++) {
        let checkbox = checkboxes[i];
        let hidden_checkbox = checkbox.querySelector('.et_pb_checkbox_handle[type="hidden"]');
        let ui_checkboxes = checkbox.querySelectorAll('.input[type="checkbox"]');

        for (let j = 0; j < ui_checkboxes.length; j++) {

            let ui_checkbox = ui_checkboxes[j]
            ui_checkbox.addEventListener('change', function () {
                let found = divi_enabled_checkboxes.indexOf(this.value);

                if (this.checked) {
                    if (found === -1) {
                        divi_enabled_checkboxes.push(this.value)
                    }
                } else {
                    if (found > -1) {
                        divi_enabled_checkboxes.splice(found, 1);
                    }

                }

                hidden_checkbox.value = divi_enabled_checkboxes.join();
            });
        }
    }
}


function divi_is_ajax_form() {
    let ajax_form = document.querySelector('.divi-ajax-form');
    return ajax_form !== null;
}

function divi_message(html, retry = false) {
    let divi_id = spamkill_read_cookie('spamkill_divi_id');

    let container;
    if (divi_id) {
        let divi_form = document.getElementById(divi_id);
        container = divi_form.querySelector('.et-pb-contact-message');
    } else {
        container = document.querySelector('.et-pb-contact-message');
    }

    if (retry) {
        let retry_link = window.location.origin + window.location.pathname;
        let retry = '<p class="divi-retry-link"><a href="' + retry_link + '" >Retry</a></p>';
        html += retry;
    }

    container.innerHTML = html;
}

function divi_show_loading(status) {
    let divi_id = spamkill_read_cookie('spamkill_divi_id');

    let divi_form;
    if (divi_id) {
        divi_form = document.getElementById(divi_id);
        divi_form = divi_form.querySelector('.et_pb_contact_form');
    } else {
        divi_form = document.querySelector('.et_pb_contact_form');
    }

    if (status == true) {
        divi_form.innerHTML = 'Submitting...';
    } else {
        divi_form.innerHTML = '';
    }
}

function divi_post_handler() {
    let data = spamkill_divi;

    processed = { ...data };
    delete processed.timestamp;
    delete processed.origin;
    delete processed.ip;
    delete processed.plugin_identifier;
    delete processed.current_url;
    delete processed.ajax_url;
    delete processed.origin;
    delete processed.status;
    delete processed.et_builder_submit_button;

    let divi_id = spamkill_read_cookie('spamkill_divi_id');
    if (divi_id) {
        let divi_id_parts = divi_id.split('_');
        let divi_index = divi_id_parts.at(-1);
        processed['et_pb_contact_email_fields_' + divi_index] = JSON.stringify(divi_get_form_data());
    } else {
        processed.et_pb_contact_email_fields_0 = JSON.stringify(divi_get_form_data());
    }

    processed.token = '';

    divi_show_loading(true);
    jQuery.post(spamkill_divi.current_url, processed, function (response) {
        divi_show_loading(false);
        let message = [...response.matchAll(/et-pb-contact-message">(.*)<\/div/g)];
        let errors;

        if (Array.isArray(message)) {
            message.forEach(message => {
                message = message[1];
                if (message != '') {
                    errors = message.match(/et_pb_contact_error/);
                    let retry = errors ? true : false;

                    divi_message(message, retry);
                }
            });

        } else {
            let errors = message[1].match(/et_pb_contact_error/);
            let retry = errors ? true : false;

            divi_message(message[1], retry);
        }


        /**
         * Redirect only if there are no errors and redirect url is present
         */
        if (!errors) {
            spamkill_front.prevent_resubmit();
            let divi_module = document.querySelector('.et_pb_contact_form_container');
            let redirect_url = divi_module.dataset.redirect_url;
            if (typeof redirect_url === 'string') window.location.href = redirect_url;
        }

    });

}

function divi_get_form_data() {
    let divi_id = spamkill_read_cookie('spamkill_divi_id');

    let form;
    if (divi_id) {
        divi_form = document.getElementById(divi_id);
        form = divi_form.querySelector('.et_pb_contact_form');
    } else {
        form = document.querySelector('.et_pb_contact_form');
    }

    let inputs = form.querySelectorAll('.et_pb_contact_field');

    let selected = [];

    for (let i = 0; i < inputs.length; i++) {
        let input = inputs[i];

        switch (input.dataset.type) {
            case 'hidden':
                break;
            case 'input':
            case 'email':
                input = input.querySelector('input');
                selected.push({
                    'field_id': input.id,
                    'original_id': input.dataset.original_id,
                    'required_mark': input.dataset.required_mark,
                    'field_type': input.dataset.field_type,
                    'field_label': input.placeholder,
                });
                break;
            case 'text':
                input = input.querySelector('textarea');
                selected.push({
                    'field_id': input.id,
                    'original_id': input.dataset.original_id,
                    'required_mark': input.dataset.required_mark,
                    'field_type': input.dataset.field_type,
                    'field_label': input.placeholder,
                });
                break;
            case 'radio':
            case 'checkbox':
            case 'select':
                let field_label = input.querySelector('.et_pb_contact_form_label').innerHTML;
                let field_id = input.querySelector('.et_pb_contact_form_label').getAttribute('for');
                input = input.querySelector('input, select');
                selected.push({
                    'field_id': field_id,
                    'original_id': input.dataset.original_id,
                    'required_mark': input.dataset.required_mark,
                    'field_type': input.dataset.field_type,
                    'field_label': field_label,
                });
                break;
            default:

        }

    }

    return selected;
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