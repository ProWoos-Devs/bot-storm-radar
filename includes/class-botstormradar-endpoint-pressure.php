<?php
/**
 * A separate warning signal for sustained distributed traffic to a sensitive
 * request class. A small network sketch per class and minute lets us join
 * finished minutes without retaining a list of visitor addresses or summing
 * the same network over and over. Off by default (setting endpoint_pressure).
 * Nothing here changes the minute score, bans addresses, starts a storm or
 * keeps one going.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BotStormRadar_Endpoint_Pressure {

	const WINDOW             = 10;
	const SLOTS              = 256;
	const SATURATED          = 243; // 95% of the slots.
	const MIN_ACTIVE_MINUTES = 8;
	// Provisional. On real logs one large, legitimate crawler came from 12 to
	// 15 networks in ten minutes and set the signal off by itself.
	const MIN_NETWORKS = 16;
	// Provisional. Bots that request a login page twice sit at one network per
	// two requests, so half was too strict on real logs; to be confirmed on
	// more sites before the signal can be on by default.
	const MIN_NETWORK_SHARE = 0.33;
	const SPIKE_FACTOR      = 3;

	/**
	 * Rates per class the owner saved from clean logs (`wp bot-storm-radar
	 * endpoint-rates --save`), one option per source. They are used instead of
	 * the learned ones and live apart from the baseline, so neither can change
	 * the other.
	 */
	const RATES_OPTION = 'botstormradar_endpoint_rates';

	/**
	 * @var bool|null Set while a replay runs, whatever the setting says.
	 */
	private static $forced = null;

	/**
	 * @param bool|null $on Null gives the decision back to the setting.
	 */
	public static function force( $on ) {
		self::$forced = null === $on ? null : (bool) $on;
	}

	/**
	 * @param string $source
	 * @return array rates (class => requests per minute), days, saved_at; empty when none were saved.
	 */
	public static function saved_rates( $source = BotStormRadar_Sources::SITE ) {
		$s = get_option( BotStormRadar_Sources::option( self::RATES_OPTION, $source ), array() );
		return is_array( $s ) && ! empty( $s['rates'] ) && is_array( $s['rates'] ) ? $s : array();
	}

	/**
	 * @param string $source
	 * @param array  $rates Class => requests per minute.
	 * @param int    $days  Days of log they come from.
	 */
	public static function save_rates( $source, array $rates, $days ) {
		update_option(
			BotStormRadar_Sources::option( self::RATES_OPTION, $source ),
			array(
				'rates'    => array_map( 'floatval', $rates ),
				'days'     => (int) $days,
				'saved_at' => time(),
			),
			false
		);
	}

	/**
	 * Go back to the learned rates.
	 *
	 * @param string $source
	 */
	public static function forget_rates( $source ) {
		delete_option( BotStormRadar_Sources::option( self::RATES_OPTION, $source ) );
	}

	/**
	 * @param array $opts Plugin options.
	 * @return bool
	 */
	public static function enabled( array $opts ) {
		return null === self::$forced ? ! empty( $opts['endpoint_pressure'] ) : self::$forced;
	}

	/**
	 * One additional counter for a sensitive request, keyed by a bounded
	 * hash slot of its IPv4 /24 or IPv6 /48 (never the network itself).
	 * The sketch has at most SLOTS keys per built-in sensitive class, even
	 * on the transient fallback. Verified search bots do not add evidence.
	 */
	public static function record( $prefix, $class, $network ) {
		if ( '' === $network || ! in_array( $class, BotStormRadar_Metrics::SENSITIVE_CLASSES, true ) ) {
			return;
		}
		$slot = hexdec( substr( hash( 'sha256', $network ), 0, 2 ) ) % self::SLOTS;
		BotStormRadar_Counters::incr( $prefix . 'ep_slot:' . $class . ':' . $slot );
	}

	/**
	 * Compact, hex-encoded bitmap per active class. Counters are read only
	 * for classes that had requests. No raw network keys are saved or sent.
	 */
	public static function snapshot( $prefix, array $classes ) {
		$keys = array();
		foreach ( BotStormRadar_Metrics::SENSITIVE_CLASSES as $class ) {
			if ( empty( $classes[ $class ] ) ) {
				continue;
			}
			for ( $i = 0; $i < self::SLOTS; ++$i ) {
				$keys[] = $prefix . 'ep_slot:' . $class . ':' . $i;
			}
		}
		$values = BotStormRadar_Counters::get_multi( $keys );
		$out    = array();
		foreach ( BotStormRadar_Metrics::SENSITIVE_CLASSES as $class ) {
			if ( empty( $classes[ $class ] ) ) {
				continue;
			}
			$bits = str_repeat( "\0", intdiv( self::SLOTS, 8 ) );
			for ( $i = 0; $i < self::SLOTS; ++$i ) {
				if ( ! empty( $values[ $prefix . 'ep_slot:' . $class . ':' . $i ] ) ) {
					$byte          = intdiv( $i, 8 );
					$bits[ $byte ] = chr( ord( $bits[ $byte ] ) | ( 1 << ( $i % 8 ) ) );
				}
			}
			if ( self::count_bits( $bits ) > 0 ) {
				$out[ $class ] = bin2hex( $bits );
			}
		}
		return $out;
	}

	/** @return int Used slots: never more than the networks that were seen. */
	private static function count_bits( $bits ) {
		$count = 0;
		for ( $i = 0; $i < strlen( $bits ); ++$i ) {
			$count += substr_count( decbin( ord( $bits[ $i ] ) ), '1' );
		}
		return $count;
	}

	/**
	 * Per-class 90th percentile of requests per complete minute. Include
	 * zeroes: an unused endpoint has a normal rate of zero.
	 */
	public static function reference( array $rows ) {
		$out = array();
		foreach ( BotStormRadar_Metrics::SENSITIVE_CLASSES as $class ) {
			$counts = array();
			foreach ( $rows as $row ) {
				if ( empty( $row['incomplete'] ) ) {
					$counts[] = (int) ( $row['classes'][ $class ] ?? 0 );
				}
			}
			$out[ $class ] = BotStormRadar_Baseline::percentile( $counts, 0.9 );
		}
		return $out;
	}

	/**
	 * Read the previous finished rows of this source only. The class
	 * reference is the one saved from clean logs, else the source's daily
	 * baseline; a replay takes it from separate clean logs. Without one there is no signal: a reference taken
	 * from the minutes just before the window would absorb a lasting incident
	 * and call it normal.
	 */
	public static function evaluate( array $row, array $baseline, $source ) {
		$ref = $baseline['endpoint_p90'] ?? array();
		if ( empty( $ref ) || ! is_array( $ref ) ) {
			return null;
		}
		$minute          = (int) $row['m'];
		$past            = BotStormRadar_Storage::minutes_last( self::WINDOW - 1, $minute - 1, $source );
		$past[ $minute ] = $row;
		return self::signal( $past, $minute, $ref );
	}

	/**
	 * Pure detector. Require a whole, consecutive, complete window; an
	 * unusually high request count for the same class, activity throughout
	 * the window, and many different networks relative to requests. The
	 * latter rejects a few clients repeatedly calling the same endpoint.
	 *
	 * Once the joined sketch of the window is nearly full it can no longer
	 * tell how many networks there were, only that there were many. The share
	 * is then taken minute by minute, where the sketches are far emptier.
	 */
	public static function signal( array $rows, $minute, array $reference ) {
		for ( $m = $minute - self::WINDOW + 1; $m <= $minute; ++$m ) {
			if ( ! isset( $rows[ $m ]['endpoint_slots'] ) || ! empty( $rows[ $m ]['incomplete'] ) ) {
				return null;
			}
		}
		$best = null;
		foreach ( BotStormRadar_Metrics::SENSITIVE_CLASSES as $class ) {
			if ( ! isset( $reference[ $class ] ) ) {
				continue;
			}
			$requests   = 0;
			$active     = 0;
			$per_minute = 0.0;
			$bits       = str_repeat( "\0", intdiv( self::SLOTS, 8 ) );
			for ( $m = $minute - self::WINDOW + 1; $m <= $minute; ++$m ) {
				$requests += (int) ( $rows[ $m ]['classes'][ $class ] ?? 0 );
				$hex       = $rows[ $m ]['endpoint_slots'][ $class ] ?? '';
				if ( is_string( $hex ) && strlen( $hex ) === intdiv( self::SLOTS, 4 ) && 1 === preg_match( '/^[0-9a-f]+$/D', $hex ) ) {
					$slot_bits   = hex2bin( $hex );
					$used        = self::count_bits( $slot_bits );
					$bits        = $bits | $slot_bits;
					$active     += $used > 0 ? 1 : 0;
					$per_minute += self::estimate( $used );
				}
			}
			$used      = self::count_bits( $bits );
			$saturated = $used >= self::SATURATED;
			$networks  = self::estimate( $used );
			$normal    = max( 0.0, (float) $reference[ $class ] );
			// The used slots are a hard lower bound, whatever the estimate says.
			if ( $active < self::MIN_ACTIVE_MINUTES || $used < self::MIN_NETWORKS || $requests < $used || $requests <= self::SPIKE_FACTOR * self::WINDOW * $normal ) {
				continue;
			}
			if ( ( $saturated ? $per_minute : $networks ) / $requests < self::MIN_NETWORK_SHARE ) {
				continue;
			}
			$networks = (int) min( $requests, round( $networks ) );
			if ( null === $best || $networks > $best['networks'] ) {
				$best = array(
					'class'          => $class,
					'requests'       => $requests,
					'networks'       => $networks,
					'saturated'      => $saturated ? 1 : 0,
					'active_minutes' => $active,
					'reference'      => $normal,
				);
			}
		}
		return $best;
	}

	/**
	 * Networks behind a number of used slots, corrected for the ones that
	 * share a slot (linear counting). Held at the SATURATED figure, above
	 * which the correction is mostly noise.
	 *
	 * @param int $used
	 * @return float
	 */
	private static function estimate( $used ) {
		return -self::SLOTS * log( 1 - min( $used, self::SATURATED ) / self::SLOTS );
	}

	/** @return string Plain words for the Radar, timeline and emails. */
	public static function explain( array $signal ) {
		$text = empty( $signal['saturated'] )
			/* translators: 1: request class, 2: requests, 3: estimated number of distinct networks, 4: window in minutes, 5: reference requests per minute */
			? __( 'Sustained endpoint pressure on %1$s: %2$d requests from about %3$d different networks over %4$d minutes (normal upper rate: %5$s requests per minute). This is a separate warning signal, not a change to the storm score.', 'bot-storm-radar' )
			/* translators: 1: request class, 2: requests, 3: estimated number of distinct networks, the most the estimate can show, 4: window in minutes, 5: reference requests per minute */
			: __( 'Sustained endpoint pressure on %1$s: %2$d requests from about %3$d or more different networks over %4$d minutes (normal upper rate: %5$s requests per minute). This is a separate warning signal, not a change to the storm score.', 'bot-storm-radar' );
		return sprintf(
			$text,
			(string) $signal['class'],
			(int) $signal['requests'],
			(int) $signal['networks'],
			self::WINDOW,
			BotStormRadar_Metrics::fmt( $signal['reference'], 1 )
		);
	}
}
