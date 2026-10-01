document.addEventListener('DOMContentLoaded', domcontentloaded);

/**
 * Bloom's markup can be injected after DOMContentLoaded, so the load event is
 * kept as a second chance. It must not re-run the handler though: the
 * post-back path POSTs bloom_subscribe, and firing on both events subscribed
 * the visitor twice on every replay page load.
 */
window.addEventListener("load", (event) => {
    domcontentloaded();
});

let spamkill_bloom_posted = false;

function domcontentloaded() {
    if (spamkill_bloom.status === 'before_submit') {
        /**
         * Safe to run again — it re-queries the DOM and re-registers submit
         * listeners, which is how late-injected Bloom forms get picked up.
         */
        bloom_before_handler();
        return;
    }

    // The replay POST must happen exactly once.
    if (spamkill_bloom_posted) return;
    spamkill_bloom_posted = true;
    bloom_post_handler();
};

/**
 * Where the submit side leaves the identity of the optin being sent.
 *
 * sessionStorage rather than a cookie: it is scoped to the one tab, so two
 * tabs completing two different optins cannot overwrite each other, and it
 * survives the excursion to the proxy and back because the origin is the same
 * on both ends.
 */
const SPAMKILL_BLOOM_OPTIN_KEY = 'spamkill_bloom_optin';

function bloom_before_handler() {
    /**
     * No need to update manually, because it auto updates the table
     */
    // let this_button = document.querySelector('.et_bloom_submit_subscription');
    // bloom_update_stats_table('imp', jQuery(this_button))
    jQuery('body').on('click', '.et_bloom_submit_subscription', bloom_send_form);

    /**
     * Delegated on submit, not on the click above, so that pressing Enter in
     * a field is recorded too — that path never reaches bloom_send_form().
     */
    jQuery('body').on('submit', 'form', bloom_record_submitted_optin);
}

function bloom_record_submitted_optin() {
    let button = jQuery(this).find('.et_bloom_submit_subscription').first();
    if (!button.length) return;

    let id = button.data('current_optin_id');
    if (undefined === id) id = button.data('optin_id');
    if (undefined === id || null === id || '' === id) return;

    try {
        window.sessionStorage.setItem(SPAMKILL_BLOOM_OPTIN_KEY, String(id));
    } catch (e) {
        /**
         * Storage can be unavailable — hardened privacy modes, blocked
         * site data. The replay then falls back to the first optin on the
         * page, which is where it was before this shipped. Losing the hint
         * must never cost the visitor their submission.
         */
    }
}

/**
 * Read the recorded optin and clear it in one go.
 *
 * Consumed rather than left behind: a stale id outlives the replay it belongs
 * to, and the next submission in the same tab would complete whichever optin
 * the visitor used last time.
 */
function bloom_recall_submitted_optin() {
    try {
        let id = window.sessionStorage.getItem(SPAMKILL_BLOOM_OPTIN_KEY);
        window.sessionStorage.removeItem(SPAMKILL_BLOOM_OPTIN_KEY);
        return id;
    } catch (e) {
        return null;
    }
}

/**
 * Whether SpamKill converted this optin.
 *
 * Only a converted optin is ours to submit. Bloom's own optins - the toggle
 * off, a placement the conversion skipped, a failed conversion served
 * natively - keep Bloom's handler, which subscribes over AJAX and then runs
 * the success action. This handler used to take every subscribe button on
 * the page: a page-level submit on top of Bloom's AJAX call, which reloaded
 * the page mid-request, so every native placement "did nothing" after the
 * click (sandbox, 2026-09-11). The proxy action survives the escape and the
 * conversion; the identity field is what SpamKillDivi appends after it.
 */
function bloom_is_converted(form) {
    if (!form || !form.length) return false;

    var action = String(form.attr('action') || '');
    if (action.indexOf('protect.spamkill.dev') !== -1) return true;

    return form.find('input[name="plugin_identifier"][value="bloom"]').length > 0;
}

function bloom_send_form(e) {
    var form = jQuery(this).parents('form');
    if (!bloom_is_converted(form)) return;

    form.submit();
    e.stopImmediatePropagation();
    e.stopPropagation();
    e.preventDefault();
}

/**
 * The submit button of the optin that was actually submitted.
 *
 * A page can carry every placement at once — below-post, inline, widget,
 * popup, fly-in — and they all use the same class. Taking the first match
 * therefore replayed whichever optin came earliest in the DOM, never the
 * one the visitor used: the content optin always wins over a widget, and
 * popups and fly-ins render into wp_footer so they always lost. That is why
 * only the inline placement ever appeared to work.
 *
 * Three sources, in order of authority.
 *
 * 1. The posted optin id. SpamKillDivi::bloom_optin_field injects it as a
 *    hidden field, and it would be the best answer — but it does not arrive.
 *    The field is added after conversion so it has no fieldmap entry, and the
 *    proxy rebuilds the POST body from the fieldmap: on a live site it renders
 *    with the right value and comes back undefined. Moving it before
 *    conversion does not help either, because the API strips the form's hidden
 *    inputs. Read first anyway, so that fixing the proxy needs no plugin
 *    change.
 *
 * 2. og_formid on the return URL. The platform script points each converted
 *    form's spamkill_formurl at the page plus og_formid=<that form's dom id>,
 *    and the proxy returns the visitor there. This is server-side truth about
 *    the round trip in progress, and it still works for a visitor with site
 *    data blocked, so it outranks anything held in the tab.
 *
 * 3. What the submit side recorded in this tab. Needed when the platform
 *    script never ran or the form carries no id, and it is the only source
 *    that does not depend on the proxy at all.
 *
 * Nothing here is turned into a selector: ids 1 and 3 are compared against
 * dataset values, and 2 goes through getElementById. All three arrive from
 * outside the page, so none may be parsed as markup or as a selector.
 *
 * Falls back to the first optin when none resolves — the behaviour this had
 * before any of it shipped.
 *
 * @param {string|null} recalled the id the submit side recorded, if any
 */
function bloom_submitted_button(recalled) {
    let buttons = document.querySelectorAll('.et_bloom_submit_subscription');

    function by_optin_id(optin_id) {
        if (optin_id === undefined || optin_id === null || optin_id === '') return null;

        let wanted = String(optin_id);
        for (let i = 0; i < buttons.length; i++) {
            let data = buttons[i].dataset;
            if (data.current_optin_id === wanted || data.optin_id === wanted) {
                return buttons[i];
            }
        }
        return null;
    }

    return by_optin_id(spamkill_bloom.spamkill_bloom_optin)
        || bloom_button_in_returned_form()
        || by_optin_id(recalled)
        || (buttons.length ? buttons[0] : null);
}

/**
 * The submit button of the form the proxy named in og_formid.
 *
 * Returns null whenever the answer isn't unambiguous — no parameter, no such
 * element, or an element that holds no Bloom button (a stale conversion cache
 * can leave an id pointing at the wrong form). The caller then moves on to the
 * next source rather than acting on a guess.
 */
function bloom_button_in_returned_form() {
    let form_id;

    try {
        form_id = new URL(window.location.href).searchParams.get('og_formid');
    } catch (e) {
        return null;
    }

    if (!form_id) return null;

    // getElementById, never a selector: this value comes off the URL.
    let form = document.getElementById(form_id);
    if (!form) return null;

    return form.querySelector('.et_bloom_submit_subscription');
}

function bloom_post_handler() {
    /**
     * Recalled once, here, because reading it also clears it — see
     * bloom_recall_submitted_optin(). Passing it in keeps
     * bloom_submitted_button() free of that side effect.
     */
    let this_button = jQuery(bloom_submitted_button(bloom_recall_submitted_optin()));
    bloom_show_popup(this_button);
    bloom_fill_popup(spamkill_bloom, this_button);
    bloom_perform_subscription(this_button, spamkill_bloom);

}

function bloom_perform_subscription(this_button, spamkill_bloom) {
    var this_form = this_button.parents('form');
    var list_id = this_button.data('list_id');
    var account_name = this_button.data('account');
    var service = this_button.data('service');
    var name = '';
    var last_name = '';
    var email = undefined !== spamkill_bloom.email ? spamkill_bloom.email : 'test@user.com';
    var page_id = this_button.data('page_id');
    var optin_id = this_button.data('optin_id');
    var jQuerysuccess_action_el = this_button.closest('.et_bloom_success_action');
    var success_action_details = jQuerysuccess_action_el.length > 0 ? jQuerysuccess_action_el.parent().data('success_action_details').split('|') : [];
    var success_action = 2 === success_action_details.length ? success_action_details[0] : '';
    var success_action_url = '' !== success_action ? success_action_details[1] : '';
    var ip_address = this_button.data('ip_address');
    var custom_fields = {};

    ip_address = ip_address ? 'true' : 'false';

    let subscribe_data = {
        'list_id': list_id,
        'account_name': account_name,
        'service': service,
        'email': email,
        'page_id': page_id,
        'optin_id': optin_id,
        'ip_address': ip_address
    }
    if (undefined !== spamkill_bloom.first_name) {
        name = undefined !== spamkill_bloom.first_name ? spamkill_bloom.first_name : '';
        subscribe_data['name'] = name;
    }

    if (undefined !== spamkill_bloom.last_name) {
        last_name = undefined !== spamkill_bloom.last_name ? spamkill_bloom.last_name : '';
        subscribe_data['last_name'] = last_name;
    }

    $subscribe_data = JSON.stringify(subscribe_data);

    jQuery.ajax({
        type: 'POST',
        dataType: 'json',
        url: bloomSettings.ajaxurl,
        data: {
            action: 'bloom_subscribe',
            subscribe_data_array: $subscribe_data,
            custom_fields: custom_fields,
            subscribe_nonce: bloomSettings.subscribe_nonce
        },
        beforeSend: function (data) {
            this_button.addClass('et_bloom_button_text_loading');
            this_button.find('.et_bloom_subscribe_loader').css({
                'display': 'block'
            });

            /**
             * Scroll the optin being submitted into view — and only for the
             * placements that sit in the page flow.
             *
             * This used to be a document-wide lookup for
             * .et_bloom_inline_form, a class the widget, popup and fly-in
             * placements do not have. There it dereferenced null, and
             * because the throw happens inside beforeSend jQuery never
             * reached transport.send(): no request, so no success callback,
             * so neither the success message nor the redirect ever ran.
             *
             * Popups and fly-ins are fixed overlays with nothing to scroll
             * to, so skipping them is the intended behaviour, not a
             * fallback.
             */
            let inline_optin = this_button.closest('.et_bloom_inline_form, .et_bloom_below_post');
            if (inline_optin.length && typeof inline_optin[0].scrollIntoView === 'function') {
                inline_optin[0].scrollIntoView({ behavior: 'smooth' });
            }
        },
        success: function (data) {
            this_button.removeClass('et_bloom_button_text_loading');
            this_button.find('.et_bloom_subscribe_loader').css({
                'display': 'none'
            });

            if (data) {
                if (data.error) {
                    this_form.find('.et_bloom_error_message').remove();
                    this_form.prepend('<h2 class="et_bloom_error_message">' + data.error + '</h2>');
                    this_form.parent().parent().find('.et_bloom_form_header').addClass('et_bloom_with_error');
                }
                if (data.success) {
                    /**
                     * No need to update manually, because it auto updates the table
                     */
                    // bloom_update_stats_table('con', this_button);

                    //set_cookie(365, 'et_bloom_subscribed_to_' + optin_id + list_id + '=true');

                    spamkill_front.prevent_resubmit();
                    if ('' === success_action || '' === success_action_url) {
                        this_form.parent().find('.et_bloom_success_message').addClass('et_bloom_animate_message');
                        this_form.parent().find('.et_bloom_success_container').addClass('et_bloom_animate_success');

                        /**
                         * Unlock before detaching the form, not after.
                         * bloom_unlock_content() locates the container by
                         * walking up from the submit button, which lives
                         * inside the form — removing it first leaves the
                         * button in a detached subtree, closest() comes back
                         * empty, and the locked content never revealed.
                         * The unlock replaces .et_bloom_locked_form anyway,
                         * so the form is gone either way.
                         */
                        bloom_unlock_content(this_button);
                        this_form.remove();
                    } else {
                        setTimeout(function () {
                            window.location = success_action_url;
                        }, 500);
                    }
                }
            }
        }
    });

}

function bloom_unlock_content(this_button) {

    /**
     * bloom_locked_containers are filled before the real bloom scripts hide them
     */
    if (typeof bloom_locked_containers === 'undefined') return;
    var $locked_containers = bloom_locked_containers;

    /**
     * Return if no locked containers are found
     */
    if ($locked_containers.length == 0) return true;

    var $current_container = this_button.closest('.et_bloom_locked_container'),
        container_id = $current_container.data('container_id'),
        locked_page_id = $current_container.data('page_id'),
        locked_optin_id = typeof $current_container.data('current_optin_id') !== 'undefined' ? $current_container.data('current_optin_id') : $current_container.data('optin_id');

    bloom_set_cookie(365, 'et_bloom_unlocked' + locked_optin_id + locked_page_id + '=true');
    $current_container.find('.et_bloom_locked_form').replaceWith($locked_containers[container_id]);
    $current_container.find('.et_bloom_locked_content').css({ 'display': 'block' });
}

/**
 * Reopen the overlay the visitor submitted from.
 *
 * A popup or fly-in is closed again by the time the proxy sends the visitor
 * back, so the replay has to reopen it or the success message lands in markup
 * nobody can see — the optin looks like it did nothing at all.
 *
 * This used to sweep the document for .et_bloom_trigger_bottom. That is one
 * of Bloom's six triggers ("at bottom of post"); an optin set to a time
 * delay, inactivity, scroll depth, after-commenting or after-purchase carries
 * a different et_bloom_trigger_* class and was never reopened. Matching the
 * prefix instead covers all six, including any Bloom adds later.
 *
 * The trigger class is the right anchor because Bloom puts it on the same
 * element it toggles et_bloom_visible on — that is the element the old code
 * was already adding the class to, and the one the stylesheet hides. In-flow
 * placements (inline, below-post, widget) have no trigger ancestor and need
 * no reopening, so they fall out here.
 *
 * Scoped to the submitted optin: the document-wide sweep popped open every
 * other matching optin on the page as a side effect of completing one.
 */
function bloom_show_popup(this_button) {
    if (!this_button || !this_button.length) return;

    let overlay = this_button.closest('[class*="et_bloom_trigger_"]');
    if (!overlay.length || overlay.hasClass('et_bloom_visible')) return;

    overlay.addClass('et_bloom_visible');
    overlay.addClass('et_bloom_animated');
    overlay.find('.et_bloom_image').addClass('et_bloom_visible_image');
}

/**
 * Put the replayed values back into the optin the visitor submitted.
 *
 * Every field is optional: a Bloom optin can collect email only, and the
 * placements differ in markup again beyond that. A field that isn't on the
 * page must be skipped rather than dereferenced — this runs *before*
 * bloom_perform_subscription(), so anything thrown here takes the whole
 * replay down with it and the visitor sees nothing happen at all.
 *
 * Lookups are scoped to the submitted form when the caller knows which one
 * that is. A page can hold several optins, and the document-wide queries
 * this used to do would fill whichever came first in the DOM — writing the
 * visitor's details into an optin they never touched.
 */
function bloom_fill_popup(spamkill_bloom, this_button) {
    var scope = (this_button && this_button.length) ? this_button.parents('form') : null;

    function field(selector) {
        if (scope && scope.length) {
            var scoped = scope.find(selector);
            return scoped.length ? scoped[0] : null;
        }
        return document.querySelector(selector);
    }

    var first_name_input = field('.et_bloom_subscribe_name input');
    if (undefined !== spamkill_bloom.first_name && first_name_input) {
        first_name_input.value = spamkill_bloom.first_name;
    }

    var last_name_input = field('.et_bloom_subscribe_last input');
    if (undefined !== spamkill_bloom.last_name && last_name_input) {
        last_name_input.value = spamkill_bloom.last_name;
    }

    var email_input = field('.et_bloom_subscribe_email input.et_bloom_subscribe_email');
    if (email_input) {
        email_input.value = spamkill_bloom.email;
    }
}

function bloom_get_form_data() {
    let form = document.querySelector('.et_pb_contact_form');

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

function bloom_update_stats_table(type, jQuerythis_button) {
    // do not update stats if visitor logged in
    if ('logged' === bloomSettings.is_user_logged_in) {
        return;
    }

    var jQueryoptin_id = typeof jQuerythis_button.data('current_optin_id') !== 'undefined' ? jQuerythis_button.data('current_optin_id') : jQuerythis_button.data('optin_id')
        , jQuerypage_id = jQuerythis_button.data('page_id')
        , jQuerylist_id = jQuerythis_button.data('list_id');

    var cookie = 'et_bloom_optin_'.concat(jQueryoptin_id, '_', jQuerylist_id, '_', type);

    if (bloom_cookieExists(cookie)) {
        return;
    }

    jQuerystats_data = JSON.stringify({
        'type': type,
        'optin_id': jQueryoptin_id,
        'page_id': jQuerypage_id,
        'list_id': jQuerylist_id
    });

    jQuery.ajax({
        type: 'POST',
        url: bloomSettings.ajaxurl,
        data: {
            action: 'bloom_handle_stats_adding',
            stats_data_array: jQuerystats_data,
            update_stats_nonce: bloomSettings.stats_nonce
        }
    }).done(function () {
        bloom_set_cookie(365, cookie.concat('=true'));
    });
}

function bloom_setCookieExpire(days) {
    var ms = days * 24 * 60 * 60 * 1000;

    var date = new Date();
    date.setTime(date.getTime() + ms);

    return "; expires=" + date.toUTCString();
}

function bloom_checkCookieValue(cookieName, value) {
    return bloom_parseCookies()[cookieName] == value;
}

function bloom_cookieExists(cookie_name) {
    return 'undefined' !== typeof bloom_parseCookies()[cookie_name];
}

function bloom_parseCookies() {
    var cookies = document.cookie.split('; ');

    var ret = {};
    for (var i = cookies.length - 1; i >= 0; i--) {
        var el = cookies[i].split('=');
        ret[el[0]] = el[1];
    }
    return ret;
}

function bloom_set_cookie(jQueryexpire, jQuerycookie_content) {
    var jQuerycookie_content = '' == jQuerycookie_content ? 'etBloomCookie=true' : jQuerycookie_content;
    cookieExpire = bloom_setCookieExpire(jQueryexpire);
    document.cookie = jQuerycookie_content + cookieExpire + "; path=/";
}