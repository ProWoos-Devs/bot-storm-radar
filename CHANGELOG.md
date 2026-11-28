# Changelog

All notable changes to **Bot Storm Radar** will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed
- Usage reports, from the review of the 0.8.0 wordpress.org build (#138). A report covers only the time after the yes: the first report no longer counts minutes, bans and would-be bans from before it, and a storm that began before it is not summarized. A deletion the receiver did not confirm is retried once a day 30 times at most, no longer without end. `readme.txt` and the list on the admin screen name every field a report holds (the build, a suspected undeclared proxy, the source kind, user-agent strings and page or beacon addresses as counts, the busiest request class, how a storm ended in detail). The consent notice's list goes through `wp_kses_post()` instead of an annotation.

## [0.8.0] - 2026-11-28

### Added
- Usage reports, opt-in (#134). Off unless an administrator says yes: the plugin asks once on its own page, and the switch is **Usage reports** on the Settings tab or `wp bot-storm-radar telemetry on`. With a yes it sends one report a day to prowoos.com, keyed by a random install ID: versions, environment facts, detection settings, the learned baseline, counts since the last report, and one summary per finished storm (start, duration, the peak minute in numbers, totals, requests per request class, search-bot claims by outcome, how it ended). Counts only, never visitor addresses, user-agent strings, URLs, the site address or emails. The Settings tab shows the report as it would be sent; **Delete my data** has the receiver delete what it stored. Both builds.
- `botstormradar_storm_ended( array $storm, string $source )` fires when a storm is back to calm.

### Changed
- `readme.txt` no longer says the plugin has no telemetry: External services lists the usage reports with everything a report holds, and "Does it track visitors?" names them.

## [0.7.5] - 2026-11-21

### Fixed
- Lock handover when the lock table comes back (#123). While the table is missing the lock is a transient (#120); once another process had created the table, its claim took the new row although the first process still held the transient, so two ticks or two page cache checks could run at once. A claim on the table now gives way to a live transient lock, and a transient claim gives way to a live row; the transient is read from the database, and a fallback claim requires a successful write and a live expiry.
- Page cache check, Secure flag per cookie (#123). The flag was kept by cookie name and only a bare `Secure` was recognized, so `Secure=1` was missed, and with one name on two paths the flag of one could land on the other. Core also keeps one cookie per name. The check now reads each Set-Cookie line itself (name, value, Domain, Path, Expires, Max-Age, Secure), keeps the flag with its own cookie, and sends no Secure cookie over HTTP.
- Page cache check cookies and certificates (#120). Core's cookie objects carry no Secure flag, so the replay could send a Secure cookie to an `http://` page; the flag is now read from the Set-Cookie headers, such a cookie is sent over HTTPS only, and one an HTTP answer sets is dropped, as a browser does. The check's requests now ask for certificate verification (core's `https_ssl_verify` filter still applies) instead of following the loopback filter, which is off by default, since they can go through a public CDN.
- Lock table install (#120). The schema version was stored even when the database refused to create a table, so a site upgraded while its database user lacked CREATE kept no lock table and never retried; on sites without an object cache or APCu every lock claim failed and the minute tick and the page cache check stopped. The version is now stored only once all three tables exist, a failed install is retried at most every 5 minutes, a claim that finds the table missing repairs it, and until then the lock falls back to a transient so the radar keeps running.

## [0.7.4] - 2026-11-21

### Fixed
- Follow-up to #115 from a second strict review of the wordpress.org build: `readme.txt` no longer says the page cache check runs daily by default, and its 0.7.1 entry no longer mentions the public-address route; the sampler's wordpress.org code has no leftover route code (`get()` calls `request()` with core's loopback filter, the route lives in a GitHub-only `request_via()`); the lock queries name `{$wpdb->prefix}botstormradar_locks` directly, so Plugin Check no longer warns about the table variable.

## [0.7.3] - 2026-11-21

### Changed
- Tick restore (#115): uses `wp_next_scheduled()` only, no longer core's private `_get_cron_array()`, so it no longer drops a second event two racing requests might add. Such a duplicate only wakes the tick twice; the lock and the last processed minute keep it from stepping a minute twice.
- Lock table (#115). The transient-backend lock (#98) moves from rows in the options table to a table of the plugin's own, `{prefix}botstormradar_locks` (schema version 2), created with the ban tables and dropped on uninstall. The upgrade removes the two lock rows 0.7.1 and 0.7.2 left in the options table.
- Page cache check on the wordpress.org build (#115): the daily run is a setting, **Page cache check** on the Settings tab, off by default there (on by default in the GitHub build); **Check now** works either way. The wordpress.org build no longer has the route to the site's public address, so it makes no DNS lookup and does not touch the cURL handle; a site whose server maps its own domain to itself gets "could not tell" there. The GitHub build keeps the route. The sampler's error messages are translatable.

## [0.7.2] - 2026-11-21

### Fixed
- A lost minute tick event comes back (#113). When the `botstormradar_tick` cron event went missing, page loads kept the radar going but nothing scheduled the event again until the next update or reactivation. Admin, cron and WP-CLI requests now restore it, and drop a second event if two requests added one at once. Visitor requests never write the cron option.

## [0.7.1] - 2026-11-20

### Fixed
- Cache check deadline (#101). Redirects and the replay's second request did not check the deadline, and every request could take the full 8-second timeout, so with slow answers a run took several times its 30-second budget. After route lookup, the sampler caps the HTTP timeout at the remaining budget and skips the request if less than a second remains. It waits between attempts only when another request can fit. A cookie finding requires a completed replay.
- Cache check cookie scope (#100). The check kept only each cookie's name and value and sent every cookie it was handed to the first cached page, so a cookie set for `/shop/` was sent to the home page, which a browser never does, and could be reported as taking that page out of the cache. Each cookie now keeps its path and domain, and the replay sends only the cookies a browser would send to that page, going to the first cached page that has any.
- The probe window now accepts 1 to 20 minutes (#99), leaving five minutes before the minute counters expire. Sites with a longer saved window use 20 minutes immediately. The default is 10 minutes.
- Locks without an object cache or APCu (#98). On the transient fallback the tick lock (and the page cache check's) was a read followed by a write, so two processes starting together could both take it and step the same minute twice, repeating state changes and alerts. The lock is now a row of its own (`botstormradar_lock_*`) claimed in one statement, taken over only after it expires, and released only by the process that holds it.
- AbuseIPDB automatic queue (#97). The run always took the oldest probe bans, and those it could not report were skipped without a trace, so they were taken again first every time and could hold back newer bans for two days. They now get an exports row with status `skipped` and the reason, and the run moves past them. A report that failed with nothing else waiting is now retried after 15 minutes by a run of its own, up to the third attempt; before, the retry waited for the next ban. GitHub build only.
- AbuseIPDB daily cap (#96). The cap accepts up to 1,000 reports a day, but the count read the report log, which keeps 500 addresses, so any cap above 500 was never reached. Accepted reports are now counted per UTC day in their own option (`botstormradar_abuseipdb_sent`), with an atomic database update so concurrent reports each count. GitHub build only.
- Page cache check (#95). On the route to the site's public address the certificate is now always checked, whatever core's `https_local_ssl_verify` filter says, so an answer from a server without the site's certificate is never taken as what visitors get; a certificate that does not verify is "no answer" for that page. The normal route, the site asking itself, still follows core's loopback default.
- Gate installation (#94). Activation and upgrade stored the new version even when the state file or the gate could not be written, so a failed write counted as done: a fresh install could have no gate and an upgrade could keep the old one. The outcome is now stored on its own (`botstormradar_gate_install`), retried every 5 minutes on admin, cron and WP-CLI requests until it works, and shown as an error notice on the Dashboard, Plugins and Bot Storm Radar screens and in the Gate section. GitHub build only.
- Update channel (#93). The GitHub build now carries an `Update URI` header pointing at GitHub, so the wordpress.org API no longer offers its package for it, and the updater runs on every request (cron, WP-CLI and management tools included, not only wp-admin) and drops any other source's update entry for the plugin. Before, a scheduled or automatic update could replace the GitHub build with the wordpress.org build, which has no early gate, as soon as wordpress.org carried a higher version. The wordpress.org build strips the header.

## [0.7.0] - 2026-11-02

### Added
- Page cache check (#86). A card on the Radar tab says whether a cache really answers the site's pages, from a daily sample of the home page, shop, one product, one category and one post, or on **Check now**. It names pages that ask to be cached and are not, cookies on uncached pages, cookies that take a visitor out of the cache, pages one cache answers while another does not store them, and pages asking caches to keep nonces longer than 12 hours. It says "could not tell" when it has no evidence, stores cookie names only, skips the daily run unless the radar is calm, and can be stopped per site. Filters: `botstormradar_cache_check_pages`, `botstormradar_cache_check_readers`.

## [0.6.0] - 2026-10-11

### Added
- Provider reports for probe bans (GitHub build only, #76). On the Bans tab each probe ban and probe would-be ban gets "Provider report": it looks up the network's abuse contact with RIPEstat's abuse-contact-finder (answers for every regional registry; at most three contacts, kept a week in a `botstormradar_abuse_contact_` transient, a failed lookup ten minutes) and opens a panel with the contact, a subject and a plain-text message to copy or open in the owner's mail app. The plugin never mails a third party, and the lookup runs only from the button. Same rules and evidence as the AbuseIPDB report: probe trips of one public address the ban guard allows, with recorded paths; the message names the site's domain, the paths without query strings, the probe count, the UTC window, the user agents and a failed search-bot claim.

## [0.5.0] - 2026-10-11

### Added
- Probe bans and would-be bans now show what the address asked for: the early gate keeps the last five distinct probed paths (with the method, query strings cut) and up to three user agents per probing address, and the drain adds them to the ban's evidence in the Bans tab. With APCu that is one short-lived key per address; on the spool it is one line per probe, written only while the minute's file is below half its cap, and kept for two hours in the option `botstormradar_probe_evidence` (at most 200 addresses, not autoloaded) because a trip can come minutes after the probes. Values are cut to 200 printable ASCII characters. GitHub build only; groundwork for abuse reports (#76).
- AbuseIPDB reports for probe bans (GitHub build only, #76). Settings, AbuseIPDB reports: API key, mode (off, by hand, automatic) and reports per day (50 by default). By hand, each probe ban and probe would-be ban on the Bans tab gets "Report to AbuseIPDB" with the categories and the exact comment before anything is sent. Automatic also reports every new probe ban in enforce mode, from a cron event a minute after the ban, up to 10 per run, retrying a failed report up to three times. Rules: probe trips only, with at least one recorded path; never an address the ban guard protects or that is not public, never a /24 or /64 range; one report per address in 24 hours; never twice for the same ban; at most the daily cap per UTC day, the rest waits for the next day. Outcomes are kept per address for seven days in `botstormradar_abuseipdb_log` (not autoloaded) and on the ban's `abuseipdb` row in the exports table. The comment holds the probed paths without query strings (e-mail-like strings masked), the probe count, the UTC window, the user agent and a failed search-bot claim; nothing about the site or its visitors. Adapted from WC Antifraud's reporter.

### Changed
- **Search bot check** switch on the Settings tab, off by default (second wordpress.org review). The reverse and forward DNS lookups that verify visitors claiming to be Googlebot, Bingbot, Applebot or Yandex run only when it is on. Off, those claims count as "not checked" on the Radar and their addresses are never banned: a trip is held on the Bans tab for a day and dropped, or queued for the check once it is switched on. DuckDuckBot is still checked against its address list. `replay --gate --verify-bots` still asks for DNS explicitly. A site that relied on the check has to switch it on after updating.
- The reverse-DNS host endings are written with their leading dot (`.googlebot.com`), which is what the match compares.

### Fixed
- The request classifier takes the admin-ajax, login, XML-RPC, comment, cron and admin paths from `admin_url()`, `wp_login_url()` and `site_url()`, and the REST prefix from `rest_get_url_prefix()`, instead of fixed paths, so a moved admin or login page is classified correctly (second wordpress.org review). The admin path also matches on a site in a subdirectory, which it did not before.
- `replay --gate --home=<path>` takes the uploads folder from WordPress instead of assuming `wp-content/uploads`.
- Google's user-triggered fetchers (Google-Read-Aloud, reverse DNS under Google's user-content domain) are no longer treated as a search-bot claim; they count as ordinary visitors. A single user-triggered fetch never trips a ban, and the plugin no longer names that domain.
- `verify_now()` itself refuses a reverse-DNS lookup while the Search bot check is off, unless the caller is an explicit `--verify-bots` run.

## [0.4.0] - 2026-10-10

### Fixed
- The one-time move from the `bsr_` names ran on every new install, so it renamed and deleted any other plugin's `bsr_` options and transients. It now runs only on a site whose `bsr_options` holds this plugin's own settings, or whose earlier move was interrupted. The 0.1.x clean-up and the drop of the 0.2.x tables at uninstall follow the same rule.
- Alert mails no longer say that nothing was blocked, and the Radar tab names everything that is refused.

### Added
- **Address lists** switch on the Settings tab, off by default. The plugin no longer downloads the Cloudflare ranges and the DuckDuckBot list by itself: it uses the lists it ships with (or the last ones downloaded) until the switch is on, which brings back the daily download. **Download address lists now** downloads them once. A site that relied on the daily download has to switch it on after updating.
- The wordpress.org build refuses inside the plugin. It has no early gate (the plugin directory does not accept a plugin that writes PHP files, a must-use plugin or an `auto_prepend_file` line), so `BotStormRadar_Inline_Gate` makes the gate's decision on `plugins_loaded` from the same rules, stored in an autoloaded option: 403 to probes for every address, and to banned addresses in enforce mode, counted on the Radar like the early gate's refusals, with probe trips through the usual trip path. Builds from GitHub releases keep the early gate and are unchanged. (#69)
- `build-zip.sh --wporg` leaves out the early gate, its installer, early loading, the state file and the channel, removes every block marked `github-build-only` in any PHP file, and fails when a reference to one of those classes is left. README.md and CHANGELOG.md stay out of that zip; its readme.txt describes that build.

### Changed
- Uninstalling deletes everything the plugin stored: every `botstormradar_` option and transient, the ban tables and the cron hooks.
- The beacon parameter is `botstormradar-beacon`; `bsr-beacon` is still answered for pages cached before the update, and log sources recognize both.
- The suspected-proxy notice shows on the Dashboard and the plugin's page only.
- The two "Reset the baseline" confirmations run from the enqueued admin script instead of inline `onclick` handlers.
- The object-cache group and the APCu key prefix are `botstormradar` instead of `bsr`. The counters of the minutes running at update time start again from zero, once.
- The JavaScript beacon ping is an enqueued script handle (`botstormradar-beacon`) with its line added through `wp_add_inline_script()`, and the admin styles have their own handle (`botstormradar-admin`).
- Every server variable, query variable and cookie the plugin reads is sanitized where it is read: the request URI through `esc_url_raw()` (it keeps its percent-encoding), headers and the user agent through `sanitize_text_field()`, the method through `sanitize_key()`. The address resolver gets only the five variables it reads (`BotStormRadar_IP_Resolver::SERVER_KEYS`), and the request-class filter gets sanitized arrays.
- `wp bot-storm-radar replay --csv` prints the CSV instead of writing a file; redirect it to keep it.
- The wordpress.org build leaves out the directory icons and banners, `load_plugin_textdomain()` and the debug logging, and uses the standard direct-access guard.
- readme.txt answers whether the plugin tracks visitors and what it keeps for how long.
- Settings texts say "before a page is built" instead of "before WordPress loads", which is true for both builds.
- The gate's decision is its own class, `BotStormRadar_Decision`, and the view of the ban tables and settings it decides with is `BotStormRadar_Projection`. The early gate bundles the decision as before; nothing changes in what it refuses. (#69)

## [0.3.1] - 2026-10-07

### Fixed
- The 0.3.0 migration renamed the minute-history chunks but left their old `bsr_min_...` names inside the chunk index. The new names sort before the old ones, so on every tick the pruning took the newest chunk for the oldest and deleted it: a site lost the minute rows of the current hour, every minute, while storm state, settings, bans and the learned baseline were unaffected. The migration now rewrites the indexes, and the update repairs a site already on 0.3.0 by rebuilding each index from the chunks that exist.

## [0.3.0] - 2026-10-07

Getting ready for wordpress.org. An update moves the data directory into the uploads folder and the stored names to the new prefix by itself, on the first load; nothing to do by hand except for a site with the nginx rule or the `wp-config.php` line for the data directory, whose path changes.

### Added
- `build-zip.sh` builds the release zip. `./build-zip.sh` gives the GitHub build as before, without the development files; `./build-zip.sh --wporg` gives the wordpress.org build, which leaves out the GitHub updater (the class and the two marked blocks that load it) and stops if any updater code is left.
- `readme.txt` in the wordpress.org format, with an External services section for the two address lists the plugin downloads once a day (Cloudflare ranges, DuckDuckBot). `version-bump.sh` updates its stable tag.
- Six screenshots for the wordpress.org listing in `.wordpress-org/` (not part of either zip) and a Screenshots section in `readme.txt`. They show demo data on documentation address ranges.

### Changed
- Prefix `botstormradar` instead of `bsr`, which has three characters where wordpress.org asks for four or more. Classes are `BotStormRadar_*` (files `class-botstormradar-*.php`), constants `BOTSTORMRADAR_*` (`BOTSTORMRADAR_VERSION`, `BOTSTORMRADAR_COUNTER_BACKEND`, `BOTSTORMRADAR_DEBUG_TIMING` in wp-config.php), and the hooks `botstormradar_request_class`, `botstormradar_known_classes`, `botstormradar_actions`, `botstormradar_bans_changed`, `botstormradar_protected_changed` and `botstormradar_beacon_url_base`. Stored names move too: every option (`botstormradar_options`, `botstormradar_state`, the per-source and per-hour ones, ...), the tables `{prefix}botstormradar_bans` and `{prefix}botstormradar_ban_exports`, the cron hooks `botstormradar_tick` and `botstormradar_refresh_cloudflare_ips`, the transients, the admin query argument `botstormradar_action` and the loopback action `botstormradar_gate_check`. A one-time migration on the first load after the update renames the options in place (values and autoload flags kept), renames the tables, drops the old transients and reschedules the cron hooks, under a lock so a WP-CLI run and a web request cannot both do it; a request that finds the move in progress leaves the plugin alone for that one request. A gate loader written by an earlier version keeps working, and a gate copy of an earlier version in the same request is still recognized.
- The data directory moves from `wp-content/bot-storm-radar-<random>/` to the uploads folder, `wp-content/uploads/bot-storm-radar-<random>/`, which is where wordpress.org expects plugins to write. An update moves an existing install: the gate is installed in the new directory, the must-use plugin and an early-protection line are pointed at the new loader, and the old directory is switched off with its `disabled` marker and emptied down to its loader. The old loader stays while a prepend setting PHP still caches may point at it and is removed by itself after a day, from a web request that did not load it. A move that cannot be completed (the new place or the must-use plugin is not writable) leaves the old directory running the gate and is tried again daily. What the gate had counted but the radar not yet read at the moment of the move, and the gate's own provisional bans in APCu, are dropped once. **If you added the nginx rule for the data directory, or the line in `wp-config.php`, change the path in it.**
- A gate copy returns at once when another copy already ran in the same request, so an old prepend line and the must-use plugin can never declare the gate twice.
- Settings, Gate: a note that early protection should stay off where PHP files are deleted from uploads, and a row for the previous data directory while it exists.
- The five files the gate bundles (`class-bsr-ip-resolver.php`, `-state-reader.php`, `-probe.php`, `-channel.php`, `-gate.php`) carry their direct-access guard as `defined( 'BSR_GATE' ) || defined( 'ABSPATH' ) || exit;`. Same rule as before, in a form Plugin Check recognizes. The bundler removes the new form.
- Plugin Check annotations with their reasons: the Cloudflare range lists and a reverse-DNS suffix are not offloaded assets, the ban queries take their table names from `$wpdb->prefix`, and `load_plugin_textdomain()` stays for builds installed from GitHub. In three multi-line queries the existing annotation sat on the wrong line.

### Fixed
- Every translatable string with placeholders now carries a `translators:` comment, and the one string with unnumbered placeholders (`Storm score %d: no signal fired. %s`) uses numbered ones. Plugin Check reported 68 errors for these.

## [0.2.0] - 2026-10-01

The gate: Bot Storm Radar now protects as well as reports. Probe refusal is on from the start; address bans start in observe mode.

### Added
- `wp bot-storm-radar replay --gate <file>...`: a dry run of the gate and the trips over a WordPress site's access logs (plain or .gz, merged in time order), with this site's settings simulated as enforce mode. It reports the requests the web server already refused, the static files it served, the requests that reached PHP, the probes the gate would refuse, the requests it would refuse from banned addresses, the WordPress builds that saves, and every trip with its time and paths. Protected addresses never trip; search-bot claims are listed as pending, or checked by DNS with `--verify-bots`. `--root` enables the missing-PHP rule, `--home` handles a site in a subfolder. Nothing is written and nothing is mailed. `--profile` is now required only without `--gate`.
- A Bans tab. It lists the bans in force and those that ended in the last seven days (address or range, reason, where it tripped, trip count, since, until or who unbanned it, and the evidence) with an Unban button, the would-be bans recorded in observe mode with a Clear button, and the addresses waiting for a search-bot check. Unbans made by hand are counted (`bsr_hand_unbans`) as the false-positive signal. The tables scroll on their own on narrow screens.
- Address bans by trips, observe mode first. Settings gain an Address bans section: the mode (observe only, the default, or enforce), the probe trip (3 probes in 10 minutes), the missing-page trip (20 page 404s from one address in a minute; missing images and other files never count) and the ban length (1 hour, 24 hours for an address that trips again within a day). Every trip goes through `BSR_Trips::trip()`: protected addresses never trip; an address whose user agent claims a search-bot family and has no verdict yet is held as pending until the tick has verified it and is banned only if the claim is fake (the gate gives such a claim no provisional ban either); observe mode records a would-be ban and refuses nobody; enforce mode writes the ban. Probe trips run in the gate with APCu and at the channel drain without it; missing-page trips run when the request ends. No mail per trip; one digest when more than 10 addresses are banned within an hour.
- Gate-side probe trips and provisional bans (where APCu is enabled). The gate counts each address's probes in a window; on the probe that reaches the threshold it bans the address in APCu at once, stamped with the current generation number, and sends a `trip` event through the channel. It enforces that ban only in enforce mode, while the generation is unchanged and the address has not been unbanned since, so an unban or any settings change that affects bans voids it on the next request. Observe mode never bans and sends a `wouldban` event instead. The drain turns `trip` events into ban rows through the guard (never for a protected address) unless voided, and records would-be bans (`bsr_would_bans`, capped at 200 addresses) for the Bans tab. Settings that affect bans (mode, probe rules, allowlist, proxies, any `trip_*`) raise the generation when they change. The trip thresholds and the enforce switch arrive with the trips change; until then the state has no trip settings and nothing trips.
- The gate channel. Every probe or banned request the gate refuses is written to a channel that the minute tick empties into the radar's counters before it computes its rows: APCu keys per site and minute where APCu is enabled, otherwise a spool of one file per minute in the data directory (256 KB cap per minute, at most 120 files, the oldest deleted by the request that creates a new one). Each event is counted at most once: an APCu key is counted only by the drainer whose delete succeeds, a spool file only by the drainer whose rename claims it, and a drain interrupted after its claim loses that minute visibly instead of counting it twice. Minute rows gain `gate_probe` and `gate_ban`, which like web-server refusals never count toward addresses, volume or score, and per-address and per-class probe counts for the trips. The Radar's status card shows what the gate refused in the last 24 hours and anything the channel could not count. `BSR_Counters::incr()` takes an optional step.
- Probe refusal. The gate answers 403 before WordPress loads to requests for files only scanners ask for, for every visitor and whether or not address bans are enforced: paths with a part starting with a dot (except `/.well-known/`), copies of PHP files (`config.php.txt`, `wp-config.php.bak`), configuration and log files (`.yml`, `.ini`, `.log`, `package.json`, `web.config` and similar), archives and dumps outside the uploads folder (compressed sitemaps excepted), a bundled list of other applications' admin and debug paths, and `.php` files that do not exist. `BSR_Probe` holds the rules, needs no WordPress and is bundled into the gate. The radar counts probes that reach WordPress as a new `probe` class. The Settings tab gains a Probes section with the switch (on by default), the full list, and the owner's own patterns and exceptions (`*` wildcard).
- `BSR_Guard::may_ban()`, the only way into the ban table. `BSR_Bans::trip()` asks it before writing, and the state rebuild asks again for every ban it passes to the gate. It refuses invalid addresses, ranges wider than /16 (IPv4) or /32 (IPv6), private, reserved and CGNAT addresses, the Cloudflare ranges, the declared proxies, the new allowlist, administrator addresses seen in wp-admin in the last 24 hours, and addresses with a verified search-bot verdict. A range is refused when it overlaps any of them. Administrator addresses are recorded on authenticated wp-admin requests (in `bsr_admin_addresses`, refreshed at most hourly). A newly seen administrator or a newly verified bot rebuilds the state file, whose `admins` and `bots` lists the gate already honors.
- A "Never ban" setting (the allowlist): one address or CIDR range per line, never banned or refused.
- Early protection, opt-in from the Settings tab. `BSR_Gate_Early` points PHP's `auto_prepend_file` at the gate loader with one marked block, in `.user.ini` in the WordPress folder on PHP-FPM or CGI, or as `php_value` in `.htaccess` on Apache mod_php, so the gate runs before WordPress. A request to `admin-ajax.php` carrying `X-BSR-Gate-Check` confirms it: the gate answers `X-BSR-Gate: early` when it ran first and `mu` when only the must-use plugin loaded it. A different `auto_prepend_file` already in force, or another such line in the file, is reported and never replaced or chained. Deactivation removes the block right after writing the `disabled` marker. The Settings tab gains a Gate section showing the gate copy, the must-use plugin, the marker, early protection and this server's `user_ini.cache_ttl`, with enable, disable and check buttons. The README gives the `wp-config.php` line for servers that honor neither file.
- A stable gate loader, a manifest and versioned gate copies. The data directory now holds `loader.php`, written once and never rewritten, which reads `manifest.php` (the `<?php exit; ?>` plus JSON format, read as data) and includes the gate copy it names, `gate-<version>-<hash>.php`. With `opcache.validate_timestamps=0` a PHP worker keeps the version of a file it compiled first, so each new gate gets a new name instead of rewriting the old one. The two previous copies are kept, and older ones are deleted once the manifest has pointed away from them for more than an hour. The mu-plugin now includes the loader.
- The `disabled` marker. While a file named `disabled` exists in the data directory the loader does nothing, which switches the gate off within one request. Deactivation writes it first and activation removes it last; the README explains how to create it by SFTP. Uninstall now keeps the loader, the marker and the directory, because a cached `auto_prepend_file` line may still point at the loader.
- The gate. `BSR_Gate` runs before themes and plugins without loading WordPress or touching the database. It resolves the visitor with the state file's trust configuration, lets protected addresses through (private and reserved addresses, the CDN and declared proxy ranges, the allowlist, administrator and verified-bot addresses) and, in enforce mode, answers 403 to an address under an active ban. The expiry is checked on every request, so a ban ends without cron, and a login cookie is not an exemption because the gate cannot validate one. Enforce mode has no setting yet, so the gate observes only and refuses no one.
- `BSR_Gate_Install` writes the gate as one self-contained file in the data directory (the resolver, the state reader and the gate, with every class renamed to a `BSR_Gate_` prefix so they never collide with the plugin's own), checks that it parses before it replaces the previous one, and installs a mu-plugin loader, `wp-content/mu-plugins/bot-storm-radar-gate.php`, that includes it by absolute path only when the file exists. Installed on activation and on every version change, and removed on deactivation and uninstall. Where APCu is available the gate caches the decoded state, keyed on the file's inode, modification time and size.
- Ban tables `{prefix}bsr_bans` and `{prefix}bsr_ban_exports` (schema version in `bsr_db_version`, created on activation and on load when missing). One row per banned key, unique on the address in binary form plus the prefix length, so an address and its /64 are separate keys. `BSR_Bans::trip()` is a single `INSERT ... ON DUPLICATE KEY UPDATE` that keeps the later expiry and counts the trip; `BSR_Bans::unban()` is a single `UPDATE` that ends the ban now, records who lifted it, and raises the generation number (`bsr_generation`) that later lets an unban override bans decided before it. Evidence is capped at 10 entries of 200 characters per list. Rows that expired more than 30 days ago are deleted daily unless an export removal is still pending. Nothing writes to these tables yet; the gate and the trips arrive in later changes.
- `uninstall.php`, which drops the two ban tables and their options. The rest of the plugin's data is left as it was.
- The gate's state file. It lives in a data directory `wp-content/bot-storm-radar-<random>/` (suffix kept in `bsr_data_dir`) with an `index.php` and an Apache deny-all `.htaccess`; the README gives the nginx rule. `state.php` starts with `<?php exit; ?>` followed by JSON: a web request for it returns an empty body, and `BSR_State_Reader` (no WordPress needed) reads it as data, so opcache never serves a stale copy. `BSR_State::rebuild()` builds it from the ban tables and the options under an exclusive lock, writes a temporary and renames it into place. It runs on every ban and unban, on a settings save, on a Cloudflare range refresh and daily. It carries the trust configuration, active bans with their expiry, addresses unbanned in the last 24 hours, the generation number, the mode (observe until a later change adds the setting) and the alert recipients, never evidence. Uninstall removes the directory.

### Changed
- Client address resolution moved into `BSR_IP_Resolver`, a class with no WordPress dependency that takes the server variables and a trust configuration (Cloudflare ranges, declared proxies, the forwarding switch). `BSR_Client_IP::resolve()` calls it with the options, and `BSR_Client_IP::trust_config()` returns that configuration, so the v0.2 gate can resolve the visitor before WordPress loads and get the same answer. The pure IP helpers of `BSR_Helpers` (`is_valid_ip`, `is_public_ip`, `ip_in_cidr`, `ip_in_list`, `parse_list`) delegate to it. No behavior change.

## [0.1.7] - 2026-09-22

### Added
- Absolute 5xx rule for log sources. A minute with at least `error_burst_5xx` responses in the 5xx range (default 20) mails one alert per episode and logs it in the source's storm timeline without changing the storm state; the episode ends after `error_burst_clear_minutes` minutes (default 15) below the threshold. The ratio rule needs 5xx to be half of a minute's requests, so 108 HTTP 500 in fourteen seconds of a 700-request minute never fired it.
- `wp bot-storm-radar source reset-baseline <id>` forgets a log source's learned baseline and starts learning again.

### Changed
- Plain-language description. The plugin header and the README now open with the problem (swarms of single-request addresses that per-address tools cannot see) instead of the metric names, the Radar tab starts with a short paragraph saying what the score measures and that a quiet site scores 0, the score card says where warning and storm start, and the "Plumbing" card is called "Status". Prompted by a tester who could not tell what the plugin was for from its own screens.
- Behind a page cache (`WP_CACHE` on) with slow requests still counting toward error pressure, the Settings tab and the Radar tab now say that slow requests measure cache misses there and to set "Slow request" to 0.
- Log sources no longer count requests the web server refused (status 403, 429 or 444) toward addresses, volume or request classes. They go to a new `refused` figure on the minute row, shown on the Radar tab's score card, in the explanation of every transition, in alert mails and in the ingest and replay output. On a wiki whose server refuses crawler requests at a gate, the seven-day baseline had learned 308 addresses a minute while the served traffic ran at 30 to 83, so a known flood replayed against it produced no transition and the volume gate opened only above five times the real traffic. Existing log sources need `wp bot-storm-radar source reset-baseline <id>` once after the upgrade.

### Fixed
- `wp bot-storm-radar replay` with `--baseline-ips` sent real alert mails to the site's recipients. The figure is stored as the scratch source's learned baseline so that the explanations read it, and a learned baseline is what switches a log source's alerts on. The replay source is now excluded from mailing whatever its baseline says, as the command's help always promised.

## [0.1.6] - 2026-09-15

### Fixed
- A log source's alerts now wait for a baseline day with at least 23 hours of data, as documented. In 0.1.5 they started at the first midnight after the source was added, because the baseline also summarizes the partial first day (60 minutes of data are enough for that).

## [0.1.5] - 2026-09-15

### Added
- Traffic sources. The site keeps its option names; other sources store their minute rows, baseline, state and transitions under `bsr_<source>_*`.
- Log sources read from a web server's access log (`combined` format) through WP-CLI: `wp bot-storm-radar source add|list|remove`, `wp bot-storm-radar ingest`, `wp bot-storm-radar replay`. Profiles `mediawiki` and `wordpress`. Positions are kept per file by inode and offset and committed at minute boundaries; daily rotation by rename and in-place truncation are followed. A log source mails its transitions once its baseline holds one full day, to its own recipients (`--alert-to`) or the site's; the subject and body name the source and link to its radar.
- Radar tab per source: a source switcher, each source's own state, last minute, baseline, chart, classes, top keys and storm timeline, and for a log source a log reader card with its files, the last ingest, its alert recipients and reset links. The dashboard widget lists every log source and warns when a log has not been read for five minutes. The Settings tab lists log sources read-only.
- In-memory counter backend, used by the log reader only.
- Request classes `special` and `revision` (MediaWiki special pages, old revisions, diffs and non-view actions), both counted as sensitive for endpoint concentration.

### Fixed
- A storm held up by error pressure alone (many 5xx at a low score) no longer leaves and re-enters the storm state in the same minute every `storm_hold_minutes`. Those minutes counted as quiet for the hold, so storm moved to cooling and the error-pressure rule sent it straight back, with a "Bot storm detected" alert each time. Cooling now starts only after the hold passes with neither a high score nor high error pressure.

## [0.1.4] - 2026-09-15

### Changed
- A minute that takes the radar from calm through warning to storm now sends one alert, "Bot storm detected", saying it went from CALM through WARNING to STORM within one minute. Before, the warning and the storm mail went out in the same second for every such episode. Both transitions are still logged on the Radar screen. With storm alerts switched off, the warning alert is still sent.
- For custom `BSR_Actions` implementations, the warning context of such a minute carries `continues_to` => `storm` and the storm context `started_from` => `calm`.

## [0.1.3] - 2026-09-04

### Fixed
- The "error pressure alone" rule no longer turns a quiet minute into a storm. It now needs the same minimum of distinct addresses as the score (the "Minimum distinct addresses" setting). With a page cache in front, PHP mostly sees cache misses, and three slow requests from two addresses were enough to re-trigger a storm every fifteen minutes and email each time.
- The tick no longer repeats a minute it has already processed. A slow front-end request loads the options at its start; when the cron tick ran meanwhile, the inline guard at that request's shutdown saw a stale cursor and a stale state, recomputed the same minute and sent the transition alert again (two to five copies of each). The tick now drops the runtime options cache after taking its lock and re-reads the cursor, the state, and the stored rows.
- Alerts are formatted in the site language. When the inline guard ran the tick inside a translated front-end page, the date and the decimals followed that page's locale.

## [0.1.2] - 2026-09-03

### Changed
- Client IP resolution is now the same code as WC Antifraud 1.7.0's `WCAF_Client_IP`, copied with the prefix renamed, so the two plugins agree on who the client is and fixes land in both. Gains over 0.1.1: header values with a port suffix are normalized, carrier-grade NAT peers (100.64.0.0/10) count as local proxies, a Cloudflare peer without `CF-Connecting-IP` falls back to the forwarded-header walk, and the undeclared-proxy notice gains a "Not a proxy" dismissal (30 days) next to "Trust this proxy".
- The daily address-list refresh hook is now `bsr_refresh_cloudflare_ips` (the DuckDuckBot list refreshes on the same hook). An upgrade routine reschedules it and removes the 0.1.1 hook and options on the first request after the update.

## [0.1.1] - 2026-09-02

### Fixed
- The beacon URL now goes through `index.php` explicitly (`/index.php?bsr-beacon=`), so a plugin or server rule that redirects the bare root (a language redirect to `/en/`, a static front page) can no longer swallow it before the plugin answers. Filter `bsr_beacon_url_base`.
- On the APCu backend the minute tick refuses to run from the command line (wp-cli cron, `wp cron event run`): a CLI process cannot see the counters PHP-FPM wrote and would have stored empty minutes while advancing the cursor past the real data. The inline guard on the next front-end request does the work instead, and the Radar screen says so.

## [0.1.0] - 2026-09-02

Radar only. Detects and reports; nothing is blocked, challenged, or rate-limited.

### Added
- Request classifier with one class per request (html, search, rest, xmlrpc, login, register, comment, admin-ajax, wc-ajax, checkout, cart, asset, 404, other) and the `bsr_request_class` filter. The WooCommerce module adds wc-ajax with its action, Store API cart and checkout, and `?add-to-cart=`.
- Counter store with three backends, detected in order: persistent object cache with atomic increments, APCu, and a transient fallback that buffers per request and writes once at shutdown. Sliding one-minute and ten-minute windows keyed by address, IPv4 /24, IPv6 /48, user-agent hash and WordPress session. Counters never live in options on the request path.
- Swarm metrics per finished minute: single-hit ratio, asset ratio, user-agent evenness, error pressure, endpoint concentration, and the storm score gated by traffic volume against the baseline.
- Beacon: a one-pixel image and a JS ping on every front-end HTML page, answered by the plugin itself with 204 and `Cache-Control: no-store`, counted by address. Unique per page render and per ping, so page caches do not hide it.
- Learned baseline over the first seven days (median distinct addresses per minute, normal asset ratio), frozen once learned, shown beside each threshold, with a reset.
- Good-bot verification for Googlebot, Bingbot, Applebot, Yandex (reverse DNS plus forward confirmation, queued off the request path) and DuckDuckBot (published address list, bundled and refreshed daily). Verdicts cached per address for a day; the dashboard labels claims as verified, fake, or pending.
- Storm state machine with calm, warning, storm and cooling, configurable thresholds and hold times, escalation rungs, and a transition log with the metrics and a plain-words explanation for each transition. Actions go through the `BSR_Actions` interface; the only implementation logs and alerts.
- Minute tick through WP cron with a self-healing guard: when the tick is late, the next front-end request runs it after its response is flushed.
- Trusted-proxy address resolution: Cloudflare ranges (fetched daily, bundled fallback), local proxies trusted automatically, owner-declared proxies, detection of an undeclared public proxy with a one-click trust button, and an insecure legacy switch that trusts every forwarding header.
- Admin screen with the Radar tab (state, last 24 hours per minute, top classes, top keys, bot claims, storm timeline) and the Settings tab (thresholds with the baseline beside each, hold times, alert recipients, proxies). Dashboard widget with the state and the last storm.
- Plain-text alert emails on warning, storm, and all-clear.
- GitHub release updater.
