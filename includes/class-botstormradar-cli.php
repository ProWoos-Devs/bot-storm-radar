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
			WP_CLI::error( __( 'No log sources are defined. Add one with `wp bot-storm-radar source add`.', 'bot-storm-radar' ) );
		}
		$failed = false;
		foreach ( $ids as $id ) {
			$t0  = microtime( true );
			$sum = BotStormRadar_Log_Source::run( $id );
			$ms  = (int) round( ( microtime( true ) - $t0 ) * 1000 );
			if ( 'unknown' === $sum['status'] ) {
				/* translators: %s: log source id */
				WP_CLI::warning( sprintf( __( '%s: no such source.', 'bot-storm-radar' ), $id ) );
				$failed = true;
				continue;
			}
			foreach ( $sum['transitions'] ?? array() as $t ) {
				/* translators: 1: log source id, 2: previous storm state, 3: new storm state, 4: date and time, 5: storm score, 6: explanation sentence */
				WP_CLI::log( sprintf( __( '%1$s: %2$s -> %3$s at %4$s UTC, score %5$d. %6$s', 'bot-storm-radar' ), $id, $t['from'], $t['to'], gmdate( 'Y-m-d H:i', $t['minute'] * 60 ), $t['score'], $t['explanation'] ) );
			}
			if ( 'ok' === $sum['status'] && ! empty( $assoc['quiet-ok'] ) && empty( $sum['events'] ) ) {
				continue;
			}
			/* translators: %s: files and what happened to them, such as "access.log rotated" */
			$files   = empty( $sum['events'] ) ? '' : ' ' . sprintf( __( 'Files: %s.', 'bot-storm-radar' ), self::events( $sum['events'] ) );
			$stopped = empty( $sum['stopped'] ) ? '' : ' ' . __( 'Stopped at the read budget.', 'bot-storm-radar' );
			WP_CLI::log(
				sprintf(
				/* translators: 1: log source id, 2: run status, 3: minutes stored, 4: log lines read, 5: size read, 6: late lines, 7: unparsed lines, 8: refused requests, 9: milliseconds */
					__( '%1$s: %2$s, %3$d minutes, %4$d lines, %5$s read, %6$d late, %7$d unparsed, %8$d refused, %9$d ms.', 'bot-storm-radar' ),
					$id,
					$sum['status'],
					(int) ( $sum['minutes'] ?? 0 ),
					(int) ( $sum['lines'] ?? 0 ),
					size_format( (int) ( $sum['bytes'] ?? 0 ) ),
					(int) ( $sum['late'] ?? 0 ),
					(int) ( $sum['bad'] ?? 0 ),
					(int) ( $sum['refused'] ?? 0 ),
					$ms
				) . $files . $stopped
			);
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
	 * [--clean-logs=<files>]
	 * : Comma-separated logs of the same site from a time without an incident.
	 * They give the normal rate of each sensitive request class, and switch the
	 * sustained endpoint pressure warning on for this replay. Without them the
	 * replay leaves that signal out. The replayed files cannot be used here.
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
				/* translators: %s: file path */
					WP_CLI::error( sprintf( __( 'Cannot read %s.', 'bot-storm-radar' ), $f ) );
			}
		}
		if ( ! empty( $assoc['gate'] ) ) {
			$this->replay_gate( $args, $assoc );
			return;
		}
		if ( empty( $assoc['profile'] ) ) {
			WP_CLI::error( __( 'Give --profile=mediawiki|wordpress, or --gate.', 'bot-storm-radar' ) );
		}
		$baseline = isset( $assoc['baseline-ips'] ) ? array( 'ips_median' => (float) $assoc['baseline-ips'] ) : null;
		if ( isset( $assoc['clean-logs'] ) ) {
			$clean = self::clean_files( $assoc );
			$used  = array_map( 'realpath', $args );
			foreach ( $clean as $f ) {
				if ( in_array( realpath( $f ), $used, true ) ) {
					/* translators: %s: file path */
					WP_CLI::error( sprintf( __( '%s is also being replayed. Give clean logs from another time.', 'bot-storm-radar' ), $f ) );
				}
			}
			$reference = BotStormRadar_Log_Source::clean_reference( $assoc['profile'], $clean );
			if ( empty( $reference ) ) {
				WP_CLI::error( __( 'The clean logs hold no day with at least an hour of traffic.', 'bot-storm-radar' ) );
			}
			$baseline                 = (array) $baseline;
			$baseline['endpoint_p90'] = $reference;
			if ( empty( $assoc['csv'] ) ) {
				$shown = array();
				foreach ( $reference as $class => $rate ) {
					$shown[] = $class . ' ' . BotStormRadar_Metrics::fmt( $rate, 1 );
				}
				/* translators: %s: list of request classes with their rate */
				WP_CLI::log( sprintf( __( 'Normal upper rate per minute from the clean logs: %s.', 'bot-storm-radar' ), implode( ', ', $shown ) ) );
			}
		}
		$t0  = microtime( true );
		$sum = BotStormRadar_Log_Source::replay( BotStormRadar_Sources::REPLAY, $assoc['profile'], $args, $baseline );
		$ms  = (int) round( ( microtime( true ) - $t0 ) * 1000 );

		if ( ! empty( $assoc['csv'] ) ) {
			// Machine-readable header, deliberately not translated.
			WP_CLI::line( 'minute_utc,score,ips,requests' );
			foreach ( $sum['scores'] as $m => $s ) {
				WP_CLI::line( gmdate( 'Y-m-d H:i', $m * 60 ) . ',' . implode( ',', array_map( 'intval', $s ) ) );
			}
			BotStormRadar_Log_Source::purge( BotStormRadar_Sources::REPLAY );
			return;
		}

		/* translators: 1: minutes stored, 2: log lines read, 3: size read, 4: unparsed lines, 5: late lines, 6: refused requests, 7: milliseconds */
		WP_CLI::log( sprintf( __( '%1$d minutes, %2$d lines, %3$s, %4$d unparsed, %5$d late, %6$d refused by the web server (403, 429, 444; not counted), %7$d ms.', 'bot-storm-radar' ), $sum['minutes'], $sum['lines'], size_format( $sum['bytes'] ), $sum['bad'], $sum['late'], (int) ( $sum['refused'] ?? 0 ), $ms ) );
		WP_CLI::log( '' );
		WP_CLI::log( __( 'Transitions:', 'bot-storm-radar' ) );
		foreach ( $sum['transitions'] as $t ) {
			/* translators: 1: date and time, 2: previous storm state, 3: new storm state, 4: storm score, 5: explanation sentence */
			WP_CLI::log( '  ' . sprintf( __( '%1$s UTC  %2$s -> %3$s  score %4$d. %5$s', 'bot-storm-radar' ), gmdate( 'Y-m-d H:i', $t['minute'] * 60 ), $t['from'], $t['to'], $t['score'], $t['explanation'] ) );
		}
		if ( empty( $sum['transitions'] ) ) {
			WP_CLI::log( '  ' . __( 'none', 'bot-storm-radar' ) );
		}

		$scores = $sum['scores'];
		uasort(
			$scores,
			function ( $a, $b ) {
				$by_score = $b[0] <=> $a[0];
				return 0 !== $by_score ? $by_score : $b[1] <=> $a[1];
			}
		);
		WP_CLI::log( '' );
		WP_CLI::log( __( 'Highest-scoring minutes (UTC, score, addresses, requests):', 'bot-storm-radar' ) );
		foreach ( array_slice( $scores, 0, max( 1, (int) $assoc['top'] ), true ) as $m => $s ) {
			WP_CLI::log( sprintf( '  %s  %3d  %6d  %6d', gmdate( 'Y-m-d H:i', $m * 60 ), $s[0], $s[1], $s[2] ) );
		}
		if ( ! empty( $sum['scores'] ) ) {
			$ips = array_column( $sum['scores'], 1 );
			WP_CLI::log( '' );
			/* translators: 1: median number of distinct addresses per minute, 2: 90th percentile, 3: maximum */
			WP_CLI::log( sprintf( __( 'Distinct addresses per minute: median %1$s, p90 %2$s, max %3$d.', 'bot-storm-radar' ), BotStormRadar_Metrics::fmt( BotStormRadar_Baseline::median( $ips ), 0 ), BotStormRadar_Metrics::fmt( BotStormRadar_Baseline::percentile( $ips, 0.9 ), 0 ), max( $ips ) ) );
		}
		BotStormRadar_Log_Source::purge( BotStormRadar_Sources::REPLAY );
	}

	/**
	 * Show, preview, save or forget the normal rates of sensitive requests.
	 *
	 * Sustained endpoint pressure warns when a sensitive request class gets
	 * more than three times its normal rate. A source learns those rates from
	 * its own first days. If an attack ran on those days, its traffic was
	 * learned as normal and the warning stays silent. This command shows the
	 * rates in use, and can take them from logs without an incident instead.
	 *
	 * With --clean-logs nothing is stored: it prints the proposed rates beside
	 * the ones in use. Add --save to store them, after a question. The rest of
	 * the baseline is never changed, and resetting it leaves saved rates alone.
	 *
	 * ## OPTIONS
	 *
	 * [<source>]
	 * : The WordPress site, or the id of a log source.
	 * ---
	 * default: site
	 * ---
	 *
	 * [--clean-logs=<files>]
	 * : Comma-separated access logs of this source from days without an
	 * incident, plain or .gz. Whole days, and several of them, work best: each
	 * day gives one figure per class and the median of the days is proposed.
	 *
	 * [--save]
	 * : Store the rates proposed from --clean-logs.
	 *
	 * [--forget]
	 * : Delete the saved rates and go back to the learned ones.
	 *
	 * [--yes]
	 * : Do not ask before saving or forgetting.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bot-storm-radar endpoint-rates
	 *     wp bot-storm-radar endpoint-rates wiki --clean-logs=quiet-1.log.gz,quiet-2.log.gz
	 *     wp bot-storm-radar endpoint-rates wiki --clean-logs=quiet-1.log.gz,quiet-2.log.gz --save
	 *
	 * @subcommand endpoint-rates
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function endpoint_rates( $args, $assoc ) {
		$source = (string) ( $args[0] ?? BotStormRadar_Sources::SITE );
		if ( ! BotStormRadar_Sources::exists( $source ) ) {
			/* translators: %s: log source id */
			WP_CLI::error( sprintf( __( 'No source "%s".', 'bot-storm-radar' ), $source ) );
		}
		$has_logs = isset( $assoc['clean-logs'] );
		if ( ! empty( $assoc['save'] ) && ! $has_logs ) {
			WP_CLI::error( __( '--save needs --clean-logs.', 'bot-storm-radar' ) );
		}
		if ( ! empty( $assoc['forget'] ) && $has_logs ) {
			WP_CLI::error( __( 'Use either --clean-logs or --forget.', 'bot-storm-radar' ) );
		}

		$learned = BotStormRadar_Baseline::learned_endpoints( $source );
		$saved   = BotStormRadar_Endpoint_Pressure::saved_rates( $source );
		$columns = array(
			'learned' => $learned,
			'saved'   => $saved['rates'] ?? array(),
		);
		$days    = array();
		if ( $has_logs ) {
			$def  = BotStormRadar_Log_Source::get( $source );
			$days = BotStormRadar_Log_Source::clean_days( $def['profile'] ?? 'wordpress', self::clean_files( $assoc ) );
			if ( empty( $days ) ) {
				WP_CLI::error( __( 'The clean logs hold no day with at least an hour of traffic.', 'bot-storm-radar' ) );
			}
			foreach ( $days as $date => $day ) {
				$columns[ $date ] = $day['endpoint_p90'];
				if ( $day['minutes'] < BotStormRadar_Sources::FULL_DAY_MINUTES ) {
					/* translators: 1: date, 2: number of minutes */
					WP_CLI::warning( sprintf( __( '%1$s is not a whole day in these logs (%2$d minutes).', 'bot-storm-radar' ), $date, $day['minutes'] ) );
				}
			}
			$columns['proposed'] = BotStormRadar_Baseline::summarize_endpoints( $days );
		}

		$rows = array();
		foreach ( BotStormRadar_Metrics::SENSITIVE_CLASSES as $class ) {
			$row = array( 'class' => $class );
			foreach ( $columns as $name => $rates ) {
				$row[ $name ] = isset( $rates[ $class ] ) ? BotStormRadar_Metrics::fmt( $rates[ $class ], 1 ) : '-';
			}
			$rows[] = $row;
		}
		/* translators: %s: name of the source */
		WP_CLI::log( sprintf( __( 'Normal upper rates of "%s", in requests per minute. Each date is one day of the clean logs.', 'bot-storm-radar' ), BotStormRadar_Sources::label( $source ) ) );
		WP_CLI\Utils\format_items( 'table', $rows, array_merge( array( 'class' ), array_keys( $columns ) ) );
		if ( $saved ) {
			/* translators: 1: date and time, 2: number of days */
			WP_CLI::log( sprintf( _n( 'In use: the saved rates (%1$s UTC, from %2$d day of logs).', 'In use: the saved rates (%1$s UTC, from %2$d days of logs).', (int) $saved['days'], 'bot-storm-radar' ), gmdate( 'Y-m-d H:i', (int) $saved['saved_at'] ), (int) $saved['days'] ) );
		} elseif ( $learned ) {
			WP_CLI::log( __( 'In use: the learned rates.', 'bot-storm-radar' ) );
		} else {
			WP_CLI::log( __( 'In use: none yet, so there is no endpoint pressure warning.', 'bot-storm-radar' ) );
		}

		if ( ! empty( $assoc['forget'] ) ) {
			if ( ! $saved ) {
				WP_CLI::error( __( 'There are no saved rates to forget.', 'bot-storm-radar' ) );
			}
			WP_CLI::confirm( __( 'Delete the saved rates and use the learned ones?', 'bot-storm-radar' ), $assoc );
			BotStormRadar_Endpoint_Pressure::forget_rates( $source );
			WP_CLI::success( __( 'Saved rates deleted.', 'bot-storm-radar' ) );
		} elseif ( ! empty( $assoc['save'] ) ) {
			WP_CLI::confirm( __( 'Save the proposed rates and use them from the next minute on?', 'bot-storm-radar' ), $assoc );
			BotStormRadar_Endpoint_Pressure::save_rates( $source, $columns['proposed'], count( $days ) );
			WP_CLI::success( __( 'Rates saved. The rest of the baseline is unchanged.', 'bot-storm-radar' ) );
		} elseif ( $has_logs ) {
			WP_CLI::log( __( 'Preview only, nothing was saved. A day much higher than the others may hold an attack: leave it out. Add --save to use the proposed rates.', 'bot-storm-radar' ) );
		}
	}

	/**
	 * The readable files named in --clean-logs; stops on one that is not.
	 *
	 * @param array $assoc
	 * @return array
	 */
	private static function clean_files( $assoc ) {
		$files = array_filter( array_map( 'trim', explode( ',', (string) $assoc['clean-logs'] ) ), 'strlen' );
		foreach ( $files as $f ) {
			if ( ! is_file( $f ) || ! is_readable( $f ) ) {
				/* translators: %s: file path */
				WP_CLI::error( sprintf( __( 'Cannot read %s.', 'bot-storm-radar' ), $f ) );
			}
		}
		return $files;
	}

	/**
	 * The --gate dry run.
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	private function replay_gate( $args, $assoc ) {
		$t0  = microtime( true );
		$s   = BotStormRadar_Gate_Replay::run(
			$args,
			array(
				'root'        => $assoc['root'] ?? '',
				'home'        => $assoc['home'] ?? '',
				'verify_bots' => ! empty( $assoc['verify-bots'] ),
			)
		);
		$ms  = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		$set = BotStormRadar_Trips::settings();
		$pct = function ( $a, $b ) {
			return $b > 0 ? round( 100 * $a / $b ) . '%' : '-';
		};
		/* translators: 1: first date and time in the logs, 2: last date and time in the logs, 3: log lines read, 4: unparsed lines, 5: milliseconds */
		WP_CLI::log( sprintf( __( 'Gate dry run over %1$s to %2$s UTC: %3$d lines (%4$d unparsed), %5$d ms. Nothing was written.', 'bot-storm-radar' ), gmdate( 'Y-m-d H:i', (int) $s['first'] ), gmdate( 'Y-m-d H:i', (int) $s['last'] ), $s['lines'], $s['bad'], $ms ) );
		/* translators: 1: probes that trip a ban, 2: window in minutes, 3: missing pages a minute that trip a ban, 4: ban length in minutes, 5: ban length on a repeat in hours */
		WP_CLI::log( sprintf( __( 'Settings: probe trip %1$d in %2$d min, page-404 trip %3$d a minute, ban %4$d min (%5$d h on a repeat), simulated as enforce mode.', 'bot-storm-radar' ), $set['probe']['count'], intdiv( $set['probe']['window'], 60 ), $set['404']['count'], intdiv( $set['probe']['ttl'], 60 ), intdiv( $set['ttl_repeat'], 3600 ) ) );
		WP_CLI::log( '' );
		/* translators: 1: requests the web server already refused, 2: how many of them were probes */
		WP_CLI::log( sprintf( __( 'Refused by the web server already (403, 429, 444): %1$d, of which %2$d probes. The gate never sees these.', 'bot-storm-radar' ), $s['server_refused'], $s['server_probes'] ) );
		/* translators: %d: number of requests */
		WP_CLI::log( sprintf( __( 'Static files served by the web server: %d.', 'bot-storm-radar' ), $s['static'] ) );
		/* translators: %d: number of requests */
		WP_CLI::log( sprintf( __( 'Reached PHP: %d.', 'bot-storm-radar' ), $s['php'] ) );
		$cls = array();
		foreach ( $s['probe_classes'] as $c => $n ) {
			$cls[] = $c . ' ' . $n;
		}
		/* translators: 1: number of probes, 2: probe classes with their counts, or "none" */
		WP_CLI::log( '  ' . sprintf( __( 'probes the gate would refuse: %1$d (%2$s)', 'bot-storm-radar' ), $s['probes'], $cls ? implode( ', ', $cls ) : __( 'none', 'bot-storm-radar' ) ) );
		/* translators: %d: number of requests */
		WP_CLI::log( '  ' . sprintf( __( 'requests from addresses under a simulated ban: %d', 'bot-storm-radar' ), $s['banned_hits'] ) );
		/* translators: 1: page builds saved, 2: requests that reached PHP, 3: percentage */
		WP_CLI::log( '  ' . sprintf( __( 'WordPress builds saved: %1$d of %2$d (%3$s)', 'bot-storm-radar' ), $s['saved'], $s['php'], $pct( $s['saved'], $s['php'] ) ) );
		WP_CLI::log( '' );
		if ( empty( $assoc['verify-bots'] ) ) {
			/* translators: 1: bans, 2: addresses, 3: trips on protected addresses skipped, 4: search-bot claims */
			$trips_line = __( 'Trips: %1$d bans for %2$d addresses; %3$d trips on protected addresses skipped; %4$d search-bot claims held pending (not verified; add --verify-bots).', 'bot-storm-radar' );
		} else {
			/* translators: 1: bans, 2: addresses, 3: trips on protected addresses skipped, 4: search-bot claims */
			$trips_line = __( 'Trips: %1$d bans for %2$d addresses; %3$d trips on protected addresses skipped; %4$d search-bot claims checked by DNS.', 'bot-storm-radar' );
		}
		WP_CLI::log( sprintf( $trips_line, count( $s['trips'] ), $s['trip_addresses'], $s['protected_skip'], count( $s['pending'] ) ) );
		foreach ( array_slice( $s['trips'], 0, max( 0, (int) ( $assoc['list'] ?? 30 ) ) ) as $t ) {
			if ( '' === $t['claim'] ) {
				/* translators: 1: date and time, 2: IP address, 3: reason, 4: time the ban ends, 5: probed paths */
				WP_CLI::log( '  ' . sprintf( __( '%1$s UTC  %2$-39s %3$-5s until %4$s  %5$s', 'bot-storm-radar' ), gmdate( 'Y-m-d H:i:s', $t['at'] ), $t['ip'], $t['reason'], gmdate( 'H:i', $t['until'] ), implode( ' ', $t['paths'] ) ) );
			} else {
				/* translators: 1: date and time, 2: IP address, 3: reason, 4: time the ban ends, 5: the search bot the address claims to be, 6: probed paths */
				WP_CLI::log( '  ' . sprintf( __( '%1$s UTC  %2$-39s %3$-5s until %4$s  claims %5$s  %6$s', 'bot-storm-radar' ), gmdate( 'Y-m-d H:i:s', $t['at'] ), $t['ip'], $t['reason'], gmdate( 'H:i', $t['until'] ), $t['claim'], implode( ' ', $t['paths'] ) ) );
			}
		}
		foreach ( $s['pending'] as $ip => $claim ) {
			/* translators: 1: IP address, 2: the search bot the address claims to be */
			WP_CLI::log( '  ' . sprintf( __( 'pending  %1$-39s claims %2$s', 'bot-storm-radar' ), $ip, $claim ) );
		}
		WP_CLI::log( '' );
		WP_CLI::log( __( 'A log does not say who was logged in; every request was treated as anonymous. Without --root the missing-PHP rule was skipped.', 'bot-storm-radar' ) );
	}

	/**
	 * @param array $events path => event
	 * @return string
	 */
	private static function events( array $events ) {
		$out = array();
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
 // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- the WP-CLI command classes are registered together.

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
			/* translators: 1: the id that was given, 2: comma-separated list of reserved ids */
			WP_CLI::error( sprintf( __( '"%1$s" is not a valid source id: 1 to 20 lowercase letters and digits, starting with a letter, and not one of %2$s.', 'bot-storm-radar' ), $id, implode( ', ', BotStormRadar_Sources::RESERVED ) ) );
		}
		$logs = array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc['logs'] ) ) ) );
		if ( empty( $logs ) ) {
			WP_CLI::error( __( 'Give at least one log file with --logs.', 'bot-storm-radar' ) );
		}
		foreach ( $logs as $path ) {
			if ( 0 !== strpos( $path, '/' ) ) {
				/* translators: %s: file path */
					WP_CLI::error( sprintf( __( '%s is not an absolute path.', 'bot-storm-radar' ), $path ) );
			}
			if ( ! is_file( $path ) ) {
				/* translators: %s: file path */
					WP_CLI::warning( sprintf( __( '%s does not exist yet; it will be read from its first line once it does.', 'bot-storm-radar' ), $path ) );
			} elseif ( ! is_readable( $path ) ) {
				/* translators: %s: file path */
					WP_CLI::error( sprintf( __( '%s is not readable by this user.', 'bot-storm-radar' ), $path ) );
			}
		}
		$existing = BotStormRadar_Log_Source::get( $id );
		$alert_to = (string) ( $existing['alert_to'] ?? '' );
		if ( array_key_exists( 'alert-to', $assoc ) ) {
			$given = array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc['alert-to'] ) ) ) );
			$valid = BotStormRadar_Helpers::sanitize_email_list( (string) $assoc['alert-to'] );
			if ( count( $valid ) !== count( $given ) ) {
				/* translators: %s: comma-separated list of the rejected addresses */
					WP_CLI::error( sprintf( __( 'Not valid email addresses: %s.', 'bot-storm-radar' ), implode( ', ', array_diff( $given, $valid ) ) ) );
			}
			$alert_to = implode( ', ', $valid );
		}
		BotStormRadar_Log_Source::save(
			$id,
			array(
				'label'    => $assoc['label'] ?? ( $existing['label'] ?? ucfirst( $id ) ),
				'profile'  => $assoc['profile'],
				'logs'     => $logs,
				'alert_to' => $alert_to,
				'created'  => $existing['created'] ?? time(),
			)
		);
		if ( null === $existing ) {
			/* translators: 1: log source id, 2: number of log files */
			$done = _n( 'Added source "%1$s" with %2$d log file.', 'Added source "%1$s" with %2$d log files.', count( $logs ), 'bot-storm-radar' );
		} else {
			/* translators: 1: log source id, 2: number of log files */
			$done = _n( 'Updated source "%1$s" with %2$d log file.', 'Updated source "%1$s" with %2$d log files.', count( $logs ), 'bot-storm-radar' );
		}
		WP_CLI::success( sprintf( $done, $id, count( $logs ) ) );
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
		$rows = array();
		foreach ( BotStormRadar_Log_Source::all() as $id => $def ) {
			$st     = BotStormRadar_Log_Source::state( $id );
			$storm  = BotStormRadar_Storm::get_state( $id );
			$rows[] = array(
				'id'       => $id,
				'label'    => $def['label'],
				'profile'  => $def['profile'],
				'logs'     => implode( ',', $def['logs'] ),
				'state'    => $storm['state'],
				'last_run' => $st['last_run'] ? gmdate( 'Y-m-d H:i:s', $st['last_run'] ) . ' UTC' : __( 'never', 'bot-storm-radar' ),
				/* translators: %s: list of e-mail addresses */
				'alert_to' => '' === (string) ( $def['alert_to'] ?? '' ) ? sprintf( __( '%s (site default)', 'bot-storm-radar' ), implode( ', ', BotStormRadar_Sources::alert_recipients( $id ) ) ) : implode( ', ', BotStormRadar_Sources::alert_recipients( $id ) ),
				'alerts'   => BotStormRadar_Sources::alerts_ready( $id ) ? __( 'on', 'bot-storm-radar' ) : __( 'after the first full day', 'bot-storm-radar' ),
			);
		}
		WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'id', 'label', 'profile', 'logs', 'state', 'last_run', 'alert_to', 'alerts' ) );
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
	 */
	public function reset_baseline( $args ) {
		$id = (string) $args[0];
		if ( null === BotStormRadar_Log_Source::get( $id ) ) {
			/* translators: %s: log source id */
			WP_CLI::error( sprintf( __( 'No source "%s".', 'bot-storm-radar' ), $id ) );
		}
		$b = BotStormRadar_Baseline::effective( $id );
		if ( empty( $b['ips_median'] ) ) {
			$was = __( 'nothing learned yet', 'bot-storm-radar' );
		} else {
			/* translators: 1: median distinct addresses per minute, 2: number of days, 3: baseline status */
			$was = sprintf( _n( 'was median %1$s distinct addresses per minute over %2$d day, %3$s', 'was median %1$s distinct addresses per minute over %2$d days, %3$s', (int) $b['days'], 'bot-storm-radar' ), BotStormRadar_Metrics::fmt( $b['ips_median'], 0 ), (int) $b['days'], (string) $b['status'] );
		}
		BotStormRadar_Baseline::reset( $id );
		/* translators: 1: log source id, 2: what the baseline was, for example "nothing learned yet" */
		WP_CLI::success( sprintf( __( 'Baseline of "%1$s" forgotten (%2$s). Learning starts again from the next full UTC day; alerts for this source resume once the baseline holds one full day.', 'bot-storm-radar' ), $id, $was ) );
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
			/* translators: %s: log source id */
			WP_CLI::error( sprintf( __( 'No source "%s".', 'bot-storm-radar' ), $id ) );
		}
		BotStormRadar_Log_Source::remove( $id, ! empty( $assoc['purge'] ) );
		if ( empty( $assoc['purge'] ) ) {
			/* translators: %s: log source id */
			$done = __( 'Removed source "%s".', 'bot-storm-radar' );
		} else {
			/* translators: %s: log source id */
			$done = __( 'Removed source "%s" and its data.', 'bot-storm-radar' );
		}
		WP_CLI::success( sprintf( $done, $id ) );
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
