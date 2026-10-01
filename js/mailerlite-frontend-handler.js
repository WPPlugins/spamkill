document.addEventListener('DOMContentLoaded', domcontentloaded);

function domcontentloaded() {
    if (spamkill_mailerlite.status === 'before_submit') {
        mailerlite_before_submit();
    } else {
        mailerlite_post_handler();
    }
};

function mailerlite_before_submit() {
    let mailerlite_forms = document.querySelectorAll('.mailerlite-form form');
    mailerlite_forms.forEach(mailerlite_form => {
        spamkill_front.create_and_add_hidden_field('plugin_identifier', 'mailerlite', mailerlite_form);

        let mailerlite_id = mailerlite_form.id;

        mailerlite_form.addEventListener('submit', function () {
            spamkill_create_cookie('spamkill_mailerlite_id', mailerlite_id);
        });

        let submit = mailerlite_form.querySelector('.mailerlite-subscribe-submit');
        if (submit) {
            submit.addEventListener('click', function () {
                spamkill_create_cookie('spamkill_mailerlite_id', mailerlite_id);
            });
        }

    });
}

function mailerlite_post_handler() {

    let data = spamkill_mailerlite;

    let mailerlite_id = spamkill_read_cookie('spamkill_mailerlite_id');

    let mailerlite_loading_indicator, mailerlite_form_inputs, mailerlite_indicator;
    if (mailerlite_id) {
        mailerlite_form = document.getElementById(mailerlite_id);

        mailerlite_loading_indicator = mailerlite_form.getElementsByClassName('mailerlite-form-loader')[0];
        mailerlite_form_inputs = mailerlite_form.getElementsByClassName('mailerlite-form-inputs')[0];
        mailerlite_indicator = mailerlite_form.getElementsByClassName('mailerlite-form-response')[0];
    } else {
        mailerlite_loading_indicator = document.getElementsByClassName('mailerlite-form-loader')[0];
        mailerlite_form_inputs = document.getElementsByClassName('mailerlite-form-inputs')[0];
        mailerlite_indicator = document.getElementsByClassName('mailerlite-form-response')[0];
    }


    function show_mailerlite_loading() {
        mailerlite_loading_indicator.style.display = 'block';
    }

    function hide_mailerlite_loading() {
        mailerlite_loading_indicator.style.display = 'none';
    }

    show_mailerlite_loading();
    jQuery.post(spamkill_mailerlite.ajax_url, data, function (response) {
        hide_mailerlite_loading();

        if (JSON.parse(response).status === 'success') {
            mailerlite_form_inputs.style.display = 'none';
            mailerlite_indicator.style.display = 'block';
            spamkill_front.prevent_resubmit();
            mailerlite_indicator.scrollIntoView({ behavior: 'smooth' });
        } else {
            mailerlite_form_inputs.style.display = 'none';
            mailerlite_indicator.innerHTML = JSON.parse(response).message
            mailerlite_indicator.style.display = 'block';
            mailerlite_indicator.scrollIntoView({ behavior: 'smooth' });
        }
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