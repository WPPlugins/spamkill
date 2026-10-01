<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * Replace variable security fields with generic/stub segment
 * before sending the form to the api
 * 
 * and, replace them back after the api response. 
 */
class SpamKillFieldReplace
{
    /**
     * Replaced segments in the form.
     */
    public $replaced_segments = [];

    public $variable_count = [];
    public $pattern, $current_form, $current_shortcode;

    /**
     * security fields of various plugins
     */
    private $check_array = [
        /**
         * CF7 has no nonce, but it does carry its identity in hidden fields,
         * and those must keep their original names: the conversion API
         * renames every field it is shown, and CF7's own JS looks the form up
         * by name — `parseInt(_wpcf7)` for the form id, `_wpcf7_unit_tag` for
         * the response element. Renamed, the id read back as NaN and the
         * script fetched /contact-forms/NaN/feedback/schema, 404ing the SWV
         * validation rules on every protected render.
         *
         * unit_tag and container_post also vary per page/occurrence, so
         * stubbing them keeps the cache key stable across embeds of the same
         * form.
         */
        'contact_form_7' => [
            '_wpcf7',
            '_wpcf7_version',
            '_wpcf7_locale',
            '_wpcf7_unit_tag',
            '_wpcf7_container_post',
            '_wpcf7_posted_data_hash',
        ],
        'wpforms' => ['wpforms[nonce]', 'page_url'],
        'mailerlite_form' => ['ml_nonce'],
        'sibwp_form' => ['sib_security'],
        'fluentform' => ['_fluentform_#formid_fluentformnonce'],
        'everest_form' => ['_wpnonce#formid'],
        'gravityform' => ['state_#formid'],
        'forminator_form' => ['forminator_nonce'],
        'formidable' => ['frm_submit_entry_#formid', '_wp_http_referer'],
        'elementor' => [],
        'divi' => ['_wpnonce-et-pb-contact-form-submitted-#formid'],
        'ays_survey' => ['survey_additional_wp_data'],
        /**
         * comment_post_ID and comment_parent vary per post / per
         * ?replytocom target, and the consent checkbox gains
         * checked="checked" only for a returning commenter. All three are
         * carried around the API whole so every render of the native
         * comment/review form stubs to the same markup — one cache row and
         * one conversion instead of a row per post × reply-target ×
         * commenter-cookie — while each visitor still gets their own
         * segments restored. The proxy forwards fields the API never saw
         * verbatim on replay (comment_post_ID has always ridden this path,
         * and the live API leaves comment_parent and the consent checkbox
         * unrenamed anyway — verified 2026-08-31).
         */
        'wp_comment_form' => ['comment_post_ID', 'comment_parent', 'wp-comment-cookies-consent'],
    ];

    /**
     * Replace the secret/variable fields with,
     * 
     * ####n####
     * where n = 1, 2, 3, etc.
     */
    public function original_to_stubs($data, $form)
    {
        $this->current_form = $form;
        $this->current_shortcode = $data['fname'];
        $this->variable_count[$this->current_shortcode] = 0;
        $this->replaced_segments[$this->current_shortcode] = [];

        /**
         * The type of the shortcode 
         */
        $parts = preg_split('/\s+/', $this->current_shortcode);
        $type = str_replace('-', '_', $parts[0]);

        // everest - security field with id
        if ($type === 'everest_form') {
            preg_match('/data-formid=\"(.*?)\"/', $form, $matches);
            if (is_array($matches) && sizeof($matches) > 1) {
                $this->check_array['everest_form'] = ['_wpnonce' . $matches[1]];
            }
        }

        // formidable - security field with id
        if ($type === 'formidable') {
            preg_match('/\sid=\"frm_form_([\d]*?)_container\"/', $form, $matches);
            if (is_array($matches) && sizeof($matches) > 1) {
                array_push($this->check_array['formidable'], 'frm_submit_entry_' . $matches[1]);
            }
        }

        // gravity - security field with id
        if ($type === 'gravityform') {
            preg_match('/data-formid=\'(.*?)\'/', $form, $matches);
            if (is_array($matches) && sizeof($matches) > 1) {
                $this->check_array['gravityform'] = ['state_' . $matches[1]];
            }
        }

        // fluent - security field with id
        if ($type === 'fluentform') {
            preg_match('/data-form_id="(.*?)"/', $form, $matches);
            if (is_array($matches) && sizeof($matches) > 1) {
                $this->check_array['fluentform'] = ['_fluentform_' . $matches[1] . '_fluentformnonce'];
            }
        }

        // divi nonce matching
        if ($type === 'divi') {
            preg_match('/"_wpnonce-et-pb-contact-form-submitted-(.*?)"/', $form, $matches);
            if (is_array($matches) && sizeof($matches) > 1) {
                $this->check_array['divi'] = ['_wpnonce-et-pb-contact-form-submitted-' . $matches[1]];
            }
        }

        if ($type === 'elementor') {
            $this->pattern = '/<div[^<]*?<input.*?display.{1,5}none.*?<\/div>/s';
            $this->original_to_stub();
        }

        /**
         * If the shortcode is not in the list return the original data_shortcode.
         */
        if (!isset($this->check_array[$type])) return $this->current_form;

        $check_array = $this->check_array[$type];
        foreach ($check_array as $attr_value) {
            $attr_value = str_replace("[", "\[", $attr_value);
            $attr_value = str_replace("]", "\]", $attr_value);
            $this->pattern = '/(<[^>]*name=["|\']' . $attr_value . '["|\'].*?>)/s';
            $this->original_to_stub();
        }

        if ($type === 'ays_survey') {
            $this->pattern = '/<script.*?script>/is';
            $this->original_to_stub();
            $this->pattern = '/<style.*?style>/';
            $this->original_to_stub();
            // preg_match('/data-id="(.*?)"/', $form, $matches);
            // if (is_array($matches) && sizeof($matches) > 1) {
            //     $this->pattern = "/$matches[1]/";
            //     $this->original_to_stub();
            // }
        }

        if ($type === 'everest_form') {
            // /s: the honeypot container spans lines in Everest's real
            // render; without it a multi-line honeypot went to the API
            // unstubbed instead of being carried around it.
            $this->pattern = '/<div class=\"evf-honeypot-container.*?<\/div>/s';
            $this->original_to_stub();
        }

        if ($type === 'wp_comment_form') {
            /**
             * Core appends style="display:none;" to the cancel link only
             * when NOT replying (?replytocom absent) — swallow the optional
             * suffix into the same stub so both render states hash
             * identically.
             */
            $this->pattern = '/id="cancel-comment-reply-link" href=".*?"( style="display:none;")?/';
            $this->original_to_stub();

            /**
             * Core pre-fills author/email/url from the visitor's own
             * comment_author_* cookies (wp_get_current_commenter()), so the
             * value attributes are per-visitor content. Left in place,
             * every returning commenter minted their own cache row AND
             * burned a fresh conversion API call (md5 of this stubbed form
             * is the cache key), with their name/email/site sent to the API
             * and baked into the stored row. Stub ONLY the value content:
             * the fields themselves must stay visible to the API so they
             * are renamed like any user-facing field (femailfieldname
             * points at 'email'). The live API keeps value="####n####" on
             * the renamed field (verified 2026-08-31), so the restore
             * re-fills each commenter's own values into the served form —
             * an empty value stubs and restores the same way, which is what
             * makes a first-time visitor and a returning commenter hash to
             * the same cache row.
             */
            foreach (array('author', 'email', 'url') as $commenter_field) {
                $this->pattern = '/<input\b[^>]*(?<![-\w])name=(["\'])' . $commenter_field . '\1[^>]*(?<![-\w])value=(["\'])\K[^"\']*(?=\2)/';
                $this->original_to_stub();
            }
        }

        if ($type === 'gravityform') {
            $this->pattern = '/<div[^<]*?gfield--type-honeypot.*?label.*?div.*?div.*?div.*?div.*?<\/div>/s';
            $this->original_to_stub();
        }

        if ($type === 'formidable') {
            $this->pattern = '/<div[^<]*?class="frm_verify".*?label.*?input.*?<\/div>/s';
            $this->original_to_stub();
        }

        if ($type === 'mailerlite_form') {
            $this->pattern = '/data-temp-id="[a-zA-Z0-9]{5,}"/';
            $this->original_to_stub();

            $this->pattern = '/data-temp-id=[a-zA-Z0-9]{5,}/'; // don't merge with the above
            $this->original_to_stub();
        }

        if ($type === 'forminator_form') {
            $this->pattern = '/data-uid="(.*)"/';
            $this->original_to_stub();
            $this->forminator_special_case();
        }

        if ($type === 'wpforms') {
            $this->pattern = '/data-token=["|\'].*?["|\']/';
            $this->original_to_stub();
            $this->pattern = '/data-token-time=["|\'].*?["|\']/';
            $this->original_to_stub();
        }

        // clear transient id url parameter
        preg_match('/\?spamkill_[a-zA-Z0-9=]*?(["|\'])/s', $this->current_form, $matches);
        if (sizeof($matches) === 2) {
            $replacement = $matches[1] . ' ';
            $this->current_form = preg_replace('/\?spamkill_[a-zA-Z0-9=]*?["|\']/s', $replacement, $this->current_form);
        }

        return $this->current_form;
    }

    /**
     * Generic Function - variable content to stub
     */
    public function original_to_stub()
    {
        /**
         * Extract the variable content.
         *
         * Every occurrence gets its OWN stub. Storing only the first match
         * while replacing all of them (preg_replace has no limit by default)
         * made stubs_to_original restore every occurrence as a copy of the
         * first — so a form with two different <script> blocks or two
         * different nonces came back corrupted.
         */
        $shortcode = $this->current_shortcode;

        $replaced = preg_replace_callback(
            $this->pattern,
            function ($match) use ($shortcode) {
                $index = $this->variable_count[$shortcode];
                $this->replaced_segments[$shortcode][$index] = $match[0];
                $this->variable_count[$shortcode]++;

                return '####' . $index . '####';
            },
            $this->current_form
        );

        // preg_replace_callback returns null only on PCRE error — keep the
        // form untouched rather than blanking it.
        if ($replaced !== null) {
            $this->current_form = $replaced;
        }
    }

    /**
     * Replace the dummy segements with original content.
     */
    public function stubs_to_original($data, $data_output)
    {
        if (empty($this->replaced_segments[$this->current_shortcode])) return $data_output;

        foreach ($this->replaced_segments[$this->current_shortcode] as $index => $original_field) {
            /**
             * Replace the ####n#### tags with the original content. Use
             * str_replace, not preg_replace: the original markup can contain
             * $n / \n sequences that preg_replace would treat as
             * backreferences and mangle.
             */
            $data_output = str_replace('####' . $index . '####', $original_field, $data_output);
        }

        return $data_output;
    }

    function forminator_special_case()
    {
        $pattern = '/forminator-field-(\w+)-(\d)_(\w+)[\'"]/';
        preg_match($pattern, $this->current_form, $matches);
        if (empty($matches) || sizeof($matches) < 4) return;

        $random_number = $matches[3];

        $index = $this->variable_count[$this->current_shortcode];
        $this->replaced_segments[$this->current_shortcode][$index] = $random_number;

        /**
         * Build the stub from the per-shortcode counter, not the whole
         * $variable_count array — concatenating the array yielded the
         * literal "####Array####", which stubs_to_original could never
         * match, so protected Forminator forms shipped with corrupt markup.
         */
        $replacement = '####' . $index . '####';
        $this->current_form = preg_replace('/' . preg_quote($random_number, '/') . '/', $replacement, $this->current_form);
        $this->variable_count[$this->current_shortcode]++;
    }
}
