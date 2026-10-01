<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * Protect Everest Forms
 */
class SpamKillEverest
{
    function __construct()
    {
        add_filter('spamkill_before_convert_everest_form', array($this, 'protect_form'), 10, 2);
    }

    function protect_form($form, $data)
    {
        /**
         * if the form contains 'wp-json/wp/' as the action,
         * then this happens during wp-admin save/publish screen. (no need to convert the form)
         */
        if (preg_match('/action=[\'"]\/wp-json\/wp\//', $form, $output_array)) {
            return [
                'form' => $form,
                'return' => true // prevent further processing
            ];
        }
        return $form;
    }
}
