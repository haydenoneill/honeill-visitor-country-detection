<?php
/**
 * When things run: the weekly download, the daily licence check, switching edition for an add-on, sharing
 * one database across a network, and activation and deactivation.
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('honeill_vcd_refresh', 'honeill_vcd_update_database');

function honeill_vcd_maybe_schedule() {
    if (honeill_vcd_network_wide() && !is_main_site()) {
        return; // the main site's schedule keeps the network's shared database up to date
    }
    if (honeill_vcd_license_key() !== '' && !wp_next_scheduled('honeill_vcd_refresh')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'weekly', 'honeill_vcd_refresh');
    }
    // The licence check runs daily for as long as a database could be on disk.
    if (!wp_next_scheduled('honeill_vcd_licence_check')) {
        wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'honeill_vcd_licence_check');
    }
}

/** Runs $task on the site that keeps the database up to date: the main site when the network shares one, otherwise this one. */
function honeill_vcd_on_keeper(callable $task) {
    $away = honeill_vcd_network_wide() && !is_main_site();
    if ($away) {
        switch_to_blog(get_main_site_id());
    }
    $task();
    if ($away) {
        restore_current_blog();
    }
}

function honeill_vcd_unschedule() {
    wp_clear_scheduled_hook('honeill_vcd_refresh');
    wp_clear_scheduled_hook('honeill_vcd_licence_check');
    wp_clear_scheduled_hook('honeill_vcd_switch');
}

/**
 * When the installed database isn't the edition asked for (an add-on was switched on or off), or a
 * key is set but no database is installed (for example after it was deleted under the 30-day rule),
 * fetch the right one in the background straight away. The installed database keeps working until
 * then, and if the download fails the next try is an hour later at the soonest. Runs on admin
 * page loads and the daily licence check; add-ons call it from their activation and deactivation
 * hooks. On a network the main site does this for every site.
 */
function honeill_vcd_check_edition() {
    $network = honeill_vcd_network_wide();
    if ($network && !is_main_site()) {
        return;
    }
    $wanted = honeill_vcd_edition();
    if ($network && honeill_vcd_get('edition') !== $wanted) {
        honeill_vcd_set('edition', $wanted);
    }
    if (honeill_vcd_license_key() === '' || wp_next_scheduled('honeill_vcd_switch') || get_transient('honeill_vcd_switch_tried')) {
        return;
    }
    $installed = honeill_vcd_installed_edition();
    $missing = !is_readable(honeill_vcd_db_path());
    if (!$missing && ($installed === '' || $installed === $wanted)) {
        return;
    }
    set_transient('honeill_vcd_switch_tried', 1, HOUR_IN_SECONDS);
    wp_schedule_single_event(time(), 'honeill_vcd_switch');
    if ($missing) {
        Honeill_VCD_Logger::info('download_scheduled', __('A licence key is set but no database is installed, so a download was scheduled.', 'honeill-visitor-country-detection'), array('edition' => $wanted));
    } else {
        Honeill_VCD_Logger::info('edition_switch_scheduled', __('A different database edition was requested, so a download was scheduled.', 'honeill-visitor-country-detection'), array('from' => $installed, 'to' => $wanted));
    }
}

/**
 * Once the plugin is network-activated: the main site's own licence and database become the
 * network's (unless the network already has them), and every site's own copy, schedule and
 * licence key from before are removed, because MaxMind's licence allows no spare copies. Runs on
 * each site's next admin page load or daily check, once.
 */
function honeill_vcd_network_cleanup() {
    if (!honeill_vcd_network_wide() || get_option('honeill_vcd_network') === '1') {
        return;
    }

    $own = array();
    foreach (honeill_vcd_shared_options() as $name) {
        $value = get_option('honeill_vcd_' . $name, null);
        if ($value !== null) {
            $own[$name] = $value;
        }
    }

    if (is_main_site() && !empty($own['folder']) && honeill_vcd_get('folder') === '') {
        foreach ($own as $name => $value) {
            honeill_vcd_set($name, $value);
        }
    }

    $folder = isset($own['folder']) ? (string) $own['folder'] : '';
    if (preg_match('/^honeill-visitor-country-detection-[a-z0-9]{20}$/', $folder) && !(is_main_site() && $folder === honeill_vcd_get('folder'))) {
        $uploads = wp_upload_dir(null, false);
        $dir = trailingslashit($uploads['basedir']) . $folder;
        honeill_vcd_delete_files($dir);
        // Its name is forgotten below, so nothing would find the folder later.
        foreach (array('/.htaccess', '/index.html') as $file) {
            if (is_file($dir . $file)) {
                wp_delete_file($dir . $file);
            }
        }
        @rmdir($dir); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions -- goes only when it is empty; failure is harmless
    }
    foreach (array_keys($own) as $name) {
        delete_option('honeill_vcd_' . $name);
    }
    if (!is_main_site()) {
        honeill_vcd_unschedule();
    }
    update_option('honeill_vcd_network', '1', true);
    if ($own) {
        Honeill_VCD_Logger::info('network_shared', __('The plugin is network-activated, so this site now uses the network\'s shared licence and database.', 'honeill-visitor-country-detection'));
    }
}
add_action('admin_init', 'honeill_vcd_network_cleanup', 5);
add_action('honeill_vcd_licence_check', 'honeill_vcd_network_cleanup', 5);
add_action('honeill_vcd_switch', 'honeill_vcd_update_database');
add_action('admin_init', 'honeill_vcd_check_edition');
add_action('honeill_vcd_licence_check', 'honeill_vcd_check_edition');

// Keep the schedule alive whenever a key is present (e.g. set via constant).
add_action('admin_init', 'honeill_vcd_maybe_schedule');

// Gives the storage folder and file their random names: one get_option() once done, and it retries a move that failed.
add_action('admin_init', 'honeill_vcd_migrate_dir');

register_activation_hook(HONEILL_VCD_FILE, 'honeill_vcd_activate');
function honeill_vcd_activate($network_wide = false) {
    Honeill_VCD_Logger::maybe_install();
    if ($network_wide) {
        return; // the network's first admin page load sets up the shared database (see network_cleanup() and check_edition())
    }
    delete_option('honeill_vcd_network'); // activated on this site alone: it keeps its own licence and database
    honeill_vcd_migrate_dir();
    $dir = honeill_vcd_dir();
    wp_mkdir_p($dir);
    honeill_vcd_protect_dir($dir);
    honeill_vcd_maybe_schedule();
    // Fetch the database straight away (in the background) when a key is set but no database is on disk.
    if (honeill_vcd_license_key() !== '' && !is_readable(honeill_vcd_db_path()) && !wp_next_scheduled('honeill_vcd_switch')) {
        wp_schedule_single_event(time(), 'honeill_vcd_switch');
    }
}

register_deactivation_hook(HONEILL_VCD_FILE, 'honeill_vcd_deactivate');
/**
 * While the plugin is off nothing can keep the database within MaxMind's 30 days, so it goes;
 * reactivating downloads it again. Network deactivation deletes the network's shared copy.
 */
function honeill_vcd_deactivate() {
    honeill_vcd_unschedule();
    honeill_vcd_delete_database();
    delete_option('honeill_vcd_network');
}
