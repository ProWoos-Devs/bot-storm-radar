<?php
/**
 * The default actions on a state change: send the alert. Nothing is enforced.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Default handler of storm state changes: sends the alert mails, and in the GitHub build notes each change in the debug log.
 */
class BotStormRadar_Actions_Log implements BotStormRadar_Actions {

	/**
	 * A log source (a wiki read from the web-server log) mails once its baseline holds a full day; before that it only logs (BotStormRadar_Sources::alerts_ready).
	 *
	 * @param array $ctx Context of the state change.
	 * @return bool
	 */
	private function mails( array $ctx ) {
		return BotStormRadar_Sources::alerts_ready( (string) ( $ctx['source'] ?? BotStormRadar_Sources::SITE ) );
	}

	/**
	 * Log the move to warning and send the warning alert, unless the storm alert covers it.
	 *
	 * @param array $ctx Context of the state change.
	 */
	public function on_warning( array $ctx ) {
		$this->log( $ctx );
		// A warning that turns into a storm in the same minute is reported by
		// the storm alert alone, unless storm alerts are switched off.
		$merged = 'storm' === ( $ctx['continues_to'] ?? '' ) && BotStormRadar_Helpers::opt( 'alert_on_storm', 1 );
		if ( $this->mails( $ctx ) && ! $merged && BotStormRadar_Helpers::opt( 'alert_on_warning', 1 ) ) {
			BotStormRadar_Email_Alerts::send_transition( $ctx );
		}
	}

	/**
	 * Log the move to storm and send the storm alert.
	 *
	 * @param array $ctx Context of the state change.
	 */
	public function on_storm( array $ctx ) {
		$this->log( $ctx );
		if ( $this->mails( $ctx ) && BotStormRadar_Helpers::opt( 'alert_on_storm', 1 ) ) {
			BotStormRadar_Email_Alerts::send_transition( $ctx );
		}
	}

	/**
	 * Log the move to cooling.
	 *
	 * @param array $ctx Context of the state change.
	 */
	public function on_cooling( array $ctx ) {
		$this->log( $ctx );
	}

	/**
	 * Log the return to calm and send the all-clear alert.
	 *
	 * @param array $ctx Context of the state change.
	 */
	public function on_calm( array $ctx ) {
		$this->log( $ctx );
		if ( $this->mails( $ctx ) && 'calm' === $ctx['to'] && in_array( $ctx['from'], array( 'cooling', 'storm' ), true ) && BotStormRadar_Helpers::opt( 'alert_on_calm', 1 ) ) {
			BotStormRadar_Email_Alerts::send_transition( $ctx );
		}
	}

	/**
	 * Log an escalation step. Nothing is enforced at this version.
	 *
	 * @param int   $rung Number of the escalation step.
	 * @param array $ctx  Context of the state change.
	 */
	public function escalate( $rung, array $ctx ) {
		$this->log( $ctx + array( 'note' => 'escalate rung ' . (int) $rung ) );
	}

	/**
	 * Log a de-escalation step. Nothing is enforced at this version.
	 *
	 * @param array $ctx Context of the state change.
	 */
	public function deescalate( array $ctx ) {
		$this->log( $ctx + array( 'note' => 'de-escalate' ) );
	}

	/**
	 * Note a state change for debugging. The GitHub build writes it to the PHP error log when WP_DEBUG is on; the wordpress.org build keeps no such log, and the state change is recorded in the timeline either way.
	 *
	 * @param array $ctx Context of the state change.
	 */
	private function log( array $ctx ) {
		// github-build-only:start.
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( sprintf( '[Bot Storm Radar] %s -> %s at minute %d, score %s: %s%s', $ctx['from'], $ctx['to'], $ctx['minute'], $ctx['score'], $ctx['explanation'], isset( $ctx['note'] ) ? ' [' . $ctx['note'] . ']' : '' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
		// github-build-only:end.
	}
}
