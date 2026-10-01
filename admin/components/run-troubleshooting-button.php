<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;
/**
 * SpamKill Run Troubleshooting Button
 */
class SpamkillRunTroubleshootingButton{

    function __construct($parent_hook_suffix){
        /**
         * Enqueue only in the SpamKill admin page
         */
        add_action('load-' . $parent_hook_suffix, array($this, 'enqueue'));
    }

    function enqueue(){
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin'));
    }

    function enqueue_admin(){
        /**
         * Add Button JS File
         */
        wp_enqueue_script( 
            'spamkill-run-troubleshooting-button', 
            SPAMKILL_URI . 'admin/components/run-troubleshooting-button.js', 
            array('jquery'), 
            SPAMKILL_VERSION, 
            true
        );

        $data = array(
            'nonce_for_troubleshoot' => wp_create_nonce('spamkill_troubleshoot')
        );
            
        wp_localize_script('spamkill-run-troubleshooting-button', 'spamkill_troubleshoot', $data);

        /**
         * Add Button Styles
         */
        wp_enqueue_style( 
            'spamkill-run-troubleshooting-button-css', 
            SPAMKILL_URI . 'admin/components/run-troubleshooting-button.css', 
            [],
            SPAMKILL_VERSION
        );   
    }
}