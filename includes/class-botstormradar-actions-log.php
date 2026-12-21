<?php
/**
 * The v0.1 actions: log the transition and send the alert. Nothing is enforced.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BotStormRadar_Actions_Log implements BotStormRadar_Actions {

	/**
	 * A log source (a wiki read from the web-server log) mails once its
	 * baseline holds a full day; before that it only logs (BotStormRadar_Sources::alerts_ready).
	 *
	 * @param array $ctx
	 * @return bool
	 */
	private function mails( array $ctx ) {
		return BotStormRadar_Sources::alerts_ready( (string) ( $ctx['source'] ?? BotStormRadar_Sources::SITE ) );
	}

	public function on_warning( array $ctx ) {
		$this->log( $ctx );
		$this->begin( $ctx );
		// A warning that turns into a storm in the same minute is reported by
		// the storm alert alone, unless storm alerts are switched off.
		$merged = 'storm' === ( $ctx['continues_to'] ?? '' ) && BotStormRadar_Helpers::opt( 'alert_on_storm', 1 );
		if ( $this->mails( $ctx ) && BotStormRadar_Helpers::opt( 'alert_on_warning', 1 ) ) {
			if ( ! $merged ) {
				$this->alert( 'warning', $ctx );
			} elseif ( BotStormRadar_Mail_Filter::covers( $ctx ) && ! BotStormRadar_Mail_Filter::legacy() ) {
				// Held too (or, with the filter off, kept for the trial), so it
				// is due again if storm emails are switched off before the
				// storm mail goes out.
				BotStormRadar_Mail_Filter::hold( 'warning', $ctx, ! BotStormRadar_Mail_Filter::enabled(), false, true );
			}
		}
	}

	public function on_storm( array $ctx ) {
		$this->log( $ctx );
		$this->begin( $ctx );
		if ( $this->mails( $ctx ) && BotStormRadar_Helpers::opt( 'alert_on_storm', 1 ) ) {
			$this->alert( 'storm', $ctx );
		}
	}

	/**
	 * The episode starts when the state leaves calm, whichever alert is sent.
	 *
	 * @param array $ctx
	 */
	private function begin( array $ctx ) {
		if ( 'calm' === ( $ctx['from'] ?? '' ) && $this->mails( $ctx ) && BotStormRadar_Mail_Filter::covers( $ctx ) ) {
			BotStormRadar_Mail_Filter::begin( (int) $ctx['minute'] );
		}
	}

	/**
	 * Send a warning or storm alert, or hand it to the mail filter (#158),
	 * which holds it while the filter is on and only watches while it is off.
	 *
	 * @param string $level
	 * @param array  $ctx
	 */
	private function alert( $level, array $ctx ) {
		if ( ! BotStormRadar_Mail_Filter::covers( $ctx ) || BotStormRadar_Mail_Filter::legacy() ) {
			BotStormRadar_Email_Alerts::send_transition( $ctx );
			return;
		}
		if ( BotStormRadar_Mail_Filter::enabled() ) {
			BotStormRadar_Mail_Filter::hold( $level, $ctx );
			return;
		}
		// Sent at once, as without the filter; the filter only keeps the trial.
		BotStormRadar_Email_Alerts::send_transition( $ctx );
		BotStormRadar_Mail_Filter::hold( $level, $ctx, true, BotStormRadar_Email_Alerts::last_delivery()['accepted'] > 0 );
	}

	public function on_cooling( array $ctx ) {
		$this->log( $ctx );
	}

	public function on_calm( array $ctx ) {
		$this->log( $ctx );
		$ends     = BotStormRadar_Mail_Filter::covers( $ctx ) && 'calm' === $ctx['to'];
		$filtered = $ends && ! BotStormRadar_Mail_Filter::legacy();
		// A storm mail still held from while the filter was on goes out
		// before the all-clear once the filter is off; a warning that ends
		// in calm is over and stays unsent.
		if ( $filtered && ! BotStormRadar_Mail_Filter::enabled() && in_array( $ctx['from'], array( 'cooling', 'storm' ), true ) ) {
			BotStormRadar_Mail_Filter::flush( true );
		}
		if ( $this->mails( $ctx ) && 'calm' === $ctx['to'] && in_array( $ctx['from'], array( 'cooling', 'storm' ), true ) && BotStormRadar_Helpers::opt( 'alert_on_calm', 1 ) ) {
			// With the filter on, the all-clear needs a mail of the episode
			// that went out; with it off, allow_calm() only records the trial.
			$send = true;
			if ( $filtered ) {
				$send = BotStormRadar_Mail_Filter::allow_calm( $ctx ) || ! BotStormRadar_Mail_Filter::enabled();
			}
			if ( $send ) {
				BotStormRadar_Email_Alerts::send_transition( $ctx );
			}
		}
		if ( $ends ) {
			BotStormRadar_Mail_Filter::close( $ctx );
		}
	}

	public function escalate( $rung, array $ctx ) {
		$this->log( $ctx + array( 'note' => 'escalate rung ' . (int) $rung ) );
	}

	public function deescalate( array $ctx ) {
		$this->log( $ctx + array( 'note' => 'de-escalate' ) );
	}

	/**
	 * @param array $ctx
	 */
	private function log( array $ctx ) {
		// github-build-only:start.
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( sprintf( '[Bot Storm Radar] %s -> %s at minute %d, score %s: %s%s', $ctx['from'], $ctx['to'], $ctx['minute'], $ctx['score'], $ctx['explanation'], isset( $ctx['note'] ) ? ' [' . $ctx['note'] . ']' : '' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
		// github-build-only:end.
	}
}
