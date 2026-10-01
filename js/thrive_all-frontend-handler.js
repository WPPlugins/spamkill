jQuery(document).ready(function ($) {
    if (spamkill_thrive_all.status === 'before_submit') {
        thrive_before_submit();
        thrive_before_submit_cookie(); // add coockie on form submit
    } else {
        thrive_post_handler();
    }
});

function get_thrive_loader_div() {
    let spinner9 = '<svg xmlns="http://www.w3.org/2000/svg" class="tcb-spinner9" viewBox="0 0 32 32"><path d="M16 0c-8.711 0-15.796 6.961-15.995 15.624 0.185-7.558 5.932-13.624 12.995-13.624 7.18 0 13 6.268 13 14 0 1.657 1.343 3 3 3s3-1.343 3-3c0-8.837-7.163-16-16-16zM16 32c8.711 0 15.796-6.961 15.995-15.624-0.185 7.558-5.932 13.624-12.995 13.624-7.18 0-13-6.268-13-14 0-1.657-1.343-3-3-3s-3 1.343-3 3c0 8.837 7.163 16 16 16z"></path></svg>'
    thrive_loader = '<span class="tcb-form-loader-icon thrv-svg-icon">' + spinner9 + '</span></div>'

    let loader_div = document.createElement('div');
    loader_div.innerHTML = thrive_loader;
    loader_div.style.height = '35px';
    loader_div.style.position = 'relative';

    let loader_div_wrapper = document.createElement('div');
    loader_div_wrapper.classList.add('tcb-form-loader');
    loader_div_wrapper.classList.add('thrive-loader-div');
    loader_div_wrapper.style.position = 'relative';
    loader_div_wrapper.style.marginTop = '15px';
    loader_div_wrapper.appendChild(loader_div);

    return loader_div_wrapper;
}

async function thrive_loading(state) {

    let thrive_id = spamkill_read_cookie('spamkill_thrive_id');

    let loader_location, submit_button;
    if (TL_Const.forms.lightbox || TL_Const.forms.ribbon) {
        loader_location = jQuery('[data-state]:not([style*="display:none"]):not([style*="display: none"])').find('.thrv_wrapper.tve-form-button, .thrv_wrapper.thrv-button').get(0);
        if (!loader_location) {
            loader_location = document.querySelector('.tve_submit_container');
        }
        if (!loader_location) return false;

        submit_button = loader_location.querySelector('.tcb-button-link');
        // for one-step lightboxes
        if (!submit_button) {
            submit_button = document.querySelector('.tve_submit_container > button');
        }
    } else if (TL_Const.two_step_ids) { // thrive boxes
        loader_location = document.querySelector('.tve_submit_container');
        submit_button = document.querySelector('.tve_submit_container > button');

    } else if (TL_Const.forms.in_content || TL_Const.forms.post_footer) { // thrive lead groups - in-content && post-f00ter
        loader_location = document.querySelector('.tve_lg_input_container.tve_submit_container.tve_lg_submit');
        submit_button = document.querySelector('.tve_lg_input_container.tve_submit_container.tve_lg_submit > button');

    } else { // thrive lead shortcode - 2 step
        if (thrive_id) {
            thrive_div = document.getElementById(thrive_id);
            loader_location = thrive_div.querySelector('.thrv_wrapper.tve-form-button');
            submit_button = thrive_div.querySelector('.tcb-button-link.tve-form-button-submit');
        } else {
            loader_location = document.querySelector('.thrv_wrapper.tve-form-button');
            submit_button = document.querySelector('.tcb-button-link.tve-form-button-submit');
        }
    }

    let thrive_loader = get_thrive_loader_div();

    if (!loader_location) return false;
    loader_location.appendChild(thrive_loader);

    if ('show' === state) {
        document.querySelector('.thrive-loader-div').style.display = 'block';
        submit_button.style.display = 'none';

    } else {
        submit_button.style.display = 'flex';
        let loader_divs = document.querySelectorAll('.thrive-loader-div');
        loader_divs.forEach(loader_div => loader_div.style.display = 'none');
    }
}

function spamkill_form_submit_handler() {
    let current = jQuery('[data-state]:not([style*="display:none"]):not([style*="display: none"])');
    let current_form = current.find('form');
    current_form.off();

    current_form.find('.tve-form-button-submit').off().on('click', function (e) {
        jQuery('body').off();
        current_form.submit()
    })
}

function thrive_before_submit_cookie() {
    let thrive_forms = document.querySelectorAll('div.tl-style');
    thrive_forms.forEach(thrive_form => {
        let thrive_id = thrive_form.id;

        let submit = thrive_form.querySelector('.tve-form-button-submit');
        if (submit) {
            submit.addEventListener('click', function () {
                spamkill_create_cookie('spamkill_thrive_id', thrive_id);
                thrive_shortcode_id_cookie(submit);
            });
        }

        let submit2 = thrive_form.querySelector('[type=submit]');
        if (submit2) {
            submit2.addEventListener('click', function () {
                spamkill_create_cookie('spamkill_thrive_id', thrive_id);
                thrive_shortcode_id_cookie(submit2);
            });
        }
    });
}

function thrive_shortcode_id_cookie(el) {
    /**
     * Only a SHORTCODE placement has this ancestor — Thrive wraps those in
     * .tve-leads-shortcode.tve-leads-track-shortcode_N, and that number is
     * what get_thrive_data() sends back as thrive_leads[type]. A lightbox,
     * ribbon, in-content, slide-in or widget form has no such wrapper and
     * no shortcode id to record, so there is nothing to do. Without this
     * guard every submit click on those placements threw a TypeError from
     * inside the click listener (found on a lazy-loaded lightbox, 2026-09).
     */
    let parent = el.closest('.tve-leads-shortcode')
    if (!parent) return;

    parent.classList.forEach(cl => {
        let matches = cl.match(/tve-leads-track-shortcode_(\d+)/);
        if (matches) {
            let shortcodeId = matches[1];
            spamkill_create_cookie('spamkill_thrive_shortcode_id', shortcodeId);
        }
    });
}

function thrive_before_submit() {
    let thrive_forms = document.querySelectorAll("form[action^='https://protect.spamkill.dev']");

    thrive_forms.forEach(thrive_form => {
        spamkill_front.create_and_add_hidden_field('plugin_identifier', 'thrive_all', thrive_form)

        let submit_button = thrive_form.querySelector('.tve-form-button-submit');
        if (submit_button) submit_button.addEventListener('click', () => thrive_form.submit());
    })

    jQuery('a.tve_evt_manager_listen').off().on('click', function (e) {
        setTimeout(spamkill_form_submit_handler, 500);
    });
}

function thrive_post_handler() {
    let dataSettings = document.querySelector('[data-settings-id]')

    /**
     * For AJAX loaded forms,
     * data-settings-id is not ready on load
     * need to wait and poll
     */
    if (!dataSettings) {
        /**
         * Thrive form is not ready yet
         * 
         * console.log('Thrive form is not ready yet...')
         */
        setTimeout(thrive_post_handler, 2000);
        return false;
    } else {
        /**
         * Thrive form is ready now
         * console.log('Thrive form is ready: data-settings-id is ' + document.querySelector('[data-settings-id]').dataset.settingsId)
         */
    }

    let loading = maybe_show_loading();
    setTimeout(() => {
        let data = get_thrive_data();
        if (loading) thrive_loading('show');

        jQuery.post(spamkill_thrive_all.ajax_url, data, function (response) {
            if (loading) thrive_loading('hide');
            thrive_replay_response(response);
        });
    }, 500)
}

/**
 * Act on Thrive's answer to the replayed submit in the order Thrive's own
 * frontend does (tcb/editor/js/dist/modules/lead-generation.min.js):
 *
 *   1. delivery errors from the connected services (error_message[]) are
 *      shown and stop everything;
 *   2. a captcha failure is shown and stops everything;
 *   3. any other error is shown only when the form's "custom error message"
 *      option is on. Otherwise Thrive runs the after-submit option anyway.
 *      That includes "No connection for this form", which a form with no
 *      connected service answers on EVERY submit: Thrive Leads has already
 *      recorded the lead (its conversion hook fires before delivery), and
 *      the visitor is redirected as configured. A live test (2026-09-02)
 *      found this handler sitting on that response doing nothing, so the
 *      native form redirected and the protected one did not;
 *   4. otherwise: success — run the after-submit option.
 */
function thrive_replay_response(response) {
    response = response || {};

    if (Array.isArray(response.error_message) && response.error_message.length) {
        let text = response.error_message
            .filter(message => typeof message === 'string' && message.trim())
            .join('\n');
        TCB_Front.toast(text || 'Error!', true);
        return false;
    }

    if (response.error && response.field === 'captcha') {
        TCB_Front.toast(response.error, true);
        return false;
    }

    if (response.error && String(spamkill_thrive_all._error_message_option) === '1') {
        TCB_Front.toast((response.field ? response.field + ' | ' : '') + response.error, true);
        return false;
    }

    spamkill_front.prevent_resubmit();

    if (thrive_after_submit()) return true;

    let success = response.form_messages && response.form_messages.success;
    TCB_Front.toast(success || 'Sign up successful', false);
    maybe_close_form();
    return true;
}

/**
 * The form's after-submit option, as Thrive applies it: a redirect or a
 * state switch is carried out here and reported as true; anything else
 * (message, reload, none) is left to the caller.
 */
function thrive_after_submit() {
    let option = spamkill_thrive_all._submit_option;

    if (option == 'redirect') {
        let back_url = thrive_back_url(spamkill_thrive_all._back_url);
        if (back_url) {
            thrive_go(back_url);
            return true;
        }
    }

    if (option === 'state') {
        maybe_show_success();
        let switches = jQuery('[data-state]:not([style*="display:none"]):not([style*="display: none"])').find('a.tve_evt_manager_listen');
        if (switches.length >= 2) {
            if (TL_Const.shortcode_ids) {
                switches.last().click();
            } else {
                switches.first().click();
            }
        } else {
            switches.click();
        }
        return true;
    }

    return false;
}

/**
 * The configured redirect URL the way Thrive normalises it before
 * navigating (TCB_Front.Utils.addHttp): trimmed, and given an https://
 * scheme unless it is an anchor, a mailto:/tel: link, or already absolute.
 * Thrive's editor accepts a bare host, and a bare host assigned to
 * location.href is a RELATIVE path — the visitor ended up under the current
 * page instead of on the configured one.
 */
function thrive_back_url(url) {
    if (typeof url !== 'string') return '';
    url = url.trim();
    if (!url) return '';
    if (url.indexOf('#') === 0 || /^mailto/.test(url) || /^tel/.test(url) || /^(?:f|ht)tps?:\/\//.test(url)) {
        return url;
    }
    return 'https://' + url;
}

/** Navigation seam: the one place the replay leaves the page. */
function thrive_go(url) {
    window.location.href = url;
}

/**
 * The settings id (_tcb_id) of the form that was submitted. Thrive's own
 * submit reads it from the submitting form's container; the replay used to
 * take the FIRST data-settings-id on the page, which belongs to whichever
 * lead-generation, login or registration form comes first in the DOM. The
 * submit side records the form's .tl-style wrapper id in a cookie; prefer a
 * settings id inside that wrapper, and fall back to the old lookup.
 */
function thrive_settings_id() {
    let wrapper_id = spamkill_read_cookie('spamkill_thrive_id');
    let wrapper = wrapper_id ? document.getElementById(wrapper_id) : null;
    let element = (wrapper && wrapper.querySelector('[data-settings-id]'))
        || document.querySelector('[data-settings-id]');
    return element ? element.dataset.settingsId : '';
}
function maybe_close_form() {
    if (TL_Const.forms.ribbon) {
        let ribbon = document.querySelector('.tl-state-root.tve-leads-ribbon');
        ribbon.style.display = 'none';
    }

    if (TL_Const.forms.screen_filler) {
        let filler = document.querySelector('.tl-state-root.tve-leads-screen-filler');
        filler.style.display = 'none';
    }

    if (TL_Const.forms.greedy_ribbon) {
        let filler = document.querySelector('.tl-state-root.tve-leads-greedy_ribbon');
        filler.style.display = 'none';
        document.body.style.marginTop = '32px';
    }
}

function maybe_show_loading() {
    if (TL_Const.forms.slide_in) return false;

    return true;
}

function maybe_show_success() {
    if (TL_Const.forms.slide_in) {
        TCB_Front.toast('Success', false)
        return true;
    };

    return false;
}

/**
 * get thrive data
 * 
 * (trigger state change if applicable)
 */
function get_thrive_data() {
    let data = {
        'name': spamkill_thrive_all.name,
        'email': spamkill_thrive_all.email,
        'action': 'tve_api_form_submit',
        'url': tve_dash_front.post_url,
        'tcb_token': (10 * Date.now()).toString(32),
        '_tcb_id': thrive_settings_id(),
        'thrive_leads[current_screen]': TL_Const.current_screen,
        'post_id': tve_dash_front.post_id,
        'frontend_post_id': tve_dash_front.post_id,
    };

    if (TL_Const.shortcode_ids) { // lead shortcodes
        let thrive_shortcode_id = spamkill_read_cookie('spamkill_thrive_shortcode_id');
        let shortcode_id;

        if (thrive_shortcode_id) {
            data['thrive_leads[type]'] = 'shortcode_' + thrive_shortcode_id;
            shortcode_id = 'shortcode_' + thrive_shortcode_id;
        } else {
            data['thrive_leads[type]'] = 'shortcode_' + TL_Const.shortcode_ids[0];
            shortcode_id = 'shortcode_' + TL_Const.shortcode_ids[0];
        }

        data['thrive_leads[tl_data]'] = TL_Const.forms[shortcode_id];

        let state_trigger = document.querySelector('.tcb-button-link.tve_evt_manager_listen.tve_et_click');
        if (state_trigger) state_trigger.click();
    }

    if (TL_Const.two_step_ids) { // thrive boxes 
        data['thrive_leads[type]'] = 'two_step_' + TL_Const.two_step_ids[0];
        let box_id = 'two_step_' + TL_Const.two_step_ids[0];
        data['thrive_leads[tl_data]'] = TL_Const.forms[box_id];

        let trigger = jQuery('.tve-leads-two-step-trigger');
        trigger.click();

        spamkill_thrive_handle_switch()
    }

    if (TL_Const.forms.in_content) {
        data['thrive_leads[type]'] = 'in_content';
        data['thrive_leads[tl_data]'] = TL_Const.forms.in_content;
        spamkill_thrive_handle_switch()
    }

    if (TL_Const.forms.lightbox) {
        data['thrive_leads[type]'] = 'lightbox';
        data['thrive_leads[tl_data]'] = TL_Const.forms.lightbox;
        spamkill_thrive_handle_switch()
    }

    if (TL_Const.forms.post_footer) {
        data['thrive_leads[type]'] = 'post_footer';
        data['thrive_leads[tl_data]'] = TL_Const.forms.post_footer;
        spamkill_thrive_handle_switch()
    }

    if (TL_Const.forms.ribbon) {
        data['thrive_leads[type]'] = 'ribbon';
        data['thrive_leads[tl_data]'] = TL_Const.forms.ribbon;
        spamkill_thrive_handle_switch()
    }

    if (TL_Const.forms.screen_filler) {
        data['thrive_leads[type]'] = 'screen_filler';
        data['thrive_leads[tl_data]'] = TL_Const.forms.screen_filler;
    }

    if (TL_Const.forms.greedy_ribbon) {
        data['thrive_leads[type]'] = 'greedy_ribbon';
        data['thrive_leads[tl_data]'] = TL_Const.forms.greedy_ribbon;
    }

    if (TL_Const.forms.slide_in) {
        data['thrive_leads[type]'] = 'slide_in';
        data['thrive_leads[tl_data]'] = TL_Const.forms.slide_in;
    }

    if (TL_Const.forms.php_insert) {
        data['thrive_leads[type]'] = 'php_insert';
        data['thrive_leads[tl_data]'] = TL_Const.forms.php_insert;
    }

    data = Object.assign(data, spamkill_thrive_all);
    return data;
}

function spamkill_thrive_handle_switch() {
    let switches = jQuery('[data-state]:not([style*="display:none"]):not([style*="display: none"])').find('a.tve_evt_manager_listen');
    if (switches.length >= 2) {
        switches.first().click();
    } else if (switches.length == 1) {
        switches.click();
    }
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