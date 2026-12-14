<?php
/**
 * WP-CLI: wp honeill-country status | update | lookup <ip> | log [clear].
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Manage the visitor country database and look addresses up.
 */
final class Honeill_VCD_CLI
{
    /**
     * Download the newest GeoLite2 country database now.
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function update($args, $assoc): void
    {
        $result = honeill_vcd_update_database();
        if (is_wp_error($result)) {
            WP_CLI::error($result->get_error_message());
        }
        WP_CLI::success('Database updated.');
    }

    /**
     * Show whether the database is installed, how old it is, and when it next updates.
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function status($args, $assoc): void
    {
        $age = honeill_vcd_db_age_days();
        $next = wp_next_scheduled('honeill_vcd_refresh');
        $error = honeill_vcd_get('last_error', array());
        $rows = array(
            array('item' => 'licence key', 'value' => honeill_vcd_license_key() !== '' ? 'set' : 'not set'),
            array('item' => 'account ID', 'value' => honeill_vcd_account_id() !== '' ? 'set' : 'not set'),
            array('item' => 'database', 'value' => $age === null ? 'not installed' : sprintf('installed, %d day(s) old', $age)),
            array('item' => 'next update', 'value' => $next ? gmdate('Y-m-d H:i', $next) . ' UTC' : 'not scheduled'),
            array('item' => 'last error', 'value' => is_array($error) && !empty($error['message']) ? $error['message'] : 'none'),
        );
        WP_CLI\Utils\format_items('table', $rows, array('item', 'value'));
    }

    /**
     * Look an IP address up in the database.
     *
     * ## OPTIONS
     *
     * <ip>
     * : The IPv4 or IPv6 address.
     *
     * [--format=<format>]
     * : table or json. Default table.
     *
     * ## EXAMPLES
     *
     *     wp honeill-country lookup 81.2.69.160
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function lookup($args, $assoc): void
    {
        $ip = (string) ($args[0] ?? '');
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            WP_CLI::error('That isn\'t a valid IP address.');
        }
        if (!honeill_vcd_reader()) {
            WP_CLI::error('No usable database is installed. Run: wp honeill-country update');
        }
        $found = honeill_vcd_lookup($ip);
        $found['in_eu'] = $found['in_eu'] ? 'yes' : 'no';
        WP_CLI\Utils\format_items($assoc['format'] ?? 'table', array(array('ip' => $ip) + $found), array('ip', 'country', 'continent', 'in_eu'));
    }

    /**
     * Show recent log entries, or empty the log.
     *
     * ## OPTIONS
     *
     * [<action>]
     * : "clear" empties the log.
     *
     * [--limit=<limit>]
     * : How many entries to show. Default 50.
     *
     * [--format=<format>]
     * : table, json or csv. Default table.
     *
     * ## EXAMPLES
     *
     *     wp honeill-country log
     *     wp honeill-country log clear
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function log($args, $assoc): void
    {
        if (($args[0] ?? '') === 'clear') {
            Honeill_VCD_Logger::clear();
            WP_CLI::success('Log cleared.');
            return;
        }
        $names = array(1 => 'error', 2 => 'warning', 3 => 'info', 4 => 'debug');
        $rows = array();
        foreach (Honeill_VCD_Logger::entries(Honeill_VCD_Logger::DEBUG, max(1, (int) ($assoc['limit'] ?? 50))) as $row) {
            $rows[] = array('time' => $row->logged_at, 'level' => $names[(int) $row->level] ?? '', 'code' => $row->code, 'message' => $row->message, 'context' => $row->context);
        }
        WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, array('time', 'level', 'code', 'message', 'context'));
    }
}

WP_CLI::add_command('honeill-country', 'Honeill_VCD_CLI');
