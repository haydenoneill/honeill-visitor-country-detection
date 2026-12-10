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
function apply_filters($hook, $value) { foreach ($GLOBALS['filters'][$hook] ?? array() as $cb) { $value = $cb($value); } return $value; }
function register_activation_hook(...$a) {}
function register_deactivation_hook(...$a) {}
function plugin_dir_path($f) { return __DIR__ . '/missing/'; }
function __($s) { return $s; }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function wp_unslash($s) { return $s; }
function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function wp_upload_dir() { return array('basedir' => sys_get_temp_dir() . '/honeill-vcd-test'); }
function trailingslashit($p) { return rtrim($p, '/') . '/'; }
function wp_cache_get() { return false; }
function wp_cache_set() { return true; }
function wp_hash($s) { return hash('sha256', 'salt' . $s); }

final class Honeill_Visitor_Country_Detection_Telemetry
{
    public static function boot(...$a) {}
}

$source = file_get_contents(__DIR__ . '/../honeill-visitor-country-detection.php');
$source = str_replace("require_once __DIR__ . '/includes/telemetry.php';", '', $source);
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

// --- Pulling the database out of a .tar.gz without PharData. ------------------------------------
function tar_entry(string $name, string $data, string $type = '0'): string
{
    $header = str_pad($name, 100, "\0") . str_repeat("\0", 24) . str_pad(decoct(strlen($data)), 11, '0', STR_PAD_LEFT) . "\0" . str_repeat("\0", 20) . $type; // mtime (12) + checksum (8), then the type flag at byte 156
    $header = str_pad($header, 512, "\0");
    return $header . str_pad($data, (int) ceil(strlen($data) / 512) * 512, "\0");
}
$tar = tar_entry('GeoLite2-Country_20261209/COPYRIGHT.txt', 'c') . tar_entry('GeoLite2-Country_20261209/GeoLite2-Country.mmdb', 'MMDB-BYTES') . str_repeat("\0", 1024);
check('the .mmdb entry is extracted', honeill_visitor_country_detection_extract_mmdb(gzencode($tar)), 'MMDB-BYTES');
check('a symlink named .mmdb is ignored', honeill_visitor_country_detection_extract_mmdb(gzencode(tar_entry('x/GeoLite2-Country.mmdb', '/etc/passwd', '2') . str_repeat("\0", 1024))), '');
check('not gzip at all', honeill_visitor_country_detection_extract_mmdb('<html>Unauthorized</html>'), '');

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

echo $failures ? "\n{$failures} check(s) failed.\n" : "\nAll checks passed.\n";
exit($failures ? 1 : 0);
