<?php
/**
 * Plugin Name: Honeill Visitor Country Detection
 * Description: Show the right content to the right country. Detects a visitor's country, continent and EU membership from their IP using MaxMind GeoLite2 — auto-downloaded and kept updated with your own licence key — or Cloudflare's header, and exposes them through filters and a REST endpoint.
 * Version: 1.11.4
 * Author: Hayden O'Neill
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: honeill-visitor-country-detection
 * Requires at least: 5.6
 * Requires PHP: 7.4
 *
 * This product includes GeoLite2 Data created by MaxMind, available from https://www.maxmind.com.
 * Bundled library: maxmind-db/reader (Apache-2.0).
 *
 * Honeill Visitor Country Detection is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by the Free
 * Software Foundation, either version 2 of the License, or (at your option) any
 * later version. It is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR
 * A PARTICULAR PURPOSE. See the GNU General Public License for more details.
 */

if (!defined('ABSPATH')) {
    exit;
}

const HONEILL_VCD_VERSION = '1.11.4';
const HONEILL_VCD_FILE = __FILE__;

// MaxMind DB reader (pure PHP, no C extension required), shipped in /vendor.
if (is_readable(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

require_once __DIR__ . '/includes/upgrade.php';
honeill_vcd_upgrade();

require_once __DIR__ . '/includes/storage.php'; // before the logger: it names honeill_vcd_secrets()
require_once __DIR__ . '/includes/logger.php';
Honeill_VCD_Logger::boot('honeill_vcd_secrets');
require_once __DIR__ . '/includes/telemetry.php';
// The feature counts, in the order they were added: a site that agreed to the first is asked again before it sends the second.
Honeill_VCD_Telemetry::boot(__FILE__, HONEILL_VCD_VERSION, array('settings_page_honeill-visitor-country-detection'), array(
    1 => static function () {
        return __('which database is installed, how old it is and where locations come from (the database, Cloudflare or neither), and roughly how many visitors were located in the past week (a sampled count, never who or where)', 'honeill-visitor-country-detection');
    },
    2 => static function () {
        return __('whether anything on the site still uses the names this plugin\'s functions, filters and wp-config constants had before version 1.10.0 (yes or no, never which or how often)', 'honeill-visitor-country-detection');
    },
));

require_once __DIR__ . '/includes/lookup.php';
require_once __DIR__ . '/includes/download.php';
require_once __DIR__ . '/includes/rest.php';
require_once __DIR__ . '/includes/schedule.php';
require_once __DIR__ . '/includes/health.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/help.php';
require_once __DIR__ . '/includes/deprecated.php';
if (defined('WP_CLI') && WP_CLI) {
    require_once __DIR__ . '/includes/cli.php';
}
