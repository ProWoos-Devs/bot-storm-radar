<?php
/**
 * Counter store (design v1, 8). Backends in order of preference:
 *
 *  - object_cache: a persistent object cache (Redis, Memcached) with atomic
 *    increments through wp_cache_incr().
 *  - apcu: shared memory on the PHP process pool, atomic apcu_inc().
 *  - transient: the fallback. Increments are buffered per request and written
 *    once at shutdown into one transient per minute bucket (one read and one
 *    write per request per touched bucket), so the database sees a bounded
 *    number of writes and never one per increment. Concurrent requests can
 *    lose updates; the dashboard warns while this backend is active.
 *  - memory: a plain PHP array for one process, never chosen by detection.
 *    The log reader forces it on the command line to build minute rows from
 *    web-server log lines without touching the site's live counters.
 *
 * Keys are "<scope>:<bucket>:<name>" where scope is m (minute bucket),
 * t (reserved for ten-minute buckets) or g (global, no bucket). The
 * transient backend groups by "<scope>:<bucket>".
 *
 * Counters never live in options on the request path.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counters on the backend that fits the site: object cache, APCu, transients or memory.
 */
class BotStormRadar_Counters {

	const GROUP = 'botstormradar';

	/**
	 * Default lifetimes: a minute bucket must survive long enough for the
	 * tick to read it late, a ten-minute bucket for one full window after it.
	 */
	const TTL_MINUTE = 1500;
	const TTL_TEN    = 1500;
	const TTL_GLOBAL = 86400;

	/**
	 * Transient fallback: cap on entries per bucket. Once a bucket is full, a
	 * new per-entity key (see ENTITY_PREFIXES) is neither stored nor counted,
	 * and the bucket is marked full so the minute can be reported as
	 * incomplete. The aggregate counters are always stored.
	 */
	const TRANSIENT_CAP = 2000;

	/**
	 * Minute counters that exist once per address, network, user agent or
	 * session. Only these are unbounded, so only these fall under the cap.
	 */
	const ENTITY_PREFIXES = array( 'ip:', 'net:', 'ua:', 'sess:', 'beacon_ip:', 'p404:', 'gprobe:' );

	/**
	 * The backend in use.
	 *
	 * @var string|null object_cache | apcu | transient | memory
	 */
	private static $backend = null;

	/**
	 * Backend forced by tests or by the BOTSTORMRADAR_COUNTER_BACKEND constant.
	 *
	 * @var string|null Forced backend (tests, or the BOTSTORMRADAR_COUNTER_BACKEND constant).
	 */
	private static $forced = null;

	/**
	 * Prefix of the keys stored in APCu.
	 *
	 * @var string
	 */
	private static $apcu_prefix = '';

	/**
	 * Transient backend state: group => array of key => value, and dirty flags.
	 *
	 * @var array
	 */
	private static $t_groups = array();
	/**
	 * Transient groups changed in this request and waiting to be saved.
	 *
	 * @var array<string, bool>
	 */
	private static $t_dirty = array();
	/**
	 * Whether the shutdown flush of the transient groups is registered.
	 *
	 * @var bool
	 */
	private static $t_flush_registered = false;

	/**
	 * Memory backend: key => value, and key => expiry timestamp.
	 *
	 * @var array
	 */
	private static $mem = array();
	/**
	 * Expiry times of the in-memory entries, by key.
	 *
	 * @var array<string, int>
	 */
	private static $mem_exp = array();

	/**
	 * Transient backend locks this process holds: key => owner token.
	 *
	 * @var array
	 */
	private static $claims = array();

	// ── Backend selection ───────────────────────────────────────────

	/**
	 * Return the counter backend in use, choosing one on the first call.
	 *
	 * @return string
	 */
	public static function backend() {
		if ( null !== self::$backend ) {
			return self::$backend;
		}
		$forced = self::$forced;
		if ( null === $forced && defined( 'BOTSTORMRADAR_COUNTER_BACKEND' ) ) {
			$forced = (string) BOTSTORMRADAR_COUNTER_BACKEND;
		}
		if ( in_array( $forced, array( 'object_cache', 'apcu', 'transient', 'memory' ), true ) ) {
			self::$backend = $forced;
		} elseif ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_incr' ) ) {
			self::$backend = 'object_cache';
		} elseif ( self::apcu_available() ) {
			self::$backend = 'apcu';
		} else {
			self::$backend = 'transient';
		}
		if ( 'apcu' === self::$backend ) {
			self::$apcu_prefix = 'botstormradar:' . substr( md5( defined( 'ABSPATH' ) ? ABSPATH : __DIR__ ), 0, 8 ) . ':';
		}
		return self::$backend;
	}

	/**
	 * Tell whether APCu is installed and enabled.
	 *
	 * @return bool
	 */
	public static function apcu_available() {
		return function_exists( 'apcu_inc' ) && function_exists( 'apcu_enabled' ) && apcu_enabled();
	}

	/**
	 * Force a backend (tests). Pass null to return to detection.
	 *
	 * @param string|null $backend Backend name, or null to detect it again.
	 */
	public static function force( $backend ) {
		self::flush();
		self::$forced   = $backend;
		self::$backend  = null;
		self::$t_groups = array();
		self::$t_dirty  = array();
		self::backend();
	}

	/**
	 * Human label for the dashboard.
	 *
	 * @return string
	 */
	public static function backend_label() {
		switch ( self::backend() ) {
			case 'object_cache':
				return __( 'Persistent object cache (atomic increments)', 'bot-storm-radar' );
			case 'apcu':
				return __( 'APCu shared memory (atomic increments)', 'bot-storm-radar' );
			case 'memory':
				return __( 'In-process memory (log reader)', 'bot-storm-radar' );
			default:
				return __( 'Transient fallback (database, one write per request)', 'bot-storm-radar' );
		}
	}

	// ── Public API ──────────────────────────────────────────────────

	/**
	 * Atomic increment; creates the key at $by when absent.
	 *
	 * @param string $key Counter key.
	 * @param int    $ttl Time to live in seconds.
	 * @param int    $by  Step (the gate channel drain adds a minute's count at once).
	 * @return int The new value (0 on backend failure, or when a full transient bucket could not take a new key).
	 */
	public static function incr( $key, $ttl = self::TTL_MINUTE, $by = 1 ) {
		$by = max( 1, (int) $by );
		switch ( self::backend() ) {
			case 'object_cache':
				// Increment first: one round trip for the common case of an
				// existing key. Backends whose incr() requires the key to exist
				// (core, Memcached) return false, then add() creates it with the
				// TTL; backends that create on increment (Redis) return 1, and
				// the key gets its TTL through set() so it cannot live forever.
				$v = wp_cache_incr( $key, $by, self::GROUP );
				if ( false === $v ) {
					if ( wp_cache_add( $key, $by, self::GROUP, $ttl ) ) {
						return $by;
					}
					$v = wp_cache_incr( $key, $by, self::GROUP );
					return false === $v ? 0 : (int) $v;
				}
				if ( $by === (int) $v ) {
					wp_cache_set( $key, $by, self::GROUP, $ttl );
				}
				return (int) $v;
			case 'apcu':
				apcu_add( self::$apcu_prefix . $key, 0, $ttl );
				$v = apcu_inc( self::$apcu_prefix . $key, $by );
				return false === $v ? 0 : (int) $v;
			case 'memory':
				if ( ! self::m_live( $key ) ) {
					self::$mem[ $key ]     = 0;
					self::$mem_exp[ $key ] = time() + (int) $ttl;
				}
				self::$mem[ $key ] += $by;
				return self::$mem[ $key ];
			default:
				return self::t_incr( $key, $ttl, $by );
		}
	}

	/**
	 * Read a counter.
	 *
	 * @param string $key Counter key.
	 * @return int
	 */
	public static function get( $key ) {
		switch ( self::backend() ) {
			case 'object_cache':
				$v = wp_cache_get( $key, self::GROUP );
				return false === $v ? 0 : (int) $v;
			case 'apcu':
				$v = apcu_fetch( self::$apcu_prefix . $key );
				return false === $v ? 0 : (int) $v;
			case 'memory':
				return self::m_live( $key ) ? (int) self::$mem[ $key ] : 0;
			default:
				return (int) self::t_get( $key, 0 );
		}
	}

	/**
	 * Read several counters at once.
	 *
	 * @param array $keys Counter keys.
	 * @return array key => int
	 */
	public static function get_multi( array $keys ) {
		$out = array();
		if ( empty( $keys ) ) {
			return $out;
		}
		switch ( self::backend() ) {
			case 'object_cache':
				if ( function_exists( 'wp_cache_get_multiple' ) ) {
					$vals = wp_cache_get_multiple( $keys, self::GROUP );
					foreach ( $keys as $k ) {
						$out[ $k ] = ( isset( $vals[ $k ] ) && false !== $vals[ $k ] ) ? (int) $vals[ $k ] : 0;
					}
					return $out;
				}
				foreach ( $keys as $k ) {
					$out[ $k ] = self::get( $k );
				}
				return $out;
			case 'apcu':
				$pref = array();
				foreach ( $keys as $k ) {
					$pref[] = self::$apcu_prefix . $k;
				}
				$vals = apcu_fetch( $pref );
				$vals = is_array( $vals ) ? $vals : array();
				foreach ( $keys as $k ) {
					$out[ $k ] = isset( $vals[ self::$apcu_prefix . $k ] ) ? (int) $vals[ self::$apcu_prefix . $k ] : 0;
				}
				return $out;
			case 'memory':
				foreach ( $keys as $k ) {
					$out[ $k ] = self::m_live( $k ) ? (int) self::$mem[ $k ] : 0;
				}
				return $out;
			default:
				foreach ( $keys as $k ) {
					$out[ $k ] = (int) self::t_get( $k, 0 );
				}
				return $out;
		}
	}

	/**
	 * Store an arbitrary value (registries, snapshots). Not atomic.
	 *
	 * @param string $key   Counter key.
	 * @param mixed  $value Value to store.
	 * @param int    $ttl   Time to live in seconds.
	 * @return bool
	 */
	public static function set_value( $key, $value, $ttl = self::TTL_MINUTE ) {
		switch ( self::backend() ) {
			case 'object_cache':
				return (bool) wp_cache_set( $key, $value, self::GROUP, $ttl );
			case 'apcu':
				return (bool) apcu_store( self::$apcu_prefix . $key, $value, $ttl );
			case 'memory':
				self::$mem[ $key ]     = $value;
				self::$mem_exp[ $key ] = time() + (int) $ttl;
				return true;
			default:
				self::t_set( $key, $value, $ttl );
				return true;
		}
	}

	/**
	 * Read a stored value from the active counter backend.
	 *
	 * @param string $key      Counter key.
	 * @param mixed  $fallback Value to return when the key is absent or has expired.
	 * @return mixed The stored value, or the fallback.
	 */
	public static function get_value( $key, $fallback = null ) {
		switch ( self::backend() ) {
			case 'object_cache':
				$v = wp_cache_get( $key, self::GROUP );
				return false === $v ? $fallback : $v;
			case 'apcu':
				$ok = false;
				$v  = apcu_fetch( self::$apcu_prefix . $key, $ok );
				return $ok ? $v : $fallback;
			case 'memory':
				return self::m_live( $key ) ? self::$mem[ $key ] : $fallback;
			default:
				return self::t_get( $key, $fallback );
		}
	}

	/**
	 * Add only when absent: the lock primitive for the tick and the page cache check. On the transient backend the lock is a row in the plugin's lock table, claimed atomically (see db_claim()); get_value() does not read it, and delete() removes it only for its owner.
	 *
	 * @param string $key   Counter key.
	 * @param mixed  $value Value to store.
	 * @param int    $ttl   Time to live in seconds.
	 * @return bool True when this call created the key.
	 */
	public static function add_value( $key, $value, $ttl = 120 ) {
		switch ( self::backend() ) {
			case 'object_cache':
				return (bool) wp_cache_add( $key, $value, self::GROUP, $ttl );
			case 'apcu':
				return (bool) apcu_add( self::$apcu_prefix . $key, $value, $ttl );
			case 'memory':
				if ( self::m_live( $key ) ) {
					return false;
				}
				self::$mem[ $key ]     = $value;
				self::$mem_exp[ $key ] = time() + (int) $ttl;
				return true;
			default:
				return self::db_claim( $key, $ttl );
		}
	}

	/**
	 * A lock that lives in the plugin's lock table whatever the counter
	 * backend is, for state that itself lives in the database: a web request
	 * and a WP-CLI process then see the same lock, also where APCu is on for
	 * the web and off for the command line.
	 *
	 * @param string $key
	 * @param int    $ttl
	 * @return bool True when this call took the lock.
	 */
	public static function db_lock( $key, $ttl ) {
		return self::db_claim( $key, $ttl );
	}

	/**
	 * Release a db_lock(), only while this process still owns it.
	 *
	 * @param string $key
	 */
	public static function db_unlock( $key ) {
		self::db_release( $key );
	}

	/**
	 * Claim a lock row in one statement, so two processes can never both
	 * hold it: INSERT IGNORE creates it, or an UPDATE takes it over once its
	 * expiry has passed. Each claim carries a random owner token. A get then
	 * a set, as with transients, lets two processes in between. The row lives
	 * in the plugin's own table (BotStormRadar_Bans::locks_table()): core's
	 * add_option() cannot claim atomically, it reads its cache and then
	 * inserts with ON DUPLICATE KEY UPDATE.
	 *
	 * @param string $key Counter key.
	 * @param int    $ttl Time to live in seconds.
	 * @return bool
	 */
	private static function db_claim( $key, $ttl ) {
		global $wpdb;
		$name     = self::lock_name( $key );
		$now      = time();
		$token    = bin2hex( random_bytes( 8 ) );
		$until    = $now + max( 1, (int) $ttl );
		$insert   = function () use ( $wpdb, $name, $until, $token ) {
			$quiet = $wpdb->suppress_errors();
			$r     = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}botstormradar_locks (name, expires_at, owner) VALUES (%s, %d, %s)", $name, $until, $token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, name from $wpdb->prefix; values prepared.
			$wpdb->suppress_errors( $quiet );
			return $r;
		};
		$inserted = $insert();
		// The query failed outright: the table is missing, as after an upgrade
		// whose CREATE was refused (#120). Install again, at most every few
		// minutes, and keep the radar running on a transient meanwhile.
		if ( false === $inserted && BotStormRadar_Bans::repair( $now ) ) {
			$inserted = $insert();
		}
		if ( false === $inserted ) {
			return self::fallback_claim( $key, $ttl, $token );
		}
		$got = $inserted > 0;
		if ( ! $got ) {
			$got = (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}botstormradar_locks SET expires_at = %d, owner = %s WHERE name = %s AND expires_at <= %d", $until, $token, $name, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, name from $wpdb->prefix; values prepared.
		}
		if ( ! $got ) {
			return false;
		}
		self::$claims[ $key ] = $token;
		// The table has just come back and another process still holds this
		// lock from the time it was missing: its claim stands until it lets
		// go or its lifetime ends.
		if ( self::fallback_held( $key, $now ) ) {
			self::db_release( $key );
			return false;
		}
		return true;
	}

	/**
	 * The lock while its table cannot be created: a transient, read then
	 * written, so two processes starting together can both get it, as before
	 * 0.7.1. Better a rare double tick than no tick at all. Once the table is
	 * back, the two kinds of claim respect each other: this one gives way to
	 * a live row, and db_claim() gives way to a live transient.
	 *
	 * @param string $key
	 * @param int    $ttl
	 * @param string $token
	 * @return bool
	 */
	private static function fallback_claim( $key, $ttl, $token ) {
		global $wpdb;
		$now = time();
		if ( self::fallback_held( $key, $now ) ) {
			return false;
		}
		$name = self::fallback_name( $key );
		if ( ! set_transient( $name, $token, max( 1, (int) $ttl ) ) || ! self::fallback_held( $key, $now ) ) {
			return false;
		}
		// Written first, checked after: a process that got the row meanwhile
		// checks for this transient after its insert, so one of the two sees
		// the other.
		$quiet = $wpdb->suppress_errors();
		$row   = $wpdb->get_var( $wpdb->prepare( "SELECT owner FROM {$wpdb->prefix}botstormradar_locks WHERE name = %s AND expires_at > %d", self::lock_name( $key ), $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, name from $wpdb->prefix; values prepared.
		$wpdb->suppress_errors( $quiet );
		if ( null !== $row ) {
			delete_transient( $name );
			return false;
		}
		self::$claims[ $key ] = 'fb:' . $token;
		return true;
	}

	/**
	 * @param string $key
	 * @return string Name of the transient that stands in for a lock row.
	 */
	private static function fallback_name( $key ) {
		return 'botstormradar_lockfb_' . md5( $key );
	}

	/**
	 * Whether a process holds the stand-in lock. Read from the database, not
	 * through get_transient(): a long request's option cache can be minutes
	 * old, and another process may have claimed or released since.
	 *
	 * @param string $key
	 * @param int    $now
	 * @return bool
	 */
	private static function fallback_held( $key, $now ) {
		global $wpdb;
		$until = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_timeout_' . self::fallback_name( $key ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a fresh read is the point, see above.
		return null !== $until && (int) $until > $now;
	}

	/**
	 * Release a lock row, only while it still carries this process's token: a lock that expired and was taken by another process stays theirs.
	 *
	 * @param string $key Counter key.
	 */
	private static function db_release( $key ) {
		global $wpdb;
		if ( 0 === strpos( self::$claims[ $key ], 'fb:' ) ) {
			$name = self::fallback_name( $key );
			$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_' . $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a fresh read, see fallback_held().
			if ( substr( self::$claims[ $key ], 3 ) === $held ) {
				delete_transient( $name );
			}
			unset( self::$claims[ $key ] );
			return;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}botstormradar_locks WHERE name = %s AND owner = %s", self::lock_name( $key ), self::$claims[ $key ] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, name from $wpdb->prefix.
		unset( self::$claims[ $key ] );
	}

	/**
	 * Return the name of the lock row for a key, at most 64 characters.
	 *
	 * @param string $key Counter key.
	 * @return string Name of a lock row, at most 64 characters.
	 */
	private static function lock_name( $key ) {
		return substr( substr( self::t_name( $key ), strlen( 'botstormradar_' ) ), 0, 64 );
	}

	/**
	 * Remove the lock rows 0.7.1 and 0.7.2 kept in the options table (#115).
	 * Run from the upgrade; the keys are the two locks those versions took.
	 */
	public static function drop_option_locks() {
		foreach ( array( 'g:tick_lock', 'g:cache_check_lock' ) as $key ) {
			delete_option( 'botstormradar_lock_' . self::lock_name( $key ) );
		}
	}

	/**
	 * Delete a counter or a stored value.
	 *
	 * @param string $key Counter key.
	 */
	public static function delete( $key ) {
		switch ( self::backend() ) {
			case 'object_cache':
				wp_cache_delete( $key, self::GROUP );
				return;
			case 'apcu':
				apcu_delete( self::$apcu_prefix . $key );
				return;
			case 'memory':
				unset( self::$mem[ $key ], self::$mem_exp[ $key ] );
				return;
			default:
				if ( isset( self::$claims[ $key ] ) ) {
					self::db_release( $key );
					return;
				}
				delete_transient( self::t_name( $key ) );
				$g = self::t_group_of( $key );
				if ( isset( self::$t_groups[ $g ][ $key ] ) ) {
					unset( self::$t_groups[ $g ][ $key ] );
					self::$t_dirty[ $g ] = true;
				}
		}
	}

	/**
	 * Append to a bounded registry (list of distinct entries) stored under a key. Read-modify-write, so entries can be lost under contention; used only for display and for the UA distribution, never for counts.
	 *
	 * @param string $key         Counter key.
	 * @param string $entry_key   Key of the entry in the registry.
	 * @param mixed  $entry_value Value of the entry.
	 * @param int    $cap         Most entries the registry may hold.
	 * @param int    $ttl         Time to live in seconds.
	 * @return bool True when added.
	 */
	public static function registry_add( $key, $entry_key, $entry_value, $cap, $ttl = self::TTL_MINUTE ) {
		$reg = self::get_value( $key, array() );
		$reg = is_array( $reg ) ? $reg : array();
		if ( isset( $reg[ $entry_key ] ) ) {
			return false;
		}
		if ( count( $reg ) >= $cap ) {
			return false;
		}
		$reg[ $entry_key ] = $entry_value;
		self::set_value( $key, $reg, $ttl );
		return true;
	}

	/**
	 * Tell whether a minute's bucket filled up, so that some addresses, networks, user agents or sessions of that minute were not counted. Only the transient backend has a cap; the others always answer false.
	 *
	 * @param int $minute Minute number (Unix time divided by 60).
	 * @return bool
	 */
	public static function minute_full( $minute ) {
		if ( 'transient' !== self::backend() ) {
			return false;
		}
		$data = self::t_load( 'm:' . (int) $minute );
		return ! empty( $data['_full'] );
	}

	/**
	 * Write buffered transient data now (tests, and the inline tick before it
	 * reads the previous minute).
	 */
	public static function flush() {
		if ( 'transient' !== self::$backend ) {
			return;
		}
		foreach ( self::$t_dirty as $g => $dirty ) {
			if ( ! $dirty ) {
				continue;
			}
			$data = self::$t_groups[ $g ] ?? array();
			$ttl  = isset( $data['_ttl'] ) ? (int) $data['_ttl'] : self::TTL_MINUTE;
			set_transient( self::t_name( $g ), $data, $ttl );
			self::$t_dirty[ $g ] = false;
		}
	}

	// ── Memory backend ──────────────────────────────────────────────

	/**
	 * Tell whether an in-memory entry exists and has not expired, dropping it when it has.
	 *
	 * @param string $key Counter key.
	 * @return bool Whether the key exists and has not expired.
	 */
	private static function m_live( $key ) {
		if ( ! array_key_exists( $key, self::$mem ) ) {
			return false;
		}
		if ( self::$mem_exp[ $key ] < time() ) {
			unset( self::$mem[ $key ], self::$mem_exp[ $key ] );
			return false;
		}
		return true;
	}

	/**
	 * Drop every memory key starting with a prefix (a finished minute).
	 *
	 * @param string $prefix Key prefix.
	 * @return int Keys removed.
	 */
	public static function memory_purge( $prefix ) {
		$n   = 0;
		$len = strlen( $prefix );
		foreach ( array_keys( self::$mem ) as $k ) {
			if ( 0 === strncmp( $k, $prefix, $len ) ) {
				unset( self::$mem[ $k ], self::$mem_exp[ $k ] );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Live memory keys starting with a prefix, with their expiry, so a caller can persist them between runs (good-bot verdicts).
	 *
	 * @param string $prefix Key prefix.
	 * @return array key => [ value, expiry ]
	 */
	public static function memory_export( $prefix ) {
		$out = array();
		$len = strlen( $prefix );
		foreach ( array_keys( self::$mem ) as $k ) {
			if ( 0 === strncmp( $k, $prefix, $len ) && self::m_live( $k ) ) {
				$out[ $k ] = array( self::$mem[ $k ], self::$mem_exp[ $k ] );
			}
		}
		return $out;
	}

	/**
	 * Load what memory_export() returned; expired entries are skipped.
	 *
	 * @param array $entries key => [ value, expiry ].
	 */
	public static function memory_import( array $entries ) {
		$now = time();
		foreach ( $entries as $k => $e ) {
			if ( is_array( $e ) && 2 === count( $e ) && (int) $e[1] >= $now ) {
				self::$mem[ (string) $k ]     = $e[0];
				self::$mem_exp[ (string) $k ] = (int) $e[1];
			}
		}
	}

	/**
	 * Empty the memory backend.
	 */
	public static function memory_reset() {
		self::$mem     = array();
		self::$mem_exp = array();
	}

	// ── Transient backend internals ─────────────────────────────────

	/**
	 * Return the transient group a key is stored in.
	 *
	 * @param string $key Counter key.
	 * @return string "m:12345" style group, or "g:<key>" for globals.
	 */
	private static function t_group_of( $key ) {
		$parts = explode( ':', $key, 3 );
		if ( count( $parts ) >= 3 && in_array( $parts[0], array( 'm', 't' ), true ) ) {
			return $parts[0] . ':' . $parts[1];
		}
		return 'g:' . $key;
	}

	/**
	 * Return the transient name of a group.
	 *
	 * @param string $group Group name.
	 * @return string Transient name (<= 172 chars for the option table).
	 */
	private static function t_name( $group ) {
		return 'botstormradar_' . ( strlen( $group ) > 40 ? md5( $group ) : preg_replace( '/[^a-z0-9_:.\-]/i', '_', $group ) );
	}

	/**
	 * Load a transient group once per request and register the shutdown flush.
	 *
	 * @param string $group Group name.
	 * @return array
	 */
	private static function t_load( $group ) {
		if ( ! isset( self::$t_groups[ $group ] ) ) {
			$data                     = get_transient( self::t_name( $group ) );
			self::$t_groups[ $group ] = is_array( $data ) ? $data : array();
			self::$t_dirty[ $group ]  = false;
			if ( ! self::$t_flush_registered ) {
				self::$t_flush_registered = true;
				register_shutdown_function( array( __CLASS__, 'flush' ) );
			}
		}
		return self::$t_groups[ $group ];
	}

	/**
	 * Add to a counter in the transient backend.
	 *
	 * @param string $key Counter key.
	 * @param int    $ttl Time to live in seconds.
	 * @param int    $by  Amount to add.
	 * @return int
	 */
	private static function t_incr( $key, $ttl, $by = 1 ) {
		$g = self::t_group_of( $key );
		self::t_load( $g );
		if ( 0 === strpos( $g, 'g:' ) ) {
			$cur                          = isset( self::$t_groups[ $g ]['_v'] ) ? (int) self::$t_groups[ $g ]['_v'] : 0;
			self::$t_groups[ $g ]['_v']   = $cur + $by;
			self::$t_groups[ $g ]['_ttl'] = $ttl;
			self::$t_dirty[ $g ]          = true;
			return $cur + $by;
		}
		if ( isset( self::$t_groups[ $g ][ $key ] ) ) {
			self::$t_groups[ $g ][ $key ] = (int) self::$t_groups[ $g ][ $key ] + $by;
			self::$t_dirty[ $g ]          = true;
			return (int) self::$t_groups[ $g ][ $key ];
		}
		if ( self::t_is_entity( $key ) && count( self::$t_groups[ $g ] ) >= self::TRANSIENT_CAP ) {
			// Bucket full: the key is not stored and not counted. Answering
			// with a first hit here would count every later request of this
			// address as a new address.
			if ( empty( self::$t_groups[ $g ]['_full'] ) ) {
				self::$t_groups[ $g ]['_full'] = 1;
				self::$t_dirty[ $g ]           = true;
			}
			return 0;
		}
		self::$t_groups[ $g ][ $key ] = $by;
		self::$t_groups[ $g ]['_ttl'] = $ttl;
		self::$t_dirty[ $g ]          = true;
		return $by;
	}

	/**
	 * Tell whether a minute key is one per address, network, user agent or session.
	 *
	 * @param string $key Counter key.
	 * @return bool
	 */
	private static function t_is_entity( $key ) {
		$parts = explode( ':', $key, 3 );
		if ( count( $parts ) < 3 ) {
			return false;
		}
		foreach ( self::ENTITY_PREFIXES as $prefix ) {
			if ( 0 === strpos( $parts[2], $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Read a value from the transient backend's group for the key.
	 *
	 * @param string $key      Counter key.
	 * @param mixed  $fallback Value to return when the key is absent.
	 * @return mixed The stored value, or the fallback.
	 */
	private static function t_get( $key, $fallback ) {
		$g    = self::t_group_of( $key );
		$data = self::t_load( $g );
		if ( 0 === strpos( $g, 'g:' ) ) {
			return array_key_exists( '_v', $data ) ? $data['_v'] : $fallback;
		}
		return array_key_exists( $key, $data ) ? $data[ $key ] : $fallback;
	}

	/**
	 * Store a value in the transient backend.
	 *
	 * @param string $key   Counter key.
	 * @param mixed  $value Value to store.
	 * @param int    $ttl   Time to live in seconds.
	 */
	private static function t_set( $key, $value, $ttl ) {
		$g = self::t_group_of( $key );
		self::t_load( $g );
		if ( 0 === strpos( $g, 'g:' ) ) {
			self::$t_groups[ $g ]['_v'] = $value;
		} else {
			self::$t_groups[ $g ][ $key ] = $value;
		}
		self::$t_groups[ $g ]['_ttl'] = $ttl;
		self::$t_dirty[ $g ]          = true;
	}
}
