document.addEventListener('DOMContentLoaded', domcontentloaded);

function domcontentloaded() {
    if (spamkill_wpforms.status === 'before_submit') {
        wpforms_before_submit();
    } else {
        wpforms_post_handler();
    }
};

function wpforms_before_submit() {
    let wp_forms = document.querySelectorAll('.wpforms-form');

    wp_forms.forEach(wp_form => {
        let token = wp_form.dataset.token;
        spamkill_front.create_and_add_hidden_field('wpforms[token]', token, wp_form)

        let wp_form_id = wp_form.id;

        wp_form.addEventListener('submit', function () {
            spamkill_create_cookie('spamkill_wp_form_id', wp_form_id);
        });

        let submit = wp_form.querySelector('.wpforms-submit');
        if (submit) {
            submit.addEventListener('click', function () {
                spamkill_create_cookie('spamkill_wp_form_id', wp_form_id);
            });
        }

        if (wp_form.classList.contains('wpforms-ajax-form')) {
            spamkill_front.create_and_add_hidden_field('plugin_identifier', 'wpforms_ajax', wp_form)
        } else {
            spamkill_front.create_and_add_hidden_field('plugin_identifier', 'wpforms', wp_form)
        }
    });
}

function wpforms_message(text) {
    let wp_form_id = spamkill_read_cookie('spamkill_wp_form_id');

    let wp_form;
    if (wp_form_id) {
        wp_form = document.getElementById(wp_form_id);
        wp_form.innerHTML = text;
    } else {
        let container = document.querySelector('.wpforms-container');
        container.innerHTML = text;
    }
}

function wpforms_show_loading() {
    let wp_form_id = spamkill_read_cookie('spamkill_wp_form_id');
    if (wp_form_id) {
        wp_form = document.getElementById(wp_form_id);

        let spinner = wp_form.querySelector('.wpforms-submit-spinner');
        spinner.style.display = 'inline-block';

        let submit_button = wp_form.querySelector('.wpforms-submit');
        submit_button.innerHTML = 'Submitting...';
        submit_button.classList.add('wpforms-disabled')
    } else {
        let spinner = document.querySelector('.wpforms-submit-spinner');
        spinner.style.display = 'inline-block';

        let submit_button = document.querySelector('.wpforms-submit');
        submit_button.innerHTML = 'Submitting...';
        submit_button.classList.add('wpforms-disabled')
    }

}

function wpforms_post_handler() {
    let data = spamkill_wpforms;

    data['action'] = 'wpforms_submit';

    wpforms_show_loading()
    jQuery.post(spamkill_wpforms.ajax_url, data, function (response) {
        if (response.success && response.data.redirect_url) {
            window.location.href = response.data.redirect_url;
        } else if (response.success) {
            wpforms_message(response.data.confirmation);
            spamkill_front.prevent_resubmit();
        } else {
            var data = response.data || {};
            var errors = data.errors || {};
            var header = (errors.general && errors.general.header) ? errors.general.header : 'There was a problem submitting the form. Please try again.';
            var fields = errors.field ? '<br />' + JSON.stringify(errors.field) : '';
            wpforms_message(header + fields);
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