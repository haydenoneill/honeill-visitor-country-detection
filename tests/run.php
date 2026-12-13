<?php
/**
 * Logic checks for the parts of the plugin that don't need a WordPress install.
 * WordPress functions are replaced by small stand-ins below. Run: php tests/run.php
 */

define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('WEEK_IN_SECONDS', 604800);

$GLOBALS['options'] = array();
$GLOBALS['filters'] = array();
function add_action(...$a) {}
function add_filter($hook, $cb) { $GLOBALS['filters'][$hook][] = $cb; }
function plugin_basename($f) { return basename(dirname($f)) . '/' . basename($f); }
function apply_filters($hook, $value, ...$args) { foreach ($GLOBALS['filters'][$hook] ?? array() as $cb) { $value = $cb($value, ...$args); } return $value; }
function remove_all_filters($hook) { unset($GLOBALS['filters'][$hook]); }
function register_activation_hook(...$a) {}
function register_deactivation_hook(...$a) {}
function plugin_dir_path($f) { return __DIR__ . '/missing/'; }
function __($s) { return $s; }
function _n($a, $b, $n) { return $n === 1 ? $a : $b; }
function esc_sql($s) { return $s; }
function sanitize_key($s) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $s)); }
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
function update_option($k, $v) { $GLOBALS['options'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['options'][$k]); return true; }
function get_transient($k) { return $GLOBALS['transients'][$k] ?? false; }
function set_transient($k, $v) { $GLOBALS['transients'][$k] = $v; return true; }
function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_single_event($t, $hook) { $GLOBALS['scheduled'][$hook] = $t; return true; }
function wp_delete_file($f) { if (is_file($f)) { unlink($f); } }
function register_rest_route($ns, $route, $args) { $GLOBALS['routes'][] = $ns . $route; }
final class Fake_WPDB
{
    public $prefix = 'wp_';
    public $rows = array();
    public function insert($table, $data) { $this->rows[] = array('table' => $table) + $data; return 1; }
}
final class WP_REST_Server { const READABLE = "GET"; }
$GLOBALS['wpdb'] = new Fake_WPDB();
$GLOBALS['options']['honeill_visitor_country_detection_log_db'] = '1'; // table "exists": no dbDelta in tests
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function wp_unslash($s) { return $s; }
function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function wp_upload_dir() { return array('basedir' => sys_get_temp_dir() . '/honeill-vcd-test'); }
function trailingslashit($p) { return rtrim($p, '/') . '/'; }
function wp_cache_get() { return false; }
function wp_cache_set() { $GLOBALS['cache_sets'] = ($GLOBALS['cache_sets'] ?? 0) + 1; return true; }
function wp_hash($s) { return hash('sha256', 'salt' . $s); }

function wp_rand($min, $max) { return $GLOBALS['rand'] ?? 1; }

final class Honeill_Visitor_Country_Detection_Telemetry
{
    public static function boot(...$a) {}
    public static function shares_counts() { return $GLOBALS['shares_counts'] ?? false; }
}

$source = file_get_contents(__DIR__ . '/../honeill-visitor-country-detection.php');
$source = str_replace("require_once __DIR__ . '/includes/telemetry.php';", '', $source);
$source = str_replace("require_once __DIR__ . '/includes/logger.php';", "require_once '" . dirname(__DIR__) . "/includes/logger.php';", $source);
eval('?>' . $source);

// resolve_with() below runs this file again in a child process with a given $_SERVER.
if (defined('HONEILL_RESOLVE_ONLY')) {
    echo json_encode(honeill_visitor_country_detection_resolve());
    exit;
}

$failures = 0;
function check(string $name, $actual, $expected): void
{
    global $failures;
    if ($actual === $expected) {
        echo "ok   {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL {$name}\n     expected: " . var_export($expected, true) . "\n     actual:   " . var_export($actual, true) . "\n";
}

// --- CIDR matching. ---------------------------------------------------------------------------
$cf = honeill_visitor_country_detection_cloudflare_ranges();
check('Cloudflare IPv4 edge address matches', honeill_visitor_country_detection_ip_in_ranges('104.16.1.1', $cf), true);
check('Cloudflare IPv6 edge address matches', honeill_visitor_country_detection_ip_in_ranges('2606:4700::1', $cf), true);
check('an ordinary address does not', honeill_visitor_country_detection_ip_in_ranges('81.2.69.160', $cf), false);
check('a /20 boundary is exact', array(honeill_visitor_country_detection_ip_in_ranges('173.245.63.255', array('173.245.48.0/20')), honeill_visitor_country_detection_ip_in_ranges('173.245.64.0', array('173.245.48.0/20'))), array(true, false));
check('a malformed prefix never matches everything', honeill_visitor_country_detection_ip_in_ranges('8.8.8.8', array('0.0.0.0/abc', '0.0.0.0/99')), false);

// --- X-Forwarded-For entries with ports. --------------------------------------------------------
check('IPv4 with port', honeill_visitor_country_detection_normalise_hop(' 203.0.113.7:51234 '), '203.0.113.7');
check('bracketed IPv6 with port', honeill_visitor_country_detection_normalise_hop('[2001:db8::1]:443'), '2001:db8::1');

// --- Who is really connecting (each case runs in a fresh process, as resolve() caches per request). -
function resolve_with(array $server): array
{
    $code = '$_SERVER = ' . var_export($server, true) . '; require ' . var_export(__FILE__, true) . ';';
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('define("HONEILL_RESOLVE_ONLY", 1); ' . $code));
    return json_decode((string) $out, true);
}
check('a spoofed X-Forwarded-For is ignored without a trusted proxy', resolve_with(array('REMOTE_ADDR' => '81.2.69.160', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4')), array('ip' => '81.2.69.160', 'cloudflare' => false));
check('through Cloudflare, the hop it appended is the visitor', resolve_with(array('REMOTE_ADDR' => '104.16.1.1', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9, 81.2.69.160')), array('ip' => '81.2.69.160', 'cloudflare' => true));
check('through the host\'s private proxy', resolve_with(array('REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '81.2.69.160')), array('ip' => '81.2.69.160', 'cloudflare' => false));
check('garbage in the chain stops the walk', resolve_with(array('REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => 'evil, 10.0.0.9')), array('ip' => '', 'cloudflare' => false));

// --- Pulling the database out of a .tar.gz file without PharData. --------------------------------
function tar_entry(string $name, string $data, string $type = '0'): string
{
    $header = str_pad($name, 100, "\0") . str_repeat("\0", 24) . str_pad(decoct(strlen($data)), 11, '0', STR_PAD_LEFT) . "\0" . str_repeat("\0", 20) . $type; // mtime (12) + checksum (8), then the type flag at byte 156
    $header = str_pad($header, 512, "\0");
    return $header . str_pad($data, (int) ceil(strlen($data) / 512) * 512, "\0");
}
function extract_from(string $bytes): string
{
    $archive = tempnam(sys_get_temp_dir(), 'vcd');
    $dest = $archive . '.mmdb';
    file_put_contents($archive, $bytes);
    $ok = honeill_visitor_country_detection_extract_mmdb($archive, $dest);
    $out = $ok ? (string) file_get_contents($dest) : '';
    @unlink($archive);
    @unlink($dest);
    return $out;
}
$big = random_bytes(3 * 1024 * 1024 + 7); // larger than one read chunk, not a multiple of 512
$tar = tar_entry('GeoLite2-City_20261209/COPYRIGHT.txt', 'c') . tar_entry('GeoLite2-City_20261209/GeoLite2-City.mmdb', $big) . str_repeat("\0", 1024);
check('the .mmdb entry is streamed out intact', extract_from(gzencode($tar)) === $big, true);
check('a symlink named .mmdb is ignored', extract_from(gzencode(tar_entry('x/GeoLite2-Country.mmdb', '/etc/passwd', '2') . str_repeat("\0", 1024))), '');
check('not gzip at all', extract_from('<html>Unauthorized</html>'), '');
check('a truncated archive is rejected', extract_from(substr(gzencode($tar), 0, 200000)), '');

// --- EU membership and database age. ------------------------------------------------------------
check('27 EU member states', count(honeill_visitor_country_detection_eu_countries()), 27);
check('the UK is not in the EU, Ireland is', array(in_array('GB', honeill_visitor_country_detection_eu_countries(), true), in_array('IE', honeill_visitor_country_detection_eu_countries(), true)), array(false, true));

$dir = sys_get_temp_dir() . '/honeill-vcd-test/honeill-visitor-country-detection';
@mkdir($dir, 0777, true);
$db = $dir . '/GeoLite2-Country.mmdb';
file_put_contents($db, 'x');
touch($db, time() - 31 * DAY_IN_SECONDS);
check('database age in days', honeill_visitor_country_detection_db_age_days(), 31);
check('a database past 30 days is not used', honeill_visitor_country_detection_reader(), false);
unlink($db);
check('no database, no age', honeill_visitor_country_detection_db_age_days(), null);

// --- A value from an earlier filter is kept. -----------------------------------------------------
check('an earlier filter\'s country wins', honeill_visitor_country_detection_detect_country('FR'), 'FR');

// --- Edition (Country or City). -----------------------------------------------------------------
check('the default edition is Country', honeill_visitor_country_detection_edition(), 'GeoLite2-Country');
add_filter('honeill_visitor_country_detection_edition', function () { return 'GeoLite2-ASN'; });
check('an unknown edition falls back to Country', honeill_visitor_country_detection_edition(), 'GeoLite2-Country');
remove_all_filters('honeill_visitor_country_detection_edition');
add_filter('honeill_visitor_country_detection_edition', function () { return 'GeoLite2-City'; });
check('an add-on can ask for City', honeill_visitor_country_detection_edition(), 'GeoLite2-City');

$GLOBALS['options']['honeill_visitor_country_detection_file'] = 'GeoLite2-Country-abcdefghij0123456789.mmdb';
check('a 1.5.x file name reads as Country', honeill_visitor_country_detection_installed_edition(), 'GeoLite2-Country');
$GLOBALS['options']['honeill_visitor_country_detection_file'] = 'GeoLite2-City-abcdefghij0123456789.mmdb';
check('a City file name reads as City', honeill_visitor_country_detection_installed_edition(), 'GeoLite2-City');
check('the City file is the one used', basename(honeill_visitor_country_detection_db_path()), 'GeoLite2-City-abcdefghij0123456789.mmdb');
$GLOBALS['options']['honeill_visitor_country_detection_file'] = '../../evil.mmdb';
check('an unexpected file name is never used', basename(honeill_visitor_country_detection_db_path()), 'GeoLite2-Country.mmdb');

// Switching: Country installed, City wanted -> one background download, and no second within the hour.
$GLOBALS['options']['honeill_visitor_country_detection_file'] = 'GeoLite2-Country-abcdefghij0123456789.mmdb';
$GLOBALS['options']['honeill_visitor_country_detection_license_key'] = 'KEY123';
file_put_contents($dir . '/GeoLite2-Country-abcdefghij0123456789.mmdb', 'x');
honeill_visitor_country_detection_check_edition();
check('a switch is scheduled straight away', isset($GLOBALS['scheduled']['honeill_visitor_country_detection_switch']), true);
unset($GLOBALS['scheduled']['honeill_visitor_country_detection_switch']);
honeill_visitor_country_detection_check_edition();
check('a failed switch isn\'t retried within the hour', isset($GLOBALS['scheduled']['honeill_visitor_country_detection_switch']), false);
remove_all_filters('honeill_visitor_country_detection_edition');
$GLOBALS['transients'] = array();
honeill_visitor_country_detection_check_edition();
check('nothing is scheduled when the edition already matches', isset($GLOBALS['scheduled']['honeill_visitor_country_detection_switch']), false);
unlink($dir . '/GeoLite2-Country-abcdefghij0123456789.mmdb');

// --- Logger. ----------------------------------------------------------------------------------------
$L = 'Honeill_Visitor_Country_Detection_Logger';
check('default level is errors and warnings', $L::level(), $L::WARNING);
$GLOBALS['wpdb']->rows = array();
$L::info('x', 'not recorded at the default level');
$L::warning('honeill_visitor_country_detection_http', 'MaxMind failed for key KEY123', array('ip' => '81.2.69.160', 'license_key' => 'KEY123', 'nested' => array('authorization' => 'Basic abc')));
check('only entries at or above the level are written', count($GLOBALS['wpdb']->rows), 1);
$row = $GLOBALS['wpdb']->rows[0];
check('the plugin prefix is dropped from codes', $row['code'], 'http');
check('known secrets are stripped from messages', $row['message'], 'MaxMind failed for key [redacted]');
$ctx = json_decode($row['context'], true);
check('credential keys are redacted, even nested', array($ctx['license_key'], $ctx['nested']['authorization']), array('[redacted]', '[redacted]'));
check('IP addresses are never stored, not even scrambled', $ctx['ip'] === '[IP address]' && strpos($row['context'], '81.2.69.160') === false, true);
$L::set_level($L::DEBUG);
check('debug can be switched on', $L::level(), $L::DEBUG);
$GLOBALS['options']['honeill_visitor_country_detection_log_level']['until'] = time() - 1;
check('debug switches itself off after its time is up', $L::level(), $L::WARNING);
$L::set_level($L::OFF);
$GLOBALS['wpdb']->rows = array();
$L::error('x', 'nothing at all when off');
check('off means off', count($GLOBALS['wpdb']->rows), 0);

// --- Caching: "unknown" because no database is installed must not be cached. ------------------------
add_filter('honeill_visitor_country_detection_client_ip', function () { return '81.2.69.160'; });
$GLOBALS['cache_sets'] = 0;
check('with no database, the visitor is unknown', honeill_visitor_country_detection_visitor(), array('country' => '', 'continent' => '', 'in_eu' => false));
check('and that unknown result is not cached', $GLOBALS['cache_sets'], 0);
remove_all_filters('honeill_visitor_country_detection_client_ip');

// --- Public API contract: themes and the City add-on depend on these; never rename or remove. -------
foreach (array('lookup', 'visitor', 'client_ip', 'resolve', 'reader', 'edition', 'installed_edition', 'check_edition', 'update_database', 'db_age_days', 'eu_countries', 'settings_tabs') as $fn) {
    check("public function honeill_visitor_country_detection_{$fn}() exists", function_exists('honeill_visitor_country_detection_' . $fn), true);
}
foreach (array('country_code', 'continent_code', 'in_eu') as $hook) {
    check("filter honeill_visitor_country_detection_{$hook} is answered", !empty($GLOBALS['filters']['honeill_visitor_country_detection_' . $hook]), true);
}
check('lookup() returns exactly country, continent, in_eu', array_keys(honeill_visitor_country_detection_lookup('81.2.69.160')), array('country', 'continent', 'in_eu'));
check('lookup() of an invalid address is empty, not an error', honeill_visitor_country_detection_lookup('nope'), array('country' => '', 'continent' => '', 'in_eu' => false));
honeill_visitor_country_detection_register_rest();
check('REST route /country is unchanged', in_array('honeill-visitor-country-detection/v1/country', $GLOBALS['routes'], true), true);

// --- Settings tabs for add-ons. ----------------------------------------------------------------------
check('default tabs', array_keys(honeill_visitor_country_detection_settings_tabs()), array('settings', 'logs'));
add_filter('honeill_visitor_country_detection_settings_tabs', function ($tabs) { $tabs['city'] = 'City'; $tabs['logs'] = 'Hijack'; $tabs['Bad Slug!'] = 'X'; return $tabs; });
check('an add-on tab sits between Settings and Diagnostics; built-ins can\'t be replaced', honeill_visitor_country_detection_settings_tabs(), array('settings' => 'Settings', 'city' => 'City', 'badslug' => 'X', 'logs' => 'Diagnostics'));
remove_all_filters('honeill_visitor_country_detection_settings_tabs');

// --- Feature counts (only with the separate yes; sampled). -------------------------------------
unset($GLOBALS['options']['honeill_visitor_country_detection_lookups']);
$GLOBALS['shares_counts'] = false;
honeill_visitor_country_detection_count_lookup();
check('nothing is counted unless the site shares feature counts', get_option('honeill_visitor_country_detection_lookups', 'none'), 'none');
$GLOBALS['shares_counts'] = true;
$GLOBALS['rand'] = 7;
honeill_visitor_country_detection_count_lookup();
check('unsampled lookups write nothing', get_option('honeill_visitor_country_detection_lookups', 'none'), 'none');
$GLOBALS['rand'] = 1;
honeill_visitor_country_detection_count_lookup();
honeill_visitor_country_detection_count_lookup();
check('a sampled lookup adds 20 to today', get_option('honeill_visitor_country_detection_lookups'), array(gmdate('Ymd') => 40));
$old = array();
for ($d = 12; $d >= 1; $d--) {
    $old[gmdate('Ymd', time() - $d * DAY_IN_SECONDS)] = 100;
}
$GLOBALS['options']['honeill_visitor_country_detection_lookups'] = $old;
honeill_visitor_country_detection_count_lookup();
check('only the last 8 days are kept', count(get_option('honeill_visitor_country_detection_lookups')), 8);
$m = honeill_visitor_country_detection_telemetry_metrics(array());
check('the weekly figure covers the last 7 days only', $m['lookups_7d'], 6 * 100 + 20);
check('metrics name only the agreed keys', array_keys($m), array('edition', 'source', 'lookups_7d', 'database_age_days'));
unset($GLOBALS['shares_counts'], $GLOBALS['rand']);

// --- 1.8.0: keys, page caching. ----------------------------------------------------------------------
check('a MaxMind licence key is accepted', honeill_visitor_country_detection_valid_key('abcDEF_1234567890abcdefGHIJ_klmnopqrstuv'), true);
check('an older 16-character key is accepted', honeill_visitor_country_detection_valid_key('A1b2C3d4E5f6G7h8'), true);
check('an empty field keeps the saved key', honeill_visitor_country_detection_valid_key(''), true);
check('a typical password is refused', honeill_visitor_country_detection_valid_key('Summer!2024#pass'), false);
check('a short word is refused', honeill_visitor_country_detection_valid_key('admin'), false);
check('page caching is left alone by default', honeill_visitor_country_detection_prevents_page_cache(), false);
$GLOBALS['options']['honeill_visitor_country_detection_no_page_cache'] = '1';
check('the page-cache setting can be turned on', honeill_visitor_country_detection_prevents_page_cache(), true);
unset($GLOBALS['options']['honeill_visitor_country_detection_no_page_cache']);

echo $failures ? "\n{$failures} check(s) failed.\n" : "\nAll checks passed.\n";
exit($failures ? 1 : 0);
