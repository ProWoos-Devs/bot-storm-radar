<?php
/**
 * Minute rows and transition log. Written by the tick only (never on the
 * request path except the self-healing inline tick, which runs after the
 * response is flushed).
 *
 * Minute rows live in hourly chunks, one non-autoloaded option per UTC hour,
 * kept for 25 hours. Each write is a few kilobytes, once a minute.
 *
 * Every method takes the source (BotStormRadar_Sources); the site is the default and
 * keeps the 0.1.x option names.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores the minute rows in hourly chunks, and the log of state changes.
 */
class BotStormRadar_Storage {

	const CHUNK_PREFIX    = 'botstormradar_min_';
	const CHUNK_INDEX     = 'botstormradar_min_chunks';
	const CHUNK_HOURS     = 25;
	const TRANSITIONS     = 'botstormradar_transitions';
	const TRANSITIONS_CAP = 200;

	/**
	 * Return the name of the option that holds the hourly chunk of a minute.
	 *
	 * @param int    $minute Minute number (Unix time divided by 60).
	 * @param string $source Source id; the site itself by default.
	 * @return string
	 */
	private static function chunk_for( $minute, $source = BotStormRadar_Sources::SITE ) {
		return BotStormRadar_Sources::option( self::CHUNK_PREFIX, $source ) . gmdate( 'YmdH', $minute * 60 );
	}

	/**
	 * Store a finished minute's row and drop the oldest chunks.
	 *
	 * @param array  $row    Must carry 'm' (minute id).
	 * @param string $source Source id; the site itself by default.
	 */
	public static function add_minute( array $row, $source = BotStormRadar_Sources::SITE ) {
		$minute           = (int) $row['m'];
		$name             = self::chunk_for( $minute, $source );
		$chunk            = get_option( $name, array() );
		$chunk            = is_array( $chunk ) ? $chunk : array();
		$chunk[ $minute ] = $row;
		ksort( $chunk );
		if ( false === get_option( $name, false ) ) {
			add_option( $name, $chunk, '', false );
		} else {
			update_option( $name, $chunk, false );
		}

		$index_name = BotStormRadar_Sources::option( self::CHUNK_INDEX, $source );
		$index      = get_option( $index_name, array() );
		$index      = is_array( $index ) ? $index : array();
		if ( ! in_array( $name, $index, true ) ) {
			$index[] = $name;
			sort( $index );
			$excess = count( $index ) - self::CHUNK_HOURS;
			for ( $i = 0; $i < $excess; $i++ ) {
				$old = array_shift( $index );
				delete_option( $old );
			}
			update_option( $index_name, $index, false );
		}
	}

	/**
	 * Minute rows for the last $n minutes ending at $until (inclusive), keyed by minute id, oldest first. Missing minutes are absent.
	 *
	 * @param int      $n      Number of minutes.
	 * @param int|null $until  Last minute number to include, or null for the last finished minute.
	 * @param string   $source Source id; the site itself by default.
	 * @return array
	 */
	public static function minutes_last( $n, $until = null, $source = BotStormRadar_Sources::SITE ) {
		$until = null === $until ? BotStormRadar_Helpers::minute() - 1 : (int) $until;
		$from  = $until - (int) $n + 1;
		$rows  = array();
		$seen  = array();
		for ( $m = $from; $m <= $until; $m += 60 ) {
			$name          = self::chunk_for( $m, $source );
			$seen[ $name ] = true;
		}
		$seen[ self::chunk_for( $until, $source ) ] = true;
		foreach ( array_keys( $seen ) as $name ) {
			$chunk = get_option( $name, array() );
			if ( ! is_array( $chunk ) ) {
				continue;
			}
			foreach ( $chunk as $m => $row ) {
				if ( $m >= $from && $m <= $until ) {
					$rows[ (int) $m ] = $row;
				}
			}
		}
		ksort( $rows );
		return $rows;
	}

	/**
	 * Every stored minute row for a UTC date (baseline day summaries).
	 *
	 * @param string $ymd    UTC date as YYYYMMDD.
	 * @param string $source Source id; the site itself by default.
	 * @return array
	 */
	public static function minutes_for_day( $ymd, $source = BotStormRadar_Sources::SITE ) {
		$rows   = array();
		$prefix = BotStormRadar_Sources::option( self::CHUNK_PREFIX, $source );
		for ( $h = 0; $h < 24; $h++ ) {
			$chunk = get_option( $prefix . $ymd . sprintf( '%02d', $h ), array() );
			if ( is_array( $chunk ) ) {
				foreach ( $chunk as $m => $row ) {
					$rows[ (int) $m ] = $row;
				}
			}
		}
		ksort( $rows );
		return $rows;
	}

	/**
	 * Add a state change to the log, newest first.
	 *
	 * @param array  $t      from, to, at, minute, score, explanation, metrics.
	 * @param string $source Source id; the site itself by default.
	 */
	public static function add_transition( array $t, $source = BotStormRadar_Sources::SITE ) {
		$name = BotStormRadar_Sources::option( self::TRANSITIONS, $source );
		$log  = get_option( $name, array() );
		$log  = is_array( $log ) ? $log : array();
		array_unshift( $log, $t );
		if ( count( $log ) > self::TRANSITIONS_CAP ) {
			$log = array_slice( $log, 0, self::TRANSITIONS_CAP );
		}
		if ( false === get_option( $name, false ) ) {
			add_option( $name, $log, '', false );
		} else {
			update_option( $name, $log, false );
		}
	}

	/**
	 * Return the latest state changes, newest first.
	 *
	 * @param int    $n      Most entries to return.
	 * @param string $source Source id; the site itself by default.
	 * @return array Newest first.
	 */
	public static function transitions( $n = 50, $source = BotStormRadar_Sources::SITE ) {
		$log = get_option( BotStormRadar_Sources::option( self::TRANSITIONS, $source ), array() );
		return is_array( $log ) ? array_slice( $log, 0, $n ) : array();
	}

	/**
	 * Remove every stored row, transition and chunk of a source (tests, reset).
	 *
	 * @param string $source Source id; the site itself by default.
	 */
	public static function clear( $source = BotStormRadar_Sources::SITE ) {
		$index_name = BotStormRadar_Sources::option( self::CHUNK_INDEX, $source );
		$index      = get_option( $index_name, array() );
		if ( is_array( $index ) ) {
			foreach ( $index as $name ) {
				delete_option( $name );
			}
		}
		delete_option( $index_name );
		delete_option( BotStormRadar_Sources::option( self::TRANSITIONS, $source ) );
	}
}
