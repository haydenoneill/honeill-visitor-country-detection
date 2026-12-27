<?php
/**
 * Where things are kept: the settings (the site's, or the network's when network-activated), the wp-config
 * constants, and the uploads folder and file the MaxMind database lives in.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Values the log must never contain: the licence key, and where the database is kept (its random names are what
 * keep it out of reach). The file comes before its folder, so that both names go.
 */
function honeill_vcd_secrets() {
    return array(honeill_vcd_license_key(), honeill_vcd_db_path(), honeill_vcd_dir());
}

/**
 * True when the plugin is network-activated on multisite. Then every site shares one database, one
 * licence and one update schedule, run from the main site, so MaxMind is asked once, not once per site.
 */
function honeill_vcd_network_wide() {
    if (!is_multisite()) {
        return false;
    }
    $network = (array) get_site_option('active_sitewide_plugins', array());
    return isset($network[plugin_basename(HONEILL_VCD_FILE)]);
}

/** The settings that belong to the whole network when it is network-activated: the licence and the database. */
function honeill_vcd_shared_options() {
    return array('license_key', 'account_id', 'folder', 'file', 'build_epoch', 'last_updated', 'last_error', 'edition');
}

/** Read one of honeill_vcd_shared_options() from the site, or from the network when shared. */
function honeill_vcd_get($name, $fallback = '') {
    $option = 'honeill_vcd_' . $name;
    return honeill_vcd_network_wide() ? get_site_option($option, $fallback) : get_option($option, $fallback);
}

function honeill_vcd_set($name, $value, $autoload = false) {
    $option = 'honeill_vcd_' . $name;
    return honeill_vcd_network_wide() ? update_site_option($option, $value) : update_option($option, $value, $autoload);
}

/** Only succeeds when the option doesn't exist yet, so two requests can't both claim it. */
function honeill_vcd_add($name, $value) {
    $option = 'honeill_vcd_' . $name;
    return honeill_vcd_network_wide() ? add_site_option($option, $value) : add_option($option, $value);
}

function honeill_vcd_delete($name) {
    $option = 'honeill_vcd_' . $name;
    return honeill_vcd_network_wide() ? delete_site_option($option) : delete_option($option);
}

/** The uploads folder the database lives under: the main site's when it is shared across a network. */
function honeill_vcd_uploads_basedir() {
    if (honeill_vcd_network_wide() && !is_main_site()) {
        switch_to_blog(get_main_site_id());
        $uploads = wp_upload_dir(null, false);
        restore_current_blog();
    } else {
        $uploads = wp_upload_dir(null, false); // false: don't create this month's uploads folder on every request
    }
    return $uploads['basedir'];
}

/** Who may change the licence or the database: network administrators when they are shared across a network. */
function honeill_vcd_licence_cap() {
    return honeill_vcd_network_wide() ? 'manage_network_options' : 'manage_options';
}

/** The pre-1.3.0 storage folder — a fixed, guessable name, kept only to migrate away from it. */
function honeill_vcd_legacy_dir() {
    return trailingslashit(honeill_vcd_uploads_basedir()) . 'honeill-visitor-country-detection';
}

/**
 * Where the downloaded database lives — in uploads, NOT the plugin folder (survives updates).
 * The folder name carries a random suffix so the licensed file has no guessable URL: the .htaccess
 * block only works on Apache, and nginx (including nginx serving static files in front of Apache)
 * ignores it. Until the one-time migration has run, the pre-1.3.0 folder is used.
 */
function honeill_vcd_dir() {
    $folder = (string) honeill_vcd_get('folder', '');

    if (preg_match('/^honeill-visitor-country-detection-[a-z0-9]{20}$/', $folder)) {
        return trailingslashit(honeill_vcd_uploads_basedir()) . $folder;
    }

    return honeill_vcd_legacy_dir();
}

/**
 * Give the storage folder — and the database file inside it — random names, moving an existing
 * pre-1.3.x folder/file across. The random file name matters on servers that list directory
 * contents: the uploads listing can reveal the folder, but the folder's own index.html hides the
 * file. Runs from admin_init, activation and before a download — never on a visitor request.
 * add_option() only succeeds once, so two simultaneous requests can't each pick a different name.
 */
function honeill_vcd_migrate_dir() {
    if (!preg_match('/^honeill-visitor-country-detection-[a-z0-9]{20}$/', (string) honeill_vcd_get('folder', ''))) {
        honeill_vcd_delete('folder'); // clear an invalid value so add_option() can claim the name
        $folder = 'honeill-visitor-country-detection-' . strtolower(wp_generate_password(20, false, false));
        if (!honeill_vcd_add('folder', $folder)) {
            return;
        }

        $legacy = honeill_vcd_legacy_dir();
        $target = trailingslashit(honeill_vcd_uploads_basedir()) . $folder;

        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- moving our own uploads subfolder.
        if (is_dir($legacy) && !@rename($legacy, $target)) {
            honeill_vcd_delete('folder'); // keep using the old folder; retried on the next admin load
            return;
        }
    }

    if (honeill_vcd_installed_edition() === '') {
        $dir = honeill_vcd_dir();
        $old = $dir . '/GeoLite2-Country.mmdb';
        honeill_vcd_delete('file');
        $file = 'GeoLite2-Country-' . strtolower(wp_generate_password(20, false, false)) . '.mmdb';
        if (!honeill_vcd_add('file', $file)) {
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- renaming our own file inside our uploads subfolder.
        if (file_exists($old) && !@rename($old, $dir . '/' . $file)) {
            honeill_vcd_delete('file'); // keep the old name; retried on the next admin load
        }
    }
}

function honeill_vcd_db_path() {
    $file = (string) honeill_vcd_get('file', '');
    if (honeill_vcd_installed_edition() === '') {
        $file = 'GeoLite2-Country.mmdb'; // until the one-time migration has run
    }
    return honeill_vcd_dir() . '/' . $file;
}

/**
 * Which MaxMind database to download: GeoLite2-Country (default) or GeoLite2-City, which holds the
 * same country, continent and EU data plus city-level fields. Add-ons (Honeill Visitor City
 * Detection) choose City through the `honeill_vcd_edition` filter. Anything
 * else is ignored. When the database is shared across a network, the main site's choice applies.
 */
function honeill_vcd_edition() {
    if (honeill_vcd_network_wide() && !is_main_site()) {
        $edition = honeill_vcd_get('edition', 'GeoLite2-Country'); // shared across a network: the main site's choice
    } else {
        $edition = apply_filters('honeill_vcd_edition', 'GeoLite2-Country');
    }
    return in_array($edition, array('GeoLite2-Country', 'GeoLite2-City'), true) ? $edition : 'GeoLite2-Country';
}

/** The edition of the stored database file name ('GeoLite2-Country' or 'GeoLite2-City'), or '' before the one-time rename. */
function honeill_vcd_installed_edition() {
    $file = (string) honeill_vcd_get('file', '');
    return preg_match('/^(GeoLite2-(?:Country|City))-[a-z0-9]{20}\.mmdb$/', $file, $m) ? $m[1] : '';
}

/**
 * A value set in wp-config.php: HONEILL_VCD_LICENSE_KEY or HONEILL_VCD_ACCOUNT_ID, or the longer
 * HONEILL_VISITOR_COUNTRY_DETECTION_… name used before 1.10.0, which still works. '' when not set.
 */
function honeill_vcd_config($name) {
    foreach (array('HONEILL_VCD_' . $name, 'HONEILL_VISITOR_COUNTRY_DETECTION_' . $name) as $constant) {
        if (defined($constant) && constant($constant)) {
            return (string) constant($constant);
        }
    }
    return '';
}

/** Licence key: a wp-config constant wins (keeps it out of the DB); otherwise the saved option. */
function honeill_vcd_license_key() {
    $config = honeill_vcd_config('LICENSE_KEY');
    return $config !== '' ? $config : (string) honeill_vcd_get('license_key', '');
}

/** MaxMind account ID (needed for MaxMind's current download endpoint). A wp-config constant wins. */
function honeill_vcd_account_id() {
    $config = honeill_vcd_config('ACCOUNT_ID');
    return preg_replace('/\D/', '', $config !== '' ? $config : (string) honeill_vcd_get('account_id', ''));
}
