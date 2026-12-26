<?php
/**
 * Regression suite for #161. Run on a disposable local WordPress installation:
 * php dev-tools/test-endpoint-pressure.php /absolute/path/to/wordpress
 * Uses actual recorder, counters, storage, state machine and combined-log
 * replay. No requests to a live server; generated addresses and logs only.
 */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	fwrite( STDERR, "Usage: php dev-tools/test-endpoint-pressure.php /path/to/local/wordpress\n" );
	exit( 2 );
}
require rtrim( $argv[1], '/\\' ) . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() ) {
	fwrite( STDERR, "Use a disposable local WordPress installation (WP_ENVIRONMENT_TYPE=local).\n" );
	exit( 2 );
}
require_once dirname( __DIR__ ) . '/bot-storm-radar.php';
foreach ( array( 'log-line', 'log-cursor', 'log-source' ) as $file ) {
	require_once dirname( __DIR__ ) . '/includes/class-botstormradar-' . $file . '.php';
}

$checks = 0;
function expect( $condition, $message ) {
	global $checks;
	++$checks;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	echo "ok $checks - $message\n";
}

/** Finish a minute via the real native recorder and metric path. */
function minute_row( $minute, $source, array $events, array $opts, array $baseline ) {
	BotStormRadar_Counters::force( 'memory' );
	foreach ( $events as $event ) {
		BotStormRadar_Recorder::ingest( $event + array( 'ua' => 'Regression client', 'session' => '', 'status' => 200, 'ms' => 0 ), $minute );
	}
	$row = BotStormRadar_Metrics::compute_minute( $minute, $opts, $baseline, $source );
	BotStormRadar_Storage::add_minute( $row, $source );
	BotStormRadar_Counters::memory_purge( 'm:' . $minute . ':' );
	return $row;
}

/** Three different, synthetic IPv4 networks per minute. */
function distributed_events( $index, $class = 'login' ) {
	$events = array();
	for ( $j = 0; $j < 3; ++$j ) {
		$events[] = array( 'class' => $class, 'ip' => '10.' . ( $index * 3 + $j + 1 ) . '.0.1' );
	}
	return $events;
}

function log_line( $minute, $ip, $path, $status = 200 ) {
	return sprintf( "%s - - [%s] \"GET %s HTTP/1.1\" %d 10 \"-\" \"Regression client\"\n", $ip, gmdate( 'd/M/Y:H:i:s +0000', $minute * 60 ), $path, $status );
}

$opts      = Bot_Storm_Radar::get_default_options();
$baseline  = array( 'ips_median' => 100, 'endpoint_p90' => array( 'login' => 0.0, 'rest' => 0.0, 'revision' => 0.0 ) );
$source    = 'epreg' . substr( md5( uniqid( '', true ) ), 0, 8 );
$other     = $source . 'b';
$replay    = $source . 'r';
$start     = intdiv( time(), 60 ) - 180;
$paths     = array();
$original  = get_option( Bot_Storm_Radar::OPTION_KEY, false );
$opts['alert_on_warning'] = 0;
$opts['alert_on_storm']   = 0;
$opts['alert_on_calm']    = 0;
$opts['endpoint_pressure'] = 1;
update_option( Bot_Storm_Radar::OPTION_KEY, $opts );
BotStormRadar_Helpers::flush_options();
add_filter( 'pre_wp_mail', '__return_true' );

try {
	$rows = array();
	for ( $i = 0; $i < 10; ++$i ) {
		$m = $start + $i;
		$rows[ $m ] = minute_row( $m, $source, distributed_events( $i ), $opts, $baseline );
		expect( 0 === $rows[ $m ]['score'], 'minute score remains zero below the global gate' );
		if ( $i < 9 ) {
			expect( empty( $rows[ $m ]['endpoint_pressure'] ), 'no signal before the full window' );
		}
	}
	$last = $rows[ $m ];
	expect( 'login' === ( $last['endpoint_pressure']['class'] ?? '' ), 'native recorder identifies the sustained login class' );
	expect( 30 === $last['endpoint_pressure']['requests'], 'request total covers exactly ten minutes' );
	expect( $last['endpoint_pressure']['networks'] >= 12 && $last['endpoint_pressure']['networks'] <= 30, 'network evidence is a conservative lower bound' );
	expect( 16 === strlen( $last['endpoint_slots']['login'] ), 'stored sketch is only a fixed-size bitmap' );
	$transitions = BotStormRadar_Storm::step( $last, $opts, $source );
	expect( 'warning' === BotStormRadar_Storm::get_state( $source )['state'], 'independent signal enters warning at score zero' );
	expect( count( $transitions ) === 1 && 'warning' === $transitions[0]['to'], 'endpoint pressure alone cannot enter storm' );
	expect( false !== strpos( $transitions[0]['explanation'], 'Sustained endpoint pressure' ), 'timeline explains the distinct signal' );
	$with_error = $last;
	$with_error['err5'] = 1;
	expect( '' !== BotStormRadar_Mail_Filter::qualifies( $with_error, $opts ), 'mail filtering recognizes endpoint warning with a 5xx response' );
	expect( '' === BotStormRadar_Mail_Filter::qualifies( $last, $opts ), 'mail filter still requires its separate impact evidence' );

	for ( $j = 1; $j <= 20; ++$j ) {
		$quiet = minute_row( $m + $j, $source, array(), $opts, $baseline );
		BotStormRadar_Storm::step( $quiet, $opts, $source );
	}
	expect( 'calm' === BotStormRadar_Storm::get_state( $source )['state'], 'warning clears after the window becomes quiet and normal hold time elapses' );

	$higher = $baseline['endpoint_p90'];
	$higher['login'] = 3.0;
	expect( null === BotStormRadar_Endpoint_Pressure::signal( $rows, $m, $higher ), 'ordinary sustained class volume does not warn' );
	$gap = $rows;
	unset( $gap[ $m - 1 ] );
	expect( null === BotStormRadar_Endpoint_Pressure::signal( $gap, $m, $baseline['endpoint_p90'] ), 'missing minute prevents endpoint inference' );
	$gap = $rows;
	$gap[ $m - 1 ]['incomplete'] = 1;
	expect( null === BotStormRadar_Endpoint_Pressure::signal( $gap, $m, $baseline['endpoint_p90'] ), 'incomplete minute prevents endpoint inference' );
	$gap = $rows;
	unset( $gap[ $m - 1 ]['endpoint_slots'] );
	expect( null === BotStormRadar_Endpoint_Pressure::signal( $gap, $m, $baseline['endpoint_p90'] ), 'pre-upgrade rows cannot provide sketch evidence' );
	$flash = $rows;
	foreach ( $flash as $key => &$row ) {
		if ( $key !== $m ) { $row['classes'] = array(); $row['endpoint_slots'] = array(); }
	}
	unset( $row );
	expect( null === BotStormRadar_Endpoint_Pressure::signal( $flash, $m, $baseline['endpoint_p90'] ), 'a flash burst does not trigger the sustained rule' );
	$only = minute_row( $m, $other, distributed_events( 9 ), $opts, $baseline );
	expect( empty( $only['endpoint_pressure'] ), 'minutes from another source cannot complete a window' );

	$disabled = $opts;
	$disabled['endpoint_pressure'] = 0;
	update_option( Bot_Storm_Radar::OPTION_KEY, $disabled );
	BotStormRadar_Helpers::flush_options();
	$off = minute_row( $m + 1, $source, distributed_events( 10 ), $disabled, $baseline );
	update_option( Bot_Storm_Radar::OPTION_KEY, $opts );
	BotStormRadar_Helpers::flush_options();
	expect( ! isset( $off['endpoint_slots'] ) && ! isset( $off['endpoint_pressure'] ), 'disabled signal neither stores a sketch nor warns' );
	$off_state = BotStormRadar_Storm::step( $last, $disabled, $other );
	expect( ! $off_state, 'disabled setting ignores old signal rows' );

	BotStormRadar_Storage::clear( $other );
	for ( $i = 0; $i < 10; ++$i ) {
		// IPv6 privacy addresses in one /48 still supply one network.
		$same = array( array( 'class' => 'login', 'ip' => 'fd00:1:2:' . dechex( $i ) . '::1' ), array( 'class' => 'login', 'ip' => 'fd00:1:2:' . dechex( $i ) . '::2' ) );
		$same_row = minute_row( $start + $i, $other, $same, $opts, $baseline );
	}
	expect( empty( $same_row['endpoint_pressure'] ), 'rotating addresses in one network do not look distributed' );
	BotStormRadar_Storage::clear( $other );
	for ( $i = 0; $i < 10; ++$i ) {
		$split = distributed_events( $i, $i % 2 ? 'login' : 'rest' );
		$split_row = minute_row( $start + $i, $other, $split, $opts, $baseline );
	}
	expect( empty( $split_row['endpoint_pressure'] ), 'different request classes are not pooled' );

	// Verified bot verdicts do not supply distribution evidence, although
	// their requests remain in the existing totals and score.
	BotStormRadar_Storage::clear( $other );
	BotStormRadar_Counters::force( 'memory' );
	for ( $i = 0; $i < 10; ++$i ) {
		$events = distributed_events( $i );
		foreach ( $events as &$event ) {
			$event['ua'] = 'Googlebot';
			BotStormRadar_Counters::set_value( 'g:bot:' . $event['ip'], array( 'v' => 'verified' ) );
		}
		unset( $event );
		$verified = minute_row( $start + $i, $other, $events, $opts, $baseline );
	}
	expect( empty( $verified['endpoint_slots'] ) && empty( $verified['endpoint_pressure'] ) && 3 === $verified['total'], 'verified bots add no network evidence but still count as requests' );
	BotStormRadar_Counters::memory_reset();

	// The bounded sketch must not lower the existing transient entity cap.
	$test_minute = $start - 1000;
	$prefix = 'm:' . $test_minute . ':';
	$transient_name = 'botstormradar_m:' . $test_minute;
	delete_transient( $transient_name );
	BotStormRadar_Counters::force( 'transient' );
	for ( $i = 0; $i < 32; ++$i ) {
		BotStormRadar_Counters::incr( $prefix . 'ep_slot:login:' . $i );
	}
	// The original cap includes the _ttl aggregate bookkeeping key.
	for ( $i = 0; $i < BotStormRadar_Counters::TRANSIENT_CAP - 1; ++$i ) {
		BotStormRadar_Counters::incr( $prefix . 'ip:' . $i );
	}
	expect( ! BotStormRadar_Counters::minute_full( $test_minute ), 'sketch slots do not exhaust the existing entity cap early' );
	expect( 0 === BotStormRadar_Counters::incr( $prefix . 'ip:overflow' ) && BotStormRadar_Counters::minute_full( $test_minute ), 'existing fallback still marks overflowing minutes incomplete' );
	BotStormRadar_Counters::force( null );
	delete_transient( $transient_name );

	// Actual combined-log replay, no daily class baseline yet: the preceding
	// hour supplies a reference. Source and paths are independent of site rows.
	foreach ( array( 'wordpress' => array( '/wp-login.php', 'login' ), 'mediawiki' => array( '/api.php?action=query', 'rest' ) ) as $profile => $target ) {
		$path = tempnam( sys_get_temp_dir(), 'bsr-endpoint-' );
		$paths[] = $path;
		$log = '';
		for ( $i = 0; $i < 60; ++$i ) {
			$log .= log_line( $start + $i, '10.200.0.1', 'wordpress' === $profile ? '/' : '/wiki/Test' );
		}
		for ( $i = 0; $i < 10; ++$i ) {
			foreach ( distributed_events( $i ) as $event ) {
				$log .= log_line( $start + 60 + $i, $event['ip'], $target[0] );
			}
		}
		// A refused request is not counted in the class or in the sketch.
		$log .= log_line( $start + 69, '10.222.0.1', $target[0], 429 );
		file_put_contents( $path, $log );
		$result = BotStormRadar_Log_Source::replay( $replay, $profile, array( $path ), array( 'ips_median' => 100 ) );
		$replayed = BotStormRadar_Storage::minutes_last( 1, $start + 69, $replay );
		$replayed = end( $replayed );
		expect( 0 === $result['bad'] && 70 === $result['minutes'], "$profile replay parsed all minutes" );
		expect( 1 === $result['refused'], "$profile replay excludes the refused request" );
		expect( $target[1] === ( $replayed['endpoint_pressure']['class'] ?? '' ), "$profile replay identifies the sensitive class" );
		expect( 30 === $replayed['endpoint_pressure']['requests'], "$profile replay uses only admitted traffic" );
		expect( 0 === $replayed['score'], "$profile replay leaves the minute score unchanged" );
		expect( 1 === count( $result['transitions'] ) && 'warning' === $result['transitions'][0]['to'], "$profile replay enters warning only" );
	}

	// Frozen global baseline must survive an upgrade while the class reference
	// is learned independently. Test enough complete historical rows for a day.
	BotStormRadar_Storage::clear( $other );
	$day = intdiv( time(), 86400 ) - 3;
	$today = ( $day + 1 ) * 86400 + 100;
	$key = BotStormRadar_Sources::option( BotStormRadar_Baseline::OPTION, $other );
	update_option( $key, array( 'started' => ( $day - 2 ) * 86400, 'days' => array(), 'learned' => array( 'ips_median' => 42, 'days' => 7 ), 'last_day' => '' ) );
	for ( $i = 0; $i < 60; ++$i ) {
		BotStormRadar_Storage::add_minute( array( 'm' => $day * 1440 + $i, 'ips' => 2, 'classes' => array( 'login' => 2 ) ), $other );
	}
	BotStormRadar_Baseline::maybe_rollover( $today, $other );
	$effective = BotStormRadar_Baseline::effective( $other );
	expect( 42 === $effective['ips_median'], 'old frozen global baseline stays unchanged' );
	expect( 2.0 === $effective['endpoint_p90']['login'], 'daily class reference is available provisionally' );
	expect( 0.0 === $effective['endpoint_p90']['rest'], 'empty classes contribute zero to daily reference' );

	// Seven newly summarized days freeze only the new class reference.
	$stored = BotStormRadar_Baseline::get( $other );
	for ( $i = 1; $i <= 6; ++$i ) {
			$stored['days'][ gmdate( 'Y-m-d', ( $day - $i ) * 86400 ) ] = array( 'ips_median' => 3, 'ips_p90' => 3, 'asset_median' => null, 'endpoint_p90' => array( 'login' => 4.0, 'rest' => 0.0 ), 'minutes' => 60 );
	}
	$stored['last_day'] = '';
	update_option( $key, $stored );
	BotStormRadar_Baseline::maybe_rollover( $today, $other );
	$frozen = BotStormRadar_Baseline::get( $other )['learned'];
	expect( 4.0 === $frozen['endpoint_p90']['login'] && 42 === $frozen['ips_median'], 'class reference freezes independently after seven qualifying days' );
	// A subsequent day must not change either frozen reference.
	for ( $i = 0; $i < 60; ++$i ) {
		BotStormRadar_Storage::add_minute( array( 'm' => ( $day + 1 ) * 1440 + $i, 'ips' => 100, 'classes' => array( 'login' => 100 ) ), $other );
	}
	BotStormRadar_Baseline::maybe_rollover( $today + 86400, $other );
	expect( $frozen === BotStormRadar_Baseline::get( $other )['learned'], 'later busy days cannot move the frozen reference' );

	// Old detector still escalates a high score with endpoint signal disabled.
	BotStormRadar_Log_Source::purge( $other );
	$flash_row = array( 'm' => $m, 'ips' => 200, 'total' => 200, 'score' => 90 );
	BotStormRadar_Storm::step( $flash_row, $disabled, $other );
	expect( 'storm' === BotStormRadar_Storm::get_state( $other )['state'], 'existing minute score still drives storm detection' );
	printf( "\n%d checks passed (%s, PHP %s).\n", $checks, get_bloginfo( 'version' ), PHP_VERSION );
} finally {
	foreach ( array( $source, $other, $replay ) as $id ) { BotStormRadar_Log_Source::purge( $id ); }
	foreach ( $paths as $path ) { unlink( $path ); }
	BotStormRadar_Counters::memory_reset();
	BotStormRadar_Counters::force( null );
	if ( false === $original ) { delete_option( Bot_Storm_Radar::OPTION_KEY ); } else { update_option( Bot_Storm_Radar::OPTION_KEY, $original ); }
	BotStormRadar_Helpers::flush_options();
}
