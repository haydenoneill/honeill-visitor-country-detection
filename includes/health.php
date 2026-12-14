<?php
/**
 * Site Health: warns when the database is missing, out of date or can't be read.
 */

if (!defined('ABSPATH')) {
    exit;
}

add_filter('site_status_tests', 'honeill_vcd_site_health_tests');
function honeill_vcd_site_health_tests($tests) {
    $tests['direct']['honeill_vcd'] = array(
        'label' => __('Visitor country database', 'honeill-visitor-country-detection'),
        'test' => 'honeill_vcd_site_health',
    );
    return $tests;
}

/**
 * The state of the country database for Site Health.
 *
 * @return array<string,mixed>
 */
function honeill_vcd_site_health() {
    $age = honeill_vcd_db_age_days();
    $link = '<p><a href="' . esc_url(honeill_vcd_settings_url()) . '">' . esc_html__('Open the country detection settings', 'honeill-visitor-country-detection') . '</a></p>';
    $result = array(
        'label' => __('The visitor country database is installed and up to date', 'honeill-visitor-country-detection'),
        'status' => 'good',
        'badge' => array('label' => __('Visitor country', 'honeill-visitor-country-detection'), 'color' => 'blue'),
        'description' => '<p>' . esc_html__('Honeill Visitor Country Detection can look visitors\' countries up, and the GeoLite2 database is being refreshed every week.', 'honeill-visitor-country-detection') . '</p>',
        'actions' => $link,
        'test' => 'honeill_vcd',
    );

    if (!function_exists('gzopen') || !class_exists('MaxMind\\Db\\Reader')) {
        $result['status'] = 'critical';
        $result['label'] = __('Visitor country detection can\'t download its database', 'honeill-visitor-country-detection');
        $result['description'] = '<p>' . esc_html(!function_exists('gzopen') ? __('The PHP zlib extension is missing. Ask your host to enable it.', 'honeill-visitor-country-detection') : __('The bundled MaxMind reader library is missing. Reinstall the plugin.', 'honeill-visitor-country-detection')) . '</p>';
    } elseif ($age === null) {
        $result['status'] = 'recommended';
        $result['label'] = __('The visitor country database hasn\'t been downloaded', 'honeill-visitor-country-detection');
        $result['description'] = '<p>' . esc_html__('Without it, visitors\' countries can only be detected behind Cloudflare. Add your MaxMind account ID and licence key in the settings.', 'honeill-visitor-country-detection') . '</p>';
    } elseif ($age > HONEILL_VCD_WARN_AGE_DAYS) {
        $result['status'] = 'critical';
        /* translators: %d: number of days. */
        $result['label'] = sprintf(__('The visitor country database hasn\'t been updated for %d days', 'honeill-visitor-country-detection'), $age);
        /* translators: %d: number of days. */
        $result['description'] = '<p>' . esc_html(sprintf(__('MaxMind\'s licence doesn\'t allow an outdated database to be used for more than %d days after a newer one is released, so the plugin will delete it then. Check the last error in the settings, then update the database.', 'honeill-visitor-country-detection'), HONEILL_VCD_MAX_AGE_DAYS)) . '</p>';
    } elseif (($errors = Honeill_VCD_Logger::count_since(Honeill_VCD_Logger::ERROR, time() - DAY_IN_SECONDS)) > 0) {
        $result['status'] = 'recommended';
        /* translators: %d: number of errors. */
        $result['label'] = sprintf(_n('Visitor country detection logged %d error in the last 24 hours', 'Visitor country detection logged %d errors in the last 24 hours', $errors, 'honeill-visitor-country-detection'), $errors);
        $result['description'] = '<p>' . esc_html__('Lookups are still working, but something went wrong recently. The log explains what happened and what to do.', 'honeill-visitor-country-detection') . '</p>';
        $result['actions'] = '<p><a href="' . esc_url(add_query_arg('tab', 'logs', honeill_vcd_settings_url())) . '">' . esc_html__('Open the log', 'honeill-visitor-country-detection') . '</a></p>';
    }

    return $result;
}
