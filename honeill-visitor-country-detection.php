<?php
/**
 * Plugin Name: Honeill Visitor Country Detection
 * Description: Show the right content to the right country. Detects a visitor's country, continent and EU membership from their IP using MaxMind GeoLite2 — auto-downloaded and kept updated with your own licence key — or Cloudflare's header, and exposes them through filters and a REST endpoint.
 * Version: 1.9.0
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
 * Honeill Visitor Country Detection is free software: you can redistribute it and/or modify it under the terms of the
 * GNU General Public License as published by the Free Software Foundation, either version 2 of the
 * License, or (at your option) any later version.
 */

if (!defined('ABSPATH')) {
    exit;
}

// MaxMind DB reader (pure-PHP, no C extension required) — shipped in /vendor.
$honeill_visitor_country_detection_autoload = plugin_dir_path(__FILE__) . 'vendor/autoload.php';
if (is_readable($honeill_visitor_country_detection_autoload)) {
    require_once $honeill_visitor_country_detection_autoload;
}
unset($honeill_visitor_country_detection_autoload);

define('HONEILL_VISITOR_COUNTRY_DETECTION_VERSION', '1.9.0');

require_once __DIR__ . '/includes/telemetry.php';
Honeill_Visitor_Country_Detection_Telemetry::boot(__FILE__, HONEILL_VISITOR_COUNTRY_DETECTION_VERSION, array('settings_page_honeill-visitor-country-detection'), static function () {
    return __('which database is installed, how old it is and whether it is in use, and roughly how many visitors were located in the past week (a sampled count, never who or where)', 'honeill-visitor-country-detection');
});
require_once __DIR__ . '/includes/logger.php';
Honeill_Visitor_Country_Detection_Logger::boot('honeill_visitor_country_detection_secrets');

/** Values the log must never contain. */
function honeill_visitor_country_detection_secrets() {
    return array(honeill_visitor_country_detection_license_key());
}

/* ---------------------------------------------------------------------------
 * Storage paths + credentials
 * ------------------------------------------------------------------------- */

/**
 * True when the plugin is network-activated on multisite. Then every site shares one database, one
 * licence and one update schedule, run from the main site, so MaxMind is asked once, not once per site.
 */
function honeill_visitor_country_detection_network_wide() {
    if (!is_multisite()) {
        return false;
    }
    $network = (array) get_site_option('active_sitewide_plugins', array());
    return isset($network[plugin_basename(__FILE__)]);
}

/** The settings that belong to the whole network when it is network-activated: the licence and the database. */
function honeill_visitor_country_detection_shared_options() {
    return array('license_key', 'account_id', 'folder', 'file', 'build_epoch', 'last_updated', 'last_error', 'edition');
}

/** Read one of honeill_visitor_country_detection_shared_options() from the site, or from the network when shared. */
function honeill_visitor_country_detection_get($name, $fallback = '') {
    $option = 'honeill_visitor_country_detection_' . $name;
    return honeill_visitor_country_detection_network_wide() ? get_site_option($option, $fallback) : get_option($option, $fallback);
}

function honeill_visitor_country_detection_set($name, $value, $autoload = false) {
    $option = 'honeill_visitor_country_detection_' . $name;
    return honeill_visitor_country_detection_network_wide() ? update_site_option($option, $value) : update_option($option, $value, $autoload);
}

/** Only succeeds when the option doesn't exist yet, so two requests can't both claim it. */
function honeill_visitor_country_detection_add($name, $value) {
    $option = 'honeill_visitor_country_detection_' . $name;
    return honeill_visitor_country_detection_network_wide() ? add_site_option($option, $value) : add_option($option, $value);
}

function honeill_visitor_country_detection_delete($name) {
    $option = 'honeill_visitor_country_detection_' . $name;
    return honeill_visitor_country_detection_network_wide() ? delete_site_option($option) : delete_option($option);
}

/** The uploads folder the database lives under: the main site's when it is shared across a network. */
function honeill_visitor_country_detection_uploads_basedir() {
    if (honeill_visitor_country_detection_network_wide() && !is_main_site()) {
        switch_to_blog(get_main_site_id());
        $uploads = wp_upload_dir(null, false);
        restore_current_blog();
    } else {
        $uploads = wp_upload_dir(null, false); // false: don't create this month's uploads folder on every request
    }
    return $uploads['basedir'];
}

/** Who may change the licence or the database: network administrators when they are shared across a network. */
function honeill_visitor_country_detection_licence_cap() {
    return honeill_visitor_country_detection_network_wide() ? 'manage_network_options' : 'manage_options';
}

/** The pre-1.3.0 storage folder — a fixed, guessable name, kept only to migrate away from it. */
function honeill_visitor_country_detection_legacy_dir() {
    return trailingslashit(honeill_visitor_country_detection_uploads_basedir()) . 'honeill-visitor-country-detection';
}

/**
 * Where the downloaded database lives — in uploads, NOT the plugin folder (survives updates).
 * The folder name carries a random suffix so the licensed file has no guessable URL: the .htaccess
 * block only works on Apache, and nginx (including nginx serving static files in front of Apache)
 * ignores it. Until the one-time migration has run, the pre-1.3.0 folder is used.
 */
function honeill_visitor_country_detection_dir() {
    $folder = (string) honeill_visitor_country_detection_get('folder', '');

    if (preg_match('/^honeill-visitor-country-detection-[a-z0-9]{20}$/', $folder)) {
        return trailingslashit(honeill_visitor_country_detection_uploads_basedir()) . $folder;
    }

    return honeill_visitor_country_detection_legacy_dir();
}

/**
 * Give the storage folder — and the database file inside it — random names, moving an existing
 * pre-1.3.x folder/file across. The random file name matters on servers that list directory
 * contents: the uploads listing can reveal the folder, but the folder's own index.html hides the
 * file. Runs from admin_init, activation and before a download — never on a visitor request.
 * add_option() only succeeds once, so two simultaneous requests can't each pick a different name.
 */
function honeill_visitor_country_detection_migrate_dir() {
    if (!preg_match('/^honeill-visitor-country-detection-[a-z0-9]{20}$/', (string) honeill_visitor_country_detection_get('folder', ''))) {
        honeill_visitor_country_detection_delete('folder'); // clear an invalid value so add_option() can claim the name
        $folder = 'honeill-visitor-country-detection-' . strtolower(wp_generate_password(20, false, false));
        if (!honeill_visitor_country_detection_add('folder', $folder)) {
            return;
        }

        $legacy = honeill_visitor_country_detection_legacy_dir();
        $target = trailingslashit(honeill_visitor_country_detection_uploads_basedir()) . $folder;

        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- moving our own uploads subfolder.
        if (is_dir($legacy) && !@rename($legacy, $target)) {
            honeill_visitor_country_detection_delete('folder'); // keep using the old folder; retried on the next admin load
            return;
        }
    }

    if (honeill_visitor_country_detection_installed_edition() === '') {
        $dir = honeill_visitor_country_detection_dir();
        $old = $dir . '/GeoLite2-Country.mmdb';
        honeill_visitor_country_detection_delete('file');
        $file = 'GeoLite2-Country-' . strtolower(wp_generate_password(20, false, false)) . '.mmdb';
        if (!honeill_visitor_country_detection_add('file', $file)) {
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- renaming our own file inside our uploads subfolder.
        if (file_exists($old) && !@rename($old, $dir . '/' . $file)) {
            honeill_visitor_country_detection_delete('file'); // keep the old name; retried on the next admin load
        }
    }
}

function honeill_visitor_country_detection_db_path() {
    $file = (string) honeill_visitor_country_detection_get('file', '');
    if (honeill_visitor_country_detection_installed_edition() === '') {
        $file = 'GeoLite2-Country.mmdb'; // until the one-time migration has run
    }
    return honeill_visitor_country_detection_dir() . '/' . $file;
}

/**
 * Which MaxMind database to download: GeoLite2-Country (default) or GeoLite2-City, which holds the
 * same country, continent and EU data plus city-level fields. Add-ons (Honeill Visitor City
 * Detection) choose City through the `honeill_visitor_country_detection_edition` filter. Anything
 * else is ignored. When the database is shared across a network, the main site's choice applies.
 */
function honeill_visitor_country_detection_edition() {
    if (honeill_visitor_country_detection_network_wide() && !is_main_site()) {
        $edition = honeill_visitor_country_detection_get('edition', 'GeoLite2-Country'); // shared across a network: the main site's choice
    } else {
        $edition = apply_filters('honeill_visitor_country_detection_edition', 'GeoLite2-Country');
    }
    return in_array($edition, array('GeoLite2-Country', 'GeoLite2-City'), true) ? $edition : 'GeoLite2-Country';
}

/** The edition of the stored database file name ('GeoLite2-Country' or 'GeoLite2-City'), or '' before the one-time rename. */
function honeill_visitor_country_detection_installed_edition() {
    $file = (string) honeill_visitor_country_detection_get('file', '');
    return preg_match('/^(GeoLite2-(?:Country|City))-[a-z0-9]{20}\.mmdb$/', $file, $m) ? $m[1] : '';
}

/** Licence key: a wp-config constant wins (keeps it out of the DB); otherwise the saved option. */
function honeill_visitor_country_detection_license_key() {
    if (defined('HONEILL_VISITOR_COUNTRY_DETECTION_LICENSE_KEY') && HONEILL_VISITOR_COUNTRY_DETECTION_LICENSE_KEY) {
        return (string) HONEILL_VISITOR_COUNTRY_DETECTION_LICENSE_KEY;
    }
    return (string) honeill_visitor_country_detection_get('license_key', '');
}

/** MaxMind account ID (needed for MaxMind's current download endpoint). A wp-config constant wins. */
function honeill_visitor_country_detection_account_id() {
    if (defined('HONEILL_VISITOR_COUNTRY_DETECTION_ACCOUNT_ID') && HONEILL_VISITOR_COUNTRY_DETECTION_ACCOUNT_ID) {
        return preg_replace('/\D/', '', (string) HONEILL_VISITOR_COUNTRY_DETECTION_ACCOUNT_ID);
    }
    return preg_replace('/\D/', '', (string) honeill_visitor_country_detection_get('account_id', ''));
}

/* ---------------------------------------------------------------------------
 * Public API: visitor country via the `honeill_visitor_country_detection_country_code` filter
 * ------------------------------------------------------------------------- */

/**
 * Cloudflare's published edge ranges (cloudflare.com/ips; unchanged since 28 Sep 2023, checked 10 Dec 2026). Requests
 * relayed by one of these carry the real visitor in X-Forwarded-For and a trustworthy
 * CF-IPCountry header.
 */
function honeill_visitor_country_detection_cloudflare_ranges() {
    return array(
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    );
}

/** True when $ip (v4 or v6) falls inside any of the CIDR $ranges. */
function honeill_visitor_country_detection_ip_in_ranges($ip, array $ranges) {
    $packed = @inet_pton($ip); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input returns false.
    if ($packed === false) {
        return false;
    }

    foreach ($ranges as $range) {
        $parts = explode('/', (string) $range, 2);
        $subnet = @inet_pton($parts[0]); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input returns false.
        if ($subnet === false || strlen($subnet) !== strlen($packed)) {
            continue;
        }

        $max_bits = strlen($packed) * 8;
        if (isset($parts[1]) && (!ctype_digit($parts[1]) || (int) $parts[1] > $max_bits)) {
            continue; // malformed prefix length — never widen it into "trust everything"
        }
        $bits = isset($parts[1]) ? (int) $parts[1] : $max_bits;
        $bytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if (substr($packed, 0, $bytes) !== substr($subnet, 0, $bytes)) {
            continue;
        }
        if ($remainder === 0) {
            return true;
        }

        $mask = 0xff << (8 - $remainder) & 0xff;
        if ((ord($packed[$bytes]) & $mask) === (ord($subnet[$bytes]) & $mask)) {
            return true;
        }
    }

    return false;
}

/**
 * Work out who is really connecting. REMOTE_ADDR is the machine that opened the connection and
 * can't be faked. X-Forwarded-For can be — a client may send any value — but every proxy appends
 * the address it received the request from. So the chain (X-Forwarded-For, then REMOTE_ADDR) is
 * read from the right, stepping past hops we trust to have appended honestly: private/loopback
 * addresses (the host's own reverse proxy), Cloudflare's edge, and anything added with the
 * `honeill_visitor_country_detection_trusted_proxies` filter (CIDR strings). The first hop that
 * isn't trusted is the visitor; anything further left is unverifiable and ignored.
 *
 * Returns array( 'ip' => string, 'cloudflare' => bool ) — cloudflare is true when the request
 * genuinely passed through Cloudflare's edge, which makes its CF-IPCountry header trustworthy.
 */
function honeill_visitor_country_detection_resolve() {
    static $resolved = null;

    if ($resolved !== null) {
        return $resolved;
    }

    $resolved = array('ip' => '', 'cloudflare' => false);
    $remote = isset($_SERVER['REMOTE_ADDR']) ? trim(sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))) : '';

    if (!filter_var($remote, FILTER_VALIDATE_IP)) {
        return $resolved;
    }

    $chain = array();
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $chain = array_map('honeill_visitor_country_detection_normalise_hop', explode(',', sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR']))));
    }
    $chain[] = $remote;

    $cloudflare = honeill_visitor_country_detection_cloudflare_ranges();
    $trusted = array_filter((array) apply_filters('honeill_visitor_country_detection_trusted_proxies', array()), 'is_string');

    for ($i = count($chain) - 1; $i >= 0; $i--) {
        $hop = $chain[$i];

        if (!filter_var($hop, FILTER_VALIDATE_IP)) {
            break; // garbage in the chain — nothing to its left can be trusted
        }
        if (!filter_var($hop, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            continue; // the host's own proxy
        }
        if (honeill_visitor_country_detection_ip_in_ranges($hop, $cloudflare)) {
            $resolved['cloudflare'] = true;
            continue;
        }
        if ($trusted && honeill_visitor_country_detection_ip_in_ranges($hop, $trusted)) {
            continue;
        }

        $resolved['ip'] = $hop;
        break;
    }

    return $resolved;
}

/**
 * One X-Forwarded-For entry as a bare IP. Some proxies (Azure App Service, IIS ARR) append
 * "203.0.113.7:51234" or "[2001:db8::1]:443"; the port is dropped so the address still validates.
 */
function honeill_visitor_country_detection_normalise_hop($hop) {
    $hop = trim((string) $hop);
    if (preg_match('/^\[([0-9a-fA-F:.]+)\](?::\d+)?$/', $hop, $m)) {
        return $m[1];
    }
    if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $hop, $m)) {
        return $m[1];
    }
    return $hop;
}

/**
 * Real visitor IP (see honeill_visitor_country_detection_resolve()). Region-only — do NOT use
 * for auth/security. Override with the `honeill_visitor_country_detection_client_ip` filter.
 */
function honeill_visitor_country_detection_client_ip() {
    $resolved = honeill_visitor_country_detection_resolve();
    return (string) apply_filters('honeill_visitor_country_detection_client_ip', $resolved['ip']);
}

/** A downloaded database older than this is past MaxMind's limit and is no longer used (GeoLite EULA §3). */
const HONEILL_VISITOR_COUNTRY_DETECTION_MAX_AGE_DAYS = 30;
/** After this many days without a successful update, the settings screen and Site Health warn. */
const HONEILL_VISITOR_COUNTRY_DETECTION_WARN_AGE_DAYS = 14;

/** The 27 EU member states (ISO 3166-1 alpha-2). Used when the country comes from Cloudflare's header. */
function honeill_visitor_country_detection_eu_countries() {
    return array('AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE');
}

/**
 * Look one IP address up in the database. Returns array( 'country' => 'GB', 'continent' => 'EU',
 * 'in_eu' => false ), with empty values when the address isn't in the database or no usable
 * database is installed. Never cached, so it suits the settings screen's test box and WP-CLI.
 */
function honeill_visitor_country_detection_lookup($ip) {
    $result = array('country' => '', 'continent' => '', 'in_eu' => false);
    $reader = honeill_visitor_country_detection_reader();

    if (!$reader || !filter_var($ip, FILTER_VALIDATE_IP)) {
        return $result;
    }

    try {
        $record = $reader->get($ip);
    } catch (\Throwable $e) {
        return $result; // bad IP / corrupt DB — fail soft
    }

    // A few networks (anycast, some mobile/satellite ranges) only carry the country the block is registered to.
    $place = isset($record['country']['iso_code']) ? $record['country'] : (isset($record['registered_country']['iso_code']) ? $record['registered_country'] : array());
    $code = isset($place['iso_code']) ? strtoupper((string) $place['iso_code']) : '';
    if (ctype_alpha($code) && strlen($code) === 2) {
        $result['country'] = $code;
        $result['in_eu'] = !empty($place['is_in_european_union']);
    }
    $continent = isset($record['continent']['code']) ? strtoupper((string) $record['continent']['code']) : '';
    if (ctype_alpha($continent) && strlen($continent) === 2) {
        $result['continent'] = $continent;
    }

    return $result;
}

/**
 * Everything known about the current visitor: array( 'country', 'continent', 'in_eu' ). Behind
 * Cloudflare its own country header is exact and costs nothing (XX = unknown, T1 = Tor); the
 * database still supplies the continent when one is installed. Database results are cached per
 * IP in the object cache — never the database, because the IP can come from a header and per-IP
 * rows could be grown without bound. The cache key is a salted hash, so cached entries don't
 * reveal the address. Non-persistent cache = per-request memo; Redis/Memcached = shared, TTL'd
 * and evicted.
 */
function honeill_visitor_country_detection_visitor() {
    static $visitor = null;

    if ($visitor !== null) {
        return $visitor;
    }

    $visitor = array('country' => '', 'continent' => '', 'in_eu' => false);
    $ip = honeill_visitor_country_detection_client_ip();

    // Opt-in: this response now depends on the visitor, so page caches must not store it.
    if (honeill_visitor_country_detection_prevents_page_cache() && !is_admin()) {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (!headers_sent()) {
            nocache_headers();
        }
    }

    if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        $cache_key = wp_hash($ip, 'nonce');
        $cached = wp_cache_get($cache_key, 'honeill_visitor_country_detection');
        if (is_array($cached) && isset($cached['country'], $cached['continent'], $cached['in_eu'])) {
            $visitor = $cached;
        } else {
            $visitor = honeill_visitor_country_detection_lookup($ip);
            honeill_visitor_country_detection_count_lookup();
            if (honeill_visitor_country_detection_reader()) { // never cache "unknown" just because no database is installed yet
                wp_cache_set($cache_key, $visitor, 'honeill_visitor_country_detection', 10 * MINUTE_IN_SECONDS);
            }
            Honeill_Visitor_Country_Detection_Logger::debug('lookup', 'Visitor looked up in the database.', $visitor); // never the address
        }
    }

    $resolved = honeill_visitor_country_detection_resolve();
    if ($resolved['cloudflare'] && !empty($_SERVER['HTTP_CF_IPCOUNTRY'])) {
        $code = strtoupper(sanitize_text_field(wp_unslash($_SERVER['HTTP_CF_IPCOUNTRY'])));
        if (preg_match('/^[A-Z]{2}$/', $code) && !in_array($code, array('XX', 'T1'), true)) {
            $visitor['country'] = $code;
            $visitor['in_eu'] = in_array($code, honeill_visitor_country_detection_eu_countries(), true);
        }
    }

    return $visitor;
}

/**
 * Roughly how many visitors are located, for the optional feature counts. Sampled: one real lookup
 * in 20 adds 20, so a busy site writes about 20 times less often, and nothing at all is written
 * unless the site agreed to share feature counts. Daily totals, last 8 days only; no IPs or places.
 */
function honeill_visitor_country_detection_count_lookup() {
    if (wp_rand(1, 20) !== 1 || !Honeill_Visitor_Country_Detection_Telemetry::shares_counts()) {
        return;
    }
    $days = get_option('honeill_visitor_country_detection_lookups', array());
    $days = is_array($days) ? $days : array();
    $today = gmdate('Ymd');
    $days[$today] = (int) ($days[$today] ?? 0) + 20;
    ksort($days);
    update_option('honeill_visitor_country_detection_lookups', array_slice($days, -8, null, true), false);
}

add_filter('honeill_visitor_country_detection_telemetry_metrics', 'honeill_visitor_country_detection_telemetry_metrics');
/**
 * The feature counts sent with usage statistics, only when the site agreed to share them.
 *
 * @param array<string,mixed> $metrics
 * @return array<string,mixed>
 */
function honeill_visitor_country_detection_telemetry_metrics($metrics) {
    $installed = honeill_visitor_country_detection_installed_edition();
    $updated = (int) honeill_visitor_country_detection_get('last_updated', 0);
    $since = gmdate('Ymd', time() - 7 * DAY_IN_SECONDS);
    $located = 0;
    foreach ((array) get_option('honeill_visitor_country_detection_lookups', array()) as $day => $count) {
        if ((string) $day > $since) {
            $located += (int) $count;
        }
    }
    return array_merge((array) $metrics, array(
        'edition' => $installed === 'GeoLite2-City' ? 'city' : 'country',
        'source' => honeill_visitor_country_detection_reader() ? 'maxmind' : 'none',
        'lookups_7d' => $located,
        'database_age_days' => $updated ? (int) floor((time() - $updated) / DAY_IN_SECONDS) : 0,
    ));
}

/**
 * Visitor country (ISO-3166-1 alpha-2), exposed via `honeill_visitor_country_detection_country_code`.
 * A value already supplied by an earlier callback is kept. Returns '' when undetermined — the
 * caller decides the fallback.
 */
add_filter('honeill_visitor_country_detection_country_code', 'honeill_visitor_country_detection_detect_country');
function honeill_visitor_country_detection_detect_country($cc = '') {
    if (is_string($cc) && $cc !== '') {
        return $cc;
    }
    $visitor = honeill_visitor_country_detection_visitor();
    return $visitor['country'];
}

/** Visitor continent code (AF, AN, AS, EU, NA, OC, SA) via `honeill_visitor_country_detection_continent_code`; '' when unknown. */
add_filter('honeill_visitor_country_detection_continent_code', 'honeill_visitor_country_detection_detect_continent');
function honeill_visitor_country_detection_detect_continent($code = '') {
    if (is_string($code) && $code !== '') {
        return $code;
    }
    $visitor = honeill_visitor_country_detection_visitor();
    return $visitor['continent'];
}

/** Whether the visitor is in an EU member state, via `honeill_visitor_country_detection_in_eu`. False when unknown. */
add_filter('honeill_visitor_country_detection_in_eu', 'honeill_visitor_country_detection_detect_in_eu');
function honeill_visitor_country_detection_detect_in_eu($in_eu = false) {
    if ($in_eu === true) {
        return true;
    }
    $visitor = honeill_visitor_country_detection_visitor();
    return (bool) $visitor['in_eu'];
}

/** Age of the installed database in days (from when it was downloaded), or null when there is none. */
function honeill_visitor_country_detection_db_age_days() {
    $db = honeill_visitor_country_detection_db_path();
    if (!is_readable($db)) {
        return null;
    }
    // MaxMind's build date, saved at download: a migration, restore or copy resets the file's own date.
    $built = (int) honeill_visitor_country_detection_get('build_epoch', 0);
    $mtime = (int) filemtime($db);
    $from = $built > 0 ? $built : $mtime;
    return $from > 0 ? max(0, intdiv(time() - $from, DAY_IN_SECONDS)) : null;
}

/**
 * One reader per request (opening it parses the database metadata). False when unavailable,
 * including when the database is older than MaxMind allows.
 */
function honeill_visitor_country_detection_reader() {
    static $reader = null;

    if ($reader === null) {
        $reader = false;
        $db = honeill_visitor_country_detection_db_path();
        $age = honeill_visitor_country_detection_db_age_days();
        if (class_exists('MaxMind\\Db\\Reader') && $age !== null && $age <= HONEILL_VISITOR_COUNTRY_DETECTION_MAX_AGE_DAYS) {
            try {
                $reader = new \MaxMind\Db\Reader($db);
            } catch (\Throwable $e) {
                $reader = false;
                if (!get_transient('honeill_visitor_country_detection_reader_failed')) {
                    set_transient('honeill_visitor_country_detection_reader_failed', 1, HOUR_IN_SECONDS);
                    Honeill_Visitor_Country_Detection_Logger::error('reader_failed', __('The installed database couldn\'t be opened. Click "Update database now" to replace it.', 'honeill-visitor-country-detection'), array('exception' => $e->getMessage()));
                }
            }
        }
    }

    return $reader;
}

/**
 * MaxMind's GeoLite licence requires an outdated database to be destroyed within 30 days of a
 * newer release, and every copy to be destroyed when the licence ends. Runs daily and on admin
 * page loads: a database that hasn't been updated for 30 days is deleted, with the reason recorded
 * so the settings screen can explain it.
 */
function honeill_visitor_country_detection_enforce_licence() {
    honeill_visitor_country_detection_delete_stale_downloads();

    // No key any more (for example the wp-config constant was removed): the licence has ended, so the data goes.
    if (honeill_visitor_country_detection_license_key() === '' && is_readable(honeill_visitor_country_detection_db_path())) {
        honeill_visitor_country_detection_delete_database();
        wp_clear_scheduled_hook('honeill_visitor_country_detection_refresh');
        wp_clear_scheduled_hook('honeill_visitor_country_detection_switch');
        Honeill_Visitor_Country_Detection_Logger::warning('licence_removed_database', __('The database was deleted because no MaxMind licence key is set any more.', 'honeill-visitor-country-detection'));
        return;
    }

    $age = honeill_visitor_country_detection_db_age_days();
    if ($age === null || $age <= HONEILL_VISITOR_COUNTRY_DETECTION_MAX_AGE_DAYS) {
        return;
    }
    honeill_visitor_country_detection_delete_database();
    Honeill_Visitor_Country_Detection_Logger::warning('licence_expired_database', __('The database was deleted because it hadn\'t been updated for 30 days (MaxMind licence).', 'honeill-visitor-country-detection'), array('age_days' => $age));
    honeill_visitor_country_detection_set('last_error', array(
        'time'    => time(),
        /* translators: %d: number of days. */
        'message' => sprintf(__('The database hadn\'t been updated for %d days, so it was deleted, as MaxMind\'s licence requires. Fix the problem with the updates (see the last error), then click "Update database now".', 'honeill-visitor-country-detection'), $age),
    ), false);
}
add_action('honeill_visitor_country_detection_licence_check', 'honeill_visitor_country_detection_enforce_licence');
add_action('honeill_visitor_country_detection_licence_check', array('Honeill_Visitor_Country_Detection_Logger', 'prune'));
add_action('admin_init', 'honeill_visitor_country_detection_enforce_licence');

/** Delete every copy of the database this plugin has downloaded (and any half-finished download). */
function honeill_visitor_country_detection_delete_database() {
    honeill_visitor_country_detection_delete_files(honeill_visitor_country_detection_dir());
    honeill_visitor_country_detection_delete('last_updated');
    honeill_visitor_country_detection_delete('build_epoch');
}

/** Delete the databases and download leftovers in one storage folder. */
function honeill_visitor_country_detection_delete_files($dir) {
    $files = array_merge((array) glob($dir . '/GeoLite2-*.mmdb'), (array) glob($dir . '/GeoLite2-*.tmp'));
    foreach ($files as $file) {
        if (is_string($file) && is_file($file)) {
            wp_delete_file($file);
        }
    }
}

/** Leftovers from a download that was cut off (a full archive or database each) go after an hour. */
function honeill_visitor_country_detection_delete_stale_downloads() {
    foreach ((array) glob(honeill_visitor_country_detection_dir() . '/GeoLite2-*.tmp') as $file) {
        if (is_string($file) && is_file($file) && time() - (int) filemtime($file) > HOUR_IN_SECONDS) {
            wp_delete_file($file);
        }
    }
}

/**
 * REST: GET /wp-json/honeill-visitor-country-detection/v1/country
 *   ->  { "country": "GB", "continent": "EU", "in_eu": false }
 * Returns the caller's own location. Public — it only ever exposes the requester's own country.
 */
add_action('rest_api_init', 'honeill_visitor_country_detection_register_rest');
function honeill_visitor_country_detection_register_rest() {
    register_rest_route('honeill-visitor-country-detection/v1', '/country', array(
        'methods'             => WP_REST_Server::READABLE,
        'callback'            => 'honeill_visitor_country_detection_rest_country',
        'permission_callback' => '__return_true',
    ));
}
function honeill_visitor_country_detection_rest_country() {
    // Result varies per visitor IP — never let a CDN/page cache share it between visitors.
    $response = new WP_REST_Response(array(
        'country'   => apply_filters('honeill_visitor_country_detection_country_code', ''),
        'continent' => apply_filters('honeill_visitor_country_detection_continent_code', ''),
        'in_eu'     => (bool) apply_filters('honeill_visitor_country_detection_in_eu', false),
    ));
    foreach (wp_get_nocache_headers() as $name => $value) {
        $response->header($name, $value);
    }
    return $response;
}

/** Size ceilings for the download (Country ~5 MB, City ~35 MB today) and for the unpacked database (Country ~10 MB, City ~65 MB). */
const HONEILL_VISITOR_COUNTRY_DETECTION_MAX_DOWNLOAD = 128 * 1024 * 1024;
const HONEILL_VISITOR_COUNTRY_DETECTION_MAX_UNPACKED = 256 * 1024 * 1024;

/* ---------------------------------------------------------------------------
 * Download / auto-update the database (the same routine runs on save, on demand and on cron)
 * ------------------------------------------------------------------------- */

/**
 * Download the newest database of the chosen edition and atomically swap it in. Records the
 * outcome (last updated / last error) so a failing weekly update is visible on the settings screen.
 * Returns true on success or a WP_Error describing what went wrong.
 */
function honeill_visitor_country_detection_update_database() {
    $edition = honeill_visitor_country_detection_edition();
    $result = honeill_visitor_country_detection_download_database();

    if (is_wp_error($result)) {
        // Never let the key reach the screen or the database via an error message.
        $key = honeill_visitor_country_detection_license_key();
        $message = $key !== '' ? str_replace(array($key, rawurlencode($key)), '••••', $result->get_error_message()) : $result->get_error_message();
        $result = new WP_Error($result->get_error_code(), $message);

        honeill_visitor_country_detection_set('last_error', array('time' => time(), 'message' => $result->get_error_message()), false);
        Honeill_Visitor_Country_Detection_Logger::error($result->get_error_code(), $result->get_error_message(), array('edition' => $edition));
    } else {
        honeill_visitor_country_detection_set('last_updated', time(), false);
        honeill_visitor_country_detection_delete('last_error');
        Honeill_Visitor_Country_Detection_Logger::info('database_updated', __('The database was downloaded and installed.', 'honeill-visitor-country-detection'), array('edition' => $edition, 'bytes' => (int) @filesize(honeill_visitor_country_detection_db_path()))); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- informational only
    }

    return $result;
}

function honeill_visitor_country_detection_download_database() {
    $key = honeill_visitor_country_detection_license_key();
    if ($key === '') {
        return new WP_Error('honeill_visitor_country_detection_no_key', __('No MaxMind licence key is set.', 'honeill-visitor-country-detection'));
    }
    if (!function_exists('gzopen')) {
        return new WP_Error('honeill_visitor_country_detection_no_zlib', __('The PHP zlib extension is required to unpack the database. Ask your host to enable it.', 'honeill-visitor-country-detection'));
    }
    if (!class_exists('MaxMind\\Db\\Reader')) {
        return new WP_Error('honeill_visitor_country_detection_no_reader', __('The bundled MaxMind reader library is missing. Reinstall the plugin.', 'honeill-visitor-country-detection'));
    }

    honeill_visitor_country_detection_migrate_dir();
    honeill_visitor_country_detection_delete_stale_downloads();

    $dir = honeill_visitor_country_detection_dir();
    if (!wp_mkdir_p($dir)) {
        return new WP_Error('honeill_visitor_country_detection_no_dir', __('Could not create the storage folder inside wp-content/uploads.', 'honeill-visitor-country-detection'));
    }
    honeill_visitor_country_detection_protect_dir($dir);

    $edition = honeill_visitor_country_detection_edition();
    $space = honeill_visitor_country_detection_check_space($dir, $edition);
    if (is_wp_error($space)) {
        return $space;
    }

    // Unique per run: two overlapping updates (cron + the button) never share a half-written file.
    $run = strtolower(wp_generate_password(8, false, false));
    $account_id = honeill_visitor_country_detection_account_id();
    $sum_file = $dir . '/' . $edition . '-' . $run . '.sha256.tmp';
    $checksum = honeill_visitor_country_detection_fetch_checksum($key, $account_id, $edition, $sum_file);
    if (is_wp_error($checksum)) {
        return $checksum;
    }

    $archive = $dir . '/' . $edition . '-' . $run . '.tar.gz.tmp';
    $fetched = honeill_visitor_country_detection_fetch_archive($key, $account_id, $edition, $archive);
    if (is_wp_error($fetched)) {
        wp_delete_file($archive);
        return $fetched;
    }

    // MaxMind may have published a new release between the two requests, so a mismatch is checked once more against the current checksum.
    $actual = (string) hash_file('sha256', $archive);
    if (!hash_equals($checksum, $actual)) {
        $checksum = honeill_visitor_country_detection_fetch_checksum($key, $account_id, $edition, $sum_file);
        if (is_wp_error($checksum) || !hash_equals($checksum, $actual)) {
            wp_delete_file($archive);
            return new WP_Error('honeill_visitor_country_detection_checksum', __('The download didn\'t match the checksum MaxMind publishes for it, so it was discarded and the existing database was kept. This is usually a download that was cut short: try again later.', 'honeill-visitor-country-detection'));
        }
    }

    // Same edition: overwrite the current file. Switching edition: a new file name, so the old
    // database keeps serving lookups until the new one is in place.
    $old = honeill_visitor_country_detection_db_path();
    $switching = honeill_visitor_country_detection_installed_edition() !== $edition;
    $file = $switching ? $edition . '-' . strtolower(wp_generate_password(20, false, false)) . '.mmdb' : basename($old);
    $dest = $dir . '/' . $file;
    $tmp = $dest . '.' . $run . '.tmp';

    $extracted = honeill_visitor_country_detection_extract_mmdb($archive, $tmp);
    wp_delete_file($archive);

    if (!$extracted) {
        wp_delete_file($tmp);
        return new WP_Error('honeill_visitor_country_detection_extract', __('The download wasn\'t a valid GeoLite2 archive. Check the licence key and account ID, then try again.', 'honeill-visitor-country-detection'));
    }

    // Only swap in a file the reader can open and that really is the edition asked for.
    $valid = false;
    $built = 0;
    try {
        $check = new \MaxMind\Db\Reader($tmp);
        $valid = stripos((string) $check->metadata()->databaseType, substr($edition, strlen('GeoLite2-'))) !== false;
        $built = (int) $check->metadata()->buildEpoch;
        $check->close();
    } catch (\Throwable $e) {
        $valid = false;
    }

    if (!$valid) {
        wp_delete_file($tmp);
        return new WP_Error('honeill_visitor_country_detection_invalid', __('The downloaded database failed its integrity check, so the existing one was kept.', 'honeill-visitor-country-detection'));
    }

    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic swap inside our own uploads subfolder; WP_Filesystem has no atomic rename.
    if (!rename($tmp, $dest)) { // a half-written file is never read
        wp_delete_file($tmp);
        return new WP_Error('honeill_visitor_country_detection_write', __('The database downloaded but could not be saved. Check that wp-content/uploads is writable.', 'honeill-visitor-country-detection'));
    }

    honeill_visitor_country_detection_set('build_epoch', $built, true);

    if ($switching) {
        honeill_visitor_country_detection_set('file', $file, true);
        if ($old !== $dest && is_file($old)) {
            wp_delete_file($old); // MaxMind's licence: no copies kept beyond the one in use
        }
        Honeill_Visitor_Country_Detection_Logger::info('edition_switched', __('Switched to a different MaxMind database edition.', 'honeill-visitor-country-detection'), array('edition' => $edition));
    }

    return true;
}

/**
 * Refuse a download that can't fit: the archive, the new database and the old one can briefly
 * exist together. Skipped where hosts disable disk_free_space().
 */
function honeill_visitor_country_detection_check_space($dir, $edition) {
    $unpacked = $edition === 'GeoLite2-City' ? 80 * 1024 * 1024 : 12 * 1024 * 1024;
    $free = function_exists('disk_free_space') ? @disk_free_space($dir) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- returns false when disabled or unsupported
    if ($free === false || $free >= 3 * $unpacked) {
        return true;
    }
    return new WP_Error('honeill_visitor_country_detection_disk', sprintf(
        /* translators: 1: space needed, 2: space available. */
        __('There isn\'t enough disk space to download the database (about %1$s needed, %2$s free). Free some space, then try again.', 'honeill-visitor-country-detection'),
        size_format(3 * $unpacked),
        size_format((int) $free)
    ));
}

/**
 * Stream the edition's .tar.gz straight to $file, so even the City database never sits in memory.
 * Returns true or a WP_Error.
 *
 * With an account ID this uses MaxMind's documented endpoint and HTTP Basic auth, so the key never
 * appears in a URL (and so never in proxy or server logs). MaxMind answers with a redirect to
 * pre-signed storage; that redirect is followed separately, without the credentials, because the
 * storage host rejects a second auth method and must never see the key anyway. Without an account
 * ID it falls back to the legacy query-string endpoint, which the settings screen flags. $suffix
 * 'tar.gz.sha256' fetches MaxMind's checksum for the archive instead.
 */
function honeill_visitor_country_detection_fetch_archive($key, $account_id, $edition, $file, $suffix = 'tar.gz') {
    $stream = array('timeout' => 300, 'stream' => true, 'filename' => $file, 'limit_response_size' => HONEILL_VISITOR_COUNTRY_DETECTION_MAX_DOWNLOAD);

    if ($account_id !== '') {
        $response = wp_safe_remote_get('https://download.maxmind.com/geoip/databases/' . $edition . '/download?suffix=' . $suffix, array(
            'timeout'     => 60,
            'redirection' => 0,
            'headers'     => array(
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth requires base64.
                'Authorization' => 'Basic ' . base64_encode($account_id . ':' . $key),
            ),
        ));

        if (is_wp_error($response)) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $location = (string) wp_remote_retrieve_header($response, 'location');

        if ($code >= 300 && $code < 400 && strpos($location, 'https://') === 0) {
            $response = wp_safe_remote_get($location, $stream);
            if (is_wp_error($response)) {
                return $response;
            }
            $code = (int) wp_remote_retrieve_response_code($response);
        }
    } else {
        $response = wp_safe_remote_get(add_query_arg(
            array(
                'edition_id'  => $edition,
                'license_key' => rawurlencode($key),
                'suffix'      => $suffix,
            ),
            'https://download.maxmind.com/app/geoip_download'
        ), $stream);

        if (is_wp_error($response)) {
            return $response;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
    }

    if ($code === 401 || $code === 403) {
        return new WP_Error('honeill_visitor_country_detection_auth', __('MaxMind rejected the licence key or account ID (HTTP 401/403). A key you\'ve only just created can take a few minutes to start working, so wait five minutes and try again; otherwise check both values.', 'honeill-visitor-country-detection'));
    }
    if ($code === 429) {
        return new WP_Error('honeill_visitor_country_detection_limit', __('MaxMind is limiting downloads for this account at the moment (HTTP 429). This happens after several downloads or failed attempts in a day. Wait a few hours, then try again.', 'honeill-visitor-country-detection'));
    }
    if ($code !== 200) {
        /* translators: %d: HTTP status code */
        return new WP_Error('honeill_visitor_country_detection_http', sprintf(__('MaxMind returned HTTP %d. Try again later.', 'honeill-visitor-country-detection'), $code));
    }

    return true;
}

/**
 * The SHA-256 MaxMind publishes for the edition's current archive (64 lowercase hex characters), or a
 * WP_Error. Fetched the same way as the archive, into $file, which is deleted again.
 */
function honeill_visitor_country_detection_fetch_checksum($key, $account_id, $edition, $file) {
    $fetched = honeill_visitor_country_detection_fetch_archive($key, $account_id, $edition, $file, 'tar.gz.sha256');
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- a small local file this request just downloaded.
    $body = is_wp_error($fetched) ? '' : (string) @file_get_contents($file, false, null, 0, 1024);
    wp_delete_file($file);
    if (is_wp_error($fetched)) {
        return $fetched;
    }
    if (!preg_match('/^([a-f0-9]{64})(?:\s|$)/i', trim($body), $m)) {
        return new WP_Error('honeill_visitor_country_detection_checksum', __('MaxMind\'s checksum for the download couldn\'t be read, so nothing was downloaded and the existing database was kept. Try again later.', 'honeill-visitor-country-detection'));
    }
    return strtolower($m[1]);
}

/**
 * Copy the .mmdb out of a .tar.gz file into $dest, a chunk at a time, without PharData: opening an
 * archive with Phar can unserialise metadata embedded in it on older PHP versions, and plain gzip +
 * tar parsing needs nothing beyond zlib. Only regular-file entries ending in .mmdb are considered;
 * nothing is ever written using a name from the archive. The unpacked size is capped, so a hostile
 * or corrupt archive can't fill the disk. Returns true when a database was written.
 */
function honeill_visitor_country_detection_extract_mmdb($archive, $dest) {
    // phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- streaming binary files inside our own uploads subfolder; invalid input just returns false.
    $in = function_exists('gzopen') ? @gzopen($archive, 'rb') : false;
    if (!$in) {
        return false;
    }

    $found = false;
    $read = 0;

    while (($header = gzread($in, 512)) !== false && strlen($header) === 512 && trim($header, "\0") !== '') {
        $read += 512;
        $name = rtrim(substr($header, 0, 100), "\0");
        $prefix = rtrim(substr($header, 345, 155), "\0");
        $size = (int) octdec(trim(substr($header, 124, 12), "\0 "));
        $padded = (int) ceil($size / 512) * 512;
        $type = $header[156];

        if ($read + $padded > HONEILL_VISITOR_COUNTRY_DETECTION_MAX_UNPACKED) {
            break;
        }

        if (($type === '0' || $type === "\0") && substr($prefix . '/' . $name, -5) === '.mmdb') {
            $out = @fopen($dest, 'wb');
            $left = $size;
            while ($out && $left > 0) {
                $chunk = gzread($in, min(1048576, $left));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                fwrite($out, $chunk);
                $left -= strlen($chunk);
            }
            if ($out) {
                fclose($out);
            }
            $found = $out && $left === 0;
            break;
        }

        // Skip this entry's data.
        $skip = $padded;
        while ($skip > 0) {
            $chunk = gzread($in, min(1048576, $skip));
            if ($chunk === false || $chunk === '') {
                break 2;
            }
            $skip -= strlen($chunk);
        }
        $read += $padded;
    }

    gzclose($in);
    return $found;
    // phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
}

/** Best-effort block on web access, as a second layer behind the random folder name (Apache only). */
function honeill_visitor_country_detection_protect_dir($dir) {
    // phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- best-effort protective files in our own uploads subfolder; a failure here is non-fatal.
    $htaccess = $dir . '/.htaccess';
    if (!file_exists($htaccess)) {
        @file_put_contents($htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    $index = $dir . '/index.html';
    if (!file_exists($index)) {
        @file_put_contents($index, '');
    }
    // phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
}

/* ---------------------------------------------------------------------------
 * Auto-update schedule (WP-Cron — no server cron needed)
 * ------------------------------------------------------------------------- */

add_filter('cron_schedules', 'honeill_visitor_country_detection_cron_schedules');
function honeill_visitor_country_detection_cron_schedules($schedules) {
    if (!isset($schedules['honeill_visitor_country_detection_weekly'])) {
        $schedules['honeill_visitor_country_detection_weekly'] = array(
            'interval' => WEEK_IN_SECONDS,
            'display'  => __('Once weekly (Honeill Visitor Country Detection)', 'honeill-visitor-country-detection'),
        );
    }
    return $schedules;
}

add_action('honeill_visitor_country_detection_refresh', 'honeill_visitor_country_detection_update_database');

function honeill_visitor_country_detection_maybe_schedule() {
    if (honeill_visitor_country_detection_network_wide() && !is_main_site()) {
        return; // the main site's schedule keeps the network's shared database up to date
    }
    if (honeill_visitor_country_detection_license_key() !== '' && !wp_next_scheduled('honeill_visitor_country_detection_refresh')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'honeill_visitor_country_detection_weekly', 'honeill_visitor_country_detection_refresh');
    }
    // The licence check runs daily for as long as a database could be on disk.
    if (!wp_next_scheduled('honeill_visitor_country_detection_licence_check')) {
        wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'honeill_visitor_country_detection_licence_check');
    }
}

function honeill_visitor_country_detection_unschedule() {
    wp_clear_scheduled_hook('honeill_visitor_country_detection_refresh');
    wp_clear_scheduled_hook('honeill_visitor_country_detection_licence_check');
    wp_clear_scheduled_hook('honeill_visitor_country_detection_switch');
}

/**
 * When the installed database isn't the edition asked for (an add-on was switched on or off), or a
 * key is set but no database is installed (for example after it was deleted under the 30-day rule),
 * fetch the right one in the background straight away. The installed database keeps working until
 * then, and if the download fails the next try is an hour later at the soonest. Runs on admin
 * page loads and the daily licence check; add-ons call it from their activation and deactivation
 * hooks. On a network the main site does this for every site.
 */
function honeill_visitor_country_detection_check_edition() {
    $network = honeill_visitor_country_detection_network_wide();
    if ($network && !is_main_site()) {
        return;
    }
    $wanted = honeill_visitor_country_detection_edition();
    if ($network && honeill_visitor_country_detection_get('edition') !== $wanted) {
        honeill_visitor_country_detection_set('edition', $wanted);
    }
    if (honeill_visitor_country_detection_license_key() === '' || wp_next_scheduled('honeill_visitor_country_detection_switch') || get_transient('honeill_visitor_country_detection_switch_tried')) {
        return;
    }
    $installed = honeill_visitor_country_detection_installed_edition();
    $missing = !is_readable(honeill_visitor_country_detection_db_path());
    if (!$missing && ($installed === '' || $installed === $wanted)) {
        return;
    }
    set_transient('honeill_visitor_country_detection_switch_tried', 1, HOUR_IN_SECONDS);
    wp_schedule_single_event(time(), 'honeill_visitor_country_detection_switch');
    if ($missing) {
        Honeill_Visitor_Country_Detection_Logger::info('download_scheduled', __('A licence key is set but no database is installed, so a download was scheduled.', 'honeill-visitor-country-detection'), array('edition' => $wanted));
    } else {
        Honeill_Visitor_Country_Detection_Logger::info('edition_switch_scheduled', __('A different database edition was requested, so a download was scheduled.', 'honeill-visitor-country-detection'), array('from' => $installed, 'to' => $wanted));
    }
}

/**
 * Once the plugin is network-activated: the main site's own licence and database become the
 * network's (unless the network already has them), and every site's own copy, schedule and
 * licence key from before are removed, because MaxMind's licence allows no spare copies. Runs on
 * each site's next admin page load or daily check, once.
 */
function honeill_visitor_country_detection_network_cleanup() {
    if (!honeill_visitor_country_detection_network_wide() || get_option('honeill_visitor_country_detection_network') === '1') {
        return;
    }

    $own = array();
    foreach (honeill_visitor_country_detection_shared_options() as $name) {
        $value = get_option('honeill_visitor_country_detection_' . $name, null);
        if ($value !== null) {
            $own[$name] = $value;
        }
    }

    if (is_main_site() && !empty($own['folder']) && honeill_visitor_country_detection_get('folder') === '') {
        foreach ($own as $name => $value) {
            honeill_visitor_country_detection_set($name, $value);
        }
    }

    $folder = isset($own['folder']) ? (string) $own['folder'] : '';
    if (preg_match('/^honeill-visitor-country-detection-[a-z0-9]{20}$/', $folder) && !(is_main_site() && $folder === honeill_visitor_country_detection_get('folder'))) {
        $uploads = wp_upload_dir(null, false);
        honeill_visitor_country_detection_delete_files(trailingslashit($uploads['basedir']) . $folder);
    }
    foreach (array_keys($own) as $name) {
        delete_option('honeill_visitor_country_detection_' . $name);
    }
    if (!is_main_site()) {
        honeill_visitor_country_detection_unschedule();
    }
    update_option('honeill_visitor_country_detection_network', '1', true);
    if ($own) {
        Honeill_Visitor_Country_Detection_Logger::info('network_shared', __('The plugin is network-activated, so this site now uses the network\'s shared licence and database.', 'honeill-visitor-country-detection'));
    }
}
add_action('admin_init', 'honeill_visitor_country_detection_network_cleanup', 5);
add_action('honeill_visitor_country_detection_licence_check', 'honeill_visitor_country_detection_network_cleanup', 5);
add_action('honeill_visitor_country_detection_switch', 'honeill_visitor_country_detection_update_database');
add_action('admin_init', 'honeill_visitor_country_detection_check_edition');
add_action('honeill_visitor_country_detection_licence_check', 'honeill_visitor_country_detection_check_edition');

// Keep the schedule alive whenever a key is present (e.g. set via constant).
add_action('admin_init', 'honeill_visitor_country_detection_maybe_schedule');

/**
 * One-time upgrades. 1.3.0: stop the licence loading on every front-end request, and move the
 * database out of the old guessable folder. 1.9.0: the file name and build date, which every
 * visitor lookup reads, are loaded with the other options instead of by a query of their own.
 */
add_action('admin_init', 'honeill_visitor_country_detection_upgrade');
function honeill_visitor_country_detection_upgrade() {
    honeill_visitor_country_detection_migrate_dir(); // one get_option() once done; retries a folder move that failed

    if (get_option('honeill_visitor_country_detection_version') === '1.9.0') {
        return;
    }

    if (function_exists('wp_set_option_autoload_values')) {
        wp_set_option_autoload_values(array(
            'honeill_visitor_country_detection_license_key'  => false,
            'honeill_visitor_country_detection_last_updated' => false,
            'honeill_visitor_country_detection_file'         => true,
            'honeill_visitor_country_detection_build_epoch'  => true,
        ));
    }

    update_option('honeill_visitor_country_detection_version', '1.9.0', false);
}

register_activation_hook(__FILE__, 'honeill_visitor_country_detection_activate');
function honeill_visitor_country_detection_activate($network_wide = false) {
    Honeill_Visitor_Country_Detection_Logger::maybe_install();
    if ($network_wide) {
        return; // the network's first admin page load sets up the shared database (see network_cleanup() and check_edition())
    }
    delete_option('honeill_visitor_country_detection_network'); // activated on this site alone: it keeps its own licence and database
    honeill_visitor_country_detection_migrate_dir();
    $dir = honeill_visitor_country_detection_dir();
    wp_mkdir_p($dir);
    honeill_visitor_country_detection_protect_dir($dir);
    honeill_visitor_country_detection_maybe_schedule();
    // Fetch the database straight away (in the background) when a key is set but no database is on disk.
    if (honeill_visitor_country_detection_license_key() !== '' && !is_readable(honeill_visitor_country_detection_db_path()) && !wp_next_scheduled('honeill_visitor_country_detection_switch')) {
        wp_schedule_single_event(time(), 'honeill_visitor_country_detection_switch');
    }
}

register_deactivation_hook(__FILE__, 'honeill_visitor_country_detection_deactivate');
/**
 * While the plugin is off nothing can keep the database within MaxMind's 30 days, so it goes;
 * reactivating downloads it again. Network deactivation deletes the network's shared copy.
 */
function honeill_visitor_country_detection_deactivate() {
    honeill_visitor_country_detection_unschedule();
    honeill_visitor_country_detection_delete_database();
    delete_option('honeill_visitor_country_detection_network');
}

/* ---------------------------------------------------------------------------
 * Privacy (UK GDPR / GDPR)
 * ------------------------------------------------------------------------- */

/** Suggested privacy policy text: visitor IP addresses are personal data, even when only used for a lookup. */
add_action('admin_init', 'honeill_visitor_country_detection_privacy_policy');
function honeill_visitor_country_detection_privacy_policy() {
    if (!function_exists('wp_add_privacy_policy_content')) {
        return;
    }
    $content = '<p class="privacy-policy-tutorial">' . esc_html__('Honeill Visitor Country Detection works out which country each visitor is in from their IP address, on your own server. The address is not stored by the plugin and is never sent to MaxMind or anyone else. If your site has a persistent object cache (such as Redis or Memcached), the result is kept there for up to 10 minutes under a scrambled key that doesn\'t reveal the address. Explain why your site uses the visitor\'s country.', 'honeill-visitor-country-detection') . '</p>'
        . '<p><strong class="privacy-policy-tutorial">' . esc_html__('Suggested text:', 'honeill-visitor-country-detection') . ' </strong>'
        . esc_html__('When you visit this site, we use your IP address to work out which country you are in, so we can show you content for your region. This happens on our own server: your IP address is not stored for this purpose or shared with anyone. The lookup uses GeoLite2 data created by MaxMind.', 'honeill-visitor-country-detection') . '</p>';
    wp_add_privacy_policy_content(__('Honeill Visitor Country Detection', 'honeill-visitor-country-detection'), wp_kses_post($content));
}

/* ---------------------------------------------------------------------------
 * Site Health
 * ------------------------------------------------------------------------- */

add_filter('site_status_tests', 'honeill_visitor_country_detection_site_health_tests');
function honeill_visitor_country_detection_site_health_tests($tests) {
    $tests['direct']['honeill_visitor_country_detection'] = array(
        'label' => __('Visitor country database', 'honeill-visitor-country-detection'),
        'test'  => 'honeill_visitor_country_detection_site_health',
    );
    return $tests;
}

/**
 * The state of the country database for Site Health.
 *
 * @return array<string,mixed>
 */
function honeill_visitor_country_detection_site_health() {
    $age = honeill_visitor_country_detection_db_age_days();
    $link = '<p><a href="' . esc_url(honeill_visitor_country_detection_settings_url()) . '">' . esc_html__('Open the country detection settings', 'honeill-visitor-country-detection') . '</a></p>';
    $result = array(
        'label'       => __('The visitor country database is installed and up to date', 'honeill-visitor-country-detection'),
        'status'      => 'good',
        'badge'       => array('label' => __('Visitor country', 'honeill-visitor-country-detection'), 'color' => 'blue'),
        'description' => '<p>' . esc_html__('Honeill Visitor Country Detection can look visitors\' countries up, and the GeoLite2 database is being refreshed every week.', 'honeill-visitor-country-detection') . '</p>',
        'actions'     => $link,
        'test'        => 'honeill_visitor_country_detection',
    );

    if (!function_exists('gzopen') || !class_exists('MaxMind\\Db\\Reader')) {
        $result['status'] = 'critical';
        $result['label'] = __('Visitor country detection can\'t download its database', 'honeill-visitor-country-detection');
        $result['description'] = '<p>' . esc_html(!function_exists('gzopen') ? __('The PHP zlib extension is missing. Ask your host to enable it.', 'honeill-visitor-country-detection') : __('The bundled MaxMind reader library is missing. Reinstall the plugin.', 'honeill-visitor-country-detection')) . '</p>';
    } elseif ($age === null) {
        $result['status'] = 'recommended';
        $result['label'] = __('The visitor country database hasn\'t been downloaded', 'honeill-visitor-country-detection');
        $result['description'] = '<p>' . esc_html__('Without it, visitors\' countries can only be detected behind Cloudflare. Add your MaxMind account ID and licence key in the settings.', 'honeill-visitor-country-detection') . '</p>';
    } elseif ($age > HONEILL_VISITOR_COUNTRY_DETECTION_WARN_AGE_DAYS) {
        $result['status'] = 'critical';
        /* translators: %d: number of days. */
        $result['label'] = sprintf(__('The visitor country database hasn\'t been updated for %d days', 'honeill-visitor-country-detection'), $age);
        /* translators: %d: number of days. */
        $result['description'] = '<p>' . esc_html(sprintf(__('MaxMind\'s licence doesn\'t allow an outdated database to be used for more than %d days after a newer one is released, so the plugin will delete it then. Check the last error in the settings, then update the database.', 'honeill-visitor-country-detection'), HONEILL_VISITOR_COUNTRY_DETECTION_MAX_AGE_DAYS)) . '</p>';
    } elseif (($errors = Honeill_Visitor_Country_Detection_Logger::count_since(Honeill_Visitor_Country_Detection_Logger::ERROR, time() - DAY_IN_SECONDS)) > 0) {
        $result['status'] = 'recommended';
        /* translators: %d: number of errors. */
        $result['label'] = sprintf(_n('Visitor country detection logged %d error in the last 24 hours', 'Visitor country detection logged %d errors in the last 24 hours', $errors, 'honeill-visitor-country-detection'), $errors);
        $result['description'] = '<p>' . esc_html__('Lookups are still working, but something went wrong recently. The log explains what happened and what to do.', 'honeill-visitor-country-detection') . '</p>';
        $result['actions'] = '<p><a href="' . esc_url(add_query_arg('tab', 'logs', honeill_visitor_country_detection_settings_url())) . '">' . esc_html__('Open the log', 'honeill-visitor-country-detection') . '</a></p>';
    }

    return $result;
}

/* ---------------------------------------------------------------------------
 * Test lookup (settings screen)
 * ------------------------------------------------------------------------- */

add_action('admin_post_honeill_visitor_country_detection_lookup', 'honeill_visitor_country_detection_handle_lookup');
function honeill_visitor_country_detection_handle_lookup() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to do this.', 'honeill-visitor-country-detection'));
    }
    check_admin_referer('honeill_visitor_country_detection_lookup');

    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above
    $ip = isset($_POST['ip']) ? trim(sanitize_text_field(wp_unslash($_POST['ip']))) : '';

    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        $notice = array('type' => 'error', 'msg' => __('That isn\'t a valid IPv4 or IPv6 address.', 'honeill-visitor-country-detection'));
    } elseif (!honeill_visitor_country_detection_reader()) {
        $notice = array('type' => 'warning', 'msg' => __('No usable database is installed, so nothing can be looked up yet.', 'honeill-visitor-country-detection'));
    } else {
        $found = honeill_visitor_country_detection_lookup($ip);
        $notice = array(
            'type' => $found['country'] !== '' ? 'success' : 'warning',
            'msg'  => $found['country'] !== ''
                /* translators: 1: IP address, 2: country code, 3: continent code, 4: "yes" or "no". */
                ? sprintf(__('%1$s: country %2$s, continent %3$s, in the EU: %4$s.', 'honeill-visitor-country-detection'), $ip, $found['country'], $found['continent'] !== '' ? $found['continent'] : '—', $found['in_eu'] ? __('yes', 'honeill-visitor-country-detection') : __('no', 'honeill-visitor-country-detection'))
                /* translators: %s: IP address. */
                : sprintf(__('%s isn\'t in the database (private, reserved or unallocated addresses never are).', 'honeill-visitor-country-detection'), $ip),
        );
    }

    honeill_visitor_country_detection_set_notice($notice);
    wp_safe_redirect(honeill_visitor_country_detection_settings_url());
    exit;
}

/* ---------------------------------------------------------------------------
 * WP-CLI: wp honeill-country update|status|lookup
 * ------------------------------------------------------------------------- */

if (defined('WP_CLI') && WP_CLI) {
    /**
     * Manage the visitor country database and look addresses up.
     */
    final class Honeill_Visitor_Country_Detection_CLI
    {
        /**
         * Download the newest GeoLite2 country database now.
         *
         * @param array<int,string>    $args
         * @param array<string,string> $assoc
         */
        public function update($args, $assoc): void
        {
            $result = honeill_visitor_country_detection_update_database();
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
            $age = honeill_visitor_country_detection_db_age_days();
            $next = wp_next_scheduled('honeill_visitor_country_detection_refresh');
            $error = honeill_visitor_country_detection_get('last_error', array());
            $rows = array(
                array('item' => 'licence key', 'value' => honeill_visitor_country_detection_license_key() !== '' ? 'set' : 'not set'),
                array('item' => 'account ID', 'value' => honeill_visitor_country_detection_account_id() !== '' ? 'set' : 'not set'),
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
            if (!honeill_visitor_country_detection_reader()) {
                WP_CLI::error('No usable database is installed. Run: wp honeill-country update');
            }
            $found = honeill_visitor_country_detection_lookup($ip);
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
                Honeill_Visitor_Country_Detection_Logger::clear();
                WP_CLI::success('Log cleared.');
                return;
            }
            $names = array(1 => 'error', 2 => 'warning', 3 => 'info', 4 => 'debug');
            $rows = array();
            foreach (Honeill_Visitor_Country_Detection_Logger::entries(Honeill_Visitor_Country_Detection_Logger::DEBUG, max(1, (int) ($assoc['limit'] ?? 50))) as $row) {
                $rows[] = array('time' => $row->logged_at, 'level' => $names[(int) $row->level] ?? '', 'code' => $row->code, 'message' => $row->message, 'context' => $row->context);
            }
            WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, array('time', 'level', 'code', 'message', 'context'));
        }
    }

    WP_CLI::add_command('honeill-country', 'Honeill_Visitor_Country_Detection_CLI');
}

/* ---------------------------------------------------------------------------
 * Settings screen (Settings → Honeill Visitor Country Detection)
 * ------------------------------------------------------------------------- */

add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'honeill_visitor_country_detection_action_links');
function honeill_visitor_country_detection_action_links($links) {
    array_unshift($links, '<a href="' . esc_url(honeill_visitor_country_detection_settings_url()) . '">' . esc_html__('Settings', 'honeill-visitor-country-detection') . '</a>');
    return $links;
}

add_action('admin_menu', 'honeill_visitor_country_detection_menu');
function honeill_visitor_country_detection_menu() {
    add_options_page(
        __('Honeill Visitor Country Detection', 'honeill-visitor-country-detection'),
        __('Honeill Visitor Country Detection', 'honeill-visitor-country-detection'),
        'manage_options',
        'honeill-visitor-country-detection',
        'honeill_visitor_country_detection_settings_page'
    );
}

add_action('admin_enqueue_scripts', 'honeill_visitor_country_detection_admin_assets');
function honeill_visitor_country_detection_admin_assets($hook) {
    if ($hook !== 'settings_page_honeill-visitor-country-detection') {
        return;
    }
    wp_register_style('honeill-visitor-country-detection', false, array(), HONEILL_VISITOR_COUNTRY_DETECTION_VERSION);
    wp_enqueue_style('honeill-visitor-country-detection');
    wp_add_inline_style('honeill-visitor-country-detection', '.honeill-vcd-actions,.honeill-vcd-inline{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:12px 0 16px}.honeill-vcd-actions form,.honeill-vcd-inline form{display:inline;margin:0}.honeill-vcd-actions .submit,.honeill-vcd-inline .submit{margin:0;padding:0}.honeill-vcd-code{background:#fff;border:1px solid #dcdcde;border-radius:4px;padding:12px 16px;margin:8px 0 20px;max-width:960px;overflow-x:auto;line-height:1.6}.honeill-vcd-code code{display:block;background:none;padding:0;margin:0;font-size:13px;white-space:pre}.honeill-vcd-commands code{margin-right:4px}.honeill-vcd-section{margin-top:28px}.honeill-vcd-busy{margin:0 0 16px;font-weight:600}.honeill-vcd-busy:empty{margin:0}');
    wp_register_script('honeill-visitor-country-detection', '', array(), HONEILL_VISITOR_COUNTRY_DETECTION_VERSION, true);
    wp_enqueue_script('honeill-visitor-country-detection');
    wp_add_inline_script('honeill-visitor-country-detection', "document.addEventListener('submit',function(e){var f=e.target;if(!f||!f.getAttribute){return;}if(f.getAttribute('data-confirm')&&!window.confirm(f.getAttribute('data-confirm'))){e.preventDefault();return;}var m=f.getAttribute('data-busy');if(!m){return;}if(f.getAttribute('data-sent')){e.preventDefault();return;}f.setAttribute('data-sent','1');var s=document.getElementById('honeill-vcd-busy');if(s){s.textContent=m;}var b=f.querySelector('[type=submit]');if(b){b.setAttribute('aria-disabled','true');b.classList.add('disabled');}});window.addEventListener('pageshow',function(e){if(!e.persisted){return;}document.querySelectorAll('form[data-sent]').forEach(function(f){f.removeAttribute('data-sent');var b=f.querySelector('[type=submit]');if(b){b.removeAttribute('aria-disabled');b.classList.remove('disabled');}});var s=document.getElementById('honeill-vcd-busy');if(s){s.textContent='';}});"
        . "document.addEventListener('click',function(e){var b=e.target.closest&&e.target.closest('[data-copy]');if(!b){return;}var t=document.getElementById(b.getAttribute('data-copy'));var s=b.parentNode.querySelector('.honeill-vcd-copied');var done=function(){if(s){s.textContent=" . wp_json_encode(__('Copied.', 'honeill-visitor-country-detection')) . ";}};if(navigator.clipboard){navigator.clipboard.writeText(t.value).then(done);}else{t.select();document.execCommand('copy');done();}});");
}

function honeill_visitor_country_detection_settings_url() {
    return admin_url('options-general.php?page=honeill-visitor-country-detection');
}

/** Stash a one-shot admin notice (true = success, WP_Error = failure, 'saved' = info). */
function honeill_visitor_country_detection_set_notice($result) {
    if ($result === true) {
        $notice = array('type' => 'success', 'msg' => __('Database downloaded and updated successfully.', 'honeill-visitor-country-detection'));
    } elseif (is_wp_error($result)) {
        $notice = array('type' => 'error', 'msg' => $result->get_error_message());
    } elseif ($result === 'removed') {
        $notice = array('type' => 'info', 'msg' => __('Licence key removed. The downloaded database was deleted too, as MaxMind\'s licence requires.', 'honeill-visitor-country-detection'));
    } elseif (is_array($result)) {
        $notice = $result;
    } else {
        $notice = array('type' => 'info', 'msg' => __('Settings saved.', 'honeill-visitor-country-detection'));
    }
    set_transient('honeill_visitor_country_detection_notice_' . get_current_user_id(), $notice, MINUTE_IN_SECONDS);
}

/** Whether pages that read the country in PHP are kept out of page caches (an opt-in setting, filterable). */
function honeill_visitor_country_detection_prevents_page_cache() {
    return (bool) apply_filters('honeill_visitor_country_detection_prevent_page_cache', get_option('honeill_visitor_country_detection_no_page_cache', '') === '1');
}

add_action('admin_post_honeill_visitor_country_detection_cache', 'honeill_visitor_country_detection_handle_cache');
function honeill_visitor_country_detection_handle_cache() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to do this.', 'honeill-visitor-country-detection'));
    }
    check_admin_referer('honeill_visitor_country_detection_cache');
    update_option('honeill_visitor_country_detection_no_page_cache', isset($_POST['no_page_cache']) ? '1' : '', true); // read on front-end requests
    honeill_visitor_country_detection_set_notice('saved');
    wp_safe_redirect(honeill_visitor_country_detection_settings_url());
    exit;
}

/** A MaxMind licence key: letters, numbers and underscores (40 characters today, 16 for older keys). Empty means "keep the saved key". */
function honeill_visitor_country_detection_valid_key($key) {
    return $key === '' || (bool) preg_match('/^[A-Za-z0-9_]{16,64}$/', (string) $key);
}

add_action('admin_post_honeill_visitor_country_detection_save', 'honeill_visitor_country_detection_handle_save');
function honeill_visitor_country_detection_handle_save() {
    if (!current_user_can(honeill_visitor_country_detection_licence_cap())) {
        wp_die(esc_html__('You do not have permission to do this.', 'honeill-visitor-country-detection'));
    }
    check_admin_referer('honeill_visitor_country_detection_save');

    // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified by check_admin_referer() above
    $submitted = isset($_POST['honeill_visitor_country_detection_license_key']) ? trim(sanitize_text_field(wp_unslash($_POST['honeill_visitor_country_detection_license_key']))) : '';
    $raw_id = isset($_POST['honeill_visitor_country_detection_account_id']) ? trim(sanitize_text_field(wp_unslash($_POST['honeill_visitor_country_detection_account_id']))) : null;
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    // Something other than a MaxMind key or account ID (for example a login a browser filled in) is never saved or sent on.
    if (!honeill_visitor_country_detection_valid_key($submitted) || ($raw_id !== null && $raw_id !== '' && !ctype_digit(str_replace(' ', '', $raw_id)))) {
        honeill_visitor_country_detection_set_notice(array('type' => 'error', 'msg' => __('That doesn\'t look like a MaxMind account ID and licence key, so nothing was saved. The account ID is a number, and the licence key is letters, numbers and underscores. If your browser filled the fields in, clear them and paste the details from your MaxMind account.', 'honeill-visitor-country-detection')));
        wp_safe_redirect(honeill_visitor_country_detection_settings_url());
        exit;
    }
    $account_id = $raw_id !== null ? preg_replace('/\D/', '', $raw_id) : null;

    if ($account_id !== null) {
        honeill_visitor_country_detection_set('account_id', $account_id, false);
    }

    if ($submitted !== '') {
        honeill_visitor_country_detection_set('license_key', $submitted, false);
    }

    if (honeill_visitor_country_detection_license_key() !== '' && ($submitted !== '' || $account_id !== null)) {
        honeill_visitor_country_detection_maybe_schedule();
        honeill_visitor_country_detection_set_notice(honeill_visitor_country_detection_update_database()); // pull the DB right now
    } else {
        // Key left blank and nothing else to try — keep the existing key untouched (write-only field).
        honeill_visitor_country_detection_set_notice('saved');
    }

    wp_safe_redirect(honeill_visitor_country_detection_settings_url());
    exit;
}

add_action('admin_post_honeill_visitor_country_detection_remove', 'honeill_visitor_country_detection_handle_remove');
function honeill_visitor_country_detection_handle_remove() {
    if (!current_user_can(honeill_visitor_country_detection_licence_cap())) {
        wp_die(esc_html__('You do not have permission to do this.', 'honeill-visitor-country-detection'));
    }
    check_admin_referer('honeill_visitor_country_detection_remove');

    honeill_visitor_country_detection_delete('license_key');
    wp_clear_scheduled_hook('honeill_visitor_country_detection_refresh');
    wp_clear_scheduled_hook('honeill_visitor_country_detection_switch');
    // Without a licence there's no right to keep MaxMind's data, so the database goes too.
    honeill_visitor_country_detection_delete_database();
    honeill_visitor_country_detection_delete('last_error');
    honeill_visitor_country_detection_set_notice('removed');

    wp_safe_redirect(honeill_visitor_country_detection_settings_url());
    exit;
}

add_action('admin_post_honeill_visitor_country_detection_log', 'honeill_visitor_country_detection_handle_log');
function honeill_visitor_country_detection_handle_log() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to do this.', 'honeill-visitor-country-detection'));
    }
    check_admin_referer('honeill_visitor_country_detection_log', isset($_POST['_honeill_visitor_country_detection_clear_nonce']) ? '_honeill_visitor_country_detection_clear_nonce' : '_honeill_visitor_country_detection_level_nonce');

    // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above
    if (isset($_POST['clear'])) {
        Honeill_Visitor_Country_Detection_Logger::clear();
        honeill_visitor_country_detection_set_notice(array('type' => 'success', 'msg' => __('Log cleared.', 'honeill-visitor-country-detection')));
    } else {
        Honeill_Visitor_Country_Detection_Logger::set_level(isset($_POST['level']) ? absint($_POST['level']) : Honeill_Visitor_Country_Detection_Logger::WARNING);
        honeill_visitor_country_detection_set_notice(array('type' => 'success', 'msg' => __('Logging level saved.', 'honeill-visitor-country-detection')));
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    wp_safe_redirect(add_query_arg('tab', 'logs', honeill_visitor_country_detection_settings_url()));
    exit;
}

add_action('admin_post_honeill_visitor_country_detection_update', 'honeill_visitor_country_detection_handle_update');
function honeill_visitor_country_detection_handle_update() {
    if (!current_user_can(honeill_visitor_country_detection_licence_cap())) {
        wp_die(esc_html__('You do not have permission to do this.', 'honeill-visitor-country-detection'));
    }
    check_admin_referer('honeill_visitor_country_detection_update');

    honeill_visitor_country_detection_set_notice(honeill_visitor_country_detection_update_database());
    wp_safe_redirect(honeill_visitor_country_detection_settings_url());
    exit;
}

function honeill_visitor_country_detection_settings_page() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to access this page.', 'honeill-visitor-country-detection'));
    }

    $key         = honeill_visitor_country_detection_license_key();
    $account_id  = honeill_visitor_country_detection_account_id();
    $by_const    = defined('HONEILL_VISITOR_COUNTRY_DETECTION_LICENSE_KEY') && HONEILL_VISITOR_COUNTRY_DETECTION_LICENSE_KEY;
    $id_by_const = defined('HONEILL_VISITOR_COUNTRY_DETECTION_ACCOUNT_ID') && HONEILL_VISITOR_COUNTRY_DETECTION_ACCOUNT_ID;
    $db          = honeill_visitor_country_detection_db_path();
    $has_db      = is_readable($db);
    $updated     = (int) honeill_visitor_country_detection_get('last_updated', 0);
    $last_error  = honeill_visitor_country_detection_get('last_error', array());
    $next        = wp_next_scheduled('honeill_visitor_country_detection_refresh');
    $network     = honeill_visitor_country_detection_network_wide();
    $can_licence = current_user_can(honeill_visitor_country_detection_licence_cap());

    $notice = get_transient('honeill_visitor_country_detection_notice_' . get_current_user_id());
    if ($notice) {
        delete_transient('honeill_visitor_country_detection_notice_' . get_current_user_id());
    }

    $tabs = honeill_visitor_country_detection_settings_tabs();
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only tab switch, checked against the known tabs
    $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'settings';
    if (!isset($tabs[$tab])) {
        $tab = 'settings';
    }

    echo '<div class="wrap">';
    echo '<h1>' . esc_html__('Honeill Visitor Country Detection', 'honeill-visitor-country-detection') . '</h1>';
    echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__('Secondary menu', 'honeill-visitor-country-detection') . '">';
    foreach ($tabs as $slug => $label) {
        $url = $slug === 'settings' ? honeill_visitor_country_detection_settings_url() : add_query_arg('tab', $slug, honeill_visitor_country_detection_settings_url());
        $current = $tab === $slug;
        echo '<a href="' . esc_url($url) . '" class="nav-tab' . ($current ? ' nav-tab-active' : '') . '"' . ($current ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
    }
    echo '</nav>';

    if (is_array($notice)) {
        printf(
            '<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
            esc_attr($notice['type']),
            esc_html($notice['msg'])
        );
    }

    if ($tab === 'logs') {
        honeill_visitor_country_detection_logs_tab();
        /** Add-ons show their own log section below this plugin's. */
        do_action('honeill_visitor_country_detection_logs_tab_after');
        echo '</div>';
        return;
    }
    if ($tab !== 'settings') {
        /** An add-on's tab (see honeill_visitor_country_detection_settings_tabs()). */
        do_action('honeill_visitor_country_detection_settings_tab_' . $tab);
        echo '</div>';
        return;
    }

    $age = honeill_visitor_country_detection_db_age_days();
    if ($age !== null && $age > HONEILL_VISITOR_COUNTRY_DETECTION_WARN_AGE_DAYS) {
        /* translators: 1: age of the database in days, 2: the limit in days. */
        echo '<div class="notice notice-error"><p>' . esc_html(sprintf(__('The database hasn\'t been updated for %1$d days. MaxMind\'s licence doesn\'t allow an outdated database to be kept for more than %2$d days after a newer one is released, so it will be deleted then. Check "Last update failed" below and fix the problem, then click "Update database now".', 'honeill-visitor-country-detection'), $age, HONEILL_VISITOR_COUNTRY_DETECTION_MAX_AGE_DAYS)) . '</p></div>';
    }

    if ($can_licence && $key !== '' && $account_id === '') {
        echo '<div class="notice notice-warning"><p>' . esc_html__('Add your MaxMind account ID below. Without it the plugin uses MaxMind\'s older download method, which sends the licence key in the URL and may stop working.', 'honeill-visitor-country-detection') . '</p></div>';
    }

    if ($network) {
        echo '<p>' . esc_html__('This plugin is network-activated, so every site on the network shares one MaxMind licence and one database, kept up to date from the main site.', 'honeill-visitor-country-detection') . ($can_licence ? '' : ' ' . esc_html__('Only a network administrator can change the licence or update the database.', 'honeill-visitor-country-detection')) . '</p>';
    }
    if ($can_licence) {
        honeill_visitor_country_detection_licence_forms($key, $account_id, $by_const, $id_by_const);
    }

    // Status table.
    echo '<h2>' . esc_html__('Status', 'honeill-visitor-country-detection') . '</h2>';
    echo '<table class="widefat striped" style="max-width:640px"><caption class="screen-reader-text">' . esc_html__('Status', 'honeill-visitor-country-detection') . '</caption><tbody>';

    honeill_visitor_country_detection_status_row(
        __('Account ID', 'honeill-visitor-country-detection'),
        $account_id !== '' ? __('Set', 'honeill-visitor-country-detection') : __('Not set (using the older download method)', 'honeill-visitor-country-detection')
    );
    honeill_visitor_country_detection_status_row(
        __('Licence key', 'honeill-visitor-country-detection'),
        $key !== '' ? __('Set', 'honeill-visitor-country-detection') : __('Not set', 'honeill-visitor-country-detection')
    );

    if ($has_db) {
        $size = size_format((int) filesize($db));
        /* translators: 1: file size, 2: age in days. */
        honeill_visitor_country_detection_status_row(__('Database', 'honeill-visitor-country-detection'), sprintf(_n('Installed (%1$s, MaxMind data %2$d day old)', 'Installed (%1$s, MaxMind data %2$d days old)', (int) $age, 'honeill-visitor-country-detection'), $size, (int) $age));
        $when = $updated ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $updated) : '';
        if ($when) {
            honeill_visitor_country_detection_status_row(__('Last updated', 'honeill-visitor-country-detection'), $when);
        }
    } else {
        honeill_visitor_country_detection_status_row(__('Database', 'honeill-visitor-country-detection'), __('Not downloaded yet', 'honeill-visitor-country-detection'));
    }

    if (is_array($last_error) && !empty($last_error['message'])) {
        honeill_visitor_country_detection_status_row(
            __('Last update failed', 'honeill-visitor-country-detection'),
            wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $last_error['time']) . ' — ' . $last_error['message']
        );
    }

    honeill_visitor_country_detection_status_row(
        __('Next automatic update', 'honeill-visitor-country-detection'),
        $next ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $next) : __('Not scheduled', 'honeill-visitor-country-detection')
    );
    if ($network) {
        honeill_visitor_country_detection_status_row(__('Shared across the network', 'honeill-visitor-country-detection'), __('Yes, updated from the main site', 'honeill-visitor-country-detection'));
    }
    honeill_visitor_country_detection_status_row(
        __('zlib extension', 'honeill-visitor-country-detection'),
        function_exists('gzopen') ? __('Available', 'honeill-visitor-country-detection') : __('Missing (downloads will fail)', 'honeill-visitor-country-detection')
    );
    honeill_visitor_country_detection_status_row(
        __('Reader library', 'honeill-visitor-country-detection'),
        class_exists('MaxMind\\Db\\Reader') ? __('Loaded', 'honeill-visitor-country-detection') : __('Missing', 'honeill-visitor-country-detection')
    );

    echo '</tbody></table>';

    // What the plugin sees for this request, and a test box.
    $visitor = honeill_visitor_country_detection_visitor();
    $resolved = honeill_visitor_country_detection_resolve();
    echo '<h2>' . esc_html__('Check it works', 'honeill-visitor-country-detection') . '</h2>';
    echo '<table class="widefat striped" style="max-width:640px"><caption class="screen-reader-text">' . esc_html__('Your detected location', 'honeill-visitor-country-detection') . '</caption><tbody>';
    honeill_visitor_country_detection_status_row(__('Your IP address', 'honeill-visitor-country-detection'), $resolved['ip'] !== '' ? $resolved['ip'] : __('Not detected', 'honeill-visitor-country-detection'));
    honeill_visitor_country_detection_status_row(__('Your country', 'honeill-visitor-country-detection'), $visitor['country'] !== '' ? $visitor['country'] . ($resolved['cloudflare'] ? ' ' . __('(from Cloudflare)', 'honeill-visitor-country-detection') : '') : __('Unknown (a private or local address, or no database yet)', 'honeill-visitor-country-detection'));
    honeill_visitor_country_detection_status_row(__('Your continent', 'honeill-visitor-country-detection'), $visitor['continent'] !== '' ? $visitor['continent'] : '—');
    honeill_visitor_country_detection_status_row(__('In the EU', 'honeill-visitor-country-detection'), $visitor['country'] === '' ? '—' : ($visitor['in_eu'] ? __('Yes', 'honeill-visitor-country-detection') : __('No', 'honeill-visitor-country-detection')));
    echo '</tbody></table>';

    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="honeill-vcd-inline">';
    honeill_visitor_country_detection_nonce_field('honeill_visitor_country_detection_lookup');
    echo '<input type="hidden" name="action" value="honeill_visitor_country_detection_lookup">';
    echo '<label for="honeill_visitor_country_detection_test_ip">' . esc_html__('Look up any IP address', 'honeill-visitor-country-detection') . '</label>';
    echo '<input id="honeill_visitor_country_detection_test_ip" name="ip" type="text" class="regular-text" inputmode="text" autocomplete="off" placeholder="81.2.69.160">';
    submit_button(__('Look up', 'honeill-visitor-country-detection'), 'secondary', '', false);
    echo '</form>';

    // Developer usage.
    echo '<h2 class="honeill-vcd-section">' . esc_html__('Use it in your code', 'honeill-visitor-country-detection') . '</h2>';
    echo '<p>' . esc_html__('Read the visitor\'s country (ISO 3166-1 alpha-2, e.g. GB), continent and EU membership anywhere in your theme or plugin. If your site uses a page cache, run this where the page isn\'t cached (or use the REST endpoint from JavaScript), otherwise every visitor sees the first visitor\'s result.', 'honeill-visitor-country-detection') . '</p>';
    echo '<pre class="honeill-vcd-code"><code>'
        . esc_html("// e.g. 'GB', 'EU' and true or false\n\$country = apply_filters( 'honeill_visitor_country_detection_country_code', '' );\n\$continent = apply_filters( 'honeill_visitor_country_detection_continent_code', '' );\n\$in_eu = apply_filters( 'honeill_visitor_country_detection_in_eu', false );\n\nif ( \$country === 'GB' ) {\n    // visitor is in the United Kingdom\n}")
        . '</code></pre>';

    echo '<p>' . esc_html__('Or fetch the caller\'s country over the REST API (handy for front-end JavaScript):', 'honeill-visitor-country-detection') . '</p>';
    echo '<pre class="honeill-vcd-code"><code>'
        . esc_html('GET ' . rest_url('honeill-visitor-country-detection/v1/country') . "\n\u{2192} { \"country\": \"GB\", \"continent\": \"EU\", \"in_eu\": false }")
        . '</code></pre>';

    echo '<p>' . esc_html__('Or from the command line (WP-CLI):', 'honeill-visitor-country-detection') . '</p>';
    echo '<pre class="honeill-vcd-code"><code>' . esc_html("wp honeill-country status\nwp honeill-country update\nwp honeill-country lookup 81.2.69.160\nwp honeill-country log") . '</code></pre>';

    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    honeill_visitor_country_detection_nonce_field('honeill_visitor_country_detection_cache');
    echo '<input type="hidden" name="action" value="honeill_visitor_country_detection_cache">';
    echo '<p><label><input type="checkbox" name="no_page_cache" value="1"' . checked(honeill_visitor_country_detection_prevents_page_cache(), true, false) . ' aria-describedby="honeill_visitor_country_detection_cache_help"> ' . esc_html__('Stop pages that read the country in PHP from being page-cached', 'honeill-visitor-country-detection') . '</label></p>';
    echo '<p class="description" id="honeill_visitor_country_detection_cache_help">' . esc_html__('Off by default. Turn it on if your theme shows different content by country in PHP on pages a page cache stores. Those pages are then built for every visit (slower, but always right). Not needed for the blocks, the shortcode or the REST endpoint, which are always safe.', 'honeill-visitor-country-detection') . '</p>';
    submit_button(__('Save', 'honeill-visitor-country-detection'), 'secondary', '', false);
    echo '</form>';

    echo '<h2 class="honeill-vcd-section">' . esc_html__('Usage statistics', 'honeill-visitor-country-detection') . '</h2>';
    Honeill_Visitor_Country_Detection_Telemetry::render_setting();

    echo '<p class="description">' . esc_html__('This product includes GeoLite2 Data created by MaxMind, available from https://www.maxmind.com.', 'honeill-visitor-country-detection') . '</p>';
    echo '</div>';
}

/** Diagnostics tab (slug "logs"): logging level, recent entries, copy for support, clear. */
function honeill_visitor_country_detection_logs_tab() {
    $level = Honeill_Visitor_Country_Detection_Logger::level();
    $setting = get_option('honeill_visitor_country_detection_log_level', array());
    $names = array(1 => __('Error', 'honeill-visitor-country-detection'), 2 => __('Warning', 'honeill-visitor-country-detection'), 3 => __('Info', 'honeill-visitor-country-detection'), 4 => __('Debug', 'honeill-visitor-country-detection'));
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter
    $show = isset($_GET['level']) ? max(1, min(4, absint($_GET['level']))) : 4;

    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    wp_nonce_field('honeill_visitor_country_detection_log', '_honeill_visitor_country_detection_level_nonce');
    echo '<input type="hidden" name="action" value="honeill_visitor_country_detection_log">';
    echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="honeill-vcd-log-level">' . esc_html__('What to record', 'honeill-visitor-country-detection') . '</label></th><td>';
    echo '<select id="honeill-vcd-log-level" name="level">';
    foreach (Honeill_Visitor_Country_Detection_Logger::levels() as $value => $label) {
        echo '<option value="' . esc_attr((string) $value) . '"' . selected($level, $value, false) . '>' . esc_html($label) . '</option>';
    }
    echo '</select>';
    if ($level === Honeill_Visitor_Country_Detection_Logger::DEBUG && !empty($setting['until'])) {
        /* translators: %s: date and time. */
        echo '<p class="description">' . esc_html(sprintf(__('Debug logging switches itself off at %s.', 'honeill-visitor-country-detection'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $setting['until']))) . '</p>';
    } else {
        echo '<p class="description">' . esc_html__('Entries are kept for 30 days (at most 1,000). Licence keys and IP addresses are never recorded.', 'honeill-visitor-country-detection') . '</p>';
    }
    echo '</td></tr></table>';
    submit_button(__('Save', 'honeill-visitor-country-detection'), 'primary', 'submit', false, array('id' => 'honeill-vcd-log-save'));
    echo '</form>';

    echo '<h2>' . esc_html__('Recent entries', 'honeill-visitor-country-detection') . '</h2>';
    echo '<form method="get" class="honeill-vcd-actions"><input type="hidden" name="page" value="honeill-visitor-country-detection"><input type="hidden" name="tab" value="logs">';
    echo '<label for="honeill-vcd-log-show">' . esc_html__('Show', 'honeill-visitor-country-detection') . '</label> <select id="honeill-vcd-log-show" name="level">';
    foreach (array(1 => __('Errors', 'honeill-visitor-country-detection'), 2 => __('Errors and warnings', 'honeill-visitor-country-detection'), 3 => __('Errors, warnings and activity', 'honeill-visitor-country-detection'), 4 => __('Everything', 'honeill-visitor-country-detection')) as $value => $label) {
        echo '<option value="' . esc_attr((string) $value) . '"' . selected($show, $value, false) . '>' . esc_html($label) . '</option>';
    }
    echo '</select> ';
    submit_button(__('Filter', 'honeill-visitor-country-detection'), 'secondary', '', false);
    echo '</form>';

    $entries = Honeill_Visitor_Country_Detection_Logger::entries($show, 200);
    if (!$entries) {
        echo '<p>' . esc_html__('Nothing has been logged yet. Problems with downloads, the licence or lookups will appear here.', 'honeill-visitor-country-detection') . '</p>';
        return;
    }

    echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__('Log entries, newest first', 'honeill-visitor-country-detection') . '</caption>';
    echo '<thead><tr><th scope="col">' . esc_html__('Time', 'honeill-visitor-country-detection') . '</th><th scope="col">' . esc_html__('Level', 'honeill-visitor-country-detection') . '</th><th scope="col">' . esc_html__('Message', 'honeill-visitor-country-detection') . '</th></tr></thead><tbody>';
    foreach ($entries as $row) {
        $time = strtotime($row->logged_at . ' UTC');
        echo '<tr><td>' . esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time ? $time : 0)) . '</td>';
        echo '<td>' . esc_html($names[(int) $row->level] ?? '') . '</td><td>' . esc_html($row->message) . ' <code>' . esc_html($row->code) . '</code>';
        if ($row->context !== '[]' && $row->context !== '') {
            echo '<details><summary>' . esc_html__('Details', 'honeill-visitor-country-detection') . '</summary><pre style="white-space:pre-wrap">' . esc_html((string) wp_json_encode(json_decode($row->context, true), JSON_PRETTY_PRINT)) . '</pre></details>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';

    echo '<h2>' . esc_html__('Copy for support', 'honeill-visitor-country-detection') . '</h2>';
    echo '<p><label for="honeill-vcd-log-export">' . esc_html__('The log as plain text, with secrets already removed.', 'honeill-visitor-country-detection') . '</label></p>';
    echo '<textarea id="honeill-vcd-log-export" class="large-text code" rows="8" readonly>' . esc_textarea('Honeill Visitor Country Detection ' . HONEILL_VISITOR_COUNTRY_DETECTION_VERSION . ', WordPress ' . get_bloginfo('version') . ', PHP ' . PHP_VERSION . "\n" . Honeill_Visitor_Country_Detection_Logger::export()) . '</textarea>';
    echo '<div class="honeill-vcd-actions"><button type="button" class="button" data-copy="honeill-vcd-log-export">' . esc_html__('Copy to clipboard', 'honeill-visitor-country-detection') . '</button><span role="status" class="honeill-vcd-copied"></span>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr__('Delete every log entry?', 'honeill-visitor-country-detection') . '">';
    wp_nonce_field('honeill_visitor_country_detection_log', '_honeill_visitor_country_detection_clear_nonce');
    echo '<input type="hidden" name="action" value="honeill_visitor_country_detection_log"><input type="hidden" name="clear" value="1">';
    submit_button(__('Clear log', 'honeill-visitor-country-detection'), 'delete', 'submit', false, array('id' => 'honeill-vcd-log-clear'));
    echo '</form></div>';
}

/**
 * Tabs on the settings screen, slug => label. Add-ons add theirs with the
 * `honeill_visitor_country_detection_settings_tabs` filter and render it on the
 * `honeill_visitor_country_detection_settings_tab_{slug}` action, so everything to do with visitor
 * location stays on one screen. Settings is always first and Diagnostics always last.
 *
 * @return array<string,string>
 */
function honeill_visitor_country_detection_settings_tabs() {
    $extra = (array) apply_filters('honeill_visitor_country_detection_settings_tabs', array());
    $tabs = array('settings' => __('Settings', 'honeill-visitor-country-detection'));
    foreach ($extra as $slug => $label) {
        $slug = sanitize_key((string) $slug);
        if ($slug !== '' && !in_array($slug, array('settings', 'logs'), true) && is_string($label)) {
            $tabs[$slug] = $label;
        }
    }
    $tabs['logs'] = __('Diagnostics', 'honeill-visitor-country-detection');
    return $tabs;
}

/** A nonce field without the id wp_nonce_field() gives it, so the forms on one screen don't repeat an id. */
function honeill_visitor_country_detection_nonce_field($action) {
    echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce($action)) . '">';
}

/** One status row. $value is escaped here unless $raw (caller already escaped HTML in it). */
function honeill_visitor_country_detection_status_row($label, $value, $raw = false) {
    echo '<tr><th scope="row" style="width:200px">' . esc_html($label) . '</th><td>' . ($raw ? wp_kses_post($value) : esc_html($value)) . '</td></tr>';
}

/** The licence fields and the update and remove buttons, for whoever may change them. */
function honeill_visitor_country_detection_licence_forms($key, $account_id, $by_const, $id_by_const) {
    // Intro + how to get a key.
    echo '<p>' . esc_html__('Enter your MaxMind account ID and licence key. The plugin downloads the GeoLite2 country database immediately and refreshes it automatically every week — you never download or upload anything by hand.', 'honeill-visitor-country-detection') . '</p>';
    echo '<p>' . wp_kses_post(sprintf(
        /* translators: 1: URL to MaxMind sign-up page, 2: "(opens in a new tab)". */
        __('No key yet? Create a free MaxMind account, then generate a licence key under Account → Manage License Keys (your account ID is shown on the same page): <a href="%1$s" target="_blank" rel="noopener">maxmind.com<span class="screen-reader-text"> %2$s</span></a>.', 'honeill-visitor-country-detection'),
        'https://www.maxmind.com/en/geolite2/signup',
        /* translators: Hidden accessibility text. */
        esc_html__('(opens in a new tab)', 'honeill-visitor-country-detection')
    )) . '</p>';

    $busy = __('Downloading the database. This can take a minute…', 'honeill-visitor-country-detection');

    // Credentials form.
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-busy="' . esc_attr($busy) . '">';
    honeill_visitor_country_detection_nonce_field('honeill_visitor_country_detection_save');
    echo '<input type="hidden" name="action" value="honeill_visitor_country_detection_save">';
    echo '<table class="form-table" role="presentation">';

    echo '<tr><th scope="row"><label for="honeill_visitor_country_detection_account_id">' . esc_html__('MaxMind account ID', 'honeill-visitor-country-detection') . '</label></th><td>';
    if ($id_by_const) {
        echo '<p><code>' . esc_html__('Set via the HONEILL_VISITOR_COUNTRY_DETECTION_ACCOUNT_ID constant in wp-config.php.', 'honeill-visitor-country-detection') . '</code></p>';
    } else {
        echo '<input name="honeill_visitor_country_detection_account_id" id="honeill_visitor_country_detection_account_id" type="text" inputmode="numeric" class="regular-text" autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" aria-describedby="honeill_visitor_country_detection_account_id_help" value="' . esc_attr($account_id) . '">';
        echo '<p class="description" id="honeill_visitor_country_detection_account_id_help">' . esc_html__('Numbers only, from your MaxMind account page.', 'honeill-visitor-country-detection') . '</p>';
    }
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="honeill_visitor_country_detection_license_key">' . esc_html__('MaxMind licence key', 'honeill-visitor-country-detection') . '</label></th><td>';
    if ($by_const) {
        echo '<p><code>' . esc_html__('Set via the HONEILL_VISITOR_COUNTRY_DETECTION_LICENSE_KEY constant in wp-config.php.', 'honeill-visitor-country-detection') . '</code></p>';
    } else {
        $has_key = $key !== '';
        // Write-only: never render the saved key back to the browser; show a masked hint only.
        $placeholder = $has_key ? '••••••••' . substr($key, -4) : '';
        echo '<input name="honeill_visitor_country_detection_license_key" id="honeill_visitor_country_detection_license_key" type="password" class="regular-text" autocomplete="new-password" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" spellcheck="false" aria-describedby="honeill_visitor_country_detection_license_key_help" value="" placeholder="' . esc_attr($placeholder) . '">';
        // Browsers and password managers must never fill this with a WordPress login (it is sent to MaxMind).
        if ($has_key) {
            echo '<p class="description" id="honeill_visitor_country_detection_license_key_help">' . esc_html__('A key is saved. Leave blank to keep it, or paste a new key to replace it.', 'honeill-visitor-country-detection') . '</p>';
        } else {
            echo '<p class="description" id="honeill_visitor_country_detection_license_key_help">' . esc_html__('Saving a key downloads the database right away.', 'honeill-visitor-country-detection') . '</p>';
        }
    }
    echo '</td></tr></table>';
    if (!$by_const || !$id_by_const) {
        submit_button(__('Save & download database', 'honeill-visitor-country-detection'));
    }
    echo '</form>';

    // Manual refresh + remove buttons.
    if ($key !== '') {
        echo '<div class="honeill-vcd-actions">';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline" data-busy="' . esc_attr($busy) . '">';
        honeill_visitor_country_detection_nonce_field('honeill_visitor_country_detection_update');
        echo '<input type="hidden" name="action" value="honeill_visitor_country_detection_update">';
        submit_button(__('Update database now', 'honeill-visitor-country-detection'), 'secondary', '', false);
        echo '</form>';

        if (!$by_const) {
            echo ' <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline" data-confirm="' . esc_attr__('Remove the licence key? The downloaded database is deleted too, because MaxMind\'s licence doesn\'t allow keeping it without one.', 'honeill-visitor-country-detection') . '">';
            honeill_visitor_country_detection_nonce_field('honeill_visitor_country_detection_remove');
            echo '<input type="hidden" name="action" value="honeill_visitor_country_detection_remove">';
            submit_button(__('Remove key and delete the database', 'honeill-visitor-country-detection'), 'delete', '', false);
            echo '</form>';
        }

        echo '</div>';
    }
    echo '<p role="status" id="honeill-vcd-busy" class="honeill-vcd-busy"></p>';
}
