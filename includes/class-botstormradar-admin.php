<?php
/**
 * Admin: the Bot Storm Radar screen (Radar and Settings tabs), the
 * dashboard widget, notices, and the small nonce'd actions.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BotStormRadar_Admin {

	const PAGE         = 'bot-storm-radar';
	const ACTION_NONCE = 'botstormradar_admin_action';
	const CAP          = 'manage_options';

	public static function init() {
		add_action( 'admin_menu', [ __CLASS__, 'add_menu_page' ] );
		add_action( 'admin_init', [ __CLASS__, 'register_settings' ] );
		add_action( 'admin_init', [ __CLASS__, 'handle_admin_actions' ] );
		add_action( 'admin_notices', [ __CLASS__, 'admin_notices' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
		add_action( 'wp_dashboard_setup', [ __CLASS__, 'add_dashboard_widget' ] );
		add_filter( 'plugin_action_links_' . BOTSTORMRADAR_PLUGIN_BASENAME, [ __CLASS__, 'add_action_links' ] );
	}

	public static function add_menu_page() {
		add_menu_page(
			__( 'Bot Storm Radar', 'bot-storm-radar' ),
			__( 'Bot Storm Radar', 'bot-storm-radar' ),
			self::CAP,
			self::PAGE,
			[ __CLASS__, 'render_page' ],
			'dashicons-visibility',
			57
		);
	}

	public static function add_action_links( $links ) {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ), esc_html__( 'Radar', 'bot-storm-radar' ) ) );
		return $links;
	}

	public static function enqueue_assets( $hook ) {
		if ( 'toplevel_page_' . self::PAGE !== $hook && 'index.php' !== $hook ) {
			return;
		}
		wp_register_style( 'botstormradar-admin', false, [], BOTSTORMRADAR_VERSION );
		wp_enqueue_style( 'botstormradar-admin' );
		wp_add_inline_style( 'botstormradar-admin', self::css() );
		// github-build-only:start.
		wp_add_inline_style( 'botstormradar-admin', '.bsr-report-text{white-space:pre-wrap;word-break:break-word;max-width:420px;font-size:12px;margin:4px 0}.bsr-provider-link{margin-top:4px}.bsr-provider-panel{background:#fff;border:1px solid #c3c4c7;border-left:4px solid #2271b1;padding:4px 16px 8px;margin:12px 0;max-width:900px}' );
		// github-build-only:end
		// Links that ask before they act carry their question in data-botstormradar-confirm.
		wp_register_script( 'botstormradar-admin', false, [], BOTSTORMRADAR_VERSION, true );
		wp_enqueue_script( 'botstormradar-admin' );
		wp_add_inline_script( 'botstormradar-admin', 'document.addEventListener("click",function(e){var a=e.target.closest&&e.target.closest("[data-botstormradar-confirm]");if(a&&!window.confirm(a.getAttribute("data-botstormradar-confirm"))){e.preventDefault();}});' );
	}

	// ── Tabs ────────────────────────────────────────────────────────

	private static function current_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'radar';
		return in_array( $tab, [ 'radar', 'bans', 'settings' ], true ) ? $tab : 'radar';
	}

	/**
	 * The source the Radar tab and the per-source actions refer to: a defined
	 * log source named in the query, otherwise the site.
	 *
	 * @return string
	 */
	private static function current_source() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$source = isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : BotStormRadar_Sources::SITE;
		return BotStormRadar_Sources::exists( $source ) ? $source : BotStormRadar_Sources::SITE;
	}

	private static function tabs() {
		return [
			'radar'    => __( 'Radar', 'bot-storm-radar' ),
			'bans'     => __( 'Bans', 'bot-storm-radar' ),
			'settings' => __( 'Settings', 'bot-storm-radar' ),
		];
	}

	// ── Settings ────────────────────────────────────────────────────

	public static function register_settings() {
		register_setting( 'botstormradar_group', Bot_Storm_Radar::OPTION_KEY, [ __CLASS__, 'sanitize' ] );

		$b = BotStormRadar_Baseline::effective();
		$baseline_note = self::baseline_sentence( $b );

		add_settings_section( 'botstormradar_thresholds', __( 'Storm thresholds', 'bot-storm-radar' ), function () use ( $baseline_note ) {
			echo '<p>' . esc_html__( 'The storm score runs from 0 to 100. It only rises when the number of distinct addresses in a minute exceeds the baseline by the spike factor, so a quiet minute never scores.', 'bot-storm-radar' ) . '</p>';
			echo '<p class="bsr-baseline">' . esc_html( $baseline_note ) . '</p>';
			if ( self::page_cache_counts_slow() ) {
				echo '<p class="bsr-danger">' . esc_html__( 'A page cache is installed (WP_CACHE is on). PHP then sees mostly cache misses, so slow requests measure the cache and not the site. Set "Slow request" to 0 so that error pressure counts 5xx responses only.', 'bot-storm-radar' ) . '</p>';
			}
		}, self::PAGE );
		self::number_field( 'warning_threshold', __( 'Warning threshold', 'bot-storm-radar' ), 'botstormradar_thresholds', 0, 100, 1, __( 'Score at or above which the state moves from calm to warning.', 'bot-storm-radar' ) );
		self::number_field( 'storm_threshold', __( 'Storm threshold', 'bot-storm-radar' ), 'botstormradar_thresholds', 0, 100, 1, __( 'Score at or above which warning becomes storm.', 'bot-storm-radar' ) );
		self::number_field( 'error_pressure_storm', __( 'Error pressure alone', 'bot-storm-radar' ), 'botstormradar_thresholds', 0, 1, 0.01, __( 'Share of 5xx and slow responses (0 to 1) that turns a warning into a storm on its own, whatever the score.', 'bot-storm-radar' ) );
		/* translators: %s: learned baseline of distinct addresses per minute, or a dash */
		self::number_field( 'min_distinct_ips', __( 'Minimum distinct addresses', 'bot-storm-radar' ), 'botstormradar_thresholds', 1, 100000, 1, sprintf( __( 'Below this many distinct addresses in a minute the score is always 0. Also the reference volume until a baseline is learned. Baseline: %s', 'bot-storm-radar' ), self::fmt_or_dash( $b['ips_median'] ?? null, 0 ) ) );
		self::number_field( 'spike_factor', __( 'Spike factor', 'bot-storm-radar' ), 'botstormradar_thresholds', 1.5, 100, 0.5, __( 'The score reaches full weight when the minute has this many times the baseline addresses.', 'bot-storm-radar' ) );
		add_settings_field( 'endpoint_pressure', __( 'Sustained endpoint pressure', 'bot-storm-radar' ), function () {
			printf(
				'<label><input type="checkbox" name="%1$s[endpoint_pressure]" value="1" %2$s /> %3$s</label><p class="description">%4$s</p>',
				esc_attr( Bot_Storm_Radar::OPTION_KEY ),
				checked( 1, (int) BotStormRadar_Helpers::opt( 'endpoint_pressure', 0 ), false ),
				esc_html__( 'Detect slow distributed requests to sensitive endpoint classes', 'bot-storm-radar' ),
				esc_html__( 'A separate ten-minute warning signal compares each sensitive request class with its normal rate and requires evidence of many different networks. It does not change the storm score, start or prolong a storm, or block requests. It starts working once the baseline holds a day of data. Off by default. Applies to the site and log sources.', 'bot-storm-radar' )
			);
		}, self::PAGE, 'botstormradar_thresholds' );
		self::number_field( 'slow_request_ms', __( 'Slow request (ms)', 'bot-storm-radar' ), 'botstormradar_thresholds', 0, 60000, 100, __( 'PHP requests taking at least this long count toward error pressure. 0 disables. Behind a page cache PHP sees mostly cache misses, so slow requests then measure the cache, not the site; use 0 there.', 'bot-storm-radar' ) );
		self::number_field( 'error_burst_5xx', __( '5xx burst (log sources)', 'bot-storm-radar' ), 'botstormradar_thresholds', 0, 100000, 1, __( 'A log source minute with at least this many 5xx responses sends one alert per episode, whatever the ratio and the score. The storm state is not changed. 0 disables. Applies to log sources only.', 'bot-storm-radar' ) );

		add_settings_section( 'botstormradar_timing', __( 'Timing', 'bot-storm-radar' ), function () {
			echo '<p>' . esc_html__( 'Consecutive finished minutes. One minute is sixty seconds of observation.', 'bot-storm-radar' ) . '</p>';
		}, self::PAGE );
		self::number_field( 'warning_minutes', __( 'Minutes above warning before warning', 'bot-storm-radar' ), 'botstormradar_timing', 1, 60, 1 );
		self::number_field( 'storm_minutes', __( 'Minutes above storm before storm', 'bot-storm-radar' ), 'botstormradar_timing', 1, 60, 1 );
		self::number_field( 'warning_clear_minutes', __( 'Minutes below warning to clear a warning', 'bot-storm-radar' ), 'botstormradar_timing', 1, 240, 1 );
		self::number_field( 'storm_hold_minutes', __( 'Storm hold (minutes below warning before cooling)', 'bot-storm-radar' ), 'botstormradar_timing', 1, 720, 1 );
		self::number_field( 'cooling_hold_minutes', __( 'Cooling hold (minutes before calm)', 'bot-storm-radar' ), 'botstormradar_timing', 1, 720, 1 );
		self::number_field( 'error_burst_clear_minutes', __( 'Minutes below the 5xx burst threshold before the episode ends', 'bot-storm-radar' ), 'botstormradar_timing', 1, 720, 1 );

		add_settings_section( 'botstormradar_alerts', __( 'Alerts', 'bot-storm-radar' ), '__return_null', self::PAGE );
		add_settings_field( 'email_recipients', __( 'Alert email recipients', 'bot-storm-radar' ), function () {
			printf( '<input type="text" class="regular-text" name="%1$s[email_recipients]" value="%2$s" /><p class="description">%3$s</p>', esc_attr( Bot_Storm_Radar::OPTION_KEY ), esc_attr( BotStormRadar_Helpers::opt( 'email_recipients', '' ) ), esc_html__( 'Comma-separated. Leave empty to disable email alerts.', 'bot-storm-radar' ) );
		}, self::PAGE, 'botstormradar_alerts' );
		add_settings_field( 'alerts_on', __( 'Send an email on', 'bot-storm-radar' ), function () {
			foreach ( [ 'alert_on_warning' => __( 'warning', 'bot-storm-radar' ), 'alert_on_storm' => __( 'storm', 'bot-storm-radar' ), 'alert_on_calm' => __( 'all-clear after a storm', 'bot-storm-radar' ) ] as $k => $label ) {
				printf( '<label><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s /> %4$s</label><br />', esc_attr( Bot_Storm_Radar::OPTION_KEY ), esc_attr( $k ), checked( 1, (int) BotStormRadar_Helpers::opt( $k, 1 ), false ), esc_html( $label ) );
			}
		}, self::PAGE, 'botstormradar_alerts' );
		add_settings_field( 'alert_filter', __( 'Mail filter', 'bot-storm-radar' ), function () {
			printf( '<label><input type="checkbox" name="%1$s[alert_filter]" value="1" %2$s /> %3$s</label>', esc_attr( Bot_Storm_Radar::OPTION_KEY ), checked( 1, (int) BotStormRadar_Helpers::opt( 'alert_filter', 0 ), false ), esc_html__( 'Limit warning and storm emails to heavy traffic or performance problems', 'bot-storm-radar' ) );
			/* translators: %d: number of distinct addresses in one minute */
			echo '<p class="description">' . esc_html( sprintf( __( 'A warning or storm email waits until a minute of the episode is still suspicious and meets at least one of these: the error-pressure storm trigger, a 5xx response, or %d distinct addresses. The all-clear follows only when such an email went out. Detection and states do not change. While this is off, the timeline shows what the filter would have done. Log sources are not filtered.', 'bot-storm-radar' ), BotStormRadar_Mail_Filter::NOTABLE_IPS ) ) . '</p>';
		}, self::PAGE, 'botstormradar_alerts' );

		add_settings_section( 'botstormradar_proxies', __( 'Client addresses', 'bot-storm-radar' ), function () {
			$cf_count   = count( BotStormRadar_Client_IP::cloudflare_ranges() );
			$cf_fetched = BotStormRadar_Client_IP::cloudflare_ranges_fetched_at();
			echo '<p>' . esc_html__( 'A forwarding header is believed only when the request arrived through a known proxy: Cloudflare, a local proxy (private peer address), or one declared here. Anything else is the client itself.', 'bot-storm-radar' ) . '</p>';
			/* translators: 1: number of Cloudflare address ranges, 2: "fetched <date>", "bundled copy" or "bundled copy, first download pending". In "fetched %s", %s: date */
			echo '<p class="description">' . esc_html( sprintf( __( 'Cloudflare ranges: %1$d entries, %2$s.', 'bot-storm-radar' ), $cf_count, $cf_fetched > 0 ? sprintf( __( 'fetched %s', 'bot-storm-radar' ), wp_date( get_option( 'date_format' ), $cf_fetched ) ) : ( BotStormRadar_Helpers::opt( 'list_updates', 0 ) ? __( 'bundled copy, first download pending', 'bot-storm-radar' ) : __( 'bundled copy', 'bot-storm-radar' ) ) ) ) . '</p>';
		}, self::PAGE );
		add_settings_field( 'trusted_proxies', __( 'Trusted proxy addresses', 'bot-storm-radar' ), function () {
			printf( '<textarea class="large-text code" rows="4" name="%1$s[trusted_proxies]">%2$s</textarea><p class="description">%3$s</p>', esc_attr( Bot_Storm_Radar::OPTION_KEY ), esc_textarea( BotStormRadar_Helpers::opt( 'trusted_proxies', '' ) ), esc_html__( 'One per line, IPv4 or IPv6, address or CIDR. Only for a proxy with a public address (external load balancer, a CDN other than Cloudflare).', 'bot-storm-radar' ) );
		}, self::PAGE, 'botstormradar_proxies' );
		add_settings_field( 'allowlist', __( 'Never ban', 'bot-storm-radar' ), function () {
			printf( '<textarea class="large-text code" rows="4" name="%1$s[allowlist]">%2$s</textarea><p class="description">%3$s</p>', esc_attr( Bot_Storm_Radar::OPTION_KEY ), esc_textarea( BotStormRadar_Helpers::opt( 'allowlist', '' ) ), esc_html__( 'One per line, IPv4 or IPv6, address or CIDR. These addresses are never banned or refused. Administrators are protected automatically for 24 hours after they last used wp-admin, and so are verified search bots, Cloudflare and the proxies above.', 'bot-storm-radar' ) );
		}, self::PAGE, 'botstormradar_proxies' );
		add_settings_field( 'list_updates', __( 'Address lists', 'bot-storm-radar' ), function () {
			printf(
				'<label><input type="checkbox" name="%1$s[list_updates]" value="1" %2$s /> %3$s</label><p class="description">%4$s</p>',
				esc_attr( Bot_Storm_Radar::OPTION_KEY ),
				checked( 1, (int) BotStormRadar_Helpers::opt( 'list_updates', 0 ), false ),
				esc_html__( 'Download the Cloudflare address ranges and the DuckDuckBot address list once a day', 'bot-storm-radar' ),
				esc_html__( 'Off by default. Off, the plugin uses the lists it ships with, updated with each release. On, it downloads them from Cloudflare and DuckDuckGo once a day, so a range added between releases is known within a day. Nothing about your visitors is sent.', 'bot-storm-radar' )
			);
		}, self::PAGE, 'botstormradar_proxies' );
		add_settings_field( 'bot_dns', __( 'Search bot check', 'bot-storm-radar' ), function () {
			printf(
				'<label><input type="checkbox" name="%1$s[bot_dns]" value="1" %2$s /> %3$s</label><p class="description">%4$s</p>',
				esc_attr( Bot_Storm_Radar::OPTION_KEY ),
				checked( 1, (int) BotStormRadar_Helpers::opt( 'bot_dns', 0 ), false ),
				esc_html__( 'Verify visitors that claim to be Googlebot, Bingbot, Applebot or Yandex by DNS', 'bot-storm-radar' ),
				esc_html__( 'Off by default. On, the plugin asks your server\'s DNS resolver for the host name of such an address and confirms that the name points back to it; depending on your server, the resolver may ask other DNS servers, which then see the address. Off, no lookup is made: these visitors are counted as unchecked and are never banned, so a scanner that pretends to be a search engine is not banned either. DuckDuckBot is checked against its address list either way.', 'bot-storm-radar' )
			);
		}, self::PAGE, 'botstormradar_proxies' );
		add_settings_field( 'cache_check_daily', __( 'Page cache check', 'bot-storm-radar' ), function () {
			printf(
				'<label><input type="checkbox" name="%1$s[cache_check_daily]" value="1" %2$s /> %3$s</label><p class="description">%4$s</p>',
				esc_attr( Bot_Storm_Radar::OPTION_KEY ),
				checked( 1, (int) BotStormRadar_Helpers::opt( 'cache_check_daily', 0 ), false ),
				esc_html__( 'Check once a day whether a cache answers this site\'s pages', 'bot-storm-radar' ),
				esc_html__( 'The check requests a few public pages of this site, and only of this site, and keeps the result with cookie names only. Check now on the Radar tab runs it whenever you click it, with this switch on or off. The daily run waits while the radar reports anything but calm.', 'bot-storm-radar' )
			);
		}, self::PAGE, 'botstormradar_proxies' );
		add_settings_section( 'botstormradar_bans', __( 'Address bans', 'bot-storm-radar' ), function () {
			echo '<p>' . esc_html__( 'One address that keeps asking for scanner files, or for many pages that do not exist, trips and is banned for a while: it is answered 403 before a page is built. Swarms of many addresses are a different thing and are only reported (Radar tab). Administrators, verified search bots, the never-ban list and the proxies are never banned. An address that claims to be a search bot is verified first.', 'bot-storm-radar' ) . '</p>';
			echo '<p class="description">' . esc_html__( 'Start with "observe only": trips are listed on the Bans tab as bans that would have happened, and nobody is refused. Switch to "enforce" once the list looks right for this site. Probe refusal works in both modes.', 'bot-storm-radar' ) . '</p>';
		}, self::PAGE );
		add_settings_field( 'ban_mode', __( 'Mode', 'bot-storm-radar' ), function () {
			$v = BotStormRadar_Helpers::opt( 'ban_mode', 'observe' );
			foreach ( [ 'observe' => __( 'Observe only: list would-be bans, refuse nobody', 'bot-storm-radar' ), 'enforce' => __( 'Enforce: ban addresses that trip', 'bot-storm-radar' ) ] as $k => $label ) {
				printf( '<label><input type="radio" name="%1$s[ban_mode]" value="%2$s" %3$s /> %4$s</label><br />', esc_attr( Bot_Storm_Radar::OPTION_KEY ), esc_attr( $k ), checked( $k, $v, false ), esc_html( $label ) );
			}
		}, self::PAGE, 'botstormradar_bans' );
		self::number_field( 'trip_probe_count', __( 'Probe trip', 'bot-storm-radar' ), 'botstormradar_bans', 0, 1000, 1, __( 'Probes from one address within the window below that trip it. 0 turns probe trips off.', 'bot-storm-radar' ) );
		self::number_field( 'trip_probe_window_minutes', __( 'Probe window (minutes)', 'bot-storm-radar' ), 'botstormradar_bans', 1, BotStormRadar_Trips::MAX_PROBE_WINDOW_MINUTES, 1, '' );
		self::number_field( 'trip_404_count', __( 'Missing-page trip', 'bot-storm-radar' ), 'botstormradar_bans', 0, 10000, 1, __( 'Pages not found for one address within one minute that trip it. Missing images and other files never count. 0 turns this off.', 'bot-storm-radar' ) );
		self::number_field( 'trip_ban_minutes', __( 'Ban length (minutes)', 'bot-storm-radar' ), 'botstormradar_bans', 1, 10080, 1, '' );
		self::number_field( 'trip_ban_repeat_hours', __( 'Ban length on a repeat (hours)', 'bot-storm-radar' ), 'botstormradar_bans', 1, 720, 1, __( 'For an address that trips again within a day of its last ban.', 'bot-storm-radar' ) );
		add_settings_section( 'botstormradar_probes', __( 'Probes', 'bot-storm-radar' ), function () {
			echo '<p>' . esc_html__( 'Scanners ask every site for files that only exist by mistake: .env and .git files, backups, database dumps, other applications\' admin pages. On many servers each of those requests builds a whole WordPress page just to say "not found". Bot Storm Radar answers them with 403 before a page is built, for every visitor, whether address bans are enforced or not. Files the web server serves itself (an existing .zip, for example) never reach it.', 'bot-storm-radar' ) . '</p>';
			echo '<p class="description">' . esc_html__( 'Always refused: any path with a part that starts with a dot (except /.well-known/); copies of PHP files such as config.php.txt or wp-config.php.bak; configuration and log files (.yml .yaml .toml .ini .log .lock .cfg .conf, package.json, composer.json, web.config and similar); .zip .tar .tgz .gz .bz2 .tbz2 .xz .zst .rar .7z .sql .bak .old .orig .save .swp outside the uploads folder (compressed sitemaps excepted); .php files that do not exist; and these paths of other applications:', 'bot-storm-radar' ) . '</p>';
			echo '<p class="description"><code>' . esc_html( implode( '  ', BotStormRadar_Helpers::bundled_list( 'scanner-paths.txt' ) ) ) . '</code></p>';
		}, self::PAGE );
		add_settings_field( 'probe_refusal', __( 'Probe refusal', 'bot-storm-radar' ), function () {
			printf( '<label><input type="checkbox" name="%1$s[probe_refusal]" value="1" %2$s /> %3$s</label>', esc_attr( Bot_Storm_Radar::OPTION_KEY ), checked( 1, (int) BotStormRadar_Helpers::opt( 'probe_refusal', 1 ), false ), esc_html__( 'Refuse probes with 403', 'bot-storm-radar' ) );
		}, self::PAGE, 'botstormradar_probes' );
		add_settings_field( 'probe_allow', __( 'Never treat as a probe', 'bot-storm-radar' ), function () {
			printf( '<textarea class="large-text code" rows="3" name="%1$s[probe_allow]">%2$s</textarea><p class="description">%3$s</p>', esc_attr( Bot_Storm_Radar::OPTION_KEY ), esc_textarea( BotStormRadar_Helpers::opt( 'probe_allow', '' ) ), esc_html__( 'One path per line below the site address, * matches anything. For example /downloads/*.zip if a plugin serves zip files through WordPress.', 'bot-storm-radar' ) );
		}, self::PAGE, 'botstormradar_probes' );
		add_settings_field( 'probe_extra', __( 'Also treat as a probe', 'bot-storm-radar' ), function () {
			printf( '<textarea class="large-text code" rows="3" name="%1$s[probe_extra]">%2$s</textarea><p class="description">%3$s</p>', esc_attr( Bot_Storm_Radar::OPTION_KEY ), esc_textarea( BotStormRadar_Helpers::opt( 'probe_extra', '' ) ), esc_html__( 'Same format. Paths your site never serves that scanners keep asking for.', 'bot-storm-radar' ) );
		}, self::PAGE, 'botstormradar_probes' );
		add_settings_field( 'trust_all_forwarding', __( 'Trust all forwarding headers', 'bot-storm-radar' ), function () {
			printf( '<label><input type="checkbox" name="%1$s[trust_all_forwarding]" value="1" %2$s /> %3$s</label><p class="description bsr-danger">%4$s</p>', esc_attr( Bot_Storm_Radar::OPTION_KEY ), checked( 1, (int) BotStormRadar_Helpers::opt( 'trust_all_forwarding', 0 ), false ), esc_html__( 'Insecure, previous behavior', 'bot-storm-radar' ), esc_html__( 'Any client can then choose the address it is counted under. Use it only while you find your proxy address, then declare the proxy above and turn this off.', 'bot-storm-radar' ) );
		}, self::PAGE, 'botstormradar_proxies' );
		add_settings_section( 'botstormradar_telemetry', __( 'Usage reports', 'bot-storm-radar' ), function () {
			echo '<p>' . esc_html__( 'Off unless you switch it on. Once a day the plugin can send a report of figures, settings and versions to prowoos.com, the plugin\'s author, so that storms can be compared across sites and the default thresholds tuned from real ones. A report holds only:', 'bot-storm-radar' ) . '</p><ul class="bsr-list">';
			foreach ( BotStormRadar_Telemetry::fields() as $field ) {
				echo '<li>' . esc_html( $field ) . '</li>';
			}
			echo '</ul><p>' . esc_html__( 'Never visitor addresses, user-agent strings, URLs or paths, your site address, emails, or the names of cookies, sources and log files. Like any request, it shows prowoos.com your server\'s IP address, which is kept for one hour in hashed form for a rate limit and is not stored with the report. The web server there records the request in its access log, as it does any other.', 'bot-storm-radar' ) . ' <a href="' . esc_url( BotStormRadar_Telemetry::POLICY_URL ) . '">' . esc_html__( 'Privacy policy of prowoos.com', 'bot-storm-radar' ) . '</a></p>';
		}, self::PAGE );
		add_settings_field( 'telemetry_consent', __( 'Usage reports', 'bot-storm-radar' ), function () {
			printf(
				'<label><input type="checkbox" name="%1$s[telemetry_consent]" value="yes" %2$s /> %3$s</label><p class="description">%4$s</p>',
				esc_attr( Bot_Storm_Radar::OPTION_KEY ),
				checked( true, BotStormRadar_Telemetry::enabled(), false ),
				esc_html__( 'Send a usage report to prowoos.com once a day', 'bot-storm-radar' ),
				esc_html__( 'Switching it on makes a random install ID for this site. Switching it off stops the reports and deletes that ID here; a later yes starts under a new one. To have the reports already sent deleted at prowoos.com too, use Delete my data instead of switching off: without the ID the plugin can no longer ask for it.', 'bot-storm-radar' )
			);
			self::render_telemetry_status();
		}, self::PAGE, 'botstormradar_telemetry' );
		// github-build-only:start.
		BotStormRadar_AbuseIPDB::register_settings( self::PAGE );
		// github-build-only:end.
	}

	/**
	 * @param string $key
	 * @param string $label
	 * @param string $section
	 * @param float  $min
	 * @param float  $max
	 * @param float  $step
	 * @param string $desc
	 */
	private static function number_field( $key, $label, $section, $min, $max, $step, $desc = '' ) {
		add_settings_field( $key, $label, function () use ( $key, $min, $max, $step, $desc ) {
			printf( '<input type="number" class="small-text" name="%1$s[%2$s]" value="%3$s" min="%4$s" max="%5$s" step="%6$s" />', esc_attr( Bot_Storm_Radar::OPTION_KEY ), esc_attr( $key ), esc_attr( BotStormRadar_Helpers::opt( $key, '' ) ), esc_attr( $min ), esc_attr( $max ), esc_attr( $step ) );
			if ( '' !== $desc ) {
				echo '<p class="description">' . esc_html( $desc ) . '</p>';
			}
		}, self::PAGE, $section );
	}

	/**
	 * @param array $input
	 * @return array
	 */
	public static function sanitize( $input ) {
		$defaults = Bot_Storm_Radar::get_default_options();
		$current  = get_option( Bot_Storm_Radar::OPTION_KEY, [] );
		$current  = wp_parse_args( is_array( $current ) ? $current : [], $defaults );
		if ( ! is_array( $input ) ) {
			return $current;
		}
		$out = $current;
		if ( isset( $input['ban_mode'] ) ) {
			$out['ban_mode'] = 'enforce' === $input['ban_mode'] ? 'enforce' : 'observe';
		}
		$ints = [ 'trip_probe_count' => [ 0, 1000 ], 'trip_probe_window_minutes' => [ 1, BotStormRadar_Trips::MAX_PROBE_WINDOW_MINUTES ], 'trip_404_count' => [ 0, 10000 ], 'trip_ban_minutes' => [ 1, 10080 ], 'trip_ban_repeat_hours' => [ 1, 720 ], 'warning_threshold' => [ 0, 100 ], 'storm_threshold' => [ 0, 100 ], 'min_distinct_ips' => [ 1, 100000 ], 'slow_request_ms' => [ 0, 60000 ], 'warning_minutes' => [ 1, 60 ], 'storm_minutes' => [ 1, 60 ], 'warning_clear_minutes' => [ 1, 240 ], 'storm_hold_minutes' => [ 1, 720 ], 'cooling_hold_minutes' => [ 1, 720 ], 'error_burst_5xx' => [ 0, 100000 ], 'error_burst_clear_minutes' => [ 1, 720 ] ];
		foreach ( $ints as $k => $range ) {
			if ( isset( $input[ $k ] ) ) {
				$out[ $k ] = (int) BotStormRadar_Helpers::clamp( (int) $input[ $k ], $range[0], $range[1] );
			}
		}
		if ( isset( $input['error_pressure_storm'] ) ) {
			$out['error_pressure_storm'] = round( BotStormRadar_Helpers::clamp( (float) $input['error_pressure_storm'], 0, 1 ), 2 );
		}
		if ( isset( $input['spike_factor'] ) ) {
			$out['spike_factor'] = round( BotStormRadar_Helpers::clamp( (float) $input['spike_factor'], 1.5, 100 ), 1 );
		}
		if ( $out['storm_threshold'] < $out['warning_threshold'] ) {
			$out['storm_threshold'] = $out['warning_threshold'];
			add_settings_error( 'storm_threshold', 'botstormradar_order', __( 'The storm threshold cannot be below the warning threshold; it was raised to match.', 'bot-storm-radar' ), 'warning' );
		}
		if ( array_key_exists( 'email_recipients', $input ) ) {
			$raw   = sanitize_text_field( (string) $input['email_recipients'] );
			$valid = BotStormRadar_Helpers::sanitize_email_list( $raw );
			if ( '' !== trim( $raw ) && count( $valid ) !== count( array_filter( array_map( 'trim', explode( ',', $raw ) ) ) ) ) {
				add_settings_error( 'email_recipients', 'botstormradar_emails', __( 'Some alert addresses are not valid email addresses and were dropped.', 'bot-storm-radar' ), 'warning' );
			}
			$out['email_recipients'] = implode( ', ', $valid );
		}
		foreach ( [ 'alert_on_warning', 'alert_on_storm', 'alert_on_calm', 'alert_filter', 'endpoint_pressure', 'trust_all_forwarding', 'probe_refusal', 'list_updates', 'bot_dns', 'cache_check_daily' ] as $k ) {
			$out[ $k ] = empty( $input[ $k ] ) ? 0 : 1;
		}
		// Usage reports: the form sends 'yes' or nothing. An unchecked box
		// withdraws a yes, and leaves "never asked" as it is so the question
		// on the plugin's page still gets its answer.
		$was = BotStormRadar_Telemetry::normalize_consent( $current['telemetry_consent'] ?? '' );
		if ( array_key_exists( 'telemetry_consent', $input ) ) {
			$out['telemetry_consent'] = BotStormRadar_Telemetry::normalize_consent( $input['telemetry_consent'] );
		} else {
			$out['telemetry_consent'] = 'yes' === $was ? 'no' : $was;
		}
		if ( array_key_exists( 'trusted_proxies', $input ) ) {
			$kept = [];
			foreach ( BotStormRadar_Helpers::parse_list( sanitize_textarea_field( (string) $input['trusted_proxies'] ) ) as $e ) {
				$addr = explode( '/', $e )[0];
				if ( BotStormRadar_Helpers::is_valid_ip( $addr ) ) {
					$kept[] = $e;
				} else {
					/* translators: %s: the rejected entry as typed */
					add_settings_error( 'trusted_proxies', 'botstormradar_proxy_' . md5( $e ), sprintf( __( 'Ignored "%s": not an IP address or CIDR range.', 'bot-storm-radar' ), $e ), 'warning' );
				}
			}
			$out['trusted_proxies'] = implode( "\n", $kept );
		}
		foreach ( [ 'probe_allow', 'probe_extra' ] as $k ) {
			if ( array_key_exists( $k, $input ) ) {
				$lines = [];
				foreach ( preg_split( '/\r\n|\r|\n/', sanitize_textarea_field( (string) $input[ $k ] ) ) as $line ) {
					$line = trim( $line );
					if ( '' !== $line && '#' !== $line[0] ) {
						$lines[] = '/' . ltrim( $line, '/' );
					}
				}
				$out[ $k ] = implode( "\n", array_slice( $lines, 0, 100 ) );
			}
		}
		if ( array_key_exists( 'allowlist', $input ) ) {
			$kept = [];
			foreach ( BotStormRadar_Helpers::parse_list( sanitize_textarea_field( (string) $input['allowlist'] ) ) as $e ) {
				if ( BotStormRadar_Helpers::is_valid_ip( explode( '/', $e )[0] ) ) {
					$kept[] = $e;
				} else {
					/* translators: %s: the rejected entry as typed */
					add_settings_error( 'allowlist', 'botstormradar_allow_' . md5( $e ), sprintf( __( 'Ignored "%s": not an IP address or CIDR range.', 'bot-storm-radar' ), $e ), 'warning' );
				}
			}
			$out['allowlist'] = implode( "\n", $kept );
		}
		// github-build-only:start.
		$out = BotStormRadar_AbuseIPDB::sanitize( $input, $out );
		// github-build-only:end.
		BotStormRadar_Helpers::flush_options();
		return $out;
	}

	// ── Actions and notices ─────────────────────────────────────────

	public static function handle_admin_actions() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		if ( ! isset( $_GET['botstormradar_action'] ) || ! isset( $_GET['page'] ) || self::PAGE !== $_GET['page'] ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		check_admin_referer( self::ACTION_NONCE );
		$action = sanitize_key( wp_unslash( $_GET['botstormradar_action'] ) );
		$notice = '';
		switch ( $action ) {
			case 'reset_baseline':
				BotStormRadar_Baseline::reset( self::current_source() );
				$notice = 'baseline_reset';
				break;
			case 'reset_state':
				BotStormRadar_Storm::reset( self::current_source() );
				$notice = 'state_reset';
				break;
			case 'run_tick':
				$r      = BotStormRadar_Tick::run();
				$notice = false === $r ? 'tick_locked' : 'tick_ran';
				break;
			case 'trust_proxy':
				$s = BotStormRadar_Client_IP::suspect();
				if ( $s ) {
					BotStormRadar_Client_IP::trust_suspect();
					BotStormRadar_Helpers::flush_options();
					$notice = 'proxy_trusted';
				} else {
					$notice = 'proxy_invalid';
				}
				break;
			case 'dismiss_proxy':
				BotStormRadar_Client_IP::dismiss_suspect();
				$notice = 'proxy_dismissed';
				break;
			case 'test_alert':
				$state = BotStormRadar_Storm::get_state();
				$rows  = BotStormRadar_Storage::minutes_last( 1 );
				$row   = $rows ? end( $rows ) : BotStormRadar_Metrics::score( [ 'm' => BotStormRadar_Helpers::minute() - 1, 'total' => 0, 'ips' => 0 ] );
				$sent  = BotStormRadar_Email_Alerts::send_transition( [
					'from'        => $state['state'],
					'to'          => 'warning',
					'at'          => time(),
					'minute'      => (int) $row['m'],
					'score'       => (int) $row['score'],
					/* translators: %s: explanation of the latest storm score */
					'explanation' => sprintf( __( 'Test alert sent from the Settings tab. %s', 'bot-storm-radar' ), BotStormRadar_Metrics::explain( $row ) ),
					'metrics'     => $row,
				] );
				$notice = $sent ? 'alert_sent' : 'alert_failed';
				break;
			case 'refresh_lists':
				BotStormRadar_Client_IP::refresh_cloudflare_ranges();
				BotStormRadar_Good_Bots::refresh_ip_lists();
				$notice = 'lists_refreshed';
				break;
			// github-build-only:start.
			case 'early_on':
				if ( BotStormRadar_Gate_Early::enable() ) {
					$notice = 'early_' . ( 'early' === BotStormRadar_Gate_Early::verify() ? 'verified' : 'pending' );
				} else {
					set_transient( 'botstormradar_gate_early_error', BotStormRadar_Gate_Early::last_error(), 300 );
					$notice = 'early_failed';
				}
				break;
			case 'early_off':
				$notice = BotStormRadar_Gate_Early::disable() ? 'early_off' : 'early_failed';
				if ( 'early_failed' === $notice ) {
					set_transient( 'botstormradar_gate_early_error', BotStormRadar_Gate_Early::last_error(), 300 );
				}
				break;
			case 'early_check':
				$notice = 'early' === BotStormRadar_Gate_Early::verify() ? 'early_verified' : 'early_pending';
				break;
			// github-build-only:end.
			case 'unban':
				$ip  = isset( $_GET['ip'] ) ? sanitize_text_field( wp_unslash( $_GET['ip'] ) ) : '';
				$len = isset( $_GET['prefix'] ) ? (int) $_GET['prefix'] : null;
				if ( BotStormRadar_IP_Resolver::is_valid_ip( $ip ) && BotStormRadar_Bans::unban( $ip, get_current_user_id(), $len ) ) {
					BotStormRadar_Bans::count_hand_unban();
					$notice = 'unbanned';
				} else {
					$notice = 'unban_none';
				}
				break;
			// github-build-only:start.
			case 'abuseipdb_report':
				$ip     = isset( $_GET['ip'] ) ? sanitize_text_field( wp_unslash( $_GET['ip'] ) ) : '';
				$kind   = isset( $_GET['kind'] ) && 'would' === $_GET['kind'] ? 'would' : 'ban';
				$notice = BotStormRadar_IP_Resolver::is_valid_ip( $ip ) ? BotStormRadar_AbuseIPDB::handle_action( $ip, $kind ) : 'abuseipdb_none';
				break;
			case 'provider_report':
				$ip     = isset( $_GET['ip'] ) ? sanitize_text_field( wp_unslash( $_GET['ip'] ) ) : '';
				$kind   = isset( $_GET['kind'] ) && 'would' === $_GET['kind'] ? 'would' : 'ban';
				$notice = BotStormRadar_IP_Resolver::is_valid_ip( $ip ) ? BotStormRadar_Provider_Report::handle_action( $ip, $kind ) : 'provider_none';
				if ( '' === $notice ) {
					wp_safe_redirect( add_query_arg( [ BotStormRadar_Provider_Report::ARG => $ip, 'kind' => $kind ], remove_query_arg( [ 'botstormradar_action', 'ip', 'prefix', '_wpnonce', 'botstormradar_notice' ] ) ) );
					exit;
				}
				break;
			// github-build-only:end.
			case 'clear_would':
				delete_option( BotStormRadar_Bans::WOULD_OPTION );
				$notice = 'would_cleared';
				break;
			case 'cache_check':
				$last = BotStormRadar_Cache_Sampler::last();
				if ( $last && time() - (int) $last['time'] < MINUTE_IN_SECONDS ) {
					$notice = 'cache_recent';
				} else {
					$notice = BotStormRadar_Cache_Sampler::run( 'admin' ) ? 'cache_checked' : 'cache_locked';
				}
				break;
			case 'cache_dismiss':
				BotStormRadar_Cache_Sampler::set_dismissed( true );
				$notice = 'cache_dismissed';
				break;
			case 'cache_restore':
				BotStormRadar_Cache_Sampler::set_dismissed( false );
				$notice = 'cache_restored';
				break;
			case 'telemetry_yes':
				$notice = BotStormRadar_Telemetry::enabled() ? 'telemetry_already' : 'telemetry_on';
				BotStormRadar_Telemetry::set_consent( true );
				break;
			case 'telemetry_no':
				BotStormRadar_Telemetry::set_consent( false );
				$notice = '' !== BotStormRadar_Telemetry::status()['delete_pending'] ? 'telemetry_off_wait' : 'telemetry_off';
				break;
			case 'telemetry_send':
				$sent   = BotStormRadar_Telemetry::send( true );
				$notice = null === $sent ? ( '' !== BotStormRadar_Telemetry::status()['delete_pending'] ? 'telemetry_off_wait' : 'telemetry_off' ) : ( $sent ? 'telemetry_sent' : 'telemetry_failed' );
				break;
			case 'telemetry_delete':
				$deleted = BotStormRadar_Telemetry::delete_remote();
				$notice  = null === $deleted ? 'telemetry_no_id' : ( 'waiting' === $deleted ? 'telemetry_wait' : ( true === $deleted ? 'telemetry_deleted' : 'telemetry_pending' ) );
				break;
		}
		$redirect = remove_query_arg( [ 'botstormradar_action', 'ip', 'prefix', '_wpnonce' ] );
		// github-build-only:start.
		$redirect = remove_query_arg( [ 'kind', BotStormRadar_Provider_Report::ARG ], $redirect );
		// github-build-only:end.
		wp_safe_redirect( add_query_arg( 'botstormradar_notice', $notice, $redirect ) );
		exit;
	}

	/**
	 * @param string $action
	 * @param array  $extra
	 * @return string
	 */
	public static function action_url( $action, array $extra = [] ) {
		$tab  = self::current_tab();
		$args = array_merge( [ 'page' => self::PAGE, 'tab' => $tab, 'botstormradar_action' => $action ], $extra );
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin.php' ) ), self::ACTION_NONCE );
	}

	public static function admin_notices() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( ! empty( $_GET['botstormradar_notice'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$key      = sanitize_key( wp_unslash( $_GET['botstormradar_notice'] ) );
			$messages = [
				'baseline_reset'  => [ 'success', __( 'The baseline was reset and will learn again over the next seven days.', 'bot-storm-radar' ) ],
				'state_reset'     => [ 'success', __( 'The storm state was reset to calm.', 'bot-storm-radar' ) ],
				'tick_ran'        => [ 'success', __( 'The minute tick ran.', 'bot-storm-radar' ) ],
				'tick_locked'     => [ 'warning', __( 'Another tick was already running; nothing was done.', 'bot-storm-radar' ) ],
				'proxy_trusted'   => [ 'success', __( 'The proxy address was added to the trusted list.', 'bot-storm-radar' ) ],
				'proxy_invalid'   => [ 'error', __( 'There is no suspected proxy to trust right now.', 'bot-storm-radar' ) ],
				'proxy_dismissed' => [ 'success', __( 'Noted: that address is not a proxy. It will not be reported again for 30 days.', 'bot-storm-radar' ) ],
				'alert_sent'      => [ 'success', __( 'A test alert was sent.', 'bot-storm-radar' ) ],
				'alert_failed'    => [ 'error', __( 'The test alert could not be sent. Check the recipients and the site\'s mail setup.', 'bot-storm-radar' ) ],
				'lists_refreshed' => [ 'success', __( 'The Cloudflare and DuckDuckBot address lists were downloaded.', 'bot-storm-radar' ) ],
				'unbanned'        => [ 'success', __( 'The address was unbanned. The gate lets it in from the next request.', 'bot-storm-radar' ) ],
				'unban_none'      => [ 'warning', __( 'That address had no ban in force.', 'bot-storm-radar' ) ],
				'would_cleared'   => [ 'success', __( 'The list of would-be bans was cleared.', 'bot-storm-radar' ) ],
				'cache_checked'   => [ 'success', __( 'The page cache was checked.', 'bot-storm-radar' ) ],
				'cache_locked'    => [ 'warning', __( 'A page cache check was already running; nothing was done.', 'bot-storm-radar' ) ],
				'cache_recent'    => [ 'warning', __( 'The page cache was checked less than a minute ago; nothing was done.', 'bot-storm-radar' ) ],
				'cache_dismissed' => [ 'success', __( 'Noted: this site is uncached on purpose. The daily page cache check has stopped.', 'bot-storm-radar' ) ],
				'cache_restored'  => [ 'success', __( 'The daily page cache check is back on.', 'bot-storm-radar' ) ],
				'telemetry_on'      => [ 'success', __( 'Usage reports are on. The first one goes out with the next daily run.', 'bot-storm-radar' ) ],
				'telemetry_off'     => [ 'success', __( 'Usage reports are off. Nothing is sent.', 'bot-storm-radar' ) ],
				'telemetry_already' => [ 'success', __( 'Usage reports are already on.', 'bot-storm-radar' ) ],
				'telemetry_off_wait' => [ 'warning', __( 'Usage reports are off and no report is sent. prowoos.com has not confirmed the deletion of every install ID that waits for it; the request is made once a day for each one still waiting, 30 times at most.', 'bot-storm-radar' ) ],
				'telemetry_no_id'   => [ 'warning', __( 'Usage reports are off. No install ID is stored on this site, so this request asked prowoos.com for nothing. If you used Delete my data a moment ago, that request has already been answered.', 'bot-storm-radar' ) ],
				'telemetry_sent'    => [ 'success', __( 'The usage report was sent.', 'bot-storm-radar' ) ],
				'telemetry_failed'  => [ 'error', __( 'The usage report could not be sent; the reason is shown under Usage reports on the Settings tab. It is tried again with one of the next daily runs.', 'bot-storm-radar' ) ],
				'telemetry_deleted' => [ 'success', __( 'prowoos.com confirmed that it deleted everything stored for this site\'s install ID. Usage reports are off.', 'bot-storm-radar' ) ],
				'telemetry_wait'    => [ 'warning', __( 'Usage reports are off. Another report or deletion was still under way, so prowoos.com has not been asked yet. It is asked with one of the next daily runs, and then once a day for each install ID still waiting, 30 times at most.', 'bot-storm-radar' ) ],
				'telemetry_pending' => [ 'warning', __( 'Usage reports are off, but prowoos.com has not confirmed every deletion asked for. It is asked again once a day for each install ID still waiting, 30 times at most.', 'bot-storm-radar' ) ],
				// github-build-only:start.
				'early_verified'  => [ 'success', __( 'Early protection is on: the gate now runs before WordPress loads.', 'bot-storm-radar' ) ],
				'early_pending'   => [ 'warning', __( 'Early protection was written, but the check did not see the gate run before WordPress yet. PHP may still be using its cached settings; see the Gate section below and check again later.', 'bot-storm-radar' ) ],
				'early_off'       => [ 'success', __( 'Early protection is off. The gate still runs from the must-use plugin.', 'bot-storm-radar' ) ],
				'early_failed'    => [ 'error', __( 'Early protection could not be changed; the reason is shown in the Gate section below.', 'bot-storm-radar' ) ],
				'abuseipdb_sent'  => [ 'success', __( 'The address was reported to AbuseIPDB.', 'bot-storm-radar' ) ],
				'abuseipdb_none'  => [ 'warning', __( 'That address has no ban or would-be ban to report.', 'bot-storm-radar' ) ],
				'abuseipdb_failed' => [ 'error', sprintf( /* translators: %s: the reason */ __( 'The AbuseIPDB report was not sent: %s.', 'bot-storm-radar' ), (string) get_transient( 'botstormradar_abuseipdb_error' ) ) ],
				'provider_none'   => [ 'warning', __( 'That address has no probe ban or would-be ban that can be reported.', 'bot-storm-radar' ) ],
				// github-build-only:end.
			];
			if ( isset( $messages[ $key ] ) ) {
				printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $messages[ $key ][0] ), esc_html( $messages[ $key ][1] ) );
			}
		}

		$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		// github-build-only:start
		// A gate that could not be written: Dashboard, Plugins and the plugin's
		// own page, until a retry works.
		$gi = BotStormRadar_Gate_Install::install_status();
		if ( $screen && in_array( $screen->id, [ 'dashboard', 'plugins', 'toplevel_page_' . self::PAGE ], true ) && BOTSTORMRADAR_VERSION === $gi['version'] && ! $gi['ok'] && '' !== $gi['error'] ) {
			printf(
				'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p></div>',
				esc_html__( 'Bot Storm Radar:', 'bot-storm-radar' ),
				/* translators: %s: the reason, such as a folder that could not be written */
				esc_html( sprintf( __( 'the gate could not be installed (%s), so it may be missing or still running an older version. It is tried again every few minutes; check that the uploads folder and wp-content/mu-plugins are writable.', 'bot-storm-radar' ), $gi['error'] ) )
			);
		}
		// github-build-only:end
		// The usage-report question: the plugin's own page only, until it is
		// answered either way. Nothing is sent before a yes.
		if ( $screen && 'toplevel_page_' . self::PAGE === $screen->id && '' === BotStormRadar_Telemetry::consent() ) {
			$items = '';
			foreach ( BotStormRadar_Telemetry::fields() as $field ) {
				$items .= '<li>' . esc_html( $field ) . '</li>';
			}
			printf(
				'<div class="notice notice-info"><p><strong>%1$s</strong> %2$s</p><ul class="bsr-list">%3$s</ul><p>%4$s <a href="%9$s">%10$s</a></p><p><a class="button button-primary" href="%5$s">%6$s</a> <a class="button" href="%7$s">%8$s</a></p></div>',
				esc_html__( 'Bot Storm Radar: share usage numbers?', 'bot-storm-radar' ),
				esc_html__( 'If you allow it, the plugin sends a report to prowoos.com, its author, once a day, so that storms can be compared across sites. Nothing is sent unless you say yes. A report holds only:', 'bot-storm-radar' ),
				wp_kses_post( $items ),
				esc_html__( 'Never visitor addresses, user-agent strings, URLs, your site address or emails. Like any request, a report shows prowoos.com your server\'s IP address. You can change your answer on the Settings tab. While the reports are on, that tab also shows the report as it would be sent and has a button to have the data deleted.', 'bot-storm-radar' ),
				esc_url( wp_nonce_url( add_query_arg( [ 'page' => self::PAGE, 'tab' => 'settings', 'botstormradar_action' => 'telemetry_yes' ], admin_url( 'admin.php' ) ), self::ACTION_NONCE ) ),
				esc_html__( 'Allow usage reports', 'bot-storm-radar' ),
				esc_url( wp_nonce_url( add_query_arg( [ 'page' => self::PAGE, 'tab' => self::current_tab(), 'botstormradar_action' => 'telemetry_no' ], admin_url( 'admin.php' ) ), self::ACTION_NONCE ) ),
				esc_html__( 'No thanks', 'bot-storm-radar' ),
				esc_url( BotStormRadar_Telemetry::POLICY_URL ),
				esc_html__( 'Privacy policy of prowoos.com', 'bot-storm-radar' )
			);
		}
		// The suspected-proxy notice shows on the Dashboard and the plugin's
		// own page only. It resolves itself through its two buttons.
		$suspect = ( $screen && in_array( $screen->id, [ 'dashboard', 'toplevel_page_' . self::PAGE ], true ) ) ? BotStormRadar_Client_IP::suspect() : null;
		if ( $suspect && BotStormRadar_Client_IP::ip_rules_suspended() ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s <a class="button button-small" href="%3$s">%4$s</a> <a class="button button-small" href="%5$s">%6$s</a></p></div>',
				esc_html__( 'Bot Storm Radar:', 'bot-storm-radar' ),
				/* translators: 1: address the requests arrived from, 2: address named in the forwarding header */
				esc_html( sprintf( __( 'recent admin requests arrived from %1$s with a forwarding header naming %2$s, so a proxy with that public address appears to sit in front of the site. Until it is trusted, every visitor is counted under that one address and the per-address metrics are meaningless.', 'bot-storm-radar' ), $suspect['ip'], $suspect['forwarded'] ) ),
				esc_url( wp_nonce_url( add_query_arg( [ 'page' => self::PAGE, 'tab' => 'settings', 'botstormradar_action' => 'trust_proxy' ], admin_url( 'admin.php' ) ), self::ACTION_NONCE ) ),
				esc_html__( 'Trust this proxy', 'bot-storm-radar' ),
				esc_url( wp_nonce_url( add_query_arg( [ 'page' => self::PAGE, 'tab' => 'settings', 'botstormradar_action' => 'dismiss_proxy' ], admin_url( 'admin.php' ) ), self::ACTION_NONCE ) ),
				esc_html__( 'Not a proxy', 'bot-storm-radar' )
			);
		}
	}

	/**
	 * Under the Usage reports checkbox: the install ID, the last send, the
	 * report as it would go out now, and the two actions.
	 */
	private static function render_telemetry_status() {
		BotStormRadar_Telemetry::ensure_id();
		$status = BotStormRadar_Telemetry::status();
		if ( '' !== $status['delete_pending'] ) {
			echo '<p class="bsr-danger">' . esc_html__( 'prowoos.com has not confirmed the deletion of every install ID that waits for it. It is asked once a day for each one still waiting, 30 times at most.', 'bot-storm-radar' ) . '</p>';
		} elseif ( (int) $status['delete_gave_up'] > 0 ) {
			echo '<p class="bsr-danger">' . esc_html__( 'prowoos.com has not confirmed every deletion asked for, and the plugin has stopped asking. The service deletes those reports by itself 365 days after the last one.', 'bot-storm-radar' ) . '</p>';
		}
		if ( ! BotStormRadar_Telemetry::enabled() ) {
			return;
		}
		/* translators: %s: the random install ID */
		echo '<p>' . esc_html( sprintf( __( 'Install ID: %s', 'bot-storm-radar' ), $status['install_id'] ) ) . '</p>';
		if ( (int) $status['last_sent'] <= 0 ) {
			$last = __( 'No report sent yet. The first one goes out with the next daily run.', 'bot-storm-radar' );
		} elseif ( 200 === (int) $status['last_code'] ) {
			/* translators: %s: how long ago, such as "3 hours ago" */
			$last = sprintf( __( 'Last report: %s, received.', 'bot-storm-radar' ), self::ago( (int) $status['last_sent'] ) );
		} else {
			/* translators: 1: how long ago, 2: an HTTP status code or an error message */
			$last = sprintf( __( 'Last report: %1$s, not received (%2$s). It is tried again with one of the next daily runs.', 'bot-storm-radar' ), self::ago( (int) $status['last_sent'] ), '' !== $status['last_error'] ? $status['last_error'] : (string) (int) $status['last_code'] );
		}
		printf( '<p class="%1$s">%2$s</p>', (int) $status['last_sent'] > 0 && 200 !== (int) $status['last_code'] ? 'bsr-danger' : 'description', esc_html( $last ) );
		$body = json_decode( BotStormRadar_Telemetry::body()['body'], true );
		printf(
			'<details><summary>%1$s</summary><pre class="bsr-report">%2$s</pre></details>',
			esc_html__( 'Show the report as it would be sent now', 'bot-storm-radar' ),
			esc_html( (string) wp_json_encode( $body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) )
		);
		printf(
			'<p><a class="button" href="%1$s">%2$s</a> <a class="button" href="%3$s" data-botstormradar-confirm="%4$s">%5$s</a></p>',
			esc_url( self::action_url( 'telemetry_send' ) ),
			esc_html__( 'Send a report now', 'bot-storm-radar' ),
			esc_url( self::action_url( 'telemetry_delete' ) ),
			esc_attr__( 'Ask prowoos.com to delete everything stored for this site\'s install ID, and switch usage reports off?', 'bot-storm-radar' ),
			esc_html__( 'Delete my data', 'bot-storm-radar' )
		);
	}

	// ── Page ────────────────────────────────────────────────────────

	public static function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'bot-storm-radar' ) );
		}
		$tab = self::current_tab();
		?>
		<div class="wrap bsr-wrap">
			<div class="bsr-header">
				<span class="dashicons dashicons-visibility bsr-header-icon"></span>
				<div>
					<h1><?php esc_html_e( 'Bot Storm Radar', 'bot-storm-radar' ); ?></h1>
					<span class="bsr-version"><?php /* translators: %s: plugin version number */ printf( 'enforce' === BotStormRadar_Helpers::opt( 'ban_mode', 'observe' ) ? esc_html__( 'Version %s: scanner probes are refused, addresses that trip are banned', 'bot-storm-radar' ) : esc_html__( 'Version %s: scanner probes are refused, address bans only observe', 'bot-storm-radar' ), esc_html( BOTSTORMRADAR_VERSION ) ); ?></span>
				</div>
			</div>
			<nav class="nav-tab-wrapper">
				<?php foreach ( self::tabs() as $slug => $label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&tab=' . $slug ) ); ?>" class="nav-tab <?php echo $tab === $slug ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php settings_errors(); ?>
			<?php if ( 'settings' === $tab ) : ?>
				<form method="post" action="options.php">
					<?php settings_fields( 'botstormradar_group' ); ?>
					<?php do_settings_sections( self::PAGE ); ?>
					<?php submit_button( __( 'Save Settings', 'bot-storm-radar' ) ); ?>
				</form>
				<h2><?php esc_html_e( 'Maintenance', 'bot-storm-radar' ); ?></h2>
				<p>
					<a class="button" href="<?php echo esc_url( self::action_url( 'test_alert' ) ); ?>"><?php esc_html_e( 'Send a test alert', 'bot-storm-radar' ); ?></a>
					<a class="button" href="<?php echo esc_url( self::action_url( 'run_tick' ) ); ?>"><?php esc_html_e( 'Run the minute tick now', 'bot-storm-radar' ); ?></a>
					<a class="button" href="<?php echo esc_url( self::action_url( 'refresh_lists' ) ); ?>"><?php esc_html_e( 'Download address lists now', 'bot-storm-radar' ); ?></a>
					<a class="button" href="<?php echo esc_url( self::action_url( 'reset_state' ) ); ?>"><?php esc_html_e( 'Reset state to calm', 'bot-storm-radar' ); ?></a>
					<a class="button" href="<?php echo esc_url( self::action_url( 'reset_baseline' ) ); ?>" data-botstormradar-confirm="<?php echo esc_attr__( 'Forget the learned baseline and start the seven-day learning period again?', 'bot-storm-radar' ); ?>"><?php esc_html_e( 'Reset the baseline', 'bot-storm-radar' ); ?></a>
				</p>
				<?php self::render_log_sources_table(); ?>
				<?php // github-build-only:start. ?>
				<?php self::render_gate_section(); ?>
				<?php // github-build-only:end. ?>
			<?php elseif ( 'bans' === $tab ) : ?>
				<?php self::render_bans(); ?>
			<?php else : ?>
				<?php self::render_source_switcher(); ?>
				<?php self::render_radar(); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	// ── Radar tab ───────────────────────────────────────────────────

	private static function render_source_switcher() {
		$log_sources = BotStormRadar_Sources::log_sources();
		if ( empty( $log_sources ) ) {
			return;
		}
		$current = self::current_source();
		$labels  = self::state_labels();
		$links   = [];
		foreach ( array_merge( [ BotStormRadar_Sources::SITE ], array_keys( $log_sources ) ) as $id ) {
			$state   = BotStormRadar_Storm::get_state( $id );
			$url     = admin_url( 'admin.php?page=' . self::PAGE . ( BotStormRadar_Sources::SITE === $id ? '' : '&source=' . rawurlencode( $id ) ) );
			$links[] = sprintf(
				'<li><a href="%1$s" class="%2$s">%3$s <span class="bsr-pill bsr-pill-%4$s">%5$s</span></a></li>',
				esc_url( $url ),
				$current === $id ? 'current' : '',
				esc_html( BotStormRadar_Sources::label( $id ) ),
				esc_attr( $state['state'] ),
				esc_html( $labels[ $state['state'] ] ?? $state['state'] )
			);
		}
		echo wp_kses(
			'<ul class="subsubsub bsr-sources">' . implode( ' | ', $links ) . '</ul><br class="clear" />',
			[
				'ul'   => [ 'class' => true ],
				'li'   => [],
				'a'    => [ 'href' => true, 'class' => true ],
				'span' => [ 'class' => true ],
				'br'   => [ 'class' => true ],
			]
		);
	}

	/**
	 * The normal rates sustained endpoint pressure compares with, so that a
	 * rate learned during an attack can be seen.
	 *
	 * @param string $source
	 * @return string
	 */
	private static function endpoint_rates_sentence( $source ) {
		$rates = BotStormRadar_Baseline::effective( $source )['endpoint_p90'] ?? array();
		if ( empty( $rates ) ) {
			return __( 'Sustained endpoint pressure: no normal rates yet, so no warning until the first daily summary.', 'bot-storm-radar' );
		}
		$shown = array();
		foreach ( array_filter( $rates ) as $class => $rate ) {
			$shown[] = $class . ' ' . BotStormRadar_Metrics::fmt( $rate, 1 );
		}
		$list = $shown ? implode( ', ', $shown ) : __( 'all 0', 'bot-storm-radar' );
		if ( BotStormRadar_Endpoint_Pressure::saved_rates( $source ) ) {
			/* translators: %s: list of request classes with their rate, for example "login 2.0, search 4.0" */
			return sprintf( __( 'Sustained endpoint pressure, normal requests per minute saved from clean logs: %s.', 'bot-storm-radar' ), $list );
		}
		/* translators: %s: list of request classes with their rate, for example "login 2.0, search 4.0" */
		return sprintf( __( 'Sustained endpoint pressure, normal requests per minute learned here: %s. A rate that looks too high was probably learned during an attack; wp bot-storm-radar endpoint-rates can replace it.', 'bot-storm-radar' ), $list );
	}

	private static function render_radar() {
		$source   = self::current_source();
		$is_site  = BotStormRadar_Sources::SITE === $source;
		$state    = BotStormRadar_Storm::get_state( $source );
		$tick     = BotStormRadar_Tick::status();
		$baseline = BotStormRadar_Baseline::effective( $source );
		$backend  = BotStormRadar_Counters::backend();
		$rows     = BotStormRadar_Storage::minutes_last( 1440, null, $source );
		$last     = $rows ? end( $rows ) : null;
		$opts     = BotStormRadar_Helpers::get_options();
		$labels   = self::state_labels();
		?>
		<p class="bsr-intro"><?php esc_html_e( 'Bot Storm Radar watches your traffic as a crowd, not one visitor at a time. Every minute it counts the addresses that visited, how many made a single request, how many loaded a stylesheet or a script like a real browser, and how the browser names are spread, and turns that into a storm score from 0 to 100. A quiet site scores 0. With sustained endpoint pressure switched on (Settings), slow traffic from many networks to one kind of request can also raise a warning. Scores never block anyone. What is refused: scanner probes for files such as .env or backups (Settings, Probes), and, once you switch address bans to enforce, single addresses that tripped a ban (Bans tab).', 'bot-storm-radar' ); ?></p>
		<div class="bsr-cards">
			<div class="bsr-card bsr-state bsr-state-<?php echo esc_attr( $state['state'] ); ?>">
				<div class="bsr-card-label"><?php esc_html_e( 'Current state', 'bot-storm-radar' ); ?></div>
				<div class="bsr-state-name"><?php echo esc_html( $labels[ $state['state'] ] ?? $state['state'] ); ?></div>
				<div class="bsr-card-sub"><?php /* translators: %s: relative time, such as "5 mins ago" */ printf( esc_html__( 'since %s', 'bot-storm-radar' ), esc_html( self::ago( (int) $state['since'] ) ) ); ?></div>
				<div class="bsr-card-sub"><?php /* translators: 1: storm score of the last minute, 2: number of storms */ printf( esc_html__( 'last score %1$s, %2$d storms so far', 'bot-storm-radar' ), esc_html( (string) (int) $state['last_score'] ), (int) $state['storms'] ); ?></div>
				<?php $stale = self::state_freshness( $rows ); ?>
				<?php if ( '' !== $stale ) : ?>
					<div class="bsr-card-sub bsr-danger"><?php echo esc_html( $stale ); ?></div>
				<?php endif; ?>
			</div>
			<div class="bsr-card">
				<div class="bsr-card-label"><?php esc_html_e( 'Last finished minute', 'bot-storm-radar' ); ?></div>
				<?php if ( $last ) : ?>
					<div class="bsr-big"><?php echo esc_html( (string) (int) $last['score'] ); ?> <small><?php esc_html_e( 'score', 'bot-storm-radar' ); ?></small></div>
					<div class="bsr-card-sub"><?php /* translators: 1: warning threshold, 2: storm threshold */ printf( esc_html__( '0 means nothing looks like a swarm. Warning starts at %1$d, storm at %2$d.', 'bot-storm-radar' ), (int) $opts['warning_threshold'], (int) $opts['storm_threshold'] ); ?></div>
					<?php if ( ! empty( $last['endpoint_pressure'] ) ) : ?>
						<div class="bsr-card-sub bsr-danger"><?php echo esc_html( BotStormRadar_Endpoint_Pressure::explain( $last['endpoint_pressure'] ) ); ?></div>
					<?php endif; ?>
					<div class="bsr-card-sub"><?php /* translators: 1: number of requests, 2: number of distinct addresses, 3: number of addresses that made exactly one request */ printf( esc_html__( '%1$d requests from %2$d addresses, %3$d single-hit', 'bot-storm-radar' ), (int) $last['total'], (int) $last['ips'], (int) $last['single'] ); ?></div>
					<div class="bsr-card-sub"><?php /* translators: 1: asset ratio, 2: number of distinct user agents, 3: number of networks */ printf( esc_html__( 'asset ratio %1$s, %2$d user agents, %3$d networks', 'bot-storm-radar' ), esc_html( null === $last['asset_ratio'] ? '–' : BotStormRadar_Metrics::fmt( $last['asset_ratio'] ) ), (int) $last['uas'], (int) $last['nets'] ); ?></div>
					<?php if ( (int) ( $last['refused'] ?? 0 ) > 0 ) : ?>
						<div class="bsr-card-sub"><?php /* translators: %d: number of requests */ printf( esc_html__( '%d refused by the web server (403, 429, 444), not counted', 'bot-storm-radar' ), (int) $last['refused'] ); ?></div>
					<?php endif; ?>
					<?php if ( ! empty( $last['incomplete'] ) ) : ?>
						<div class="bsr-card-sub bsr-danger"><?php esc_html_e( 'Incomplete minute: the counter store was full and some counters could not be stored. It does not change the state or the baseline, and once the store is full a count of missing pages or probes reached in it bans no address.', 'bot-storm-radar' ); ?></div>
					<?php endif; ?>
					<div class="bsr-card-sub"><?php echo esc_html( wp_date( get_option( 'time_format' ), (int) $last['m'] * 60 ) ); ?></div>
				<?php elseif ( $is_site ) : ?>
					<div class="bsr-card-sub"><?php esc_html_e( 'No minute has been processed yet. The tick runs every minute through WP cron, or on the next front-end request when cron is late.', 'bot-storm-radar' ); ?></div>
				<?php else : ?>
					<div class="bsr-card-sub"><?php esc_html_e( 'No minute has been processed yet. A system timer runs wp bot-storm-radar ingest every minute; the first run only notes where the log files end.', 'bot-storm-radar' ); ?></div>
				<?php endif; ?>
			</div>
			<div class="bsr-card">
				<div class="bsr-card-label"><?php esc_html_e( 'Baseline', 'bot-storm-radar' ); ?></div>
				<div class="bsr-card-sub"><?php echo esc_html( self::baseline_sentence( $baseline ) ); ?></div>
				<div class="bsr-card-sub"><?php /* translators: 1: warning threshold, 2: storm threshold, 3: minimum distinct addresses, 4: spike factor */ printf( esc_html__( 'Thresholds: warning %1$d, storm %2$d, minimum addresses %3$d, spike factor %4$s.', 'bot-storm-radar' ), (int) $opts['warning_threshold'], (int) $opts['storm_threshold'], (int) $opts['min_distinct_ips'], esc_html( BotStormRadar_Metrics::fmt( $opts['spike_factor'], 1 ) ) ); ?></div>
				<?php if ( BotStormRadar_Endpoint_Pressure::enabled( $opts ) ) : ?>
					<div class="bsr-card-sub"><?php echo esc_html( self::endpoint_rates_sentence( $source ) ); ?></div>
				<?php endif; ?>
			</div>
			<?php if ( ! $is_site ) : ?>
				<?php self::render_log_card( $source ); ?>
			<?php else : ?>
			<div class="bsr-card">
				<div class="bsr-card-label"><?php esc_html_e( 'Status', 'bot-storm-radar' ); ?></div>
				<div class="bsr-card-sub <?php echo 'transient' === $backend ? 'bsr-danger' : ''; ?>"><strong><?php esc_html_e( 'Counters:', 'bot-storm-radar' ); ?></strong> <?php echo esc_html( BotStormRadar_Counters::backend_label() ); ?>
					<?php if ( 'transient' === $backend ) : ?>
						<br /><?php esc_html_e( 'The fallback writes to the database on every request and can lose counts under load. Install a persistent object cache (Redis, Memcached) or enable APCu.', 'bot-storm-radar' ); ?>
						<?php
						$incomplete = 0;
						foreach ( $rows as $r ) {
							$incomplete += empty( $r['incomplete'] ) ? 0 : 1;
						}
						?>
						<?php if ( $incomplete > 0 ) : ?>
							<br /><?php /* translators: %d: number of minutes */ printf( esc_html( _n( '%d minute of the last 24 hours was incomplete because the fallback was full. Such a minute changes neither the state nor the baseline.', '%d minutes of the last 24 hours were incomplete because the fallback was full. Such minutes change neither the state nor the baseline.', $incomplete, 'bot-storm-radar' ) ), (int) $incomplete ); ?>
						<?php endif; ?>
					<?php endif; ?>
				</div>
				<?php
				$gate_probe = 0;
				$gate_ban   = 0;
				foreach ( $rows as $r ) {
					$gate_probe += (int) ( $r['gate_probe'] ?? 0 );
					$gate_ban   += (int) ( $r['gate_ban'] ?? 0 );
				}
				$channel = '';
				$late    = false;
				// github-build-only:start.
				$ch      = BotStormRadar_Channel_Drain::status();
				$waiting = BotStormRadar_Channel_Drain::oldest_waiting_age();
				$late    = $waiting > 600;
				if ( $ch['last_drain'] ) {
					/* translators: 1: name of the gate channel, 2: relative time, such as "5 mins ago" */
					$channel .= ' ' . sprintf( __( 'Channel %1$s, last emptied %2$s.', 'bot-storm-radar' ), $ch['channel'], self::ago( (int) $ch['last_drain'] ) );
				}
				if ( $waiting > 0 ) {
					/* translators: %d: number of minutes */
					$channel .= ' ' . sprintf( __( 'The oldest refusals have waited %d minutes to be counted; they are counted on the next tick that runs.', 'bot-storm-radar' ), (int) ceil( $waiting / 60 ) );
				}
				if ( $ch['lost'] || $ch['full'] || $ch['late'] ) {
					/* translators: 1: number of minutes lost, 2: number of minutes that hit the size cap, 3: number of late refusals */
					$channel .= ' ' . sprintf( __( 'Not counted so far: %1$d minutes lost to an interrupted count, %2$d minutes that hit the size cap, %3$d refusals that arrived after their minute was stored.', 'bot-storm-radar' ), (int) $ch['lost'], (int) $ch['full'], (int) $ch['late'] );
				}
				// github-build-only:end.
				?>
				<div class="bsr-card-sub <?php echo $late ? 'bsr-danger' : ''; ?>"><strong><?php esc_html_e( 'Gate:', 'bot-storm-radar' ); ?></strong>
					<?php
					/* translators: 1: number of probe requests, 2: number of requests from banned addresses */
					printf( esc_html__( '%1$d probes and %2$d requests from banned addresses refused in the last 24 hours.', 'bot-storm-radar' ), (int) $gate_probe, (int) $gate_ban );
					echo esc_html( $channel );
					?>
				</div>
				<div class="bsr-card-sub <?php echo BotStormRadar_Tick::is_late() ? 'bsr-danger' : ''; ?>"><strong><?php esc_html_e( 'Tick:', 'bot-storm-radar' ); ?></strong>
					<?php
					if ( (int) $tick['last_run'] > 0 ) {
						/* translators: 1: relative time, such as "5 mins ago", 2: what ran the tick, for example cron */
						printf( esc_html__( 'last ran %1$s (%2$s)', 'bot-storm-radar' ), esc_html( self::ago( (int) $tick['last_run'] ) ), esc_html( (string) $tick['source'] ) );
						if ( BotStormRadar_Tick::is_late() ) {
							echo ' ' . esc_html__( 'WP cron looks stalled; the guard runs the tick from front-end requests meanwhile.', 'bot-storm-radar' );
						}
						if ( 'apcu' === $backend ) {
							echo ' ' . esc_html__( 'On APCu the tick only runs inside the web server (a command-line cron cannot see these counters), so it rides on front-end requests when WP cron is disabled.', 'bot-storm-radar' );
						}
					} else {
						esc_html_e( 'never ran yet', 'bot-storm-radar' );
					}
					$next = wp_next_scheduled( BotStormRadar_Tick::HOOK );
					if ( $next ) {
						echo '<br />';
						/* translators: %s: relative time, such as "in 1 min" */
						printf( esc_html__( 'Next run scheduled %s.', 'bot-storm-radar' ), esc_html( self::ago( $next ) ) );
					}
					?>
				</div>
				<div class="bsr-card-sub"><strong><?php esc_html_e( 'Addresses:', 'bot-storm-radar' ); ?></strong>
					<?php
					$src  = BotStormRadar_Client_IP::source();
					$srcs = [ 'direct' => __( 'direct (no proxy)', 'bot-storm-radar' ), 'cloudflare' => __( 'behind Cloudflare', 'bot-storm-radar' ), 'cloudflare-forwarded' => __( 'behind Cloudflare without CF-Connecting-IP', 'bot-storm-radar' ), 'local-proxy' => __( 'behind a local proxy', 'bot-storm-radar' ), 'trusted-proxy' => __( 'behind a declared proxy', 'bot-storm-radar' ), 'legacy' => __( 'trusting all forwarding headers (insecure)', 'bot-storm-radar' ), 'none' => __( 'unknown', 'bot-storm-radar' ) ];
					/* translators: 1: how the request reached the site, for example "behind Cloudflare", 2: IP address */
					printf( esc_html__( 'this request %1$s, you are %2$s', 'bot-storm-radar' ), esc_html( $srcs[ $src ] ?? $src ), esc_html( (string) BotStormRadar_Client_IP::resolve() ) );
					if ( BotStormRadar_Client_IP::ip_rules_suspended() ) {
						echo ' <span class="bsr-danger">' . esc_html__( 'undeclared proxy detected, per-address metrics unreliable', 'bot-storm-radar' ) . '</span>';
					}
					?>
				</div>
				<?php if ( self::page_cache_counts_slow() ) : ?>
					<div class="bsr-card-sub bsr-danger"><?php esc_html_e( 'A page cache is installed (WP_CACHE is on) and slow requests still count toward error pressure. Set "Slow request" to 0 on the Settings tab.', 'bot-storm-radar' ); ?></div>
				<?php endif; ?>
				<div class="bsr-card-sub"><strong><?php esc_html_e( 'WooCommerce:', 'bot-storm-radar' ); ?></strong> <?php echo BotStormRadar_WooCommerce::active() ? esc_html__( 'module active', 'bot-storm-radar' ) : esc_html__( 'not present', 'bot-storm-radar' ); ?></div>
			</div>
			<?php self::render_cache_card(); ?>
			<?php endif; ?>
		</div>

		<h2><?php esc_html_e( 'Last 24 hours', 'bot-storm-radar' ); ?></h2>
		<?php self::render_chart( $rows, $opts ); ?>

		<div class="bsr-columns">
			<div>
				<h2><?php esc_html_e( 'Top classes, last hour', 'bot-storm-radar' ); ?></h2>
				<?php self::render_classes( $rows ); ?>
				<h2><?php esc_html_e( 'Good-bot claims, last 24 hours', 'bot-storm-radar' ); ?></h2>
				<?php self::render_bots( $rows, $source ); ?>
			</div>
			<div>
				<h2><?php esc_html_e( 'Top keys, last ten minutes', 'bot-storm-radar' ); ?></h2>
				<?php self::render_top_keys( $source ); ?>
			</div>
		</div>

		<h2><?php esc_html_e( 'Storm timeline', 'bot-storm-radar' ); ?></h2>
		<?php self::render_timeline( $state, $source ); ?>
		<?php
	}

	/**
	 * What the last page cache check found, in words (issue #86).
	 */
	public static function render_cache_card() {
		$last = BotStormRadar_Cache_Sampler::last();
		?>
		<div class="bsr-card">
			<div class="bsr-card-label"><?php esc_html_e( 'Page cache', 'bot-storm-radar' ); ?></div>
			<?php if ( BotStormRadar_Cache_Sampler::is_dismissed() ) : ?>
				<div class="bsr-card-sub"><?php esc_html_e( 'You marked this site as uncached on purpose, so the daily check does not run.', 'bot-storm-radar' ); ?></div>
				<p><a class="button button-small" href="<?php echo esc_url( self::action_url( 'cache_restore' ) ); ?>"><?php esc_html_e( 'Check daily again', 'bot-storm-radar' ); ?></a></p>
			<?php else : ?>
				<?php if ( $last ) : ?>
					<div class="bsr-cache-verdict"><?php echo esc_html( self::cache_verdict_label( (string) $last['verdict'] ) ); ?></div>
					<?php foreach ( self::cache_lines( $last ) as $line ) : ?>
						<div class="bsr-card-sub bsr-evidence <?php echo BotStormRadar_Cache_Check::FAULT === $line[0] ? 'bsr-danger' : ''; ?>"><?php echo esc_html( $line[1] ); ?></div>
					<?php endforeach; ?>
					<div class="bsr-card-sub"><?php /* translators: %s: relative time, such as "5 mins ago" */ printf( esc_html__( 'Checked %s.', 'bot-storm-radar' ), esc_html( self::ago( (int) $last['time'] ) ) ); ?></div>
				<?php else : ?>
					<?php if ( BotStormRadar_Cache_Sampler::daily_enabled() ) : ?>
						<div class="bsr-card-sub"><?php esc_html_e( 'Not checked yet. Once a day, a few public pages of this site are requested to see whether a cache answers them.', 'bot-storm-radar' ); ?></div>
					<?php else : ?>
						<div class="bsr-card-sub"><?php esc_html_e( 'Not checked yet. Check now requests a few public pages of this site to see whether a cache answers them. A daily check can be switched on under Settings.', 'bot-storm-radar' ); ?></div>
					<?php endif; ?>
				<?php endif; ?>
				<p class="bsr-cache-actions">
					<a class="button button-small" href="<?php echo esc_url( self::action_url( 'cache_check' ) ); ?>"><?php esc_html_e( 'Check now', 'bot-storm-radar' ); ?></a>
					<?php if ( $last && BotStormRadar_Cache_Sampler::daily_enabled() && BotStormRadar_Cache_Check::SITE_CACHED !== $last['verdict'] ) : ?>
						<a class="button button-small" href="<?php echo esc_url( self::action_url( 'cache_dismiss' ) ); ?>"><?php esc_html_e( 'Uncached on purpose, stop checking', 'bot-storm-radar' ); ?></a>
					<?php endif; ?>
				</p>
				<div class="bsr-card-sub bsr-muted"><?php esc_html_e( 'A check can take up to 40 seconds.', 'bot-storm-radar' ); ?></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * @param string $verdict
	 * @return string
	 */
	private static function cache_verdict_label( $verdict ) {
		$labels = [
			BotStormRadar_Cache_Check::SITE_CACHED         => __( 'Cached', 'bot-storm-radar' ),
			BotStormRadar_Cache_Check::SITE_PARTLY         => __( 'Partly cached', 'bot-storm-radar' ),
			BotStormRadar_Cache_Check::SITE_NOT_CACHED     => __( 'Not cached', 'bot-storm-radar' ),
			BotStormRadar_Cache_Check::SITE_COULD_NOT_TELL => __( 'Could not tell', 'bot-storm-radar' ),
		];
		return $labels[ $verdict ] ?? $labels[ BotStormRadar_Cache_Check::SITE_COULD_NOT_TELL ];
	}

	/**
	 * The findings of a check as sentences. Each states what was seen: from
	 * outside a cache, the cause of a miss cannot be proved.
	 *
	 * @param array $result BotStormRadar_Cache_Sampler::last()
	 * @return array List of [ severity, text ].
	 */
	private static function cache_lines( array $result ) {
		$lines = [];
		if ( BotStormRadar_Cache_Check::SITE_COULD_NOT_TELL !== $result['verdict'] && BotStormRadar_Cache_Check::SITE_NOT_CACHED !== $result['verdict'] ) {
			$lines[] = [ BotStormRadar_Cache_Check::INFO, __( 'Requests a cache answers do not reach this radar, so its numbers cover only what gets through.', 'bot-storm-radar' ) ];
		} elseif ( defined( 'WP_CACHE' ) && WP_CACHE ) {
			$lines[] = [ BotStormRadar_Cache_Check::INFO, __( 'A PHP page cache is switched on here (WP_CACHE). Not every one announces itself, so it may still be answering.', 'bot-storm-radar' ) ];
		}
		foreach ( (array) $result['findings'] as $finding ) {
			$pages   = self::cache_page_names( (array) $finding['pages'] );
			$cookies = implode( ', ', array_slice( (array) $finding['cookies'], 0, 8 ) );
			switch ( $finding['code'] ) {
				case BotStormRadar_Cache_Check::PAGE_NOT_STORED:
					/* translators: %s: list of pages, such as "home page, shop" */
					$text = sprintf( __( 'Not stored: %s. These pages ask caches to keep them, and a cache in front of the site did not. Check that a caching rule covers this host name and these paths.', 'bot-storm-radar' ), $pages );
					break;
				case BotStormRadar_Cache_Check::PAGE_COOKIE_BLOCKS:
					/* translators: 1: list of pages, 2: list of cookie names */
					$text = sprintf( __( 'Not cached, and sending cookies: %1$s. Cookies: %2$s. Many caches do not store a response that sets a cookie.', 'bot-storm-radar' ), $pages, $cookies );
					break;
				case 'cookie_leaves_cache':
					/* translators: 1: list of pages, 2: list of cookie names */
					$text = sprintf( __( 'Cached for a new visitor, but not for one holding the cookies this site hands out: %1$s. Cookies: %2$s. A visitor who picks them up may leave the cache on every page.', 'bot-storm-radar' ), $pages, $cookies );
					break;
				case BotStormRadar_Cache_Check::PAGE_ORIGIN_FORBIDS:
					/* translators: %s: list of pages */
					$text = sprintf( __( 'Uncached on purpose: %s. The site tells caches not to store these pages.', 'bot-storm-radar' ), $pages );
					break;
				case BotStormRadar_Cache_Check::PAGE_ORIGIN_SILENT:
					/* translators: %s: list of pages */
					$text = sprintf( __( 'Not asked to be cached: %s. A cache is present, and these pages do not ask it to keep them.', 'bot-storm-radar' ), $pages );
					break;
				case BotStormRadar_Cache_Check::PAGE_NO_SIGNAL:
					/* translators: %s: list of pages */
					$text = sprintf( __( 'No cache header on: %s. There may be no cache, or a request from this server may not pass through it.', 'bot-storm-radar' ), $pages );
					break;
				case BotStormRadar_Cache_Check::PAGE_NO_ANSWER:
					/* translators: %s: list of pages */
					$text = sprintf( __( 'No usable answer from: %s. A timeout, a refusal or a redirect says nothing about caching.', 'bot-storm-radar' ), $pages );
					break;
				case 'layer_not_storing':
					/* translators: 1: list of pages, 2: name of a cache, such as cloudflare */
					$text = sprintf( __( 'One cache answers these pages, but another is not storing them: %1$s. Not storing: %2$s. These visits still pass through that one to reach the cache that answers.', 'bot-storm-radar' ), $pages, implode( ', ', (array) ( $finding['layers'] ?? [] ) ) );
					break;
				case 'ttl_outlives_nonces':
					/* translators: %s: list of pages */
					$text = sprintf( __( 'Asking caches to keep nonces longer than 12 hours: %s. A page kept that long can carry an expired nonce, which can break forms and buttons for guests.', 'bot-storm-radar' ), $pages );
					break;
				default:
					continue 2;
			}
			$lines[] = [ (string) $finding['severity'], $text ];
		}
		return $lines;
	}

	/**
	 * @param array $kinds Sampled page kinds.
	 * @return string
	 */
	private static function cache_page_names( array $kinds ) {
		$names = [
			'home'     => __( 'home page', 'bot-storm-radar' ),
			'shop'     => __( 'shop', 'bot-storm-radar' ),
			'product'  => __( 'product', 'bot-storm-radar' ),
			'category' => __( 'category', 'bot-storm-radar' ),
			'post'     => __( 'post', 'bot-storm-radar' ),
		];
		$out   = [];
		foreach ( $kinds as $kind ) {
			$out[] = $names[ $kind ] ?? (string) $kind;
		}
		return implode( ', ', $out );
	}

	/**
	 * @param array $rows
	 * @param array $opts
	 */
	private static function render_chart( array $rows, array $opts ) {
		if ( empty( $rows ) ) {
			echo '<p class="description">' . esc_html__( 'Nothing recorded yet.', 'bot-storm-radar' ) . '</p>';
			return;
		}
		$w      = 1440;
		$h      = 160;
		$end    = BotStormRadar_Helpers::minute() - 1;
		$start  = $end - 1439;
		$max_ip = 1;
		foreach ( $rows as $r ) {
			$max_ip = max( $max_ip, (int) $r['ips'] );
		}
		$bars   = '';
		$points = [];
		foreach ( $rows as $m => $r ) {
			$x  = (int) $m - $start;
			if ( $x < 0 || $x >= $w ) {
				continue;
			}
			$bh = (int) round( ( (int) $r['ips'] / $max_ip ) * ( $h - 20 ) );
			if ( $bh > 0 ) {
				if ( empty( $r['incomplete'] ) ) {
					/* translators: 1: time of day, 2: number of distinct addresses, 3: number of requests, 4: storm score */
					$title = __( '%1$s: %2$d addresses, %3$d requests, score %4$d', 'bot-storm-radar' );
				} else {
					/* translators: 1: time of day, 2: number of distinct addresses, 3: number of requests, 4: storm score */
					$title = __( '%1$s: %2$d addresses, %3$d requests, score %4$d (incomplete)', 'bot-storm-radar' );
				}
				$title = sprintf( $title, wp_date( 'H:i', (int) $m * 60 ), (int) $r['ips'], (int) $r['total'], (int) $r['score'] );
				$bars .= sprintf( '<rect x="%d" y="%d" width="1" height="%d"><title>%s</title></rect>', $x, $h - $bh, $bh, esc_attr( $title ) );
			}
			$points[] = sprintf( '%d,%d', $x, $h - (int) round( ( (int) $r['score'] / 100 ) * ( $h - 20 ) ) );
		}
		$warn_y  = $h - (int) round( ( (int) $opts['warning_threshold'] / 100 ) * ( $h - 20 ) );
		$storm_y = $h - (int) round( ( (int) $opts['storm_threshold'] / 100 ) * ( $h - 20 ) );
		?>
		<div class="bsr-chart-wrap">
			<svg class="bsr-chart" viewBox="0 0 <?php echo (int) $w; ?> <?php echo (int) $h; ?>" preserveAspectRatio="none" role="img" aria-label="<?php esc_attr_e( 'Distinct addresses per minute (bars) and storm score (line) over the last 24 hours', 'bot-storm-radar' ); ?>">
				<g class="bsr-bars"><?php echo wp_kses( $bars, [ 'rect' => [ 'x' => true, 'y' => true, 'width' => true, 'height' => true ], 'title' => [] ] ); ?></g>
				<line class="bsr-warn" x1="0" x2="<?php echo (int) $w; ?>" y1="<?php echo (int) $warn_y; ?>" y2="<?php echo (int) $warn_y; ?>" />
				<line class="bsr-storm" x1="0" x2="<?php echo (int) $w; ?>" y1="<?php echo (int) $storm_y; ?>" y2="<?php echo (int) $storm_y; ?>" />
				<?php if ( count( $points ) > 1 ) : ?>
					<polyline class="bsr-score" points="<?php echo esc_attr( implode( ' ', $points ) ); ?>" />
				<?php endif; ?>
			</svg>
			<div class="bsr-chart-legend">
				<span class="bsr-legend-bars"><?php /* translators: %d: highest number of distinct addresses in one minute */ printf( esc_html__( 'distinct addresses per minute (max %d)', 'bot-storm-radar' ), (int) $max_ip ); ?></span>
				<span class="bsr-legend-score"><?php esc_html_e( 'storm score (0 to 100)', 'bot-storm-radar' ); ?></span>
				<span class="bsr-legend-lines"><?php esc_html_e( 'warning and storm thresholds', 'bot-storm-radar' ); ?></span>
				<span><?php /* translators: 1: start of the charted period, 2: end of the charted period, both as weekday and time */ printf( esc_html__( '%1$s to %2$s', 'bot-storm-radar' ), esc_html( wp_date( 'D H:i', $start * 60 ) ), esc_html( wp_date( 'D H:i', $end * 60 ) ) ); ?></span>
			</div>
		</div>
		<?php
	}

	/**
	 * @param array $rows
	 */
	private static function render_classes( array $rows ) {
		$sum   = [];
		$total = 0;
		foreach ( array_slice( $rows, -60, null, true ) as $r ) {
			foreach ( (array) ( $r['classes'] ?? [] ) as $c => $n ) {
				$sum[ $c ] = ( $sum[ $c ] ?? 0 ) + (int) $n;
				$total    += (int) $n;
			}
		}
		if ( empty( $sum ) ) {
			echo '<p class="description">' . esc_html__( 'Nothing recorded in the last hour.', 'bot-storm-radar' ) . '</p>';
			return;
		}
		arsort( $sum );
		echo '<table class="widefat striped bsr-table"><thead><tr><th>' . esc_html__( 'Class', 'bot-storm-radar' ) . '</th><th>' . esc_html__( 'Requests', 'bot-storm-radar' ) . '</th><th>' . esc_html__( 'Share', 'bot-storm-radar' ) . '</th></tr></thead><tbody>';
		foreach ( $sum as $c => $n ) {
			printf( '<tr><td>%s</td><td>%d</td><td>%s%%</td></tr>', esc_html( $c ), (int) $n, esc_html( (string) round( 100 * $n / max( 1, $total ) ) ) );
		}
		echo '</tbody></table>';
	}

	/**
	 * @param array  $rows
	 * @param string $source
	 */
	private static function render_bots( array $rows, $source = BotStormRadar_Sources::SITE ) {
		$sum = [];
		foreach ( $rows as $r ) {
			foreach ( (array) ( $r['bots'] ?? [] ) as $b => $set ) {
				foreach ( (array) $set as $v => $n ) {
					$sum[ $b ][ $v ] = ( $sum[ $b ][ $v ] ?? 0 ) + (int) $n;
				}
			}
		}
		$bots = BotStormRadar_Good_Bots::bots();
		echo '<table class="widefat striped bsr-table"><thead><tr><th>' . esc_html__( 'Claimed', 'bot-storm-radar' ) . '</th><th>' . esc_html__( 'Verified', 'bot-storm-radar' ) . '</th><th>' . esc_html__( 'Fake', 'bot-storm-radar' ) . '</th><th>' . esc_html__( 'Pending', 'bot-storm-radar' ) . '</th><th>' . esc_html__( 'Not checked', 'bot-storm-radar' ) . '</th></tr></thead><tbody>';
		foreach ( $bots as $name => $bot ) {
			printf( '<tr><td>%s</td><td>%d</td><td class="%s">%d</td><td>%d</td><td>%d</td></tr>', esc_html( $bot['label'] ), (int) ( $sum[ $name ]['verified'] ?? 0 ), ( (int) ( $sum[ $name ]['fake'] ?? 0 ) > 0 ? 'bsr-danger' : '' ), (int) ( $sum[ $name ]['fake'] ?? 0 ), (int) ( $sum[ $name ]['pending'] ?? 0 ), (int) ( $sum[ $name ]['unchecked'] ?? 0 ) );
		}
		echo '</tbody></table>';
		if ( ! BotStormRadar_Good_Bots::dns_enabled() ) {
			echo '<p class="description">' . esc_html__( 'The DNS check of search bots is off (Settings, Search bot check): claims other than DuckDuckBot are counted as not checked, and those addresses are never banned.', 'bot-storm-radar' ) . '</p>';
		}
		if ( BotStormRadar_Sources::SITE !== $source ) {
			return; // The verification queue and verdicts below are the site's.
		}
		$pending = BotStormRadar_Good_Bots::pending_count();
		if ( $pending > 0 ) {
			/* translators: %d: number of addresses */
			echo '<p class="description">' . esc_html( sprintf( __( '%d addresses queued for DNS verification (up to 20 per minute).', 'bot-storm-radar' ), $pending ) ) . '</p>';
		}
		$recent = BotStormRadar_Good_Bots::recent();
		if ( $recent ) {
			echo '<p class="description">' . esc_html__( 'Recent verdicts:', 'bot-storm-radar' ) . ' ';
			$parts = [];
			foreach ( array_slice( $recent, 0, 10, true ) as $ip => $r ) {
				$parts[] = sprintf( '%s %s (%s)', $ip, $bots[ $r['bot'] ]['label'] ?? $r['bot'], $r['v'] );
			}
			echo esc_html( implode( ', ', $parts ) ) . '</p>';
		}
	}

	/**
	 * @param string $source
	 */
	private static function render_top_keys( $source = BotStormRadar_Sources::SITE ) {
		$rows = BotStormRadar_Storage::minutes_last( 10, null, $source );
		$out  = [ 'ips' => [], 'nets' => [], 'uas' => [] ];
		foreach ( $rows as $r ) {
			foreach ( [ 'ips', 'nets' ] as $kind ) {
				foreach ( (array) ( $r['hot'][ $kind ] ?? [] ) as $k => $n ) {
					$out[ $kind ][ $k ] = ( $out[ $kind ][ $k ] ?? 0 ) + (int) $n;
				}
			}
			foreach ( (array) ( $r['ua_top'] ?? [] ) as $pair ) {
				if ( is_array( $pair ) && isset( $pair[0], $pair[1] ) ) {
					$out['uas'][ (string) $pair[0] ] = ( $out['uas'][ (string) $pair[0] ] ?? 0 ) + (int) $pair[1];
				}
			}
		}
		$titles = [ 'ips' => __( 'Addresses with 10 or more requests in a minute', 'bot-storm-radar' ), 'nets' => __( 'Networks (/24, /48) with 20 or more requests in a minute', 'bot-storm-radar' ), 'uas' => __( 'Busiest user agents', 'bot-storm-radar' ) ];
		foreach ( $out as $kind => $list ) {
			echo '<h3>' . esc_html( $titles[ $kind ] ) . '</h3>';
			if ( empty( $list ) ) {
				echo '<p class="description">' . esc_html__( 'None.', 'bot-storm-radar' ) . '</p>';
				continue;
			}
			arsort( $list );
			echo '<table class="widefat striped bsr-table"><tbody>';
			foreach ( array_slice( $list, 0, 15, true ) as $k => $n ) {
				printf( '<tr><td class="bsr-key">%s</td><td class="bsr-num">%d</td></tr>', esc_html( (string) $k ), (int) $n );
			}
			echo '</tbody></table>';
		}
	}

	/**
	 * @param array  $state
	 * @param string $source
	 */
	private static function render_timeline( array $state, $source = BotStormRadar_Sources::SITE ) {
		$labels = self::state_labels();
		if ( is_array( $state['last_storm'] ) ) {
			$ls = $state['last_storm'];
			/* translators: 1: start date and time, 2: end date and time, 3: peak storm score, 4: number of distinct addresses, 5: number of requests, 6: number of the highest rung */
			printf( '<p><strong>%s</strong> %s</p>', esc_html__( 'Last storm:', 'bot-storm-radar' ), esc_html( sprintf( __( 'from %1$s to %2$s, peak score %3$d with %4$d addresses and %5$d requests in one minute, highest rung %6$d.', 'bot-storm-radar' ), wp_date( 'Y-m-d H:i', (int) $ls['started'] ), wp_date( 'Y-m-d H:i', (int) ( $ls['ended'] ?? time() ) ), (int) $ls['peak_score'], (int) $ls['peak_ips'], (int) $ls['peak_total'], (int) ( $ls['max_rung'] ?? 0 ) ) ) );
		}
		$log = BotStormRadar_Storage::transitions( 50, $source );
		if ( empty( $log ) ) {
			echo '<p class="description">' . esc_html__( 'No transitions yet.', 'bot-storm-radar' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped bsr-table"><thead><tr><th>' . esc_html__( 'When', 'bot-storm-radar' ) . '</th><th>' . esc_html__( 'Transition', 'bot-storm-radar' ) . '</th><th>' . esc_html__( 'Why', 'bot-storm-radar' ) . '</th></tr></thead><tbody>';
		foreach ( $log as $t ) {
			if ( ! empty( $t['burst'] ) || ! empty( $t['overflow'] ) || ! empty( $t['mail'] ) ) {
				if ( ! empty( $t['mail'] ) ) {
					$pill = empty( $t['trial'] ) ? __( 'Mail', 'bot-storm-radar' ) : __( 'Mail (trial)', 'bot-storm-radar' );
				} else {
					$pill = empty( $t['overflow'] ) ? __( '5xx burst', 'bot-storm-radar' ) : __( 'Counters full', 'bot-storm-radar' );
				}
				printf(
					'<tr><td class="bsr-nowrap">%s</td><td class="bsr-nowrap"><span class="bsr-pill bsr-pill-burst">%s</span></td><td>%s</td></tr>',
					esc_html( wp_date( 'Y-m-d H:i', (int) $t['at'] ) ),
					esc_html( $pill ),
					esc_html( (string) $t['explanation'] )
				);
				continue;
			}
			printf(
				'<tr><td class="bsr-nowrap">%s</td><td class="bsr-nowrap"><span class="bsr-pill bsr-pill-%s">%s</span> → <span class="bsr-pill bsr-pill-%s">%s</span></td><td>%s</td></tr>',
				esc_html( wp_date( 'Y-m-d H:i', (int) $t['at'] ) ),
				esc_attr( $t['from'] ),
				esc_html( $labels[ $t['from'] ] ?? $t['from'] ),
				esc_attr( $t['to'] ),
				esc_html( $labels[ $t['to'] ] ?? $t['to'] ),
				esc_html( (string) $t['explanation'] )
			);
		}
		echo '</tbody></table>';
	}

	// ── Dashboard widget ────────────────────────────────────────────

	public static function add_dashboard_widget() {
		if ( current_user_can( self::CAP ) ) {
			wp_add_dashboard_widget( 'botstormradar_dashboard_widget', __( 'Bot Storm Radar', 'bot-storm-radar' ), [ __CLASS__, 'render_dashboard_widget' ] );
		}
	}

	public static function render_dashboard_widget() {
		$state  = BotStormRadar_Storm::get_state();
		$labels = self::state_labels();
		$rows   = BotStormRadar_Storage::minutes_last( 1 );
		$last   = $rows ? end( $rows ) : null;
		/* translators: %s: relative time, such as "5 mins ago" */
		printf( '<p class="bsr-widget-state bsr-state-%1$s"><strong>%2$s</strong> <span>%3$s</span></p>', esc_attr( $state['state'] ), esc_html( $labels[ $state['state'] ] ?? $state['state'] ), esc_html( sprintf( __( 'since %s', 'bot-storm-radar' ), self::ago( (int) $state['since'] ) ) ) );
		if ( $last ) {
			/* translators: 1: storm score, 2: number of requests, 3: number of distinct addresses */
			printf( '<p>%s</p>', esc_html( sprintf( __( 'Last minute: score %1$d, %2$d requests from %3$d addresses.', 'bot-storm-radar' ), (int) $last['score'], (int) $last['total'], (int) $last['ips'] ) ) );
			if ( ! empty( $last['incomplete'] ) ) {
				echo '<p class="bsr-danger">' . esc_html__( 'That minute is incomplete: the counter store was full.', 'bot-storm-radar' ) . '</p>';
			}
		}
		if ( is_array( $state['last_storm'] ) ) {
			$ls = $state['last_storm'];
			/* translators: 1: date and time the storm started, 2: peak storm score, 3: number of distinct addresses */
			printf( '<p>%s</p>', esc_html( sprintf( __( 'Last storm: %1$s, peak score %2$d, %3$d addresses in one minute.', 'bot-storm-radar' ), wp_date( 'Y-m-d H:i', (int) $ls['started'] ), (int) $ls['peak_score'], (int) $ls['peak_ips'] ) ) );
		} else {
			echo '<p>' . esc_html__( 'No storm recorded yet.', 'bot-storm-radar' ) . '</p>';
		}
		if ( 'transient' === BotStormRadar_Counters::backend() ) {
			echo '<p class="bsr-danger">' . esc_html__( 'Counters are on the transient fallback (database). A persistent object cache or APCu is recommended.', 'bot-storm-radar' ) . '</p>';
		}
		foreach ( array_keys( BotStormRadar_Sources::log_sources() ) as $id ) {
			$st   = BotStormRadar_Storm::get_state( $id );
			$lr   = BotStormRadar_Sources::log_state( $id );
			$late = self::ingest_is_late( $lr );
			printf(
				'<p class="bsr-widget-source bsr-state-%1$s"><a href="%2$s">%3$s</a> <strong>%4$s</strong> <span>%5$s</span>%6$s</p>',
				esc_attr( $st['state'] ),
				esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&source=' . rawurlencode( $id ) ) ),
				esc_html( BotStormRadar_Sources::label( $id ) ),
				esc_html( $labels[ $st['state'] ] ?? $st['state'] ),
				/* translators: %s: relative time, such as "5 mins ago" */
				esc_html( sprintf( __( 'since %s', 'bot-storm-radar' ), self::ago( (int) $st['since'] ) ) ),
				/* translators: %s: time span, such as "5 mins" */
				$late ? ' <span class="bsr-danger">' . esc_html( sprintf( __( 'log not read for %s', 'bot-storm-radar' ), human_time_diff( (int) $lr['last_run'], time() ) ) ) . '</span>' : ''
			);
		}
		printf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ), esc_html__( 'Open the radar', 'bot-storm-radar' ) );
	}

	// ── Log sources ─────────────────────────────────────────────────

	/**
	 * The card that replaces Status for a log source: its files, the last
	 * ingest, the alert recipients, and per-source resets.
	 *
	 * @param string $source
	 */
	private static function render_log_card( $source ) {
		$def   = BotStormRadar_Sources::log_sources()[ $source ] ?? [];
		$lr    = BotStormRadar_Sources::log_state( $source );
		$stats = (array) $lr['stats'];
		$late  = self::ingest_is_late( $lr );
		$extra = [ 'tab' => 'radar', 'source' => $source ];
		?>
		<div class="bsr-card">
			<div class="bsr-card-label"><?php esc_html_e( 'Log reader', 'bot-storm-radar' ); ?></div>
			<div class="bsr-card-sub"><strong><?php esc_html_e( 'Files:', 'bot-storm-radar' ); ?></strong> <span class="bsr-key"><?php echo esc_html( implode( ', ', (array) ( $def['logs'] ?? [] ) ) ); ?></span> (<?php echo esc_html( (string) ( $def['profile'] ?? '' ) ); ?>)</div>
			<div class="bsr-card-sub <?php echo $late ? 'bsr-danger' : ''; ?>"><strong><?php esc_html_e( 'Ingest:', 'bot-storm-radar' ); ?></strong>
				<?php
				if ( (int) $lr['last_run'] > 0 ) {
					/* translators: %s: relative time, such as "5 mins ago" */
					printf( esc_html__( 'last ran %s', 'bot-storm-radar' ), esc_html( self::ago( (int) $lr['last_run'] ) ) );
					if ( isset( $stats['lines'] ) ) {
						echo '<br />';
						/* translators: 1: log lines read, 2: minutes stored, 3: late lines, 4: unparsed lines, 5: refused requests */
						printf( esc_html__( '%1$d lines, %2$d minutes, %3$d late, %4$d unparsed, %5$d refused', 'bot-storm-radar' ), (int) $stats['lines'], (int) ( $stats['minutes'] ?? 0 ), (int) ( $stats['late'] ?? 0 ), (int) ( $stats['bad'] ?? 0 ), (int) ( $stats['refused'] ?? 0 ) );
					}
					if ( ! empty( $stats['events'] ) ) {
						$ev = [];
						foreach ( (array) $stats['events'] as $path => $e ) {
							$ev[] = basename( (string) $path ) . ' ' . $e;
						}
						echo ', ' . esc_html( implode( ', ', $ev ) );
					}
					if ( $late ) {
						echo ' ' . esc_html__( 'The log has not been read for more than five minutes; check the system timer that runs wp bot-storm-radar ingest.', 'bot-storm-radar' );
					}
				} else {
					esc_html_e( 'never ran yet', 'bot-storm-radar' );
				}
				?>
			</div>
			<div class="bsr-card-sub"><strong><?php esc_html_e( 'Alerts:', 'bot-storm-radar' ); ?></strong>
				<?php
				$to = BotStormRadar_Sources::alert_recipients( $source );
				echo esc_html( empty( $to ) ? __( 'no recipients', 'bot-storm-radar' ) : implode( ', ', $to ) );
				if ( '' === (string) ( $def['alert_to'] ?? '' ) ) {
					echo ' ' . esc_html__( '(the site\'s recipients)', 'bot-storm-radar' );
				}
				if ( ! BotStormRadar_Sources::alerts_ready( $source ) ) {
					echo '. ' . esc_html__( 'Mailing starts once the baseline holds one full day; transitions are logged meanwhile.', 'bot-storm-radar' );
				}
				?>
			</div>
			<div class="bsr-card-sub">
				<a href="<?php echo esc_url( self::action_url( 'reset_state', $extra ) ); ?>"><?php esc_html_e( 'Reset state to calm', 'bot-storm-radar' ); ?></a> |
				<a href="<?php echo esc_url( self::action_url( 'reset_baseline', $extra ) ); ?>" data-botstormradar-confirm="<?php echo esc_attr__( 'Forget this source\'s learned baseline and start the seven-day learning period again?', 'bot-storm-radar' ); ?>"><?php esc_html_e( 'Reset the baseline', 'bot-storm-radar' ); ?></a>
			</div>
		</div>
		<?php
	}

	/**
	 * Read-only list of log sources on the Settings tab. Sources are defined
	 * with WP-CLI, never from this screen.
	 */
	// ── Bans tab ────────────────────────────────────────────────────

	/**
	 * Bans in force and recently ended, would-be bans (observe mode), and
	 * search-bot claims waiting for verification.
	 */
	private static function render_bans() {
		$mode    = BotStormRadar_Trips::settings()['mode'];
		$rows    = BotStormRadar_Bans::listing( 7 );
		$active  = array_filter( $rows, function ( $r ) {
			return $r['active'];
		} );
		$would   = BotStormRadar_Bans::would_bans();
		$pending = BotStormRadar_Trips::pending();
		$hand    = (int) get_option( BotStormRadar_Bans::HAND_UNBANS_OPTION, 0 );
		$fmt     = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<p class="bsr-intro">
			<?php
			echo 'enforce' === $mode
				? esc_html__( 'Address bans are enforced: an address that trips is refused by the gate until its ban ends or you unban it.', 'bot-storm-radar' )
				: esc_html__( 'Address bans only observe: nobody is refused. The would-be bans below show what enforce mode would have done; switch it on in Settings, Address bans, once they look right for this site.', 'bot-storm-radar' );
			echo ' ';
			/* translators: 1: bans in force, 2: would-be bans, 3: addresses waiting for a search-bot check, 4: bans lifted by hand */
			printf( esc_html__( '%1$d in force, %2$d would-be, %3$d waiting for a search-bot check, %4$d unbanned by hand so far.', 'bot-storm-radar' ), count( $active ), count( $would ), count( $pending ), (int) $hand );
			?>
		</p>
		<?php // github-build-only:start. ?>
		<?php BotStormRadar_Provider_Report::render_panel(); ?>
		<?php // github-build-only:end. ?>

		<h2><?php esc_html_e( 'Bans', 'bot-storm-radar' ); ?></h2>
		<?php if ( empty( $rows ) ) : ?>
			<p><?php esc_html_e( 'No ban in the last seven days.', 'bot-storm-radar' ); ?></p>
		<?php else : ?>
			<div class="bsr-table-wrap"><table class="widefat striped bsr-bans-table">
				<thead><tr>
					<th><?php esc_html_e( 'Address', 'bot-storm-radar' ); ?></th>
					<th><?php esc_html_e( 'Reason', 'bot-storm-radar' ); ?></th>
					<th><?php esc_html_e( 'Trips', 'bot-storm-radar' ); ?></th>
					<th><?php esc_html_e( 'Since', 'bot-storm-radar' ); ?></th>
					<th><?php esc_html_e( 'Until', 'bot-storm-radar' ); ?></th>
					<th><?php esc_html_e( 'Evidence', 'bot-storm-radar' ); ?></th>
					<th></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<?php $single = ( false !== strpos( $r['ip_text'], ':' ) ? 128 : 32 ) === (int) $r['prefix_len']; ?>
					<tr class="<?php echo $r['active'] ? '' : 'bsr-muted'; ?>">
						<td><code><?php echo esc_html( $r['ip_text'] . ( $single ? '' : '/' . (int) $r['prefix_len'] ) ); ?></code></td>
						<td><?php echo esc_html( self::reason_label( (string) $r['reason'] ) ); ?><br /><small><?php echo esc_html( 'gate' === $r['origin'] ? __( 'tripped in the gate', 'bot-storm-radar' ) : __( 'tripped in the radar', 'bot-storm-radar' ) ); ?></small></td>
						<td><?php echo (int) $r['trips']; ?></td>
						<td><?php echo esc_html( wp_date( $fmt, (int) $r['created_at'] ) ); ?></td>
						<td>
							<?php
							if ( (int) $r['unbanned_at'] > 0 ) {
								$who = get_userdata( (int) $r['unbanned_by'] );
								/* translators: 1: relative time, such as "5 mins ago", 2: display name of the user */
								echo esc_html( sprintf( __( 'unbanned %1$s by %2$s', 'bot-storm-radar' ), self::ago( (int) $r['unbanned_at'] ), $who ? $who->display_name : __( 'the system', 'bot-storm-radar' ) ) );
							} elseif ( $r['active'] ) {
								echo esc_html( self::ago( (int) $r['expires_at'] ) );
							} else {
								/* translators: %s: relative time, such as "5 mins ago" */
								echo esc_html( sprintf( __( 'ended %s', 'bot-storm-radar' ), self::ago( (int) $r['expires_at'] ) ) );
							}
							?>
						</td>
						<td><?php self::render_evidence( is_array( $r['evidence'] ) ? $r['evidence'] : [] ); ?></td>
						<td>
							<?php if ( $r['active'] ) : ?>
								<a class="button button-small" href="<?php echo esc_url( self::action_url( 'unban', [ 'ip' => $r['ip_text'], 'prefix' => (int) $r['prefix_len'] ] ) ); ?>"><?php esc_html_e( 'Unban', 'bot-storm-radar' ); ?></a>
							<?php endif; ?>
							<?php // github-build-only:start. ?>
							<?php BotStormRadar_AbuseIPDB::render_cell( BotStormRadar_AbuseIPDB::from_ban( $r ), 'ban' ); ?>
							<?php BotStormRadar_Provider_Report::render_link( BotStormRadar_AbuseIPDB::from_ban( $r ), 'ban' ); ?>
							<?php // github-build-only:end. ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
			<p class="description"><?php esc_html_e( 'Shown: bans in force and those that ended in the last seven days. To keep an address from ever being banned, add it to Settings, Never ban.', 'bot-storm-radar' ); ?></p>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Would-be bans', 'bot-storm-radar' ); ?></h2>
		<?php if ( empty( $would ) ) : ?>
			<p><?php esc_html_e( 'None recorded.', 'bot-storm-radar' ); ?></p>
		<?php else : ?>
			<div class="bsr-table-wrap"><table class="widefat striped bsr-bans-table">
				<thead><tr>
					<th><?php esc_html_e( 'Address', 'bot-storm-radar' ); ?></th>
					<th><?php esc_html_e( 'Reason', 'bot-storm-radar' ); ?></th>
					<th><?php esc_html_e( 'Times', 'bot-storm-radar' ); ?></th>
					<th><?php esc_html_e( 'First', 'bot-storm-radar' ); ?></th>
					<th><?php esc_html_e( 'Last', 'bot-storm-radar' ); ?></th>
					<th><?php esc_html_e( 'Evidence', 'bot-storm-radar' ); ?></th>
					<?php // github-build-only:start. ?>
					<th></th>
					<?php // github-build-only:end. ?>
				</tr></thead>
				<tbody>
				<?php foreach ( $would as $ip => $w ) : ?>
					<tr>
						<td><code><?php echo esc_html( (string) $ip ); ?></code></td>
						<td><?php echo esc_html( self::reason_label( (string) $w['reason'] ) ); ?></td>
						<td><?php echo (int) $w['count']; ?></td>
						<td><?php echo esc_html( wp_date( $fmt, (int) $w['first'] ) ); ?></td>
						<td><?php echo esc_html( wp_date( $fmt, (int) $w['last'] ) ); ?></td>
						<td><?php self::render_evidence( (array) $w['evidence'] ); ?></td>
						<?php // github-build-only:start. ?>
						<td>
							<?php BotStormRadar_AbuseIPDB::render_cell( BotStormRadar_AbuseIPDB::from_would( (string) $ip, $w ), 'would' ); ?>
							<?php BotStormRadar_Provider_Report::render_link( BotStormRadar_AbuseIPDB::from_would( (string) $ip, $w ), 'would' ); ?>
						</td>
						<?php // github-build-only:end. ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
			<p><a class="button" href="<?php echo esc_url( self::action_url( 'clear_would' ) ); ?>"><?php esc_html_e( 'Clear this list', 'bot-storm-radar' ); ?></a></p>
		<?php endif; ?>

		<?php if ( ! empty( $pending ) ) : ?>
			<h2><?php esc_html_e( 'Waiting for a search-bot check', 'bot-storm-radar' ); ?></h2>
			<?php if ( BotStormRadar_Good_Bots::dns_enabled() ) : ?>
				<p class="description"><?php esc_html_e( 'These addresses tripped while claiming to be a search engine. They are checked by reverse and forward DNS on the next minute tick; a real crawler is let go, a fake one is banned (or listed above in observe mode).', 'bot-storm-radar' ); ?></p>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'These addresses tripped while claiming to be a search engine. The DNS check of search bots is off (Settings, Search bot check), so they are not banned and drop off this list after a day. Switched on, the check runs on the next minute tick.', 'bot-storm-radar' ); ?></p>
			<?php endif; ?>
			<div class="bsr-table-wrap"><table class="widefat striped bsr-bans-table">
				<thead><tr>
					<th><?php esc_html_e( 'Address', 'bot-storm-radar' ); ?></th>
					<th><?php esc_html_e( 'Claims to be', 'bot-storm-radar' ); ?></th>
					<th><?php esc_html_e( 'Reason', 'bot-storm-radar' ); ?></th>
					<th><?php esc_html_e( 'Since', 'bot-storm-radar' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $pending as $ip => $p ) : ?>
					<tr>
						<td><code><?php echo esc_html( (string) $ip ); ?></code></td>
						<td><?php echo esc_html( (string) ( BotStormRadar_Good_Bots::bots()[ $p['claim'] ]['label'] ?? $p['claim'] ) ); ?></td>
						<td><?php echo esc_html( self::reason_label( (string) $p['reason'] ) ); ?></td>
						<td><?php echo esc_html( self::ago( (int) $p['at'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
		<?php endif; ?>
		<?php
	}

	/**
	 * @param string $reason
	 * @return string
	 */
	private static function reason_label( $reason ) {
		$labels = [
			'probe' => __( 'scanner probes', 'bot-storm-radar' ),
			'404'   => __( 'many missing pages', 'bot-storm-radar' ),
		];
		return $labels[ $reason ] ?? $reason;
	}

	/**
	 * Bounded evidence as a compact list.
	 *
	 * @param array $ev
	 */
	private static function render_evidence( array $ev ) {
		if ( empty( $ev ) ) {
			echo '&ndash;';
			return;
		}
		$parts = [];
		foreach ( $ev as $k => $v ) {
			$parts[] = '<strong>' . esc_html( str_replace( '_', ' ', (string) $k ) ) . '</strong> ' . esc_html( is_array( $v ) ? implode( ', ', array_map( 'strval', $v ) ) : (string) $v );
		}
		echo '<small class="bsr-evidence">' . wp_kses( implode( '<br />', $parts ), [ 'strong' => [], 'br' => [] ] ) . '</small>';
	}

	// github-build-only:start.
	/**
	 * Settings tab: how the gate is loaded, and early protection on or off.
	 */
	private static function render_gate_section() {
		BotStormRadar_State::remove_legacy();
		$g    = BotStormRadar_Gate_Install::status();
		$e    = BotStormRadar_Gate_Early::status();
		$err  = get_transient( 'botstormradar_gate_early_error' );
		$left = BotStormRadar_State::left_behind();
		?>
		<h2><?php esc_html_e( 'Gate', 'bot-storm-radar' ); ?></h2>
		<p><?php esc_html_e( 'The gate answers requests from banned addresses before the rest of the site loads. The must-use plugin loads it before other plugins; early protection loads it before WordPress itself, so it also costs no database connection and keeps working while the database is down.', 'bot-storm-radar' ); ?></p>
		<table class="widefat striped bsr-gate-table" style="max-width:900px">
			<tbody>
				<tr><th><?php esc_html_e( 'Gate copy', 'bot-storm-radar' ); ?></th><td><?php echo $g['gate_present'] ? esc_html( $g['gate'] ) : '<span class="bsr-danger">' . esc_html__( 'missing: deactivate and activate the plugin to write it again', 'bot-storm-radar' ) . '</span>'; ?></td></tr>
				<tr><th><?php esc_html_e( 'Probe refusal', 'bot-storm-radar' ); ?></th><td><?php echo BotStormRadar_Helpers::opt( 'probe_refusal', 1 ) ? esc_html__( 'on: probes get 403 before WordPress loads (Probes section above)', 'bot-storm-radar' ) : esc_html__( 'off', 'bot-storm-radar' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Address bans', 'bot-storm-radar' ); ?></th><td><?php echo 'enforce' === BotStormRadar_Helpers::opt( 'ban_mode', 'observe' ) ? esc_html__( 'enforce: addresses that trip are refused for a while (Address bans above)', 'bot-storm-radar' ) : esc_html__( 'observe only: trips are listed as would-be bans, nobody is refused', 'bot-storm-radar' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Must-use plugin', 'bot-storm-radar' ); ?></th><td><?php echo $g['mu_plugin'] ? esc_html__( 'installed', 'bot-storm-radar' ) : '<span class="bsr-danger">' . esc_html__( 'missing: the folder wp-content/mu-plugins may not be writable', 'bot-storm-radar' ) . '</span>'; ?></td></tr>
				<?php if ( $g['disabled'] ) : ?>
					<tr><th><?php esc_html_e( 'Switched off', 'bot-storm-radar' ); ?></th><td class="bsr-danger"><?php esc_html_e( 'A file named "disabled" in the data directory stops the gate. Delete it, or deactivate and activate the plugin, to switch the gate back on.', 'bot-storm-radar' ); ?></td></tr>
				<?php endif; ?>
				<?php if ( $left ) : ?>
					<tr><th><?php esc_html_e( 'Previous data directory', 'bot-storm-radar' ); ?></th><td>
						<?php
						/* translators: %s: path of a directory */
						echo esc_html( sprintf( __( '%s holds only the old gate loader, switched off. It is kept while a server setting may still point at it and is removed by itself after that.', 'bot-storm-radar' ), $left['from'] ) );
						if ( $left['seen'] >= $left['at'] + BotStormRadar_State::legacy_wait() ) {
							/* translators: %s: path of a file */
							echo ' <span class="bsr-danger">' . esc_html( sprintf( __( 'Something still loads that old loader on every request, most likely a line in wp-config.php. Change the line to %s, or the gate only starts with the must-use plugin.', 'bot-storm-radar' ), $e['loader'] ) ) . '</span>';
						}
						?>
					</td></tr>
				<?php endif; ?>
				<tr><th><?php esc_html_e( 'Early protection', 'bot-storm-radar' ); ?></th><td>
					<?php
					if ( '' === $e['method'] ) {
						esc_html_e( 'Not available on this server (it runs neither PHP-FPM with per-directory ini files nor Apache mod_php). The line for wp-config.php in the README does the same job.', 'bot-storm-radar' );
					} elseif ( '' !== $e['conflict'] ) {
						/* translators: %s: path of the file that is loaded first */
						echo '<span class="bsr-danger">' . esc_html( sprintf( __( 'Not possible: another file is already loaded first (%s), probably a firewall plugin. Bot Storm Radar never replaces or chains it; the gate stays on the must-use plugin.', 'bot-storm-radar' ), $e['conflict'] ) ) . '</span>';
					} elseif ( $e['enabled'] ) {
						$labels = [
							'early'   => __( 'on, and the last check saw the gate run before WordPress', 'bot-storm-radar' ),
							'mu'      => __( 'written, but the last check still saw the gate run from the must-use plugin', 'bot-storm-radar' ),
							'pending' => __( 'written, not checked yet', 'bot-storm-radar' ),
							'none'    => __( 'written, but the last check did not see the gate at all', 'bot-storm-radar' ),
						];
						$res = (string) $e['result'];
						echo esc_html( $labels[ $res ] ?? $res );
						if ( $e['checked'] ) {
							/* translators: %s: relative time, such as "5 mins ago" */
							echo ' ' . esc_html( sprintf( __( '(checked %s)', 'bot-storm-radar' ), self::ago( $e['checked'] ) ) );
						}
					} else {
						esc_html_e( 'off', 'bot-storm-radar' );
					}
					?>
				</td></tr>
				<?php if ( '' !== $e['method'] ) : ?>
					<tr><th><?php esc_html_e( 'How', 'bot-storm-radar' ); ?></th><td>
						<?php
						if ( 'user_ini' === $e['method'] ) {
							/* translators: 1: path of the file that holds the line, 2: number of seconds */
							echo esc_html( sprintf( __( 'An auto_prepend_file line in %1$s. PHP re-reads that file every %2$d seconds on this server, so switching on or off can take that long to apply.', 'bot-storm-radar' ), $e['target'], $e['cache_ttl'] ) );
						} else {
							/* translators: %s: path of the file that holds the line */
							echo esc_html( sprintf( __( 'A php_value auto_prepend_file line in %s. Apache applies it on the next request.', 'bot-storm-radar' ), $e['target'] ) );
						}
						?>
					</td></tr>
				<?php endif; ?>
				<?php $gi = BotStormRadar_Gate_Install::install_status(); ?>
				<?php if ( BOTSTORMRADAR_VERSION === $gi['version'] && ! $gi['ok'] ) : ?>
					<tr><th><?php esc_html_e( 'Installation', 'bot-storm-radar' ); ?></th><td class="bsr-danger">
						<?php
						/* translators: 1: the reason, 2: number of attempts, 3: relative time */
						echo esc_html( sprintf( __( 'Failed: %1$s. Attempts: %2$d, last %3$s. Tried again every few minutes.', 'bot-storm-radar' ), $gi['error'], $gi['attempts'], self::ago( $gi['at'] ) ) );
						?>
					</td></tr>
				<?php endif; ?>
				<?php if ( $err ) : ?>
					<tr><th><?php esc_html_e( 'Last error', 'bot-storm-radar' ); ?></th><td class="bsr-danger"><?php echo esc_html( (string) $err ); ?></td></tr>
				<?php endif; ?>
			</tbody>
		</table>
		<?php if ( '' !== $e['method'] && '' === $e['conflict'] ) : ?>
			<p class="description"><?php esc_html_e( 'The gate loader is a small PHP file in the uploads folder. If your host or a security scanner deletes PHP files there, leave early protection off: PHP stops every request when the file it is told to load first is missing. The must-use plugin has no such risk, it checks that the loader exists.', 'bot-storm-radar' ); ?></p>
		<?php endif; ?>
		<p>
			<?php if ( '' !== $e['method'] && '' === $e['conflict'] && ! $e['enabled'] && $g['gate_present'] ) : ?>
				<a class="button button-primary" href="<?php echo esc_url( self::action_url( 'early_on' ) ); ?>"><?php esc_html_e( 'Enable early protection', 'bot-storm-radar' ); ?></a>
			<?php endif; ?>
			<?php if ( $e['enabled'] ) : ?>
				<a class="button" href="<?php echo esc_url( self::action_url( 'early_check' ) ); ?>"><?php esc_html_e( 'Check again', 'bot-storm-radar' ); ?></a>
				<a class="button" href="<?php echo esc_url( self::action_url( 'early_off' ) ); ?>"><?php esc_html_e( 'Disable early protection', 'bot-storm-radar' ); ?></a>
			<?php endif; ?>
		</p>
		<?php
	}
	// github-build-only:end.

	private static function render_log_sources_table() {
		$all = BotStormRadar_Sources::log_sources();
		echo '<h2>' . esc_html__( 'Log sources', 'bot-storm-radar' ) . '</h2>';
		if ( empty( $all ) ) {
			echo '<p class="description">' . esc_html__( 'None. Traffic that never reaches WordPress (another application on the server, requests answered by a page cache) can be read from the web-server access log with wp bot-storm-radar source add.', 'bot-storm-radar' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped bsr-table"><thead><tr><th>' . esc_html__( 'Source', 'bot-storm-radar' ) . '</th><th>' . esc_html__( 'Profile', 'bot-storm-radar' ) . '</th><th>' . esc_html__( 'Files', 'bot-storm-radar' ) . '</th><th>' . esc_html__( 'Alert recipients', 'bot-storm-radar' ) . '</th></tr></thead><tbody>';
		foreach ( $all as $id => $def ) {
			printf(
				'<tr><td><a href="%1$s">%2$s</a> <code>%3$s</code></td><td>%4$s</td><td class="bsr-key">%5$s</td><td>%6$s</td></tr>',
				esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&source=' . rawurlencode( $id ) ) ),
				esc_html( BotStormRadar_Sources::label( $id ) ),
				esc_html( $id ),
				esc_html( (string) ( $def['profile'] ?? '' ) ),
				esc_html( implode( ', ', (array) ( $def['logs'] ?? [] ) ) ),
				esc_html( implode( ', ', BotStormRadar_Sources::alert_recipients( $id ) ) )
			);
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Add, change or remove sources with wp bot-storm-radar source add and source remove.', 'bot-storm-radar' ) . '</p>';
	}

	/**
	 * A page-cache drop-in is active and slow requests still count. Behind a
	 * page cache PHP mostly sees cache misses, so "slow" measures the cache.
	 *
	 * @return bool
	 */
	private static function page_cache_counts_slow() {
		return defined( 'WP_CACHE' ) && WP_CACHE && (int) BotStormRadar_Helpers::opt( 'slow_request_ms', 2000 ) > 0;
	}

	/**
	 * @param array $lr BotStormRadar_Sources::log_state()
	 * @return bool
	 */
	private static function ingest_is_late( array $lr ) {
		return (int) $lr['last_run'] > 0 && ( time() - (int) $lr['last_run'] ) > 300;
	}

	// ── Small helpers ───────────────────────────────────────────────

	private static function state_labels() {
		return [
			'calm'    => __( 'Calm', 'bot-storm-radar' ),
			'warning' => __( 'Warning', 'bot-storm-radar' ),
			'storm'   => __( 'Storm', 'bot-storm-radar' ),
			'cooling' => __( 'Cooling', 'bot-storm-radar' ),
		];
	}

	/**
	 * @param array $b
	 * @return string
	 */
	private static function baseline_sentence( array $b ) {
		if ( empty( $b['days'] ) ) {
			return __( 'Learning: no full day recorded yet. Until then the minimum-addresses setting is the reference volume.', 'bot-storm-radar' );
		}
		/* translators: %s: asset ratio */
		$asset = null === ( $b['asset_median'] ?? null ) ? __( 'asset ratio not yet measurable', 'bot-storm-radar' ) : sprintf( __( 'normal asset ratio %s', 'bot-storm-radar' ), BotStormRadar_Metrics::fmt( $b['asset_median'] ) );
		if ( 'learned' === ( $b['status'] ?? '' ) ) {
			/* translators: 1: number of days, 2: median, 3: 90th percentile, 4: asset ratio part of the sentence */
			return sprintf( __( 'Learned over %1$d days: median %2$s distinct addresses per minute (90th percentile %3$s), %4$s.', 'bot-storm-radar' ), (int) $b['days'], BotStormRadar_Metrics::fmt( $b['ips_median'], 0 ), BotStormRadar_Metrics::fmt( $b['ips_p90'], 0 ), $asset );
		}
		/* translators: 1: number of days, 2: median, 3: 90th percentile, 4: asset ratio part of the sentence */
		return sprintf( __( 'Learning, %1$d of 7 days: so far median %2$s distinct addresses per minute (90th percentile %3$s), %4$s.', 'bot-storm-radar' ), (int) $b['days'], BotStormRadar_Metrics::fmt( $b['ips_median'], 0 ), BotStormRadar_Metrics::fmt( $b['ips_p90'], 0 ), $asset );
	}

	/**
	 * @param mixed $v
	 * @param int   $d
	 * @return string
	 */
	private static function fmt_or_dash( $v, $d = 2 ) {
		return null === $v ? __( 'not learned yet', 'bot-storm-radar' ) : BotStormRadar_Metrics::fmt( $v, $d );
	}

	/**
	 * Say how old the state is when the latest minutes are incomplete. An incomplete minute (counter store full) does not move the state, so the state shown was last judged from the newest complete minute.
	 *
	 * @param array $rows Minute rows by minute number, oldest first.
	 * @return string The sentence, or '' when the latest minute is complete or there are no rows.
	 */
	public static function state_freshness( array $rows ) {
		if ( empty( $rows ) ) {
			return '';
		}
		$last = end( $rows );
		if ( empty( $last['incomplete'] ) ) {
			return '';
		}
		$complete = 0;
		$waiting  = 0;
		foreach ( array_reverse( $rows, true ) as $m => $row ) {
			if ( empty( $row['incomplete'] ) ) {
				$complete = (int) $m;
				break;
			}
			++$waiting;
		}
		if ( 0 === $complete ) {
			return __( 'No complete minute in the last 24 hours: the counter store was full in every one of them, so this state has not been judged again in that time.', 'bot-storm-radar' );
		}
		return sprintf(
			/* translators: 1: time of day, 2: relative time, such as "5 mins ago", 3: number of minutes */
			_n(
				'Last judged from the minute at %1$s (%2$s). The %3$d minute since then is incomplete and does not move the state.',
				'Last judged from the minute at %1$s (%2$s). The %3$d minutes since then are incomplete and do not move the state.',
				$waiting,
				'bot-storm-radar'
			),
			wp_date( get_option( 'time_format' ), $complete * 60 ),
			self::ago( $complete * 60 + 60 ),
			$waiting
		);
	}

	/**
	 * @param int $ts
	 * @return string
	 */
	private static function ago( $ts ) {
		$ts = (int) $ts;
		if ( $ts <= 0 ) {
			return __( 'never', 'bot-storm-radar' );
		}
		$now = time();
		if ( $ts > $now ) {
			/* translators: %s: time span, such as "5 mins" */
			return sprintf( __( 'in %s', 'bot-storm-radar' ), human_time_diff( $now, $ts ) );
		}
		/* translators: %s: time span, such as "5 mins" */
		return sprintf( __( '%s ago', 'bot-storm-radar' ), human_time_diff( $ts, $now ) );
	}

	private static function css() {
		return '
.bsr-header{display:flex;align-items:center;gap:12px;margin:12px 0 8px}
.bsr-header-icon{font-size:40px;width:40px;height:40px;color:#2271b1}
.bsr-header h1{margin:0;padding:0;line-height:1.2}
.bsr-version{color:#646970;font-size:12px}
.bsr-intro{max-width:900px;color:#3c434a;margin:8px 0 16px}
.bsr-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin:16px 0}
.bsr-card{background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:12px 14px}
.bsr-card-label{text-transform:uppercase;font-size:11px;letter-spacing:.04em;color:#646970;margin-bottom:6px}
.bsr-card-sub{color:#3c434a;font-size:13px;margin:3px 0}
.bsr-big{font-size:32px;font-weight:600;line-height:1.1;margin:2px 0 6px}
.bsr-big small{font-size:13px;font-weight:400;color:#646970}
.bsr-state-name{font-size:28px;font-weight:700;line-height:1.1;margin:2px 0 6px}
.bsr-state-calm .bsr-state-name{color:#00a32a}
.bsr-state-warning .bsr-state-name{color:#dba617}
.bsr-state-storm .bsr-state-name{color:#d63638}
.bsr-state-cooling .bsr-state-name{color:#2271b1}
.bsr-cache-verdict{font-size:20px;font-weight:600;line-height:1.2;margin:2px 0 6px}
.bsr-cache-actions .button{white-space:normal;height:auto;margin:0 4px 4px 0}
.bsr-danger{color:#d63638}.bsr-muted{opacity:.6}.bsr-evidence{word-break:break-word}.bsr-table-wrap{overflow-x:auto;max-width:100%}.bsr-bans-table code{white-space:nowrap}.bsr-bans-table td{vertical-align:top}
.bsr-baseline{font-style:italic}
.bsr-list{list-style:disc;margin-left:20px}.bsr-report{background:#fff;border:1px solid #c3c4c7;padding:8px 12px;max-width:900px;max-height:420px;overflow:auto;font-size:12px}
.bsr-wrap input[type=number].small-text{width:6em}
.bsr-chart-wrap{background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:10px}
.bsr-chart{width:100%;height:180px;display:block}
.bsr-bars rect{fill:#a7c7e7}
.bsr-score{fill:none;stroke:#d63638;stroke-width:1.5;vector-effect:non-scaling-stroke}
.bsr-warn{stroke:#dba617;stroke-width:1;stroke-dasharray:4 4;vector-effect:non-scaling-stroke}
.bsr-storm{stroke:#d63638;stroke-width:1;stroke-dasharray:4 4;vector-effect:non-scaling-stroke}
.bsr-chart-legend{display:flex;gap:18px;flex-wrap:wrap;font-size:12px;color:#646970;margin-top:6px}
.bsr-legend-bars::before{content:"";display:inline-block;width:10px;height:10px;background:#a7c7e7;margin-right:4px}
.bsr-legend-score::before{content:"";display:inline-block;width:14px;height:2px;background:#d63638;margin-right:4px;vertical-align:middle}
.bsr-legend-lines::before{content:"";display:inline-block;width:14px;border-top:1px dashed #dba617;margin-right:4px;vertical-align:middle}
.bsr-columns{display:grid;grid-template-columns:1fr 1fr;gap:24px}
@media (max-width:1100px){.bsr-columns{grid-template-columns:1fr}}
.bsr-table{margin-bottom:12px}
.bsr-table .bsr-key{font-family:monospace;font-size:12px;word-break:break-all}
.bsr-table .bsr-num{text-align:right;width:80px}
.bsr-nowrap{white-space:nowrap}
.bsr-pill{display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;color:#fff;background:#646970}
.bsr-pill-calm{background:#00a32a}.bsr-pill-warning{background:#dba617}.bsr-pill-storm{background:#d63638}.bsr-pill-cooling{background:#2271b1}.bsr-pill-burst{background:#b32d2e}
.bsr-widget-state strong{font-size:18px}
.bsr-sources{margin:8px 0 0}.bsr-sources a.current{font-weight:600}
.bsr-widget-source.bsr-state-calm strong{color:#00a32a}.bsr-widget-source.bsr-state-warning strong{color:#dba617}.bsr-widget-source.bsr-state-storm strong{color:#d63638}.bsr-widget-source.bsr-state-cooling strong{color:#2271b1}
.bsr-widget-state.bsr-state-calm strong{color:#00a32a}.bsr-widget-state.bsr-state-warning strong{color:#dba617}.bsr-widget-state.bsr-state-storm strong{color:#d63638}.bsr-widget-state.bsr-state-cooling strong{color:#2271b1}
';
	}
}
