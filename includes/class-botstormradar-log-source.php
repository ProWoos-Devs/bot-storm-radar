<?php
/**
 * Log-fed sources: traffic the WordPress request path never sees (a
 * MediaWiki on the same server, requests nginx answers from its page cache
 * or refuses at a gate) read from the web server's access log.
 *
 * A source is defined from the command line (`wp bot-storm-radar source
 * add`) with a profile and one or more log files, and run once a minute by
 * `wp bot-storm-radar ingest` (a system timer). Each run reads the lines
 * written since the last run, replays every finished minute through the
 * same recorder, metrics and state machine the site uses, on the in-memory
 * counter backend, and stores the rows, the state and the transitions under
 * the source's own option names (BotStormRadar_Sources).
 *
 * Positions are kept per file as inode and byte offset, committed only at
 * minute boundaries so a run that stops early never loses half a minute.
 * Daily rotation by rename (logrotate without copytruncate, then an nginx
 * reload) is followed by finishing the renamed `<file>.1` from the saved
 * offset before starting the new file. A file that shrank was truncated in
 * place and is read from the start.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BotStormRadar_Log_Source {

	const OPTION       = BotStormRadar_Sources::LOG_OPTION;
	const MAX_BYTES    = 67108864;
	const MAX_CATCHUP  = 60;
	const LOCK_STALE_S = 600;

	/**
	 * Responses the web server gave without doing any work: forbidden by a
	 * gate, rate-limited, or the connection closed (nginx 444). Such a line
	 * does not count toward addresses, volume or any request class, only
	 * toward the minute's `refused` figure. A crawler flood the server refuses
	 * costs it nothing and must not define what "normal" traffic is.
	 */
	const REFUSED_STATUSES = array( 403, 429, 444 );
	const GLOBALS_TTL      = 86400;

	/**
	 * @return array id => label, profile, logs, alert_to, created
	 */
	public static function all() {
		return BotStormRadar_Sources::log_sources();
	}

	/**
	 * @param string $id
	 * @return array|null
	 */
	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) && is_array( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * @param string $id
	 * @param array  $def label, profile, logs, alert_to
	 */
	public static function save( $id, array $def ) {
		$all        = self::all();
		$all[ $id ] = array(
			'label'    => (string) ( $def['label'] ?? $id ),
			'profile'  => (string) $def['profile'],
			'logs'     => array_values( array_map( 'strval', (array) $def['logs'] ) ),
			'alert_to' => implode( ', ', BotStormRadar_Helpers::sanitize_email_list( (string) ( $def['alert_to'] ?? '' ) ) ),
			'created'  => (int) ( $def['created'] ?? time() ),
		);
		update_option( self::OPTION, $all, false );
	}

	/**
	 * @param string $id
	 * @param bool   $purge Also delete its rows, state, baseline and cursor.
	 */
	public static function remove( $id, $purge = false ) {
		$all = self::all();
		unset( $all[ $id ] );
		update_option( self::OPTION, $all, false );
		if ( $purge ) {
			self::purge( $id );
		}
	}

	/**
	 * @param string $id
	 */
	public static function purge( $id ) {
		BotStormRadar_Storage::clear( $id );
		foreach ( array( BotStormRadar_Storm::STATE_OPTION, BotStormRadar_Baseline::OPTION, BotStormRadar_Error_Burst::OPTION, BotStormRadar_Endpoint_Pressure::RATES_OPTION, 'botstormradar_log_state', 'botstormradar_log_lock' ) as $name ) {
			delete_option( BotStormRadar_Sources::option( $name, $id ) );
		}
		delete_transient( BotStormRadar_Sources::option( 'botstormradar_log_globals', $id ) );
	}

	/**
	 * @param string $id
	 * @return array last_minute, last_run, files, stats
	 */
	public static function state( $id ) {
		return BotStormRadar_Sources::log_state( $id );
	}

	/**
	 * Read what the source's logs gained since the last run and process every
	 * finished minute.
	 *
	 * @param string   $id
	 * @param int|null $now
	 * @return array Run summary (status: ok | started | caught_up | locked | unknown).
	 */
	public static function run( $id, $now = null ) {
		$def = self::get( $id );
		if ( null === $def ) {
			return array( 'status' => 'unknown' );
		}
		$now  = null === $now ? time() : (int) $now;
		$lock = BotStormRadar_Sources::option( 'botstormradar_log_lock', $id );
		if ( ! add_option( $lock, $now, '', false ) ) {
			if ( $now - (int) get_option( $lock ) < self::LOCK_STALE_S ) {
				return array( 'status' => 'locked' );
			}
			update_option( $lock, $now, false );
		}

		try {
			$state   = self::state( $id );
			$current = BotStormRadar_Helpers::minute( $now );
			$target  = $current - 1;
			$cursors = array();
			foreach ( $def['logs'] as $path ) {
				$cursors[ $path ] = new BotStormRadar_Log_Cursor( $path, (array) ( $state['files'][ $path ] ?? array() ) );
			}
			BotStormRadar_Baseline::ensure_started( $id );

			$last = (int) $state['last_minute'];
			if ( 0 === $last || $last < $target - self::MAX_CATCHUP ) {
				foreach ( $cursors as $path => $c ) {
					$c->skip_to_end();
					$state['files'][ $path ] = $c->commit_point();
				}
				$status               = 0 === $last ? 'started' : 'caught_up';
				$state['last_minute'] = $target;
				$state['last_run']    = $now;
				$state['stats']       = array(
					'status'          => $status,
					'skipped_minutes' => 0 === $last ? 0 : $target - $last,
				);
				update_option( BotStormRadar_Sources::option( 'botstormradar_log_state', $id ), $state, false );
				return $state['stats'];
			}

			self::begin_memory( $id );
			$summary = self::process( $id, $def['profile'], $cursors, $last + 1, $current, $state, true );
			BotStormRadar_Baseline::maybe_rollover( $now, $id );
			BotStormRadar_Good_Bots::verify_pending();
			self::end_memory( $id );

			$state             = $summary['state'];
			$state['last_run'] = $now;
			$state['stats']    = array_diff_key(
				$summary,
				array(
					'state'       => 1,
					'transitions' => 1,
				)
			) + array( 'status' => 'ok' );
			update_option( BotStormRadar_Sources::option( 'botstormradar_log_state', $id ), $state, false );
			return $state['stats'] + array( 'transitions' => $summary['transitions'] );
		} finally {
			foreach ( $cursors ?? array() as $c ) {
				$c->close();
			}
			delete_option( $lock );
		}
	}

	/**
	 * Replay whole log files (plain or .gz) through a scratch source, for
	 * testing detection against a past storm. Stores into the source's
	 * options, which the caller purges.
	 *
	 * @param string     $id       Scratch source id.
	 * @param string     $profile
	 * @param array      $files    Read in parallel, merged by minute.
	 * @param array|null $baseline Baseline to score against (ips_median ..., and
	 *                             endpoint_p90 from clean_reference(), which switches
	 *                             the endpoint signal on for this replay).
	 * @return array Summary with every minute row's score.
	 */
	public static function replay( $id, $profile, array $files, $baseline = null ) {
		self::purge( $id );
		if ( is_array( $baseline ) ) {
			// Stored as the scratch source's learned baseline, so the score and
			// the explanation in each transition read the same figure.
			$learned = $baseline + array(
				'ips_median'   => null,
				'ips_p90'      => null,
				'asset_median' => null,
				'days'         => 7,
			);
			update_option(
				BotStormRadar_Sources::option( BotStormRadar_Baseline::OPTION, $id ),
				array(
					'started'  => time(),
					'days'     => array(),
					'learned'  => $learned,
					'last_day' => '',
				),
				false
			);
		}
		$cursors = array();
		foreach ( $files as $f ) {
			$cursors[ $f ] = new BotStormRadar_Log_Cursor( $f, array(), true );
		}
		BotStormRadar_Endpoint_Pressure::force( ! empty( $baseline['endpoint_p90'] ) );
		self::begin_memory( $id, false );
		$state = array(
			'last_minute' => 0,
			'files'       => array(),
		);
		try {
			$summary = self::process( $id, $profile, $cursors, null, PHP_INT_MAX, $state, false );
		} finally {
			self::end_memory( $id, false );
			BotStormRadar_Endpoint_Pressure::force( null );
		}
		foreach ( $cursors as $c ) {
			$c->close();
		}
		return $summary;
	}

	/**
	 * The normal rate per sensitive class, from logs known to hold no
	 * incident: the 90th percentile of each UTC day, then the median of the
	 * days, as the live baseline does. A replay compares against this fixed
	 * figure, so the incident in the replayed logs cannot become its own
	 * normal. Days with under an hour of log are left out.
	 *
	 * @param string $profile
	 * @param array  $files   Plain or .gz.
	 * @return array Rate per class; empty when no day holds an hour.
	 */
	public static function clean_reference( $profile, array $files ) {
		return BotStormRadar_Baseline::summarize_endpoints( self::clean_days( $profile, $files ) );
	}

	/**
	 * The days behind clean_reference(), so that a day unlike the others can
	 * be seen before its rates are used.
	 *
	 * @param string $profile
	 * @param array  $files   Plain or .gz.
	 * @return array UTC date => minutes, endpoint_p90 (rate per class).
	 */
	public static function clean_days( $profile, array $files ) {
		$days = array();
		foreach ( $files as $f ) {
			$c = new BotStormRadar_Log_Cursor( $f, array(), true );
			$c->next();
			while ( null !== $c->head ) {
				$m   = (int) $c->head['minute'];
				$day = intdiv( $m, 1440 );
				if ( ! isset( $days[ $day ][ $m ] ) ) {
					$days[ $day ][ $m ] = array();
				}
				if ( ! in_array( (int) $c->head['status'], self::REFUSED_STATUSES, true ) ) {
					$class                        = BotStormRadar_Log_Line::classify( $c->head, $profile );
					$days[ $day ][ $m ][ $class ] = ( $days[ $day ][ $m ][ $class ] ?? 0 ) + 1;
				}
				$c->next();
			}
			$c->close();
		}
		$daily = array();
		ksort( $days );
		foreach ( $days as $day => $minutes ) {
			// Minutes without a line, between the first and the last of the day, had no requests.
			$rows = array();
			$last = max( array_keys( $minutes ) );
			for ( $m = min( array_keys( $minutes ) ); $m <= $last; ++$m ) {
				$rows[] = array( 'classes' => $minutes[ $m ] ?? array() );
			}
			if ( count( $rows ) >= 60 ) {
				$daily[ gmdate( 'Y-m-d', $day * 86400 ) ] = array(
					'minutes'      => count( $rows ),
					'endpoint_p90' => BotStormRadar_Endpoint_Pressure::reference( $rows ),
				);
			}
		}
		return $daily;
	}

	/**
	 * The merge loop: take the earliest head line across the files, feed it
	 * to its minute, finish each minute when a later line shows up, commit
	 * positions at every finished minute.
	 *
	 * @param string   $id
	 * @param string   $profile
	 * @param array    $cursors  path => BotStormRadar_Log_Cursor
	 * @param int|null $bucket   First minute to fill (null: the first line's).
	 * @param int      $current  Lines at or after this minute are left unread.
	 * @param array    $state    Source state (files, last_minute), updated.
	 * @param bool     $live     Commit the state after every minute and stop at the byte budget.
	 * @return array
	 */
	private static function process( $id, $profile, array $cursors, $bucket, $current, array $state, $live ) {
		$opts     = BotStormRadar_Helpers::get_options();
		$baseline = BotStormRadar_Baseline::effective( $id );
		$sum      = array(
			'lines'       => 0,
			'late'        => 0,
			'minutes'     => 0,
			'bytes'       => 0,
			'bad'         => 0,
			'refused'     => 0,
			'events'      => array(),
			'transitions' => array(),
			'scores'      => array(),
		);
		$stopped  = false;

		foreach ( $cursors as $c ) {
			$c->next();
		}

		$finish = function ( $m ) use ( $id, $opts, $baseline, $cursors, &$state, &$sum, $live ) {
			$row = BotStormRadar_Metrics::compute_minute( $m, $opts, $baseline, $id );
			BotStormRadar_Storage::add_minute( $row, $id );
			foreach ( BotStormRadar_Storm::step( $row, $opts, $id ) as $t ) {
				$sum['transitions'][] = array(
					'minute'      => $m,
					'from'        => $t['from'],
					'to'          => $t['to'],
					'score'       => $t['score'],
					'explanation' => $t['explanation'],
				);
			}
			$burst = BotStormRadar_Error_Burst::observe( $row, $opts, $id );
			if ( null !== $burst ) {
				$sum['transitions'][] = array(
					'minute'      => $m,
					'from'        => $burst['from'],
					'to'          => $burst['to'],
					'score'       => $burst['score'],
					'explanation' => $burst['explanation'],
				);
			}
			BotStormRadar_Counters::memory_purge( 'm:' . $m . ':' );
			$sum['scores'][ $m ] = array( (int) $row['score'], (int) $row['ips'], (int) $row['total'] );
			++$sum['minutes'];
			$state['last_minute'] = $m;
			foreach ( $cursors as $path => $c ) {
				if ( 'missing' !== $c->event ) {
					$state['files'][ $path ] = $c->commit_point();
				}
			}
			if ( $live ) {
				update_option( BotStormRadar_Sources::option( 'botstormradar_log_state', $id ), $state, false );
			}
		};

		while ( true ) {
			$pick = null;
			foreach ( $cursors as $c ) {
				if ( null !== $c->head && $c->head['minute'] < $current && ( null === $pick || $c->head['minute'] < $pick->head['minute'] ) ) {
					$pick = $c;
				}
			}
			if ( null === $pick ) {
				break;
			}
			$lm = (int) $pick->head['minute'];
			if ( null === $bucket ) {
				$bucket = $lm;
			}
			if ( $lm < $bucket ) {
				++$sum['late'];
				$pick->next();
				continue;
			}
			while ( $lm > $bucket ) {
				$finish( $bucket );
				++$bucket;
				if ( $live && self::bytes( $cursors ) > self::MAX_BYTES ) {
					$stopped = true;
					break 2;
				}
			}
			if ( in_array( (int) $pick->head['status'], self::REFUSED_STATUSES, true ) ) {
				BotStormRadar_Counters::incr( 'm:' . $bucket . ':refused' );
				++$sum['refused'];
			} else {
				$class = BotStormRadar_Log_Line::classify( $pick->head, $profile );
				if ( 'cron' !== $class ) {
					BotStormRadar_Recorder::ingest(
						array(
							'class'   => $class,
							'ip'      => $pick->head['ip'],
							'ua'      => $pick->head['ua'],
							'session' => '',
							'status'  => $pick->head['status'],
							'ms'      => 0,
						),
						$bucket
					);
				}
			}
			++$sum['lines'];
			$pick->next();
		}

		if ( ! $stopped && null !== $bucket ) {
			$last_full = PHP_INT_MAX === $current ? $bucket : $current - 1;
			while ( $bucket <= $last_full ) {
				$finish( $bucket );
				++$bucket;
			}
		}

		$sum['bytes']   = self::bytes( $cursors );
		$sum['stopped'] = $stopped;
		foreach ( $cursors as $path => $c ) {
			$sum['bad'] += $c->bad;
			if ( '' !== $c->event ) {
				$sum['events'][ $path ] = $c->event;
			}
		}
		$sum['state'] = $state;
		return $sum;
	}

	/**
	 * @param array $cursors
	 * @return int
	 */
	private static function bytes( array $cursors ) {
		$n = 0;
		foreach ( $cursors as $c ) {
			$n += $c->bytes;
		}
		return $n;
	}

	/**
	 * Switch the counters to memory for this process and load the source's
	 * good-bot verdicts from the last run.
	 *
	 * @param string $id
	 * @param bool   $load_globals
	 */
	private static function begin_memory( $id, $load_globals = true ) {
		BotStormRadar_Counters::force( 'memory' );
		BotStormRadar_Counters::memory_reset();
		if ( $load_globals ) {
			$g = get_transient( BotStormRadar_Sources::option( 'botstormradar_log_globals', $id ) );
			if ( is_array( $g ) ) {
				BotStormRadar_Counters::memory_import( $g );
			}
		}
	}

	/**
	 * Keep the verdicts for the next run and give the counters back.
	 *
	 * @param string $id
	 * @param bool   $save_globals
	 */
	private static function end_memory( $id, $save_globals = true ) {
		if ( $save_globals ) {
			set_transient( BotStormRadar_Sources::option( 'botstormradar_log_globals', $id ), BotStormRadar_Counters::memory_export( 'g:' ), self::GLOBALS_TTL );
		}
		BotStormRadar_Counters::memory_reset();
		BotStormRadar_Counters::force( null );
	}
}
