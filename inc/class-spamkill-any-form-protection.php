<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * Protect any form in post or page
 * 
 * @since 2.2.3
 */
class SpamKillAnyFormProtection
{
    function __construct()
    {
        if (defined('DOING_AJAX') && DOING_AJAX) return;

        $options = get_option('spamkill_settings');
        if (isset($options['enable_any_form_protection']) && $options['enable_any_form_protection']) {
            /**
             * https://developer.wordpress.org/reference/functions/add_meta_box/
             */
            add_action('add_meta_boxes', array($this, 'add_meta_box'));
            add_action('save_post',      array($this, 'save'));

            /**
             * Each converted fragment this filter substitutes into
             * the_content goes through SpamKillFormEscaper::escape_output()
             * at the line it is substituted in — see protect_forms(). The
             * post content around it is the site's own and is not
             * rewritten.
             */
            add_filter('the_content', array($this, 'content_filter'), 9999);
        }
    }

    /**
     * Filter content and protect forms
     */
    public function content_filter($content)
    {
        $id = get_the_ID();
        $meta = get_post_meta($id);
        $protect_any_form = isset($meta['_spamclean_any_form_key']) ? $meta['_spamclean_any_form_key'][0] : false;

        if ($protect_any_form == 'yes' && !is_admin()) {
            $content = $this->protect_forms($content);
            $content = $this->remove_duplicate_scripts($content);
        }


        return $content;
    }

    /**
     * Protect forms in the content
     */
    public function protect_forms($content)
    {
        global $spamkill;
        preg_match_all('/<form.*?<\/form>/is', $content, $forms);

        if (sizeof($forms) > 0) {
            foreach ($forms[0] as $form) {
                if (preg_match('/action=["|\']?https:\/\/protect.spamkill/s', $form, $already_protected)) {
                    continue; // already protected
                } else if ($this->method_is_not_post($form)) {
                    continue; // method is NOT post 
                } else if ($this->is_known($form)) {
                    continue; // supported/known page
                } else {
                    require_once(SPAMKILL_DIR . '/lib/class-spamkill-email-field-extractor.php');
                    $protected = $spamkill->spamkill_shortcode([
                        'emailfieldname' => 'keepempty',
                        'protection_type' => 'anyform',
                    ], $form);
                    // Our fragment goes into the post content through the final escaping step.
                    $content = str_replace($form, SpamKillFormEscaper::escape_output($protected), $content);
                }
            }
        }
        return $content;
    }

    /**
     * Check whether is the form method is NOT post
     */
    public function method_is_not_post($form)
    {
        preg_match('/method=["|\']?POST/is', $form, $matches);
        if (sizeof($matches) > 0) {
            return false;
        } else {
            return true;
        }
    }

    /**
     * Remove duplicate scripts
     * 
     * duplicate scripts cause errors
     */
    public function remove_duplicate_scripts($content)
    {
        /**
         * Order-agnostic on the attributes: the fragment escaper rebuilds
         * the API's external tag with wp_get_script_tag(), which emits
         * src before the bare defer — the old literal
         * '<script defer="defer" src' match saw only the API's original
         * spelling and would have let rebuilt duplicates through.
         *
         * Both lookaheads demand a leading \s so this matches only the
         * ATTRIBUTES defer/src — never data-defer/data-src names, nor the
         * word "defer" inside a quoted src path, which \b alone accepted
         * (a matched third-party script gets MOVED to the end of the
         * content, so a false positive is a real reorder).
         */
        preg_match_all('/<script\b(?=[^>]*\sdefer(?=[\s=>\/]))(?=[^>]*\ssrc\s*=)[^>]*>.*?<\/script>/is', $content, $scripts);
        if (empty($scripts[0])) return $content;

        /**
         * Strip every matched script, then re-append each distinct one
         * once, in first-seen order. The old code re-appended exactly
         * $scripts[0][0] and [0][1] — an undefined offset when there was
         * one match, and silent loss when there were three or more.
         */
        foreach ($scripts[0] as $script) {
            $content = str_replace($script, '', $content);
        }

        foreach (array_unique($scripts[0]) as $script) {
            $content .= $script;
        }

        return $content;
    }

    /**
     * Check whether the form is a known form
     */
    public function is_known($form, $ignore = '')
    {

        // thrive
        preg_match('/thrv_wrapper/', $form, $matches);
        if (sizeof($matches) > 0) {
            return true;
        }

        // gravity
        preg_match('/gform-body/', $form, $matches);
        if (sizeof($matches) > 0) {
            return true;
        }

        // fluent
        preg_match('/fluent-form/', $form, $matches);
        if (sizeof($matches) > 0) {
            return true;
        }

        // everest
        preg_match('/everest-form/', $form, $matches);
        if (sizeof($matches) > 0) {
            return true;
        }

        // forminator
        preg_match('/forminator-row/', $form, $matches);
        if (sizeof($matches) > 0) {
            return true;
        }

        // formidable
        preg_match('/frm_form_field/', $form, $matches);
        if (sizeof($matches) > 0) {
            return true;
        }

        // mailerlite
        preg_match('/mailerlite-form/', $form, $matches);
        if (sizeof($matches) > 0) {
            return true;
        }

        // wpforms
        preg_match('/wpforms-form/', $form, $matches);
        if (sizeof($matches) > 0) {
            return true;
        }

        // contact form 7
        preg_match('/wpcf7-form/', $form, $matches);
        if (sizeof($matches) > 0) {
            return true;
        }

        /**
         * elementor
         *
         * SpamKillElementor owns these, and it does more than wrap them: it
         * enqueues the frontend handler that adds plugin_identifier and
         * records which form was submitted. Claiming one here instead sends it
         * through the generic pipeline, which produces a form that points at
         * the proxy but that nothing on the page can complete the round trip
         * for — protected-looking, and silently unable to submit.
         *
         * Matched on the class rather than the widget wrapper because the
         * conversion API preserves it, so an already-converted form stays
         * recognisable on a later pass. No $ignore hatch: unlike Bloom, no
         * caller handles Elementor forms itself.
         */
        preg_match('/elementor-form/', $form, $matches);
        if (sizeof($matches) > 0) {
            return true;
        }

        // bloom
        preg_match('/et_bloom/', $form, $matches);
        if (sizeof($matches) > 0 && $ignore != 'bloom') {
            return true;
        }

        // admin form is a known form (should'nt be protected)
        preg_match('/adminbar-search/', $form, $matches);
        if (sizeof($matches) > 0) {
            return true;
        }

        /**
         * WordPress's native comment form, and so WooCommerce product
         * reviews. SpamKillWPCommentProtect owns it — see the marker's own
         * documentation for why a builder puts one in front of this detector
         * and what claiming it cost. No $ignore hatch: no caller handles
         * comment forms itself.
         */
        if (SpamKill::is_native_comment_form($form)) {
            return true;
        }

        return false;
    }

    /**
     * Adds the meta box container.
     */
    public function add_meta_box($post_type)
    {
        // Limit meta box to certain post types.
        $post_types = array('post', 'page');

        if (in_array($post_type, $post_types)) {
            add_meta_box(
                'spamkill_meta_box',
                __('SpamKill', 'spamkill'),
                array($this, 'render_spamkill_meta_box_content'),
                $post_type,
                'side',
                'high'
            );
        }
    }

    /**
     * Save the meta when the post is saved.
     *
     * @param int $post_id The ID of the post being saved.
     */
    public function save($post_id)
    {

        /*
		 * We need to verify this came from the our screen and with proper authorization,
		 * because save_post can be triggered at other times.
		 */

        // Check if our nonce is set.
        if (!isset($_POST['spamclean_inner_custom_box_nonce'])) {
            return $post_id;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- this IS the nonce, read so it can be verified on the very next line.
        $nonce = sanitize_text_field(wp_unslash($_POST['spamclean_inner_custom_box_nonce']));

        // Verify that the nonce is valid.
        if (!wp_verify_nonce($nonce, 'spamclean_inner_custom_box')) {
            return $post_id;
        }

        /*
		 * If this is an autosave, our form has not been submitted,
		 * so we don't want to do anything.
		 */
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return $post_id;
        }

        // Check the user's permissions.
        $post_type = isset($_POST['post_type']) ? sanitize_key(wp_unslash($_POST['post_type'])) : '';
        if ('page' === $post_type) {
            if (!current_user_can('edit_page', $post_id)) {
                return $post_id;
            }
        } else {
            if (!current_user_can('edit_post', $post_id)) {
                return $post_id;
            }
        }

        /* OK, it's safe for us to save the data now. */

        // Sanitize the user input.
        $mydata = isset($_POST['spamclean_protect_any_form']) ? "yes" : "no";

        // Update the meta field.
        update_post_meta($post_id, '_spamclean_any_form_key', $mydata);
    }


    /**
     * Render Meta Box content.
     *
     * @param WP_Post $post The post object.
     */
    public function render_spamkill_meta_box_content($post)
    {

        // Add an nonce field so we can check for it later.
        wp_nonce_field('spamclean_inner_custom_box', 'spamclean_inner_custom_box_nonce');

        // Use get_post_meta to retrieve an existing value from the database.
        $value = get_post_meta($post->ID, '_spamclean_any_form_key', true);

        // decide page or post edit screen
        global $pagenow;
        if (($pagenow == 'post.php') || (get_post_type() == 'post')) {
            $description = 'Protect all forms on this post';
        } else {
            $description = 'Protect all forms on this page';
        }

        // Display the form, using the current value.
?>
        <input id="spamclean_protect_any_form" style="margin-top: 2px;" name="spamclean_protect_any_form" type="checkbox" value="<?php echo esc_attr($value); ?>" <?php checked($value, "yes"); ?>>
        <label class="components-checkbox-control__label" for="inspector-checkbox-control-1"><?php echo esc_html($description); ?></label>
<?php
    }
}
