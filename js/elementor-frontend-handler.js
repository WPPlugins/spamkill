document.addEventListener('DOMContentLoaded', domcontentloaded);

function domcontentloaded() {
    if (spamkill_elementor.status === 'before_submit') {
        elementor_before_submit();
    } else {
        elementor_post_handler();
    }
};

/**
 * spamkill_front is a declared dependency of this handler, but a declared
 * order is not a guaranteed one: script optimisers routinely defer, combine
 * or delay handles independently of WordPress's graph. Both helpers below
 * exist so that losing it costs a cosmetic feature rather than the whole
 * round trip.
 *
 * Call a spamkill_front helper if it is there.
 *
 * The overlay and the resubmit guard are cosmetic, but they are not optional
 * in the control-flow sense: show_overlay() was the first statement of
 * elementor_post_handler, so losing spamkill_front stopped the replay request
 * from ever being sent, and hide_overlay() failing would leave the visitor
 * staring at a spinner over a page they cannot use.
 */
function elementor_front(method) {
    if (typeof spamkill_front === 'undefined') return;
    if (typeof spamkill_front[method] !== 'function') return;

    spamkill_front[method]();
}

/**
 * Add a hidden field, falling back to a local implementation.
 *
 * This one matters more than anywhere else in the file, because the call is
 * the first statement of the loop below. A throw there does not degrade the
 * round trip, it removes it: no plugin_identifier field for the proxy to send
 * back, and neither cookie listener bound, so nothing records which form was
 * used. Four lines of DOM is a cheap price for not losing a submission.
 */
function elementor_add_hidden_field(name, value, form) {
    if (typeof spamkill_front !== 'undefined' && spamkill_front.create_and_add_hidden_field) {
        return spamkill_front.create_and_add_hidden_field(name, value, form);
    }

    let hidden_input = document.createElement('input');
    hidden_input.setAttribute('type', 'hidden');
    hidden_input.setAttribute('name', name);
    hidden_input.setAttribute('value', value);
    form.appendChild(hidden_input);
    return form;
}

function elementor_before_submit() {
    let elementor_forms = document.querySelectorAll('.elementor-form');
    elementor_forms.forEach(elementor_form => {
        elementor_add_hidden_field('plugin_identifier', 'elementor', elementor_form)

        let elementor_id = elementor_form.id;

        elementor_form.addEventListener('submit', function () {
            spamkill_create_cookie('spamkill_elementor_id', elementor_id);
        });

        let submit = elementor_form.querySelector('[type=submit]');
        if (submit) {
            submit.addEventListener('click', function () {
                spamkill_create_cookie('spamkill_elementor_id', elementor_id);
            });
        }
    });
}

/**
 * ------------------------------------------------------------------------------
 * After Submit
 * ------------------------------------------------------------------------------
 */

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

let elementor_id = spamkill_read_cookie('spamkill_elementor_id');

let elementor_form;
if (elementor_id) {
    elementor_form = document.getElementById(elementor_id);
} else {
    elementor_form = document.querySelector('.elementor-form');
}

function elementor_loading(state) {
    if ('show' === state) {
        elementor_form.style.opacity = '0.45';
    } else if ('hide' === state) {
        elementor_form.style.opacity = '1';
    }
}

function elementor_message(text, type) {
    let message = document.createElement('div');
    message.classList.add('elementor-message');

    if ('success' === type) {
        message.classList.add('elementor-message-success');
    } else if ('error' === type) {
        message.classList.add('elementor-message-danger');
    }

    message.innerHTML = text;
    elementor_form.appendChild(message);
    message.scrollIntoView({ behavior: 'smooth' });
}

function elementor_post_handler() {
    elementor_front('show_overlay');
    let data = spamkill_elementor;

    data['action'] = 'elementor_pro_forms_send_form';

    // elementor_loading('show')
    jQuery.post(spamkill_elementor.ajax_url, data, function (response) {
        // elementor_loading('hide')
        if (response && response.success) {
            let payload = (response.data && response.data.data) || {};
            if (payload.redirect_url) {
                window.location.href = payload.redirect_url;
                return;
            }

            elementor_front('hide_overlay');
            elementor_front('prevent_resubmit');
            elementor_message(response.data.message, 'success');
        } else {
            /**
             * The overlay covers the whole viewport, so it has to come down
             * on the error path too — otherwise the visitor is locked out of
             * the page and can't even see the message appended below.
             */
            elementor_front('hide_overlay');

            let data_bag = (response && response.data) || {};
            let text = data_bag.message || 'Something went wrong. Please try again.';
            if (data_bag.errors) {
                text += ' - ' + JSON.stringify(data_bag.errors);
            }
            elementor_message(text, 'error');
        }
    }).fail(function () {
        // Transport failure (500 / timeout / offline) — never leave it up.
        elementor_front('hide_overlay');
        elementor_message('Could not reach the server. Please try again.', 'error');
    });
}