# Honeill Visitor Country Detection

Detect a visitor's country (ISO 3166-1 alpha-2, e.g. `GB`), continent and EU membership from their IP address, using MaxMind GeoLite2 or Cloudflare's country header when available. The results are exposed through filters, a REST endpoint and WP-CLI.

[![WordPress.org](https://img.shields.io/wordpress/plugin/v/honeill-visitor-country-detection?label=WordPress.org)](https://wordpress.org/plugins/honeill-visitor-country-detection/)
![Requires WordPress 5.6+](https://img.shields.io/badge/WordPress-5.6%2B-21759b)
![Requires PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
![License GPLv2+](https://img.shields.io/badge/license-GPLv2%2B-blue)

**Install it from WordPress.org:** <https://wordpress.org/plugins/honeill-visitor-country-detection/>

## Usage

```php
$country   = apply_filters( 'honeill_visitor_country_detection_country_code', '' );   // 'GB'
$continent = apply_filters( 'honeill_visitor_country_detection_continent_code', '' ); // 'EU'
$in_eu     = apply_filters( 'honeill_visitor_country_detection_in_eu', false );       // false

if ( $country === 'GB' ) {
    // visitor is in the United Kingdom
}
```

It returns a two-letter code, or `''` when the country can't be determined (local IP, no database yet, and so on). Your code decides the fallback. Results are cached per IP in the object cache.

REST:

```
GET /wp-json/honeill-visitor-country-detection/v1/country   →   { "country": "GB", "continent": "EU", "in_eu": false }
```

The response is sent with no-cache headers, so a CDN or page cache never shares one visitor's result with another. If your pages are cached, use the REST endpoint from JavaScript rather than the filters in PHP, or turn on **Stop pages that read the country in PHP from being page-cached** (Settings → "Use it in your code"; off by default). With it on, any request that reads the country in PHP sets `DONOTCACHEPAGE` and no-cache headers. The `honeill_visitor_country_detection_prevent_page_cache` filter overrides the setting.

WP-CLI: `wp honeill-country status`, `wp honeill-country update`, `wp honeill-country lookup 81.2.69.160`, `wp honeill-country log` (and `log clear`). The settings screen also shows what it detects for you and has a test lookup box, and Site Health warns when the database is missing or out of date.

## Public API

Themes, other plugins and the [Visitor City Detection](https://github.com/haydenoneill/honeill-visitor-city-detection) add-on rely on these. They are never renamed or removed in a minor release, and `tests/run.php` fails if one changes ([plugin standard](https://github.com/haydenoneill/personal-workspace/blob/main/docs/wordpress-plugin-standard.md) §1).

| Kind | Name | Returns / does |
|---|---|---|
| Filter | `honeill_visitor_country_detection_country_code` | Visitor's ISO 3166-1 alpha-2 code, or `''` |
| Filter | `honeill_visitor_country_detection_continent_code` | Continent code (`AF`, `AN`, `AS`, `EU`, `NA`, `OC`, `SA`), or `''` |
| Filter | `honeill_visitor_country_detection_in_eu` | `true` when the visitor is in an EU member state |
| Filter | `honeill_visitor_country_detection_trusted_proxies` | Extra proxy CIDR ranges to trust |
| Filter | `honeill_visitor_country_detection_client_ip` | Replace the detected visitor IP |
| Filter | `honeill_visitor_country_detection_edition` | `'GeoLite2-Country'` (default) or `'GeoLite2-City'` |
| Filter | `honeill_visitor_country_detection_prevent_page_cache` | `true` to keep pages that read the country in PHP out of page caches (default: the setting, off) |
| Function | `honeill_visitor_country_detection_lookup( $ip )` | `[ 'country', 'continent', 'in_eu' ]` for any IP, uncached |
| Function | `honeill_visitor_country_detection_visitor()` | The same for the current visitor (cached, Cloudflare-aware) |
| Function | `honeill_visitor_country_detection_client_ip()` | The visitor's IP after proxy handling |
| Function | `honeill_visitor_country_detection_resolve()` | `[ 'ip', 'cloudflare' ]`: the IP and whether the request came through Cloudflare |
| Function | `honeill_visitor_country_detection_reader()` | The open `MaxMind\Db\Reader`, or `false` (for reading extra fields, such as City data) |
| Function | `honeill_visitor_country_detection_edition()` / `_installed_edition()` | The edition asked for / the edition installed |
| Function | `honeill_visitor_country_detection_check_edition()` | Schedules a download when they differ (call from an add-on's activation and deactivation hooks) |
| Function | `honeill_visitor_country_detection_update_database()` | Download now: `true` or `WP_Error` |
| Function | `honeill_visitor_country_detection_db_age_days()` | Age of the installed database in days, or `null` |
| Function | `honeill_visitor_country_detection_eu_countries()` | The 27 EU member state codes |
| Function | `honeill_visitor_country_detection_settings_tabs()` | Settings-screen tabs, slug => label (Settings first, Diagnostics last; its slug is `logs`) |
| Filter | `honeill_visitor_country_detection_settings_tabs` | Add a tab: `$tabs['city'] = 'City';` |
| Action | `honeill_visitor_country_detection_settings_tab_{slug}` | Render your tab's content |
| Action | `honeill_visitor_country_detection_logs_tab_after` | Add a section below the Diagnostics tab |
| REST | `GET /wp-json/honeill-visitor-country-detection/v1/country` | `{ country, continent, in_eu }`, never cached |
| WP-CLI | `wp honeill-country status \| update \| lookup <ip> \| log [clear]` | |

## Logging

Settings → Honeill Visitor Country Detection → **Diagnostics**, from `includes/logger.php` (the shared Honeill logger). Levels: off, errors, errors and warnings (default), plus activity, or everything (debug, which switches itself back after 24 hours). Entries live in the `{prefix}honeill_visitor_country_detection_log` table, are pruned daily to 30 days and 1,000 rows (`honeill_visitor_country_detection_log_days` and `_log_max_rows` filters), and never contain the licence key, visitors' IP addresses or their locations (lookups are logged as "[IP address]"). Errors are also sent to `debug.log` when `WP_DEBUG_LOG` is on.

## Setup

1. Create a free MaxMind account and a licence key: <https://www.maxmind.com/en/geolite2/signup>
2. Go to **Settings → Honeill Visitor Country Detection**, enter your account ID and licence key, and click **Save & download database**.
3. The database downloads straight away and refreshes weekly through WP-Cron.

The account ID must be a number and the key letters, numbers and underscores (16–64 characters); anything else is refused with an error rather than saved. Both fields are marked so browsers and password managers don't fill them with your WordPress login.

You can keep the credentials out of the database by defining them in `wp-config.php`:

```php
define( 'HONEILL_VISITOR_COUNTRY_DETECTION_ACCOUNT_ID', '123456' );
define( 'HONEILL_VISITOR_COUNTRY_DETECTION_LICENSE_KEY', 'your-key' );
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
  - Add your own CDN or load balancer: `honeill_visitor_country_detection_trusted_proxies` (array of CIDR strings)
  - Replace the IP entirely: `honeill_visitor_country_detection_client_ip`
- **Licensed file:** it is stored in `wp-content/uploads` under a random folder *and* file name, and blocked by `.htaccess` on Apache. It has no guessable URL, even on servers that list folder contents.
- **Downloads:** MaxMind's current endpoint is used with HTTP Basic auth, so the key is never put in a URL. The storage redirect is followed without credentials. Size and unpacked size are capped, and free disk space is checked first. The archive is streamed to disk and unpacked a chunk at a time without Phar, so memory use stays small even for the City database. Every download is checked against the SHA-256 MaxMind publishes for it (`suffix=tar.gz.sha256`, fetched first and again on a mismatch in case a release landed in between), then opened and checked to be the edition asked for, before it atomically replaces the current one (#15).
- The licence key is write-only in the admin and scrubbed from every error message.

- **Privacy:** visitor IPs are looked up on the server and never stored or sent anywhere. Cache keys are a salted `wp_hash()` of the IP, not a reversible MD5. Suggested privacy policy text is added for the site owner.

Use the country for content, never for access control: a VPN changes it.

## Usage statistics (opt-in)

Off by default, and nothing is sent until an administrator says yes. Then, once a week, the plugin sends its author basic site information: the plugin version, a random ID for the site, the site address, WordPress/PHP/database versions, language, whether it's a multisite, user/post/page/media counts, the web server's name (without its version), the theme name and the PHP memory limit. The site address can identify a person or business, so it's treated as personal data. Counts of what the plugin itself has done are a separate question with their own yes, and never include content. Opting out or deleting the plugin asks for the site's data to be erased, retrying for up to a day; anything left is deleted after 12 months without a report. Full details: the External services section of `readme.txt` and <https://plugin-telemetry.haydenoneill.co.uk/privacy>. The code is in `includes/telemetry.php`.

## Development

Logic and Public API contract checks that don't need WordPress run with `php tests/run.php` (CI runs them too). Git is the source of truth. Releasing: bump `Version:` in the plugin header, `Stable tag:` and the changelog in `readme.txt`, push to `main`, then run `wp-release`. It pushes a signed tag, and the release workflow verifies it, runs Plugin Check and deploys to [WordPress.org](https://plugins.svn.wordpress.org/honeill-visitor-country-detection/). `vendor/` is committed on purpose, because the plugin ships the pure-PHP [maxmind-db/reader](https://github.com/maxmind/MaxMind-DB-Reader-php) library (Apache-2.0). To update it, run `composer update maxmind-db/reader` and commit `vendor/`.

```
honeill-visitor-country-detection.php   main plugin file
includes/logger.php                     activity and error log (shared Honeill logger)
includes/telemetry.php                  opt-in usage statistics
uninstall.php                           removes options, schedule, log table and database (every site on multisite, and the network's shared copy)
vendor/                                 maxmind-db/reader + Composer autoloader
readme.txt                              WordPress.org readme (changelog lives here)
tests/run.php                           logic checks (not shipped)
```

## Licence

GPLv2 or later. See [LICENSE](LICENSE). This product includes GeoLite2 Data created by MaxMind, available from <https://www.maxmind.com>. It is not affiliated with MaxMind, Inc.
