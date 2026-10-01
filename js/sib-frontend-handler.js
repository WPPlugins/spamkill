document.addEventListener('DOMContentLoaded', domcontentloaded);

function domcontentloaded() {
    if (spamkill_sib.status === 'before_submit') {
        sib_before_submit();
    } else {
        sib_post_handler();
    }
};

function sib_before_submit() {
    let sib_forms = document.querySelectorAll('form.sib_signup_form');
    sib_forms.forEach(sib_form => {
        spamkill_front.create_and_add_hidden_field('plugin_identifier', 'sib', sib_form);

        let sib_id = sib_form.id;

        sib_form.addEventListener('submit', function () {
            spamkill_create_cookie('spamkill_sib_id', sib_id);
        });

        let submit = sib_form.querySelector('[type=submit]');
        if (submit) {
            submit.addEventListener('click', function () {
                spamkill_create_cookie('spamkill_sib_id', sib_id);
            });
        }
    });
}

function sib_post_handler() {

    let data = spamkill_sib;

    let sib_id = spamkill_read_cookie('spamkill_sib_id');

    let sib_loading, sib_message;
    if (sib_id) {
        sib_form = document.getElementById(sib_id);

        sib_loading = sib_form.getElementsByClassName('sib_loader')[0];
        sib_message = sib_form.getElementsByClassName('sib_msg_disp')[0];
    } else {
        sib_loading = document.getElementsByClassName('sib_loader')[0];
        sib_message = document.getElementsByClassName('sib_msg_disp')[0];
    }

    function sib_show_loading() {
        sib_loading.style.display = 'block';
        sib_loading.scrollIntoView({ behavior: 'smooth' });
    }

    function sib_hide_loading() {
        sib_loading.style.display = 'none';
    }

    function sib_show_message(text, type) {
        const message = document.createElement('p');
        message.classList.add('sib-alert-message');
        message.textContent = text;

        if (type === 'success') {
            message.classList.add('sib-alert-message-success');
        } else if (type === 'error') {
            sib_message.classList.add('sib-alert-message-error');
        }
        sib_message.appendChild(message);
        sib_message.style.display = 'block'
        sib_message.scrollIntoView({ behavior: 'smooth' });
    }

    function sib_hide_message() {
        sib_message.style.display = 'none'
    }

    sib_show_loading();
    jQuery.post(spamkill_sib.current_url, data, function (response) {
        sib_hide_loading()
        if (response.status === 'success' && response.redirect) {
            window.location.href = response.redirect;
        } else if (['sib_security', 'failure', 'gcaptchaEmpty', 'gcaptchaFail'].includes(response.status)) {
            sib_show_message(response.msg, 'error');
        } else if (response.status === 'success') {
            sib_show_message(response.msg.successMsg, 'success');
            spamkill_front.prevent_resubmit();
        } else if (response.status === 'error') {
            sib_show_message(response.msg.errorMsg, 'error');
        } else if (response.status === 'exist') {
            sib_show_message(response.msg.existMsg, 'error');
        } else if (response.status === 'invalid') {
            sib_show_message(response.msg.invalidMsg, 'error');
        } else {
            sib_show_message('Error occured', 'error');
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