<?php
/**
 * Moves the gate channel's closed minutes into the radar's counters. Run by
 * the tick before it computes its minutes, so each row includes what the
 * gate refused in it.
 *
 * Per minute, into whatever backend the radar uses (the one explicit bridge
 * when the gate writes APCu and the radar uses Redis):
 *   m:<minute>:gate_probe          probes the gate refused
 *   m:<minute>:gate_ban            requests from banned addresses it refused
 *   m:<minute>:gprobe:<ip>         probes per address (for the trips)
 *   m:<minute>:gprobe_ips          registry of those addresses
 *   m:<minute>:gprobe_c:<class>    probes per class
 * Like the requests a web server refuses on a log source, these never count
 * toward the addresses, the volume or the score: a refused request cost the
 * site almost nothing and must not define "normal".
 *
 * Probe evidence (paths, user agents) is added to every trip and would-be
 * ban the drain writes: from the gate's APCu record of the address, and from
 * the spool's `pev` lines, which the drain keeps for EVIDENCE_KEEP seconds in
 * the option EVIDENCE_OPTION (at most EVIDENCE_CAP addresses) because a trip
 * can come minutes after the probes that led to it.
 *
 * An APCu channel is invisible to the command line, so a CLI tick drains only
 * the spool and leaves APCu to the next tick that runs inside PHP-FPM. A
 * minute whose row was already computed when its events arrive is counted as
 * late in the status, not added to a row that is already stored.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moves the gate channel's closed minutes into the radar's counters, bans and evidence on each tick.
 */
class BotStormRadar_Channel_Drain {

	const STATUS_OPTION = 'botstormradar_channel_status';
	const REGISTRY_CAP  = 200;

	const EVIDENCE_OPTION = 'botstormradar_probe_evidence';
	const EVIDENCE_CAP    = 200;
	const EVIDENCE_KEEP   = 7200;

	/**
	 * Spool evidence loaded for this run (null until needed), and whether it changed.
	 *
	 * @var array|null
	 */
	private static $store = null;

	/**
	 * Whether the kept evidence changed in this run.
	 *
	 * @var bool
	 */
	private static $store_dirty = false;

	/**
	 * The clock of the run in progress (null outside a run).
	 *
	 * @var int|null
	 */
	private static $now = null;

	/**
	 * Drain every closed minute. Returns the per-minute totals drained.
	 *
	 * @param int|null $now            Unix timestamp; the current time when omitted.
	 * @param int|null $computed_up_to Last minute whose row is already stored.
	 * @return array minute => [probe, ban]
	 */
	public static function run( $now = null, $computed_up_to = null ) {
		$now = null === $now ? time() : (int) $now;
		$dir = BotStormRadar_State::dir();
		if ( '' === $dir ) {
			return array();
		}
		self::$now = $now;
		self::load_evidence(); // Expires old records even on a tick without new evidence.
		$st   = self::status();
		$lost = BotStormRadar_Channel::sweep_interrupted( $dir, 600, $now );
		$out  = array();
		foreach ( BotStormRadar_Channel::closed_minutes( $dir, $now ) as $m ) {
			$full   = false;
			$events = BotStormRadar_Channel::take( $dir, $m, $full );
			if ( $full ) {
				++$st['full'];
			}
			if ( empty( $events ) ) {
				continue;
			}
			self::spool_evidence( $events, $m );
			$tot = array(
				'probe' => 0,
				'ban'   => 0,
			);
			foreach ( $events as $line => $n ) {
				list( $kind, $detail, $ip ) = array_pad( explode( "\t", $line ), 3, '' );
				if ( isset( $tot[ $kind ] ) ) {
					$tot[ $kind ] += (int) $n;
				} elseif ( 'trip' === $kind || 'wouldban' === $kind || 'claimtrip' === $kind ) {
					// Bans are never lost to a late row: handled whatever the minute.
					self::trip_event( $kind, $detail, $ip, $m, $events, $st );
				}
			}
			if ( null !== $computed_up_to && $m <= (int) $computed_up_to ) {
				$st['late'] += $tot['probe'] + $tot['ban'];
				continue;
			}
			$p = 'm:' . $m . ':';
			foreach ( $events as $line => $n ) {
				list( $kind, $detail, $ip ) = array_pad( explode( "\t", $line ), 3, '' );
				$n                          = (int) $n;
				if ( 'probe' === $kind ) {
					BotStormRadar_Counters::incr( $p . 'gate_probe', BotStormRadar_Counters::TTL_MINUTE, $n );
					if ( '' !== $detail ) {
						BotStormRadar_Counters::incr( $p . 'gprobe_c:' . $detail, BotStormRadar_Counters::TTL_MINUTE, $n );
					}
					if ( '' !== $ip ) {
						BotStormRadar_Counters::incr( $p . 'gprobe:' . $ip, BotStormRadar_Counters::TTL_MINUTE, $n );
						BotStormRadar_Counters::registry_add( $p . 'gprobe_ips', $ip, 1, self::REGISTRY_CAP );
					}
				} elseif ( 'ban' === $kind ) {
					BotStormRadar_Counters::incr( $p . 'gate_ban', BotStormRadar_Counters::TTL_MINUTE, $n );
				}
			}
			if ( ! BotStormRadar_Channel::apcu() ) {
				self::radar_probe_trips( $m, $events, $st );
			}
			++$st['minutes'];
			$st['events'] += $tot['probe'] + $tot['ban'];
			$out[ $m ]     = $tot;
		}
		BotStormRadar_Counters::flush();
		self::save_evidence();
		self::$now        = null;
		$st['lost']      += count( $lost );
		$st['last_drain'] = $now;
		$st['channel']    = BotStormRadar_Channel::apcu() ? 'apcu' : ( 'cli' === PHP_SAPI ? 'spool (APCu not visible from the command line)' : 'spool' );
		update_option( self::STATUS_OPTION, $st, false );
		return $out;
	}

	/**
	 * A gate-side trip. `trip` (enforce mode) becomes a ban row through the guard unless an administrative change voided it: the generation moved on since the gate decided, or the address was unbanned after that. `wouldban` (observe mode) is recorded for the Bans tab.
	 *
	 * @param string $kind   Kind of trip: probe or 404.
	 * @param string $detail <reason>-<generation>-<ttl>.
	 * @param string $ip     IP address.
	 * @param int    $minute Minute number (Unix time divided by 60).
	 * @param array  $events The minute's events (evidence).
	 * @param array  $st     Status, updated.
	 */
	private static function trip_event( $kind, $detail, $ip, $minute, array $events, array &$st ) {
		list( $reason, $gen, $ttl, $claim ) = array_pad( explode( '-', (string) $detail ), 4, '' );
		if ( '' === $ip || '' === $reason ) {
			return;
		}
		$evidence = array(
			'by'     => 'gate',
			'minute' => gmdate( 'Y-m-d H:i', $minute * 60 ) . ' UTC',
		);
		foreach ( $events as $line => $n ) {
			list( $k, $class, $addr ) = array_pad( explode( "\t", $line ), 3, '' );
			if ( 'probe' === $k && $addr === $ip ) {
				$evidence[ 'probes_' . $class ] = (int) $n;
			}
		}
		$evidence += self::probe_evidence( $ip );
		if ( 'wouldban' === $kind ) {
			if ( BotStormRadar_Bans::would_ban( $ip, $reason, $evidence, $minute * 60 ) ) {
				++$st['wouldban'];
			} else {
				++$st['guarded'];
			}
			return;
		}
		$overridden = BotStormRadar_Bans::generation() !== (int) $gen;
		foreach ( BotStormRadar_Bans::recent_unbans( $minute * 60 ) as $u ) {
			if ( BotStormRadar_IP_Resolver::ip_in_cidr( $ip, $u['ip_text'] . '/' . (int) $u['prefix_len'] ) ) {
				$overridden = true;
			}
		}
		if ( $overridden ) {
			++$st['overridden'];
			return;
		}
		// The one trip path: mode, repeat length, bot claims, guard.
		$r = BotStormRadar_Trips::trip( $ip, $reason, $evidence, 'gate', 'claimtrip' === $kind ? $claim : '' ); // The ban starts now, when it is written.
		self::count_result( $r, $st );
	}

	/**
	 * Add one trip result to the running totals.
	 *
	 * @param string $r  BotStormRadar_Trips::trip() result.
	 * @param array  $st Status, updated.
	 */
	private static function count_result( $r, array &$st ) {
		$map      = array(
			'banned'       => 'trips',
			'would'        => 'wouldban',
			'pending'      => 'pending',
			'guarded'      => 'guarded',
			'verified-bot' => 'guarded',
		);
		$k        = $map[ $r ] ?? 'guarded';
		$st[ $k ] = (int) ( $st[ $k ] ?? 0 ) + 1;
	}

	/**
	 * Radar-side probe trips, for a site whose gate wrote the spool (no APCu, so the gate could not count). An address trips on the minute its probes within the window cross the threshold, once per crossing.
	 *
	 * @param int   $minute Minute number (Unix time divided by 60).
	 * @param array $events The minute's events.
	 * @param array $st     Status, updated.
	 */
	private static function radar_probe_trips( $minute, array $events, array &$st ) {
		$s = BotStormRadar_Trips::settings()['probe'];
		if ( $s['count'] <= 0 ) {
			return;
		}
		// The counter store ran full in this minute: it is incomplete and bans nobody.
		if ( BotStormRadar_Counters::minute_full( $minute ) ) {
			return;
		}
		$per = array();
		foreach ( $events as $line => $n ) {
			list( $kind, $class, $ip ) = array_pad( explode( "\t", $line ), 3, '' );
			if ( 'probe' === $kind && '' !== $ip ) {
				$per[ $ip ]['n']                  = ( $per[ $ip ]['n'] ?? 0 ) + (int) $n;
				$per[ $ip ][ 'probes_' . $class ] = ( $per[ $ip ][ 'probes_' . $class ] ?? 0 ) + (int) $n;
			}
		}
		$span = max( 1, intdiv( (int) $s['window'], 60 ) );
		foreach ( $per as $ip => $p ) {
			$before = 0;
			for ( $k = $minute - $span + 1; $k < $minute; $k++ ) {
				if ( BotStormRadar_Counters::minute_full( $k ) ) {
					continue; // Probes of an incomplete minute do not add up to a ban.
				}
				$before += BotStormRadar_Counters::get( 'm:' . $k . ':gprobe:' . $ip );
			}
			if ( $before < $s['count'] && $before + $p['n'] >= $s['count'] ) {
				$ev = array_diff_key( $p, array( 'n' => 1 ) ) + array(
					'by'            => 'radar',
					'window_probes' => $before + $p['n'],
					'minute'        => gmdate( 'Y-m-d H:i', $minute * 60 ) . ' UTC',
				) + self::probe_evidence( $ip );
				self::count_result( BotStormRadar_Trips::trip( $ip, 'probe', $ev, 'radar' ), $st );
			}
		}
	}

	/**
	 * Fold one minute's spool evidence lines into the kept records.
	 *
	 * @param array $events The minute's events.
	 * @param int   $minute Minute number (Unix time divided by 60).
	 */
	private static function spool_evidence( array $events, $minute ) {
		$per = array();
		foreach ( $events as $line => $n ) {
			if ( 0 !== strpos( (string) $line, "pev\t" ) ) {
				continue;
			}
			$v = BotStormRadar_Channel::evidence_decode( (string) $line );
			if ( null === $v ) {
				continue;
			}
			$ip                = $v['ip'];
			$per[ $ip ]['p'][] = $v['p'];
			$per[ $ip ]['u'][] = $v['u'];
			$per[ $ip ]['n']   = ( $per[ $ip ]['n'] ?? 0 ) + (int) $n;
		}
		if ( empty( $per ) ) {
			return;
		}
		self::load_evidence();
		foreach ( $per as $ip => $e ) {
			self::$store[ $ip ] = BotStormRadar_Channel::evidence_merge( self::$store[ $ip ] ?? array(), $e['p'], $e['u'], $e['n'], $minute * 60 );
		}
		self::$store_dirty = true;
	}

	/**
	 * Paths and user agents seen from an address, for a trip's evidence: the gate's APCu record and the kept spool record, merged. Empty when there is none.
	 *
	 * @param string $ip IP address.
	 * @return array paths, user_agents
	 */
	public static function probe_evidence( $ip ) {
		self::load_evidence();
		$dir = BotStormRadar_State::dir();
		$a   = '' === $dir ? null : BotStormRadar_Channel::evidence_get( $dir, $ip );
		$b   = self::$store[ $ip ] ?? null;
		if ( null === $a && null === $b ) {
			return array();
		}
		$v = is_array( $b ) ? $b : array();
		if ( is_array( $a ) ) {
			$v = BotStormRadar_Channel::evidence_merge( $v, (array) ( $a['paths'] ?? array() ), (array) ( $a['user_agents'] ?? array() ), 0, (int) ( $a['last'] ?? time() ) );
		}
		return array_filter(
			array(
				'paths'       => array_values( (array) ( $v['paths'] ?? array() ) ),
				'user_agents' => array_values( (array) ( $v['user_agents'] ?? array() ) ),
			)
		);
	}

	/**
	 * Load the kept spool evidence once per run, and drop records older than
	 * EVIDENCE_KEEP before anything reads or merges them.
	 */
	private static function load_evidence() {
		if ( null === self::$store ) {
			$s           = get_option( self::EVIDENCE_OPTION, array() );
			self::$store = is_array( $s ) ? $s : array();
		}
		$now  = null === self::$now ? time() : self::$now;
		$keep = array_filter(
			self::$store,
			function ( $v ) use ( $now ) {
				return is_array( $v ) && (int) ( $v['last'] ?? 0 ) >= $now - self::EVIDENCE_KEEP;
			}
		);
		if ( count( $keep ) !== count( self::$store ) ) {
			self::$store       = $keep;
			self::$store_dirty = true;
		}
	}

	/**
	 * Write the kept spool evidence back when it changed, newest
	 * EVIDENCE_CAP addresses kept.
	 */
	private static function save_evidence() {
		if ( ! self::$store_dirty || null === self::$store ) {
			return;
		}
		uasort(
			self::$store,
			function ( $a, $b ) {
				return (int) $b['last'] <=> (int) $a['last'];
			}
		);
		self::$store       = array_slice( self::$store, 0, self::EVIDENCE_CAP, true );
		self::$store_dirty = false;
		update_option( self::EVIDENCE_OPTION, self::$store, false );
	}

	/**
	 * Forget the per-run evidence cache (tests).
	 */
	public static function reset_evidence_cache() {
		self::$store       = null;
		self::$store_dirty = false;
		self::$now         = null;
	}

	/**
	 * How long the oldest closed minute has been waiting for a drain, in seconds (0 when none waits). On a site whose cron only runs on visits nothing can promise when the next drain comes; the Radar shows this.
	 *
	 * @param int|null $now Unix timestamp; the current time when omitted.
	 * @return int
	 */
	public static function oldest_waiting_age( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$dir = BotStormRadar_State::dir();
		if ( '' === $dir ) {
			return 0;
		}
		$m = BotStormRadar_Channel::closed_minutes( $dir, $now );
		return $m ? max( 0, $now - ( (int) $m[0] + 1 ) * 60 ) : 0;
	}

	/**
	 * Return what the last drain did.
	 *
	 * @return array last_drain, minutes, events, late, lost, full, channel,
	 *               trips (ban rows written), wouldban, overridden (voided by an
	 *               administrative change), guarded (refused by the guard)
	 */
	public static function status() {
		$s = get_option( self::STATUS_OPTION, array() );
		return wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'last_drain' => 0,
				'minutes'    => 0,
				'events'     => 0,
				'late'       => 0,
				'lost'       => 0,
				'full'       => 0,
				'channel'    => '',
				'trips'      => 0,
				'wouldban'   => 0,
				'overridden' => 0,
				'guarded'    => 0,
				'pending'    => 0,
			)
		);
	}
}
