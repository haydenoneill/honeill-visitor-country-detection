# Honeill Visitor Country Detection: architecture

- **Last updated:** 2026-12-14 (version 1.10.0)
- **Standard:** workspace `docs/wordpress-plugin-standard.md` (naming, layout and help: §8 and workspace ADR 0013)
- **Public API:** [`README.md`](../README.md)

## Overview

```
 Visitor request
      │  REMOTE_ADDR, X-Forwarded-For, CF-IPCountry
      ▼
 honeill_vcd_resolve()        walks the proxy chain from the right; only trusted hops are skipped
      │  ip, came through Cloudflare?
      ▼
 honeill_vcd_visitor()  ── Cloudflare's country header, when the request really came through Cloudflare
      │                 └─ otherwise honeill_vcd_lookup( ip ) ──▶ MaxMind\Db\Reader ──▶ GeoLite2 .mmdb in uploads
      ▼
 country, continent, in_eu    cached per IP in the object cache under a salted hash
      │
      ├─ filters  honeill_vcd_country_code / _continent_code / _in_eu   (themes, add-ons)
      ├─ REST     GET honeill-visitor-country-detection/v1/country      (never cached)
      └─ WP-CLI   wp honeill-country lookup <ip>

 MaxMind ──(account ID + licence key, weekly)──▶ honeill_vcd_update_database()
           checksum, size and edition checks, unpacked a chunk at a time, swapped in only when valid
```

## Files

```
honeill-visitor-country-detection.php   header, version constant, requires, boot
includes/upgrade.php      one-time moves of names saved by earlier versions (shared file)
includes/storage.php      honeill_vcd_get/set/add/delete (site or network), wp-config constants, folder and file names
includes/lookup.php       proxy handling, reader, lookups, the three answered filters, sampled lookup count
includes/download.php     fetch, checksum, extract, protect, delete; honeill_vcd_enforce_licence()
includes/rest.php         the /country route
includes/schedule.php     cron events, edition switches for add-ons, network sharing, activation and deactivation
includes/health.php       Site Health test
includes/admin.php        menu, tabs, assets, notices, Diagnostics tab, privacy policy text
includes/settings.php     the Settings tab and its admin-post handlers
includes/help.php         the Help tab (shared renderer, this plugin's sections, the page-cache switch)
includes/deprecated.php   names from before 1.10.0
includes/cli.php          wp honeill-country (loaded under WP-CLI only)
includes/logger.php, telemetry.php   shared files (prefixed)
assets/admin.css, admin.js           the settings screen
uninstall.php             removes everything, under current and earlier names
vendor/                   maxmind-db/reader (Apache-2.0) and Composer's autoloader, committed
tests/run.php, upgrade.php            logic, Public API and upgrade checks
```

The main file requires the area files in this order, which is also the order their callbacks run in on shared hooks (`admin_init`, the daily licence check): storage, logger, telemetry, lookup, download, rest, schedule, health, admin, settings, help, deprecated.

## What is stored

| Where | Name | Notes |
|---|---|---|
| Option (or network option when network-activated) | `honeill_vcd_license_key`, `_account_id` | Never autoloaded, never shown again, scrubbed from logs. `wp-config.php` constants win |
| Same | `honeill_vcd_folder`, `_file` | Random names of the uploads folder and the database file, so it has no guessable URL |
| Same | `honeill_vcd_build_epoch`, `_last_updated`, `_last_error`, `_edition` | The database's age (MaxMind's build date), last update, last failure, edition asked for |
| Option | `honeill_vcd_no_page_cache`, `_network`, `_lookups`, `_version` | The page-cache switch; "this site has joined the network's shared copy"; sampled daily lookup counts (8 days, only when feature counts are shared); the version the one-time upgrade last ran for |
| Option | `honeill_vcd_log_level`, `_log_db`, `_telemetry`, `_telemetry_counts`, `_telemetry_forget`, `_install_id` | The shared logger and telemetry |
| Table | `{prefix}honeill_vcd_log` | The log, pruned daily to 30 days and 1,000 rows |
| Cron | `honeill_vcd_refresh` (weekly), `_licence_check` (daily), `_switch` (once), `_telemetry_send`, `_telemetry_forget` | |
| Transients | `honeill_vcd_switch_tried`, `_reader_failed`, `_notice_{user}` | Throttles and one-shot notices |
| Uploads | `honeill-visitor-country-detection-{20 random}/GeoLite2-{edition}-{20 random}.mmdb` | Plus `.htaccess` and `index.html` |

Nothing about a visitor is stored: no IP address, no location.

## MaxMind's licence, enforced in code

- The database is never bundled; each site downloads its own copy with its own key.
- `honeill_vcd_enforce_licence()` runs daily and on admin page loads: no key means the database is deleted; a database more than 30 days old (by MaxMind's build date) is deleted, with a warning from day 14.
- Deactivation and removing the key delete it straight away. With a key set and no database, a background download is tried at most once an hour.
- Because a missing key deletes the database, anything that moves the key (the 1.10.0 rename, network sharing) runs before the first `admin_init`.

## Multisite

Network-activated, the licence and database settings are network options, the file lives under the main site's uploads, and only the main site schedules downloads. `honeill_vcd_network_cleanup()` runs once per site to adopt the main site's existing copy and remove every other site's. Activated site by site, each site is independent.

## Names and upgrades

Every code name uses the `honeill_vcd_` prefix (`Honeill_VCD_` / `HONEILL_VCD_` for classes and constants, `honeill-vcd-` for CSS, HTML ids and handles), as workspace ADR 0013 and standard §8.1 set out. Until 1.10.0 the prefix was the full slug.

`honeill_vcd_upgrade()` runs at the top of the main file on every request, costs one autoloaded option read once it has run, and on the first request after an update:

1. moves each old option to its new name (keeping its autoload setting, never over a value already saved under the new name), the network's shared options, user meta, and scheduled events with their time, schedule and arguments;
2. renames the log table, or clears its "installed" flag if the database refuses, so the logger creates it;
3. moves the weekly download from the plugin's own schedule name to WordPress's built-in `weekly`;
4. keeps the file name and build date autoloaded and the licence key not;
5. makes sure the log level option exists and is autoloaded, so a log call below the current level never costs a query;
6. records the running version in `honeill_vcd_version`.

Every step checks before it acts, so two requests arriving together, or a second run, change nothing. The routine and `tests/upgrade.php` are shared by all five plugins; only `honeill_vcd_renamed()` and the plugin's own steps differ.

`includes/deprecated.php` keeps the old public names working: the three answered filters are answered under both names; filters and actions the plugin fires are bridged with `apply_filters_deprecated()` / `do_action_deprecated()`; the old functions call the new ones through `_deprecated_function()`; and the old `wp-config.php` constants are still read by `honeill_vcd_config()`.

## Help

**Settings → Honeill Visitor Country Detection → Help** has six sections: Getting started, Settings explained, Troubleshooting, Privacy and your data, For developers and Get help. Error messages and empty states link to the matching section with `honeill_vcd_help_url()`. The one developer switch (keep pages that read the country in PHP out of page caches) lives under For developers. Add-ons extend the sections with the `honeill_vcd_help_sections` filter.

The shared telemetry file keeps its few layout styles and its one-line dismiss script inline, so it stays self-contained and identical across plugins. Everything else is in `assets/`.

## Testing

- `tests/run.php`: CIDR matching, the proxy walk (each case in a fresh process), archive extraction, checksum handling, download failures, licence rules, network sharing, the Public API under both sets of names, settings tabs, key validation.
- `tests/upgrade.php`: the one-time upgrade, with its own WordPress stand-ins.
- CI: PHP 7.4 and 8.4 syntax, the tests, PHPCompatibility 7.4+, WordPress Plugin Check on the packaged build.
- Staging (haydeno6.sg-host.com) before each minor release: update over the previous version with a real licence key, check the database and key survive, every handler rejects a missing nonce, and Site Health is clean. After release, check the live Qbtech endpoint still returns a region and country.
