<?php
/**
 * One-time migrations of stored names.
 *
 * 0.3.0 renamed the prefix from `bsr` to `botstormradar`. Everything the
 * plugin had stored under the old prefix (options, the two ban tables, the
 * cron hooks, transients) is moved here, once, before anything else reads
 * it, and a marker option records that it happened. A new install has
 * nothing to move and only writes the marker.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One-time moves of names stored by older versions to the current prefix.
 */
class BotStormRadar_Migration {

	const MARKER     = 'botstormradar_prefix_migrated';
	const LOCK       = 'botstormradar_prefix_lock';
	const OLD_PREFIX = 'bsr_';
	const NEW_PREFIX = 'botstormradar_';

	/**
	 * Tables of 0.2.x and their new names, without the WordPress prefix.
	 */
	const TABLES = array(
		'bsr_bans'        => 'botstormradar_bans',
		'bsr_ban_exports' => 'botstormradar_ban_exports',
	);

	/**
	 * Cron hooks of 0.2.x. The new ones are scheduled again by the upgrade.
	 */
	const CRON_HOOKS = array( 'bsr_tick', 'bsr_refresh_cloudflare_ips' );

	/**
	 * Whether the last prefix() call moved anything (tests).
	 *
	 * @var bool
	 */
	public static $moved = false;

	/**
	 * Whether this site ran 0.1.x or 0.2.x: its settings are still under
	 * the old name and hold this plugin's own keys. Another plugin's option
	 * of the same name would not carry both.
	 *
	 * @return bool
	 */
	public static function is_old_install() {
		$o = get_option( self::OLD_PREFIX . 'options' );
		return is_array( $o ) && isset( $o['min_distinct_ips'], $o['storm_threshold'] );
	}

	/**
	 * Move everything from the old prefix to the new one. Runs on every
	 * load until the marker exists, so an interrupted run completes on the
	 * next; every step leaves nothing to redo once done.
	 *
	 * @return bool True once the stored names are in place (already, or
	 *              moved now); false while another run is moving them, in
	 *              which case the caller must not touch them this request.
	 */
	public static function prefix() {
		self::$moved = false;
		if ( get_option( self::MARKER ) ) {
			return true;
		}
		global $wpdb;
		// One run at a time: a web request and a WP-CLI run (a log source's
		// timer) can load the new code in the same second. add_option() is
		// one INSERT, so only one of them gets the lock; a lock older than
		// five minutes is from a run that died and is taken over.
		$lock = get_option( self::LOCK );
		if ( $lock && (int) $lock > time() - 5 * MINUTE_IN_SECONDS ) {
			return false;
		}
		if ( $lock ) {
			delete_option( self::LOCK );
		}
		// Only a site that ran 0.1.x or 0.2.x has anything to move, or one
		// whose move died halfway (its stale lock was found above). Anywhere
		// else the old prefix may belong to another plugin: touch nothing.
		if ( ! $lock && ! self::is_old_install() ) {
			update_option( self::MARKER, BOTSTORMRADAR_VERSION, true );
			return true;
		}
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			return false;
		}
		$moved = false;

		// Names of 0.1.0 and 0.1.1, replaced by the shared client-IP class in
		// 0.1.2: dropped, not renamed.
		wp_clear_scheduled_hook( 'bsr_refresh_ip_lists' );
		delete_option( 'bsr_cloudflare_ranges' );
		delete_option( 'bsr_proxy_detect' );

		// Tables first: while the old ones still carry the data, the schema
		// install would create empty tables under the new names.
		foreach ( self::TABLES as $old => $new ) {
			$old_table = $wpdb->prefix . $old;
			$new_table = $wpdb->prefix . $new;
			$has_old   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_table ) ) === $old_table; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$has_new   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new_table ) ) === $new_table; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $has_old && ! $has_new ) {
				$wpdb->query( "RENAME TABLE `{$old_table}` TO `{$new_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names from $wpdb->prefix and constants.
				$moved = true;
			}
		}

		// Options, whatever their name after the prefix (per-source names and
		// the hourly minute chunks included), autoload flag kept. An option
		// already written under the new name by this request loses to the
		// stored one: the old name holds the data.
		$names      = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::OLD_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$suppressed = $wpdb->suppress_errors();
		foreach ( $names as $old ) {
			$new = self::NEW_PREFIX . substr( $old, strlen( self::OLD_PREFIX ) );
			// One statement, so a row renamed meanwhile is simply not found;
			// only a real duplicate (the new name written by this request
			// before the move) is removed and the rename done again.
			$sql = $wpdb->prepare( "UPDATE {$wpdb->options} SET option_name = %s WHERE option_name = %s", $new, $old );
			if ( false === $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared above.
				$wpdb->delete( $wpdb->options, array( 'option_name' => $new ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared above.
			}
			wp_cache_delete( $old, 'options' );
			wp_cache_delete( $new, 'options' );
			$moved = true;
		}
		$wpdb->suppress_errors( $suppressed );
		// The minute-chunk indexes hold option names as values; those move too.
		self::repair_chunk_indexes();
		if ( $moved ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}

		// Transients are caches (the update check, a dismissed notice, a
		// gate error): dropped, the plugin builds them again.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", '_transient_' . $wpdb->esc_like( self::OLD_PREFIX ) . '%', '_transient_timeout_' . $wpdb->esc_like( self::OLD_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		foreach ( self::CRON_HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		if ( $moved ) {
			BotStormRadar_Tick::schedule();
			BotStormRadar_Client_IP::ensure_cron();
		}

		update_option( self::MARKER, BOTSTORMRADAR_VERSION, true );
		delete_option( self::LOCK );
		self::$moved = $moved;
		return true;
	}

	/**
	 * Rewrite the minute-chunk indexes (`botstormradar_min_chunks` and the
	 * per-source `botstormradar_<source>_min_chunks`) so that every entry
	 * names a chunk under the new prefix. Their values are option names; 0.3.0
	 * renamed the chunks but left `bsr_min_...` inside the index, and since the
	 * new names sort before the old ones, the pruning in add_minute() then took
	 * the newest chunk for the oldest and deleted it on every tick. The index
	 * is rebuilt from the chunks that exist, so a repaired site also adopts the
	 * chunks the broken index had lost track of. Safe to run any number of
	 * times. Returns the number of indexes rewritten.
	 *
	 * @return int
	 */
	public static function repair_chunk_indexes() {
		global $wpdb;
		$fixed = 0;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::NEW_PREFIX ) . '%' . $wpdb->esc_like( 'min_chunks' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $names as $index_name ) {
			$index = get_option( $index_name, array() );
			$index = is_array( $index ) ? array_map( 'strval', $index ) : array();
			$old   = array_filter(
				$index,
				function ( $n ) {
					return 0 === strpos( $n, self::OLD_PREFIX );
				}
			);
			if ( empty( $old ) ) {
				continue;
			}
			$chunk_prefix = substr( $index_name, 0, -strlen( 'chunks' ) );
			$chunks       = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name <> %s", $wpdb->esc_like( $chunk_prefix ) . '%', $index_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$chunks       = array_values(
				array_filter(
					$chunks,
					function ( $n ) use ( $chunk_prefix ) {
						return (bool) preg_match( '/^\d{10}$/', substr( $n, strlen( $chunk_prefix ) ) );
					}
				)
			);
			sort( $chunks );
			// Beyond the retention window, as add_minute() would have pruned them.
			foreach ( array_slice( $chunks, 0, max( 0, count( $chunks ) - BotStormRadar_Storage::CHUNK_HOURS ) ) as $expired ) {
				delete_option( $expired );
			}
			$chunks = array_slice( $chunks, -BotStormRadar_Storage::CHUNK_HOURS );
			update_option( $index_name, $chunks, false );
			++$fixed;
		}
		return $fixed;
	}
}
