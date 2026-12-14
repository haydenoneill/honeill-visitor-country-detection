<?php
/**
 * The public REST route that tells a visitor's browser their own country.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * REST: GET /wp-json/honeill-visitor-country-detection/v1/country
 *   ->  { "country": "GB", "continent": "EU", "in_eu": false }
 * Returns the caller's own location. Public — it only ever exposes the requester's own country.
 */
add_action('rest_api_init', 'honeill_vcd_register_rest');
function honeill_vcd_register_rest() {
    register_rest_route('honeill-visitor-country-detection/v1', '/country', array(
        'methods' => WP_REST_Server::READABLE,
        'callback' => 'honeill_vcd_rest_country',
        'permission_callback' => '__return_true',
    ));
}
function honeill_vcd_rest_country() {
    // Result varies per visitor IP — never let a CDN/page cache share it between visitors.
    $response = new WP_REST_Response(array(
        'country' => apply_filters('honeill_vcd_country_code', ''),
        'continent' => apply_filters('honeill_vcd_continent_code', ''),
        'in_eu' => (bool) apply_filters('honeill_vcd_in_eu', false),
    ));
    foreach (wp_get_nocache_headers() as $name => $value) {
        $response->header($name, $value);
    }
    return $response;
}
