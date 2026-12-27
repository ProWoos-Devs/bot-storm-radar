<?php
/**
 * Optional mail filter for the site's warning and storm alerts (#158).
 *
 * With `alert_filter` on, a warning or storm alert is held until a minute of
 * the episode is still suspicious (complete, warning or storm after the
 * minute's state changes, and the minute itself at the warning threshold or
 * a storm trigger) and notable (the detector's error-pressure trigger, a 5xx
 * response, or NOTABLE_IPS distinct addresses). The tick decides after the
 * last minute it processed, so a late tick mails an open episode once, with
 * the first qualifying minute, and drops the mail of an episode that is
 * already over. One attempt per level and episode; the all-clear follows
 * only when a mail of the episode was accepted.
 *
 * With the setting off, mails go out as before and the same rules run as a
 * trial: the timeline records what the filter would have done. Detection,
 * states, the baseline, bans and usage reports never depend on this class,
 * and log sources are not filtered.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BotStormRadar_Mail_Filter {

	const OPTION      = 'botstormradar_mail_filter';
	const NOTABLE_IPS = 60;
	const LEVELS      = array( 'storm', 'warning' );

	/**
	 * @return bool
	 */
	public static function enabled() {
		return (bool) BotStormRadar_Helpers::opt( 'alert_filter', 0 );
	}

	/**
	 * @param array $ctx Transition context.
	 * @return bool Whether the filter covers it (the site only).
	 */
	public static function covers( array $ctx ) {
		return BotStormRadar_Sources::SITE === (string) ( $ctx['source'] ?? BotStormRadar_Sources::SITE );
	}

	/**
	 * @return array
	 */
	public static function get_state() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'ep'       => (int) ( $s['ep'] ?? 0 ),
			'levels'   => is_array( $s['levels'] ?? null ) ? $s['levels'] : array(),
			'accepted' => ! empty( $s['accepted'] ),
			'would'    => ! empty( $s['would'] ),
			'legacy'   => ! empty( $s['legacy'] ),
		);
	}

	/**
	 * The state was reset: a mail still waiting gets its outcome in the
	 * timeline, then the episode record goes.
	 */
	public static function discard() {
		$s = self::get_state();
		foreach ( self::LEVELS as $level ) {
			$l = $s['levels'][ $level ] ?? null;
			if ( is_array( $l ) && 'pending' === $l['status'] ) {
				$trial = ! empty( $l['direct'] );
				self::note( $level, (int) $l['ctx']['minute'], self::level_text( $level, $trial ? 'trial_reset' : 'reset' ), 'calm', $trial );
			}
		}
		delete_option( self::OPTION );
	}

	/**
	 * Note the minute the episode began, before any alert of it.
	 *
	 * @param int $minute
	 */
	public static function begin( $minute ) {
		$s = self::get_state();
		if ( 0 === $s['ep'] ) {
			$s['ep'] = (int) $minute;
			self::save( $s );
		}
	}

	/**
	 * An episode under way when the plugin is updated from a version without
	 * the filter runs to its end under the old rules: mails go out as they
	 * did, whatever the setting.
	 */
	public static function carry_over() {
		$s           = self::get_state();
		$s['legacy'] = true;
		self::save( $s );
	}

	/**
	 * @return bool Whether the current episode began before the filter existed.
	 */
	public static function legacy() {
		return self::get_state()['legacy'];
	}

	/**
	 * @param array $s
	 */
	private static function save( array $s ) {
		if ( 0 === $s['ep'] && empty( $s['levels'] ) && ! $s['accepted'] && ! $s['would'] && empty( $s['legacy'] ) ) {
			delete_option( self::OPTION );
			return;
		}
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $s, '', false );
		} else {
			update_option( self::OPTION, $s, false );
		}
	}

	/**
	 * A warning or storm alert is due. Held until a minute qualifies, or,
	 * when it already went out at the transition (filter off), only watched
	 * for the trial. A level already held or resolved in this episode is not
	 * held again, so a return from cooling repeats nothing.
	 *
	 * @param string $level    warning|storm.
	 * @param array  $ctx      Transition context.
	 * @param bool   $direct   The mail was sent at the transition.
	 * @param bool   $accepted A recipient accepted that mail.
	 * @param bool   $aside    A warning folded into the storm mail of the same
	 *                         minute: kept set aside, without a timeline entry,
	 *                         in case storm emails are switched off.
	 */
	public static function hold( $level, array $ctx, $direct = false, $accepted = false, $aside = false ) {
		$s = self::get_state();
		if ( 0 === $s['ep'] ) {
			$s['ep'] = (int) $ctx['minute'];
		}
		if ( $accepted ) {
			$s['accepted'] = true;
		}
		// A level dropped while its emails were switched off is due again at
		// the next transition once they are back on.
		if ( 'dropped' === ( $s['levels'][ $level ]['status'] ?? '' ) ) {
			unset( $s['levels'][ $level ] );
		}
		if ( isset( $s['levels'][ $level ] ) ) {
			// Held while the filter was on, sent now that it is off: settled,
			// so the end of the tick does not send it a second time.
			if ( $direct && 'pending' === $s['levels'][ $level ]['status'] && empty( $s['levels'][ $level ]['direct'] ) ) {
				$s['levels'][ $level ]['status'] = $accepted ? 'sent' : 'failed';
				$d                               = BotStormRadar_Email_Alerts::last_delivery();
				if ( ! $accepted && ! BotStormRadar_Sources::alert_recipients( BotStormRadar_Sources::SITE ) ) {
					$text = self::level_text( $level, 'nobody' );
				} elseif ( $accepted ) {
					/* translators: 1: number of recipients that accepted the mail, 2: number that failed */
					$text = sprintf( self::level_text( $level, 'released_now' ), $d['accepted'], $d['failed'] );
				} else {
					/* translators: %d: number of recipients that failed */
					$text = sprintf( self::level_text( $level, 'failed' ), $d['failed'] );
				}
				self::note( $level, $ctx['minute'], $text, null, false );
			}
			self::save( $s );
			return;
		}
		$s['levels'][ $level ] = array(
			'status' => $aside ? 'superseded' : 'pending',
			'direct' => (bool) $direct,
			'ctx'    => self::light( $ctx ),
			'q'      => null,
		);
		if ( ! $direct && ! $aside ) {
			self::note( $level, $ctx['minute'], self::level_text( $level, 'held' ), null, false );
		}
		// A storm takes priority over a warning still waiting, unless that
		// warning already had its qualifying minute (a late tick): then it
		// goes out at the end of the tick, and the storm mail may follow.
		if ( 'storm' === $level && 'pending' === ( $s['levels']['warning']['status'] ?? '' ) && null === $s['levels']['warning']['q'] ) {
			$trial                            = ! empty( $s['levels']['warning']['direct'] );
			$s['levels']['warning']['status'] = 'superseded';
			self::note( 'warning', $ctx['minute'], self::level_text( 'warning', $trial ? 'trial_superseded' : 'superseded' ), 'storm', $trial );
		}
		self::save( $s );
	}

	/**
	 * Whether the all-clear may go out: only after a mail of the episode was
	 * accepted. With the filter off it records what the filter would do.
	 *
	 * @param array $ctx Transition context into calm.
	 * @return bool
	 */
	public static function allow_calm( array $ctx ) {
		$s = self::get_state();
		if ( ! self::enabled() ) {
			self::note(
				'calm',
				$ctx['minute'],
				$s['would'] ? __( 'Mail filter trial: the all-clear would have been sent.', 'bot-storm-radar' ) : __( 'Mail filter trial: no all-clear, no mail of this episode would have been sent.', 'bot-storm-radar' ),
				'calm',
				true
			);
			return $s['would'];
		}
		if ( ! $s['accepted'] ) {
			self::note( 'calm', $ctx['minute'], __( 'All-clear mail not sent: no warning or storm mail of this episode went out.', 'bot-storm-radar' ), 'calm', false );
		}
		return $s['accepted'];
	}

	/**
	 * The state is back to calm: the episode ends, and a mail still held is
	 * dropped with its reason.
	 *
	 * @param array $ctx Transition context into calm.
	 */
	public static function close( array $ctx ) {
		$s = self::get_state();
		foreach ( self::LEVELS as $level ) {
			if ( 'pending' !== ( $s['levels'][ $level ]['status'] ?? '' ) ) {
				continue;
			}
			$over  = null !== $s['levels'][ $level ]['q'];
			$trial = ! empty( $s['levels'][ $level ]['direct'] );
			if ( $trial ) {
				$text = $over ? self::level_text( $level, 'trial_over' ) : self::level_text( $level, 'trial_never' );
			} else {
				$text = $over ? self::level_text( $level, 'over' ) : self::level_text( $level, 'never' );
			}
			self::note( $level, $ctx['minute'], $text, 'calm', $trial );
		}
		self::save(
			array(
				'ep'       => 0,
				'levels'   => array(),
				'accepted' => false,
				'would'    => false,
			)
		);
	}

	/**
	 * Look at one minute after its state changes. Records the first minute
	 * that qualifies for each level still held; nothing is sent here.
	 *
	 * @param array      $row  Scored minute row.
	 * @param array|null $opts Options.
	 */
	public static function observe( array $row, $opts = null ) {
		$s = self::get_state();
		if ( ! self::waiting( $s ) || ! empty( $row['incomplete'] ) ) {
			return;
		}
		$state = BotStormRadar_Storm::get_state();
		if ( ! in_array( $state['state'], array( 'warning', 'storm' ), true ) ) {
			return;
		}
		if ( 'warning' !== $state['state'] ) {
			// Endpoint pressure explains a warning, never a storm mail.
			unset( $row['endpoint_pressure'] );
		}
		$why = self::qualifies( $row, null === $opts ? BotStormRadar_Helpers::get_options() : $opts );
		if ( '' === $why ) {
			return;
		}
		$changed = false;
		foreach ( self::LEVELS as $level ) {
			$st = $s['levels'][ $level ]['status'] ?? '';
			// A warning set aside for a held storm mail keeps its minute too,
			// in case storm emails are switched off before that mail goes out.
			$aside = 'superseded' === $st;
			if ( ( 'pending' === $st || $aside ) && null === $s['levels'][ $level ]['q'] ) {
				$s['levels'][ $level ]['q'] = array(
					'minute'      => (int) ( $row['m'] ?? 0 ),
					'score'       => (int) ( $row['score'] ?? 0 ),
					'why'         => $why,
					'explanation' => BotStormRadar_Metrics::explain( $row, BotStormRadar_Baseline::effective() ),
					'metrics'     => self::light( array( 'metrics' => $row ) )['metrics'],
				);
				$changed                    = true;
			}
		}
		if ( $changed ) {
			self::save( $s );
		}
	}

	/**
	 * End of a tick, for each level still pending, storm before warning:
	 *  - sent at its transition (filter off then): record the trial outcome
	 *    once a minute qualified, never send again;
	 *  - held, filter on: send once a minute qualified;
	 *  - held, filter switched off since: send now, as without the filter.
	 *
	 * @param bool $held_only Only the held levels: at the end of an episode a
	 *                        trial level is settled by close(), as the
	 *                        filter would settle it.
	 */
	public static function flush( $held_only = false ) {
		$s = self::get_state();
		if ( ! self::waiting( $s ) ) {
			return;
		}
		$on = self::enabled();
		// Both due in the same tick: the storm mail alone goes out.
		$storm = $s['levels']['storm'] ?? null;
		$warn  = $s['levels']['warning'] ?? null;
		if ( is_array( $storm ) && is_array( $warn ) && 'pending' === $storm['status'] && 'pending' === $warn['status'] && null !== $storm['q'] && null !== $warn['q'] ) {
			$trial                            = ! empty( $warn['direct'] );
			$s['levels']['warning']['status'] = 'superseded';
			self::note( 'warning', $warn['q']['minute'], self::level_text( 'warning', $trial ? 'trial_superseded' : 'superseded' ), null, $trial );
		}
		foreach ( self::LEVELS as $level ) {
			$l = $s['levels'][ $level ] ?? null;
			if ( ! is_array( $l ) || 'pending' !== $l['status'] ) {
				continue;
			}
			$q      = $l['q'];
			$direct = ! empty( $l['direct'] );
			// At calm only a held storm mail goes out before the all-clear; a
			// warning (or trial level) is settled by close() as over.
			if ( $held_only && ( $direct || 'warning' === $level ) ) {
				continue;
			}
			// The owner may have switched this type of alert off since it was held.
			// The trial follows the switches as the filter would.
			if ( ! BotStormRadar_Helpers::opt( 'alert_on_' . $level, 1 ) ) {
				$s['levels'][ $level ]['status'] = 'dropped';
				self::note( $level, null !== $q ? (int) $q['minute'] : (int) $l['ctx']['minute'], self::level_text( $level, $direct ? 'trial_switched_off' : 'switched_off' ), null, $direct );
				// A warning set aside for this storm mail is due again.
				$w = $s['levels']['warning'] ?? null;
				if ( 'storm' === $level && is_array( $w ) && 'superseded' === $w['status'] && ! empty( $w['direct'] ) === $direct ) {
					$s['levels']['warning']['status'] = 'pending';
					self::note( 'warning', (int) $w['ctx']['minute'], self::level_text( 'warning', $direct ? 'trial_held_again' : 'held_again' ), null, $direct );
				}
				continue;
			}
			if ( null === $q && ( $direct || $on ) ) {
				continue;
			}
			if ( $direct ) {
				$s['levels'][ $level ]['status'] = 'sent';
				$s['would']                      = true;
				/* translators: 1: time of the minute, 2: why that minute qualified */
				self::note( $level, $q['minute'], sprintf( self::level_text( $level, 'trial_sent' ), wp_date( 'H:i', (int) $q['minute'] * 60 ), $q['why'] ), null, true );
				continue;
			}
			$ctx    = $l['ctx'];
			$minute = (int) $ctx['minute'];
			if ( $on ) {
				$minute             = (int) $q['minute'];
				$ctx['score']       = $q['score'];
				$ctx['explanation'] = $q['explanation'];
				$ctx['metrics']     = $q['metrics'];
				$ctx['held']        = array(
					'episode_minute' => (int) $s['ep'],
					'minute'         => $minute,
					'why'            => (string) $q['why'],
				);
			}
			if ( ! BotStormRadar_Sources::alert_recipients( BotStormRadar_Sources::SITE ) ) {
				$s['levels'][ $level ]['status'] = 'failed';
				self::note( $level, $minute, self::level_text( $level, 'nobody' ), null, false );
				continue;
			}
			BotStormRadar_Email_Alerts::send_transition( $ctx );
			$d = BotStormRadar_Email_Alerts::last_delivery();
			if ( $d['accepted'] > 0 ) {
				$s['levels'][ $level ]['status'] = 'sent';
				$s['accepted']                   = true;
				// The trial counts it only if a minute met the filter.
				if ( null !== $q ) {
					$s['would'] = true;
				}
				if ( $on ) {
					/* translators: 1: time of the minute, 2: why that minute qualified, 3: number of recipients that accepted the mail, 4: number that failed */
					$text = sprintf( self::level_text( $level, 'sent' ), wp_date( 'H:i', $minute * 60 ), $q['why'], $d['accepted'], $d['failed'] );
				} else {
					/* translators: 1: number of recipients that accepted the mail, 2: number that failed */
					$text = sprintf( self::level_text( $level, 'released' ), $d['accepted'], $d['failed'] );
				}
				self::note( $level, $minute, $text, null, false );
			} else {
				$s['levels'][ $level ]['status'] = 'failed';
				/* translators: %d: number of recipients that failed */
				self::note( $level, $minute, sprintf( self::level_text( $level, 'failed' ), $d['failed'] ), null, false );
			}
		}
		self::save( $s );
	}

	/**
	 * Why a minute is notable enough to mail about, or '' when it is not.
	 * It must also still be suspicious on its own: at the warning threshold
	 * or meeting a storm trigger, or with endpoint pressure on it.
	 *
	 * @param array $row
	 * @param array $opts
	 * @return string
	 */
	public static function qualifies( array $row, array $opts ) {
		$score   = (int) ( $row['score'] ?? 0 );
		$ep      = (float) ( $row['ep'] ?? 0 );
		$ips     = (int) ( $row['ips'] ?? 0 );
		$warn_t  = (int) ( $opts['warning_threshold'] ?? 40 );
		$storm_t = (int) ( $opts['storm_threshold'] ?? 60 );
		$ep_t    = (float) ( $opts['error_pressure_storm'] ?? 0.5 );
		$min_ips = max( 1, (int) ( $opts['min_distinct_ips'] ?? 30 ) );

		$pressure = $ep_t > 0 && $ep >= $ep_t && $ips >= $min_ips;
		if ( $score < $warn_t && $score < $storm_t && ! $pressure && ( empty( $row['endpoint_pressure'] ) || ! BotStormRadar_Endpoint_Pressure::enabled( $opts ) ) ) {
			return '';
		}
		$why = array();
		if ( $pressure ) {
			/* translators: %s: share of slow and 5xx responses, such as "50%" */
			$why[] = sprintf( __( 'error pressure %s', 'bot-storm-radar' ), round( $ep * 100 ) . '%' );
		}
		if ( (int) ( $row['err5'] ?? 0 ) > 0 ) {
			/* translators: %d: number of 5xx responses */
			$why[] = sprintf( _n( '%d 5xx response', '%d 5xx responses', (int) $row['err5'], 'bot-storm-radar' ), (int) $row['err5'] );
		}
		if ( $ips >= self::NOTABLE_IPS ) {
			/* translators: %d: number of distinct addresses */
			$why[] = sprintf( __( '%d addresses', 'bot-storm-radar' ), $ips );
		}
		return implode( ', ', $why );
	}

	/**
	 * @param array $s
	 * @return bool Whether a level is still held.
	 */
	private static function waiting( array $s ) {
		foreach ( $s['levels'] as $l ) {
			if ( 'pending' === ( $l['status'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array $ctx
	 * @return array The context without the heavy registries.
	 */
	private static function light( array $ctx ) {
		if ( is_array( $ctx['metrics'] ?? null ) ) {
			unset( $ctx['metrics']['hot'], $ctx['metrics']['ua_top'] );
		}
		return $ctx;
	}

	/**
	 * A timeline entry that changes no state.
	 *
	 * @param string      $level
	 * @param int         $minute
	 * @param string      $text
	 * @param string|null $state State to show; the stored one when null.
	 * @param bool        $trial What the filter would have done, not what it did.
	 */
	private static function note( $level, $minute, $text, $state = null, $trial = false ) {
		$state = null === $state ? BotStormRadar_Storm::get_state()['state'] : $state;
		BotStormRadar_Storage::add_transition(
			array(
				'source'      => BotStormRadar_Sources::SITE,
				'from'        => $state,
				'to'          => $state,
				'at'          => time(),
				'minute'      => (int) $minute,
				'score'       => 0,
				'explanation' => $text,
				'note'        => 'mail',
				'mail'        => $level,
				'trial'       => (bool) $trial,
			)
		);
	}

	/**
	 * @param string $level
	 * @param string $what
	 * @return string
	 */
	private static function level_text( $level, $what ) {
		$storm = 'storm' === $level;
		switch ( $what ) {
			case 'over':
				return $storm ? __( 'Storm mail not sent: the episode was over before the mail could go out.', 'bot-storm-radar' ) : __( 'Warning mail not sent: the episode was over before the mail could go out.', 'bot-storm-radar' );
			case 'never':
				return $storm ? __( 'Storm mail not sent: no minute of the episode met the mail filter.', 'bot-storm-radar' ) : __( 'Warning mail not sent: no minute of the episode met the mail filter.', 'bot-storm-radar' );
			case 'trial_over':
				return $storm ? __( 'Mail filter trial: no storm mail, the episode was over before it could go out.', 'bot-storm-radar' ) : __( 'Mail filter trial: no warning mail, the episode was over before it could go out.', 'bot-storm-radar' );
			case 'trial_never':
				return $storm ? __( 'Mail filter trial: no storm mail, no minute of the episode met the filter.', 'bot-storm-radar' ) : __( 'Mail filter trial: no warning mail, no minute of the episode met the filter.', 'bot-storm-radar' );
			case 'trial_sent':
				/* translators: 1: time of the minute, 2: why that minute qualified */
				return $storm ? __( 'Mail filter trial: the storm mail would have gone out for the minute at %1$s (%2$s).', 'bot-storm-radar' ) : __( 'Mail filter trial: the warning mail would have gone out for the minute at %1$s (%2$s).', 'bot-storm-radar' );
			case 'sent':
				/* translators: 1: time of the minute, 2: why that minute qualified, 3: recipients that accepted the mail, 4: recipients that failed */
				return $storm ? __( 'Storm mail sent for the minute at %1$s (%2$s): %3$d accepted, %4$d failed.', 'bot-storm-radar' ) : __( 'Warning mail sent for the minute at %1$s (%2$s): %3$d accepted, %4$d failed.', 'bot-storm-radar' );
			case 'failed':
				/* translators: %d: number of recipients that failed */
				return $storm ? __( 'Storm mail not sent: no recipient accepted it (%d failed).', 'bot-storm-radar' ) : __( 'Warning mail not sent: no recipient accepted it (%d failed).', 'bot-storm-radar' );
			case 'superseded':
				return __( 'Warning mail set aside: the storm mail replaces it.', 'bot-storm-radar' );
			case 'held':
				return $storm ? __( 'Storm mail pending: it waits for a minute of the episode that meets the mail filter.', 'bot-storm-radar' ) : __( 'Warning mail pending: it waits for a minute of the episode that meets the mail filter.', 'bot-storm-radar' );
			case 'trial_superseded':
				return __( 'Mail filter trial: no warning mail, the storm mail would have replaced it.', 'bot-storm-radar' );
			case 'released':
				/* translators: 1: recipients that accepted the mail, 2: recipients that failed */
				return $storm ? __( 'Storm mail sent after the mail filter was switched off: %1$d accepted, %2$d failed.', 'bot-storm-radar' ) : __( 'Warning mail sent after the mail filter was switched off: %1$d accepted, %2$d failed.', 'bot-storm-radar' );
			case 'trial_switched_off':
				return $storm ? __( 'Mail filter trial: no storm mail, storm emails were switched off.', 'bot-storm-radar' ) : __( 'Mail filter trial: no warning mail, warning emails were switched off.', 'bot-storm-radar' );
			case 'trial_held_again':
				return __( 'Mail filter trial: the warning mail is due again, storm emails were switched off.', 'bot-storm-radar' );
			case 'reset':
				return $storm ? __( 'Storm mail not sent: the state was reset.', 'bot-storm-radar' ) : __( 'Warning mail not sent: the state was reset.', 'bot-storm-radar' );
			case 'trial_reset':
				return $storm ? __( 'Mail filter trial: no storm mail, the state was reset.', 'bot-storm-radar' ) : __( 'Mail filter trial: no warning mail, the state was reset.', 'bot-storm-radar' );
			case 'switched_off':
				return $storm ? __( 'Storm mail not sent: storm emails were switched off.', 'bot-storm-radar' ) : __( 'Warning mail not sent: warning emails were switched off.', 'bot-storm-radar' );
			case 'released_now':
				/* translators: 1: recipients that accepted the mail, 2: recipients that failed */
				return $storm ? __( 'Storm mail sent at the state change, the mail filter being off now: %1$d accepted, %2$d failed.', 'bot-storm-radar' ) : __( 'Warning mail sent at the state change, the mail filter being off now: %1$d accepted, %2$d failed.', 'bot-storm-radar' );
			case 'held_again':
				return __( 'Warning mail pending again: storm emails were switched off.', 'bot-storm-radar' );
			case 'nobody':
				return $storm ? __( 'Storm mail not sent: no alert recipients are set.', 'bot-storm-radar' ) : __( 'Warning mail not sent: no alert recipients are set.', 'bot-storm-radar' );
		}
		return '';
	}
}
