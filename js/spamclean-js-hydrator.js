/**
 * Hydrator for forms delivered through admin-ajax.php ("AJAX Form
 * Protection").
 *
 * The site's own popup or multi-step loader fetches a form over AJAX and
 * inserts the response with innerHTML — and script elements inserted that
 * way never execute. This re-creates them so they do, then re-fires the
 * page-load events the delivered form's own scripts bind on (they fired
 * long before the form existed).
 *
 * ARMING. The response used to carry a pixel — an <img> with an inline
 * onload handler on a data: URI — that fired the moment the fragment
 * rendered. That trigger is gone: an inline event handler and a data: URI
 * are exactly what the escaped response can no longer contain. Instead
 * this file arms itself: a MutationObserver watches for the wrapper the
 * PHP side still emits (<div id="spamkill-ajax-protection">) and hydrates
 * when it enters the document.
 *
 * Everything below the arming is deliberately unchanged. The parent
 * innerHTML rewrite and the synthetic DOMContentLoaded/load events are the
 * load-bearing part of this feature, and they are kept as they were. The
 * one addition is the null guard: the old code set the once-only flag
 * before looking the container up, so a call with no container in the
 * document threw AND spent the flag.
 */
var SPAMCLEAN_CONTAINER = 'spamkill-ajax-protection';

function spamclean_hydrate(container = SPAMCLEAN_CONTAINER) {
    if (window.spamclean_hydrated) return;

    var node = document.getElementById(container);
    if (!node || !node.parentElement) return;

    window.spamclean_hydrated = true;

    console.log('hydrating...');
    let elm = node.parentElement;
    let html = node.innerHTML;
    spamclean_set_inner_html(elm, html);

    setTimeout(spamclean_fake_events, 2000);

}

function spamclean_fake_events() {
    console.log('dispatching events...');
    window.document.dispatchEvent(new Event("DOMContentLoaded", {
        bubbles: true,
        cancelable: true
    }));

    dispatchEvent(new Event('load'));

}

/**
 * https://stackoverflow.com/a/47614491/18752911
 */
function spamclean_set_inner_html(elm, html) {
    elm.innerHTML = html;

    Array.from(elm.querySelectorAll("script"))
        .forEach(oldScriptEl => {
            const newScriptEl = document.createElement("script");

            Array.from(oldScriptEl.attributes).forEach(attr => {
                newScriptEl.setAttribute(attr.name, attr.value)
            });

            const scriptText = document.createTextNode(oldScriptEl.innerHTML);
            newScriptEl.appendChild(scriptText);

            oldScriptEl.parentNode.replaceChild(newScriptEl, oldScriptEl);
        });
}

/**
 * Arm: hydrate as soon as the wrapper enters the document.
 *
 * Runs at most once. The hydrate itself unwraps the container (the parent
 * takes its children), so the marker cannot re-trigger, and the observer
 * is dropped as soon as it has fired or found nothing left to do. A
 * fragment that was already in the document when this script ran is
 * handled by the synchronous check before the observer is attached.
 */
(function spamclean_arm() {
    if (typeof MutationObserver === 'undefined') return;

    function check() {
        if (window.spamclean_hydrated) return true;
        if (!document.getElementById(SPAMCLEAN_CONTAINER)) return false;
        spamclean_hydrate();
        return true;
    }

    if (check()) return;

    var observer = new MutationObserver(function () {
        if (check()) observer.disconnect();
    });
    observer.observe(document.documentElement, { childList: true, subtree: true });
})();
