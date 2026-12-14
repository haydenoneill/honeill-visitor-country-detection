=== Honeill Visitor Country Detection ===
Contributors: honeill
Tags: geolocation, country, ip address, geotargeting, visitor country
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.9.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Visitor country, continent and EU membership from their IP via MaxMind GeoLite2 (or Cloudflare's header), through filters and a REST endpoint.

== Description ==

Honeill Visitor Country Detection works out which country each visitor is in, on your own server, so your theme or other plugins can tailor what they show: prices in the right currency, a notice only for EU visitors, or a delivery message only for the UK. It uses MaxMind's free GeoLite2 database and makes the country available as a two-letter code (such as `GB`) through one WordPress filter, so nothing breaks if the plugin is ever removed.

Need the city or region too? Add the free Honeill Visitor City Detection add-on.

The GeoLite2 database is **not** bundled — MaxMind's licence does not allow redistribution. Instead you enter your own free MaxMind account ID and licence key once on the settings screen. The plugin then:

* downloads the GeoLite2 country database immediately,
* stores it in `wp-content/uploads` (so it survives plugin updates),
* and refreshes it automatically every week via WP-Cron, checking every download against MaxMind's published checksum before it replaces the current database.

MaxMind's licence requires an outdated database to be deleted within 30 days of a newer one being released, and every copy to be deleted when your licence ends. So if updates keep failing, the plugin warns you after 14 days and deletes the database after 30; removing your licence key or deactivating the plugin deletes it straight away (reactivating downloads it again).

You never download or upload a database by hand.

If your site is behind Cloudflare, the plugin uses Cloudflare's own country header for visitors who come through it — exact, and no lookup needed — and only falls back to the database otherwise.

= Use it in your code =

`$country = apply_filters( 'honeill_visitor_country_detection_country_code', '' );`

Returns a two-letter country code, or an empty string when it can't be determined (local IP, missing database, etc.) — your code decides the fallback. Results are cached per IP, so it's cheap to call on every request.

The continent and EU membership are available the same way:

`$continent = apply_filters( 'honeill_visitor_country_detection_continent_code', '' ); // e.g. 'EU'`
`$in_eu = apply_filters( 'honeill_visitor_country_detection_in_eu', false );`

Behind a CDN or load balancer other than Cloudflare, add its public address ranges with the `honeill_visitor_country_detection_trusted_proxies` filter (an array of CIDR strings, e.g. `'203.0.113.0/24'`), or supply the visitor's IP yourself with `honeill_visitor_country_detection_client_ip`.

Prefer REST? `GET /wp-json/honeill-visitor-country-detection/v1/country` returns `{ "country": "GB", "continent": "EU", "in_eu": false }` for the caller.

The settings screen shows the country it detects for you and has a box for looking up any IP address. Site Health warns if the database is missing or out of date, and WP-CLI has `wp honeill-country status`, `update` and `lookup <ip>`.

= Privacy =

Visitors' IP addresses are personal data. The plugin looks them up on your own server and never stores them or sends them to MaxMind or anyone else. On sites with a persistent object cache, the result is cached for up to 10 minutes under a scrambled key that doesn't reveal the address. The plugin adds suggested text to **Settings → Privacy → Policy Guide**.

This product includes GeoLite2 Data created by MaxMind, available from https://www.maxmind.com. This plugin is an independent project and is not affiliated with, endorsed, or sponsored by MaxMind, Inc. GeoIP and GeoLite2 are trademarks of MaxMind, Inc.

== External services ==

This plugin connects to MaxMind to download the GeoLite2 country database, which it needs to resolve countries. The database is not shipped with the plugin because MaxMind's licence prohibits redistribution.

* **Service:** MaxMind GeoLite2 database download (`https://download.maxmind.com/geoip/databases/GeoLite2-Country/download`, or `GeoLite2-City` when a developer or add-on chooses the City database). MaxMind redirects the download to its own file storage, which is fetched without your credentials. If no account ID is set, MaxMind's older endpoint (`https://download.maxmind.com/app/geoip_download`) is used instead.
* **When it connects:** when you save your licence key, when you click "Update database now", when the database edition changes, and automatically once per week.
* **What is sent:** your MaxMind account ID and licence key (as HTTP Basic authentication, or as a request parameter on the older endpoint) and, by nature of any outbound HTTPS request, your server's IP address. No website visitor data is ever sent to MaxMind or anywhere else — every lookup happens on your own server.

By using this plugin you agree to MaxMind's GeoLite2 End User License Agreement and Privacy Policy:

* Terms: https://www.maxmind.com/en/geolite2/eula
* Privacy: https://www.maxmind.com/en/privacy_policy

Optional usage statistics:

* **Service:** Honeill plugin usage statistics (`https://plugin-telemetry.haydenoneill.co.uk/api/v1/report` and `/api/v1/forget`), run by the plugin's author.
* **Only if you opt in.** Honeill Visitor Country Detection sends nothing until an administrator clicks "Allow" on the one-time notice (or turns it on in the plugin settings). It is off by default and can be turned off at any time.
* **When it connects:** once shortly after you opt in, then once a week. When you opt out or delete the plugin, it asks for your site's data to be erased, and keeps asking for up to a day if the request fails; anything not erased that way is deleted automatically after 12 months without a report.
* **What is sent:** the plugin name and version, a random ID created for your site, your site address, WordPress/PHP/database versions, site language, whether it is a multisite, the number of users, published posts, published pages and media items, the web server type (for example Apache or nginx, without its version), the active theme's name and the PHP memory limit. Your site address can identify you or your business, so it is treated as personal data; no content, passwords or anything about your visitors is sent.
* **Feature counts, only with a separate yes (asked as its own question after you allow usage statistics):** which database is installed (Country or City) and how old it is, whether the database is in use, and roughly how many visitors were located in the past week. That last figure is a sampled count kept as daily totals for 8 days; no IP address, location or visitor detail is ever stored or sent. Sites that agreed to usage statistics before feature counts existed are asked again, and send none unless they agree.
* **Privacy and terms:** https://plugin-telemetry.haydenoneill.co.uk/privacy

== Installation ==

1. Upload the `honeill-visitor-country-detection` folder to `/wp-content/plugins/`, or install the ZIP via Plugins → Add New → Upload Plugin.
2. Activate the plugin.
3. Create a free MaxMind account and generate a licence key (Account → Manage License Keys — your account ID is shown on the same page): https://www.maxmind.com/en/geolite2/signup
4. Go to **Settings → Honeill Visitor Country Detection**, enter your account ID and licence key, and click **Save & download database**.
5. That's it — the database downloads now and auto-updates weekly.

Advanced: instead of the settings fields you can define both in `wp-config.php` to keep them out of the database:

`define( 'HONEILL_VISITOR_COUNTRY_DETECTION_ACCOUNT_ID', '123456' );`
`define( 'HONEILL_VISITOR_COUNTRY_DETECTION_LICENSE_KEY', 'your-key' );`

== Frequently Asked Questions ==

= What do I need to use it? =

A free MaxMind account. Sign up at maxmind.com, create a licence key, and enter your account ID and key under Settings → Honeill Visitor Country Detection. The plugin downloads the database straight away and keeps it up to date every week. You never download or upload anything yourself.

= What does it actually do on my site? =

On its own, it works out each visitor's country so your theme or other plugins can use it: for example, to show prices in the right currency, a cookie banner only to visitors in the EU, or a delivery message only to UK visitors. Your theme or a developer decides what changes; this plugin supplies the country.

= Can it detect the visitor's city or region? =

Yes, with the free add-on Honeill Visitor City Detection. It adds city, region and postcode area, plus blocks for showing content to visitors in particular places and listing your nearest branches. Without the add-on, this plugin detects country, continent and EU membership only.

= Is it allowed to use MaxMind's free database this way? =

Yes. You download your own copy with your own licence key, so nothing is redistributed, and the plugin credits MaxMind as their licence requires.

= Why was my database deleted? =

MaxMind's licence doesn't allow an out-of-date database to be kept for more than 30 days after a newer one is released, or kept at all once you stop using your licence key. So if updates keep failing, the plugin warns you from day 14 (on its settings screen and in Site Health) and deletes the database on day 30, and removing your key deletes it straight away. Fix what's stopping the updates (the settings screen shows the last error), then click "Update database now".

= Downloads fail. Why? =

Usually the account ID or licence key is wrong, or the server is missing the PHP zlib extension that unpacks the download (your host can switch it on). The settings screen shows both, and the reason for the last failed update. A failed download never replaces a working database.

= Does it work with page caching? =

Yes, with one thing to know. The REST endpoint (and the City add-on's blocks) work with any cache, because each visitor's browser asks for its own result. If your theme shows different content by country in PHP, a page cache can serve one visitor's version to everyone: either keep that content to pages that aren't cached, or turn on "Stop pages that read the country in PHP from being page-cached" under "Use it in your code". It's off by default, so nothing changes until you choose it.

= My site uses Cloudflare or a load balancer. Will it still work? =

Yes. Behind Cloudflare it uses Cloudflare's own country information, and it works behind most hosts' load balancers without any set-up. If you use a different CDN, a developer may need to tell the plugin its address ranges (see "Use it in your code" above).

= Can a visitor fake their country? =

Yes, with a VPN or a proxy, as with any IP-based lookup. So use the country to tailor content, never to control who can access something.

= Where is the database stored? =

In a folder in `wp-content/uploads` with a random name, so plugin updates don't remove it and it has no guessable web address.

= Does it work on a multisite network? =

Yes. Network-activate it and the whole network shares one MaxMind licence and one database, kept up to date from the main site, so MaxMind is only asked once however many sites you have. Only network administrators can change the licence or update the database; every site's administrators can still see the status and test a lookup. If you activate it on individual sites instead, each one has its own licence and database, as on a single site.

= Where can I see what went wrong? =

Settings → Honeill Visitor Country Detection → Diagnostics. It records errors and warnings by default; you can record everything for 24 hours while looking into a problem. "Copy to clipboard" gives you a plain-text version to send with a support request. Licence keys and IP addresses are never recorded.

== Changelog ==

= 1.9.0 =
* Security: every download is now checked against the SHA-256 checksum MaxMind publishes for it. A download that doesn't match is discarded, the existing database is kept, and the reason is shown on the settings screen and in the log.
* New: on a network-activated multisite, every site shares one licence and one database, updated once from the main site, instead of each site downloading its own copy (which used up MaxMind's daily download limit). Sites' existing copies are tidied away automatically, and network deactivation deletes the shared copy. Only network administrators can change the licence.
* Improved: if a licence key is set but no database is installed (for example after one was deleted under MaxMind's 30-day rule), the plugin downloads it again by itself instead of waiting for you to click "Update database now".
* Improved: "Save & download database" and "Update database now" say that a download is under way, and a second click no longer starts a second download.
* Improved: a clear message when MaxMind is limiting downloads (HTTP 429).
* Improved: the database's age is described as the age of MaxMind's data, which is what it measures.
* Faster: the database's file name and build date are loaded with WordPress's other settings instead of by a separate database query on each visitor lookup.
* Accessibility: no repeated element IDs on the settings screen, links that open a new tab say so, and the usage statistics question's buttons are spaced properly.

= 1.8.0 =
* Security: browsers and password managers can no longer fill the MaxMind account ID and licence key with a WordPress login, and anything that isn't a MaxMind key or account ID is refused instead of being saved and sent to MaxMind.
* Licence: the database's age now comes from MaxMind's own build date, so a migrated or restored copy can't outlive the 30-day rule; deactivating the plugin deletes the database (reactivating downloads it again straight away); leftovers from an interrupted download are removed after an hour; and the database is deleted if the licence key is removed from wp-config.php.
* Privacy: the debug log no longer records anything derived from visitors' IP addresses.
* New: an optional setting to keep pages that read the country in PHP out of page caches. Off by default.
* Accessibility: the account ID and licence key fields are linked to their help text.
* Usage statistics (opt-in only): the question now says plainly that your site address is sent, feature counts are asked as a question of their own, only the web server's name is sent (not its version), the PHP memory limit is reported correctly, a request to erase your data is retried until the server confirms it, and only one Honeill question shows per screen.


= 1.7.1 =
* Clearer FAQs and description, written for site owners; developer details are now in "Use it in your code".
* The Logs tab is now called Diagnostics, the same as in the other Honeill plugins.

= 1.7.0 =
* New: optional feature counts in usage statistics, with their own separate yes. Sites that already share usage statistics are asked once whether to add them; nothing extra is sent unless they agree. See "External services" for exactly what is counted.
* Changed: turning usage statistics on from the settings screen now turns on the basic statistics only; feature counts have their own button.

= 1.6.3 =
* Improved: tidier settings screens — code examples scroll instead of being cut off, buttons and fields line up, consistent spacing.
* Improved: "No thanks" to usage statistics in any Honeill plugin now stops all of them asking.

= 1.6.2 =
* New: a Settings link on the Plugins screen.

= 1.6.1 =
* Fixed: while no database was installed yet (for example in the minutes after saving a licence key), visitors' "unknown" result was cached for up to 10 minutes, so detection seemed not to work straight away. Only real lookups are cached now.
* Improved: when MaxMind rejects a key, the message explains that a newly created key can take a few minutes to start working.
* Developers: add-ons can add their own tab to the settings screen (`honeill_visitor_country_detection_settings_tabs` filter and `honeill_visitor_country_detection_settings_tab_{slug}` action) and a section to the Logs tab (`honeill_visitor_country_detection_logs_tab_after`), so Visitor City Detection lives on this screen instead of a separate one.

= 1.6.0 =
* New: a log of what the plugin does, under Settings → Honeill Visitor Country Detection → Logs. Choose what to record (errors only, errors and warnings (the default), activity too, or everything for 24 hours), filter entries, copy them for support or clear them. Entries are kept for 30 days and never include licence keys or IP addresses. Also `wp honeill-country log` and `wp honeill-country log clear`.
* New: Site Health mentions errors logged in the last 24 hours.
* New: the `honeill_visitor_country_detection_edition` filter lets developers and add-ons use MaxMind's GeoLite2-City database instead of GeoLite2-Country. Country, continent and EU results are unchanged, the current database keeps working until the new one is ready, and the old one is then deleted.
* Improved: databases are downloaded and unpacked straight to disk instead of in memory, so large databases work on hosts with low memory limits. The plugin checks there is enough disk space first.
* Developers: the functions other code can rely on are listed in the README and checked by automated tests on every change.

= 1.5.1 =
* Security: the bundled MaxMind reader library is updated from 1.13.1 to 1.15.0, which rejects malformed databases more strictly. (The 1.5.0 changelog listed this update, but 1.5.0 still shipped 1.13.1.)
* Added a `composer.lock`, so the bundled library version is recorded exactly.

= 1.5.0 =
* New: continent and EU membership, through the `honeill_visitor_country_detection_continent_code` and `honeill_visitor_country_detection_in_eu` filters and in the REST response.
* New: the settings screen shows the IP address and country the plugin detects for you, and has a box for looking up any IP address.
* New: Site Health check for the country database (missing, out of date, or missing PHP zlib or the reader library).
* New: WP-CLI commands: `wp honeill-country status`, `wp honeill-country update` and `wp honeill-country lookup <ip>`.
* Licence: MaxMind's GeoLite licence requires outdated databases to be deleted within 30 days of a newer release, and every copy to be deleted when the licence ends. The plugin now warns after 14 days without a successful update, stops using and deletes the database after 30, and deletes it when the licence key is removed.
* Privacy: suggested privacy policy text explains how visitors' IP addresses are used. Cached results are now stored under a salted hash of the IP address instead of a plain MD5, which could be reversed.
* Accessibility: the settings screen's status tables have proper row headers, and its buttons are no longer inside a paragraph (invalid HTML).
* Changed: the usage statistics question only appears on the plugin's own page, and can be dismissed.

= 1.4.1 =
* Tested with WordPress 7.2.
* Changed: usage statistics now go to plugin-telemetry.haydenoneill.co.uk (same service and privacy policy, new address).

= 1.4.0 =
* New: optional, opt-in usage statistics (off by default). A one-time notice asks administrators whether to share basic, non-personal site information weekly; it can be changed under Settings → Honeill Visitor Country Detection. Opting out or deleting the plugin erases this site's data. See "External services". No visitor data is ever included.

= 1.3.0 =
* Security: the database is now stored in a folder and file with random names, so it has no guessable web address on servers that ignore `.htaccess` (nginx), even where folder listings are switched on. Existing installs are moved automatically.
* Security: the visitor IP is now resolved by trusting only known proxies (the host's private network and Cloudflare's published ranges). Previously the left-most `X-Forwarded-For` entry was used, which a visitor could set to anything.
* Security: downloads use MaxMind's current endpoint with HTTP Basic authentication when an account ID is set, so the licence key no longer travels in a URL. The redirect to MaxMind's storage is followed without credentials.
* Security: archives are unpacked with plain gzip and tar parsing instead of PharData, and every download is opened and checked to be a Country database before it replaces the current one.
* Security: the licence key is scrubbed from any error message before it is shown or stored.
* Security: download and unpacked sizes are capped, and each update writes to its own temporary file, so overlapping updates (cron and the button) can never swap in a half-written database.
* Security: a malformed entry in the trusted-proxies filter is ignored instead of matching more addresses than intended.
* New: visitors coming through Cloudflare get Cloudflare's own country header, with no database lookup.
* New: `honeill_visitor_country_detection_trusted_proxies` and `honeill_visitor_country_detection_client_ip` filters.
* New: the reason for the last failed update (including automatic weekly ones) is shown on the settings screen.
* New: account ID setting and `HONEILL_VISITOR_COUNTRY_DETECTION_ACCOUNT_ID` constant.
* Improved: settings no longer load on every page request; the database is opened once per request; memory is raised for unpacking during scheduled updates.
* Improved: a country code supplied by an earlier filter callback is now kept.
* Fixed: proxies that append a port to `X-Forwarded-For` entries (Azure App Service, IIS ARR) are understood.
* Fixed: addresses whose record only carries the country the network is registered to now resolve.
* Improved: visitor requests no longer create this month's uploads folder. Uninstall cleans up every site on a multisite network.
* Changed: the PHP Phar extension is no longer required; zlib is.

= 1.2.4 =
* Per-IP lookup results are now cached with the object cache API instead of transients. Spoofed X-Forwarded-For values could previously create unbounded per-IP transient rows in the options table.

= 1.2.3 =
* Renamed the plugin to "Honeill Visitor Country Detection" (slug `honeill-visitor-country-detection`). No functional changes; filter, REST namespace, options, and constant names now use the new prefix.

= 1.2.2 =
* Tidied the plugin description (now mentions the REST endpoint).

= 1.2.1 =
* "Remove key" is now a button instead of a checkbox. The settings screen also documents the REST endpoint.

= 1.2.0 =
* Licence key field is now write-only and masked — the saved key is never rendered back to the browser. Added a "Remove the saved key" option.
* REST endpoint now sends no-cache headers so a per-visitor result is never cached by a CDN or page cache.

= 1.1.0 =
* Added a REST endpoint: GET /wp-json/honeill-visitor-country-detection/v1/country returns the caller's country code.

= 1.0.0 =
* Initial release: country detection via the `honeill_visitor_country_detection_country_code` filter, licence-key-based download, weekly auto-update, and a settings screen.

== Upgrade Notice ==

= 1.9.0 =
Checks every database download against MaxMind's checksum, and shares one database across a network-activated multisite.

= 1.7.1 =
Clearer help text and consistent naming. No changes to how the plugin works.

= 1.7.0 =
Adds optional feature counts to usage statistics, with their own separate consent.

= 1.6.3 =
Tidier settings screen; one "No thanks" now covers every Honeill plugin.

= 1.6.2 =
Adds a Settings link on the Plugins screen.

= 1.6.1 =
Detection now works immediately after the database is first installed, instead of up to 10 minutes later.

= 1.6.0 =
Adds a log with adjustable detail, Site Health error reporting, lower memory use when updating the database, and support for MaxMind's City database for developers and add-ons.

= 1.5.1 =
Updates the bundled MaxMind reader library to 1.15.0.

= 1.5.0 =
Adds continent and EU membership, a test lookup, Site Health and WP-CLI, follows MaxMind's 30-day licence rule, and updates the MaxMind reader library.

= 1.4.1 =
WordPress 7.2 compatibility and a new address for the optional usage statistics.

= 1.4.0 =
Adds optional, opt-in usage statistics. Nothing is sent unless an administrator chooses to allow it.

= 1.3.0 =
Security release. Hardens visitor IP detection, hides the database behind a random folder name and switches to MaxMind's current download method. Add your MaxMind account ID on the settings screen after updating.
