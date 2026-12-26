<?php
/**
 * A separate warning signal for sustained distributed traffic to a sensitive
 * request class. A small network sketch per class and minute lets us join
 * finished minutes without retaining a list of visitor addresses or summing
 * the same network over and over. Collisions only undercount networks.
 * Nothing here changes the minute score, bans addresses or starts a storm.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BotStormRadar_Endpoint_Pressure {

	const WINDOW             = 10;
	const REFERENCE_MINUTES  = 60;
	const SLOTS              = 64;
	const MIN_NETWORKS       = 12;
	const MIN_ACTIVE_MINUTES = 8;
	const MIN_NETWORK_SHARE  = 0.5;
	const SPIKE_FACTOR       = 3;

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

	/** @return int Conservative lower bound, not an estimate of all networks. */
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
	 * Read the previous finished rows of this source only. Before a daily
	 * endpoint baseline exists, compare with a separate preceding hour of
	 * complete data (also makes an offline log replay self-contained).
	 * Historical rows from earlier plugin versions can be reference counts,
	 * but cannot supply the network evidence in the current window.
	 */
	public static function evaluate( array $row, array $baseline, $source ) {
		$minute = (int) $row['m'];
		$ref    = $baseline['endpoint_p90'] ?? array();
		$past   = BotStormRadar_Storage::minutes_last( self::WINDOW - 1, $minute - 1, $source );
		$past[ $minute ] = $row;
		if ( count( $past ) !== self::WINDOW ) {
			return null;
		}
		foreach ( $past as $previous ) {
			if ( ! isset( $previous['endpoint_slots'] ) || ! empty( $previous['incomplete'] ) ) {
				return null;
			}
		}
		if ( empty( $ref ) ) {
			$history = BotStormRadar_Storage::minutes_last( self::REFERENCE_MINUTES, $minute - self::WINDOW, $source );
			if ( count( $history ) !== self::REFERENCE_MINUTES ) {
				return null;
			}
			foreach ( $history as $previous ) {
				if ( ! empty( $previous['incomplete'] ) ) {
					return null;
				}
			}
			$ref = self::reference( $history );
		}
		return self::signal( $past, $minute, $ref );
	}

	/**
	 * Pure detector. Require a whole, consecutive, complete window; an
	 * unusually high request count for the same class, activity throughout
	 * the window, and many different networks relative to requests. The
	 * latter rejects a few clients repeatedly calling the same endpoint.
	 * A busy class with a saturated sketch is intentionally not inferred
	 * to be distributed by this slow-traffic rule.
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
			$requests = 0;
			$active   = 0;
			$bits     = str_repeat( "\0", intdiv( self::SLOTS, 8 ) );
			for ( $m = $minute - self::WINDOW + 1; $m <= $minute; ++$m ) {
				$requests += (int) ( $rows[ $m ]['classes'][ $class ] ?? 0 );
				$hex       = $rows[ $m ]['endpoint_slots'][ $class ] ?? '';
				if ( is_string( $hex ) && strlen( $hex ) === intdiv( self::SLOTS, 4 ) && 1 === preg_match( '/^[0-9a-f]+$/D', $hex ) ) {
					$slot_bits = hex2bin( $hex );
					$bits      = $bits | $slot_bits;
					$active   += self::count_bits( $slot_bits ) > 0 ? 1 : 0;
				}
			}
			$networks = self::count_bits( $bits );
			$normal   = max( 0.0, (float) $reference[ $class ] );
			if ( $active < self::MIN_ACTIVE_MINUTES || $networks < self::MIN_NETWORKS || $requests < $networks || $networks / $requests < self::MIN_NETWORK_SHARE || $requests <= self::SPIKE_FACTOR * self::WINDOW * $normal ) {
				continue;
			}
			if ( null === $best || $networks > $best['networks'] ) {
				$best = array( 'class' => $class, 'requests' => $requests, 'networks' => $networks, 'active_minutes' => $active, 'reference' => $normal );
			}
		}
		return $best;
	}

	/** @return string Plain words for the Radar, timeline and emails. */
	public static function explain( array $signal ) {
		return sprintf(
			/* translators: 1: request class, 2: requests, 3: lower bound of distinct networks, 4: window in minutes, 5: reference requests per minute */
			__( 'Sustained endpoint pressure on %1$s: %2$d requests from at least %3$d different networks over %4$d minutes (normal upper rate: %5$s requests per minute). This is a separate warning signal, not a change to the storm score.', 'bot-storm-radar' ),
			(string) $signal['class'],
			(int) $signal['requests'],
			(int) $signal['networks'],
			self::WINDOW,
			BotStormRadar_Metrics::fmt( $signal['reference'], 1 )
		);
	}
}
