<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * Protect Forminator Forms
 */
class SpamKillForminator
{
    function __construct()
    {
        add_filter('spamkill_before_convert_forminator_form', array($this, 'protect_form'), 10, 2);
    }

    function protect_form($form, $data)
    {
        /**
         * if the form contains 'wp-json/wp/' as the referer,
         * then this happens during wp-admin save/publish screen. (no need to convert the form)
         */
        if (preg_match('/name=[\'"]_wp_http_referer[\'"][\s]+value=[\'"]\/wp-json\/wp\//', $form, $output_array)) {
            return [
                'form' => $form,
                'return' => true // prevent further processing
            ];
        }
        return $form;
    }
}
