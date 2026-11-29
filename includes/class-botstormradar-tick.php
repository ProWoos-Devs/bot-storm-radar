<?php
/**
 * The minute tick: computes the finished minute's metrics, stores the row,
 * feeds the state machine, rolls the baseline over at midnight UTC, and
 * verifies queued good-bot claims. Scheduled through WP cron every minute,
 * with a self-healing guard: when the tick is late, the next front-end
 * request runs it after its response has been flushed.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The minute tick: scores the finished minute, advances the state machine and does the housekeeping.
 */
class BotStormRadar_Tick {

	const HOOK       = 'botstormradar_tick';
	const OPTION     = 'botstormradar_tick';
	const LOCK       = 'g:tick_lock';
	const MAX_BACK   = 15;
	const LATE_AFTER = 90;

	/**
	 * Whether this request ran the tick inline.
	 *
	 * @var bool Whether this request ran the tick inline.
	 */
	private static $ran_inline = false;

	/**
	 * Register the tick hooks.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		// 0 arguments: do_action( 'init' ) passes '', which would read as "not allowed".
		add_action( 'init', array( __CLASS__, 'restore' ), 10, 0 );
	}

	/**
	 * Put the recurring event back when it went missing (#113). The inline
	 * guard keeps the radar going from page loads, but never schedules the
	 * event again. Runs on admin, cron and WP-CLI requests only, so a visitor's
	 * request never writes the cron option; wp_next_scheduled() reads the cron
	 * array already in memory. Two requests that both found it missing can
	 * each add one; the second run of a minute then finds the lock or the
	 * minute already done, so the duplicate costs a wake-up, not a step.
	 *
	 * @param bool|null $allowed Whether this request may schedule. Null: admin, cron or WP-CLI.
	 * @return bool True when the event was scheduled.
	 */
	public static function restore( $allowed = null ) {
		if ( null === $allowed ) {
			$allowed = is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
		}
		if ( ! $allowed || wp_next_scheduled( self::HOOK ) ) {
			return false;
		}
		self::schedule();
		return (bool) wp_next_scheduled( self::HOOK );
	}

	/**
	 * Schedule the per-minute tick, unless it is scheduled already.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'botstormradar_minute', self::HOOK );
		}
	}

	/**
	 * Remove every scheduled tick.
	 */
	public static function unschedule() {
		$ts = wp_next_scheduled( self::HOOK );
		while ( $ts ) {
			wp_unschedule_event( $ts, self::HOOK );
			$ts = wp_next_scheduled( self::HOOK );
		}
	}

	/**
	 * Return when the tick last ran and what ran it.
	 *
	 * @return array last_minute, last_run, source
	 */
	public static function status() {
		$s = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'last_minute' => 0,
				'last_run'    => 0,
				'source'      => '',
			)
		);
	}

	/**
	 * Process every finished minute since the last run (bounded). Returns the rows computed, or false when another tick holds the lock.
	 *
	 * @param int|null $now Unix timestamp; the current time when omitted.
	 * @return array|false
	 */
	public static function run( $now = null ) {
		if ( ! self::can_run_here() ) {
			return false;
		}
		if ( ! BotStormRadar_Counters::add_value( self::LOCK, 1, 55 ) ) {
			return false;
		}
		self::refresh_options();
		$switched = self::switch_to_site_locale();
		$now      = null === $now ? time() : (int) $now;
		$status   = self::status();
		$current  = BotStormRadar_Helpers::minute( $now );
		$target   = $current - 1;
		$last     = (int) $status['last_minute'];
		// github-build-only:start
		// What the early gate refused comes in through its channel. A minute is
		// drained once it ended at least BotStormRadar_Channel::GRACE seconds ago; a tick
		// inside that grace leaves the last minute for the next tick, so its
		// row includes the gate's count.
		if ( $now - $current * 60 < BotStormRadar_Channel::GRACE ) {
			--$target;
		}
		BotStormRadar_Channel_Drain::run( $now, $last > 0 ? $last : null );
		// github-build-only:end.
		$from = $last > 0 ? max( $last + 1, $target - self::MAX_BACK + 1 ) : $target;
		$rows = array();

		for ( $m = $from; $m <= $target; $m++ ) {
			$row = BotStormRadar_Metrics::compute_minute( $m );
			BotStormRadar_Storage::add_minute( $row );
			BotStormRadar_Storm::step( $row );
			$rows[ $m ] = $row;
		}

		BotStormRadar_Baseline::maybe_rollover( $now );
		BotStormRadar_Good_Bots::verify_pending();
		BotStormRadar_Trips::process_pending( $now );

		update_option(
			self::OPTION,
			array(
				'last_minute' => max( $target, $last ),
				'last_run'    => $now,
				'source'      => self::$ran_inline ? 'inline' : ( wp_doing_cron() ? 'cron' : 'direct' ),
			),
			true
		);

		BotStormRadar_Counters::delete( self::LOCK );
		if ( $switched ) {
			restore_previous_locale();
		}
		return $rows;
	}

	/**
	 * The cursor and the state must be read as they are now, not as they
	 * were when this request started. A slow front-end request loads the
	 * options at its start; if the cron tick runs meanwhile, the inline
	 * guard at that request's shutdown would otherwise see a stale cursor
	 * and a stale state, recompute the same minutes and repeat their
	 * transitions (and their alerts). The lock cannot prevent that because
	 * the two runs are sequential. Dropping the runtime copies makes the
	 * next reads go to the database (or the persistent object cache, which
	 * update_option keeps current).
	 */
	private static function refresh_options() {
		wp_cache_delete( 'alloptions', 'options' );
		foreach ( array( self::OPTION, BotStormRadar_Storm::STATE_OPTION, BotStormRadar_Storage::TRANSITIONS, BotStormRadar_Storage::CHUNK_INDEX, Bot_Storm_Radar::OPTION_KEY ) as $name ) {
			wp_cache_delete( $name, 'options' );
		}
		BotStormRadar_Helpers::flush_options();
	}

	/**
	 * Explanations and alerts are built during the tick with wp_date() and
	 * number_format_i18n(). When the inline guard runs the tick inside a
	 * front-end request, that request's locale (a translated page, a user's
	 * profile language) would format them; the site language is the one
	 * the recipient expects.
	 *
	 * @return bool Whether a switch was made (and must be restored).
	 */
	private static function switch_to_site_locale() {
		if ( ! function_exists( 'switch_to_locale' ) ) {
			return false;
		}
		$site = (string) get_option( 'WPLANG', '' );
		$site = '' === $site ? 'en_US' : $site;
		if ( determine_locale() === $site ) {
			return false;
		}
		return (bool) switch_to_locale( $site );
	}

	/**
	 * APCu is per process pool: a command-line PHP (wp-cli cron, `wp cron
	 * event run`) cannot see the counters PHP-FPM wrote, and running the tick
	 * there would store empty minutes and advance the cursor past the real
	 * data. On the APCu backend the tick only runs inside the web server;
	 * the inline guard on the next front-end request does the work instead.
	 *
	 * @return bool
	 */
	public static function can_run_here() {
		if ( 'cli' !== PHP_SAPI ) {
			return true;
		}
		// From the CLI, APCu may look disabled (apc.enable_cli=0) and the
		// detection would fall through to the transient backend, which is
		// equally blind to the web pool's counters. Decide on what the web
		// server would use: APCu present means the web pool is on APCu unless
		// a persistent object cache is in place.
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			return true;
		}
		if ( function_exists( 'apcu_inc' ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Self-healing guard, called from the recorder at shutdown on front-end
	 * requests. Runs the tick after the response is handed to the client.
	 */
	public static function maybe_run_inline() {
		if ( self::$ran_inline || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$status = self::status();
		$now    = time();
		if ( ( $now - (int) $status['last_run'] ) < self::LATE_AFTER ) {
			return;
		}
		if ( (int) $status['last_minute'] >= BotStormRadar_Helpers::minute( $now ) - 1 ) {
			return;
		}
		self::$ran_inline = true;
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		self::run( $now );
	}

	/**
	 * Whether the scheduled tick is overdue (dashboard notice).
	 *
	 * @return bool
	 */
	public static function is_late() {
		$status = self::status();
		return (int) $status['last_run'] > 0 && ( time() - (int) $status['last_run'] ) > 3 * self::LATE_AFTER;
	}
}
