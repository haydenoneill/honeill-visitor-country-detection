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
function add_action($hook = '', $cb = null, ...$a) { $GLOBALS['actions'][$hook][] = $cb; } // kept, and run only where a check below fires the action itself
function did_action($hook) { return (int) ($GLOBALS['begun'] ?? true); } // WordPress has started, except where a check says it hasn't yet
function do_action($hook, ...$args) { foreach ($GLOBALS['actions'][$hook] ?? array() as $cb) { $cb(...$args); } }
function add_filter($hook, $cb) { $GLOBALS['filters'][$hook][] = $cb; }
function plugin_basename($f) { return basename(dirname($f)) . '/' . basename($f); }
function did_filter($hook) { return $GLOBALS['did_filter'][$hook] ?? 0; }
function apply_filters($hook, $value, ...$args) { $GLOBALS['did_filter'][$hook] = did_filter($hook) + 1; foreach ($GLOBALS['filters'][$hook] ?? array() as $cb) { $value = $cb($value, ...$args); } return $value; }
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
$GLOBALS['options']['honeill_vcd_log_db'] = '1'; // table "exists": no dbDelta in tests
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function wp_unslash($s) { return $s; }
function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function wp_upload_dir() { $id = $GLOBALS['blog_id'] ?? 1; return array('basedir' => sys_get_temp_dir() . '/honeill-vcd-test' . ($id === 1 ? '' : '/sites/' . $id)); }
function add_option($k, $v) { if (array_key_exists($k, $GLOBALS['options'])) { return false; } $GLOBALS['options'][$k] = $v; return true; }
function is_multisite() { return !empty($GLOBALS['multisite']); }
function is_main_site() { return ($GLOBALS['blog_id'] ?? 1) === 1; }
function get_main_site_id() { return 1; }
function switch_to_blog($id) { $GLOBALS['switched'][] = $GLOBALS['blog_id'] ?? 1; $GLOBALS['blog_id'] = $id; }
function restore_current_blog() { $GLOBALS['blog_id'] = array_pop($GLOBALS['switched']); }
function get_site_option($k, $d = false) { return $GLOBALS['site_options'][$k] ?? $d; }
function update_site_option($k, $v) { $GLOBALS['site_options'][$k] = $v; return true; }
function add_site_option($k, $v) { if (isset($GLOBALS['site_options'][$k])) { return false; } $GLOBALS['site_options'][$k] = $v; return true; }
function delete_site_option($k) { unset($GLOBALS['site_options'][$k]); return true; }
function wp_schedule_event($t, $r, $hook) { $GLOBALS['scheduled'][$hook] = $t; return true; }
function wp_clear_scheduled_hook($hook) { unset($GLOBALS['scheduled'][$hook]); }
function wp_generate_password($n) { return substr(bin2hex(random_bytes($n)), 0, $n); }
function wp_mkdir_p($d) { return is_dir($d) || mkdir($d, 0777, true); }
function is_wp_error($v) { return $v instanceof WP_Error; }
final class WP_Error
{
    private $code;
    private $message;
    public function __construct($code = '', $message = '') { $this->code = $code; $this->message = $message; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
// HTTP: each request takes the next queued answer, array(code, body, location); streamed bodies go to the file asked for.
function wp_safe_remote_get($url, $args = array()) {
    $GLOBALS['requests'][] = $url;
    list($code, $body, $location) = array_shift($GLOBALS['http']) + array(200, '', '');
    if (!empty($args['filename'])) { file_put_contents($args['filename'], $body); }
    return array('code' => $code, 'location' => $location);
}
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_header($r, $h) { return $h === 'location' ? $r['location'] : ''; }
function trailingslashit($p) { return rtrim($p, '/') . '/'; }
function wp_cache_get() { return false; }
function wp_cache_set() { $GLOBALS['cache_sets'] = ($GLOBALS['cache_sets'] ?? 0) + 1; return true; }
if (!defined('HONEILL_EARLY_ONLY')) { // WordPress loads it after every plugin, so the early case below starts without it
    function wp_hash($s) { return hash('sha256', 'salt' . $s); }
}
function _doing_it_wrong($function, $message, $version) { $GLOBALS['wrong'][] = $function; }
function add_options_page(...$a) { $GLOBALS['options_page'] = $a; }
function wp_get_nocache_headers() { return array('Cache-Control' => 'no-cache'); }
final class WP_REST_Response
{
    public $data;
    public $headers = array();
    public function __construct($data) { $this->data = $data; }
    public function header($name, $value) { $this->headers[$name] = $value; }
}

function wp_rand($min, $max) { return $GLOBALS['rand'] ?? 1; }

final class Honeill_VCD_Telemetry
{
    public static function boot(...$a) { $GLOBALS['telemetry_screens'] = $a[2]; }
    public static function shares_counts() { return $GLOBALS['shares_counts'] ?? false; }
    public static function shares_list($list) { return ($GLOBALS['shares_list'] ?? 0) >= $list && self::shares_counts(); }
}

// As in WordPress: a deprecated hook is only run, and only announced, when something is attached to it.
function apply_filters_deprecated($hook, $args, $version, $replacement = '') { if (empty($GLOBALS['filters'][$hook])) { return $args[0]; } $GLOBALS['deprecated'][] = $hook; do_action('deprecated_hook_run', $hook, $replacement, $version, ''); return apply_filters($hook, ...$args); }
function do_action_deprecated($hook, $args, $version, $replacement = '') { if (empty($GLOBALS['old_actions'][$hook])) { return; } $GLOBALS['deprecated'][] = $hook; do_action('deprecated_hook_run', $hook, $replacement, $version, ''); }
function _deprecated_function($function, $version, $replacement = '') { $GLOBALS['deprecated'][] = $function; do_action('deprecated_function_run', $function, $replacement, $version); }

// The main file is run from here with the stand-in telemetry class above, so its own isn't loaded.
$main = dirname(__DIR__) . '/honeill-visitor-country-detection.php';
$source = (string) file_get_contents($main);
// Already on the running version: the one-time upgrade is checked on its own in tests/upgrade.php
$GLOBALS['options']['honeill_vcd_version'] = preg_match('/^ \* Version: (\S+)$/m', $source, $m) ? $m[1] : '';
$source = str_replace("require_once __DIR__ . '/includes/telemetry.php';", '', $source);
$source = str_replace(array('__DIR__', '__FILE__'), array(var_export(dirname(__DIR__), true), var_export($main, true)), $source);
eval('?>' . $source);

// resolve_with(), visitor_with() and in_child() below run this file again in a child process with a given $_SERVER.
if (defined('HONEILL_RESOLVE_ONLY')) {
    echo json_encode(honeill_vcd_resolve());
    exit;
}
if (defined('HONEILL_VISITOR_ONLY')) {
    $GLOBALS['shares_counts'] = true;
    echo json_encode(array('visitor' => honeill_vcd_visitor(), 'lookups' => get_option('honeill_vcd_lookups', array()), 'cloudflare_day' => get_option('honeill_vcd_cloudflare_day', '')));
    exit;
}

if (defined('HONEILL_ANSWERS_ONLY')) {
    $answers = array();
    foreach (array('honeill_visitor_country_detection_', 'honeill_vcd_') as $prefix) {
        $answers[$prefix] = array('country' => apply_filters($prefix . 'country_code', ''), 'continent' => apply_filters($prefix . 'continent_code', ''), 'in_eu' => apply_filters($prefix . 'in_eu', false));
    }
    $rest = honeill_vcd_rest_country();
    echo json_encode($answers + array('rest' => $rest->data, 'rest_headers' => $rest->headers));
    exit;
}
if (defined('HONEILL_EARLY_ONLY')) {
    $ask = static function () { return array(apply_filters('honeill_visitor_country_detection_country_code', ''), apply_filters('honeill_vcd_in_eu', false)); };
    $GLOBALS['begun'] = false;
    $GLOBALS['shares_counts'] = true;
    Honeill_VCD_Logger::set_level(Honeill_VCD_Logger::DEBUG);
    $seen = array('early' => $ask(), 'address' => honeill_vcd_client_ip());
    eval('function wp_hash($s) { return hash("sha256", "salt" . $s); }'); // every plugin has loaded by now...
    $seen['plugins loaded'] = $ask();
    add_filter('honeill_vcd_trusted_proxies', function () { return array('81.2.70.0/24'); }); // ...and so has the theme, which names the site's load balancer
    $seen['theme loaded'] = $ask();
    $GLOBALS['begun'] = true;
    echo json_encode($seen + array('later' => $ask(), 'address later' => honeill_vcd_client_ip(), 'told' => $GLOBALS['wrong'] ?? array(), 'counted' => array(array_values(get_option('honeill_vcd_lookups', array())), count($GLOBALS['wpdb']->rows))));
    exit;
}
if (defined('HONEILL_LOOKUP_LOG_ONLY')) {
    Honeill_VCD_Logger::set_level(Honeill_VCD_Logger::DEBUG);
    honeill_vcd_visitor();
    echo json_encode(array_column($GLOBALS['wpdb']->rows, 'context', 'code'));
    exit;
}
/** What one of the HONEILL_..._ONLY cases above prints for a given $_SERVER, or null when it stops with an error. */
function in_child(string $case, array $server)
{
    $code = 'define(' . var_export($case, true) . ', 1); $_SERVER = ' . var_export($server, true) . '; require ' . var_export(__FILE__, true) . ';';
    return json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code)), true);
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

// --- Names from before 1.10.0 (includes/deprecated.php): live themes use them, so they keep working. ---
foreach (array('country_code', 'continent_code', 'in_eu') as $hook) {
    check("the old filter honeill_visitor_country_detection_{$hook} gets the same answer", apply_filters('honeill_visitor_country_detection_' . $hook, 'x'), apply_filters('honeill_vcd_' . $hook, 'x'));
}
$GLOBALS['deprecated'] = array();
check('old functions return what the new ones do', array(honeill_visitor_country_detection_lookup('nope'), honeill_visitor_country_detection_eu_countries(), honeill_visitor_country_detection_db_path(), honeill_visitor_country_detection_license_key(), honeill_visitor_country_detection_edition()), array(honeill_vcd_lookup('nope'), honeill_vcd_eu_countries(), honeill_vcd_db_path(), honeill_vcd_license_key(), honeill_vcd_edition()));
check('and tell developers they are deprecated', $GLOBALS['deprecated'], array('honeill_visitor_country_detection_lookup', 'honeill_visitor_country_detection_eu_countries', 'honeill_visitor_country_detection_db_path', 'honeill_visitor_country_detection_license_key', 'honeill_visitor_country_detection_edition'));
add_filter('honeill_visitor_country_detection_edition', function () { return 'GeoLite2-City'; });
check('an add-on still attached to the old edition filter is heard', honeill_vcd_edition(), 'GeoLite2-City');
remove_all_filters('honeill_visitor_country_detection_edition');
add_filter('honeill_visitor_country_detection_settings_tabs', function ($tabs) { $tabs['city'] = 'City'; return $tabs; });
check('and one still attached to the old tabs filter gets its tab', array_keys(honeill_vcd_settings_tabs()), array('settings', 'city', 'logs', 'help'));
remove_all_filters('honeill_visitor_country_detection_settings_tabs');
check('the old version constant is still defined', HONEILL_VISITOR_COUNTRY_DETECTION_VERSION, HONEILL_VCD_VERSION);
$old_names = array('trusted_proxies', 'client_ip', 'edition', 'prevent_page_cache', 'settings_tabs', 'log_days', 'log_max_rows', 'telemetry_metrics');
$heard = array();
foreach ($old_names as $hook) {
    add_filter('honeill_visitor_country_detection_' . $hook, function ($value) use (&$heard, $hook) { $heard[] = $hook; return $value; });
    apply_filters('honeill_vcd_' . $hook, array());
    remove_all_filters('honeill_visitor_country_detection_' . $hook);
}
check('a callback attached to the old name of any filter the plugin asks is still heard', $heard, $old_names);

// --- What a live theme reads, for a given visitor: the names and the answers are frozen. ----------
$france = array('country' => 'FR', 'continent' => '', 'in_eu' => true);
$seen = in_child('HONEILL_ANSWERS_ONLY', array('REMOTE_ADDR' => '104.16.1.1', 'HTTP_X_FORWARDED_FOR' => '81.2.69.160', 'HTTP_CF_IPCOUNTRY' => 'FR'));
check('honeill_visitor_country_detection_country_code, _continent_code and _in_eu answer for a visitor in France', $seen['honeill_visitor_country_detection_'], $france);
check('so do the current filters', $seen['honeill_vcd_'], $france);
check('and REST, which is never cached', array($seen['rest'], $seen['rest_headers']), array($france, array('Cache-Control' => 'no-cache')));
$unknown = array('country' => '', 'continent' => '', 'in_eu' => false);
$seen = in_child('HONEILL_ANSWERS_ONLY', array('REMOTE_ADDR' => '192.168.1.20'));
check('all three say "unknown" for a private address', array($seen['honeill_visitor_country_detection_'], $seen['honeill_vcd_'], $seen['rest']), array($unknown, $unknown, $unknown));
$GLOBALS['options'] = array('honeill_vcd_license_key' => 'KEY123', 'honeill_vcd_folder' => 'honeill-visitor-country-detection-abcdefghij0123456789', 'honeill_vcd_file' => 'GeoLite2-Country-abcdefghij0123456789.mmdb') + $GLOBALS['options'];
check('honeill_visitor_country_detection_license_key() is the key in use', honeill_visitor_country_detection_license_key(), 'KEY123');
check('honeill_visitor_country_detection_db_path() is where the database is', honeill_visitor_country_detection_db_path(), sys_get_temp_dir() . '/honeill-vcd-test/honeill-visitor-country-detection-abcdefghij0123456789/GeoLite2-Country-abcdefghij0123456789.mmdb');
unset($GLOBALS['options']['honeill_vcd_license_key'], $GLOBALS['options']['honeill_vcd_folder'], $GLOBALS['options']['honeill_vcd_file']);
honeill_vcd_menu();
check('the settings screen keeps its ID, settings_page_honeill-visitor-country-detection', array('settings_page_' . $GLOBALS['options_page'][3], $GLOBALS['telemetry_screens']), array('settings_page_honeill-visitor-country-detection', array('settings_page_honeill-visitor-country-detection')));

// --- CIDR matching. ---------------------------------------------------------------------------
$cf = honeill_vcd_cloudflare_ranges();
check('Cloudflare IPv4 edge address matches', honeill_vcd_ip_in_ranges('104.16.1.1', $cf), true);
check('Cloudflare IPv6 edge address matches', honeill_vcd_ip_in_ranges('2606:4700::1', $cf), true);
check('an ordinary address does not', honeill_vcd_ip_in_ranges('81.2.69.160', $cf), false);
check('a /20 boundary is exact', array(honeill_vcd_ip_in_ranges('173.245.63.255', array('173.245.48.0/20')), honeill_vcd_ip_in_ranges('173.245.64.0', array('173.245.48.0/20'))), array(true, false));
check('a malformed prefix never matches everything', honeill_vcd_ip_in_ranges('8.8.8.8', array('0.0.0.0/abc', '0.0.0.0/99')), false);

// --- X-Forwarded-For entries with ports. --------------------------------------------------------
check('IPv4 with port', honeill_vcd_normalise_hop(' 203.0.113.7:51234 '), '203.0.113.7');
check('bracketed IPv6 with port', honeill_vcd_normalise_hop('[2001:db8::1]:443'), '2001:db8::1');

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
    $ok = honeill_vcd_extract_mmdb($archive, $dest);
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
check('27 EU member states', count(honeill_vcd_eu_countries()), 27);
check('the UK is not in the EU, Ireland is', array(in_array('GB', honeill_vcd_eu_countries(), true), in_array('IE', honeill_vcd_eu_countries(), true)), array(false, true));

$dir = sys_get_temp_dir() . '/honeill-vcd-test/honeill-visitor-country-detection';
@mkdir($dir, 0777, true);
$db = $dir . '/GeoLite2-Country.mmdb';
file_put_contents($db, 'x');
touch($db, time() - 31 * DAY_IN_SECONDS);
check('database age in days', honeill_vcd_db_age_days(), 31);
check('a database past 30 days is not used', honeill_vcd_reader(), false);
unlink($db);
check('no database, no age', honeill_vcd_db_age_days(), null);

// --- A value from an earlier filter is kept. -----------------------------------------------------
check('an earlier filter\'s country wins', honeill_vcd_detect_country('FR'), 'FR');

// --- Edition (Country or City). -----------------------------------------------------------------
check('the default edition is Country', honeill_vcd_edition(), 'GeoLite2-Country');
add_filter('honeill_vcd_edition', function () { return 'GeoLite2-ASN'; });
check('an unknown edition falls back to Country', honeill_vcd_edition(), 'GeoLite2-Country');
remove_all_filters('honeill_vcd_edition');
add_filter('honeill_vcd_edition', function () { return 'GeoLite2-City'; });
check('an add-on can ask for City', honeill_vcd_edition(), 'GeoLite2-City');

$GLOBALS['options']['honeill_vcd_file'] = 'GeoLite2-Country-abcdefghij0123456789.mmdb';
check('a 1.5.x file name reads as Country', honeill_vcd_installed_edition(), 'GeoLite2-Country');
$GLOBALS['options']['honeill_vcd_file'] = 'GeoLite2-City-abcdefghij0123456789.mmdb';
check('a City file name reads as City', honeill_vcd_installed_edition(), 'GeoLite2-City');
check('the City file is the one used', basename(honeill_vcd_db_path()), 'GeoLite2-City-abcdefghij0123456789.mmdb');
$GLOBALS['options']['honeill_vcd_file'] = '../../evil.mmdb';
check('an unexpected file name is never used', basename(honeill_vcd_db_path()), 'GeoLite2-Country.mmdb');

// Switching: Country installed, City wanted -> one background download, and no second within the hour.
$GLOBALS['options']['honeill_vcd_file'] = 'GeoLite2-Country-abcdefghij0123456789.mmdb';
$GLOBALS['options']['honeill_vcd_license_key'] = 'KEY123';
file_put_contents($dir . '/GeoLite2-Country-abcdefghij0123456789.mmdb', 'x');
honeill_vcd_check_edition();
check('a switch is scheduled straight away', isset($GLOBALS['scheduled']['honeill_vcd_switch']), true);
unset($GLOBALS['scheduled']['honeill_vcd_switch']);
honeill_vcd_check_edition();
check('a failed switch isn\'t retried within the hour', isset($GLOBALS['scheduled']['honeill_vcd_switch']), false);
remove_all_filters('honeill_vcd_edition');
$GLOBALS['transients'] = array();
honeill_vcd_check_edition();
check('nothing is scheduled when the edition already matches', isset($GLOBALS['scheduled']['honeill_vcd_switch']), false);
unlink($dir . '/GeoLite2-Country-abcdefghij0123456789.mmdb');
honeill_vcd_check_edition();
check('a key with no database installed schedules a download', isset($GLOBALS['scheduled']['honeill_vcd_switch']), true);
unset($GLOBALS['scheduled']['honeill_vcd_switch']);
$GLOBALS['transients'] = array();

// --- Logger. ----------------------------------------------------------------------------------------
$L = 'Honeill_VCD_Logger';
check('default level is errors and warnings', $L::level(), $L::WARNING);
$GLOBALS['wpdb']->rows = array();
$L::info('x', 'not recorded at the default level');
$L::warning('honeill_vcd_http', 'MaxMind failed for key KEY123', array('ip' => '81.2.69.160', 'license_key' => 'KEY123', 'nested' => array('authorization' => 'Basic abc')));
check('only entries at or above the level are written', count($GLOBALS['wpdb']->rows), 1);
$row = $GLOBALS['wpdb']->rows[0];
check('the plugin prefix is dropped from codes', $row['code'], 'http');
check('known secrets are stripped from messages', $row['message'], 'MaxMind failed for key [redacted]');
$ctx = json_decode($row['context'], true);
check('credential keys are redacted, even nested', array($ctx['license_key'], $ctx['nested']['authorization']), array('[redacted]', '[redacted]'));
check('IP addresses are never stored, not even scrambled', $ctx['ip'] === '[IP address]' && strpos($row['context'], '81.2.69.160') === false, true);
$L::error('reader_failed', 'x', array('exception' => 'Error opening database file (' . honeill_vcd_db_path() . '). Is this a valid MaxMind DB file?', 'other' => honeill_vcd_dir() . '/x.tmp'));
check('nor is where the database is kept: neither the folder nor the file', json_decode($GLOBALS['wpdb']->rows[1]['context'], true), array('exception' => 'Error opening database file ([redacted]). Is this a valid MaxMind DB file?', 'other' => '[redacted]/x.tmp'));
check('while honeill_vcd_db_path() itself still says', basename(honeill_vcd_db_path()), 'GeoLite2-Country-abcdefghij0123456789.mmdb');
$L::set_level($L::DEBUG);
check('debug can be switched on', $L::level(), $L::DEBUG);
$GLOBALS['options']['honeill_vcd_log_level']['until'] = time() - 1;
check('debug switches itself off after its time is up', $L::level(), $L::WARNING);
$L::set_level($L::OFF);
$GLOBALS['wpdb']->rows = array();
$L::error('x', 'nothing at all when off');
check('off means off', count($GLOBALS['wpdb']->rows), 0);
check('the log is cleaned up by an event WordPress books on every site of a network, not only by the main site\'s licence check', in_array(array($L, 'prune'), $GLOBALS['actions']['wp_privacy_delete_old_export_files'] ?? array(), true), true);

// --- Caching: "unknown" because no database is installed must not be cached. ------------------------
add_filter('honeill_vcd_client_ip', function () { return '81.2.69.160'; });
$GLOBALS['cache_sets'] = 0;
check('with no database, the visitor is unknown', honeill_vcd_visitor(), array('country' => '', 'continent' => '', 'in_eu' => false));
check('and that unknown result is not cached', $GLOBALS['cache_sets'], 0);
remove_all_filters('honeill_vcd_client_ip');

// --- Public API contract: themes and the City add-on depend on these; never rename or remove. -------
foreach (array('lookup', 'visitor', 'client_ip', 'resolve', 'reader', 'edition', 'installed_edition', 'check_edition', 'update_database', 'db_age_days', 'db_path', 'license_key', 'account_id', 'eu_countries', 'settings_tabs') as $fn) {
    check("public function honeill_vcd_{$fn}() exists", function_exists('honeill_vcd_' . $fn), true);
    check("the name it had before 1.10.0, honeill_visitor_country_detection_{$fn}(), still exists", function_exists('honeill_visitor_country_detection_' . $fn), true);
}
foreach (array('help_url', 'help_steps', 'help_terms', 'help_code') as $fn) {
    check("add-on helper honeill_vcd_{$fn}() exists", function_exists('honeill_vcd_' . $fn), true);
}
foreach (array('country_code', 'continent_code', 'in_eu') as $hook) {
    check("filter honeill_vcd_{$hook} is answered", !empty($GLOBALS['filters']['honeill_vcd_' . $hook]), true);
}
check('lookup() returns exactly country, continent, in_eu', array_keys(honeill_vcd_lookup('81.2.69.160')), array('country', 'continent', 'in_eu'));
check('lookup() of an invalid address is empty, not an error', honeill_vcd_lookup('nope'), array('country' => '', 'continent' => '', 'in_eu' => false));

check('a continent is shown in words, so Europe is not taken for the EU', array_map('honeill_vcd_continent_name', array('EU', 'NA', '', 'XX')), array('Europe', 'North America', '—', 'XX'));

$code = implode('', array_map('file_get_contents', glob(dirname(__DIR__) . '/includes/*.php')));
$asked = array("apply_filters('honeill_vcd_trusted_proxies'", "apply_filters('honeill_vcd_client_ip'", "apply_filters('honeill_vcd_edition'", "apply_filters('honeill_vcd_prevent_page_cache'", "apply_filters('honeill_vcd_settings_tabs'", "apply_filters('honeill_vcd_help_sections'", "apply_filters('honeill_vcd_log_days'", "apply_filters('honeill_vcd_log_max_rows'", "apply_filters('honeill_vcd_telemetry_metrics'", "do_action('honeill_vcd_settings_tab_'", "do_action('honeill_vcd_logs_tab_after'", "honeill_vcd_do_old_action('settings_tab_'", "honeill_vcd_do_old_action('logs_tab_after'", "'daily', 'honeill_vcd_licence_check'", "WP_CLI::add_command('honeill-country'");
check('every other hook and the command in README\'s Public API are still there', array_values(array_filter($asked, function ($call) use ($code) { return strpos($code, $call) === false; })), array());
honeill_vcd_register_rest();
check('REST route /country is unchanged', in_array('honeill-visitor-country-detection/v1/country', $GLOBALS['routes'], true), true);

// --- Settings tabs for add-ons. ----------------------------------------------------------------------
check('default tabs: Settings first, Diagnostics then Help last', array_keys(honeill_vcd_settings_tabs()), array('settings', 'logs', 'help'));
add_filter('honeill_vcd_settings_tabs', function ($tabs) { $tabs['city'] = 'City'; $tabs['logs'] = 'Hijack'; $tabs['help'] = 'Hijack'; $tabs['Bad Slug!'] = 'X'; return $tabs; });
check('an add-on tab sits between Settings and Diagnostics; built-ins can\'t be replaced', honeill_vcd_settings_tabs(), array('settings' => 'Settings', 'city' => 'City', 'badslug' => 'X', 'logs' => 'Diagnostics', 'help' => 'Help'));
remove_all_filters('honeill_vcd_settings_tabs');

// --- Feature counts (only with the separate yes; sampled). -------------------------------------
unset($GLOBALS['options']['honeill_vcd_lookups']);
$GLOBALS['shares_counts'] = false;
honeill_vcd_count_lookup();
check('nothing is counted unless the site shares feature counts', get_option('honeill_vcd_lookups', 'none'), 'none');
$GLOBALS['shares_counts'] = true;
$GLOBALS['rand'] = 7;
honeill_vcd_count_lookup();
check('unsampled lookups write nothing', get_option('honeill_vcd_lookups', 'none'), 'none');
$GLOBALS['rand'] = 1;
honeill_vcd_count_lookup();
honeill_vcd_count_lookup();
check('a sampled lookup adds 20 to today', get_option('honeill_vcd_lookups'), array(gmdate('Ymd') => 40));
$old = array();
for ($d = 12; $d >= 1; $d--) {
    $old[gmdate('Ymd', time() - $d * DAY_IN_SECONDS)] = 100;
}
$GLOBALS['options']['honeill_vcd_lookups'] = $old;
honeill_vcd_count_lookup();
check('only the last 8 days are kept', count(get_option('honeill_vcd_lookups')), 8);
$m = honeill_vcd_telemetry_metrics(array());
check('the weekly figure covers the last 7 days only', $m['lookups_7d'], 6 * 100 + 20);
check('metrics name only the agreed keys', array_keys($m), array('edition', 'source', 'lookups_7d', 'database_age_days'));

// Where locations come from (#22): Cloudflare's country wins whenever it is there, so it is the source if it was used lately.
check('counting a lookup the database answered notes nothing about Cloudflare', get_option('honeill_vcd_cloudflare_day', 'none'), 'none');
check('with no database and no Cloudflare, the source is none', $m['source'], 'none');
check('with a database in use, the source is maxmind', honeill_vcd_source('', true), 'maxmind');
$GLOBALS['shares_counts'] = false;
honeill_vcd_count_lookup(true);
check('Cloudflare is not noted unless the site shares feature counts', get_option('honeill_vcd_cloudflare_day', 'none'), 'none');
$GLOBALS['shares_counts'] = true;
$GLOBALS['rand'] = 7;
honeill_vcd_count_lookup(true);
check('nor on a lookup that isn\'t sampled', get_option('honeill_vcd_cloudflare_day', 'none'), 'none');
$GLOBALS['rand'] = 1;
honeill_vcd_count_lookup(true);
check('a sampled lookup that Cloudflare answered notes the day, and nothing else', get_option('honeill_vcd_cloudflare_day'), gmdate('Ymd'));
check('then the source is cloudflare, database or not', array(honeill_vcd_telemetry_metrics(array())['source'], honeill_vcd_source(gmdate('Ymd'), true)), array('cloudflare', 'cloudflare'));
check('a site that left Cloudflare over 30 days ago goes back to its database', array(honeill_vcd_source(gmdate('Ymd', time() - 31 * DAY_IN_SECONDS), true), honeill_vcd_source(gmdate('Ymd', time() - 29 * DAY_IN_SECONDS), true)), array('maxmind', 'cloudflare'));
function visitor_with(array $server): array
{
    $code = '$GLOBALS["rand"] = 1; $_SERVER = ' . var_export($server, true) . '; require ' . var_export(__FILE__, true) . ';';
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('define("HONEILL_VISITOR_ONLY", 1); ' . $code));
    return json_decode((string) $out, true);
}
$seen = visitor_with(array('REMOTE_ADDR' => '104.16.1.1', 'HTTP_X_FORWARDED_FOR' => '81.2.69.160', 'HTTP_CF_IPCOUNTRY' => 'FR'));
check('a visitor Cloudflare names a country for is located by it, counted, and the day noted', $seen, array('visitor' => array('country' => 'FR', 'continent' => '', 'in_eu' => true), 'lookups' => array(gmdate('Ymd') => 20), 'cloudflare_day' => gmdate('Ymd')));
$seen = visitor_with(array('REMOTE_ADDR' => '81.2.69.160', 'HTTP_CF_IPCOUNTRY' => 'FR'));
check('a CF-IPCountry header that didn\'t come through Cloudflare is ignored and notes nothing', $seen, array('visitor' => array('country' => '', 'continent' => '', 'in_eu' => false), 'lookups' => array(gmdate('Ymd') => 20), 'cloudflare_day' => ''));
$seen = visitor_with(array('REMOTE_ADDR' => '104.16.1.1', 'HTTP_X_FORWARDED_FOR' => '81.2.69.160', 'HTTP_CF_IPCOUNTRY' => 'XX'));
check('nor does Cloudflare saying it doesn\'t know', $seen['cloudflare_day'], '');
check('the debug entry for a lookup says whether a country was found, never which', in_child('HONEILL_LOOKUP_LOG_ONLY', array('REMOTE_ADDR' => '81.2.69.160')), array('lookup' => '{"found":false}'));
// Another plugin's main file asks, on a site whose own load balancer sits in front of Cloudflare.
$seen = in_child('HONEILL_EARLY_ONLY', array('REMOTE_ADDR' => '81.2.70.1', 'HTTP_X_FORWARDED_FOR' => '81.2.69.160, 104.16.1.1', 'HTTP_CF_IPCOUNTRY' => 'FR'));
check('asked while plugins are still loading, the answer is "unknown" and the developer is told; asked again later it is right, as if it had never been asked', array_intersect_key($seen, array('early' => 1, 'later' => 1, 'told' => 1)), array('early' => array('', false), 'later' => array('FR', true), 'told' => array('honeill_vcd_visitor', 'honeill_vcd_visitor')));
check('nor is the address remembered, or an answer from before the theme has named its load balancer', array_diff_key($seen, array('early' => 1, 'later' => 1, 'told' => 1, 'counted' => 1)), array('address' => '81.2.70.1', 'plugins loaded' => array('', false), 'theme loaded' => array('FR', true), 'address later' => '81.2.69.160'));
check('and it is one visitor, however often it was asked: counted once, and one entry in the log', $seen['counted'], array(array(20), 1));
unset($GLOBALS['shares_counts'], $GLOBALS['rand'], $GLOBALS['options']['honeill_vcd_cloudflare_day']);

// Names from before 1.10.0: whether anything still uses them is its own feature count, with its own yes.
$today = gmdate('Ymd');
$GLOBALS['shares_counts'] = true;
$GLOBALS['shares_list'] = 1;
apply_filters('honeill_visitor_country_detection_country_code', '');
do_action('shutdown');
honeill_visitor_country_detection_db_path();
check('a site that agreed only to the first counts notes nothing about old names', get_option('honeill_vcd_old_names_day', 'none'), 'none');
check('and sends nothing about them', array_keys(apply_filters('honeill_vcd_telemetry_metrics', array())), array('edition', 'source', 'lookups_7d', 'database_age_days'));
$GLOBALS['shares_list'] = 2;
check('once it agrees, the count is sent: no when nothing has used an old name', apply_filters('honeill_vcd_telemetry_metrics', array())['old_names'], false);
$GLOBALS['did_filter'] = array();
apply_filters('honeill_vcd_country_code', '');
honeill_vcd_db_path();
do_action('shutdown');
check('using the current names notes nothing', get_option('honeill_vcd_old_names_day', 'none'), 'none');
apply_filters('honeill_visitor_country_detection_in_eu', false);
do_action('shutdown');
check('an old filter the plugin answers notes the day once the page is done, and only the day', get_option('honeill_vcd_old_names_day'), $today);
$GLOBALS['did_filter'] = array();
check('then the count says yes', apply_filters('honeill_vcd_telemetry_metrics', array())['old_names'], true);
unset($GLOBALS['options']['honeill_vcd_old_names_day']);
honeill_visitor_country_detection_license_key();
check('so does an old function', get_option('honeill_vcd_old_names_day', 'none'), $today);
unset($GLOBALS['options']['honeill_vcd_old_names_day']);
add_filter('honeill_visitor_country_detection_prevent_page_cache', function ($prevent) { return $prevent; });
honeill_vcd_prevents_page_cache();
check('and a callback still attached to an old hook', get_option('honeill_vcd_old_names_day', 'none'), $today);
remove_all_filters('honeill_visitor_country_detection_prevent_page_cache');
unset($GLOBALS['options']['honeill_vcd_old_names_day']);
do_action('deprecated_function_run', 'some_other_plugins_function', '', '1.0');
do_action('deprecated_hook_run', 'some_other_plugins_hook', '', '1.0', '');
honeill_vcd_prevents_page_cache();
check('other plugins\' deprecated names, and old hooks nothing is attached to, note nothing', get_option('honeill_vcd_old_names_day', 'none'), 'none');
$GLOBALS['options']['honeill_vcd_old_names_day'] = gmdate('Ymd', time() - 31 * DAY_IN_SECONDS);
check('a use more than 30 days ago no longer counts', apply_filters('honeill_vcd_telemetry_metrics', array())['old_names'], false);
unset($GLOBALS['shares_counts'], $GLOBALS['shares_list'], $GLOBALS['options']['honeill_vcd_old_names_day']);

// --- 1.9.0: downloads are checked against MaxMind's SHA-256 (#15). --------------------------------------
$tmp = sys_get_temp_dir() . '/honeill-vcd-test/sum.tmp';
$sum = hash('sha256', 'archive');
$GLOBALS['options']['honeill_vcd_account_id'] = '123456';
$GLOBALS['http'] = array(array(302, '', 'https://storage.example/x'), array(200, $sum . '  GeoLite2-Country_20261211.tar.gz' . "\n"));
check('MaxMind\'s checksum is read from its .sha256 file', honeill_vcd_fetch_checksum('KEY123', '123456', 'GeoLite2-Country', $tmp), $sum);
check('the checksum file is asked for with the tar.gz.sha256 suffix', strpos($GLOBALS['requests'][0], 'suffix=tar.gz.sha256') !== false, true);
check('and the temporary file is removed', file_exists($tmp), false);
$GLOBALS['http'] = array(array(302, '', 'https://storage.example/x'), array(200, '<html>nope</html>'));
check('an unreadable checksum is an error', honeill_vcd_fetch_checksum('KEY123', '123456', 'GeoLite2-Country', $tmp)->get_error_code(), 'honeill_vcd_checksum');
$GLOBALS['http'] = array(array(429, ''));
check('MaxMind\'s download limit has its own message', honeill_vcd_fetch_checksum('KEY123', '123456', 'GeoLite2-Country', $tmp)->get_error_code(), 'honeill_vcd_limit');

require_once dirname(__DIR__) . '/vendor/autoload.php';
$GLOBALS['options']['honeill_vcd_license_key'] = 'KEY123';
unset($GLOBALS['options']['honeill_vcd_folder'], $GLOBALS['options']['honeill_vcd_file']);
honeill_vcd_migrate_dir();
$store = honeill_vcd_dir();
@mkdir($store, 0777, true);
file_put_contents(honeill_vcd_db_path(), 'the current database');
$archive = gzencode(tar_entry('GeoLite2-Country_20261211/GeoLite2-Country.mmdb', 'not a real database') . str_repeat("\0", 1024));
$ok = hash('sha256', $archive);
$GLOBALS['http'] = array(array(302, '', 'https://s/1'), array(200, str_repeat('0', 64)), array(302, '', 'https://s/2'), array(200, $archive), array(302, '', 'https://s/3'), array(200, str_repeat('0', 64)));
$result = honeill_vcd_download_database();
check('an archive that doesn\'t match the checksum is rejected', is_wp_error($result) ? $result->get_error_code() : $result, 'honeill_vcd_checksum');
check('the current database is kept', file_get_contents(honeill_vcd_db_path()), 'the current database');
check('nothing is left behind', glob($store . '/*.tmp'), array());
$GLOBALS['http'] = array(array(302, '', 'https://s/1'), array(200, str_repeat('0', 64)), array(302, '', 'https://s/2'), array(200, $archive), array(302, '', 'https://s/3'), array(200, $ok . '  x.tar.gz'));
$result = honeill_vcd_download_database();
check('a new release between the two requests is checked against its own checksum', is_wp_error($result) ? $result->get_error_code() : $result, 'honeill_vcd_invalid');
check('a matching archive still has to be a real database', file_get_contents(honeill_vcd_db_path()), 'the current database');
honeill_vcd_delete_files($store);

// --- 1.9.0: one database per network when network-activated (#14). ------------------------------------
$GLOBALS['multisite'] = true;
check('activated per site on a network, each site keeps its own settings', honeill_vcd_network_wide(), false);
$self = substr((string) key(array_filter($GLOBALS['filters'], function ($hook) { return strpos($hook, 'plugin_action_links_') === 0; }, ARRAY_FILTER_USE_KEY)), strlen('plugin_action_links_')); // the plugin's own basename
$GLOBALS['site_options']['active_sitewide_plugins'] = array($self => time());
check('network-activated, the licence and database are shared', honeill_vcd_network_wide(), true);
check('and changing them needs a network administrator', honeill_vcd_licence_cap(), 'manage_network_options');
$GLOBALS['options']['honeill_vcd_license_key'] = 'MAINKEY';
$GLOBALS['options']['honeill_vcd_folder'] = 'honeill-visitor-country-detection-abcdefghij0123456789';
honeill_vcd_network_cleanup();
check('the main site\'s own licence becomes the network\'s', array(honeill_vcd_license_key(), get_option('honeill_vcd_license_key', 'gone')), array('MAINKEY', 'gone'));
check('and its database folder too, so nothing is downloaded again', basename(honeill_vcd_dir()), 'honeill-visitor-country-detection-abcdefghij0123456789');
$main_dir = honeill_vcd_dir();
switch_to_blog(2);
$GLOBALS['options']['honeill_vcd_license_key'] = 'SITE2KEY';
$GLOBALS['options']['honeill_vcd_folder'] = 'honeill-visitor-country-detection-zzzzzzzzzz0123456789';
$own_dir = sys_get_temp_dir() . '/honeill-vcd-test/sites/2/honeill-visitor-country-detection-zzzzzzzzzz0123456789';
@mkdir($own_dir, 0777, true);
file_put_contents($own_dir . '/GeoLite2-Country-zzzzzzzzzz0123456789.mmdb', 'x');
file_put_contents($own_dir . '/index.html', '');
file_put_contents($own_dir . '/.htaccess', '');
$GLOBALS['scheduled']['honeill_vcd_refresh'] = time();
unset($GLOBALS['options']['honeill_vcd_network']);
honeill_vcd_network_cleanup();
check('another site\'s own copy is deleted, with its folder', file_exists($own_dir), false);
check('its own key and schedule go', array(get_option('honeill_vcd_license_key', 'gone'), isset($GLOBALS['scheduled']['honeill_vcd_refresh'])), array('gone', false));
check('every site uses the main site\'s folder', honeill_vcd_dir(), $main_dir);
check('and the main site\'s edition', honeill_vcd_edition(), 'GeoLite2-Country');
honeill_vcd_maybe_schedule();
check('only the main site schedules updates', isset($GLOBALS['scheduled']['honeill_vcd_refresh']), false);
honeill_vcd_on_keeper('honeill_vcd_maybe_schedule');
check('a key saved on another site books them there at once', array(isset($GLOBALS['scheduled']['honeill_vcd_refresh']), $GLOBALS['blog_id']), array(true, 2));
restore_current_blog();
unset($GLOBALS['multisite'], $GLOBALS['site_options']);
$GLOBALS['options']['honeill_vcd_license_key'] = 'KEY123';

// --- 1.8.0: keys, page caching. ----------------------------------------------------------------------
check('a MaxMind licence key is accepted', honeill_vcd_valid_key('abcDEF_1234567890abcdefGHIJ_klmnopqrstuv'), true);
check('an older 16-character key is accepted', honeill_vcd_valid_key('A1b2C3d4E5f6G7h8'), true);
check('an empty field keeps the saved key', honeill_vcd_valid_key(''), true);
check('a typical password is refused', honeill_vcd_valid_key('Summer!2024#pass'), false);
check('a short word is refused', honeill_vcd_valid_key('admin'), false);
check('page caching is left alone by default', honeill_vcd_prevents_page_cache(), false);
$GLOBALS['options']['honeill_vcd_no_page_cache'] = '1';
check('the page-cache setting can be turned on', honeill_vcd_prevents_page_cache(), true);
unset($GLOBALS['options']['honeill_vcd_no_page_cache']);

// --- wp-config constants (last: a constant can't be taken back). --------------------------------------
check('wp-config constants: nothing set means nothing found', honeill_vcd_config('LICENSE_KEY'), '');
define('HONEILL_VISITOR_COUNTRY_DETECTION_ACCOUNT_ID', '12 34');
check('wp-config constants: the name used before 1.10.0 still works', honeill_vcd_account_id(), '1234');
define('HONEILL_VCD_ACCOUNT_ID', '5678');
check('wp-config constants: the new name wins', honeill_vcd_account_id(), '5678');
$GLOBALS['shares_counts'] = true;
$GLOBALS['shares_list'] = 2;
check('wp-config constants: one under its old name counts as an old name in use', apply_filters('honeill_vcd_telemetry_metrics', array())['old_names'], true);
unset($GLOBALS['shares_counts'], $GLOBALS['shares_list']);
define('HONEILL_VISITOR_COUNTRY_DETECTION_LICENSE_KEY', 'OLDNAME');
check('wp-config constants: the licence key under its old name wins over the saved one', honeill_visitor_country_detection_license_key(), 'OLDNAME');
define('HONEILL_VCD_LICENSE_KEY', 'NEWNAME');
check('wp-config constants: and the new name over both', honeill_visitor_country_detection_license_key(), 'NEWNAME');

// The one-time upgrade has its own stand-ins, so it runs in its own process
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/upgrade.php'), $upgrade_failed);
$failures += $upgrade_failed ? 1 : 0;
// So have the checks of what every HONeill plugin shares
foreach (array('telemetry', 'logger', 'uninstall') as $shared) {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/' . $shared . '.php'), $shared_failed);
    $failures += $shared_failed ? 1 : 0;
}

echo $failures ? "\n{$failures} check(s) failed.\n" : "\nAll checks passed.\n";
exit($failures ? 1 : 0);
