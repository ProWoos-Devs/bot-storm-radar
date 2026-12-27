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

/** Requests from networks never seen before in this run. */
function fresh_events( $count, $class = 'login' ) {
	static $n = 0;
	$events = array();
	for ( $j = 0; $j < $count; ++$j ) {
		++$n;
		$events[] = array( 'class' => $class, 'ip' => ( 11 + intdiv( $n, 65536 ) ) . '.' . ( intdiv( $n, 256 ) % 256 ) . '.' . ( $n % 256 ) . '.9' );
	}
	return $events;
}

/** Ten minutes of $make( minute index ); returns the last row. */
function window( $source, $start, $rate, $opts, callable $make ) {
	BotStormRadar_Storage::clear( $source );
	for ( $i = 0; $i < 10; ++$i ) {
		$row = minute_row( $start + $i, $source, $make( $i ), $opts, array( 'ips_median' => 100, 'endpoint_p90' => array( 'login' => (float) $rate ) ) );
	}
	return $row;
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
	expect( 0 === Bot_Storm_Radar::get_default_options()['endpoint_pressure'], 'the signal is off by default' );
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
	expect( $last['endpoint_pressure']['networks'] >= 16 && $last['endpoint_pressure']['networks'] <= 30, 'network estimate stays within the requests seen' );
	expect( 64 === strlen( $last['endpoint_slots']['login'] ), 'stored sketch is only a fixed-size bitmap' );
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

	// Slow to moderate swarms, every request from another network, against a
	// quiet class and against busy ones with their usual traffic underneath.
	foreach ( array( 10, 15, 20, 25, 30 ) as $rate ) {
		$row = window( $other, $start, 0, $opts, function () use ( $rate ) {
			return fresh_events( $rate );
		} );
		$sig = $row['endpoint_pressure'] ?? array();
		expect( 'login' === ( $sig['class'] ?? '' ) && 0 === $row['score'], "quiet class: $rate requests a minute warn at score zero" );
		expect( $sig['networks'] >= 8 * $rate && $sig['networks'] <= 10 * $rate, "quiet class: network estimate at $rate a minute is within a fifth of the truth" );
		$row = window( $other, $start, 5, $opts, function () use ( $rate ) {
			return array_merge( fresh_events( 5 ), fresh_events( $rate ) );
		} );
		expect( ( 5 + $rate > 15 ) === ! empty( $row['endpoint_pressure'] ), "busy class (normal 5): $rate extra a minute " . ( 5 + $rate > 15 ? 'warn' : 'stay within three times normal' ) );
		$row = window( $other, $start, 20, $opts, function () use ( $rate ) {
			return array_merge( fresh_events( 20 ), fresh_events( $rate ) );
		} );
		expect( empty( $row['endpoint_pressure'] ), "very busy class (normal 20): $rate extra a minute stay within three times normal" );
	}

	// A full sketch must not blind the signal, nor make it trigger-happy.
	$row = window( $other, $start, 20, $opts, function () {
		return fresh_events( 120 );
	} );
	expect( 1 === ( $row['endpoint_pressure']['saturated'] ?? 0 ), 'saturated window: a distributed surge still warns' );
	expect( false !== strpos( BotStormRadar_Endpoint_Pressure::explain( $row['endpoint_pressure'] ), 'or more' ), 'saturated window: the text says the figure is a floor' );
	$hammer = function ( $networks ) {
		return function () use ( $networks ) {
			$events = fresh_events( $networks );
			for ( $j = 0; $j < 400; ++$j ) {
				$events[] = array( 'class' => 'login', 'ip' => '10.1.1.' . ( $j % 5 + 1 ) );
			}
			return $events;
		};
	};
	$row = window( $other, $start, 20, $opts, $hammer( 120 ) );
	expect( empty( $row['endpoint_pressure'] ), 'saturated window: a few clients hammering among many visitors do not warn' );
	$row = window( $other, $start, 0, $opts, $hammer( 2 ) );
	expect( empty( $row['endpoint_pressure'] ), 'a few clients hammering a quiet class do not warn' );
	$polling = array();
	for ( $j = 0; $j < 20; ++$j ) {
		$polling[] = array( 'class' => 'login', 'ip' => '10.2.' . $j . '.1' );
	}
	$row = window( $other, $start, 0, $opts, function () use ( $polling ) {
		return $polling;
	} );
	expect( empty( $row['endpoint_pressure'] ), 'the same clients polling every minute do not warn' );

	// Bots that come back: the page, then the form. One network per two
	// requests must warn at every rate; one per five is below the limit.
	$returning = function ( $bots, $times ) {
		return function () use ( $bots, $times ) {
			$events = array();
			foreach ( fresh_events( $bots ) as $event ) {
				$events = array_merge( $events, array_fill( 0, $times, $event ) );
			}
			return $events;
		};
	};
	foreach ( array( 5, 10, 15, 30 ) as $bots ) {
		$row = window( $other, $start, 0, $opts, $returning( $bots, 2 ) );
		expect( 2 * $bots * 10 === ( $row['endpoint_pressure']['requests'] ?? 0 ), "$bots bots a minute making two requests each warn" );
		$row = window( $other, $start, 0, $opts, $returning( $bots, 5 ) );
		expect( empty( $row['endpoint_pressure'] ), "$bots clients a minute making five requests each do not warn" );
	}

	// A big crawler from few networks: 40 requests in ten minutes against a
	// quiet class. Networks are picked with a slot of their own, so the counts
	// on both sides of the limit are exact.
	$pool = array();
	for ( $j = 0; count( $pool ) < 16; ++$j ) {
		$ip = '10.3.' . $j . '.1';
		$pool += array( substr( hash( 'sha256', BotStormRadar_Helpers::network_key( $ip ) ), 0, 2 ) => $ip );
	}
	$pool    = array_values( $pool );
	$crawler = function ( $networks ) use ( $pool ) {
		return function ( $i ) use ( $networks, $pool ) {
			$events = array();
			for ( $j = 0; $j < 4; ++$j ) {
				$events[] = array( 'class' => 'login', 'ip' => $pool[ ( 4 * $i + $j ) % $networks ] );
			}
			return $events;
		};
	};
	$row = window( $other, $start, 0, $opts, $crawler( 15 ) );
	expect( empty( $row['endpoint_pressure'] ), 'a crawler from 15 networks does not warn' );
	$row = window( $other, $start, 0, $opts, $crawler( 16 ) );
	expect( 40 === ( $row['endpoint_pressure']['requests'] ?? 0 ), 'the same traffic from 16 networks warns' );

	// Without a daily reference there is nothing to compare with.
	for ( $i = 0; $i < 70; ++$i ) {
		$row = minute_row( $start + $i, $replay, $i < 60 ? array() : fresh_events( 3 ), $opts, array( 'ips_median' => 100 ) );
	}
	expect( empty( $row['endpoint_pressure'] ), 'no signal before the class has a daily reference' );

	// A finished storm ends on time while endpoint pressure goes on.
	BotStormRadar_Log_Source::purge( $other );
	$pressure = array( 'ips' => 3, 'total' => 3, 'score' => 0, 'endpoint_pressure' => $last['endpoint_pressure'] );
	BotStormRadar_Storm::step( array( 'm' => $start, 'ips' => 200, 'total' => 200, 'score' => 90 ), $opts, $other );
	$path = array( BotStormRadar_Storm::get_state( $other )['state'] );
	for ( $i = 1; $i <= 60; ++$i ) {
		foreach ( BotStormRadar_Storm::step( array( 'm' => $start + $i ) + $pressure, $opts, $other ) as $t ) {
			$path[] = $t['to'] . '@' . $i;
		}
	}
	expect( array( 'storm', 'cooling@15', 'calm@30', 'warning@31' ) === $path, 'endpoint pressure prolongs neither storm nor cooling, then warns once' );

	// Nor does it release a held storm mail; a held warning mail it may.
	$filter                 = $opts;
	$filter['alert_filter'] = 1;
	update_option( Bot_Storm_Radar::OPTION_KEY, $filter );
	BotStormRadar_Helpers::flush_options();
	$site_state = BotStormRadar_Storm::get_state();
	foreach ( array( 'storm' => false, 'warning' => true ) as $level => $may ) {
		BotStormRadar_Storm::reset();
		BotStormRadar_Storm::save_state( array( 'state' => $level ) + BotStormRadar_Storm::initial_state() );
		BotStormRadar_Mail_Filter::begin( $start );
		BotStormRadar_Mail_Filter::hold( $level, array( 'source' => 'site', 'from' => 'calm', 'to' => $level, 'at' => time(), 'minute' => $start, 'score' => 45, 'explanation' => '', 'metrics' => array( 'm' => $start, 'score' => 45 ) ) );
		BotStormRadar_Mail_Filter::observe( array( 'm' => $start + 1, 'err5' => 1 ) + $pressure, $filter );
		$held = BotStormRadar_Mail_Filter::get_state()['levels'][ $level ];
		expect( 'pending' === $held['status'] && $may === ( null !== $held['q'] ), "endpoint pressure with a 5xx " . ( $may ? 'releases' : 'does not release' ) . " a held $level mail" );
	}
	BotStormRadar_Storm::reset();
	BotStormRadar_Storm::save_state( $site_state );

	// Combined-log replay, with the setting off: the reference comes from a
	// separate clean log, and a two-hour incident never becomes normal.
	update_option( Bot_Storm_Radar::OPTION_KEY, $disabled );
	BotStormRadar_Helpers::flush_options();
	$old = ( intdiv( time(), 86400 ) - 3 ) * 1440;
	foreach ( array( 'wordpress' => array( '/wp-login.php', 'login', '/' ), 'mediawiki' => array( '/api.php?action=query', 'rest', '/wiki/Test' ) ) as $profile => $target ) {
		$clean   = tempnam( sys_get_temp_dir(), 'bsr-clean-' );
		$path    = tempnam( sys_get_temp_dir(), 'bsr-endpoint-' );
		$paths[] = $clean;
		$paths[] = $path;
		$log     = '';
		foreach ( array( 0, 1 ) as $d ) {
			for ( $i = 0; $i < 120; ++$i ) {
				$log .= log_line( $old + $d * 1440 + $i, '10.200.0.1', $target[2] );
				// Every other minute one ordinary request, and a refused flood.
				if ( $i % 2 ) {
					$log .= log_line( $old + $d * 1440 + $i, '10.201.0.1', $target[0] );
				}
				$log .= str_repeat( log_line( $old + $d * 1440 + $i, '10.202.0.1', $target[0], 429 ), 5 );
			}
		}
		file_put_contents( $clean, $log );
		$reference = BotStormRadar_Log_Source::clean_reference( $profile, array( $clean ) );
		$by_day = BotStormRadar_Log_Source::clean_days( $profile, array( $clean ) );
		expect( array( gmdate( 'Y-m-d', $old * 60 ), gmdate( 'Y-m-d', $old * 60 + 86400 ) ) === array_keys( $by_day ) && 120 === end( $by_day )['minutes'], "$profile clean logs are reported day by day" );
		expect( 1.0 === $reference[ $target[1] ] && 0.0 === $reference['register'], "$profile clean logs give the rate per class, without refused requests" );
		$log = '';
		for ( $i = 0; $i < 60; ++$i ) {
			$log .= log_line( $old + 2880 + $i, '10.200.0.1', $target[2] );
		}
		for ( $i = 0; $i < 120; ++$i ) {
			foreach ( fresh_events( 5 ) as $event ) {
				$log .= log_line( $old + 2940 + $i, $event['ip'], $target[0] );
			}
		}
		// A refused request is not counted in the class or in the sketch.
		$log .= log_line( $old + 3059, '10.222.0.1', $target[0], 429 );
		file_put_contents( $path, $log );
		$result = BotStormRadar_Log_Source::replay( $replay, $profile, array( $path ), array( 'ips_median' => 100, 'endpoint_p90' => $reference ) );
		$minutes  = BotStormRadar_Storage::minutes_last( 120, $old + 3059, $replay );
		$signaled = array_filter( $minutes, function ( $row ) {
			return ! empty( $row['endpoint_pressure'] );
		} );
		$replayed = end( $minutes );
		expect( 0 === $result['bad'] && 180 === $result['minutes'] && 1 === $result['refused'], "$profile replay parsed all minutes and left the refused request out" );
		expect( $target[1] === ( $replayed['endpoint_pressure']['class'] ?? '' ) && 50 === $replayed['endpoint_pressure']['requests'], "$profile replay identifies the class from admitted traffic" );
		expect( count( $signaled ) >= 110, "$profile replay keeps the signal through the whole two-hour incident" );
		expect( 0 === $replayed['score'] && 1 === count( $result['transitions'] ) && 'warning' === $result['transitions'][0]['to'], "$profile replay enters warning only, at score zero" );
		$result = BotStormRadar_Log_Source::replay( $replay, $profile, array( $path ), array( 'ips_median' => 100 ) );
		expect( array() === $result['transitions'], "$profile replay without clean logs leaves the signal out" );
		expect( ! BotStormRadar_Endpoint_Pressure::enabled( $disabled ), "$profile replay gives the switch back to the setting" );
	}
	$short   = tempnam( sys_get_temp_dir(), 'bsr-short-' );
	$paths[] = $short;
	file_put_contents( $short, log_line( $old, '10.200.0.1', '/' ) . log_line( $old + 30, '10.200.0.1', '/' ) );
	expect( array() === BotStormRadar_Log_Source::clean_reference( 'wordpress', array( $short ) ), 'half an hour of clean log is not a reference' );
	update_option( Bot_Storm_Radar::OPTION_KEY, $opts );
	BotStormRadar_Helpers::flush_options();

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

	// A rate learned during an attack hides it; rates saved from clean logs
	// bring the warning back and leave the baseline alone, and the reverse.
	$stored                                     = BotStormRadar_Baseline::get( $other );
	$stored['learned']['endpoint_p90']['login'] = 27.0;
	update_option( $key, $stored );
	$live = function () use ( $other, $start, $opts ) {
		BotStormRadar_Storage::clear( $other );
		for ( $i = 0; $i < 10; ++$i ) {
			$row = minute_row( $start + $i, $other, fresh_events( 27 ), $opts, BotStormRadar_Baseline::effective( $other ) );
		}
		return ! empty( $row['endpoint_pressure'] );
	};
	expect( ! $live(), 'a flood learned as normal stays silent' );
	BotStormRadar_Endpoint_Pressure::save_rates( $other, array( 'login' => 3 ) + array_fill_keys( BotStormRadar_Metrics::SENSITIVE_CLASSES, 0 ), 4 );
	expect( $live(), 'the same flood warns against saved rates' );
	expect( $stored === BotStormRadar_Baseline::get( $other ), 'saving rates leaves the whole baseline as it was' );
	expect( 42 === BotStormRadar_Baseline::effective( $other )['ips_median'] && 27.0 === BotStormRadar_Baseline::learned_endpoints( $other )['login'], 'global median and learned rates can still be read' );
	expect( array() === BotStormRadar_Endpoint_Pressure::saved_rates( $source ), 'saved rates belong to one source' );
	BotStormRadar_Baseline::reset( $other );
	expect( 3.0 === BotStormRadar_Baseline::effective( $other )['endpoint_p90']['login'] && null === BotStormRadar_Baseline::effective( $other )['ips_median'], 'resetting the baseline keeps the saved rates' );
	update_option( $key, $stored );
	BotStormRadar_Endpoint_Pressure::forget_rates( $other );
	expect( 27.0 === BotStormRadar_Baseline::effective( $other )['endpoint_p90']['login'], 'forgetting them goes back to the learned rates' );
	BotStormRadar_Endpoint_Pressure::save_rates( $other, array( 'login' => 3 ), 1 );
	BotStormRadar_Log_Source::purge( $other );
	expect( array() === BotStormRadar_Endpoint_Pressure::saved_rates( $other ), 'purging a source deletes its saved rates' );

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
