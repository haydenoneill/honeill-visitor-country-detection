# HONeill Visitor Country Detection: architecture

- **Last updated:** 2026-12-31 (version 1.11.6)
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

`honeill_vcd_visitor()` works the answer out once per request, from the `init` hook on; `honeill_vcd_resolve()` does the same with the address. Between `plugins_loaded` and `init` every question gets its right answer and nothing is remembered, because the theme loads in that time and may still name a proxy to trust. Asked earlier, while plugins are still loading, `honeill_vcd_visitor()` answers "unknown" with a `_doing_it_wrong()` notice: WordPress has not loaded `wp_hash()`, which makes the cache key.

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
includes/logger.php, telemetry.php, uninstall.php   shared files (prefixed); the last is for uninstall.php only
assets/admin.css, admin.js           the settings screen
uninstall.php             removes everything, under current and earlier names
vendor/                   maxmind-db/reader (Apache-2.0) and Composer's autoloader, committed
tests/run.php, upgrade.php, telemetry.php, logger.php, uninstall.php   logic, Public API, upgrade, consent, Diagnostics and uninstall checks
tests/check.sh            every check in one command (the ones CI runs)
tests/guards.sh, package.sh, ships.txt   what the repository may hold, and exactly what ships
tests/tools/              PHP_CodeSniffer and PHPStan, pinned with Composer
tests/e2e/                browser tests on a throwaway WordPress (Playwright)
```

The main file requires the area files in this order, which is also the order their callbacks run in on shared hooks (`admin_init`, the daily licence check): storage, logger, telemetry, lookup, download, rest, schedule, health, admin, settings, help, deprecated.

## What is stored

| Where | Name | Notes |
|---|---|---|
| Option (or network option when network-activated) | `honeill_vcd_license_key`, `_account_id` | Never autoloaded, only its last four characters shown again, scrubbed from logs. `wp-config.php` constants win |
| Same | `honeill_vcd_folder`, `_file` | Random names of the uploads folder and the database file, so it has no guessable URL. Scrubbed from logs |
| Same | `honeill_vcd_build_epoch`, `_last_updated`, `_last_error`, `_edition` | The database's age (MaxMind's build date), last update, last failure, edition asked for |
| Option | `honeill_vcd_no_page_cache`, `_network`, `_lookups`, `_cloudflare_day`, `_old_names_day`, `_version` | The page-cache switch; "this site has joined the network's shared copy"; sampled daily lookup counts (8 days) and the last day Cloudflare supplied a country (both only when feature counts are shared); the last day anything used a name from before 1.10.0 (only when that count is shared); the version the one-time upgrade last ran for |
| Option | `honeill_vcd_log_level`, `_log_db`, `_telemetry`, `_telemetry_counts`, `_telemetry_counts_list`, `_telemetry_counts_asked`, `_telemetry_forget`, `_install_id` | The shared logger and telemetry (`_counts_list` is which list of feature counts the site agreed to, `_counts_asked` the newest list it has answered about) |
| Table | `{prefix}honeill_vcd_log` | The log, pruned daily to 30 days and 1,000 rows |
| Cron | `honeill_vcd_refresh` (weekly), `_licence_check` (daily), `_switch` (once), `_telemetry_send`, `_telemetry_forget` | |
| Transients | `honeill_vcd_switch_tried`, `_reader_failed`, `_notice_{user}` | Throttles and one-shot notices |
| Transient | `honeill_vcd_log_refused` | Set for an hour when the database refuses the log's table, so it isn't asked for on every request |
| Uploads | `honeill-visitor-country-detection-{20 random}/GeoLite2-{edition}-{20 random}.mmdb` | Plus `.htaccess` and `index.html` |

Nothing about a visitor is stored: no IP address, no location.

## MaxMind's licence, enforced in code

- The database is never bundled; each site downloads its own copy with its own key.
- `honeill_vcd_enforce_licence()` runs daily and on admin page loads: no key means the database is deleted; a database more than 30 days old (by MaxMind's build date) is deleted, with a warning from day 14.
- Deactivation and removing the key delete it straight away. With a key set and no database, a background download is tried at most once an hour.
- Because a missing key deletes the database, anything that moves the key (the 1.10.0 rename, network sharing) runs before the first `admin_init`.

## Multisite

Network-activated, the licence and database settings are network options, the file lives under the main site's uploads, and only the main site schedules downloads: a key saved or removed on another site's screen books and cancels them there too (`honeill_vcd_on_keeper()`). `honeill_vcd_network_cleanup()` runs once per site to adopt the main site's existing copy and remove every other site's, with the folder it was in. Activated site by site, each site is independent.

## Names and upgrades

Every code name uses the `honeill_vcd_` prefix (`Honeill_VCD_` / `HONEILL_VCD_` for classes and constants, `honeill-vcd-` for CSS, HTML ids and handles), as workspace ADR 0013 and standard §8.1 set out. Until 1.10.0 the prefix was the full slug.

`honeill_vcd_upgrade()` runs at the top of the main file on every request, costs one autoloaded option read once it has run, and on the first request after an update:

1. moves each old option to its new name (keeping its autoload setting, never over a value already saved under the new name), the network's shared options, user meta, and scheduled events with their time, schedule and arguments;
2. renames the log table, or clears its "installed" flag if the database refuses, so the logger creates it;
3. moves the weekly download from the plugin's own schedule name to WordPress's built-in `weekly`;
4. makes sure the page-cache switch and the old-names day exist and are autoloaded (both are read on visitor requests, and a missing option costs a query each time it is looked for), and keeps the file name and build date autoloaded and the licence key not;
5. makes sure the agreed feature-count list and the log level exist and are autoloaded, for the same reason;
6. records the running version in `honeill_vcd_version`.

Steps 1 and 2 only ever do anything once; 3 to 6 run again after every update, which is how a later version adds an option to that list.

Every step checks before it acts, so two requests arriving together, or a second run, change nothing. The routine and `tests/upgrade.php` are shared by every HONeill plugin; only `honeill_vcd_renamed()` and the plugin's own steps differ.

`includes/deprecated.php` keeps the old public names working: the three answered filters are answered under both names; filters and actions the plugin fires are bridged with `apply_filters_deprecated()` / `do_action_deprecated()`; the old functions call the new ones through `_deprecated_function()`; and the old `wp-config.php` constants are still read by `honeill_vcd_config()`.

## Feature counts

Sent with the weekly report only when the site shares feature counts (`Honeill_VCD_Telemetry::shares_counts()`), from `honeill_vcd_telemetry_metrics()` in `includes/lookup.php`. The counts are numbered lists in the main file's `boot()` call, in the order they were added. A site's yes covers the lists it was shown: when a version adds one, the site is asked once more and `shares_list( n )` stays false for the new list until it agrees (standard §8.1).

| List | Count | How it is worked out |
|---|---|---|
| 1 | `edition`, `database_age_days` | The installed database and its age |
| 1 | `lookups_7d` | `honeill_vcd_count_lookup()`: one real lookup in 20 adds 20 to today's total in `honeill_vcd_lookups` (8 days kept). One a page, however often the country is asked for before it is remembered |
| 1 | `source` | `cloudflare` when a sampled lookup in the last 30 days had its country supplied by Cloudflare (`honeill_vcd_cloudflare_day`, a date); otherwise `maxmind` with a usable database and `none` without. Until 1.11.0 it was never `cloudflare` (#22) |
| 2 (1.11.0) | `old_names` | Yes when something used a name from before 1.10.0 in the last 30 days (`honeill_vcd_old_names_day`, a date) or an old `wp-config.php` constant is defined |

Nothing is written for a count the site hasn't agreed to. `includes/deprecated.php` notes old names without touching how they are answered: WordPress's `deprecated_function_run` and `deprecated_hook_run` actions cover the old functions and the old hooks something is attached to, and on `shutdown` `did_filter()` says whether a request applied one of the three old filters the plugin answers. `did_filter()` arrived in WordPress 6.1, so on an older WordPress a site that uses only those three filters reports no: read `old_names` beside the site's WordPress version before retiring a name.

## Help

**Settings → HONeill Visitor Country Detection → Help** has six sections: Getting started, Settings explained, Troubleshooting, Privacy and your data, For developers and Get help. Error messages and empty states link to the matching section with `honeill_vcd_help_url()`. The one developer switch (keep pages that read the country in PHP out of page caches) lives under For developers. Add-ons extend the sections with the `honeill_vcd_help_sections` filter.

The shared telemetry and logger files keep their few layout styles and one-line scripts inline, so they stay self-contained and identical across plugins. Everything else is in `assets/`.

## Testing

- `tests/check.sh`: everything below in one command, stopping at the first failure; `--quick` leaves the browser tests out, and a check's name runs it alone. CI runs the same checks, one a job.
- `tests/run.php`: CIDR matching, the proxy walk (each case in a fresh process), the feature counts (sampling, where locations come from, old names), archive extraction, checksum handling, download failures, licence rules, network sharing, the Public API under both sets of names, what a live theme reads for a given visitor, a question asked while plugins are still loading, what the log leaves out, settings tabs, key validation.
- `tests/upgrade.php`: the one-time upgrade, with its own WordPress stand-ins.
- `tests/telemetry.php`: the shared consent steps for usage statistics, with their own WordPress stand-ins: what is shared after each answer, and that a count added later waits for its own yes, and what the page says after an answer.
- `tests/logger.php`: the shared Diagnostics tab: what it shows, saving the level, clearing, `diagnostics` in WP-CLI and the part of Site Health, with their own WordPress stand-ins.
- `tests/uninstall.php`: the shared part of deleting the plugin: everything the log and the usage statistics store goes, on every site of a network, and the erase request is sent when it should be.
- Coding standards and static analysis, with the tools pinned in `tests/tools` (`composer.lock`): PHPCompatibilityWP from the plugin's `Requires PHP` up, WordPress's checks as `.phpcs.xml.dist` selects them, and PHPStan as `phpstan.neon.dist` sets it (level 5, read as the oldest PHP in `tests/e2e/plugin.json`, with the WordPress and WP-CLI stubs; `phpstan-baseline.neon` holds the findings known and not fixed yet).
- `tests/guards.sh`: no file is named like a confidential document, an environment file, a database export or a private key, none names a staging host, and the package is exactly the files in `tests/ships.txt`. `tests/package.sh` builds the package from this folder the way `git archive` does, through the `export-ignore` rules in `.gitattributes`.
- `tests/e2e`: Playwright in Chromium against a throwaway WordPress. `boot.sh` builds the site with the plugin installed from its package, and a must-use plugin (`test-site.php`) answers every request to another host itself and sends no email, so no MaxMind database is ever fetched: countries come from Cloudflare's header, on requests that came through Cloudflare. `plugin.json` lists the plugin's screens, admin-post actions and REST route with who may use them. The specs check that the plugin activates with nothing in the debug log; the journeys of this plugin (`specs/02-journeys.spec.js`: entering and removing the MaxMind details, a visitor's country in a page and through REST, the diagnostics log, the page-cache switch); that every screen opens with no error and no axe violation of WCAG 2.0, 2.1 or 2.2 at levels A and AA, each with one `h1`, and every control reachable with Tab and showing its focus; that visitors, subscribers and editors are turned away from every screen and action, and an administrator without a valid nonce from every action; that the code registers no action or route `plugin.json` doesn't list; and that uninstalling removes everything the plugin stored (options, transients, meta, posts, tables, scheduled events, files in uploads), with no PHP error in the whole run, and nothing asked of another site but MaxMind's download address and WordPress's own checks with WordPress.org.
- CI (`.github/workflows/ci.yml`), on every pull request and push to `main`, once a week, and before a release: PHP syntax and the tests on PHP 7.4 and 8.4, coding standards, static analysis, the guards, WordPress Plugin Check on the packaged build, and the browser tests on the latest WordPress. The weekly run also tries WordPress nightly.
- Before raising `Tested up to`, or after changing a screen, a form or `uninstall.php`: `tests/check.sh`. A new screen, admin-post or AJAX action or REST route is added to `tests/e2e/plugin.json` in the same change, and a new shipped file to `tests/ships.txt`.
- The staging site before each minor release: update over the previous version with a real licence key, check the database and key survive, every handler rejects a missing nonce, and Site Health is clean. After release, check that a production site that reads the plugin still gets its country.
