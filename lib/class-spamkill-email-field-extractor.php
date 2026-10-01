<?php

// Exit if accessed directly.
if (!defined('ABSPATH')) exit;

/**
 * Get email field name, etc.
 */
class SpamKillEmailFieldExtractor
{
    /**
     * Get email field name
     */
    public function name($form)
    {
        $fieldname = $this->type_email($form); // type="email"
        if ($fieldname) return $fieldname;

        return 'email'; // default case
    }

    /**
     * Get email field name by type="email"
     * 
     *      <input type="email" class="input" 
     *          value="" name="et_pb_contact_email_0" 
     *          placeholder="email address">
     */
    private function type_email($form)
    {
        preg_match('/<input.*?type=[\'|"]?email.*?>/is', $form, $emailfield);
        if (sizeof($emailfield) > 0) {
            preg_match('/name=[\'|"]?(.*?)[\'|"]/is', $emailfield[0], $fieldname);
            $fieldname = $fieldname[1];
            return $fieldname;
        }
    }

    /**
     * No need this - Just for reference (show another approach)
     * 
     * Divi email field name extraction
     * 
     * Example field is below
     * 
     *      <input type="text" id="et_pb_contact_email_0" class="input" 
     *          value="" name="et_pb_contact_email_0" data-required_mark="required" 
     *          data-field_type="email" data-original_id="email" placeholder="email address">
     */
    private function name_divi($form)
    {
        preg_match('/<input.*?data-field_type=[\'|"]?email.*?>/is', $form, $emailfield);
        if (sizeof($emailfield) > 0) {
            preg_match('/name=[\'|"]?(.*?)[\'|"]/is', $emailfield[0], $fieldname);
            $fieldname = $fieldname[1];
            return $fieldname;
        }
    }
}
