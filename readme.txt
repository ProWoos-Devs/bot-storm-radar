=== Bot Storm Radar ===
Contributors: rafaelminuesa
Tags: security, bots, firewall, monitoring, bot protection
Requires at least: 6.0
Tested up to: 7.2
Stable tag: 0.9.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sees the bot swarms that per-address tools miss, says in plain words when a storm is running, and refuses scanner probes before a page is built.

== Description ==

Bot attacks no longer come from one address. They come as swarms of thousands of addresses that each make one or two requests, so a tool that judges visitors one by one sees nothing wrong. Bot Storm Radar watches the crowd instead.

Every minute it counts how many different addresses visited, how many made only one request, how many loaded a stylesheet or a script the way a real browser does, and how evenly the browser names are spread. It turns that into a storm score, learns what normal traffic looks like on your site, and tells you in plain words whether a bot storm is running right now and why.

It also protects. It refuses requests for files only scanners ask for before WordPress builds a page, and a single address that keeps probing or asking for missing pages can be banned for a while. Address bans start in observe mode, where they are listed and nobody is refused, until you switch them on.

**The radar**

* **Swarm metrics every minute.** Single-hit ratio, asset ratio, user-agent evenness, error pressure and endpoint concentration, combined into one storm score and gated by traffic volume.
* **Sustained endpoint pressure.** A separate ten-minute warning for unusually persistent distributed traffic to a single sensitive request class, even when the minute score is low. It compares with that class's normal rate and requires evidence of different networks from a bounded hashed sketch (no raw address or network is saved in this sketch). Verified search bots do not supply that evidence. It does not change the storm score or ban anyone. Enabled by default; switch it off under Storm thresholds. Works for the site and log sources; incomplete or missing minutes cannot trigger it.
* **Learned baseline.** Over the first seven days the plugin learns the site's normal number of distinct addresses per minute and its normal asset ratio, and shows them beside each threshold.
* **Storm states.** Calm, warning, storm and cooling. Every transition is logged with the numbers that caused it and an explanation in words.
* **Alerts** by plain-text email on warning, storm and all-clear, and when the counters stay full and the radar cannot judge the traffic. An optional filter, off by default, keeps warning and storm emails for heavy traffic or performance problems.
* **Good-bot verification.** DuckDuckBot is verified against its published address list. Googlebot, Bingbot, Applebot and Yandex are verified by reverse DNS plus forward confirmation once you switch on the Search bot check; until then their claims are counted as not checked and never banned. A user agent alone proves nothing.
* **The real visitor address behind a proxy.** A forwarding header is believed only when the request arrived through Cloudflare, a local proxy or a proxy you declare. A spoofed `X-Forwarded-For` from an ordinary client is ignored.
* **Radar screen** with the current state, the last 24 hours per minute, top classes, top keys, bot claims and the storm timeline, plus a dashboard widget.

The radar observes and reports. It never blocks a swarm. On a quiet site the numbers stay near zero and the state stays calm.

**The protection**

* **Refused early.** The refusal runs as soon as WordPress has loaded its plugins, before the theme, the query or any page is built, and reads its rules from one stored option without an extra database query.
* **Probe refusal**, on by default. A 403 for `.env` and other dot-files, copies of PHP files, configuration and log files, backups and dumps, other applications' admin paths and `.php` files that do not exist. Files your web server serves itself never reach it.
* **Address bans**, observe mode first. An address that sends 3 probes in 10 minutes or asks for 20 missing pages in a minute is banned for an hour, and for a day on a repeat. Administrators (for a day after they last used wp-admin), verified search bots, Cloudflare and declared proxies and a never-ban list are never banned.
* **Bans tab** with every ban, its evidence and an Unban button, the bans that would have happened in observe mode, and search-bot claims waiting for verification.
* **A dry run over your own logs.** `wp bot-storm-radar replay --gate` shows what would have been refused in your access logs before you switch bans on.

**Also**

* Reads web-server access logs (nginx or Apache combined format) as separate sources from WP-CLI, for traffic that never reaches WordPress.
* WooCommerce request classes (cart, checkout, wc-ajax) when WooCommerce is active.
* Counters live in the persistent object cache or in APCu, with a transient fallback. One of the first two is strongly recommended.
* **Page cache check.** On **Check now**, and once a day if you switch it on, it requests a few of your own public pages and says in plain words whether a cache really answers them, which pages it does not store, and which cookies take a visitor out of the cache. It changes no cache or CDN setting and needs no credentials.

== External services ==

The plugin ships with two public address lists and uses them as they are. It makes no HTTP request to an outside service unless you ask it to. Usage reports, described at the end of this section, are one such case and are off by default. For the lists, switch on **Address lists** on the Settings tab to download both lists once a day from WordPress cron, or click **Download address lists now**. A download sends nothing about your visitors. Like any HTTP request, it shows the service your server's IP address and a user agent.

* **Cloudflare address ranges**, from `https://www.cloudflare.com/ips-v4` and `https://www.cloudflare.com/ips-v6`. The plugin needs them to tell a request that really came through Cloudflare from one that only claims to. The request carries the WordPress default user agent, which names your site's address. The bundled copy is used until the first download and whenever a download fails. The service is provided by Cloudflare, see its [terms](https://www.cloudflare.com/website-terms/) and [privacy policy](https://www.cloudflare.com/privacypolicy/).
* **DuckDuckBot address list**, from `https://duckduckgo.com/duckduckbot.json`. The plugin needs it to verify visitors that claim to be DuckDuckBot. The request carries the user agent `BotStormRadar/` followed by the plugin version. The bundled copy is used until the first download and whenever a download fails. The service is provided by DuckDuckGo, see its [terms](https://duckduckgo.com/terms) and [privacy policy](https://duckduckgo.com/privacy).

The DNS check of search bots is off by default as well. Switch on **Search bot check** on the Settings tab to verify visitors that claim to be Googlebot, Bingbot, Applebot or Yandex: the plugin then asks your server's own DNS resolver for the host name of such an address, and looks that host name up to confirm it points back to the same address. Whether your resolver answers from its cache or asks other DNS servers, which then see the address, depends on your server's configuration. With the check off, no lookup is made and those visitors are never banned. The same lookups run once when you ask for them on the command line with `wp bot-storm-radar replay --gate --verify-bots`.

The page cache check talks only to your own site. When you click **Check now** on the Radar tab, and once a day if you switch on **Page cache check** on the Settings tab (off by default), it requests your home page, shop, one product, one category and one post the way WordPress's own loopback requests do, sends back any cookies those pages set, and keeps the result in your database with cookie names only, never their values.

**Usage reports** are off unless you switch them on. The plugin asks on its own page until you answer, and the switch is **Usage reports** on the Settings tab. If you say yes, it sends at most one report a day from WordPress cron (two tries under one install ID are at least 20 hours apart, whether or not the first arrived; a new yes starts a new ID), and one more each time you click **Send a report now** or run `wp bot-storm-radar telemetry send`, to `https://prowoos.com/wp-json/prowoos-telemetry/v1/report`, a service run by ProWoos, the plugin's author, so that storms can be compared across sites and the default thresholds tuned from real ones. Before a yes nothing is sent, and the counts and storm summaries in a report cover only the time after your yes. A report holds only:

* a random install ID made when you say yes, never your site address or name, and the plugin's name;
* versions (this plugin, WordPress, PHP), which build of the plugin runs, and environment facts: where the counters live, whether an object cache, a page cache, WooCommerce, multisite or a declared proxy is present, whether an undeclared proxy is suspected, how many log sources there are, and the last page cache verdict;
* the detection settings (thresholds, timing, the limits and length of address bans, ban mode, probe refusal, whether the address list downloads, the search bot check and the daily page cache check are on) and the learned baseline as it stands, which was learned from earlier traffic;
* counts since the last report that arrived, a day at most and never from before your yes: minutes recorded, requests, warning and storm minutes, 5xx and slow responses, requests refused by the web server and by the gate, bans and would-be bans (each counted up to 200), how many hours the counts cover and how many storm summaries follow; also the bans lifted by hand since then, which is not cut to a day;
* for each storm that started and finished after your yes: whether it was seen on the site or in a log, when it started, to the minute, how long it lasted in storm and until calm, how long it took to peak, its peak minute in numbers (score; how many distinct addresses, networks and user-agent strings, as counts; how many addresses loaded pages and how many ran the beacon; requests; the ratios; volume against the baseline and the volume gate; each signal's share; the request class the concentration signal points at (the busiest among search, login, REST, cart, checkout, missing pages and the like, never ordinary pages or assets)), totals over the storm, requests per request class (a class added by your own code counts as "other"), search-bot claims by outcome, and how it ended (highest rung, ban mode, whether error pressure alone triggered it, re-triggers, how many minute rows the summary is built from and whether it was cut short).

It never holds visitor addresses, user-agent strings, URLs or paths, your site address, emails, or the names of cookies, sources and log files. The request carries the user agent `BotStormRadar/` followed by the plugin version, not the WordPress default, which would name your site. Like any HTTP request, it shows the service your server's IP address; the service keeps it for one hour in hashed form for a rate limit and does not store it with the report, and its web server records the request in its access log, as it does any other. While the reports are on, the Settings tab shows the report as it would be sent, and `wp bot-storm-radar telemetry show` prints it; `wp bot-storm-radar telemetry status`, `on`, `off`, `send` and `delete` do from the command line what the Settings tab does. Switching the reports off stops them and deletes the install ID on your site, after which the plugin can no longer ask for a deletion, so the reports already sent stay until the service deletes them by itself. **Delete my data**, available while the reports are on, switches them off and also has the service delete everything it stored for that ID; if the service does not confirm, the plugin repeats the request once a day for each install ID still waiting, 30 times at most, and each request carries only that old install ID, the plugin's name and the word that asks for the deletion, under the same user agent. Deactivating the plugin stops that too, and uninstalling makes no request. The service deletes an install's reports 365 days after its last report. See the ProWoos [terms](https://prowoos.com/en/terms-and-conditions/) and [privacy policy](https://prowoos.com/en/privacy-policy/).

== Installation ==

1. Upload the `bot-storm-radar` folder to `/wp-content/plugins/`, or install the plugin from the Plugins screen.
2. Activate it.
3. Open **Bot Storm Radar** in wp-admin. Leave it running for a week so the baseline can learn, then review the thresholds on the Settings tab.
4. Before you switch address bans to enforce, look at the Bans tab after a few days, or replay your access logs with `wp bot-storm-radar replay --gate`.

== Frequently Asked Questions ==

= Does it block a bot swarm? =

It detects the swarm and tells you which kinds of request it makes. Blocking it happens in front of WordPress, and the right place depends on what the swarm asks for.

* **Pages a cache can store** (home page, posts, products, categories). Make sure a page cache or CDN really answers them, so a swarm never reaches WordPress. Run **Check now** on the Radar tab. It says which pages are not stored and which cookies take a visitor out of the cache.
* **Pages a cache cannot store** (search, add to cart, filtered listings, the login page). Limit the request rate for those paths at your CDN or web server, or let your CDN challenge visitors there while the storm lasts.

Banning addresses does not help against a swarm, because each address makes only one or two requests. That is why the plugin's own bans are aimed at single addresses that keep probing. Scanner probes are refused for every visitor.

= What is observe mode? =

Address bans start in observe mode. An address that would have been banned is listed on the Bans tab with the requests that caused it, and nobody is refused. When the list looks right, switch to enforce on the Settings tab.

= Can it lock me or a search engine out? =

Administrators, for a day after they last used wp-admin, verified search bots, Cloudflare and declared proxies, and the addresses on your never-ban list are never banned. Put your own address on the never-ban list if you may stay away from wp-admin longer. An address that claims to be a search bot is verified before anything happens to it; while the Search bot check is off, an address claiming to be Googlebot, Bingbot, Applebot or Yandex is never banned.

= How do I switch the refusals off without wp-admin? =

Rename or delete the `bot-storm-radar` folder in `wp-content/plugins/` by SFTP or in your host's file manager. WordPress then stops loading the plugin, and nothing is refused.

= Does it work behind Cloudflare or another proxy? =

Yes. Cloudflare is recognized by its published address ranges. Another proxy has to be declared on the Settings tab, and the plugin tells you when it sees one that is not declared.

= Does it need an object cache? =

No, but a persistent object cache (Redis, Memcached) or APCu is strongly recommended. Without one the counters fall back to transients in the database, and the Radar screen warns about it. The fallback holds 2,000 entries a minute; a busier minute is shown as incomplete and is not used for the baseline or the state, and once the fallback is full a count of missing pages or probes reached in it bans no address. A swarm that fills the fallback in every minute therefore raises no warning or storm alert on such a site. After five such minutes in a row the storm alert recipients get one mail that says the radar cannot judge the traffic, at most one an hour.

= Why does the Radar tab say it could not tell whether my pages are cached? =

The pages answered without a cache header the plugin knows, or did not answer at all. A cache may still be there: some do not announce themselves, and a request from your own server may not pass through your CDN. It is not a fault, and the plugin never reports "not cached" on that evidence. Add your own cache's header with the `botstormradar_cache_check_readers` filter.

= Does it write files? =

No. Settings, bans, minute history and the refusal rules are stored in the database.

= Why would I switch on usage reports? =

A swarm rarely visits one site. Each site sees only its own slice of it, a few hundred or a few thousand addresses that make one request each, and from one site alone it is hard to tell a swarm from a busy hour. Reports from many sites show storms arriving in the same minutes with the same shape: how fast each rose, how many addresses and networks its peak minute had, which kinds of request it made, how long it lasted and how it ended. ProWoos uses that to choose the weights of the storm score and the default thresholds of later versions from real storms. The thresholds stored on your site stay as they are; new defaults apply to new installs.

A later version can only be checked against storms that were reported. A site that sends reports makes sure that the kind of storm it receives, on its kind of site and hosting, is among them.

What a report cannot do is name an attacker. It holds numbers about a storm and never an address, a network or a user agent, so nothing in it identifies or blocks a visitor. It does not hold your site's address or name either; the request that carries it shows the service your server's IP address, as any request does. The reports are off unless you switch them on; External services lists everything one holds.

= Does it track visitors? =

No. It sets no cookies, and no visitor's address, user agent or URL is sent to the plugin's author or any other service. The usage reports, which are off unless you switch them on, hold aggregate figures, settings and versions, never a visitor's address or user agent (see External services). The only lookups that involve a visitor's address are the DNS checks of visitors that claim to be search bots, which run only if you switch them on (see External services). To tell real browsers from bots, every front-end page asks your own site for a 1-pixel image and runs one line of JavaScript that requests it once more; both requests only add to the counts of the current minute.

Visitor addresses are kept only as long as the detection needs them: per-minute counters expire after 25 minutes, and the minute history of the last 25 hours keeps totals plus the busiest addresses of each minute (at most 20, each with 10 or more requests in that minute). An address that tripped a ban is stored with the requests that caused it (paths and user agent) until 30 days after its ban ended, the list of would-be bans keeps the latest 200 addresses, an address claiming to be a search bot waits at most a day for its check, and the addresses banned in the last hour are kept for the digest mail until the next ban replaces them. Administrator addresses are remembered for a day so they are never banned, search-bot checks for a day, and a suspected proxy address until you trust or dismiss it. Uninstalling the plugin deletes all of it.

== Screenshots ==

1. The Radar tab during a storm, with the current state, the score of the last minute, the learned baseline and the last 24 hours.
2. The storm timeline. Every transition is listed with the numbers that caused it, in words.
3. Request classes, the busiest networks and user agents, and search-bot claims with their verification.
4. The Bans tab, with each ban's evidence and an Unban button, the bans that would have happened in observe mode, and claims waiting for a search-bot check.
5. The settings for address bans and probe refusal.
6. The dashboard widget.

== Changelog ==

= 0.9.0 =
* New optional setting under Alerts, off by default, to limit warning and storm emails to heavy traffic or performance problems. An email then waits until a minute of the episode is still suspicious and shows the error-pressure storm trigger, a 5xx response or 60 distinct addresses, and the all-clear follows only when such an email went out. The timeline shows each held email and what became of it. While the setting is off, emails are unchanged and the timeline shows what the filter would have done. Log sources are not filtered.
* Stronger safeguards against unintended automatic bans, especially behind shared networks and proxies.

= 0.8.2 =
* Sites without an object cache or APCu: a minute with more visitors than the database fallback can hold is no longer misread. Requests from addresses that did not fit used to count as new one-request visitors, which could raise a warning on a busy minute. Such a minute is now marked incomplete on the Radar, is left out of the baseline, changes no state and raises no warning or storm alert, and from the moment the fallback is full a count of missing pages or probes reached in that minute bans no address. While the latest minutes are incomplete, the state card says from which minute the state was last judged.
* When five minutes in a row are incomplete, there is an entry in the timeline and one mail that the radar cannot judge the traffic. At most one such mail an hour, to the same recipients as the storm alerts and only while storm alerts are on. If WP cron runs late and the interruption is over by then, there is only the entry.
* Alert mails: the share of requests on the busiest sensitive endpoint class is the real figure. It always read 0%.
* Usage reports: a storm summary carries the requests of every request class, where it used to keep the 12 busiest of the 17.
* The sentences printed by the WP-CLI commands ingest, replay and source can be translated, and so can the tooltips of the Radar chart. State names and status words inside the WP-CLI sentences stay in English.
* The WordPress coding standards layout in most files, with no change in behavior.

= 0.8.1 =
* Usage reports: a report covers only the time after your yes. The first report no longer counts the day before it, and a storm that began before it is not reported.
* Usage reports: if the service does not confirm Delete my data, the request is repeated once a day, 30 times at most.
* Usage reports: the counts start with the first whole minute after your yes. The learned baseline is reported as it stands.
* Usage reports: Delete my data switches the reports off before it asks, and says so when there is no install ID to ask for. A request class added by your own code is reported as "other". Two daily runs at the same moment send one report, and a report you send by hand no longer replaces that day's.
* External services lists every item a report holds.

= 0.8.0 =
* Usage reports, opt-in and off by default. If you say yes, the plugin sends one report a day to prowoos.com with versions, settings and a summary of each finished storm in figures. It never sends visitor addresses, user-agent strings, URLs, the site address or emails. The switch is Usage reports on the Settings tab, which also shows the report and has Delete my data. See External services.
* New action `botstormradar_storm_ended`, fired when a storm is back to calm.

= 0.7.5 =
* The minute tick and page cache check keep running if the lock table cannot be created during an update. The plugin retries installation and honors existing fallback locks when the table becomes available.
* The page cache check verifies HTTPS certificates by default and respects each cookie’s Secure flag, domain and path during replay.

= 0.7.4 =
* Maintenance release: corrected readme text about the page cache check, no change in behavior.

= 0.7.3 =
* The daily page cache check is a setting, Page cache check on the Settings tab, off by default. Check now on the Radar tab works either way.
* The page cache check requests your pages the way WordPress's own loopback requests do, and makes no DNS lookup.
* The lock that keeps two minute ticks from running at once, on sites without an object cache, is kept in a table of the plugin's own instead of the options table.

= 0.7.2 =
* The minute tick's scheduled event comes back on the next admin, cron or WP-CLI request if it ever goes missing. Before, page loads kept the radar running but nothing scheduled the event again until the next update.

= 0.7.1 =
* Sites without an object cache or APCu: the minute tick can no longer run twice at once, which could repeat a state change and its alert.
* Probe window: 1 to 20 minutes. A longer saved window counted only the last 25 minutes and is now used as 20.
* Page cache check: a cookie is sent back only to the pages a browser would send it to, and the check stays within its time budget.

= 0.7.0 =
* Page cache check: a card on the Radar tab says whether a cache really answers your pages, from a daily sample of your own site or on Check now. It names pages a cache does not store and the cookies that take a visitor out of the cache, says "could not tell" when it has no evidence, and can be stopped per site.

= 0.6.0 =
* Maintenance release, no change in behavior.

= 0.5.0 =
* The DNS check of visitors that claim to be Googlebot, Bingbot, Applebot or Yandex runs only when you switch on Search bot check on the Settings tab. Off by default; with it off, those visitors are never banned.
* The admin-ajax, login, XML-RPC, comment and cron paths are taken from WordPress, so a moved admin or login page is recognized.

= 0.4.0 =
* Probes and banned addresses are refused inside the plugin, before a page is built. The plugin writes no files.
* The Cloudflare and DuckDuckBot address lists are downloaded only when you switch on Address lists on the Settings tab. Off by default.
* Every request value the plugin reads is sanitized where it is read.
* The beacon script and the admin styles are enqueued.

The full history is in [CHANGELOG.md](https://github.com/ProWoos-Devs/bot-storm-radar/blob/main/CHANGELOG.md).

== Upgrade Notice ==

= 0.9.0 =
Stronger safeguards against unintended automatic bans, and an optional filter for warning and storm emails.

= 0.8.2 =
Sites without an object cache or APCu no longer get a false warning from a very busy minute.

= 0.8.1 =
Usage reports stay opt-in; a report now covers only the time after your yes.

= 0.8.0 =
Adds opt-in usage reports. Nothing is sent unless you say yes on the plugin's page or on the Settings tab.

= 0.7.5 =
Updates from 0.7.3 and 0.7.4 can recover a missing lock table without reactivation.

= 0.5.0 =
The DNS check of search bots is now off unless you switch on Search bot check on the Settings tab.

= 0.4.0 =
The address lists are no longer downloaded unless you switch on Address lists on the Settings tab.
