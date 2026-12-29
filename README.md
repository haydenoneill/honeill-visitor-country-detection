# HONeill Visitor Country Detection

Detect a visitor's country (ISO 3166-1 alpha-2, e.g. `GB`), continent and EU membership from their IP address, using MaxMind GeoLite2 or Cloudflare's country header when available. The results are exposed through filters, a REST endpoint and WP-CLI.

[![WordPress.org](https://img.shields.io/wordpress/plugin/v/honeill-visitor-country-detection?label=WordPress.org)](https://wordpress.org/plugins/honeill-visitor-country-detection/)
![Requires WordPress 5.6+](https://img.shields.io/badge/WordPress-5.6%2B-21759b)
![Requires PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
![License GPLv2+](https://img.shields.io/badge/license-GPLv2%2B-blue)

**Install it from WordPress.org:** <https://wordpress.org/plugins/honeill-visitor-country-detection/>

This file is for developers. Site owners: the WordPress.org description and FAQs are in [`readme.txt`](readme.txt), and the plugin has a **Help** tab under **Settings → HONeill Visitor Country Detection**. How the plugin is put together is in [`docs/architecture.md`](docs/architecture.md).

## What it does

- **The visitor's country** as a two-letter code (`GB`), their continent and whether they are in the EU, worked out on the site's own server from their IP address.
- **MaxMind's free GeoLite2 database**, downloaded with the site's own account ID and licence key, checked against MaxMind's published checksum, refreshed every week, and deleted when MaxMind's licence says it must be.
- **Cloudflare's country header** is used instead for visitors who come through Cloudflare: exact, and no lookup needed.
- **One filter to read it**, so a theme keeps working if the plugin is ever removed, plus functions, a REST endpoint for cached pages and WP-CLI.
- **An add-on for more detail:** [HONeill Visitor City Detection](https://github.com/haydenoneill/honeill-visitor-city-detection) adds city, region, postcode and time zone, and two blocks.

## Using it

```php
$country = apply_filters( 'honeill_vcd_country_code', '' ); // 'GB'
$continent = apply_filters( 'honeill_vcd_continent_code', '' ); // 'EU'
$in_eu = apply_filters( 'honeill_vcd_in_eu', false ); // false

if ( $country === 'GB' ) {
    // visitor is in the United Kingdom
}
```

It returns a two-letter code, or `''` when the country can't be determined (local IP, no database yet, and so on). Your code decides the fallback. Results are cached per IP in the object cache.

Ask on the `plugins_loaded` hook or later, as a theme always does. Any earlier, while plugins are still loading, every visitor is unknown (`''`, or `false` for `honeill_vcd_in_eu`). WordPress logs a notice for a call that early when `WP_DEBUG` is on. Until the `init` hook nothing is remembered, neither the country nor the visitor's address, because the theme may still name a proxy to trust: a later question is worked out afresh.

REST:

```
GET /wp-json/honeill-visitor-country-detection/v1/country   →   { "country": "GB", "continent": "EU", "in_eu": false }
```

The response is sent with no-cache headers, so a CDN or page cache never shares one visitor's result with another. If your pages are cached, use the REST endpoint from JavaScript rather than the filters in PHP, or turn on **Stop pages that read the country in PHP from being page-cached** (Help tab → For developers; off by default). With it on, any request that reads the country in PHP sets `DONOTCACHEPAGE`, which page-cache plugins read, and sends no-cache headers, which a CDN reads. Headers can only go out before the page does: once a page has begun, the constant alone is set. So behind a CDN, read the country before any output or use the REST endpoint, which is always right. The `honeill_vcd_prevent_page_cache` filter overrides the setting.

WP-CLI: `wp honeill-country status`, `wp honeill-country update`, `wp honeill-country lookup 81.2.69.160`, `wp honeill-country log` (and `log clear`). The settings screen also shows what it detects for you and has a test lookup box, and Site Health warns when the database is missing or out of date.

## Setup

1. Create a free MaxMind account and a licence key: <https://www.maxmind.com/en/geolite2/signup>
2. Go to **Settings → HONeill Visitor Country Detection**, enter your account ID and licence key, and click **Save & download database**.
3. The database downloads straight away and refreshes weekly through WP-Cron.

The account ID must be a number and the key letters, numbers and underscores (16–64 characters); anything else is refused with an error rather than saved. Both fields are marked so browsers and password managers don't fill them with your WordPress login.

You can keep the credentials out of the database by defining them in `wp-config.php`:

```php
define( 'HONEILL_VCD_ACCOUNT_ID', '123456' );
define( 'HONEILL_VCD_LICENSE_KEY', 'your-key' );
```

The GeoLite2 database is **not** bundled, because MaxMind's licence doesn't allow redistribution. Each site downloads its own copy with its own key.

### Multisite

Network-activated, the whole network shares one licence and one database (#14):

- The licence and database settings (`license_key`, `account_id`, `folder`, `file`, `build_epoch`, `last_updated`, `last_error`, `edition`) are network options, and the file lives under the main site's uploads folder.
- Only the main site schedules updates and decides the edition, so network-activate the City add-on too.
- Changing the licence or updating needs `manage_network_options`; site administrators see the status and the test lookup.
- On each site's next admin load or daily check, the main site's existing licence and database become the network's, and other sites' own copies, keys and schedules are removed (MaxMind's licence allows no spare copies). Network deactivation deletes the shared copy.

Activated site by site, each site keeps its own licence and database, as on a single site.

MaxMind's licence also requires outdated databases to be deleted within 30 days of a newer release, and every copy to be deleted when the licence ends. The plugin measures age from MaxMind's own build date, warns after 14 days without a successful update, stops using and deletes the database after 30, and deletes it when the key is removed or the plugin is deactivated (reactivating downloads it again). While a key is set and no database is installed, it tries a background download at most once an hour. Leftover temporary download files are cleaned up after an hour.

## Security model

- **Visitor IP:** `X-Forwarded-For` is read from the right, and only hops from trusted proxies are skipped: private/loopback addresses, Cloudflare's published ranges, and anything you add. Entries a visitor adds themselves are ignored. Cloudflare's `CF-IPCountry` is only believed when the request really came through Cloudflare.
  - Add your own CDN or load balancer: `honeill_vcd_trusted_proxies` (array of CIDR strings)
  - Replace the IP entirely: `honeill_vcd_client_ip`
- **Licensed file:** it is stored in `wp-content/uploads` under a random folder *and* file name, and blocked by `.htaccess` on Apache. It has no guessable URL, even on servers that list folder contents.
- **Downloads:** MaxMind's current endpoint is used with HTTP Basic auth, so the key is never put in a URL. The storage redirect is followed without credentials. Size and unpacked size are capped, and free disk space is checked first. The archive is streamed to disk and unpacked a chunk at a time without Phar, so memory use stays small even for the City database. Every download is checked against the SHA-256 MaxMind publishes for it (`suffix=tar.gz.sha256`, fetched first and again on a mismatch in case a release landed in between), then opened and checked to be the edition asked for, before it atomically replaces the current one (#15).
- The licence key is write-only in the admin and scrubbed from every error message.

Use the country for content, never for access control: a VPN changes it.

## Public API

Themes, other plugins and the [Visitor City Detection](https://github.com/haydenoneill/honeill-visitor-city-detection) add-on rely on these. They are never removed in a minor release (the names used before 1.10.0 still work: see below), and `tests/run.php` fails if one changes (plugin standard §1).

| Kind | Name | Returns / does |
|---|---|---|
| Filter | `honeill_vcd_country_code` | Visitor's ISO 3166-1 alpha-2 code, or `''` |
| Filter | `honeill_vcd_continent_code` | Continent code (`AF`, `AN`, `AS`, `EU`, `NA`, `OC`, `SA`), or `''` |
| Filter | `honeill_vcd_in_eu` | `true` when the visitor is in an EU member state |
| Filter | `honeill_vcd_trusted_proxies` | Extra proxy CIDR ranges to trust |
| Filter | `honeill_vcd_client_ip` | Replace the detected visitor IP |
| Filter | `honeill_vcd_edition` | `'GeoLite2-Country'` (default) or `'GeoLite2-City'` |
| Filter | `honeill_vcd_prevent_page_cache` | `true` to keep pages that read the country in PHP out of page caches (default: the setting, off) |
| Function | `honeill_vcd_lookup( $ip )` | `[ 'country', 'continent', 'in_eu' ]` for any IP, uncached |
| Function | `honeill_vcd_visitor()` | The same for the current visitor (cached, Cloudflare-aware) |
| Function | `honeill_vcd_client_ip()` | The visitor's IP after proxy handling |
| Function | `honeill_vcd_resolve()` | `[ 'ip', 'cloudflare' ]`: the IP and whether the request came through Cloudflare |
| Function | `honeill_vcd_reader()` | The open `MaxMind\Db\Reader`, or `false` (for reading extra fields, such as City data) |
| Function | `honeill_vcd_edition()` / `_installed_edition()` | The edition asked for / the edition installed |
| Function | `honeill_vcd_check_edition()` | Schedules a download when they differ (call from an add-on's activation and deactivation hooks) |
| Function | `honeill_vcd_update_database()` | Download now: `true` or `WP_Error` |
| Function | `honeill_vcd_db_age_days()` | Age of the installed database in days, or `null` |
| Function | `honeill_vcd_eu_countries()` | The 27 EU member state codes |
| Function | `honeill_vcd_db_path()`, `honeill_vcd_license_key()`, `honeill_vcd_account_id()` | Where the database file is; the MaxMind key and account ID in use (from `wp-config.php` or the settings). Never print the key |
| Function | `honeill_vcd_settings_tabs()` | Settings-screen tabs, slug => label (Settings first; Diagnostics, slug `logs`, then Help, slug `help`, last) |
| Filter | `honeill_vcd_settings_tabs` | Add a tab: `$tabs['city'] = 'City';` |
| Action | `honeill_vcd_settings_tab_{slug}` | Render your tab's content |
| Action | `honeill_vcd_logs_tab_after` | Add a section below the Diagnostics tab |
| Function | `honeill_vcd_help_url( $section = '' )`, `honeill_vcd_help_steps( array )`, `honeill_vcd_help_terms( array, $code = false )`, `honeill_vcd_help_code( string )` | The Help tab's address, and the helpers its sections are built with (escaped HTML: a numbered list, a definition list, a code block) |
| Action | `honeill_vcd_licence_check` | Runs daily: add-ons hook their own housekeeping to it |
| Filter | `honeill_vcd_help_sections` | Add to the Help tab: sections are `start`, `settings`, `troubleshooting`, `privacy`, `developers`, `support`, each `[ 'title', 'html' ]` |
| Filter | `honeill_vcd_log_days`, `honeill_vcd_log_max_rows`, `honeill_vcd_telemetry_metrics` | Log retention (30 days, 1,000 rows); the feature counts sent with usage statistics, when shared |
| Constant | `HONEILL_VCD_ACCOUNT_ID`, `HONEILL_VCD_LICENSE_KEY` | Define in `wp-config.php` to keep the MaxMind details out of the database |
| Constant | `HONEILL_VCD_VERSION` | The running version |
| REST | `GET /wp-json/honeill-visitor-country-detection/v1/country` | `{ country, continent, in_eu }`, never cached |
| WP-CLI | `wp honeill-country status \| update \| lookup <ip> \| log [clear]` | |

### Names from before 1.10.0

Until 1.10.0 every name used the full slug as its prefix. Those names still work, so a theme or add-on written for them doesn't break, and they are **deprecated**: use the `honeill_vcd_` names in new code, and move existing code across when you next touch it. They will only be removed in a major release, after every known site has moved. From 1.11.0, sites that agree to it share whether anything on them still uses one of these names (yes or no, nothing more), which is how that is judged.

| Was | Now | While the old name is in use |
|---|---|---|
| `apply_filters( 'honeill_visitor_country_detection_country_code', '' )`, `…_continent_code`, `…_in_eu` | `honeill_vcd_country_code`, `honeill_vcd_continent_code`, `honeill_vcd_in_eu` | Answered exactly as the new one, with no notice |
| `add_filter( 'honeill_visitor_country_detection_trusted_proxies', … )`, `…_client_ip`, `…_edition`, `…_prevent_page_cache`, `…_settings_tabs`, `…_log_days`, `…_log_max_rows`, `…_telemetry_metrics` | the same name with `honeill_vcd_` | Still run; WordPress logs a deprecation notice when `WP_DEBUG` is on |
| `add_action( 'honeill_visitor_country_detection_settings_tab_{slug}', … )`, `…_logs_tab_after` | `honeill_vcd_settings_tab_{slug}`, `honeill_vcd_logs_tab_after` | Still run, with the same notice |
| `honeill_visitor_country_detection_lookup()`, `_visitor()`, `_client_ip()`, `_resolve()`, `_reader()`, `_edition()`, `_installed_edition()`, `_check_edition()`, `_update_database()`, `_db_age_days()`, `_db_path()`, `_license_key()`, `_account_id()`, `_eu_countries()`, `_settings_tabs()` | the same name with `honeill_vcd_` | Still work (`_deprecated_function()` notice when `WP_DEBUG` is on) |
| `HONEILL_VISITOR_COUNTRY_DETECTION_ACCOUNT_ID`, `…_LICENSE_KEY` in `wp-config.php` | `HONEILL_VCD_ACCOUNT_ID`, `HONEILL_VCD_LICENSE_KEY` | Still read; the new name wins if both are set |
| `HONEILL_VISITOR_COUNTRY_DETECTION_VERSION` | `HONEILL_VCD_VERSION` | Still defined |

Unchanged, because they are addresses or stored content: the settings screen (`options-general.php?page=honeill-visitor-country-detection`, screen ID `settings_page_honeill-visitor-country-detection`), the REST route, `wp honeill-country`, the text domain, and the `honeill-visitor-country-detection-…` folder in uploads.

Saved options, the log table, scheduled events and user meta are moved to the new names by `includes/upgrade.php`, once per site, on the first request after updating. `tests/run.php` checks both sets of names, and `tests/upgrade.php` the move.

## Naming and layout

Every HONeill plugin follows the same standard (workspace `docs/wordpress-plugin-standard.md` §8):

- **One prefix:** `honeill_vcd_` for functions, options, transients, cron hooks, hooks, nonce and admin-post actions and the log table; `Honeill_VCD_…` / `HONEILL_VCD_…` for classes and constants (the `wp-config.php` ones included); `honeill-vcd-` for CSS classes, HTML ids and script and style handles; `honeillVcd` for the script's localised object. Names that are URLs or stored content keep the slug or their existing form: the folder and main file, the text domain, the admin page slug and screen ID, the REST namespace, `wp honeill-country` and the database's folder in uploads.
- **Layout:** a short main file, then prefixed functions with one file per area in `includes/`; admin CSS and JS in `assets/`; MaxMind's reader in `vendor/`. `includes/logger.php`, `includes/telemetry.php`, `includes/uninstall.php` and `includes/upgrade.php` are shared across the HONeill plugins and differ only in the prefix (and, for the upgrade, its list of names). `includes/help.php` shares its renderer; its sections are this plugin's own, and add-ons add theirs through `honeill_vcd_help_sections`.
- **Stored names** from before the short prefix (`honeill_visitor_country_detection_…`) are moved once per site by `includes/upgrade.php`, and `uninstall.php` removes both.

The file-by-file map is in [`docs/architecture.md`](docs/architecture.md).

## Diagnostics

Settings → HONeill Visitor Country Detection → **Diagnostics**, from `includes/logger.php` (the shared HONeill logger). Levels: off, errors, errors and warnings (default), plus activity, or everything (debug, which switches itself back after 24 hours). Entries live in the `{prefix}honeill_vcd_log` table, are pruned daily to 30 days and 1,000 rows (`honeill_vcd_log_days` and `_log_max_rows` filters), and never contain the licence key, the names of the database's folder and file, visitors' IP addresses or their locations (a lookup is noted only as found or not found). Errors are also sent to `debug.log` when `WP_DEBUG_LOG` is on.

## Privacy

Visitors' IP addresses are personal data. They are looked up on the site's own server and never stored or sent anywhere, to MaxMind included. Results are cached for up to 10 minutes under a salted `wp_hash()` of the IP, not a reversible MD5, and the log never contains an IP address or a location. Suggested privacy policy text is added for the site owner. The only outside connections are the database download from MaxMind, with the site's own key, and the opt-in usage statistics below.

## Usage statistics (opt-in)

Off by default, and nothing is sent until an administrator says yes. Then, once a week, the plugin sends its author a short technical report: the plugin version, a random ID for the site, WordPress/PHP/database versions, language, whether it's a multisite or a test site, post and media counts, the web server's name (without its version) and the PHP memory limit. Neither the report nor the request's headers say which site it is. Counts of what the plugin itself has done are a separate question with their own yes, and never include content. When a version adds to those counts, a site that already agreed is asked again, with the addition named, and sends it only after a yes. Opting out asks for what was sent to be erased, retrying for up to a day; deleting the plugin asks once. Anything left is deleted after 12 months without a report. Full details: the External services section of `readme.txt`, the [privacy policy](https://plugin-telemetry.haydenoneill.co.uk/privacy?utm_source=honeill-visitor-country-detection&utm_medium=github&utm_campaign=usage-statistics) and [terms](https://plugin-telemetry.haydenoneill.co.uk/terms?utm_source=honeill-visitor-country-detection&utm_medium=github&utm_campaign=usage-statistics). The code is in `includes/telemetry.php`.

## Development

`tests/check.sh` runs every check CI runs except WordPress's Plugin Check, in one command, and stops at the first that fails:

- PHP syntax, and the logic and Public API contract checks that don't need WordPress (`php tests/run.php`).
- PHPCompatibility from PHP 7.4 up, WordPress's security, database, translation and API checks (`.phpcs.xml.dist`) and PHPStan (`phpstan.neon.dist`), with the tools pinned in `tests/tools`.
- Guards on what this repository holds and what the plugin ships: the package has to be exactly the files in `tests/ships.txt`, and the version the same everywhere (`tests/guards.sh`).
- Browser tests of the plugin as it ships, on a real WordPress (`tests/e2e`): activation, the main journeys, accessibility and keyboard use of every screen, also in a window 320 pixels wide, who may do what, and a clean uninstall. They need no MaxMind account and download no database: countries come from Cloudflare's header.

`tests/check.sh --quick` leaves the browser tests out, and `tests/check.sh --help` lists the checks. It needs Git, PHP 7.4 or newer and Composer; the browser tests also need Node 22.12 or newer with pnpm, and a MySQL or MariaDB server that is running. They look for it at `127.0.0.1:3306` and sign in as `root` with no password unless `WP_DB_HOST`, `WP_DB_USER` and `WP_DB_PASSWORD` say otherwise, build a throwaway WordPress in `~/.cache/honeill-e2e`, and use a database of their own. The first run installs the pinned tools into `tests/tools/vendor` and `tests/e2e/node_modules`. None of this ships.

Git is the source of truth. Releasing: bump `Version:` in the plugin header, `Stable tag:` and the changelog in `readme.txt`, push to `main`, then run `wp-release`. It pushes a signed tag, and the release workflow verifies it, runs the same checks as CI and deploys to [WordPress.org](https://plugins.svn.wordpress.org/honeill-visitor-country-detection/). `vendor/` is committed on purpose, because the plugin ships the pure-PHP [maxmind-db/reader](https://github.com/maxmind/MaxMind-DB-Reader-php) library (Apache-2.0). To update it, run `composer update maxmind-db/reader` and commit `vendor/`.

## Security

Please report a vulnerability privately: see [SECURITY.md](SECURITY.md).

## Licence

GPLv2 or later. See [LICENSE](LICENSE). This product includes GeoLite2 Data created by MaxMind, available from <https://www.maxmind.com>. It is not affiliated with MaxMind, Inc.

You're free to change it and pass it on. If you publish a changed copy, please give it a name of its own, and take out the usage statistics (`includes/telemetry.php`) or point them at a service and a privacy policy of your own: as they are, they come to me.
