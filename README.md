# Bot Storm Radar

![Bot Storm Radar](assets/banner-1544x500.png)

[![Version](https://img.shields.io/badge/Version-0.9.0-red.svg)](https://github.com/ProWoos-Devs/bot-storm-radar/releases)
[![WordPress](https://img.shields.io/badge/WordPress-6.0+-blue.svg)](https://wordpress.org/)
[![PHP Version](https://img.shields.io/badge/PHP-7.4+-purple.svg)](https://php.net/)
[![License: GPL v2](https://img.shields.io/badge/License-GPL%20v2-green.svg)](https://www.gnu.org/licenses/gpl-2.0.html)

**Bot attacks no longer come from one address.** They come as swarms of thousands of addresses that each make one or two requests, so a tool that judges visitors one by one sees nothing wrong. Bot Storm Radar is a WordPress plugin that watches the crowd instead. Every minute it counts how many different addresses visited, how many made only one request, how many loaded a stylesheet or a script the way a real browser does, and how evenly the browser names are spread. It turns that into a storm score, learns what normal traffic looks like on your site, and tells you in plain words whether a bot storm is running right now and why.

Since 0.2 it also protects. A gate that runs before WordPress refuses requests for files only scanners ask for (`.env`, `.git`, backups, other applications' admin pages), and a single address that keeps probing or asking for missing pages can be banned for a while. Address bans start in observe mode: they are listed, nobody is refused, until you switch them on.

> **Current Version: 0.9.0** | **Released: December 20, 2026**

## Why

On 2026-08-19 one operator sent 268,851 requests to a WordPress site in three hours from 256,441 distinct addresses. 250,052 of them made exactly one request. Six browser user-agent strings were rotated evenly across the pool, and 99 percent of the addresses never fetched a stylesheet or a script. Every per-IP tool on that server worked correctly and none of them could see the attack, because no single address did anything wrong.

Bot Storm Radar looks at the crowd instead of the individual.

## What the radar does

The radar observes and reports; swarms are never blocked by it. On a quiet site or a test install the numbers stay near zero and the state stays calm. That is the radar saying nothing looks like a swarm, not a plugin doing nothing.

- **Request classes.** Every request is classified once: html, search, rest (users, Store API, other), xmlrpc, login, register, comment, admin-ajax, wc-ajax, checkout, cart, asset, 404. WooCommerce adds its classes when present.
- **Counters** in sliding one-minute and ten-minute windows keyed by address, IPv4 /24, IPv6 /48, user-agent hash and WordPress session. Stored in the persistent object cache when there is one (Redis, Memcached), in APCu next, and in a transient fallback as the last resort. The Radar screen says which backend is active and warns on the fallback.
- **Swarm metrics** every minute: single-hit ratio, asset ratio (a beacon that real browsers fetch and swarms do not, uncacheable so page caches do not hide it), user-agent evenness, error pressure, endpoint concentration, and the combined storm score, gated by traffic volume against the learned baseline.
- **Sustained endpoint pressure** (off by default, Settings → Storm thresholds). A separate warning for traffic too slow for the minute score: ten complete minutes in a row in which one sensitive request class gets more than three times its normal rate, from many different IPv4 /24 or IPv6 /48 networks. Networks are counted in a fixed-size hashed sketch, corrected for collisions, and no address or network is stored in it; verified search bots do not count as evidence. The signal never changes the storm score, starts or prolongs a storm, or bans anyone. Each class learns its normal rate from daily 90th percentiles, frozen after seven days; before the first daily summary there is no signal. The Radar shows the rates in use. If an attack ran while it was learning, `wp bot-storm-radar endpoint-rates --clean-logs=<files>` previews rates taken from quiet days, day by day, and `--save` puts them in place without touching the rest of the baseline. The limits on networks (at least 16 in the ten minutes, and one per three requests) are provisional. Works for the site and log sources.
- **Learned baseline** over the first seven days: median distinct addresses per minute and the normal asset ratio, shown beside each threshold.
- **Good-bot verification.** DuckDuckBot is verified against its published address list. Googlebot, Bingbot, Applebot and Yandex are verified by reverse DNS plus forward confirmation once the **Search bot check** setting is on (off by default; off, their claims count as not checked and are never banned). Verdicts are cached per address for a day. A user agent alone proves nothing; the dashboard labels claims as verified, fake, pending or not checked.
- **Storm states** calm, warning, storm, cooling, with the real transitions and hold times. Every transition is logged with the metrics that caused it and an explanation in words.
- **Alerts** by plain-text email on warning, storm, and all-clear. An optional filter, off by default, keeps warning and storm emails for heavy traffic or performance problems.
- **Trusted-proxy address resolution.** A forwarding header is believed only when the request arrived through a known proxy: Cloudflare (ranges fetched daily, bundled fallback), a local proxy (private, link-local or loopback peer address), or a proxy you declare. Spoofed `X-Forwarded-For` from an ordinary client is ignored. An undeclared public proxy is detected and can be trusted with one click.
- **Radar screen** with the current state, the last 24 hours per minute, top classes, top keys, bot claims, and the storm timeline. Dashboard widget with the state and the last storm.

**Page cache check.** Once a day, and on **Check now** on the Radar tab, it requests the home page, shop, one product, one category and one post of the site itself and says whether a cache answers them. It reads Cloudflare, Fastly, CloudFront, LiteSpeed, Varnish, nginx, Super Page Cache and host cache headers, plus a positive `Age`, and says "could not tell" rather than "not cached" when it has no evidence. It names the cookies on pages that are not cached and the cookies that take a visitor out of the cache. It changes no setting, and stores cookie names only. An administrator can mark a site as uncached on purpose, which stops the daily check, or switch the daily check off under **Page cache check** on the Settings tab (on by default in this build, off in the wordpress.org build). In this build only, when the server's own answer for the site's host name is not among its DNS records (a hosts-file entry), the check connects to the public address so that it sees the CDN. Filters: `botstormradar_cache_check_pages` and `botstormradar_cache_check_readers`.

## What the protection does (0.2)

- **The gate**, loaded by a must-use plugin before other plugins, or before WordPress itself with early protection. It never loads WordPress or queries the database.
- **Probe refusal** (on by default): 403 for `.env` and other dot-files, copies of PHP files, configuration and log files, backups and dumps, other applications' admin paths and `.php` files that do not exist. Files the web server serves itself never reach it.
- **Address bans by trips**, observe mode first: probes from one address (3 in 10 minutes) or missing pages (20 in a minute) ban it for an hour, a day on a repeat. Administrators, verified search bots, Cloudflare and declared proxies, and a never-ban list are never banned; a search-bot claim is verified by DNS first, or never banned while the Search bot check is off.
- **The Bans tab**: bans with their evidence and Unban, would-be bans, claims waiting for verification. One digest mail when more than 10 addresses are banned in an hour.
- **`replay --gate`**: a dry run over your access logs before you switch bans on.
- **AbuseIPDB reports** (this GitHub build only): with an API key saved under Settings, AbuseIPDB reports, a probe ban or would-be ban gets a Report button with a preview of the exact comment, or, in automatic mode, every new probe ban in enforce mode is reported. Only probe trips with recorded paths, never missing-page trips, swarm members or protected addresses; one report per address a day and a daily cap you set. The report goes to `https://api.abuseipdb.com/api/v2/report` with the address, category 21 (19 as well for a fake search-bot claim), the first trip's time and a comment made of the probed paths without query strings, the probe count, the UTC window and the user agent. AbuseIPDB reports are public. Nothing is sent while reporting is off or no key is saved. A free AbuseIPDB account, with its API key saved under Settings, is recommended. Every scanner reported from your site is one more that other sites can refuse, which makes the web a little safer for everyone.
- **Provider reports** (this GitHub build only): a probe ban or would-be ban gets a Provider report button. It looks up the abuse contact of the address's network with RIPEstat's abuse-contact-finder (`https://stat.ripe.net/data/abuse-contact-finder/data.json`, sending only the address) and shows a plain-text report with a subject, ready to copy or open in your own mail app. The report names the site's domain, the probed paths without query strings, the probe count, the UTC window and the user agent. The plugin never mails the provider. The lookup runs only when you press the button; its answer is kept a week.

## Blocking a swarm the radar detects

The radar detects the swarm and tells you which kinds of request it makes. Blocking it happens in front of WordPress, and the right place depends on what the swarm asks for.

- **Pages a cache can store** (home page, posts, products, categories). Make sure a page cache or CDN really answers them, so a swarm never reaches WordPress. Run **Check now** on the Radar tab. It says which pages are not stored and which cookies take a visitor out of the cache.
- **Pages a cache cannot store** (search, add to cart, filtered listings, the login page). Limit the request rate for those paths at your CDN or web server, or let your CDN challenge visitors there while the storm lasts.
- **The WooCommerce checkout.** A swarm that tries stolen cards with a new address for every attempt is refused by [WC Antifraud](https://github.com/ProWoos-Devs/wc-antifraud), a free plugin by the same author.

Banning addresses does not help against a swarm, because each address makes only one or two requests. That is why the plugin's own bans are aimed at single addresses that keep probing.

## What it does not do yet

Storm mode with the Cloudflare exporter and the challenge, the other exporters (CrowdSec, fail2ban, web-server include), health signals for a database that is down, a capacity estimate, multisite. See the roadmap in the design document.

## Usage reports (opt-in)

A swarm rarely visits one site, and each site sees only its own slice of it. Reports from many sites show storms arriving in the same minutes with the same shape, and that is what the weights of the storm score and the default thresholds of later versions are chosen from. A later version can only be checked against storms that were reported, so a site that sends reports makes sure the kind of storm it receives is among them. A report holds numbers about a storm, never an address, a network or a user agent, so it cannot name an attacker, and it does not hold your site's address or name.

Off unless you switch them on. The plugin asks once on its own page; the switch is **Usage reports** on the Settings tab, or `wp bot-storm-radar telemetry on`. With a yes it sends one report a day from WordPress cron to `https://prowoos.com/wp-json/prowoos-telemetry/v1/report`, so that storms can be compared across sites and the default thresholds tuned from real ones. Before a yes nothing is sent and nothing is collected for a report.

A report holds a random install ID (never the site address), versions and environment facts, the detection settings and the learned baseline, counts since the last report, and one summary per finished storm: start to the minute, duration, the peak minute in numbers, totals, requests per request class, search-bot claims by outcome, and how it ended. Never visitor addresses, user-agent strings, URLs or paths, the site address, emails, or the names of cookies, sources and log files. The full list is in `readme.txt` under External services.

```bash
wp bot-storm-radar telemetry status   # on or off, how the last report went
wp bot-storm-radar telemetry show     # what a report holds, and the report as it would be sent now
wp bot-storm-radar telemetry on       # makes a random install ID
wp bot-storm-radar telemetry send     # send one now
wp bot-storm-radar telemetry off      # stops the reports, deletes the install ID here
wp bot-storm-radar telemetry delete   # also has the receiver delete what it stored
```

## Requirements

- WordPress 6.0+
- PHP 7.4+
- A persistent object cache or APCu is strongly recommended. Without one, counters fall back to transients in the database, which hold 2,000 entries a minute. A busier minute is marked incomplete and decides nothing; after five in a row you get one mail, at most one an hour.

## Installation

1. Upload the `bot-storm-radar` folder to `/wp-content/plugins/`
2. Activate the plugin through the WordPress Plugins menu
3. Open **Bot Storm Radar** in wp-admin. Leave it running for a week so the baseline can learn, then review the thresholds on the Settings tab.

## Gate

The plugin installs a small must-use plugin, `wp-content/mu-plugins/bot-storm-radar-gate.php`, that loads its gate before any other plugin. The gate reads the state file in the data directory, never loads WordPress and never queries the database, and answers 403 to probes and to an address under an active ban. Address bans start in observe mode. Deactivating Bot Storm Radar removes the loader. If the gate file is missing the loader does nothing, so the site keeps working.

**Probes.** The gate also refuses, with 403, requests for files only scanners ask for: `.env` and `.git` files, copies of PHP files, configuration and log files, backups and database dumps, other applications' admin pages, and `.php` files that do not exist. It does this for every visitor. Files your web server serves itself never reach it, so on a normal site these requests would only ever have ended as a WordPress "not found" page. The full list, a switch and your own exceptions are on the Settings tab under Probes.

**Address bans.** One address that keeps asking for scanner files, or for many pages that do not exist, trips and is banned for a while; the gate then answers it 403 before the site loads. It starts in observe mode: trips are listed as bans that would have happened, and nobody is refused until you switch to enforce on the Settings tab. Administrators, verified search bots, the never-ban list and the proxies are never banned, and an address that claims to be a search bot is verified first. Swarms of many addresses are only reported, on the Radar tab.

**Early protection.** By default the gate runs from the must-use plugin, after WordPress has connected to the database. On the Settings tab, **Enable early protection** makes it run before WordPress instead, so a refused request costs no database connection and the gate keeps working while the database is down. The plugin writes one marked block pointing PHP's `auto_prepend_file` at the gate loader: in `.user.ini` in the WordPress folder on PHP-FPM, or as `php_value` in `.htaccess` on Apache with mod_php. It then checks with a request to the site that the gate really runs first. PHP-FPM re-reads `.user.ini` only every `user_ini.cache_ttl` seconds (300 by default; the screen shows this server's value), so switching on or off can take that long. If another `auto_prepend_file` is already in use, for example by a firewall plugin, Bot Storm Radar reports it and never replaces or chains it. Deactivating the plugin removes the block.

On a server that honors neither file, the same can be done by hand with one line at the very top of `wp-config.php`, right after `<?php`, using the loader path shown on the Settings tab. The plugin never edits `wp-config.php`:

```php
include_once '/path/to/wp-content/uploads/bot-storm-radar-<random>/loader.php';
```

**The wordpress.org build** has no early gate, because the plugin directory does not accept a plugin that writes PHP files, a must-use plugin or an `auto_prepend_file` line. It makes the same decision inside the plugin, on `plugins_loaded`, from the same rules stored in an autoloaded option, and answers 403 to probes and to banned addresses in enforce mode. WordPress has then connected to the database and loaded the plugins, so a refusal costs more than in the early gate, and still far less than a page. Builds from GitHub releases keep the early gate.

**Switching the gate off without wp-admin.** Create an empty file named `disabled` in the data directory (`wp-content/uploads/bot-storm-radar-<random>/`), by SFTP or in the host's file manager. The gate stops on the next request. Delete the file to switch it back on. Uninstalling the plugin leaves that directory with a few-line `loader.php` and the `disabled` marker, which do nothing and can be deleted by hand once no `auto_prepend_file` setting points at them.

## Trying the gate on your own logs

Before switching address bans to enforce, replay a few days of the site's access logs through the gate. Nothing is written and nothing is mailed:

```
wp bot-storm-radar replay --gate /var/log/nginx/access.log.2.gz /var/log/nginx/access.log.1
```

It reports how many requests reached PHP, how many the gate would have refused as probes or as coming from a banned address, and every address that would have tripped, with the paths it asked for. Add `--verify-bots` to check search-bot claims by DNS, and `--root=/path/to/wordpress` to include the missing-PHP rule.

## Data directory

The plugin keeps the files its gate reads in `bot-storm-radar-<random>/` in the uploads folder (`wp-content/uploads/` unless the site moved it). Nothing there is meant to be served. On Apache the directory's own `.htaccess` refuses every request. On nginx, add this inside the site's `server` block (`^~` makes it win over the site's `\.php$` location):

```nginx
location ^~ /wp-content/uploads/bot-storm-radar- {
    deny all;
}
```

Up to 0.2.0 the directory sat directly in `wp-content/`. An update moves it: the gate is installed in the new place, the must-use plugin and an early-protection line are pointed there, and the old directory is switched off with its `disabled` marker and emptied down to its loader. That loader is kept while a setting PHP still caches may point at it, and removed by itself about a day later. A site that added the line to `wp-config.php` by hand has to change the path in it; the Settings tab says so when it sees the old loader still being loaded. If you added the nginx rule above for the old path, change it to the new one.

With early protection, PHP is told to load the gate loader first, and it stops every request when that file is missing. If your host or a security scanner deletes PHP files from the uploads folder, leave early protection off. The must-use plugin checks that the loader exists and has no such risk.

Every data file in the directory is written with `<?php exit; ?>` as its first line and a `.php` name, so a server that runs PHP returns an empty body for it even without that rule. The one exception is `gate.php`, the gate itself; requested directly it only runs the gate check and returns nothing else.

## Log sources

Traffic that never reaches WordPress, such as a MediaWiki on the same server or requests nginx answers from its page cache or refuses at a gate, can be read from the web server's access log (nginx or Apache `combined` format). Each log source keeps its own minute rows, learned baseline and storm state. Sources are defined and run from WP-CLI only:

```bash
wp bot-storm-radar source add wiki --profile=mediawiki --label="Wiki" \
  --logs=/var/log/nginx/wiki_access.log,/var/log/nginx/wiki-en_access.log \
  --alert-to=ops@example.com   # optional, default: the site's alert recipients
wp bot-storm-radar ingest            # once a minute, from a system timer
wp bot-storm-radar source list
wp bot-storm-radar replay old.log.gz --profile=mediawiki --baseline-ips=60   # what the radar would have said
wp bot-storm-radar replay incident.log.gz --profile=mediawiki --clean-logs=quiet-1.log.gz,quiet-2.log.gz   # also try the endpoint pressure warning
wp bot-storm-radar endpoint-rates wiki --clean-logs=quiet-1.log.gz,quiet-2.log.gz          # preview the normal rates; add --save to use them
wp bot-storm-radar source reset-baseline wiki   # forget the learned baseline, learn again
```

The Radar tab gets a switcher with one entry per source, each with its own state, chart, classes, top keys and storm timeline, and a log reader card (files, last ingest, alert recipients, per-source resets). The dashboard widget lists every source, and the Settings tab shows the sources read-only.

Profiles: `mediawiki` (page views, special pages, old revisions, search, login, api.php, with `load.php` as the real-browser signal) and `wordpress`. A line the web server answered with 403, 429 or 444 is a request it refused without doing any work; it counts toward the minute's `refused` figure, shown on the Radar tab and in explanations, and toward nothing else, so a crawler flood the server refuses at a gate does not define what normal traffic is. A baseline learned before this rule includes those addresses and is too high; forget it once with `source reset-baseline`. The first ingest starts at the current end of the files. A log source mails its transitions, naming the source, once its baseline holds one full day of data; until then it only logs them, because a busy log scored against the minimum-addresses floor can look like a storm.

Log sources also carry an absolute 5xx rule. The error-pressure rule is a ratio and a short burst of server errors inside a busy minute never reaches it, so a minute with at least `error_burst_5xx` responses in the 5xx range (default 20) sends one alert per episode, without touching the storm state. The episode ends after `error_burst_clear_minutes` minutes (default 15) below the threshold. Bursts appear in the source's storm timeline.

Behind a page cache PHP sees mostly cache misses, so the site's "slow request" measure counts the cache rather than the site. Set `Slow request (ms)` to 0 there, so that error pressure counts 5xx responses only; the Settings tab and the Radar tab say so when `WP_CACHE` is on and slow requests still count.

## Hooks

- `botstormradar_request_class( array $result, string $path, array $query, array $server )` adds or overrides the request class.
- `botstormradar_known_classes( array $classes )` extends the fixed set of classes the metrics enumerate.
- `botstormradar_cache_check_pages( array $pages )` changes the pages the page cache check requests, kind => URL. URLs off the site are dropped.
- `botstormradar_cache_check_readers( array $readers )` adds cache headers, header name => callable returning `hit`, `miss`, `dynamic` or `bypass`.
- `botstormradar_storm_ended( array $storm, string $source )` fires when a storm is over and the state is back to calm, with its start, end, peak and highest rung.
- `botstormradar_actions( BotStormRadar_Actions[] $actions )` attaches implementations of the `BotStormRadar_Actions` interface, which later releases use for enforcement and export.

## Development

### Version Bump

```bash
./dev-tools/version-bump.sh [major|minor|patch] "description"
```

Updates the version in the plugin header, the `BOTSTORMRADAR_VERSION` constant, the README.md badge, the `readme.txt` stable tag, and CHANGELOG.md.

### Build

```bash
./build-zip.sh           # GitHub build, with the release updater
./build-zip.sh --wporg   # wordpress.org build, without it
```

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for a detailed history of changes.

## License

GPL v2 or later.
