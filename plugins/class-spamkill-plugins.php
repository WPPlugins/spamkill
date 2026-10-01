<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * SpamKill Plugin Helpers
 */
class SpamKillPlugins
{
    public $thrive;
    public $everest;
    public $gravity;
    public $elementor;

    function __construct()
    {
        /**
         * Thrive Forms Protection
         */
        require_once(SPAMKILL_DIR . '/plugins/class-spamkill-thrive.php');
        $this->thrive = new SpamKillThrive();

        /**
         * Everest Forms Protection
         */
        require_once(SPAMKILL_DIR . '/plugins/class-spamkill-everest.php');
        $this->everest = new SpamKillEverest();

        /**
         * Gravity Forms Protection
         */
        require_once(SPAMKILL_DIR . '/plugins/class-spamkill-gravity.php');
        $this->gravity = new SpamKillGravity();

        /**
         * Elementor Forms Protection
         */
        require_once(SPAMKILL_DIR . '/plugins/class-spamkill-elementor.php');
        $spamkill_elementor = new SpamKillElementor();

        /**
         * Forminator Forms Protection
         */
        require_once(SPAMKILL_DIR . '/plugins/class-spamkill-forminator.php');
        $spamkill_forminator = new SpamKillForminator();

        /**
         * Divi Forms Protection
         */
        require_once(SPAMKILL_DIR . '/plugins/class-spamkill-divi.php');
        $spamkill_divi = new SpamKillDivi();

        /**
         * Bricks Forms Protection
         */
        require_once(SPAMKILL_DIR . '/plugins/class-spamkill-bricks.php');
        $spamkill_bricks = new SpamKillBricks();
    }
}
