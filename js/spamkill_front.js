var spamkill_front = {};
(function ($) {
    console.info('spamkill_front loaded');

    spamkill_front.create_and_add_hidden_field = function (name, data, form) {
        let hidden_input = document.createElement("input");
        hidden_input.setAttribute("type", "hidden");
        hidden_input.setAttribute("name", name);
        hidden_input.setAttribute("value", data);
        form.appendChild(hidden_input);
        return form;
    }

    spamkill_front.post_to_url = function (path, data, method) {
        method = method || "post";

        var form = document.createElement("form");
        form.setAttribute("method", method);
        form.setAttribute("action", path);

        for (var id in data) {
            if (typeof data[id] === 'object' && data[id] !== null) {
                for (const nested_id in data[id]) {
                    let new_id = id + '[' + nested_id + ']';
                    if (typeof data[id][nested_id] === 'object' && data[id][nested_id] !== null) {
                        for (const nested_id_l2 in data[id][nested_id]) {
                            let new_id_l2 = id + '[' + nested_id + ']' + '[' + nested_id_l2 + ']';
                            form = spamkill_front.create_and_add_hidden_field(new_id_l2, data[id][nested_id][nested_id_l2], form);
                        }
                    } else {
                        form = spamkill_front.create_and_add_hidden_field(new_id, data[id][nested_id], form)
                    }
                }
            } else {
                form = spamkill_front.create_and_add_hidden_field(id, data[id], form)
            }
        }

        document.body.appendChild(form);
        form.submit();
    }

    /**
     * Prevent form re-submitting
     * When the user revisit the page or user refresh the page.
     * 
     * https://stackoverflow.com/questions/6320113/how-to-prevent-form-resubmission-when-page-is-refreshed-f5-ctrlr/45656609#45656609
     */
    spamkill_front.prevent_resubmit = function () {
        if (window.history.replaceState) {
            window.history.replaceState(null, null, window.location.href);
        }
    }

    /**
     * Show overlay with CSS spinner
     */
    spamkill_front.show_overlay = function () {
        // Create the overlay div
        let overlay = document.createElement('div');
        overlay.id = 'spamkill_overlay';
        overlay.style.position = 'fixed';
        overlay.style.top = 0;
        overlay.style.left = 0;
        overlay.style.width = '100%';
        overlay.style.height = '100%';
        overlay.style.backgroundColor = 'rgba(0, 0, 0, 0.5)';
        overlay.style.zIndex = '1000';
        overlay.style.display = 'flex';
        overlay.style.justifyContent = 'center';
        overlay.style.alignItems = 'center';
        // Create the CSS spinner (loader)
        let loader = document.createElement('div');
        loader.id = 'loader';
        loader.style.border = '8px solid #F3F3F3';  // Light gray border
        loader.style.borderTop = '8px solid #3498DB'; // Blue border
        loader.style.borderRadius = '50%';
        loader.style.width = '60px';
        loader.style.height = '60px';
        loader.style.animation = 'spin 1s linear infinite'; // CSS Animation
        // Append loader to overlay
        overlay.appendChild(loader);
        // Append overlay to body
        document.body.appendChild(overlay);
        // Define the @keyframes for the spin animation via JavaScript
        let styleSheet = document.createElement("style");
        styleSheet.type = "text/css";
        styleSheet.innerText = `
            @keyframes spin {
                0% { transform: rotate(0deg); }
                100% { transform: rotate(360deg); }
            }
        `;
        document.head.appendChild(styleSheet);
    }

    /**
     * Hide the overlay spinner
     */
    spamkill_front.hide_overlay = function () {
        let overlay = document.getElementById('spamkill_overlay');
        if (overlay) {
            document.body.removeChild(overlay);
        }
    }
})(jQuery)