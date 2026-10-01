
/**
 * Scroll to the confirmation message if it exists.
 * 
 * This function is called on page load to scroll to the confirmation message if it exists.
 */
function maybe_scroll_to_confirmation_message() {
    const confirmationMessage = document.querySelector('.gform_confirmation_message');
    if (confirmationMessage) {
        confirmationMessage.scrollIntoView({
            behavior: 'smooth',  // Smooth scrolling
            block: 'start'       // Scroll to the top of the element
        });
    }
}

maybe_scroll_to_confirmation_message();