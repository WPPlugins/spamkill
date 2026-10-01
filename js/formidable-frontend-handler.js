document.addEventListener('DOMContentLoaded', domcontentloaded);

function domcontentloaded() {
    if (spamkill_formidable.status === 'before_submit') {
        formidable_before_submit();
    } else {
        formidable_post_handler();
    }
};

function formidable_before_submit() {
    let formidable_forms = document.querySelectorAll('.frm_forms form');
    formidable_forms.forEach(formidable_form => spamkill_front.create_and_add_hidden_field('plugin_identifier', 'formidable', formidable_form))
}

function formidable_post_handler() {

    let data = spamkill_formidable;
    let formidable_form = document.getElementsByClassName('frm-show-form')[0];

    function formidable_show_loading() {
        formidable_form.classList.add('frm_loading_form');
    }

    function formidable_hide_loading() {
        formidable_form.classList.remove('frm_loading_form');
    }

    function formidable_show_message(text, type = 'success') {
        let p = document.createElement("p");
        p.innerHTML = text;

        let frm_message = document.createElement('div');

        if (type === 'success') {
            frm_message.setAttribute('class', 'frm_message');
        } else if (type === 'error') {
            frm_message.setAttribute('class', 'frm_error_style');
        }

        frm_message.setAttribute('role', 'status');
        frm_message.appendChild(p);

        let frm_forms = document.createElement('div');
        frm_forms.classList.add('frm_forms', 'with_frm_style', 'frm_style_formidable-style');
        frm_forms.appendChild(frm_message);

        let form = document.getElementsByClassName('frm_forms')[0];
        form.parentElement.appendChild(frm_forms);
        formidable_form.style.display = 'none';
    }

    formidable_show_loading();
    spamkill_front.post_to_url(spamkill_formidable.current_url, data, 'POST');
    spamkill_front.prevent_resubmit();

}