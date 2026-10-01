<?php

if (!defined('ABSPATH')) exit;

$spamkill_supported_plugins = [
    'comment_form' => [
        'name' => 'Comment Form',
        'description' => 'Use SpamKill to protect comments/WooCommerce reviews section on all pages/posts/WooCommerce products (experimental)
                (tested up to WordPress version 7.0)',
    ],
    'thrive_form' => [
        'name' => 'Thrive Leads',
        'description' => 'template',
        'experimental' => true,
        'test_status' => '(tested up to version 10.9.3.2)',
    ],
    'gravity_form' => [
        'name' => 'Gravity Forms',
        'description' => 'template',
        'experimental' => true,
        'test_status' => '(tested up to version 2.8.18)',
    ],
    'fluent_form' => [
        'name' => 'Fluent Forms',
        'description' => 'template',
        'test_status' => '(tested up to version 6.2.11)',
    ],
    'everest_form' => [
        'name' => 'Everest Forms',
        'description' => 'template',
        'test_status' => '(tested up to version 3.5.3)',
    ],
    'forminator_form' => [
        'name' => 'Forminator Forms',
        'description' => 'template',
        'test_status' => '(tested up to version 1.56.2)',
    ],
    'formidable_form' => [
        'name' => 'Formidable Forms',
        'description' => 'template',
        'test_status' => '(tested up to version 6.33.1)',
    ],
    'mailerlite_form' => [
        'name' => 'Mailerlite Forms',
        'description' => 'template',
        'test_status' => '(tested up to version 1.7.26)',
    ],
    'wpforms_form' => [
        'name' => 'Wp Forms',
        'description' => 'template',
        'test_status' => '(tested up to version 2.0.0.2)',
    ],
    'cf7_form' => [
        'name' => 'Contact Forms 7',
        'description' => 'template',
        'test_status' => '(tested up to version 6.1.6)',
    ],
    'elementor_form' => [
        'name' => 'Elementor Forms',
        'description' => 'template',
        'experimental' => true,
        'test_status' => '(tested up to version 4.2.2)',
    ],
    'divi_form' => [
        'name' => 'Divi Forms',
        'description' => 'template',
        'experimental' => true,
        'test_status' => '(tested up to version 5.9.0)',
    ],
    'bloom_form' => [
        'name' => 'Bloom Forms',
        'description' => 'template',
        'test_status' => '(tested up to version 1.3.12)',
    ],
    'bricks_form' => [
        'name' => 'Bricks Forms',
        'description' => 'template',
        'experimental' => true,
        'test_status' => '(tested up to version 2.3.10)',
    ]
];

return $spamkill_supported_plugins;
