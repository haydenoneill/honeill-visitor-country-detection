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

require_once __DIR__ . '/includes/uninstall.php'; // the log, the usage statistics and each site of a network

/**
 * Deletes the downloaded database from the current site's uploads: only folders whose names this plugin itself creates.
 *
 * @param string[] $folders
 */
function honeill_vcd_uninstall_folders(array $folders) {
    $uploads = wp_upload_dir(null, false);
    foreach ($folders as $name) {
        if ($name !== 'honeill-visitor-country-detection' && !preg_match('/^honeill-visitor-country-detection-[a-z0-9]{20}$/', $name)) {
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
}

// Names from before 1.10.0 (honeill_visitor_country_detection_…) are removed too, in case the plugin is deleted before its one-time upgrade has run on a site.
$honeill_vcd_prefixes = array('honeill_vcd', 'honeill_visitor_country_detection');

honeill_vcd_uninstall($honeill_vcd_prefixes, static function () use ($honeill_vcd_prefixes) {
    honeill_vcd_uninstall_folders(array('honeill-visitor-country-detection', (string) get_option('honeill_vcd_folder', ''), (string) get_option('honeill_visitor_country_detection_folder', '')));
    foreach ($honeill_vcd_prefixes as $prefix) {
        foreach (array('version', 'license_key', 'account_id', 'folder', 'file', 'build_epoch', 'last_updated', 'last_error', 'edition', 'no_page_cache', 'network', 'lookups', 'cloudflare_day', 'old_names_day') as $option) {
            delete_option($prefix . '_' . $option);
        }
        foreach (array('refresh', 'licence_check', 'switch') as $hook) {
            wp_unschedule_hook($prefix . '_' . $hook);
        }
        delete_transient($prefix . '_switch_tried');
        delete_transient($prefix . '_reader_failed');
    }
});

// What a network shares: one licence, and one database under the main site's uploads.
if (is_multisite()) {
    switch_to_blog(get_main_site_id());
    foreach ($honeill_vcd_prefixes as $honeill_vcd_prefix) {
        honeill_vcd_uninstall_folders(array((string) get_site_option($honeill_vcd_prefix . '_folder', '')));
        foreach (array('license_key', 'account_id', 'folder', 'file', 'build_epoch', 'last_updated', 'last_error', 'edition') as $honeill_vcd_option) {
            delete_site_option($honeill_vcd_prefix . '_' . $honeill_vcd_option);
        }
    }
    restore_current_blog();
}
