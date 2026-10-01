/**
 * Hydrator for Thrive Leads' AJAX-delivered lightbox.
 *
 * Thrive lazy-loads its lightbox over admin-ajax and inserts the HTML with
 * jQuery, which executes inline scripts itself. What the fragment still
 * needs is the SpamKill front handler — loaded here by URL, because the
 * enqueue window closed long before the lightbox existed — and a re-run
 * of the page-load events Thrive's own scripts bind on.
 *
 * ARMING. The fragment used to carry a pixel (an <img> with an inline
 * onload handler on a data: URI) as its trigger; the escaped fragment can
 * no longer contain one, so this file arms itself on the wrapper the PHP
 * side emits around the lightbox (<div id="spamkill-thrive-ajax-protection">).
 *
 * Distinct function and marker names, on purpose. This file and
 * spamclean-js-hydrator.js can both be enqueued on one page (Thrive Leads
 * plus AJAX Form Protection), and while they shared a global
 * spamclean_hydrate() whichever printed last silently replaced the other —
 * on such a site the lightbox got the generic hydrator, which never loads
 * the Thrive handler. Each hydrator now answers only its own marker.
 */
var SPAMCLEAN_THRIVE_CONTAINER = 'spamkill-thrive-ajax-protection';

function spamclean_thrive_hydrate() {
    if (window.spamclean_thrive_hydrated) return;

    window.spamclean_thrive_hydrated = true;

    /**
     * Check spamkill_thrive_all.front_handler
     * This only presents on AJAX loaded forms (first load only)
     */
    if (typeof spamkill_thrive_all !== 'undefined' && spamkill_thrive_all.front_handler) {
        var thrive_front_script = document.createElement('script');
        thrive_front_script.setAttribute('src', spamkill_thrive_all.front_handler);
        document.head.appendChild(thrive_front_script);

        console.log('thrive ajax - hydrating...');

        setTimeout(spamclean_thrive_fake_events, 4000);
        setTimeout(spamclean_thrive_fake_load_event, 5000);
    }

}

function spamclean_thrive_fake_events() {
    console.log('thrive - dispatching domcontentloaded event...');
    window.document.dispatchEvent(new Event("DOMContentLoaded", {
        bubbles: true,
        cancelable: true
    }));
}

function spamclean_thrive_fake_load_event() {
    console.log('thrive - dispatching load event...');
    dispatchEvent(new Event('load'));
}

/**
 * Arm: hydrate as soon as Thrive inserts the wrapped lightbox. Runs at
 * most once; the observer is dropped after it fires. A wrapper already in
 * the document when this script runs is handled by the synchronous check.
 */
(function spamclean_thrive_arm() {
    if (typeof MutationObserver === 'undefined') return;

    function check() {
        if (window.spamclean_thrive_hydrated) return true;
        if (!document.getElementById(SPAMCLEAN_THRIVE_CONTAINER)) return false;
        spamclean_thrive_hydrate();
        return true;
    }

    if (check()) return;

    var observer = new MutationObserver(function () {
        if (check()) observer.disconnect();
    });
    observer.observe(document.documentElement, { childList: true, subtree: true });
})();
