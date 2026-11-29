<?php
/**
 * WP-CLI commands for log-fed sources. Sources are defined here and nowhere
 * else: a log path is a file the server reads, so it is never taken from a
 * web form.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read web-server logs into Bot Storm Radar sources.
 */
class BotStormRadar_CLI {

	/**
	 * Process what each log source's files gained since the last run.
	 *
	 * Run it once a minute from a system timer, a few seconds after the minute
	 * starts, as a user that can read the log files.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Sources to run. Default: every defined source.
	 *
	 * [--quiet-ok]
	 * : Print nothing when a run succeeds.
	 *
	 * @subcommand ingest
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function ingest( $args, $assoc ) {
		$ids = empty( $args ) ? array_keys( BotStormRadar_Log_Source::all() ) : $args;
		if ( empty( $ids ) ) {
			WP_CLI::error( 'No log sources are defined. Add one with `wp bot-storm-radar source add`.' );
		}
		$failed = false;
		foreach ( $ids as $id ) {
			$t0  = microtime( true );
			$sum = BotStormRadar_Log_Source::run( $id );
			$ms  = (int) round( ( microtime( true ) - $t0 ) * 1000 );
			if ( 'unknown' === $sum['status'] ) {
				WP_CLI::warning( sprintf( '%s: no such source.', $id ) );
				$failed = true;
				continue;
			}
			foreach ( $sum['transitions'] ?? [] as $t ) {
				WP_CLI::log( sprintf( '%s: %s -> %s at %s UTC, score %d. %s', $id, $t['from'], $t['to'], gmdate( 'Y-m-d H:i', $t['minute'] * 60 ), $t['score'], $t['explanation'] ) );
			}
			if ( 'ok' === $sum['status'] && ! empty( $assoc['quiet-ok'] ) && empty( $sum['events'] ) ) {
				continue;
			}
			WP_CLI::log( sprintf(
				'%s: %s, %d minutes, %d lines, %s read, %d late, %d unparsed, %d refused%s%s, %d ms.',
				$id,
				$sum['status'],
				(int) ( $sum['minutes'] ?? 0 ),
				(int) ( $sum['lines'] ?? 0 ),
				size_format( (int) ( $sum['bytes'] ?? 0 ) ),
				(int) ( $sum['late'] ?? 0 ),
				(int) ( $sum['bad'] ?? 0 ),
				(int) ( $sum['refused'] ?? 0 ),
				empty( $sum['events'] ) ? '' : ', files: ' . self::events( $sum['events'] ),
				empty( $sum['stopped'] ) ? '' : ', stopped at the read budget',
				$ms
			) );
		}
		if ( $failed ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * Replay log files and print what the radar would have said.
	 *
	 * The files go through a scratch source; nothing is kept and nothing is
	 * mailed.
	 *
	 * ## OPTIONS
	 *
	 * <file>...
	 * : Log files, plain or .gz, merged by minute.
	 *
	 * [--profile=<profile>]
	 * : Request classes to use. Required without --gate.
	 * ---
	 * options:
	 *   - mediawiki
	 *   - wordpress
	 * ---
	 *
	 * [--gate]
	 * : Instead of the radar, simulate the gate and the trips with this site's
	 * settings (as in enforce mode) over the logs of a WordPress site: which
	 * requests reached PHP, which the gate would have refused as probes or as
	 * banned, which addresses would have tripped. Nothing is written.
	 *
	 * [--root=<path>]
	 * : With --gate, the WordPress folder of the site the logs come from, for
	 * the missing-PHP rule. Without it that rule is skipped.
	 *
	 * [--home=<path>]
	 * : With --gate, the path of that site's WordPress address, for a site in a
	 * subfolder (for example /blog).
	 *
	 * [--verify-bots]
	 * : With --gate, verify search-bot claims by reverse and forward DNS
	 * instead of only listing them as pending.
	 *
	 * [--list=<n>]
	 * : With --gate, how many trips to list.
	 * ---
	 * default: 30
	 * ---
	 *
	 * [--baseline-ips=<n>]
	 * : Median distinct addresses per minute to score against. Without it the
	 * score falls back to the minimum-addresses setting, as on a fresh install.
	 *
	 * [--top=<n>]
	 * : How many of the highest-scoring minutes to list.
	 * ---
	 * default: 15
	 * ---
	 *
	 * [--csv]
	 * : Print every minute as CSV (UTC time, score, addresses, requests) instead of the summary. Redirect it to keep it, for example `> replay.csv`.
	 *
	 * @subcommand replay
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function replay( $args, $assoc ) {
		foreach ( $args as $f ) {
			if ( ! is_readable( $f ) ) {
				WP_CLI::error( sprintf( 'Cannot read %s.', $f ) );
			}
		}
		if ( ! empty( $assoc['gate'] ) ) {
			$this->replay_gate( $args, $assoc );
			return;
		}
		if ( empty( $assoc['profile'] ) ) {
			WP_CLI::error( 'Give --profile=mediawiki|wordpress, or --gate.' );
		}
		$baseline = isset( $assoc['baseline-ips'] ) ? [ 'ips_median' => (float) $assoc['baseline-ips'] ] : null;
		$t0       = microtime( true );
		$sum      = BotStormRadar_Log_Source::replay( BotStormRadar_Sources::REPLAY, $assoc['profile'], $args, $baseline );
		$ms       = (int) round( ( microtime( true ) - $t0 ) * 1000 );

		if ( ! empty( $assoc['csv'] ) ) {
			WP_CLI::line( 'minute_utc,score,ips,requests' );
			foreach ( $sum['scores'] as $m => $s ) {
				WP_CLI::line( gmdate( 'Y-m-d H:i', $m * 60 ) . ',' . implode( ',', array_map( 'intval', $s ) ) );
			}
			BotStormRadar_Log_Source::purge( BotStormRadar_Sources::REPLAY );
			return;
		}

		WP_CLI::log( sprintf( '%d minutes, %d lines, %s, %d unparsed, %d late, %d refused by the web server (403, 429, 444; not counted), %d ms.', $sum['minutes'], $sum['lines'], size_format( $sum['bytes'] ), $sum['bad'], $sum['late'], (int) ( $sum['refused'] ?? 0 ), $ms ) );
		WP_CLI::log( '' );
		WP_CLI::log( 'Transitions:' );
		foreach ( $sum['transitions'] as $t ) {
			WP_CLI::log( sprintf( '  %s UTC  %s -> %s  score %d. %s', gmdate( 'Y-m-d H:i', $t['minute'] * 60 ), $t['from'], $t['to'], $t['score'], $t['explanation'] ) );
		}
		if ( empty( $sum['transitions'] ) ) {
			WP_CLI::log( '  none' );
		}

		$scores = $sum['scores'];
		uasort( $scores, function ( $a, $b ) {
			return $b[0] <=> $a[0] ?: $b[1] <=> $a[1];
		} );
		WP_CLI::log( '' );
		WP_CLI::log( 'Highest-scoring minutes (UTC, score, addresses, requests):' );
		foreach ( array_slice( $scores, 0, max( 1, (int) $assoc['top'] ), true ) as $m => $s ) {
			WP_CLI::log( sprintf( '  %s  %3d  %6d  %6d', gmdate( 'Y-m-d H:i', $m * 60 ), $s[0], $s[1], $s[2] ) );
		}
		if ( ! empty( $sum['scores'] ) ) {
			$ips = array_column( $sum['scores'], 1 );
			WP_CLI::log( '' );
			WP_CLI::log( sprintf( 'Distinct addresses per minute: median %s, p90 %s, max %d.', BotStormRadar_Metrics::fmt( BotStormRadar_Baseline::median( $ips ), 0 ), BotStormRadar_Metrics::fmt( BotStormRadar_Baseline::percentile( $ips, 0.9 ), 0 ), max( $ips ) ) );
		}
		BotStormRadar_Log_Source::purge( BotStormRadar_Sources::REPLAY );
	}

	/**
	 * The --gate dry run.
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	private function replay_gate( $args, $assoc ) {
		$t0  = microtime( true );
		$s   = BotStormRadar_Gate_Replay::run( $args, [
			'root'        => $assoc['root'] ?? '',
			'home'        => $assoc['home'] ?? '',
			'verify_bots' => ! empty( $assoc['verify-bots'] ),
		] );
		$ms  = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		$set = BotStormRadar_Trips::settings();
		$pct = function ( $a, $b ) {
			return $b > 0 ? round( 100 * $a / $b ) . '%' : '-';
		};
		WP_CLI::log( sprintf( 'Gate dry run over %s to %s UTC: %d lines (%d unparsed), %d ms. Nothing was written.', gmdate( 'Y-m-d H:i', (int) $s['first'] ), gmdate( 'Y-m-d H:i', (int) $s['last'] ), $s['lines'], $s['bad'], $ms ) );
		WP_CLI::log( sprintf( 'Settings: probe trip %d in %d min, page-404 trip %d a minute, ban %d min (%d h on a repeat), simulated as enforce mode.', $set['probe']['count'], intdiv( $set['probe']['window'], 60 ), $set['404']['count'], intdiv( $set['probe']['ttl'], 60 ), intdiv( $set['ttl_repeat'], 3600 ) ) );
		WP_CLI::log( '' );
		WP_CLI::log( sprintf( 'Refused by the web server already (403, 429, 444): %d, of which %d probes. The gate never sees these.', $s['server_refused'], $s['server_probes'] ) );
		WP_CLI::log( sprintf( 'Static files served by the web server: %d.', $s['static'] ) );
		WP_CLI::log( sprintf( 'Reached PHP: %d.', $s['php'] ) );
		$cls = [];
		foreach ( $s['probe_classes'] as $c => $n ) {
			$cls[] = $c . ' ' . $n;
		}
		WP_CLI::log( sprintf( '  probes the gate would refuse: %d (%s)', $s['probes'], $cls ? implode( ', ', $cls ) : 'none' ) );
		WP_CLI::log( sprintf( '  requests from addresses under a simulated ban: %d', $s['banned_hits'] ) );
		WP_CLI::log( sprintf( '  WordPress builds saved: %d of %d (%s)', $s['saved'], $s['php'], $pct( $s['saved'], $s['php'] ) ) );
		WP_CLI::log( '' );
		WP_CLI::log( sprintf( 'Trips: %d bans for %d addresses; %d trips on protected addresses skipped; %d search-bot claims %s.', count( $s['trips'] ), $s['trip_addresses'], $s['protected_skip'], count( $s['pending'] ), empty( $assoc['verify-bots'] ) ? 'held pending (not verified; add --verify-bots)' : 'checked by DNS' ) );
		foreach ( array_slice( $s['trips'], 0, max( 0, (int) ( $assoc['list'] ?? 30 ) ) ) as $t ) {
			WP_CLI::log( sprintf( '  %s UTC  %-39s %-5s until %s%s  %s', gmdate( 'Y-m-d H:i:s', $t['at'] ), $t['ip'], $t['reason'], gmdate( 'H:i', $t['until'] ), '' === $t['claim'] ? '' : '  claims ' . $t['claim'], implode( ' ', $t['paths'] ) ) );
		}
		foreach ( $s['pending'] as $ip => $claim ) {
			WP_CLI::log( sprintf( '  pending  %-39s claims %s', $ip, $claim ) );
		}
		WP_CLI::log( '' );
		WP_CLI::log( 'A log does not say who was logged in; every request was treated as anonymous. Without --root the missing-PHP rule was skipped.' );
	}

	/**
	 * @param array $events path => event
	 * @return string
	 */
	private static function events( array $events ) {
		$out = [];
		foreach ( $events as $path => $e ) {
			$out[] = basename( $path ) . ' ' . $e;
		}
		return implode( ', ', $out );
	}
}

/**
 * Define the log sources Bot Storm Radar reads.
 */
class BotStormRadar_CLI_Source {

	/**
	 * Add or update a log source.
	 *
	 * The first ingest after adding a source starts at the current end of its
	 * files; nothing older is read.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Lowercase letters and digits, starting with a letter (e.g. wiki).
	 *
	 * --profile=<profile>
	 * : Request classes to use.
	 * ---
	 * options:
	 *   - mediawiki
	 *   - wordpress
	 * ---
	 *
	 * --logs=<paths>
	 * : Comma-separated absolute paths of combined-format access logs.
	 *
	 * [--label=<label>]
	 * : Name shown on the Radar screen and in alerts.
	 *
	 * [--alert-to=<emails>]
	 * : Comma-separated alert recipients for this source. Default: the site's
	 * alert recipients. An empty value goes back to the default. Alerts start
	 * once the source's baseline holds one full day.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bot-storm-radar source add wiki --profile=mediawiki --label="Wiki" --logs=/var/log/nginx/wiki_access.log,/var/log/nginx/wiki-en_access.log
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function add( $args, $assoc ) {
		$id = (string) $args[0];
		if ( ! BotStormRadar_Sources::is_valid( $id ) ) {
			WP_CLI::error( sprintf( '"%s" is not a valid source id: 1 to 20 lowercase letters and digits, starting with a letter, and not one of %s.', $id, implode( ', ', BotStormRadar_Sources::RESERVED ) ) );
		}
		$logs = array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc['logs'] ) ) ) );
		if ( empty( $logs ) ) {
			WP_CLI::error( 'Give at least one log file with --logs.' );
		}
		foreach ( $logs as $path ) {
			if ( 0 !== strpos( $path, '/' ) ) {
				WP_CLI::error( sprintf( '%s is not an absolute path.', $path ) );
			}
			if ( ! is_file( $path ) ) {
				WP_CLI::warning( sprintf( '%s does not exist yet; it will be read from its first line once it does.', $path ) );
			} elseif ( ! is_readable( $path ) ) {
				WP_CLI::error( sprintf( '%s is not readable by this user.', $path ) );
			}
		}
		$existing = BotStormRadar_Log_Source::get( $id );
		$alert_to = (string) ( $existing['alert_to'] ?? '' );
		if ( array_key_exists( 'alert-to', $assoc ) ) {
			$given = array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc['alert-to'] ) ) ) );
			$valid = BotStormRadar_Helpers::sanitize_email_list( (string) $assoc['alert-to'] );
			if ( count( $valid ) !== count( $given ) ) {
				WP_CLI::error( sprintf( 'Not valid email addresses: %s.', implode( ', ', array_diff( $given, $valid ) ) ) );
			}
			$alert_to = implode( ', ', $valid );
		}
		BotStormRadar_Log_Source::save( $id, [
			'label'    => $assoc['label'] ?? ( $existing['label'] ?? ucfirst( $id ) ),
			'profile'  => $assoc['profile'],
			'logs'     => $logs,
			'alert_to' => $alert_to,
			'created'  => $existing['created'] ?? time(),
		] );
		WP_CLI::success( sprintf( '%s source "%s" with %d log file(s).', null === $existing ? 'Added' : 'Updated', $id, count( $logs ) ) );
	}

	/**
	 * List log sources.
	 *
	 * @subcommand list
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function list_( $args, $assoc ) {
		$rows = [];
		foreach ( BotStormRadar_Log_Source::all() as $id => $def ) {
			$st     = BotStormRadar_Log_Source::state( $id );
			$storm  = BotStormRadar_Storm::get_state( $id );
			$rows[] = [
				'id'       => $id,
				'label'    => $def['label'],
				'profile'  => $def['profile'],
				'logs'     => implode( ',', $def['logs'] ),
				'state'    => $storm['state'],
				'last_run' => $st['last_run'] ? gmdate( 'Y-m-d H:i:s', $st['last_run'] ) . ' UTC' : 'never',
				'alert_to' => implode( ', ', BotStormRadar_Sources::alert_recipients( $id ) ) . ( '' === (string) ( $def['alert_to'] ?? '' ) ? ' (site default)' : '' ),
				'alerts'   => BotStormRadar_Sources::alerts_ready( $id ) ? 'on' : 'after the first full day',
			];
		}
		WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, [ 'id', 'label', 'profile', 'logs', 'state', 'last_run', 'alert_to', 'alerts' ] );
	}

	/**
	 * Forget a log source's learned baseline and start the seven-day learning
	 * period again.
	 *
	 * Needed once after upgrading to a version that stops counting refused
	 * requests (403, 429, 444): a baseline learned with them in is too high
	 * and hides real swarms. The source stays silent until the new baseline
	 * holds one full day.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Source id.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bot-storm-radar source reset-baseline wiki
	 *
	 * @subcommand reset-baseline
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function reset_baseline( $args, $assoc ) {
		$id = (string) $args[0];
		if ( null === BotStormRadar_Log_Source::get( $id ) ) {
			WP_CLI::error( sprintf( 'No source "%s".', $id ) );
		}
		$b   = BotStormRadar_Baseline::effective( $id );
		$was = empty( $b['ips_median'] ) ? 'nothing learned yet' : sprintf( 'was median %s distinct addresses per minute over %d day(s), %s', BotStormRadar_Metrics::fmt( $b['ips_median'], 0 ), (int) $b['days'], (string) $b['status'] );
		BotStormRadar_Baseline::reset( $id );
		WP_CLI::success( sprintf( 'Baseline of "%s" forgotten (%s). Learning starts again from the next full UTC day; alerts for this source resume once the baseline holds one full day.', $id, $was ) );
	}

	/**
	 * Remove a log source.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Source id.
	 *
	 * [--purge]
	 * : Also delete its stored minutes, state, baseline and file positions.
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function remove( $args, $assoc ) {
		$id = (string) $args[0];
		if ( null === BotStormRadar_Log_Source::get( $id ) ) {
			WP_CLI::error( sprintf( 'No source "%s".', $id ) );
		}
		BotStormRadar_Log_Source::remove( $id, ! empty( $assoc['purge'] ) );
		WP_CLI::success( sprintf( 'Removed source "%s"%s.', $id, empty( $assoc['purge'] ) ? '' : ' and its data' ) );
	}
}

/**
 * The opt-in usage reports (#134), for sites managed from the command line.
 */
class BotStormRadar_CLI_Telemetry {

	/**
	 * Say whether usage reports are on, and how the last one went.
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function status( $args, $assoc ) {
		BotStormRadar_Telemetry::ensure_id();
		$consent = BotStormRadar_Telemetry::consent();
		$status  = BotStormRadar_Telemetry::status();
		WP_CLI::line( 'Usage reports: ' . ( 'yes' === $consent ? 'on' : ( 'no' === $consent ? 'off' : 'off (never asked)' ) ) );
		if ( 'yes' === $consent ) {
			WP_CLI::line( 'Install ID: ' . $status['install_id'] );
			WP_CLI::line( 'Storm summaries waiting: ' . count( BotStormRadar_Telemetry::queue() ) );
			if ( (int) $status['last_sent'] <= 0 ) {
				WP_CLI::line( 'Last report: none yet' );
			} else {
				WP_CLI::line( sprintf( 'Last report: %s UTC, %s', gmdate( 'Y-m-d H:i', (int) $status['last_sent'] ), 200 === (int) $status['last_code'] ? 'received' : 'not received (' . ( '' !== $status['last_error'] ? $status['last_error'] : (int) $status['last_code'] ) . ')' ) );
			}
		}
		if ( '' !== $status['delete_pending'] ) {
			WP_CLI::line( 'Deletion not confirmed yet for: ' . $status['delete_pending'] . '. Asked again once a day for each, 30 times at most.' );
		} elseif ( (int) $status['delete_gave_up'] > 0 ) {
			WP_CLI::line( 'prowoos.com has not confirmed every deletion asked for, and the plugin has stopped asking. The service deletes those reports by itself 365 days after the last one.' );
		}
	}

	/**
	 * Switch usage reports on. Makes a random install ID for this site.
	 *
	 * Once a day the plugin then sends a report of figures, settings and versions to prowoos.com.
	 * `wp bot-storm-radar telemetry show` prints it.
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function on( $args, $assoc ) {
		if ( BotStormRadar_Telemetry::enabled() ) {
			BotStormRadar_Telemetry::ensure_id();
			WP_CLI::success( 'Usage reports are already on. Install ID ' . BotStormRadar_Telemetry::install_id() . '.' );
			return;
		}
		BotStormRadar_Telemetry::set_consent( true );
		WP_CLI::success( 'Usage reports are on. Install ID ' . BotStormRadar_Telemetry::install_id() . '. The first report goes out with the next daily run.' );
	}

	/**
	 * Switch usage reports off. Deletes the install ID and the waiting storm summaries here.
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function off( $args, $assoc ) {
		$had_id = '' !== BotStormRadar_Telemetry::status()['install_id'];
		BotStormRadar_Telemetry::set_consent( false );
		if ( '' !== BotStormRadar_Telemetry::status()['delete_pending'] ) {
			WP_CLI::success( 'Usage reports are off and no report is sent. prowoos.com has not confirmed the deletion of every install ID that waits for it; the request is made once a day for each one still waiting, 30 times at most.' );
			return;
		}
		if ( ! $had_id ) {
			WP_CLI::success( 'Usage reports are off. Nothing is sent.' );
			return;
		}
		WP_CLI::success( 'Usage reports are off. Nothing is sent. The install ID is deleted here; reports already sent stay at prowoos.com until a year after the last one.' );
	}

	/**
	 * Print what a report holds, and the report as it would be sent now.
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function show( $args, $assoc ) {
		foreach ( BotStormRadar_Telemetry::fields() as $field ) {
			WP_CLI::line( '- ' . $field );
		}
		$built = BotStormRadar_Telemetry::body();
		if ( '' === $built['body'] ) {
			WP_CLI::line( '' );
			WP_CLI::line( 'Usage reports are off, so there is no report.' );
			return;
		}
		WP_CLI::line( '' );
		WP_CLI::line( (string) wp_json_encode( json_decode( $built['body'], true ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Send a report now.
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function send( $args, $assoc ) {
		$sent = BotStormRadar_Telemetry::send( true );
		if ( null === $sent ) {
			WP_CLI::error( 'Usage reports are off. Nothing was sent.' );
		}
		$status = BotStormRadar_Telemetry::status();
		if ( ! $sent ) {
			WP_CLI::error( 'The report was not received (' . ( '' !== $status['last_error'] ? $status['last_error'] : (int) $status['last_code'] ) . ').' );
		}
		WP_CLI::success( 'The report was sent and received.' );
	}

	/**
	 * Ask prowoos.com to delete everything stored for this site's install ID, and switch usage reports off.
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function delete( $args, $assoc ) {
		$deleted = BotStormRadar_Telemetry::delete_remote();
		if ( null === $deleted ) {
			WP_CLI::warning( 'Usage reports are off. No install ID is stored on this site, so this request asked prowoos.com for nothing. If you used Delete my data a moment ago, that request has already been answered.' );
			return;
		}
		if ( 'waiting' === $deleted ) {
			WP_CLI::warning( 'Usage reports are off. Another report or deletion was still under way, so prowoos.com has not been asked yet. It is asked with one of the next daily runs, and then once a day for each install ID still waiting, 30 times at most.' );
			return;
		}
		if ( true === $deleted ) {
			WP_CLI::success( 'Deleted at prowoos.com. Usage reports are off.' );
			return;
		}
		WP_CLI::warning( 'Usage reports are off, but prowoos.com has not confirmed every deletion asked for. It is asked again once a day for each install ID still waiting, 30 times at most.' );
	}
}
