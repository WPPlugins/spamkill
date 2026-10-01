/**
 * Load the Gravity conditional-logic overrides only once Gravity's own
 * script has defined the functions we replace — otherwise gform would load
 * afterwards and clobber our versions. The old code just waited a fixed
 * 500ms and hoped; poll for readiness instead (with a timeout fallback).
 */
(function () {
    if (typeof spamkill_gravity_overrides === 'undefined' || !spamkill_gravity_overrides.overrides_url) {
        return;
    }

    var injected = false;
    var attempts = 0;
    var MAX_ATTEMPTS = 40; // ~10s at 250ms

    function injectOverrides() {
        if (injected) return;
        injected = true;
        var script = document.createElement('script');
        script.setAttribute('src', spamkill_gravity_overrides.overrides_url);
        document.head.appendChild(script);
    }

    function whenGravityReady() {
        attempts++;
        // typeof is the safe way to probe possibly-undeclared globals.
        if (typeof window.gform !== 'undefined' && typeof gf_input_change !== 'undefined') {
            injectOverrides();
        } else if (attempts < MAX_ATTEMPTS) {
            setTimeout(whenGravityReady, 250);
        } else {
            injectOverrides(); // fallback: match the old best-effort behavior
        }
    }

    whenGravityReady();
})();
