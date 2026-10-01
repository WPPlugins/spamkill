document.addEventListener('DOMContentLoaded', domcontentloaded);

function domcontentloaded() {
    if (spamkill_ays.status === 'before_submit') {
        sk_ays_before_submit();
    } else {
        sk_ays_post_handler();
    }
};

function sk_ays_before_submit() {
    document.addEventListener('click', function (event) {
        if (event.target.classList.contains('ays-survey-finish-button')) {
            // Prevent the default action
            event.preventDefault();

            // Stop the event from propagating further
            event.stopPropagation();

            // Get the parent form of the clicked button
            var parentForm = event.target.closest('form');

            // Submit the form
            if (parentForm) {
                parentForm.submit();
            } else {
                console.error('Parent form not found.');
            }
        }
    }, true); // true for capture phase

    let ays_forms = document.querySelectorAll('.ays-survey-form');
    ays_forms.forEach(function (form) {
        spamkill_front.create_and_add_hidden_field('plugin_identifier', 'ays', form);
    });
}

function sk_ays_post_handler() {
    sk_ays_show_loading();

    data = spamkill_ays;
    data['action'] = 'ays_survey_ajax';
    data['function'] = 'ays_finish_survey';

    for (let key in data) {
        if (key.includes('ays-survey-id-')) {
            data['unique_id'] = key.split('ays-survey-id-')[1];
        }
    }

    jQuery.ajax({
        url: spamkill_ays.ajax_url,
        data: data,
        type: 'post',
        dataType: 'json',
        success: function (response) {
            if (response.status) {
                sk_ays_show_message(response.message);
                spamkill_front.prevent_resubmit();
            } else {
                swal.fire({
                    type: 'error',
                    html: 'Error occurred. Please try again.'
                });
            }
        },
        error: function (response) {
            swal.fire({
                type: 'error',
                html: 'Error occurred. Please try again.'
            });
        }
    }).always(function () {
        sk_ays_hide_loading();
    });
}

function sk_ays_show_loading() {
    jQuery('.active-section').hide();
    let loaderSection = jQuery('.ays-survey-results-content');
    loaderSection.css('display', 'block');

    let loaderIndicator = jQuery('[data-class="lds-ellipsis"]');
    let loaderIndicatorClass = loaderIndicator.data('class');
    loaderIndicator.addClass(loaderIndicatorClass);
}

function sk_ays_hide_loading() {
    let loaderIndicator = jQuery('[data-class="lds-ellipsis"]');
    let loaderIndicatorClass = loaderIndicator.data('class');
    loaderIndicator.removeClass(loaderIndicatorClass);
}

function sk_ays_show_message(text, type = 'success') {
    jQuery('.active-section').hide();
    let messageDiv = jQuery('.ays-survey-thank-you-page');
    messageDiv.html(text);
    messageDiv.css('display', 'block');
}

