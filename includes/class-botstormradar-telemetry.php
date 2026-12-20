<?php
/**
 * Opt-in usage reports (#134).
 *
 * Nothing is sent, and nothing is collected for a report, until an
 * administrator has said yes. A report is keyed by a random install ID made
 * at consent, never by the site address, and holds versions, environment
 * facts, the detection settings, the counts of the last 24 hours and one
 * summary per finished storm. Aggregate numbers only: never a visitor
 * address, a network, a user-agent string, a URL or path, an email, a cookie
 * name, a source name or a log path.
 *
 * Sent once a day from the plugin's daily cron hook, never from a visitor's
 * request. Withdrawing consent stops the reports and deletes the install ID
 * and the queued summaries; "delete my data" also asks the receiver to remove
 * everything it holds for that ID.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BotStormRadar_Telemetry {

	const ENDPOINT    = 'https://prowoos.com/wp-json/prowoos-telemetry/v1/report';
	const PLUGIN_SLUG = 'bot-storm-radar';

	/**
	 * install_id, consent_at, last_sent, last_cron, last_ok, last_code,
	 * last_error, hand_unbans, delete_pending, delete_tries, delete_last,
	 * delete_gave_up. Not autoloaded.
	 */
	const STATUS_OPTION = 'botstormradar_telemetry';

	/**
	 * Summaries of finished storms waiting for the next report, oldest first.
	 */
	const QUEUE_OPTION = 'botstormradar_telemetry_storms';
	const QUEUE_CAP    = 50;

	/**
	 * The receiver takes 16 KB; a summary is about 700 bytes.
	 */
	const SEND_STORMS = 12;
	const MAX_BYTES   = 15000;

	/**
	 * The daily hook can fire again soon after a reschedule.
	 */
	const MIN_AGE = 72000;

	/**
	 * Name of the lock around a send, a deletion and its daily retry. It is a
	 * row in the plugin's lock table on every counter backend, see lock().
	 */
	const SEND_LOCK = 'telemetry_send';

	/**
	 * The service's privacy policy, linked where the question is asked.
	 */
	const POLICY_URL = 'https://prowoos.com/en/privacy-policy/';

	/**
	 * The plugin's own request classes, as BotStormRadar_Classifier ships them.
	 */
	const CLASSES = array( 'html', 'search', 'rest', 'xmlrpc', 'login', 'register', 'comment', 'admin-ajax', 'wc-ajax', 'checkout', 'cart', 'asset', '404', 'special', 'revision', 'probe', 'other' );

	/** Daily tries for a deletion the receiver has not confirmed, then it is dropped. */
	const DELETE_TRIES = 30;

	/**
	 * Minute rows are kept for 25 hours.
	 */
	const MAX_ROWS = 1500;

	/**
	 * Whether apply_consent() ran, so set_consent() can tell that a hook did it.
	 *
	 * @var bool
	 */
	private static $applied = false;

	/**
	 * Where lock() took the lock: the lock table, or the counter backend.
	 *
	 * @var bool
	 */
	private static $lock_in_table = true;

	public static function init() {
		add_action( 'botstormradar_storm_ended', array( __CLASS__, 'storm_ended' ), 10, 2 );
		add_action( BotStormRadar_Client_IP::CRON_HOOK, array( __CLASS__, 'daily' ), 70, 0 );
		add_action( 'update_option_' . Bot_Storm_Radar::OPTION_KEY, array( __CLASS__, 'settings_changed' ), 10, 2 );
		// A site whose options row does not exist yet (a subsite after network
		// activation) saves through add_option().
		add_action( 'add_option_' . Bot_Storm_Radar::OPTION_KEY, array( __CLASS__, 'settings_added' ), 10, 2 );
	}

	// ── Consent ─────────────────────────────────────────────────────

	/**
	 * @param mixed $value
	 * @return string '' (never asked), 'yes' or 'no'.
	 */
	public static function normalize_consent( $value ) {
		return in_array( $value, array( 'yes', 'no' ), true ) ? $value : '';
	}

	/**
	 * @return string '' (never asked), 'yes' or 'no'.
	 */
	public static function consent() {
		return self::normalize_consent( BotStormRadar_Helpers::opt( 'telemetry_consent', '' ) );
	}

	/**
	 * @return bool
	 */
	public static function enabled() {
		return 'yes' === self::consent();
	}

	/**
	 * Record the administrator's answer. The install ID follows in
	 * settings_changed(), which also sees an answer saved with the settings form.
	 *
	 * @param bool $yes
	 */
	public static function set_consent( $yes ) {
		// The settings as they are in the database now, not as this process
		// loaded them: another save may have happened meanwhile.
		self::fresh();
		$stored                    = get_option( Bot_Storm_Radar::OPTION_KEY, array() );
		$opts                      = wp_parse_args( is_array( $stored ) ? $stored : array(), Bot_Storm_Radar::get_default_options() );
		$was                       = self::normalize_consent( $opts['telemetry_consent'] );
		$opts['telemetry_consent'] = $yes ? 'yes' : 'no';
		self::$applied             = false;
		update_option( Bot_Storm_Radar::OPTION_KEY, $opts );
		BotStormRadar_Helpers::flush_options();
		if ( ! self::$applied ) {
			// The stored value did not change, so no hook ran.
			self::apply_consent( $opts['telemetry_consent'], 'yes' === $was );
		}
	}

	/**
	 * Read the answer and the status from the database again. A long cron or
	 * WP-CLI process holds the copy it loaded at its start, and the
	 * administrator may have said no, or asked for a deletion, since then.
	 */
	private static function fresh() {
		foreach ( array( 'alloptions', 'notoptions', Bot_Storm_Radar::OPTION_KEY, self::STATUS_OPTION, self::QUEUE_OPTION ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
		BotStormRadar_Helpers::flush_options();
	}

	/**
	 * Consent is yes and the install ID is missing (the status option was
	 * lost or damaged): make a new ID, and the reported time starts now.
	 */
	public static function ensure_id() {
		self::fresh();
		if ( self::enabled() ) {
			self::apply_consent( 'yes', true );
		}
	}

	/**
	 * @param mixed $old
	 * @param mixed $new
	 */
	public static function settings_changed( $old, $new ) {
		self::apply_consent( self::normalize_consent( is_array( $new ) ? ( $new['telemetry_consent'] ?? '' ) : '' ), 'yes' === self::normalize_consent( is_array( $old ) ? ( $old['telemetry_consent'] ?? '' ) : '' ) );
	}

	/**
	 * @param string $option
	 * @param mixed  $value
	 */
	public static function settings_added( $option, $value ) {
		self::apply_consent( self::normalize_consent( is_array( $value ) ? ( $value['telemetry_consent'] ?? '' ) : '' ), false );
	}

	/**
	 * Yes makes the install ID; anything else deletes it and the queued
	 * summaries, so a later yes starts under a new ID with nothing carried over.
	 *
	 * @param string $consent
	 * @param bool   $was_yes Whether the answer was yes before. A yes that
	 *                        follows anything else always starts a new ID,
	 *                        also when an old one is still stored.
	 */
	private static function apply_consent( $consent, $was_yes ) {
		self::$applied = true;
		$status        = self::status();
		if ( 'yes' === $consent ) {
			if ( $was_yes && '' === $status['install_id'] ) {
				// The ID went missing. Before a new one is made, the answer is
				// read once more: it may have just become a no.
				self::fresh();
				if ( ! self::enabled() ) {
					return;
				}
			}
			if ( ! $was_yes || '' === $status['install_id'] ) {
				// The count of bans lifted by hand starts at consent, and so does
				// everything else a report covers.
				self::save_status(
					array(
						'install_id'     => bin2hex( random_bytes( 16 ) ),
						'consent_at'     => time(),
						'last_sent'      => 0,
						'last_cron'      => 0,
						'last_ok'        => 0,
						'last_code'      => 0,
						'last_error'     => '',
						'hand_unbans'    => (int) get_option( BotStormRadar_Bans::HAND_UNBANS_OPTION, 0 ),
						'delete_gave_up' => 0,
					)
				);
				if ( ! $was_yes ) {
					delete_option( self::QUEUE_OPTION );
				}
			} elseif ( (int) $status['consent_at'] <= 0 ) {
				// A yes given under 0.8.0, which kept no time for it: the
				// reported time starts now.
				self::save_status( array( 'consent_at' => time() ) );
				delete_option( self::QUEUE_OPTION );
			}
			return;
		}
		if ( '' !== $status['install_id'] ) {
			self::save_status(
				array(
					'install_id' => '',
					'consent_at' => 0,
					'last_sent'  => 0,
					'last_cron'  => 0,
					'last_ok'    => 0,
					'last_code'  => 0,
					'last_error' => '',
				)
			);
		}
		delete_option( self::QUEUE_OPTION );
	}

	// ── Status ──────────────────────────────────────────────────────

	/**
	 * @return array install_id, consent_at, last_sent, last_cron, last_ok, last_code, last_error, hand_unbans, delete_pending, delete_tries, delete_last, delete_gave_up
	 */
	public static function status() {
		// Never this process's cached copy: another request may have written it.
		wp_cache_delete( self::STATUS_OPTION, 'options' );
		$s               = get_option( self::STATUS_OPTION, array() );
		$s               = wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'install_id'     => '',
				'consent_at'     => 0,
				'last_sent'      => 0,
				'last_cron'      => 0,
				'last_ok'        => 0,
				'last_code'      => 0,
				'last_error'     => '',
				'hand_unbans'    => 0,
				'delete_pending' => '',
				'delete_tries'   => 0,
				'delete_last'    => 0,
				'delete_gave_up' => 0,
			)
		);
		$s['install_id'] = is_string( $s['install_id'] ) && preg_match( '/^[a-f0-9]{32}$/', $s['install_id'] ) ? $s['install_id'] : '';
		// Usually one ID; several, comma-separated, when a later deletion failed
		// while an earlier one was still waiting. Each takes a yes and a Delete
		// my data by an administrator, so the list stays short by itself.
		$s['delete_pending'] = is_string( $s['delete_pending'] ) && preg_match( '/^[a-f0-9]{32}(,[a-f0-9]{32})*$/', $s['delete_pending'] ) ? $s['delete_pending'] : '';
		return $s;
	}

	/**
	 * @param array $changes
	 */
	private static function save_status( array $changes ) {
		update_option( self::STATUS_OPTION, array_merge( self::status(), $changes ), false );
	}

	/**
	 * @return string 32 hex characters, or '' without consent.
	 */
	public static function install_id() {
		return self::enabled() ? self::status()['install_id'] : '';
	}

	// ── Storm summaries ─────────────────────────────────────────────

	/**
	 * @return array[] Oldest first.
	 */
	public static function queue() {
		wp_cache_delete( self::QUEUE_OPTION, 'options' );
		$q = get_option( self::QUEUE_OPTION, array() );
		return is_array( $q ) ? array_values( $q ) : array();
	}

	/**
	 * A storm went back to calm: keep its summary for the next report.
	 *
	 * @param array  $storm  The finished storm (BotStormRadar_Storm, `last_storm`).
	 * @param string $source
	 */
	public static function storm_ended( $storm, $source = BotStormRadar_Sources::SITE ) {
		if ( ! is_array( $storm ) || BotStormRadar_Sources::REPLAY === $source ) {
			return;
		}
		self::ensure_id();
		if ( ! self::enabled() ) {
			return;
		}
		// A storm that began before the yes is not reported.
		if ( (int) ( $storm['started_minute'] ?? 0 ) * 60 < (int) self::status()['consent_at'] ) {
			return;
		}
		$queue   = self::queue();
		$queue[] = self::summarize( $storm, (string) $source );
		update_option( self::QUEUE_OPTION, array_slice( $queue, -self::QUEUE_CAP ), false );
	}

	/**
	 * One storm in numbers, from its stored minute rows and transitions.
	 * Scalars and one level of scalar lists only: the receiver drops anything
	 * nested deeper.
	 *
	 * @param array      $storm
	 * @param string     $source
	 * @param array|null $opts
	 * @return array
	 */
	public static function summarize( array $storm, $source = BotStormRadar_Sources::SITE, $opts = null ) {
		$opts    = null === $opts ? BotStormRadar_Helpers::get_options() : $opts;
		$started = (int) ( $storm['started_minute'] ?? 0 );
		$ended   = max( $started, (int) ( $storm['ended_minute'] ?? $started ) );
		$peak_m  = (int) ( $storm['peak_minute'] ?? $started );
		$span    = $ended - $started + 1;
		$rows    = BotStormRadar_Storage::minutes_last( min( $span, self::MAX_ROWS ), $ended, $source );

		// Where the storm proper stopped, and how often cooling fell back into it.
		$cooled     = 0;
		$retriggers = 0;
		foreach ( BotStormRadar_Storage::transitions( BotStormRadar_Storage::TRANSITIONS_CAP, $source ) as $t ) {
			$m = (int) ( $t['minute'] ?? 0 );
			if ( $m < $started || $m > $ended ) {
				continue;
			}
			if ( ( $t['from'] ?? '' ) === ( $t['to'] ?? '' ) ) {
				continue; // An entry that changed no state (5xx burst, counter store full).
			}
			if ( 'cooling' === ( $t['to'] ?? '' ) ) {
				$cooled = max( $cooled, $m );
			} elseif ( 'cooling' === ( $t['from'] ?? '' ) && 'storm' === ( $t['to'] ?? '' ) ) {
				++$retriggers;
			}
		}

		$sum     = array(
			'total'      => 0,
			'err5'       => 0,
			'slow'       => 0,
			'refused'    => 0,
			'gate_probe' => 0,
			'gate_ban'   => 0,
		);
		$classes = array();
		$bots    = array(
			'verified'  => 0,
			'fake'      => 0,
			'pending'   => 0,
			'unchecked' => 0,
		);
		foreach ( $rows as $row ) {
			foreach ( array_keys( $sum ) as $k ) {
				$sum[ $k ] += (int) ( $row[ $k ] ?? 0 );
			}
			foreach ( (array) ( $row['classes'] ?? array() ) as $c => $n ) {
				$c             = self::class_name( $c );
				$classes[ $c ] = ( $classes[ $c ] ?? 0 ) + (int) $n;
			}
			foreach ( (array) ( $row['bots'] ?? array() ) as $set ) {
				foreach ( array_keys( $bots ) as $k ) {
					$bots[ $k ] += (int) ( $set[ $k ] ?? 0 );
				}
			}
		}
		arsort( $classes );

		$first    = $rows[ $started ] ?? null;
		$storm_t  = (int) ( $opts['storm_threshold'] ?? 60 );
		$ep_t     = (float) ( $opts['error_pressure_storm'] ?? 0.5 );
		$ep_alone = is_array( $first ) && (int) ( $first['score'] ?? 0 ) < $storm_t && $ep_t > 0 && (float) ( $first['ep'] ?? 0 ) >= $ep_t;

		return array(
			'kind'          => BotStormRadar_Sources::SITE === $source ? 'site' : 'log',
			'start'         => gmdate( 'Y-m-d\TH:i\Z', $started * 60 ),
			'minutes'       => $ended - $started,
			'storm_minutes' => ( $cooled > 0 ? $cooled : $ended ) - $started,
			'to_peak'       => max( 0, $peak_m - $started ),
			'retriggers'    => $retriggers,
			'max_rung'      => (int) ( $storm['max_rung'] ?? 0 ),
			'ban_mode'      => 'enforce' === ( $opts['ban_mode'] ?? '' ) ? 'enforce' : 'observe',
			'ep_alone'      => $ep_alone,
			'rows'          => count( $rows ),
			'truncated'     => $span > self::MAX_ROWS,
			'peak'          => self::peak( $storm, $rows[ $peak_m ] ?? null ),
			'sum'           => $sum,
			// All of them: the names are the plugin's own fixed list.
			'classes'       => $classes,
			'bots'          => $bots,
		);
	}

	/**
	 * The peak minute's numbers. Flat: each signal's contribution sits beside
	 * the metrics as `t_<signal>`.
	 *
	 * @param array      $storm
	 * @param array|null $row   The stored row of the peak minute, when it is still kept.
	 * @return array
	 */
	private static function peak( array $storm, $row ) {
		$peak = array(
			'score' => (int) ( $storm['peak_score'] ?? 0 ),
			'ips'   => (int) ( $storm['peak_ips'] ?? 0 ),
			'total' => (int) ( $storm['peak_total'] ?? 0 ),
		);
		if ( ! is_array( $row ) ) {
			return $peak;
		}
		foreach ( array( 'nets', 'uas', 'html_ips', 'beacon_ips' ) as $k ) {
			$peak[ $k ] = (int) ( $row[ $k ] ?? 0 );
		}
		foreach ( array( 'shr', 'ua_even', 'ep', 'conc', 'vol', 'gate' ) as $k ) {
			$peak[ $k ] = round( (float) ( $row[ $k ] ?? 0 ), 4 );
		}
		// Null when no address was served HTML in that minute.
		$peak['asset_ratio'] = isset( $row['asset_ratio'] ) ? round( (float) $row['asset_ratio'], 4 ) : -1;
		$top                 = (string) ( $row['top_class'] ?? '' );
		$peak['top_class']   = '' === $top ? '' : self::class_name( $top );
		foreach ( array_keys( BotStormRadar_Metrics::WEIGHTS ) as $name ) {
			$peak[ 't_' . $name ] = round( (float) ( $row['terms'][ $name ] ?? 0 ), 4 );
		}
		return $peak;
	}

	// ── Report ──────────────────────────────────────────────────────

	/**
	 * Plain-language list of what a report holds (admin screen and command line).
	 *
	 * @return string[]
	 */
	public static function fields() {
		return array(
			__( 'A random install ID, made when you say yes (never your site address or name), and the plugin\'s name', 'bot-storm-radar' ),
			__( 'Versions: this plugin, WordPress and PHP, and which build of the plugin runs', 'bot-storm-radar' ),
			__( 'Environment: where the counters live, and whether an object cache, a page cache, WooCommerce, multisite or a declared proxy is present; whether an undeclared proxy is suspected; how many log sources there are; the last page cache verdict', 'bot-storm-radar' ),
			__( 'Detection settings: thresholds and timing, the limits and length of address bans, the ban mode, probe refusal, whether the address list downloads, the search bot check and the daily page cache check are on, and the learned baseline', 'bot-storm-radar' ),
			__( 'Counts since the last report that arrived, a day at most and never from before your yes: minutes recorded, requests, warning and storm minutes, 5xx and slow responses, requests refused by the web server and by the gate, bans and would-be bans (each counted up to 200), how many hours the counts cover and how many storm summaries follow; also the bans lifted by hand since then, which is not cut to a day', 'bot-storm-radar' ),
			__( 'For each storm that started and finished after your yes: whether it was seen on the site or in a log, when it started (to the minute), how long it lasted in storm and until calm, how long it took to peak, its peak minute in numbers (score; how many distinct addresses, networks and user-agent strings, as counts; how many addresses loaded pages and how many ran the beacon; requests; the ratios; volume against the baseline and the volume gate; each signal\'s share; the request class the concentration signal points at (the busiest among search, login, REST, cart, checkout, missing pages and the like, never ordinary pages or assets)), totals over the storm, requests per request class (a class added by your own code counts as "other"), search-bot claims by outcome, and how it ended (highest rung, ban mode, whether error pressure alone triggered it, re-triggers, how many minute rows the summary is built from and whether it was cut short)', 'bot-storm-radar' ),
		);
	}

	/**
	 * Build the report. Keys are fixed and reviewed; add nothing here that
	 * could identify a site, a visitor or a person.
	 *
	 * @param int|null $now
	 * @return array
	 */
	public static function payload( $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$opts   = BotStormRadar_Helpers::get_options();
		$status = self::status();

		$settings = array();
		foreach ( array( 'warning_threshold', 'storm_threshold', 'min_distinct_ips', 'slow_request_ms', 'warning_minutes', 'storm_minutes', 'warning_clear_minutes', 'storm_hold_minutes', 'cooling_hold_minutes', 'trip_probe_count', 'trip_404_count', 'trip_ban_minutes' ) as $k ) {
			$settings[ $k ] = (int) ( $opts[ $k ] ?? 0 );
		}
		foreach ( array( 'error_pressure_storm', 'spike_factor' ) as $k ) {
			$settings[ $k ] = (float) ( $opts[ $k ] ?? 0 );
		}
		foreach ( array( 'probe_refusal', 'list_updates', 'bot_dns', 'cache_check_daily' ) as $k ) {
			$settings[ $k ] = ! empty( $opts[ $k ] );
		}
		$settings['ban_mode'] = 'enforce' === ( $opts['ban_mode'] ?? '' ) ? 'enforce' : 'observe';

		$b     = BotStormRadar_Baseline::effective();
		$cache = BotStormRadar_Cache_Sampler::last();

		// The window ends now and starts at the last report, a day back at most,
		// and never before the yes.
		$since   = max( $now - DAY_IN_SECONDS, (int) $status['last_ok'], (int) $status['consent_at'] );
		$minutes = (int) max( 0, min( 1440, ceil( ( $now - $since ) / 60 ) ) );
		$counts  = array(
			'minutes'         => 0,
			'requests'        => 0,
			'warning_minutes' => 0,
			'storm_minutes'   => 0,
			'err5'            => 0,
			'slow'            => 0,
			'refused'         => 0,
			'gate_probe'      => 0,
			'gate_ban'        => 0,
		);
		$rows    = $minutes > 0 ? BotStormRadar_Storage::minutes_last( $minutes, BotStormRadar_Helpers::minute( $now ) - 1 ) : array();
		foreach ( $rows as $m => $row ) {
			// Whole minutes inside the window only: the minute that holds the
			// yes began before it and is left out.
			if ( (int) $m * 60 < $since ) {
				continue;
			}
			++$counts['minutes'];
			$counts['requests'] += (int) ( $row['total'] ?? 0 );
			// An incomplete minute never moved the state, so it is no warning or storm minute.
			$score = empty( $row['incomplete'] ) ? (int) ( $row['score'] ?? 0 ) : 0;
			if ( $score >= $settings['storm_threshold'] ) {
				++$counts['storm_minutes'];
			} elseif ( $score >= $settings['warning_threshold'] ) {
				++$counts['warning_minutes'];
			}
			foreach ( array( 'err5', 'slow', 'refused', 'gate_probe', 'gate_ban' ) as $k ) {
				$counts[ $k ] += (int) ( $row[ $k ] ?? 0 );
			}
		}
		$counts['bans'] = 0;
		foreach ( BotStormRadar_Bans::listing( 1, 200, $now ) as $ban ) {
			if ( (int) ( $ban['created_at'] ?? 0 ) >= $since ) {
				++$counts['bans'];
			}
		}
		$counts['would_bans'] = 0;
		foreach ( BotStormRadar_Bans::would_bans() as $would ) {
			if ( (int) ( $would['last'] ?? 0 ) >= $since ) {
				++$counts['would_bans'];
			}
		}
		$counts['hand_unbans'] = max( 0, (int) get_option( BotStormRadar_Bans::HAND_UNBANS_OPTION, 0 ) - (int) $status['hand_unbans'] );

		$storms           = array_slice( self::queue(), 0, self::SEND_STORMS );
		$counts['storms'] = count( $storms );

		return array(
			'wp_version'   => (string) get_bloginfo( 'version' ),
			'php_version'  => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'build'        => defined( 'BOTSTORMRADAR_EARLY_GATE' ) ? 'github' : 'wporg',
			'env'          => array(
				'backend'         => (string) BotStormRadar_Counters::backend(),
				'object_cache'    => (bool) wp_using_ext_object_cache(),
				'page_cache'      => defined( 'WP_CACHE' ) && WP_CACHE,
				'woocommerce'     => class_exists( 'WooCommerce' ),
				'multisite'       => is_multisite(),
				'trusted_proxies' => '' !== trim( (string) ( $opts['trusted_proxies'] ?? '' ) ),
				'proxy_suspect'   => (bool) BotStormRadar_Client_IP::ip_rules_suspended(),
				'log_sources'     => count( BotStormRadar_Sources::log_sources() ),
				'cache_verdict'   => is_array( $cache ) ? sanitize_key( (string) ( $cache['verdict'] ?? '' ) ) : '',
			),
			'settings'     => $settings,
			'baseline'     => array(
				'ips_median' => null === ( $b['ips_median'] ?? null ) ? -1 : round( (float) $b['ips_median'], 1 ),
				'ips_p90'    => null === ( $b['ips_p90'] ?? null ) ? -1 : round( (float) $b['ips_p90'], 1 ),
				'learned'    => 'learned' === ( $b['status'] ?? '' ),
			),
			'counts_hours' => round( $minutes / 60, 1 ),
			'counts'       => $counts,
			'storms'       => $storms,
		);
	}

	/**
	 * The request body, small enough for the receiver: storm summaries that do
	 * not fit wait for the next report.
	 *
	 * @param int|null $now
	 * @return array {body: string, storms: int, sent: array[]} Empty body without consent.
	 */
	public static function body( $now = null ) {
		self::ensure_id();
		$id = self::install_id();
		if ( '' === $id ) {
			return array(
				'body'   => '',
				'storms' => 0,
				'sent'   => array(),
			);
		}
		$payload = self::payload( $now );
		do {
			$payload['counts']['storms'] = count( $payload['storms'] );
			$body                        = (string) wp_json_encode(
				array(
					'install_id' => $id,
					'plugin'     => self::PLUGIN_SLUG,
					'version'    => BOTSTORMRADAR_VERSION,
					'payload'    => $payload,
				)
			);
		} while ( strlen( $body ) > self::MAX_BYTES && null !== array_pop( $payload['storms'] ) );
		return array(
			'body'   => $body,
			'storms' => count( $payload['storms'] ),
			'sent'   => $payload['storms'],
		);
	}

	/**
	 * The plugin's own request classes go out by name. A name a site added
	 * through the classifier's filters is its own wording and is reported as
	 * "other".
	 *
	 * @param mixed $name
	 * @return string
	 */
	private static function class_name( $name ) {
		// PHP turns the array key '404' into an integer.
		$name = is_int( $name ) ? (string) $name : $name;
		return is_string( $name ) && in_array( $name, self::CLASSES, true ) ? $name : 'other';
	}

	/**
	 * The daily hook.
	 *
	 * @param int|null $now
	 */
	public static function daily( $now = null ) {
		$given = is_numeric( $now );
		self::fresh();
		// A deletion the receiver has not confirmed is retried here, with or
		// without consent, once a day, and never from a send on request. A new
		// Delete my data asks again for every ID still waiting.
		self::retry_pending_deletion( $given ? (int) $now : time() );
		// The time is taken again: the retry may have waited on the service.
		self::send( false, $given ? (int) $now : time() );
	}

	/**
	 * Send the report. Cron, or on request (`$force`).
	 *
	 * @param bool     $force Send although the last report is less than MIN_AGE old.
	 * @param int|null $now
	 * @return bool|null Null when nothing was due (no consent, or sent recently), else success.
	 */
	public static function send( $force = false, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		self::ensure_id();
		if ( ! self::enabled() ) {
			return null;
		}
		// A send on request is the administrator's own: it is not held back and
		// does not count as the daily one.
		if ( $force ) {
			// Under the same lock as the daily send and Delete my data, so a
			// deletion never overlaps a report on its way.
			if ( ! self::lock( 12 ) ) {
				self::save_status(
					array(
						'last_sent'  => $now,
						'last_code'  => 0,
						'last_error' => __( 'Another report or a deletion was under way. Try again in a moment.', 'bot-storm-radar' ),
					)
				);
				return false;
			}
			try {
				self::fresh();
				return self::enabled() ? self::send_now( $now, false ) : null;
			} finally {
				self::unlock();
			}
		}
		if ( ! self::cron_due( $now ) ) {
			return null;
		}
		// One daily send at a time: two runs at the same moment would both
		// pass the age check, so it is asked again once the lock is held.
		if ( ! self::lock( 0 ) ) {
			return null;
		}
		try {
			// Asked again under the lock: the answer and the time of the last
			// daily send, both from the database.
			self::fresh();
			return self::enabled() && self::cron_due( $now ) ? self::send_now( $now, true ) : null;
		} finally {
			self::unlock();
		}
	}

	/**
	 * Whether the daily send is due: the last try by the daily hook, received
	 * or not, is at least MIN_AGE old. A last try that lies in the future (the
	 * clock was set back) is moved to now, so the wait is MIN_AGE from here.
	 *
	 * @param int $now
	 * @return bool
	 */
	private static function cron_due( $now ) {
		$age = $now - (int) self::status()['last_cron'];
		if ( $age < 0 ) {
			self::save_status( array( 'last_cron' => $now ) );
			return false;
		}
		return $age >= self::MIN_AGE;
	}

	/**
	 * @param int  $now
	 * @param bool $cron Whether the daily hook sends it.
	 * @return bool Whether the receiver took the report.
	 */
	private static function send_now( $now, $cron ) {
		$changes = array(
			'last_sent'  => $now,
			'last_code'  => 0,
			'last_error' => '',
		);
		if ( $cron ) {
			// Noted before the request: a daily try counts whether or not the
			// report arrives, so two are never less than MIN_AGE apart.
			$changes['last_cron'] = $now;
			self::save_status( array( 'last_cron' => $now ) );
		}
		$built = self::body( $now );
		if ( '' === $built['body'] ) {
			$changes['last_error'] = __( 'The report could not be built.', 'bot-storm-radar' );
			self::save_status( $changes );
			return false;
		}
		$response = self::post( $built['body'] );
		if ( is_wp_error( $response ) ) {
			$changes['last_error'] = mb_substr( $response->get_error_message(), 0, 200 );
			self::save_status( $changes );
			return false;
		}
		$changes['last_code'] = (int) wp_remote_retrieve_response_code( $response );
		if ( ! self::accepted( $response ) ) {
			if ( 200 === $changes['last_code'] ) {
				// A 200 that is not the service's own answer.
				$changes['last_code']  = 0;
				$changes['last_error'] = __( 'The answer did not come from the service.', 'bot-storm-radar' );
			}
			self::save_status( $changes );
			return false;
		}
		// Received: the summaries it carried leave the queue, and the next
		// window starts here.
		$changes['last_ok']     = $now;
		$changes['hand_unbans'] = (int) get_option( BotStormRadar_Bans::HAND_UNBANS_OPTION, 0 );
		self::save_status( $changes );
		if ( array() !== $built['sent'] ) {
			// Exactly the summaries the report carried: a storm that ended
			// while it was on its way stays, also when the queue was full.
			$sent = array_map( 'md5', array_map( 'wp_json_encode', $built['sent'] ) );
			$keep = array();
			foreach ( self::queue() as $summary ) {
				$at = array_search( md5( (string) wp_json_encode( $summary ) ), $sent, true );
				if ( false === $at ) {
					$keep[] = $summary;
				} else {
					unset( $sent[ $at ] );
				}
			}
			update_option( self::QUEUE_OPTION, $keep, false );
		}
		return true;
	}

	/**
	 * The user agent is the plugin's own: the WordPress default names the
	 * site address.
	 *
	 * @param string $body JSON.
	 * @return array|WP_Error
	 */
	private static function post( $body ) {
		return wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout'     => 10,
				// An answer counts only when it is the service's own.
				'redirection' => 0,
				'user-agent'  => 'BotStormRadar/' . BOTSTORMRADAR_VERSION,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => $body,
			)
		);
	}

	// ── Deletion ────────────────────────────────────────────────────

	/**
	 * Withdraw consent, then ask the receiver to forget this install. Reports
	 * stop before the first request and whatever the receiver answers; an
	 * unconfirmed deletion is kept and retried by the daily hook,
	 * DELETE_TRIES times at most.
	 *
	 * @param int|null $now
	 * @return bool|null|string Whether the receiver confirmed the deletion. Null
	 *                          when there was no install ID to ask for, and
	 *                          'waiting' when another send or deletion held the
	 *                          lock: in both cases no request was made.
	 */
	public static function delete_remote( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		// The lock a send holds: a report already on its way is let through
		// first, so it cannot arrive after the deletion.
		$locked = self::lock( 12 );
		try {
			return self::delete_locked( $now, $locked );
		} finally {
			if ( $locked ) {
				self::unlock();
			}
		}
	}

	/**
	 * @param int  $now
	 * @param bool $locked Whether this process holds the lock.
	 * @return bool|null|string As delete_remote().
	 */
	private static function delete_locked( $now, $locked ) {
		self::fresh();
		$status  = self::status();
		$waiting = '' === $status['delete_pending'] ? array() : explode( ',', $status['delete_pending'] );
		$ids     = $waiting;
		if ( '' !== $status['install_id'] ) {
			$ids[] = $status['install_id'];
		}
		$ids = array_values( array_unique( $ids ) );
		if ( array() === $ids ) {
			self::set_consent( false );
			return null;
		}
		// Everything is noted as waiting and consent is withdrawn before the
		// first request, so no report can go out under an ID while or after
		// its deletion is asked for. An earlier ID still waiting keeps the
		// tries it has used.
		self::save_status(
			array(
				'delete_pending' => implode( ',', $ids ),
				'delete_tries'   => array() === $waiting ? 0 : (int) $status['delete_tries'],
				'delete_last'    => $now,
				'delete_gave_up' => 0,
			)
		);
		self::set_consent( false );
		if ( ! $locked ) {
			// A send did not finish in time. Nothing is asked now: the daily
			// hook asks, after that report has arrived.
			return 'waiting';
		}
		$done = array();
		foreach ( $ids as $id ) {
			if ( self::request_deletion( $id ) ) {
				$done[] = $id;
			}
		}
		return '' === self::confirmed( $done );
	}

	/**
	 * Take the confirmed IDs off the waiting list as it is in the database
	 * now, so an ID another request added meanwhile stays on it.
	 *
	 * @param string[] $done
	 * @return string The list that still waits.
	 */
	private static function confirmed( array $done ) {
		$pending = self::status()['delete_pending'];
		$left    = implode( ',', array_diff( '' === $pending ? array() : explode( ',', $pending ), $done ) );
		self::save_status(
			'' === $left ? array(
				'delete_pending' => '',
				'delete_tries'   => 0,
			) : array( 'delete_pending' => $left )
		);
		return $left;
	}

	/**
	 * Release the lock this process took with lock().
	 */
	private static function unlock() {
		if ( self::$lock_in_table ) {
			BotStormRadar_Counters::db_unlock( self::SEND_LOCK );
		} else {
			BotStormRadar_Counters::delete( self::SEND_LOCK );
		}
	}

	/**
	 * Claim the lock around a send or a deletion.
	 *
	 * @param int $wait Seconds to keep trying; a request times out after 10.
	 * @return bool
	 */
	private static function lock( $wait ) {
		// A row in the plugin's lock table, shared by web requests and WP-CLI
		// on every counter backend. While that table is missing (the database
		// refused to create it) the counter backend's own lock stands in, which
		// works with a persistent object cache too.
		self::$lock_in_table = BotStormRadar_Bans::tables_exist();
		for ( $i = 0; ; $i++ ) {
			if ( self::$lock_in_table ? BotStormRadar_Counters::db_lock( self::SEND_LOCK, 300 ) : BotStormRadar_Counters::add_value( self::SEND_LOCK, 1, 300 ) ) {
				return true;
			}
			if ( $i >= $wait ) {
				return false;
			}
			sleep( 1 );
		}
	}

	/**
	 * @param int|null $now
	 * @return bool Whether nothing is left to delete.
	 */
	public static function retry_pending_deletion( $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$status  = self::status();
		$pending = $status['delete_pending'];
		if ( '' === $pending ) {
			return true;
		}
		// Once a day: the daily hook can fire again soon after a reschedule.
		// A last try that lies in the future (the clock was set back) is moved
		// to now, so the wait is MIN_AGE from here.
		$age = $now - (int) $status['delete_last'];
		if ( $age < 0 ) {
			self::save_status( array( 'delete_last' => $now ) );
			return false;
		}
		if ( $age < self::MIN_AGE ) {
			return false;
		}
		if ( ! self::lock( 0 ) ) {
			return false;
		}
		try {
			// Read again under the lock: another run may have just tried.
			$status  = self::status();
			$pending = $status['delete_pending'];
			$age     = $now - (int) $status['delete_last'];
			if ( '' === $pending || ( $age >= 0 && $age < self::MIN_AGE ) ) {
				return '' === $pending;
			}
			self::save_status( array( 'delete_last' => $now ) );
			$done = array();
			foreach ( explode( ',', $pending ) as $id ) {
				if ( self::request_deletion( $id ) ) {
					$done[] = $id;
				}
			}
			if ( '' === self::confirmed( $done ) ) {
				return true;
			}
			// Not for ever: after DELETE_TRIES the request is dropped, and the
			// receiver forgets the install by itself a year after its last report.
			$tries = (int) self::status()['delete_tries'] + 1;
			self::save_status(
				$tries >= self::DELETE_TRIES ? array(
					'delete_pending' => '',
					'delete_tries'   => 0,
					'delete_gave_up' => 1,
				) : array( 'delete_tries' => $tries )
			);
			return false;
		} finally {
			self::unlock();
		}
	}

	/**
	 * @param string $id
	 * @return bool Whether the receiver answered 200.
	 */
	private static function request_deletion( $id ) {
		$response = self::post(
			(string) wp_json_encode(
				array(
					'install_id' => $id,
					'plugin'     => self::PLUGIN_SLUG,
					'delete'     => true,
				)
			)
		);
		return self::accepted( $response );
	}

	/**
	 * Whether the service took the request: status 200 and its own JSON
	 * answer, `{"ok":true}`. A 200 from anything else in between is not one.
	 *
	 * @param array|WP_Error $response
	 * @return bool
	 */
	private static function accepted( $response ) {
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $answer ) && true === ( $answer['ok'] ?? null );
	}
}
