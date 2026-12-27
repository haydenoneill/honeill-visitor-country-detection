<?php
/**
 * The MaxMind database on disk: downloading, checking and unpacking it, keeping it out of reach, and
 * deleting it when MaxMind's licence says it must go.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * MaxMind's GeoLite licence requires an outdated database to be destroyed within 30 days of a
 * newer release, and every copy to be destroyed when the licence ends. Runs daily and on admin
 * page loads: a database that hasn't been updated for 30 days is deleted, with the reason recorded
 * so the settings screen can explain it.
 */
function honeill_vcd_enforce_licence() {
    honeill_vcd_delete_stale_downloads();

    // No key any more (for example the wp-config constant was removed): the licence has ended, so the data goes.
    if (honeill_vcd_license_key() === '' && is_readable(honeill_vcd_db_path())) {
        honeill_vcd_delete_database();
        wp_clear_scheduled_hook('honeill_vcd_refresh');
        wp_clear_scheduled_hook('honeill_vcd_switch');
        Honeill_VCD_Logger::warning('licence_removed_database', __('The database was deleted because no MaxMind licence key is set any more.', 'honeill-visitor-country-detection'));
        return;
    }

    $age = honeill_vcd_db_age_days();
    if ($age === null || $age <= HONEILL_VCD_MAX_AGE_DAYS) {
        return;
    }
    honeill_vcd_delete_database();
    Honeill_VCD_Logger::warning('licence_expired_database', __('The database was deleted because it hadn\'t been updated for 30 days (MaxMind licence).', 'honeill-visitor-country-detection'), array('age_days' => $age));
    honeill_vcd_set('last_error', array(
        'time' => time(),
        /* translators: %d: number of days. */
        'message' => sprintf(__('The database hadn\'t been updated for %d days, so it was deleted, as MaxMind\'s licence requires. Fix the problem with the updates (see the last error), then click "Update database now".', 'honeill-visitor-country-detection'), $age),
    ), false);
}
add_action('honeill_vcd_licence_check', 'honeill_vcd_enforce_licence');
add_action('honeill_vcd_licence_check', array('Honeill_VCD_Logger', 'prune'));
add_action('wp_privacy_delete_old_export_files', array('Honeill_VCD_Logger', 'prune')); // hourly, and WordPress books it on every site: on a network only the main site has the licence check, and every site has a log
add_action('admin_init', 'honeill_vcd_enforce_licence');

/** Delete every copy of the database this plugin has downloaded (and any half-finished download). */
function honeill_vcd_delete_database() {
    honeill_vcd_delete_files(honeill_vcd_dir());
    honeill_vcd_delete('last_updated');
    honeill_vcd_delete('build_epoch');
}

/** Delete the databases and download leftovers in one storage folder. */
function honeill_vcd_delete_files($dir) {
    $files = array_merge((array) glob($dir . '/GeoLite2-*.mmdb'), (array) glob($dir . '/GeoLite2-*.tmp'));
    foreach ($files as $file) {
        if (is_string($file) && is_file($file)) {
            wp_delete_file($file);
        }
    }
}

/** Leftovers from a download that was cut off (a full archive or database each) go after an hour. */
function honeill_vcd_delete_stale_downloads() {
    foreach ((array) glob(honeill_vcd_dir() . '/GeoLite2-*.tmp') as $file) {
        if (is_string($file) && is_file($file) && time() - (int) filemtime($file) > HOUR_IN_SECONDS) {
            wp_delete_file($file);
        }
    }
}

/** Size ceilings for the download (Country ~5 MB, City ~35 MB today) and for the unpacked database (Country ~10 MB, City ~65 MB). */
const HONEILL_VCD_MAX_DOWNLOAD = 128 * 1024 * 1024;
const HONEILL_VCD_MAX_UNPACKED = 256 * 1024 * 1024;

/**
 * Download the newest database of the chosen edition and atomically swap it in. Records the
 * outcome (last updated / last error) so a failing weekly update is visible on the settings screen.
 * Returns true on success or a WP_Error describing what went wrong.
 */
function honeill_vcd_update_database() {
    $edition = honeill_vcd_edition();
    $result = honeill_vcd_download_database();

    if (is_wp_error($result)) {
        // Never let the key reach the screen or the database via an error message.
        $key = honeill_vcd_license_key();
        $message = $key !== '' ? str_replace(array($key, rawurlencode($key)), '••••', $result->get_error_message()) : $result->get_error_message();
        $result = new WP_Error($result->get_error_code(), $message);

        honeill_vcd_set('last_error', array('time' => time(), 'message' => $result->get_error_message()), false);
        Honeill_VCD_Logger::error($result->get_error_code(), $result->get_error_message(), array('edition' => $edition));
    } else {
        honeill_vcd_set('last_updated', time(), false);
        honeill_vcd_delete('last_error');
        Honeill_VCD_Logger::info('database_updated', __('The database was downloaded and installed.', 'honeill-visitor-country-detection'), array('edition' => $edition, 'bytes' => (int) @filesize(honeill_vcd_db_path()))); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- informational only
    }

    return $result;
}

function honeill_vcd_download_database() {
    $key = honeill_vcd_license_key();
    if ($key === '') {
        return new WP_Error('honeill_vcd_no_key', __('No MaxMind licence key is set.', 'honeill-visitor-country-detection'));
    }
    if (!function_exists('gzopen')) {
        return new WP_Error('honeill_vcd_no_zlib', __('The PHP zlib extension is required to unpack the database. Ask your host to enable it.', 'honeill-visitor-country-detection'));
    }
    if (!class_exists('MaxMind\\Db\\Reader')) {
        return new WP_Error('honeill_vcd_no_reader', __('The bundled MaxMind reader library is missing. Reinstall the plugin.', 'honeill-visitor-country-detection'));
    }

    honeill_vcd_migrate_dir();
    honeill_vcd_delete_stale_downloads();

    $dir = honeill_vcd_dir();
    if (!wp_mkdir_p($dir)) {
        return new WP_Error('honeill_vcd_no_dir', __('Could not create the storage folder inside wp-content/uploads.', 'honeill-visitor-country-detection'));
    }
    honeill_vcd_protect_dir($dir);

    $edition = honeill_vcd_edition();
    $space = honeill_vcd_check_space($dir, $edition);
    if (is_wp_error($space)) {
        return $space;
    }

    // Unique per run: two overlapping updates (cron + the button) never share a half-written file.
    $run = strtolower(wp_generate_password(8, false, false));
    $account_id = honeill_vcd_account_id();
    $sum_file = $dir . '/' . $edition . '-' . $run . '.sha256.tmp';
    $checksum = honeill_vcd_fetch_checksum($key, $account_id, $edition, $sum_file);
    if (is_wp_error($checksum)) {
        return $checksum;
    }

    $archive = $dir . '/' . $edition . '-' . $run . '.tar.gz.tmp';
    $fetched = honeill_vcd_fetch_archive($key, $account_id, $edition, $archive);
    if (is_wp_error($fetched)) {
        wp_delete_file($archive);
        return $fetched;
    }

    // MaxMind may have published a new release between the two requests, so a mismatch is checked once more against the current checksum.
    $actual = (string) hash_file('sha256', $archive);
    if (!hash_equals($checksum, $actual)) {
        $checksum = honeill_vcd_fetch_checksum($key, $account_id, $edition, $sum_file);
        if (is_wp_error($checksum) || !hash_equals($checksum, $actual)) {
            wp_delete_file($archive);
            return new WP_Error('honeill_vcd_checksum', __('The download didn\'t match the checksum MaxMind publishes for it, so it was discarded and the existing database was kept. This is usually a download that was cut short: try again later.', 'honeill-visitor-country-detection'));
        }
    }

    // Same edition: overwrite the current file. Switching edition: a new file name, so the old
    // database keeps serving lookups until the new one is in place.
    $old = honeill_vcd_db_path();
    $switching = honeill_vcd_installed_edition() !== $edition;
    $file = $switching ? $edition . '-' . strtolower(wp_generate_password(20, false, false)) . '.mmdb' : basename($old);
    $dest = $dir . '/' . $file;
    $tmp = $dest . '.' . $run . '.tmp';

    $extracted = honeill_vcd_extract_mmdb($archive, $tmp);
    wp_delete_file($archive);

    if (!$extracted) {
        wp_delete_file($tmp);
        return new WP_Error('honeill_vcd_extract', __('The download wasn\'t a valid GeoLite2 archive. Check the licence key and account ID, then try again.', 'honeill-visitor-country-detection'));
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
        return new WP_Error('honeill_vcd_invalid', __('The downloaded database failed its integrity check, so the existing one was kept.', 'honeill-visitor-country-detection'));
    }

    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic swap inside our own uploads subfolder; WP_Filesystem has no atomic rename.
    if (!rename($tmp, $dest)) { // a half-written file is never read
        wp_delete_file($tmp);
        return new WP_Error('honeill_vcd_write', __('The database downloaded but could not be saved. Check that wp-content/uploads is writable.', 'honeill-visitor-country-detection'));
    }

    honeill_vcd_set('build_epoch', $built, true);

    if ($switching) {
        honeill_vcd_set('file', $file, true);
        if ($old !== $dest && is_file($old)) {
            wp_delete_file($old); // MaxMind's licence: no copies kept beyond the one in use
        }
        Honeill_VCD_Logger::info('edition_switched', __('Switched to a different MaxMind database edition.', 'honeill-visitor-country-detection'), array('edition' => $edition));
    }

    return true;
}

/**
 * Refuse a download that can't fit: the archive, the new database and the old one can briefly
 * exist together. Skipped where hosts disable disk_free_space().
 */
function honeill_vcd_check_space($dir, $edition) {
    $unpacked = $edition === 'GeoLite2-City' ? 80 * 1024 * 1024 : 12 * 1024 * 1024;
    $free = function_exists('disk_free_space') ? @disk_free_space($dir) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- returns false when disabled or unsupported
    if ($free === false || $free >= 3 * $unpacked) {
        return true;
    }
    return new WP_Error('honeill_vcd_disk', sprintf(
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
function honeill_vcd_fetch_archive($key, $account_id, $edition, $file, $suffix = 'tar.gz') {
    $stream = array('timeout' => 300, 'stream' => true, 'filename' => $file, 'limit_response_size' => HONEILL_VCD_MAX_DOWNLOAD);

    if ($account_id !== '') {
        $response = wp_safe_remote_get('https://download.maxmind.com/geoip/databases/' . $edition . '/download?suffix=' . $suffix, array(
            'timeout' => 60,
            'redirection' => 0,
            'headers' => array(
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
                'edition_id' => $edition,
                'license_key' => rawurlencode($key),
                'suffix' => $suffix,
            ),
            'https://download.maxmind.com/app/geoip_download'
        ), $stream);

        if (is_wp_error($response)) {
            return $response;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
    }

    if ($code === 401 || $code === 403) {
        return new WP_Error('honeill_vcd_auth', __('MaxMind rejected the licence key or account ID (HTTP 401/403). A key you\'ve only just created can take a few minutes to start working, so wait five minutes and try again; otherwise check both values.', 'honeill-visitor-country-detection'));
    }
    if ($code === 429) {
        return new WP_Error('honeill_vcd_limit', __('MaxMind is limiting downloads for this account at the moment (HTTP 429). This happens after several downloads or failed attempts in a day. Wait a few hours, then try again.', 'honeill-visitor-country-detection'));
    }
    if ($code !== 200) {
        /* translators: %d: HTTP status code */
        return new WP_Error('honeill_vcd_http', sprintf(__('MaxMind returned HTTP %d. Try again later.', 'honeill-visitor-country-detection'), $code));
    }

    return true;
}

/**
 * The SHA-256 MaxMind publishes for the edition's current archive (64 lowercase hex characters), or a
 * WP_Error. Fetched the same way as the archive, into $file, which is deleted again.
 */
function honeill_vcd_fetch_checksum($key, $account_id, $edition, $file) {
    $fetched = honeill_vcd_fetch_archive($key, $account_id, $edition, $file, 'tar.gz.sha256');
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- a small local file this request just downloaded.
    $body = is_wp_error($fetched) ? '' : (string) @file_get_contents($file, false, null, 0, 1024);
    wp_delete_file($file);
    if (is_wp_error($fetched)) {
        return $fetched;
    }
    if (!preg_match('/^([a-f0-9]{64})(?:\s|$)/i', trim($body), $m)) {
        return new WP_Error('honeill_vcd_checksum', __('MaxMind\'s checksum for the download couldn\'t be read, so nothing was downloaded and the existing database was kept. Try again later.', 'honeill-visitor-country-detection'));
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
function honeill_vcd_extract_mmdb($archive, $dest) {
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

        if ($read + $padded > HONEILL_VCD_MAX_UNPACKED) {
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
function honeill_vcd_protect_dir($dir) {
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
