jQuery(document).ready(function ($) {

    if (spamkill_everest.status === 'before_submit') {
        everest_before_submit();
    } else {
        everest_post_handler();
    }

});

let everest_form = document.getElementsByClassName("everest-form")[0];

function add_everest_extra_hidden_inputs() {
    let everest_forms = document.querySelectorAll('form.everest-form');
    everest_forms.forEach(everest_form => spamkill_front.create_and_add_hidden_field('plugin_identifier', 'everest', everest_form))

    spamkill_front.create_and_add_hidden_field('action', 'everest_forms_ajax_form_submission', everest_form)
    spamkill_front.create_and_add_hidden_field('security', everest_forms_ajax_submission_params.evf_ajax_submission, everest_form)
}

function change_everest_submit_button_action() {
    let submit_button = document.getElementsByClassName('everest-forms-submit-button')[0];
    let new_element = submit_button.cloneNode(true);
    submit_button.parentNode.replaceChild(new_element, submit_button);
}

function everest_before_submit() {
    add_everest_extra_hidden_inputs()
    setTimeout(() => change_everest_submit_button_action(), 500)

}

function show_everest_message(text, type) {
    let message_div = document.createElement('div');

    if (type === 'success') {
        message_div.classList.add('everest-forms-notice', 'everest-forms-notice--success');
    } else if (type === 'error') {
        message_div.classList.add('everest-forms-notice', 'everest-forms-notice--error');
    }

    message_div.innerHTML = text;
    let forms_div = document.getElementsByClassName('everest-forms')[0];
    forms_div.innerHTML = '';
    forms_div.appendChild(message_div);
    message_div.scrollIntoView({ behavior: 'smooth' });
}

function everest_post_handler() {
    let is_ajax_submission = document.querySelector('form.everest-form').dataset.ajax_submission;

    if (parseInt(is_ajax_submission)) {
        everest_ajax_post_handler();
    } else {
        everest_regular_post_handler();
    }
}

function everest_ajax_post_handler() {
    let data = spamkill_everest;
    data['action'] = 'everest_forms_ajax_form_submission';

    jQuery.post(spamkill_everest.ajax_url, data, function (response) {
        if (response.success) {
            spamkill_front.prevent_resubmit();
            if (response.data.redirect_url) {
                window.location.href = response.data.redirect_url;
            } else if (response.data.response === 'success') {
                show_everest_message(response.data.message, 'success')
            }
        } else {
            if (response.data.response === 'error') {
                show_everest_message(response.data.message + '<br />' + JSON.stringify(response.data.error), 'error')
            } else {
                show_everest_message('Error Occured' + '<br />' + JSON.stringify(response.data), 'error')
            }

        }
        console.log(response);
    });

}

function everest_regular_post_handler() {
    spamkill_front.post_to_url(spamkill_everest.current_url, spamkill_everest, 'POST');
    spamkill_front.prevent_resubmit();
}