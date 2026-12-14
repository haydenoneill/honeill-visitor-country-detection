<?php
/**
 * Runs when the plugin is deleted. Removes its options, its scheduled update, its log table and
 * the downloaded database — on every site of a multisite network, plus the network's shared
 * licence and database when it was network-activated.
 * (Country lookups live in the object cache, admin notices are 1-minute transients — both expire on their own.)
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

function honeill_visitor_country_detection_uninstall_site($folder = null)
{
    $network = $folder !== null; // the network's shared folder, under the main site's uploads
    $uploads = wp_upload_dir(null, false);
    $folders = $network ? array() : array('honeill-visitor-country-detection');
    if (!$network) {
        $folder = (string) get_option('honeill_visitor_country_detection_folder', '');
    }

    // Only ever touch folders whose names this plugin itself creates.
    if (preg_match('/^honeill-visitor-country-detection-[a-z0-9]{20}$/', $folder)) {
        $folders[] = $folder;
    }

    foreach ($folders as $name) {
        $dir = trailingslashit($uploads['basedir']) . $name;
        if (!is_dir($dir)) {
            continue;
        }
        $files = array_merge(
            (array) glob($dir . '/GeoLite2-*.mmdb'),
            (array) glob($dir . '/GeoLite2-*.tmp'),
            array($dir . '/.htaccess', $dir . '/index.html')
        );
        foreach ($files as $file) {
            if (is_string($file) && is_file($file)) {
                wp_delete_file($file);
            }
        }
        @rmdir($dir); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions -- folder may be non-empty/already gone; failure is harmless
    }
    if ($network) {
        return;
    }

    // If this site opted in to usage statistics, ask for its data to be erased.
    $install_id = (string) get_option('honeill_visitor_country_detection_install_id', '');
    if ($install_id !== '' && get_option('honeill_visitor_country_detection_telemetry') === 'yes') {
        wp_safe_remote_post('https://plugin-telemetry.haydenoneill.co.uk/api/v1/forget', array(
            'timeout' => 5,
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode(array('install_id' => $install_id, 'plugin' => 'honeill-visitor-country-detection')),
        ));
    }
    // An erase request that hadn't been confirmed yet is sent once more.
    $honeill_pending = get_option('honeill_visitor_country_detection_telemetry_forget', array());
    if (is_array($honeill_pending) && !empty($honeill_pending['id']) && $honeill_pending['id'] !== $install_id) {
        wp_safe_remote_post('https://plugin-telemetry.haydenoneill.co.uk/api/v1/forget', array(
            'timeout' => 5,
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode(array('install_id' => (string) $honeill_pending['id'], 'plugin' => 'honeill-visitor-country-detection')),
        ));
    }
    delete_option('honeill_visitor_country_detection_telemetry_forget');
    wp_clear_scheduled_hook('honeill_visitor_country_detection_telemetry_forget');

    foreach (array('license_key', 'account_id', 'last_updated', 'last_error', 'folder', 'file', 'version', 'telemetry', 'install_id', 'log_level', 'log_db', 'build_epoch', 'no_page_cache', 'network', 'edition') as $option) {
        delete_option('honeill_visitor_country_detection_' . $option);
    }
    delete_transient('honeill_visitor_country_detection_switch_tried');
    delete_transient('honeill_visitor_country_detection_reader_failed');

    global $wpdb;
    $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'honeill_visitor_country_detection_log'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- dropping the plugin's own table on uninstall

    wp_clear_scheduled_hook('honeill_visitor_country_detection_refresh');
    wp_clear_scheduled_hook('honeill_visitor_country_detection_telemetry_send');
    wp_clear_scheduled_hook('honeill_visitor_country_detection_licence_check');
    wp_clear_scheduled_hook('honeill_visitor_country_detection_switch');
    delete_metadata('user', 0, 'honeill_visitor_country_detection_telemetry_later', '', true);
    delete_option('honeill_visitor_country_detection_telemetry_counts');
    delete_option('honeill_visitor_country_detection_lookups');
    // The shared "don't ask" choice belongs to every Honeill plugin: only the last one removes it.
    if (count((array) glob(WP_PLUGIN_DIR . '/honeill-*', GLOB_ONLYDIR)) <= 1) {
        delete_option('honeill_plugins_telemetry_declined');
        delete_metadata('user', 0, 'honeill_plugins_telemetry_later', '', true);
    }
}

if (is_multisite()) {
    foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $honeill_visitor_country_detection_site_id) {
        switch_to_blog((int) $honeill_visitor_country_detection_site_id);
        honeill_visitor_country_detection_uninstall_site();
        restore_current_blog();
    }
    switch_to_blog(get_main_site_id());
    honeill_visitor_country_detection_uninstall_site((string) get_site_option('honeill_visitor_country_detection_folder', ''));
    restore_current_blog();
    foreach (array('license_key', 'account_id', 'folder', 'file', 'build_epoch', 'last_updated', 'last_error', 'edition') as $honeill_visitor_country_detection_option) {
        delete_site_option('honeill_visitor_country_detection_' . $honeill_visitor_country_detection_option);
    }
} else {
    honeill_visitor_country_detection_uninstall_site();
}
