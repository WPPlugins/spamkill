<?php

if (!defined('ABSPATH')) exit;

global $spamkillNoticed;
$spamkillNoticed = false;

class SpamKillOtherPlugins
{
    private $plugins = [
        'comment_form' => [
            'name' => 'WordPress Comment Forms',
            'file' => '',
            'installed' => true,
            'activated' => true,
        ],
        'thrive_form' => [
            'name' => 'Thrive Forms',
            'file' => 'thrive-leads/thrive-leads.php',
            'installed' => false,
            'activated' => false,
        ],
        'gravity_form' => [
            'name' => 'Gravity Forms',
            'file' => 'gravityforms/gravityforms.php',
            'installed' => false,
            'activated' => false,
        ],
        'fluent_form' => [
            'name' => 'Fluent Forms',
            'file' => 'fluentform/fluentform.php',
            'installed' => false,
            'activated' => false,
        ],
        'everest_form' => [
            'name' => 'Everest Forms',
            'file' => 'everest-forms/everest-forms.php',
            'installed' => false,
            'activated' => false,
        ],
        'forminator_form' => [
            'name' => 'Forminator Forms',
            'file' => 'forminator/forminator.php',
            'installed' => false,
            'activated' => false,
        ],
        'formidable_form' => [
            'name' => 'Formidable Forms',
            'file' => 'formidable/formidable.php',
            'installed' => false,
            'activated' => false,
        ],
        'mailerlite_form' => [
            'name' => 'Mailerlite Forms',
            'file' => 'official-mailerlite-sign-up-forms/mailerlite.php',
            'installed' => false,
            'activated' => false,
        ],
        'wpforms_form' => [
            'name' => 'WP Forms',
            'file' => 'wpforms-lite/wpforms.php',
            'installed' => false,
            'activated' => false,
        ],
        'cf7_form' => [
            'name' => 'Contact Form 7 Forms',
            'file' => 'contact-form-7/wp-contact-form-7.php',
            'installed' => false,
            'activated' => false,
        ],
        'elementor_form' => [
            'name' => 'Elementor Forms',
            'file' => 'elementor-pro/elementor-pro.php',
            'installed' => false,
            'activated' => false,
        ],
        'divi_form' => [
            'name' => 'Divi Forms',
            'file' => '',
            'installed' => false,
            'activated' => false,
        ],
        'bloom_form' => [
            'name' => 'Bloom Forms',
            'file' => 'bloom/bloom.php',
            'installed' => false,
            'activated' => false,
        ],
        'bricks_form' => [
            'name' => 'Bricks Forms',
            'file' => '',
            'installed' => false,
            'activated' => false,
        ],
    ];

    /**
     * Memoized list of integration ids owed a notice this request.
     *
     * The dismiss handler is attached on admin_enqueue_scripts and the
     * notices are printed later on admin_notices, so the answer has to be
     * computed once and shared: deciding twice would let the two disagree,
     * and that shows up as a dismissible notice whose X does nothing.
     *
     * Memoizing also keeps validate_api_key() — which this consults, and
     * which can register the invalid-key notice and schedule a background
     * verification — to a single call on the notice path.
     */
    private $pending_notice_ids = null;

    /**
     * Prepare plugin information
     */
    /**
     * Shared lazily-built instance.
     *
     * Constructing this class is expensive — get_plugins() header-parses
     * every installed plugin file and wp_get_theme() runs twice — so the
     * front-end callers that need only plugin_info() must not each build
     * their own. Use this instead of `new SpamKillOtherPlugins()`.
     */
    private static $instance = null;

    public static function instance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    function __construct()
    {
        if (!function_exists('get_plugins')) { // https://github.com/Yoast/wordpress-seo/issues/15401
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $site_plugins = get_plugins();
        $plugins = $this->plugins;
        foreach ($plugins as $name => $plugin) {
            if (isset($site_plugins[$plugin['file']])) {
                $this->plugins[$name]['installed'] = true;
                $this->plugins[$name]['activated'] = is_plugin_active($plugin['file']);
            }
        }

        /**
         * WPForms Pro ships as wpforms/wpforms.php, a different file from the
         * Lite build (wpforms-lite/wpforms.php) listed in $plugins. Without
         * this, paying WPForms customers saw a permanently disabled toggle.
         */
        if (isset($site_plugins['wpforms/wpforms.php'])) {
            $this->plugins['wpforms_form']['installed'] = true;
            if (is_plugin_active('wpforms/wpforms.php')) {
                $this->plugins['wpforms_form']['activated'] = true;
            }
        }

        /**
         * Check the current theme is 'Divi'. get_template() catches Divi
         * child themes, whose own name isn't 'Divi' but whose parent is.
         */
        $theme = wp_get_theme();
        if ($theme->name == 'Divi' || $theme->get_template() == 'Divi') {
            $name = 'divi_form';
            $this->plugins[$name]['installed'] = true;
            $this->plugins[$name]['activated'] = true;
        }

        /**
         * Check the current theme is 'Bricks'
         */
        $theme = wp_get_theme();
        if (preg_match('/Bricks/', $theme->name, $matches)) {
            $name = 'bricks_form';
            $this->plugins[$name]['installed'] = true;
            $this->plugins[$name]['activated'] = true;
        }

        add_action('wp_ajax_spamkill_dismiss_notification', array($this, 'spamkill_dismiss_notification'));

        if (defined('DOING_AJAX') && DOING_AJAX) {
            return false;
        }

        if (defined('DOING_CRON') && DOING_CRON) {
            return false;
        }

        /**
         * Display notices only one time
         */
        global $spamkillNoticed;
        if ($spamkillNoticed) return false;
        add_action('admin_enqueue_scripts', array($this, 'enqueue_notice_script'));
        add_action('admin_notices', array($this, 'admin_notice'));
        $spamkillNoticed = true;
    }

    /**
     * Hide notifications when user clicks 'close' icon in the notification
     */
    function spamkill_dismiss_notification()
    {
        check_ajax_referer('spamkill_dismiss_notification', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error();
        }

        $plugin_id = isset($_POST['plugin_id']) ? sanitize_key(wp_unslash($_POST['plugin_id'])) : '';
        if ($plugin_id !== '' && isset($this->plugins[$plugin_id])) {
            set_transient('spamkill_notification_closed_' . $plugin_id, true, DAY_IN_SECONDS);
            wp_send_json_success();
        }
        wp_send_json_error();
    }

    /**
     * Integration ids owed a "you can protect this in one click" notice.
     *
     * Split out of admin_notice() so the same verdict drives both the script
     * attach and the render. It used to be a side effect of the render loop
     * ($this->noticeShown, set while echoing), which there is no way to
     * consult from the earlier admin_enqueue_scripts pass.
     */
    private function pending_notice_ids()
    {
        if ($this->pending_notice_ids !== null) return $this->pending_notice_ids;

        $this->pending_notice_ids = array();

        /**
         * Builder integrations are Pro features — don't nag about enabling
         * them in free mode (the freemium notice handles the upsell).
         */
        if (SpamKill::is_free_mode()) return $this->pending_notice_ids;

        if (!SpamKill_Settings::validate_api_key()) return $this->pending_notice_ids;

        $options = get_option('spamkill_settings');
        if (!is_array($options)) return $this->pending_notice_ids;

        foreach ($this->plugins as $id => $plugin) {
            if (empty($plugin['activated'])) continue;
            if (array_key_exists('enable_' . $id . '_protection', $options)) continue;
            if (get_transient('spamkill_notification_closed_' . $id)) continue;

            $this->pending_notice_ids[] = $id;
        }

        return $this->pending_notice_ids;
    }

    /**
     * The dismiss handler for those notices, attached to jquery rather than
     * printed as a tag after them.
     *
     * Bound at DOM ready to the notice elements themselves and delegated to
     * .notice-dismiss inside them, because WordPress injects that button
     * after DOM ready. The notices are in the document by then whether this
     * runs from the admin head or the footer.
     */
    function enqueue_notice_script()
    {
        if (!$this->pending_notice_ids()) return;

        wp_enqueue_script('jquery');
        wp_add_inline_script('jquery', sprintf(
            'jQuery(document).ready(function($) {
    $(".notice.notice-info.is-dismissible").on("click", ".notice-dismiss", function(e) {
        e.preventDefault();
        $.ajax({
            url: ajaxurl,
            type: "POST",
            data: {
                action: "spamkill_dismiss_notification",
                plugin_id: $(this).closest(".notice").data("plugin-id"),
                nonce: %s
            }
        });
    });
});',
            wp_json_encode(wp_create_nonce('spamkill_dismiss_notification'))
        ));
    }

    function admin_notice()
    {
        foreach ($this->pending_notice_ids() as $id) {
            // the comment-form toggle lives on the Configuration tab
            $tab = ($id === 'comment_form') ? 'configuration' : 'integrations';
            $click_here = '<a href="' . esc_url(admin_url('admin.php?page=spamkill&tab=' . $tab)) . '">Click here</a>';
            echo '<div class="notice notice-info is-dismissible"  data-plugin-id="' . esc_attr($id) . '">
                        <p>SpamKill: You can protect all ' . esc_html($this->plugins[$id]['name']) . ' with SpamKill with just one click. ' . wp_kses_post($click_here) . ' to enable the protection.</p>
                    </div>';
        }
    }

    /**
     * Display names of supported form builders active on this site
     * (excluding the always-present comment form). Powers the
     * personalized upsell copy.
     */
    function detected_builder_names()
    {
        $names = array();
        foreach ($this->plugins as $id => $plugin) {
            if ($id === 'comment_form') continue;
            if ($plugin['activated']) $names[] = $plugin['name'];
        }
        return $names;
    }

    /**
     * Static file => name map for contexts (activation hooks) where
     * constructing the full detector — with its admin-notice side
     * effects — would be wrong. Mirrors the files in $plugins.
     */
    private static $builder_files = [
        'thrive-leads/thrive-leads.php'                  => 'Thrive Forms',
        'gravityforms/gravityforms.php'                  => 'Gravity Forms',
        'fluentform/fluentform.php'                      => 'Fluent Forms',
        'everest-forms/everest-forms.php'                => 'Everest Forms',
        'forminator/forminator.php'                      => 'Forminator Forms',
        'formidable/formidable.php'                      => 'Formidable Forms',
        'official-mailerlite-sign-up-forms/mailerlite.php' => 'Mailerlite Forms',
        'wpforms-lite/wpforms.php'                       => 'WP Forms',
        'contact-form-7/wp-contact-form-7.php'           => 'Contact Form 7',
        'elementor-pro/elementor-pro.php'                => 'Elementor Forms',
        'bloom/bloom.php'                                => 'Bloom Forms',
        'wpforms/wpforms.php'                            => 'WP Forms', // Pro build
    ];

    public static function builder_name_for_file($plugin_file)
    {
        return isset(self::$builder_files[$plugin_file]) ? self::$builder_files[$plugin_file] : null;
    }

    /**
     * Return plugin info by plugin name
     * is installed? is activated? etc.
     */
    function plugin_info($name)
    {
        $response = [
            'installed' => false,
            'activated' => false,
        ];

        if (isset($this->plugins[$name])) {
            $response['installed'] = $this->plugins[$name]['installed'];
            $response['activated'] = $this->plugins[$name]['activated'];
        }

        return $response;
    }
}
