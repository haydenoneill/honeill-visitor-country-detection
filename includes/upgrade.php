<?php
/**
 * One-time upgrades, run on the first request after the plugin's files change version.
 *
 * Version 1.10.0 gave every stored name the short honeill_vcd_ prefix: options, user meta, scheduled events and
 * tables saved under the earlier honeill_visitor_country_detection_ names are moved across once per site.
 *
 * Shared across the HONeill plugins: each copy differs only in the prefix and the names in honeill_vcd_renamed().
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Old name => new name. A table's new name comes with the option that records it as installed.
 *
 * @return array{options: array<string,string>, site_options?: array<string,string>, user_meta: array<string,string>, cron: array<string,string>, tables: array<string,array{0:string,1:string}>}
 */
function honeill_vcd_renamed() {
    return array(
        'options' => array(
            'honeill_visitor_country_detection_license_key' => 'honeill_vcd_license_key',
            'honeill_visitor_country_detection_account_id' => 'honeill_vcd_account_id',
            'honeill_visitor_country_detection_folder' => 'honeill_vcd_folder',
            'honeill_visitor_country_detection_file' => 'honeill_vcd_file',
            'honeill_visitor_country_detection_build_epoch' => 'honeill_vcd_build_epoch',
            'honeill_visitor_country_detection_last_updated' => 'honeill_vcd_last_updated',
            'honeill_visitor_country_detection_last_error' => 'honeill_vcd_last_error',
            'honeill_visitor_country_detection_edition' => 'honeill_vcd_edition',
            'honeill_visitor_country_detection_no_page_cache' => 'honeill_vcd_no_page_cache',
            'honeill_visitor_country_detection_network' => 'honeill_vcd_network',
            'honeill_visitor_country_detection_lookups' => 'honeill_vcd_lookups',
            'honeill_visitor_country_detection_log_db' => 'honeill_vcd_log_db',
            'honeill_visitor_country_detection_log_level' => 'honeill_vcd_log_level',
            'honeill_visitor_country_detection_telemetry' => 'honeill_vcd_telemetry',
            'honeill_visitor_country_detection_telemetry_counts' => 'honeill_vcd_telemetry_counts',
            'honeill_visitor_country_detection_telemetry_forget' => 'honeill_vcd_telemetry_forget',
            'honeill_visitor_country_detection_install_id' => 'honeill_vcd_install_id',
        ),
        'site_options' => array(
            'honeill_visitor_country_detection_license_key' => 'honeill_vcd_license_key',
            'honeill_visitor_country_detection_account_id' => 'honeill_vcd_account_id',
            'honeill_visitor_country_detection_folder' => 'honeill_vcd_folder',
            'honeill_visitor_country_detection_file' => 'honeill_vcd_file',
            'honeill_visitor_country_detection_build_epoch' => 'honeill_vcd_build_epoch',
            'honeill_visitor_country_detection_last_updated' => 'honeill_vcd_last_updated',
            'honeill_visitor_country_detection_last_error' => 'honeill_vcd_last_error',
            'honeill_visitor_country_detection_edition' => 'honeill_vcd_edition',
        ),
        'user_meta' => array(
            'honeill_visitor_country_detection_telemetry_later' => 'honeill_vcd_telemetry_later',
        ),
        'cron' => array(
            'honeill_visitor_country_detection_licence_check' => 'honeill_vcd_licence_check',
            'honeill_visitor_country_detection_switch' => 'honeill_vcd_switch',
            'honeill_visitor_country_detection_telemetry_send' => 'honeill_vcd_telemetry_send',
            'honeill_visitor_country_detection_telemetry_forget' => 'honeill_vcd_telemetry_forget',
        ),
        'tables' => array(
            'honeill_visitor_country_detection_log' => array('honeill_vcd_log', 'honeill_vcd_log_db'),
        ),
    );
}

function honeill_vcd_upgrade() {
    $from = get_option('honeill_vcd_version');
    if ($from === HONEILL_VCD_VERSION) {
        return;
    }
    if ($from === false) {
        honeill_vcd_move_names(honeill_vcd_renamed());
    }

    // Until 1.10.0 the weekly download ran on the plugin's own schedule name. WordPress has had "weekly" built in since 5.4.
    $refresh = wp_next_scheduled('honeill_visitor_country_detection_refresh');
    if ($refresh) {
        wp_unschedule_hook('honeill_visitor_country_detection_refresh');
        if (!wp_next_scheduled('honeill_vcd_refresh')) {
            wp_schedule_event($refresh, 'weekly', 'honeill_vcd_refresh');
        }
    }
    delete_option('honeill_visitor_country_detection_version');

    // Read on visitor requests, so both have to exist: the page-cache switch (until it was first saved, finding it
    // missing cost every visitor lookup a query) and the day a name from before 1.10.0 was last used.
    add_option('honeill_vcd_no_page_cache', '', '', true);
    add_option('honeill_vcd_old_names_day', '', '', true);

    // The file name and build date are read on every visitor lookup too, so they load with the other options. The licence key never does.
    if (function_exists('wp_set_option_autoload_values')) {
        wp_set_option_autoload_values(array(
            'honeill_vcd_license_key' => false,
            'honeill_vcd_last_updated' => false,
            'honeill_vcd_file' => true,
            'honeill_vcd_build_epoch' => true,
            'honeill_vcd_no_page_cache' => true,
        ));
    }

    // Which list of feature counts the site agreed to (includes/telemetry.php). A plugin asks before noting a
    // count on a visitor request, so it has to exist and load with the other options. A yes from before the
    // lists were numbered covers the first.
    add_option('honeill_vcd_telemetry_counts_list', get_option('honeill_vcd_telemetry_counts') === 'yes' ? 1 : 0, '', true);

    // The log level is read on every log call, so it has to exist and load with the other options.
    $level = get_option('honeill_vcd_log_level', array('level' => 2));
    delete_option('honeill_vcd_log_level');
    add_option('honeill_vcd_log_level', $level, '', true);

    update_option('honeill_vcd_version', HONEILL_VCD_VERSION, true);
}

/**
 * Moves everything saved under an old name to its new one. Every step looks before it acts, so a
 * second run, or two requests arriving together, changes nothing.
 *
 * @param array<string,array<string,mixed>> $names As honeill_vcd_renamed() returns them.
 */
function honeill_vcd_move_names(array $names) {
    global $wpdb;

    $missing = new stdClass();
    $autoloaded = wp_load_alloptions();
    foreach ($names['options'] as $old => $new) {
        $value = get_option($old, $missing);
        if ($value === $missing) {
            continue;
        }
        add_option($new, $value, '', isset($autoloaded[$old])); // never over a value already saved under the new name
        delete_option($old);
    }

    // Settings a network-activated plugin shares across the whole network.
    if (is_multisite() && !empty($names['site_options'])) {
        foreach ($names['site_options'] as $old => $new) {
            $value = get_site_option($old, $missing);
            if ($value === $missing) {
                continue;
            }
            add_site_option($new, $value);
            delete_site_option($old);
        }
    }

    foreach ($names['user_meta'] as $old => $new) {
        // Straight in the table: this runs while plugins are still loading, and WordPress's user functions need
        // get_user_by(), which it only loads after them. Calling one here stops the whole site.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- once per site
        $wpdb->update($wpdb->usermeta, array('meta_key' => $new), array('meta_key' => $old));
    }

    // Events keep their time, schedule and arguments.
    foreach ((array) _get_cron_array() as $time => $hooks) {
        foreach (array_intersect_key((array) $hooks, $names['cron']) as $old => $events) {
            foreach ((array) $events as $event) {
                $args = isset($event['args']) ? (array) $event['args'] : array();
                wp_unschedule_event((int) $time, $old, $args);
                if (wp_next_scheduled($names['cron'][$old], $args)) {
                    continue;
                }
                if (empty($event['schedule'])) {
                    wp_schedule_single_event((int) $time, $names['cron'][$old], $args);
                } else {
                    wp_schedule_event((int) $time, $event['schedule'], $names['cron'][$old], $args);
                }
            }
        }
    }

    // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from $wpdb->prefix and fixed strings
    $exists = static function ($table) use ($wpdb) {
        return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))); // not compared: a Windows server answers in lower case
    };
    foreach ($names['tables'] as $old => $to) {
        list($new, $installed) = $to;
        $old = $wpdb->prefix . $old;
        $new = $wpdb->prefix . $new;
        if ($exists($old) && !$exists($new)) {
            $shown = $wpdb->suppress_errors();
            $wpdb->query("ALTER TABLE `{$old}` RENAME TO `{$new}`");
            $wpdb->suppress_errors($shown);
        }
        if (!$exists($new)) {
            delete_option($installed); // not moved (or never made): the installer makes it on the next admin page
        }
    }
    // phpcs:enable
}
