<?php
/**
 * Finding the visitor: their IP address behind proxies and Cloudflare, the database reader, the country,
 * continent and EU answers behind the public filters, and the sampled lookup count for usage statistics.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Cloudflare's published edge ranges (cloudflare.com/ips; unchanged since 28 Sep 2023, checked 10 Dec 2026). Requests
 * relayed by one of these carry the real visitor in X-Forwarded-For and a trustworthy
 * CF-IPCountry header.
 */
function honeill_vcd_cloudflare_ranges() {
    return array(
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    );
}

/** True when $ip (v4 or v6) falls inside any of the CIDR $ranges. */
function honeill_vcd_ip_in_ranges($ip, array $ranges) {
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
 * `honeill_vcd_trusted_proxies` filter (CIDR strings). The first hop that
 * isn't trusted is the visitor; anything further left is unverifiable and ignored.
 *
 * Returns array( 'ip' => string, 'cloudflare' => bool ) — cloudflare is true when the request
 * genuinely passed through Cloudflare's edge, which makes its CF-IPCountry header trustworthy.
 *
 * Remembered for the rest of the request from `init` on: until then the theme may still name a proxy to trust.
 */
function honeill_vcd_resolve() {
    static $resolved = null;

    if ($resolved !== null) {
        return $resolved;
    }

    $resolved = array('ip' => '', 'cloudflare' => false); // what a callback on the filter gets if it asks in turn
    $answer = honeill_vcd_read_chain();
    $resolved = did_action('init') ? $answer : null;

    return $answer;
}

/** The answer of honeill_vcd_resolve(), worked out from this request. */
function honeill_vcd_read_chain() {
    $resolved = array('ip' => '', 'cloudflare' => false);
    $remote = isset($_SERVER['REMOTE_ADDR']) ? trim(sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))) : '';

    if (!filter_var($remote, FILTER_VALIDATE_IP)) {
        return $resolved;
    }

    $chain = array();
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $chain = array_map('honeill_vcd_normalise_hop', explode(',', sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR']))));
    }
    $chain[] = $remote;

    $cloudflare = honeill_vcd_cloudflare_ranges();
    $trusted = array_filter((array) apply_filters('honeill_vcd_trusted_proxies', array()), 'is_string');

    for ($i = count($chain) - 1; $i >= 0; $i--) {
        $hop = $chain[$i];

        if (!filter_var($hop, FILTER_VALIDATE_IP)) {
            break; // garbage in the chain — nothing to its left can be trusted
        }
        if (!filter_var($hop, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            continue; // the host's own proxy
        }
        if (honeill_vcd_ip_in_ranges($hop, $cloudflare)) {
            $resolved['cloudflare'] = true;
            continue;
        }
        if ($trusted && honeill_vcd_ip_in_ranges($hop, $trusted)) {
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
function honeill_vcd_normalise_hop($hop) {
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
 * Real visitor IP (see honeill_vcd_resolve()). Region-only — do NOT use
 * for auth/security. Override with the `honeill_vcd_client_ip` filter.
 */
function honeill_vcd_client_ip() {
    $resolved = honeill_vcd_resolve();
    return (string) apply_filters('honeill_vcd_client_ip', $resolved['ip']);
}

/** A downloaded database older than this is past MaxMind's limit and is no longer used (GeoLite EULA §3). */
const HONEILL_VCD_MAX_AGE_DAYS = 30;
/** After this many days without a successful update, the settings screen and Site Health warn. */
const HONEILL_VCD_WARN_AGE_DAYS = 14;

/** The 27 EU member states (ISO 3166-1 alpha-2). Used when the country comes from Cloudflare's header. */
function honeill_vcd_eu_countries() {
    return array('AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE');
}

/**
 * Look one IP address up in the database. Returns array( 'country' => 'GB', 'continent' => 'EU',
 * 'in_eu' => false ), with empty values when the address isn't in the database or no usable
 * database is installed. Never cached, so it suits the settings screen's test box and WP-CLI.
 */
function honeill_vcd_lookup($ip) {
    $result = array('country' => '', 'continent' => '', 'in_eu' => false);
    $reader = honeill_vcd_reader();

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
 * and evicted. Like the address, the answer is remembered for the rest of the request from `init` on.
 */
function honeill_vcd_visitor() {
    static $visitor = null;
    static $counted = false; // one visitor, however often the question is asked before the answer is remembered

    if ($visitor !== null) {
        return $visitor;
    }

    // Asked while plugins are still loading: WordPress loads wp_hash(), which the cache key needs, once they all have.
    // Unknown for now, and nothing is remembered (the proxies to trust may not be known yet either), so the next call starts afresh.
    if (!function_exists('wp_hash')) {
        _doing_it_wrong(__FUNCTION__, 'The visitor\'s country isn\'t known until every plugin has loaded. Ask on the plugins_loaded hook or later.', '1.11.4'); // not translated: translations load later still
        return array('country' => '', 'continent' => '', 'in_eu' => false);
    }

    $visitor = array('country' => '', 'continent' => '', 'in_eu' => false);
    $ip = honeill_vcd_client_ip();
    $looked_up = false;

    // Opt-in: this response now depends on the visitor, so page caches must not store it.
    if (honeill_vcd_prevents_page_cache() && !is_admin()) {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (!headers_sent()) {
            nocache_headers();
        }
    }

    if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        $cache_key = wp_hash($ip, 'nonce');
        $cached = wp_cache_get($cache_key, 'honeill_vcd');
        if (is_array($cached) && isset($cached['country'], $cached['continent'], $cached['in_eu'])) {
            $visitor = $cached;
        } else {
            $visitor = honeill_vcd_lookup($ip);
            $looked_up = !$counted;
            if (honeill_vcd_reader()) { // never cache "unknown" just because no database is installed yet
                wp_cache_set($cache_key, $visitor, 'honeill_vcd', 10 * MINUTE_IN_SECONDS);
            }
            if ($looked_up) {
                Honeill_VCD_Logger::debug('lookup', 'Visitor looked up in the database.', array('found' => $visitor['country'] !== '')); // never the address, or where it is
            }
        }
    }

    $resolved = honeill_vcd_resolve();
    $cloudflare = false;
    if ($resolved['cloudflare'] && !empty($_SERVER['HTTP_CF_IPCOUNTRY'])) {
        $code = strtoupper(sanitize_text_field(wp_unslash($_SERVER['HTTP_CF_IPCOUNTRY'])));
        if (preg_match('/^[A-Z]{2}$/', $code) && !in_array($code, array('XX', 'T1'), true)) {
            $visitor['country'] = $code;
            $visitor['in_eu'] = in_array($code, honeill_vcd_eu_countries(), true);
            $cloudflare = true;
        }
    }
    if ($looked_up) {
        $counted = true;
        honeill_vcd_count_lookup($cloudflare);
    }

    $answer = $visitor;
    if (!did_action('init')) {
        $visitor = null;
    }

    return $answer;
}

/**
 * Roughly how many visitors are located, for the optional feature counts. Sampled: one real lookup
 * in 20 adds 20, so a busy site writes about 20 times less often, and nothing at all is written
 * unless the site agreed to share feature counts. Daily totals, last 8 days only; no IPs or places.
 * When Cloudflare supplied that visitor's country, the day is noted too (the date only), so the
 * counts can say where locations come from.
 */
function honeill_vcd_count_lookup($cloudflare = false) {
    if (wp_rand(1, 20) !== 1 || !Honeill_VCD_Telemetry::shares_counts()) {
        return;
    }
    $days = get_option('honeill_vcd_lookups', array());
    $days = is_array($days) ? $days : array();
    $today = gmdate('Ymd');
    $days[$today] = (int) ($days[$today] ?? 0) + 20;
    ksort($days);
    update_option('honeill_vcd_lookups', array_slice($days, -8, null, true), false);
    if ($cloudflare) {
        update_option('honeill_vcd_cloudflare_day', $today, false);
    }
}

/**
 * Where visitors' countries come from, for the feature counts. Cloudflare's country wins over the
 * database's whenever it is there (honeill_vcd_visitor()), so it is the source if it was used in the
 * last 30 days.
 */
function honeill_vcd_source($cloudflare_day, $has_database) {
    if ($cloudflare_day > gmdate('Ymd', time() - 30 * DAY_IN_SECONDS)) {
        return 'cloudflare';
    }
    return $has_database ? 'maxmind' : 'none';
}

add_filter('honeill_vcd_telemetry_metrics', 'honeill_vcd_telemetry_metrics');
/**
 * The feature counts sent with usage statistics, only when the site agreed to share them.
 *
 * @param array<string,mixed> $metrics
 * @return array<string,mixed>
 */
function honeill_vcd_telemetry_metrics($metrics) {
    $installed = honeill_vcd_installed_edition();
    $updated = (int) honeill_vcd_get('last_updated', 0);
    $since = gmdate('Ymd', time() - 7 * DAY_IN_SECONDS);
    $located = 0;
    foreach ((array) get_option('honeill_vcd_lookups', array()) as $day => $count) {
        if ((string) $day > $since) {
            $located += (int) $count;
        }
    }
    return array_merge((array) $metrics, array(
        'edition' => $installed === 'GeoLite2-City' ? 'city' : 'country',
        'source' => honeill_vcd_source((string) get_option('honeill_vcd_cloudflare_day', ''), (bool) honeill_vcd_reader()),
        'lookups_7d' => $located,
        'database_age_days' => $updated ? (int) floor((time() - $updated) / DAY_IN_SECONDS) : 0,
    ));
}

/**
 * Visitor country (ISO-3166-1 alpha-2), exposed via `honeill_vcd_country_code`.
 * A value already supplied by an earlier callback is kept. Returns '' when undetermined — the
 * caller decides the fallback.
 */
add_filter('honeill_vcd_country_code', 'honeill_vcd_detect_country');
function honeill_vcd_detect_country($cc = '') {
    if (is_string($cc) && $cc !== '') {
        return $cc;
    }
    $visitor = honeill_vcd_visitor();
    return $visitor['country'];
}

/** Visitor continent code (AF, AN, AS, EU, NA, OC, SA) via `honeill_vcd_continent_code`; '' when unknown. */
add_filter('honeill_vcd_continent_code', 'honeill_vcd_detect_continent');
function honeill_vcd_detect_continent($code = '') {
    if (is_string($code) && $code !== '') {
        return $code;
    }
    $visitor = honeill_vcd_visitor();
    return $visitor['continent'];
}

/** Whether the visitor is in an EU member state, via `honeill_vcd_in_eu`. False when unknown. */
add_filter('honeill_vcd_in_eu', 'honeill_vcd_detect_in_eu');
function honeill_vcd_detect_in_eu($in_eu = false) {
    if ($in_eu === true) {
        return true;
    }
    $visitor = honeill_vcd_visitor();
    return (bool) $visitor['in_eu'];
}

/** Age of the installed database in days (from when it was downloaded), or null when there is none. */
function honeill_vcd_db_age_days() {
    $db = honeill_vcd_db_path();
    if (!is_readable($db)) {
        return null;
    }
    // MaxMind's build date, saved at download: a migration, restore or copy resets the file's own date.
    $built = (int) honeill_vcd_get('build_epoch', 0);
    $mtime = (int) filemtime($db);
    $from = $built > 0 ? $built : $mtime;
    return $from > 0 ? max(0, intdiv(time() - $from, DAY_IN_SECONDS)) : null;
}

/**
 * One reader per request (opening it parses the database metadata). False when unavailable,
 * including when the database is older than MaxMind allows.
 */
function honeill_vcd_reader() {
    static $reader = null;

    if ($reader === null) {
        $reader = false;
        $db = honeill_vcd_db_path();
        $age = honeill_vcd_db_age_days();
        if (class_exists('MaxMind\\Db\\Reader') && $age !== null && $age <= HONEILL_VCD_MAX_AGE_DAYS) {
            try {
                $reader = new \MaxMind\Db\Reader($db);
            } catch (\Throwable $e) {
                $reader = false;
                if (!get_transient('honeill_vcd_reader_failed')) {
                    set_transient('honeill_vcd_reader_failed', 1, HOUR_IN_SECONDS);
                    Honeill_VCD_Logger::error('reader_failed', 'The installed database couldn\'t be opened. Click "Update database now" to replace it.', array('exception' => $e->getMessage())); // not translated: it can be noticed before translations load
                }
            }
        }
    }

    return $reader;
}

/** Whether pages that read the country in PHP are kept out of page caches (an opt-in setting, filterable). */
function honeill_vcd_prevents_page_cache() {
    return (bool) apply_filters('honeill_vcd_prevent_page_cache', get_option('honeill_vcd_no_page_cache', '') === '1');
}
