<?php
/**
 * One mail when the radar cannot judge the traffic (#155). On the database
 * fallback a minute whose counters ran full is incomplete: it changes no
 * state and raises no warning or storm alert. When that goes on, the owner
 * would hear nothing at all, so a run of incomplete minutes opens an episode.
 *
 * - MINUTES incomplete minutes in a row open it; fewer stay silent.
 * - It ends after MINUTES complete minutes in a row.
 * - It gets one entry in the timeline, with the storm state unchanged.
 * - It gets one mail, at most one per MAIL_GAP seconds over all episodes. An
 *   episode that opens inside the gap is mailed once the gap is over, if it
 *   is still open and the minute is incomplete.
 * - A late tick works off several minutes at once. Only the latest of them
 *   can send the mail, so an interruption that has cleared by then is in the
 *   timeline only and leaves the hour to the next one.
 *
 * Nothing else changes: not the score, the state, the baseline or the bans.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Watches for runs of incomplete minutes and tells the owner once.
 */
class BotStormRadar_Overflow {

	const OPTION   = 'botstormradar_overflow';
	const MINUTES  = 5;
	const MAIL_GAP = 3600;

	/**
	 * The stored state, with defaults for what is missing.
	 *
	 * @return array active, mailed, full, complete, requests, minutes, started_minute, last_minute, last_mail
	 */
	public static function get_state() {
		$s = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'active'         => false, // An episode is open.
				'mailed'         => false, // The open episode has had its mail.
				'full'           => 0,     // Incomplete minutes in a row.
				'complete'       => 0,     // Complete minutes in a row, while an episode is open.
				'requests'       => 0,     // Requests in the incomplete minutes counted below.
				'minutes'        => 0,     // Incomplete minutes of this run or episode.
				'started_minute' => 0,
				'last_minute'    => 0,
				'last_mail'      => 0,     // Unix time of the last mail, over all episodes.
			)
		);
	}

	/**
	 * Feed one finished minute of the site, in order.
	 *
	 * @param array    $row    Minute row.
	 * @param int|null $now    Unix timestamp; the current time when omitted.
	 * @param bool     $latest Whether this is the latest finished minute, the only one that can send the mail.
	 * @return string '' | opened | mailed | opened+mailed | ended
	 */
	public static function observe( array $row, $now = null, $latest = true ) {
		$now    = null === $now ? time() : (int) $now;
		$minute = (int) ( $row['m'] ?? 0 );
		$full   = ! empty( $row['incomplete'] );
		$s      = self::get_state();
		$idle   = ! $s['active'] && 0 === (int) $s['full'];
		if ( $idle && ! $full ) {
			return ''; // The ordinary case: nothing to remember, nothing to write.
		}
		if ( ! $idle && $minute <= (int) $s['last_minute'] ) {
			return ''; // Seen already.
		}
		// A minute nobody computed breaks a run of either kind.
		if ( ! $idle && $minute > (int) $s['last_minute'] + 1 ) {
			$s['full']     = 0;
			$s['complete'] = 0;
		}
		$s['last_minute'] = $minute;
		$done             = array();

		if ( ! $full ) {
			$s['full'] = 0;
			if ( $s['active'] ) {
				$s['complete'] = (int) $s['complete'] + 1;
				if ( $s['complete'] >= self::MINUTES ) {
					$s['active'] = false;
					$done[]      = 'ended';
				}
			}
			self::save( $s );
			return implode( '+', $done );
		}

		if ( ! $s['active'] && 0 === (int) $s['full'] ) {
			$s['started_minute'] = $minute;
			$s['requests']       = 0;
			$s['minutes']        = 0;
		}
		$s['full']     = (int) $s['full'] + 1;
		$s['complete'] = 0;
		$s['minutes']  = (int) $s['minutes'] + 1;
		$s['requests'] = (int) $s['requests'] + (int) ( $row['total'] ?? 0 );

		if ( ! $s['active'] && $s['full'] >= self::MINUTES ) {
			$s['active'] = true;
			$s['mailed'] = false;
			BotStormRadar_Storage::add_transition( self::context( $row, $s, $now ) );
			$done[] = 'opened';
		}
		$due = $latest && $s['active'] && ! $s['mailed'] && $now - (int) $s['last_mail'] >= self::MAIL_GAP;
		// Without a recipient nothing can go out, so nothing is marked as sent.
		if ( $due && BotStormRadar_Helpers::opt( 'alert_on_storm', 1 ) && BotStormRadar_Sources::alert_recipients( BotStormRadar_Sources::SITE ) ) {
			$s['mailed']    = true;
			$s['last_mail'] = $now;
			$done[]         = 'mailed';
		}
		// Saved before the mail goes out: a mail that fails or dies is not sent again every minute.
		self::save( $s );
		if ( in_array( 'mailed', $done, true ) ) {
			BotStormRadar_Email_Alerts::send_overflow( $s );
		}
		return implode( '+', $done );
	}

	/**
	 * Store the state.
	 *
	 * @param array $s State, as get_state() returns it.
	 */
	private static function save( array $s ) {
		update_option( self::OPTION, $s, false );
	}

	/**
	 * A timeline entry whose state does not change.
	 *
	 * @param array $row Minute row that opened the episode.
	 * @param array $s   State, as get_state() returns it.
	 * @param int   $now Unix timestamp.
	 * @return array
	 */
	private static function context( array $row, array $s, $now ) {
		$state = BotStormRadar_Storm::get_state()['state'];
		$light = $row;
		unset( $light['hot'], $light['ua_top'] );
		return array(
			'source'      => BotStormRadar_Sources::SITE,
			'from'        => $state,
			'to'          => $state,
			'overflow'    => true,
			'at'          => (int) $now,
			'minute'      => (int) ( $row['m'] ?? 0 ),
			'score'       => (int) ( $row['score'] ?? 0 ),
			'explanation' => sprintf(
				/* translators: 1: number of minutes, 2: number of requests */
				__( 'Monitoring interrupted: the counter store was full in %1$d minutes in a row, with %2$s requests in them. The radar cannot tell whether this is a storm, and the state stays as it was.', 'bot-storm-radar' ),
				(int) $s['full'],
				number_format_i18n( (int) $s['requests'] )
			),
			'note'        => 'counter store full',
			'metrics'     => $light,
		);
	}
}
