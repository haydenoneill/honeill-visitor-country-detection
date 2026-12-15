<?php
/**
 * Names from before 1.10.0, kept working so themes and add-ons written for them don't break.
 * Each one hands straight over to its honeill_vcd_ replacement. They are removed in a later major
 * release, once every known site has moved to the new names.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('HONEILL_VISITOR_COUNTRY_DETECTION_VERSION', HONEILL_VCD_VERSION);

// Filters the plugin answers: asked under either name, the answer is the same.
add_filter('honeill_visitor_country_detection_country_code', 'honeill_vcd_detect_country');
add_filter('honeill_visitor_country_detection_continent_code', 'honeill_vcd_detect_continent');
add_filter('honeill_visitor_country_detection_in_eu', 'honeill_vcd_detect_in_eu');

// Filters the plugin asks: callbacks still attached to an old name are run, with WordPress's deprecation notice for developers.
foreach (array('trusted_proxies', 'client_ip', 'edition', 'prevent_page_cache', 'settings_tabs', 'log_days', 'log_max_rows', 'telemetry_metrics') as $honeill_vcd_name) {
    add_filter('honeill_vcd_' . $honeill_vcd_name, static function ($value) use ($honeill_vcd_name) {
        return apply_filters_deprecated('honeill_visitor_country_detection_' . $honeill_vcd_name, array($value), '1.10.0', 'honeill_vcd_' . $honeill_vcd_name);
    });
}
unset($honeill_vcd_name);

/** Runs an action under the name it had before 1.10.0, for callbacks still attached to it. */
function honeill_vcd_do_old_action($name) {
    do_action_deprecated('honeill_visitor_country_detection_' . $name, array(), '1.10.0', 'honeill_vcd_' . $name);
}

/**
 * Notes that something on the site used one of these names today, so the old names are only removed
 * once nobody relies on them. The date only — never which name, what used it or how often — and only
 * when the site agreed to share this feature count. Both options it reads load with the others, so a
 * site that shares nothing pays no database query. Nothing here touches how the old names are answered.
 */
function honeill_vcd_note_old_name() {
    $today = gmdate('Ymd');
    if (get_option('honeill_vcd_old_names_day', '') !== $today && Honeill_VCD_Telemetry::shares_list(2)) {
        update_option('honeill_vcd_old_names_day', $today, true);
    }
}

// The old functions, and the old hooks callbacks are still attached to: WordPress announces each use.
foreach (array('deprecated_function_run', 'deprecated_hook_run') as $honeill_vcd_name) {
    add_action($honeill_vcd_name, static function ($name) {
        if (strpos((string) $name, 'honeill_visitor_country_detection_') === 0) {
            honeill_vcd_note_old_name();
        }
    });
}
unset($honeill_vcd_name);

// The three old filters the plugin answers are left exactly as they are: WordPress (6.1 and later) keeps
// its own tally of the filters a request applied, read here once the page is done.
add_action('shutdown', static function () {
    if (!function_exists('did_filter')) {
        return;
    }
    foreach (array('country_code', 'continent_code', 'in_eu') as $name) {
        if (did_filter('honeill_visitor_country_detection_' . $name)) {
            honeill_vcd_note_old_name();
            return;
        }
    }
});

// The feature count itself: yes or no for the last 30 days. An old wp-config constant counts too.
add_filter('honeill_vcd_telemetry_metrics', static function ($metrics) {
    if (!Honeill_VCD_Telemetry::shares_list(2)) {
        return $metrics;
    }
    $lately = (string) get_option('honeill_vcd_old_names_day', '') > gmdate('Ymd', time() - 30 * DAY_IN_SECONDS);
    $in_config = defined('HONEILL_VISITOR_COUNTRY_DETECTION_LICENSE_KEY') || defined('HONEILL_VISITOR_COUNTRY_DETECTION_ACCOUNT_ID');
    return array_merge((array) $metrics, array('old_names' => $lately || $in_config));
});

function honeill_visitor_country_detection_lookup($ip) {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_lookup()');
    return honeill_vcd_lookup($ip);
}

function honeill_visitor_country_detection_visitor() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_visitor()');
    return honeill_vcd_visitor();
}

function honeill_visitor_country_detection_client_ip() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_client_ip()');
    return honeill_vcd_client_ip();
}

function honeill_visitor_country_detection_resolve() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_resolve()');
    return honeill_vcd_resolve();
}

function honeill_visitor_country_detection_reader() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_reader()');
    return honeill_vcd_reader();
}

function honeill_visitor_country_detection_edition() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_edition()');
    return honeill_vcd_edition();
}

function honeill_visitor_country_detection_installed_edition() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_installed_edition()');
    return honeill_vcd_installed_edition();
}

function honeill_visitor_country_detection_check_edition() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_check_edition()');
    honeill_vcd_check_edition();
}

function honeill_visitor_country_detection_update_database() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_update_database()');
    return honeill_vcd_update_database();
}

function honeill_visitor_country_detection_db_age_days() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_db_age_days()');
    return honeill_vcd_db_age_days();
}

function honeill_visitor_country_detection_db_path() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_db_path()');
    return honeill_vcd_db_path();
}

function honeill_visitor_country_detection_license_key() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_license_key()');
    return honeill_vcd_license_key();
}

function honeill_visitor_country_detection_account_id() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_account_id()');
    return honeill_vcd_account_id();
}

function honeill_visitor_country_detection_eu_countries() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_eu_countries()');
    return honeill_vcd_eu_countries();
}

function honeill_visitor_country_detection_settings_tabs() {
    _deprecated_function(__FUNCTION__, '1.10.0', 'honeill_vcd_settings_tabs()');
    return honeill_vcd_settings_tabs();
}
