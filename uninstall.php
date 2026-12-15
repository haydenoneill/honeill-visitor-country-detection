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

/**
 * Removes one site's data, or, given the network's folder name, only the network's shared database.
 * Names from before 1.10.0 (honeill_visitor_country_detection_…) are removed too, in case the plugin
 * is deleted before its one-time upgrade has run on a site.
 */
function honeill_vcd_uninstall_site($folder = null) {
    global $wpdb;

    $network = $folder !== null; // the network's shared folder, under the main site's uploads
    $uploads = wp_upload_dir(null, false);
    $folders = $network ? array($folder) : array('honeill-visitor-country-detection', (string) get_option('honeill_vcd_folder', ''), (string) get_option('honeill_visitor_country_detection_folder', ''));

    foreach ($folders as $name) {
        // Only ever touch folders whose names this plugin itself creates.
        if ($name !== 'honeill-visitor-country-detection' && !preg_match('/^honeill-visitor-country-detection-[a-z0-9]{20}$/', (string) $name)) {
            continue;
        }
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

    foreach (array('honeill_vcd', 'honeill_visitor_country_detection') as $prefix) {
        // If this site opted in to usage statistics, ask for its data to be erased.
        $install_id = (string) get_option($prefix . '_install_id', '');
        $pending = get_option($prefix . '_telemetry_forget', array());
        $erase = array();
        if ($install_id !== '' && get_option($prefix . '_telemetry') === 'yes') {
            $erase[] = $install_id;
        }
        // An erase request that hadn't been confirmed yet is sent once more.
        if (is_array($pending) && !empty($pending['id']) && $pending['id'] !== $install_id) {
            $erase[] = (string) $pending['id'];
        }
        foreach ($erase as $id) {
            wp_safe_remote_post('https://plugin-telemetry.haydenoneill.co.uk/api/v1/forget', array(
                'timeout' => 5,
                'headers' => array('Content-Type' => 'application/json'),
                'body' => wp_json_encode(array('install_id' => $id, 'plugin' => 'honeill-visitor-country-detection')),
            ));
        }

        foreach (array('version', 'license_key', 'account_id', 'folder', 'file', 'build_epoch', 'last_updated', 'last_error', 'edition', 'no_page_cache', 'network', 'lookups', 'cloudflare_day', 'old_names_day', 'log_db', 'log_level', 'telemetry', 'telemetry_counts', 'telemetry_counts_list', 'telemetry_counts_asked', 'telemetry_forget', 'install_id') as $option) {
            delete_option($prefix . '_' . $option);
        }
        foreach (array('refresh', 'licence_check', 'switch', 'telemetry_send', 'telemetry_forget') as $hook) {
            wp_unschedule_hook($prefix . '_' . $hook);
        }
        delete_transient($prefix . '_switch_tried');
        delete_transient($prefix . '_reader_failed');
        delete_metadata('user', 0, $prefix . '_telemetry_later', '', true);
        $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . $prefix . '_log'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- dropping the plugin's own table on uninstall
    }

    // The shared "don't ask" choice belongs to every Honeill plugin: only the last one removes it.
    if (count((array) glob(WP_PLUGIN_DIR . '/honeill-*', GLOB_ONLYDIR)) <= 1) {
        delete_option('honeill_plugins_telemetry_declined');
        delete_metadata('user', 0, 'honeill_plugins_telemetry_later', '', true);
    }
}

if (is_multisite()) {
    foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $honeill_vcd_site_id) {
        switch_to_blog((int) $honeill_vcd_site_id);
        honeill_vcd_uninstall_site();
        restore_current_blog();
    }
    switch_to_blog(get_main_site_id());
    foreach (array('honeill_vcd', 'honeill_visitor_country_detection') as $honeill_vcd_prefix) {
        honeill_vcd_uninstall_site((string) get_site_option($honeill_vcd_prefix . '_folder', ''));
        foreach (array('license_key', 'account_id', 'folder', 'file', 'build_epoch', 'last_updated', 'last_error', 'edition') as $honeill_vcd_option) {
            delete_site_option($honeill_vcd_prefix . '_' . $honeill_vcd_option);
        }
    }
    restore_current_blog();
} else {
    honeill_vcd_uninstall_site();
}
