<?php
/**
 * Learned baseline (design v1, 5.3): median distinct IPs per minute and the
 * normal asset ratio, learned over the first seven days from daily medians
 * of the stored minute rows, then frozen. Shown beside each threshold, and
 * used by the score to decide what "a lot of addresses" means on this site.
 * One baseline per source (BotStormRadar_Sources); the site keeps the 0.1.x option.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BotStormRadar_Baseline {

	const OPTION     = 'botstormradar_baseline';
	const LEARN_DAYS = 7;
	const KEEP_DAYS  = 14;

	/**
	 * @param string $source
	 * @return string
	 */
	private static function option_name( $source ) {
		return BotStormRadar_Sources::option( self::OPTION, $source );
	}

	/**
	 * @param string $source
	 * @return array
	 */
	public static function get( $source = BotStormRadar_Sources::SITE ) {
		$b = get_option( self::option_name( $source ), array() );
		$b = is_array( $b ) ? $b : array();
		return wp_parse_args(
			$b,
			array(
				'started'  => 0,
				'days'     => array(),
				'learned'  => null,
				'last_day' => '',
			)
		);
	}

	/**
	 * @param string $source
	 */
	public static function ensure_started( $source = BotStormRadar_Sources::SITE ) {
		$b = self::get( $source );
		if ( empty( $b['started'] ) ) {
			$b['started'] = time();
			update_option( self::option_name( $source ), $b, false );
		}
	}

	/**
	 * Forget everything and start learning again.
	 *
	 * @param string $source
	 */
	public static function reset( $source = BotStormRadar_Sources::SITE ) {
		update_option(
			self::option_name( $source ),
			array(
				'started'  => time(),
				'days'     => array(),
				'learned'  => null,
				'last_day' => '',
			),
			false
		);
	}

	/**
	 * Called by the tick. When the UTC day has rolled over since the last
	 * summary, summarize yesterday from its minute rows.
	 *
	 * @param int    $now
	 * @param string $source
	 */
	public static function maybe_rollover( $now, $source = BotStormRadar_Sources::SITE ) {
		$b         = self::get( $source );
		$yesterday = gmdate( 'Y-m-d', $now - 86400 );
		if ( $b['last_day'] === $yesterday || gmdate( 'Y-m-d', $now ) === gmdate( 'Y-m-d', (int) $b['started'] ) ) {
			return;
		}
		$rows = BotStormRadar_Storage::minutes_for_day( str_replace( '-', '', $yesterday ), $source );
		// Minutes whose counters ran full undercount the addresses: not learned from.
		$rows = array_filter(
			$rows,
			function ( $r ) {
				return empty( $r['incomplete'] );
			}
		);
		if ( count( $rows ) < 60 ) {
			// Less than an hour of data: skip the day rather than learn from noise.
			$b['last_day'] = $yesterday;
			update_option( self::option_name( $source ), $b, false );
			return;
		}
		$ips   = array();
		$asset = array();
		foreach ( $rows as $r ) {
			$ips[] = (int) ( $r['ips'] ?? 0 );
			if ( (int) ( $r['html_ips'] ?? 0 ) >= 5 ) {
				$asset[] = (float) ( $r['asset_ratio'] ?? 0 );
			}
		}
		$b['days'][ $yesterday ] = array(
			'ips_median'   => self::median( $ips ),
			'ips_p90'      => self::percentile( $ips, 0.9 ),
			'asset_median' => empty( $asset ) ? null : self::median( $asset ),
			'endpoint_p90' => BotStormRadar_Endpoint_Pressure::reference( $rows ),
			'minutes'      => count( $rows ),
		);
		ksort( $b['days'] );
		$excess = count( $b['days'] ) - self::KEEP_DAYS;
		for ( $i = 0; $i < $excess; $i++ ) {
			array_shift( $b['days'] );
		}
		$b['last_day'] = $yesterday;

		if ( null === $b['learned'] && count( $b['days'] ) >= self::LEARN_DAYS ) {
			$b['learned']               = self::summarize( array_slice( $b['days'], -self::LEARN_DAYS, null, true ) );
			$b['learned']['learned_at'] = $now;
		}
		// Existing installations may already have a frozen global baseline.
		// Learn the endpoint reference independently, without changing it.
		$endpoint_days = self::endpoint_days( $b['days'] );
		if ( is_array( $b['learned'] ) && empty( $b['learned']['endpoint_p90'] ) && count( $endpoint_days ) >= self::LEARN_DAYS ) {
			$b['learned']['endpoint_p90'] = self::summarize_endpoints( array_slice( $endpoint_days, -self::LEARN_DAYS ) );
		}
		update_option( self::option_name( $source ), $b, false );
	}

	/**
	 * @param array $days
	 * @return array
	 */
	private static function summarize( array $days ) {
		$ips = array();
		$p90 = array();
		$ast = array();
		foreach ( $days as $d ) {
			$ips[] = (float) $d['ips_median'];
			$p90[] = (float) $d['ips_p90'];
			if ( null !== $d['asset_median'] ) {
				$ast[] = (float) $d['asset_median'];
			}
		}
		return array(
			'ips_median'   => self::median( $ips ),
			'ips_p90'      => self::median( $p90 ),
			'asset_median' => empty( $ast ) ? null : self::median( $ast ),
			'days'         => count( $days ),
		);
	}

	/** @return array Days with the new reference; pre-upgrade days do not count. */
	private static function endpoint_days( array $days ) {
		return array_filter( $days, function ( $day ) {
			return ! empty( $day['endpoint_p90'] );
		} );
	}

	/**
	 * The rates per sensitive class this source learned by itself: frozen, or
	 * provisional while it is learning, or empty before the first day.
	 *
	 * @param string $source
	 * @return array
	 */
	public static function learned_endpoints( $source = BotStormRadar_Sources::SITE ) {
		$b = self::get( $source );
		return ! empty( $b['learned']['endpoint_p90'] ) ? $b['learned']['endpoint_p90'] : self::summarize_endpoints( self::endpoint_days( $b['days'] ) );
	}

	/** @return array Median of daily upper rates for each sensitive class. */
	public static function summarize_endpoints( array $days ) {
		$out = array();
		foreach ( BotStormRadar_Metrics::SENSITIVE_CLASSES as $class ) {
			$values = array();
			foreach ( $days as $day ) {
				if ( isset( $day['endpoint_p90'][ $class ] ) ) {
					$values[] = (float) $day['endpoint_p90'][ $class ];
				}
			}
			if ( $values ) {
				$out[ $class ] = self::median( $values );
			}
		}
		return $out;
	}

	/**
	 * What the score should use right now: the frozen values once learned,
	 * otherwise the provisional figure from whatever days exist, otherwise
	 * nothing (the score then falls back to the minimum-IPs setting).
	 *
	 * The rates per sensitive class are the ones saved from clean logs when
	 * there are any, whatever the rest of the baseline says.
	 *
	 * @param string $source
	 * @return array {ips_median, ips_p90, asset_median, days, status, endpoint_p90}
	 */
	public static function effective( $source = BotStormRadar_Sources::SITE ) {
		$b            = self::get( $source );
		$saved        = BotStormRadar_Endpoint_Pressure::saved_rates( $source );
		$endpoint_p90 = $saved ? $saved['rates'] : self::learned_endpoints( $source );
		if ( is_array( $b['learned'] ) ) {
			return array_merge( $b['learned'], array( 'endpoint_p90' => $endpoint_p90, 'status' => 'learned' ) );
		}
		if ( ! empty( $b['days'] ) ) {
			return self::summarize( $b['days'] ) + array( 'endpoint_p90' => $endpoint_p90, 'status' => 'learning' );
		}
		return array(
			'ips_median'   => null,
			'ips_p90'      => null,
			'asset_median' => null,
			'days'         => 0,
			'endpoint_p90' => $endpoint_p90,
			'status'       => 'learning',
		);
	}

	/**
	 * @param array $values
	 * @return float
	 */
	public static function median( array $values ) {
		return self::percentile( $values, 0.5 );
	}

	/**
	 * @param array $values
	 * @param float $p
	 * @return float
	 */
	public static function percentile( array $values, $p ) {
		if ( empty( $values ) ) {
			return 0.0;
		}
		sort( $values );
		$n   = count( $values );
		$pos = ( $n - 1 ) * $p;
		$lo  = (int) floor( $pos );
		$hi  = (int) ceil( $pos );
		if ( $lo === $hi ) {
			return (float) $values[ $lo ];
		}
		return (float) $values[ $lo ] + ( $pos - $lo ) * ( (float) $values[ $hi ] - (float) $values[ $lo ] );
	}
}
