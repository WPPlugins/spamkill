<?php
if ( ! defined( 'ABSPATH' ) ) {
	die( '-1' );
}

/**
 * Table Class for SpamKills
 *
 * Every query in this file is direct by necessity and safe by construction:
 *
 * - The only interpolated identifier is $table_name, which is always
 *   $wpdb->prefix concatenated with a literal ('spamkill', 'posts',
 *   'gf_form_meta', …). No caller supplies it, and table names cannot be
 *   passed as $wpdb->prepare() placeholders.
 * - Every value that does come from outside goes through $wpdb->prepare().
 * - This IS the plugin's cache layer — the table exists so a page view can
 *   skip a remote API call — so "consider caching this query" has nothing
 *   left to point at. Conversions are additionally guarded by the
 *   spamkill_db_version fast path in the constructor.
 * - The CREATE/ALTER statements are the install and migration path; a schema
 *   change is the intent, not an accident.
 *
 * The sniffs below can't see any of that, so they are switched off for the
 * file rather than repeated on forty individual lines.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
class SpamKillTable{

    /**
     * db_version
     */
    private $spamkill_db_version = '1.1.0';

    /**
     * Table Name
     */
    private static $table_name = 'spamkill';

    /**
     * Table Construction
     */
    function __construct() {
        /**
         * Fast path: once the installed schema matches this version there is
         * nothing to create or migrate, so skip the probes entirely. Before
         * this, every request — front end included — ran SHOW TABLES,
         * SHOW KEYS and an INFORMATION_SCHEMA column scan. Bump
         * $spamkill_db_version to force the migration block to run again.
         */
        if (get_option('spamkill_db_version') === $this->spamkill_db_version) {
            return;
        }

        /**
         * Let's create a table if not created.
         */
        if( ! $this->table_exists()){
            $this->create_table();
        }

        /**
         * Only stamp the version once the table genuinely exists. Stamping it
         * unconditionally meant that a failed CREATE (a DB user without DDL
         * rights, as some managed hosts revoke after provisioning) permanently
         * satisfied the fast path above — so the probe never ran again and
         * every conversion re-hit the API because nothing could be cached.
         */
        if (!$this->table_exists()) {
            return;
        }

        $this->update_table();

        update_option('spamkill_db_version', $this->spamkill_db_version);
    }

    /**
     * Update Table
     */
    function update_table()
    {
        global $wpdb;
        $table_name = $wpdb->prefix . self::$table_name;

        $result = $wpdb->get_results("SHOW KEYS FROM `" . $table_name . "` WHERE Key_name = 'PRIMARY'");
        if (sizeof($result) === 1) {
            $wpdb->query("ALTER TABLE `" . $table_name . "` drop primary key;");
            $wpdb->query("ALTER TABLE `" . $table_name . "` add primary key(shortcode, content_hash);");
        }

        /**
         * Scope the lookup to THIS database. Without TABLE_SCHEMA, a
         * same-named table in any other schema the DB user can see (prod +
         * staging, or several sites under one shared-hosting user) satisfied
         * the column check and suppressed the migration here — after which
         * the version stamp made sure it never ran again.
         */
        $columns = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s",
                $table_name
            )
        );
        $column_names = wp_list_pluck($columns, 'COLUMN_NAME');
        if (!in_array('typojs', $column_names)) {
            $wpdb->query("ALTER TABLE `" . $table_name . "` ADD COLUMN typojs VARCHAR(512) AFTER fieldmap;");
        }
        if (!in_array('version', $column_names)) {
            $wpdb->query("ALTER TABLE `" . $table_name . "` ADD COLUMN version VARCHAR(10) DEFAULT '1' AFTER typojs;");
        }
    }

    /**
     * Check Table Exists
     */
    function table_exists(){
        global $wpdb;
        $table_name = $wpdb->prefix . self::$table_name;
    
        $query = $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) );
    
        if ( $wpdb->get_var( $query ) === $table_name ) {
            return true;
        }

        return false;
    }

    /**
     * Create Table.
     * 
     * https://codex.wordpress.org/Creating_Tables_with_Plugins
     * 
     * 
     * You can also use 'register_activation_hook(__FILE__, $spamkilltable->'create_table');'
     */
    function create_table() {
        global $wpdb;

        $table_name = $wpdb->prefix . self::$table_name;
        
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            /**
             * If you increase 1170 will happen.
             */
            shortcode VARCHAR(255) NOT NULL ,
            content_hash VARCHAR(128) NOT NULL,
            output_data VARCHAR(65000) NOT NULL,
            fieldmap VARCHAR(65000) NOT NULL,
            typojs VARCHAR(512),
            version VARCHAR(10) DEFAULT '1',
            last_used DATETIME DEFAULT '1000-01-01 00:00:00' NOT NULL,
            last_updated DATETIME DEFAULT '1000-01-01 00:00:00' NOT NULL,
            PRIMARY KEY (shortcode(191)),	 
            INDEX (content_hash)
        ) $charset_collate;";

        $result = $wpdb->query( 
            $sql
        );

        add_option( 'spamkill_db_version', $this->spamkill_db_version );
    }

    /**
     * Delete the table.
     */
    static function drop_table() {
        global $wpdb;

        $table_name = $wpdb->prefix . self::$table_name;

        /**
         * IF EXISTS: uninstall calls this statically, without the
         * constructor that used to (wrongly) create a missing table one
         * statement before this dropped it — so on a subsite that never
         * had the table there is now genuinely nothing to drop.
         */
        $sql = "DROP TABLE IF EXISTS $table_name";

        $result = $wpdb->query( 
            $sql
        );

        delete_option( 'spamkill_db_version');
    }

    /**
     * Search the database and match 'shortcode' and 'content_hash'.
     *
     * IF FOUND
     * Refresh 'last_used' (at most once a day)
     * Return 'output_data'
     *
     * IF NOT_FOUND
     * Return false
     */
    function search_record($the_shortcode, $content_hash){
        global $wpdb;
        $table_name = $wpdb->prefix . self::$table_name;
        $record = $wpdb->query(
            $wpdb->prepare(
                "
                    SELECT output_data, fieldmap, typojs, version, last_used
                    FROM $table_name
                    WHERE shortcode = %s
                    AND content_hash = %s
                ",
                $the_shortcode, $content_hash
            )
        );

        /**
         * Not found,
         * return false.
         */
        if( ! $record ){
            return false;
        }

        /**
         * If record found,
         * + update last used
         * + return output data
         */
        $output_data = $wpdb->last_result[0];

        /**
         * Update Last Used — but only when the day changed. Nothing in the
         * plugin reads this column (only the test harness inspects it), and
         * stamping it unconditionally meant a DB write on every
         * protected-form page view.
         */
        $current_time = current_time( 'mysql' );
        if (substr($output_data->last_used, 0, 10) !== substr($current_time, 0, 10)) {
            $wpdb->query(
                $wpdb->prepare(
                    "
                        UPDATE $table_name
                        SET last_used=%s
                        WHERE shortcode = %s AND content_hash = %s
                    ",
                    $current_time, $the_shortcode, $content_hash
                )
            );
        }
        return $output_data;
    }

    /**
     * Add new record to the db.
     */
    function add_record($the_shortcode, $content_hash, $output_data, $fieldmap, $typojs, $version){
        global $wpdb;
        $table_name = $wpdb->prefix . self::$table_name;
        $result = $wpdb->query(
            $wpdb->prepare(  
                "
                    INSERT INTO $table_name (shortcode, content_hash, output_data, fieldmap, typojs, version, last_used, last_updated)
                    VALUES (%s, %s, %s, %s, %s, %s, %s, %s)
                    ON DUPLICATE KEY UPDATE content_hash = VALUES(content_hash),
                    output_data = VALUES(output_data),
                    fieldmap = VALUES(fieldmap),
                    typojs = VALUES(typojs),
                    version = VALUES(version),
                    last_used = VALUES(last_used),
                    last_updated = VALUES(last_updated)
                ",
                array( 
                    'shortcode' => $the_shortcode, 
                    'content_hash' => $content_hash, 
                    'output_data' => $output_data,
                    'fieldmap' => $fieldmap,
                    'typojs' => $typojs,
                    'version' => $version,
                    'last_used' => current_time( 'mysql' ), 
                    'last_updated' => current_time( 'mysql' ), 
                )

            )
        );
        return $result;
    }

    /**
     * Update a record to the db.
     */
    function update_record($the_shortcode, $content_hash, $output_data, $fieldmap, $typojs, $version){
        global $wpdb;
        $table_name = $wpdb->prefix . self::$table_name;
        $result = $wpdb->update(
            $table_name,
            array(
                'output_data' => $output_data,
                'fieldmap' => $fieldmap,
                'typojs' => $typojs,
                'version' => $version,
                'last_used' => current_time( 'mysql' ),
                'last_updated' => current_time( 'mysql' ),
            ),
            /**
             * Match on the full composite key (shortcode, content_hash).
             * Keying on shortcode alone could update a different cached
             * variant of the same form, and content_hash is part of the
             * key identity so it must not be in the SET clause.
             */
            array(
                'shortcode' => $the_shortcode,
                'content_hash' => $content_hash,
            )
        );
        return $result;
    }

    /**
     * Delete all records.
     */
    function delete_all_records(){
        global $wpdb;
        $table_name = $wpdb->prefix . self::$table_name;
        $result = $wpdb->query(
                "
                    DELETE FROM $table_name 
                "
        );
        return $result;
    }

    /**
     * Get Gravityform data by ID.
     */
    function get_gravityform_request_data($id){
        global $wpdb;
        $table_name = $wpdb->prefix . 'gf_form_meta';
        $record = $wpdb->query(
            $wpdb->prepare(  
                "
                    SELECT display_meta, confirmations 
                    FROM $table_name
                    WHERE form_id = %d 
                ",
                $id
            )
        );

        if ($record == 0) return 'No Gravityform record in DB for id ' . $id;
        return json_encode($wpdb->last_result[0]);
    }

    /**
     * Get Formidable Forms data by ID.
     */
    function get_formidable_forms_data($id){
        global $wpdb;
        $table_name = $wpdb->prefix . 'frm_fields';
        $type = 'email';
        $record = $wpdb->query(
            $wpdb->prepare(  
                "
                    SELECT id, field_key, field_options 
                    FROM $table_name
                    WHERE type = %s 
                    AND form_id = %d 
                ",
                $type, $id
            )
        );

        if ($record == 0) return 'No Formidable forms record in DB for id ' . $id;
        return json_encode($wpdb->last_result[0]);
    }

    /**
     * Get WPforms Post Content by ID.
     */
    function get_wpforms_request_data($id){
        global $wpdb;
        $table_name = $wpdb->prefix . 'posts';
        $post_type = 'wpforms';
        $record = $wpdb->query(
            $wpdb->prepare(  
                "
                    SELECT post_content 
                    FROM $table_name
                    WHERE post_type LIKE %s 
                    AND id = %d 
                ",
                $post_type, $id
            )
        );

        if ($record == 0) return 'No WPforms record in DB for id ' . $id;
        return $wpdb->last_result[0]->post_content;
    }

    /**
     * Get Mailerlite Form Content by ID.
     */
    function get_mailerlite_request_data($id)
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'mailerlite_forms';
        $record = $wpdb->query(
            $wpdb->prepare(
                "
                    SELECT data 
                    FROM $table_name
                    WHERE id = %d 
                ",
                $id
            )
        );

        if ($record == 0) return 'No Mailerlite form record in DB for id ' . $id;
        return json_encode(unserialize($wpdb->last_result[0]->data));
    }

    /**
     * Get Fluent Form data by ID.
     */
    function get_fluentform_request_data($id){
        global $wpdb;
        $table_name = $wpdb->prefix . 'fluentform_forms';
        $record = $wpdb->query(
            $wpdb->prepare(  
                "
                    SELECT form_fields 
                    FROM $table_name
                    WHERE id = %d 
                ",
                $id
            )
        );

        if ($record == 0) return 'No Fluent form record in DB for id ' . $id;
        return $wpdb->last_result[0]->form_fields;
    }

    /**
     * Get Everest Post Content by ID.
     */
    function get_everest_request_data($id){
        global $wpdb;
        $table_name = $wpdb->prefix . 'posts';
        $post_type = 'everest_form';
        $record = $wpdb->query(
            $wpdb->prepare(  
                "
                    SELECT post_content 
                    FROM $table_name
                    WHERE post_type LIKE %s 
                    AND id = %d 
                ",
                $post_type, $id
            )
        );

        if ($record == 0) return 'No Everest form record in DB for id ' . $id;
        return $wpdb->last_result[0]->post_content;
    }

    /**
     * Get Forminator Form data by ID.
     */
    function get_forminator_request_data($id){
        global $wpdb;
        $table_name = $wpdb->prefix . 'postmeta';
        $meta_key = 'forminator_form_meta';
        $record = $wpdb->query(
            $wpdb->prepare(
                "
                    SELECT meta_value
                    FROM $table_name
                    WHERE post_id = %d
                    AND meta_key = %s
                ",
                $id, $meta_key
            )
        );

        if ($record == 0) return 'No Forminator form record in DB for id ' . $id;
        return json_encode(unserialize($wpdb->last_result[0]->meta_value));
    }

    /**
     * Get Thrive Leads Form data by ID.
     */
    function get_thrive_leads_request_data($id){
        global $wpdb;
        $table_name = $wpdb->prefix . 'tve_leads_form_variations';
        $record = $wpdb->query(
            $wpdb->prepare(  
                "
                    SELECT content 
                    FROM $table_name
                    WHERE post_parent = %d 
                ",
                $id
            )
        );

        if ($record) {
            $output_data = $wpdb->last_result[0];
            return $output_data->content;
        } else {
            return 'No Thrive 2Step form record in DB for id ' . $id;
        }
    }
}
