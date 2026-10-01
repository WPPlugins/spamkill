document.addEventListener('DOMContentLoaded', domcontentloaded);

function domcontentloaded() {
    if (spamkill_forminator.status === 'before_submit') {
        forminator_before_submit();
    } else {
        forminator_post_handler();
    }
};

function forminator_before_submit() {
    let forminator_forms = document.querySelectorAll('form.forminator-ui');
    forminator_forms.forEach(forminator_form => {
        spamkill_front.create_and_add_hidden_field('plugin_identifier', 'forminator', forminator_form);

        let forminator_id = forminator_form.id;

        forminator_form.addEventListener('submit', function () {
            spamkill_create_cookie('spamkill_forminator_id', forminator_id);
        });

        let submit = forminator_form.querySelector('.forminator-button-submit');
        if (submit) {
            submit.addEventListener('click', function () {
                spamkill_create_cookie('spamkill_forminator_id', forminator_id);
            });
        }

    });
}

function forminator_post_handler() {

    let data = spamkill_forminator;

    let forminator_id = spamkill_read_cookie('spamkill_forminator_id');

    let forminator_form, forminator_indicator;
    if (forminator_id) {
        forminator_form = document.getElementById(forminator_id);
        forminator_indicator = forminator_form.getElementsByClassName('forminator-response-message')[0];
    } else {
        forminator_form = document.getElementsByClassName('forminator-custom-form')[0];
        forminator_indicator = forminator_form.getElementsByClassName('forminator-response-message')[0];
    }

    let message_class = '';
    let message_hide_time = 5000;

    function show_forminator_loading() {
        forminator_form.classList.add('forminator-fields-disabled');

        forminator_indicator.classList.add('forminator-loading');
        forminator_indicator.innerHTML = '<p>Submitting...</p>';
        forminator_indicator.style.display = 'block';
    }

    function hide_forminator_loading() {
        forminator_form.classList.remove('forminator-fields-disabled');

        forminator_indicator.classList.remove('forminator-loading');
        forminator_indicator.innerHTML = '';
        forminator_indicator.style.display = 'none';
    }

    function show_forminator_success_message(text) {
        message_class = 'forminator-success';
        forminator_indicator.classList.add(message_class);
        forminator_indicator.innerHTML = text;
        forminator_indicator.style.display = 'block';
        forminator_indicator.scrollIntoView({ behavior: 'smooth' });
    }

    function show_forminator_error_message(text) {
        message_class = 'forminator-error';
        forminator_indicator.classList.add(message_class);
        forminator_indicator.innerHTML = text;
        forminator_indicator.style.display = 'block';
        forminator_indicator.scrollIntoView({ behavior: 'smooth' });
    }

    function hide_forminator_message() {
        forminator_indicator.classList.remove(message_class);
        forminator_indicator.style.display = 'none';
    }

    function hide_forminator_form() {
        let forminator_rows = document.getElementsByClassName('forminator-row');
        let forminator_row;
        for (let i = 0; i < forminator_rows.length; i++) {
            forminator_row = forminator_rows[i];
            forminator_row.style.display = 'none';
        }
    }

    show_forminator_loading();
    jQuery.post(spamkill_forminator.ajax_url, data, function (response) {
        hide_forminator_loading();
        if (response.success) {
            spamkill_front.prevent_resubmit();
            if (response.data.behav === 'behaviour-redirect') {
                window.location.href = response.data.url;
            } else if (response.data.behav === 'behaviour-hide') {
                show_forminator_success_message(response.data.message);
                hide_forminator_form();
            } else {
                show_forminator_success_message(response.data.message);
            }
        } else {
            show_forminator_error_message(response.data.message);

        }
    }).fail(function (xhr, textStatus, errorThrown) {
        hide_forminator_loading();
        show_forminator_error_message(xhr.responseText);
    });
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