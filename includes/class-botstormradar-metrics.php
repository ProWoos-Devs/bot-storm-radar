<?php
/**
 * Swarm metrics (design v1, 5.3), computed per finished minute from
 * counters only, never from a per-IP scan:
 *
 *  - single-hit ratio: distinct addresses that made exactly one request,
 *    over all distinct addresses;
 *  - asset ratio: addresses that fetched the beacon over addresses that were
 *    served an HTML page (capped at 1; page caches make it exceed 1);
 *  - user-agent evenness: normalized entropy of the request spread across
 *    the user-agent strings seen, weighted by how few strings serve how many
 *    addresses (one operator rotating six strings over a huge pool);
 *  - error pressure: 5xx plus slow responses over all requests;
 *  - endpoint concentration: the largest share held by one sensitive class
 *    (search, xmlrpc, REST, login, register, comment, cart, checkout, 404,
 *    admin-ajax, wc-ajax, and for a MediaWiki log source special pages and
 *    old revisions).
 *
 * The storm score combines them, gated by volume against the learned
 * baseline so a quiet minute with three single-hit visitors scores zero.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BotStormRadar_Metrics {

	const SENSITIVE_CLASSES = array( 'search', 'xmlrpc', 'rest', 'login', 'register', 'comment', 'cart', 'checkout', '404', 'admin-ajax', 'wc-ajax', 'special', 'revision' );

	const WEIGHTS = array(
		'single_hit'    => 0.35,
		'asset_gap'     => 0.35,
		'ua_evenness'   => 0.10,
		'error'         => 0.10,
		'concentration' => 0.10,
	);

	/**
	 * Fewer HTML-serving addresses than this and the asset ratio says nothing.
	 */
	const MIN_HTML_IPS_FOR_ASSET = 5;

	/**
	 * Read one minute's counters and compute the row the tick stores.
	 *
	 * @param int        $minute
	 * @param array|null $opts     Plugin options (defaults to stored).
	 * @param array|null $baseline Baseline (defaults to the source's effective one).
	 * @param string     $source Source whose previous rows supply the endpoint window.
	 * @return array
	 */
	public static function compute_minute( $minute, $opts = null, $baseline = null, $source = BotStormRadar_Sources::SITE ) {
		$opts     = null === $opts ? BotStormRadar_Helpers::get_options() : $opts;
		$baseline = null === $baseline ? BotStormRadar_Baseline::effective( $source ) : $baseline;
		$minute   = (int) $minute;
		$p        = 'm:' . $minute . ':';
		$base     = array( 'total', 'ips', 'multi', 'nets', 'uas', 'sessions', 'html_ips', 'beacon_ips', 'err5', 'slow', 'refused', 'gate_probe', 'gate_ban' );
		$keys     = array();
		foreach ( $base as $k ) {
			$keys[] = $p . $k;
		}
		$classes = BotStormRadar_Classifier::known_classes();
		foreach ( $classes as $c ) {
			$keys[] = $p . 'c:' . $c;
		}
		$bots = array_keys( BotStormRadar_Good_Bots::bots() );
		foreach ( $bots as $b ) {
			foreach ( array( 'verified', 'fake', 'pending', 'unchecked' ) as $v ) {
				$keys[] = $p . 'bot:' . $b . ':' . $v;
			}
		}
		$vals = BotStormRadar_Counters::get_multi( $keys );

		$row = array( 'm' => $minute );
		foreach ( $base as $k ) {
			$row[ $k ] = (int) ( $vals[ $p . $k ] ?? 0 );
		}
		$row['single'] = max( 0, $row['ips'] - $row['multi'] );
		// The counter store ran full during this minute: the per-address
		// figures cover only the addresses that fit. The row is kept for
		// display, and the baseline and the state machine leave it out.
		if ( BotStormRadar_Counters::minute_full( $minute ) ) {
			$row['incomplete'] = 1;
		}

		$row['classes'] = array();
		foreach ( $classes as $c ) {
			$n = (int) ( $vals[ $p . 'c:' . $c ] ?? 0 );
			if ( $n > 0 ) {
				$row['classes'][ $c ] = $n;
			}
		}
		$row['bots'] = array();
		foreach ( $bots as $b ) {
			$set = array();
			foreach ( array( 'verified', 'fake', 'pending', 'unchecked' ) as $v ) {
				$n = (int) ( $vals[ $p . 'bot:' . $b . ':' . $v ] ?? 0 );
				if ( $n > 0 ) {
					$set[ $v ] = $n;
				}
			}
			if ( $set ) {
				$row['bots'][ $b ] = $set;
			}
		}

		// User-agent distribution from the bounded registry.
		$row['ua_top']  = array();
		$row['ua_even'] = 0.0;
		$reg            = BotStormRadar_Counters::get_value( $p . 'ua_reg', array() );
		if ( is_array( $reg ) && ! empty( $reg ) ) {
			$ua_keys = array();
			foreach ( array_keys( $reg ) as $h ) {
				$ua_keys[] = $p . 'ua:' . $h;
			}
			$counts = BotStormRadar_Counters::get_multi( $ua_keys );
			$dist   = array();
			foreach ( $reg as $h => $sample ) {
				$n = (int) ( $counts[ $p . 'ua:' . $h ] ?? 0 );
				if ( $n > 0 ) {
					$dist[ $h ] = $n;
				}
			}
			arsort( $dist );
			foreach ( array_slice( $dist, 0, 5, true ) as $h => $n ) {
				$row['ua_top'][] = array( (string) $reg[ $h ], $n );
			}
			$row['ua_even'] = self::normalized_entropy( array_values( $dist ) );
		}

		// Hot keys for the dashboard (present only when something got hot).
		$row['hot'] = array();
		foreach ( array( 'ips', 'nets' ) as $kind ) {
			$hot = BotStormRadar_Counters::get_value( $p . 'hot_' . $kind, array() );
			if ( is_array( $hot ) && ! empty( $hot ) ) {
				$hk = array();
				foreach ( array_keys( $hot ) as $k ) {
					$hk[] = $p . ( 'ips' === $kind ? 'ip:' : 'net:' ) . $k;
				}
				$hc  = BotStormRadar_Counters::get_multi( $hk );
				$out = array();
				foreach ( array_keys( $hot ) as $k ) {
					$out[ $k ] = (int) ( $hc[ $p . ( 'ips' === $kind ? 'ip:' : 'net:' ) . $k ] ?? 0 );
				}
				arsort( $out );
				$row['hot'][ $kind ] = array_slice( $out, 0, 20, true );
			}
		}

		$row = self::score( $row, $opts, $baseline );
		if ( BotStormRadar_Endpoint_Pressure::enabled( $opts ) && empty( $row['incomplete'] ) ) {
			$row['endpoint_slots'] = BotStormRadar_Endpoint_Pressure::snapshot( $p, $row['classes'] );
			$signal                = BotStormRadar_Endpoint_Pressure::evaluate( $row, $baseline, $source );
			if ( null !== $signal ) {
				$row['endpoint_pressure'] = $signal;
			}
		}
		return $row;
	}

	/**
	 * Derive the ratios, the volume gate and the storm score for a row.
	 * Pure: tests feed synthetic rows.
	 *
	 * @param array      $row
	 * @param array|null $opts     Plugin options (defaults to stored).
	 * @param array|null $baseline Baseline (defaults to the effective one).
	 * @return array
	 */
	public static function score( array $row, $opts = null, $baseline = null ) {
		$opts     = null === $opts ? BotStormRadar_Helpers::get_options() : $opts;
		$baseline = null === $baseline ? BotStormRadar_Baseline::effective() : $baseline;

		$ips      = (int) ( $row['ips'] ?? 0 );
		$total    = (int) ( $row['total'] ?? 0 );
		$single   = (int) ( $row['single'] ?? max( 0, $ips - (int) ( $row['multi'] ?? 0 ) ) );
		$html_ips = (int) ( $row['html_ips'] ?? 0 );
		$beacons  = (int) ( $row['beacon_ips'] ?? 0 );
		$uas      = (int) ( $row['uas'] ?? 0 );

		$row['shr']         = $ips > 0 ? round( $single / $ips, 4 ) : 0.0;
		$row['asset_ratio'] = $html_ips > 0 ? round( min( 1.0, $beacons / $html_ips ), 4 ) : null;
		$row['ep']          = $total > 0 ? round( ( (int) ( $row['err5'] ?? 0 ) + (int) ( $row['slow'] ?? 0 ) ) / $total, 4 ) : 0.0;

		$row['conc']      = 0.0;
		$row['top_class'] = '';
		if ( $total > 0 && ! empty( $row['classes'] ) ) {
			foreach ( self::SENSITIVE_CLASSES as $c ) {
				$share = ( (int) ( $row['classes'][ $c ] ?? 0 ) ) / $total;
				if ( $share > $row['conc'] ) {
					$row['conc']      = round( $share, 4 );
					$row['top_class'] = $c;
				}
			}
		}

		// Few strings serving many addresses: the factor is 1 when the
		// user-agent count is negligible next to the address count and 0
		// once there is at least one string per ten addresses.
		$share_factor = $ips > 0 ? BotStormRadar_Helpers::clamp( 1 - ( $uas / $ips ) * 10, 0, 1 ) : 0.0;
		$ua_flat      = round( (float) ( $row['ua_even'] ?? 0 ) * $share_factor, 4 );

		// Volume gate against the baseline.
		$min_ips     = max( 1, (int) ( $opts['min_distinct_ips'] ?? 30 ) );
		$spike       = max( 1.5, (float) ( $opts['spike_factor'] ?? 4 ) );
		$ref         = ! empty( $baseline['ips_median'] ) ? max( (float) $baseline['ips_median'], 1.0 ) : (float) $min_ips;
		$row['vol']  = round( $ips / $ref, 3 );
		$row['gate'] = $ips < $min_ips ? 0.0 : round( BotStormRadar_Helpers::clamp( ( $row['vol'] - 1 ) / ( $spike - 1 ), 0, 1 ), 4 );

		$ep_storm     = max( 0.01, (float) ( $opts['error_pressure_storm'] ?? 0.5 ) );
		$terms        = array(
			'single_hit'    => round( self::WEIGHTS['single_hit'] * $row['shr'], 4 ),
			'asset_gap'     => ( null !== $row['asset_ratio'] && $html_ips >= self::MIN_HTML_IPS_FOR_ASSET ) ? round( self::WEIGHTS['asset_gap'] * ( 1 - $row['asset_ratio'] ), 4 ) : 0.0,
			'ua_evenness'   => round( self::WEIGHTS['ua_evenness'] * $ua_flat, 4 ),
			'error'         => round( self::WEIGHTS['error'] * BotStormRadar_Helpers::clamp( $row['ep'] / $ep_storm, 0, 1 ), 4 ),
			'concentration' => round( self::WEIGHTS['concentration'] * $row['conc'], 4 ),
		);
		$row['terms'] = $terms;
		$row['raw']   = round( array_sum( $terms ), 4 );
		$row['score'] = (int) round( 100 * $row['gate'] * $row['raw'] );

		return $row;
	}

	/**
	 * Plain-words explanation of a row, naming the signals in descending
	 * order of contribution.
	 *
	 * @param array      $row
	 * @param array|null $baseline
	 * @return string
	 */
	public static function explain( array $row, $baseline = null ) {
		$baseline = null === $baseline ? BotStormRadar_Baseline::effective() : $baseline;
		$terms    = is_array( $row['terms'] ?? null ) ? $row['terms'] : array();
		arsort( $terms );
		$parts = array();
		foreach ( $terms as $name => $contrib ) {
			if ( $contrib <= 0 ) {
				continue;
			}
			switch ( $name ) {
				case 'single_hit':
					/* translators: 1: single-hit ratio, 2: number of addresses with exactly one request, 3: number of distinct addresses */
					$parts[] = sprintf( __( 'single-hit ratio %1$s (%2$d of %3$d addresses made exactly one request)', 'bot-storm-radar' ), self::fmt( $row['shr'] ?? 0 ), (int) ( $row['single'] ?? 0 ), (int) ( $row['ips'] ?? 0 ) );
					break;
				case 'asset_gap':
					/* translators: 1: asset ratio, 2: number of addresses that fetched the beacon, 3: number of addresses served HTML */
					$parts[] = sprintf( __( 'asset ratio %1$s (%2$d addresses fetched the beacon for %3$d served HTML)', 'bot-storm-radar' ), self::fmt( $row['asset_ratio'] ?? 0 ), (int) ( $row['beacon_ips'] ?? 0 ), (int) ( $row['html_ips'] ?? 0 ) );
					break;
				case 'ua_evenness':
					/* translators: 1: evenness value, 2: number of distinct user-agent strings */
					$parts[] = sprintf( __( 'user-agent evenness %1$s over %2$d strings', 'bot-storm-radar' ), self::fmt( $row['ua_even'] ?? 0 ), (int) ( $row['uas'] ?? 0 ) );
					break;
				case 'error':
					/* translators: 1: error pressure, 2: number of 5xx responses, 3: number of slow responses, 4: number of requests */
					$parts[] = sprintf( __( 'error pressure %1$s (%2$d 5xx, %3$d slow of %4$d)', 'bot-storm-radar' ), self::fmt( $row['ep'] ?? 0 ), (int) ( $row['err5'] ?? 0 ), (int) ( $row['slow'] ?? 0 ), (int) ( $row['total'] ?? 0 ) );
					break;
				case 'concentration':
					/* translators: 1: concentration ratio, 2: name of the request class */
					$parts[] = sprintf( __( 'concentration %1$s on %2$s', 'bot-storm-radar' ), self::fmt( $row['conc'] ?? 0 ), (string) ( $row['top_class'] ?? '' ) );
					break;
			}
		}
		$ref = ! empty( $baseline['ips_median'] )
			/* translators: %s: baseline median of distinct addresses per minute */
			? sprintf( __( 'baseline %s', 'bot-storm-radar' ), self::fmt( $baseline['ips_median'], 0 ) )
			: __( 'no baseline yet, using the minimum-addresses setting', 'bot-storm-radar' );
		/* translators: 1: number of distinct addresses, 2: reference volume ("baseline N" or the no-baseline note), 3: multiple of the reference, 4: gate value */
		$volume = sprintf( __( 'Volume: %1$d distinct addresses in the minute, %2$s (%3$s×), gate %4$s.', 'bot-storm-radar' ), (int) ( $row['ips'] ?? 0 ), $ref, self::fmt( $row['vol'] ?? 0, 1 ), self::fmt( $row['gate'] ?? 0 ) );
		if ( (int) ( $row['refused'] ?? 0 ) > 0 ) {
			/* translators: %d: number of requests */
			$volume .= ' ' . sprintf( __( '%d requests refused by the web server (403, 429, 444) are not counted.', 'bot-storm-radar' ), (int) $row['refused'] );
		}
		$gate = (int) ( $row['gate_probe'] ?? 0 ) + (int) ( $row['gate_ban'] ?? 0 );
		if ( $gate > 0 ) {
			/* translators: 1: number of requests refused by the gate, 2: probes among them, 3: requests from banned addresses among them */
			$volume .= ' ' . sprintf( __( '%1$d requests refused by the gate (%2$d probes, %3$d from banned addresses) are not counted.', 'bot-storm-radar' ), $gate, (int) ( $row['gate_probe'] ?? 0 ), (int) ( $row['gate_ban'] ?? 0 ) );
		}

		if ( ! empty( $row['incomplete'] ) ) {
			$volume .= ' ' . __( 'This minute is incomplete: the counter store was full, so the addresses beyond its limit were not counted. It is left out of the baseline and does not change the state.', 'bot-storm-radar' );
		}

		if ( ! empty( $row['endpoint_pressure'] ) ) {
			$volume .= ' ' . BotStormRadar_Endpoint_Pressure::explain( $row['endpoint_pressure'] );
		}

		if ( empty( $parts ) ) {
			/* translators: 1: storm score, 2: the volume sentence */
			return sprintf( __( 'Storm score %1$d: no minute-score signal fired. %2$s', 'bot-storm-radar' ), (int) ( $row['score'] ?? 0 ), $volume );
		}
		/* translators: 1: storm score, 2: list of the signals that fired, 3: the volume sentence */
		return sprintf( __( 'Storm score %1$d: %2$s. %3$s', 'bot-storm-radar' ), (int) ( $row['score'] ?? 0 ), implode( ', ', $parts ), $volume );
	}

	/**
	 * Shannon entropy over counts, normalized to 0..1 by log(n).
	 *
	 * @param array $counts
	 * @return float
	 */
	public static function normalized_entropy( array $counts ) {
		$counts = array_values(
			array_filter(
				array_map( 'intval', $counts ),
				function ( $c ) {
					return $c > 0;
				}
			)
		);
		$n      = count( $counts );
		if ( $n < 2 ) {
			return 0.0;
		}
		$sum = array_sum( $counts );
		$h   = 0.0;
		foreach ( $counts as $c ) {
			$p  = $c / $sum;
			$h -= $p * log( $p );
		}
		return round( $h / log( $n ), 4 );
	}

	/**
	 * @param float $v
	 * @param int   $d
	 * @return string
	 */
	public static function fmt( $v, $d = 2 ) {
		return number_format_i18n( (float) $v, $d );
	}
}
