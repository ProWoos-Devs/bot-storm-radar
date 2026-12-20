<?php
/**
 * Static helpers: options, IP arithmetic, list parsing.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared helpers: settings, wrappers for the IP functions, and small request and number helpers.
 */
class BotStormRadar_Helpers {

	/**
	 * Options merged with defaults, read once per request.
	 *
	 * @var array|null
	 */
	private static $options = null;

	/**
	 * Return the plugin's settings merged with their defaults.
	 *
	 * @return array
	 */
	public static function get_options() {
		if ( null === self::$options ) {
			$stored        = get_option( Bot_Storm_Radar::OPTION_KEY, array() );
			self::$options = wp_parse_args( is_array( $stored ) ? $stored : array(), Bot_Storm_Radar::get_default_options() );
			// Older installs could save up to 24 hours. Use the effective window in the gate and settings form alike.
			self::$options['trip_probe_window_minutes'] = (int) self::clamp( (int) ( self::$options['trip_probe_window_minutes'] ?? 10 ), 1, BotStormRadar_Trips::MAX_PROBE_WINDOW_MINUTES );
		}
		return self::$options;
	}

	/**
	 * Drop the per-request options cache (tests and the settings save path).
	 */
	public static function flush_options() {
		self::$options = null;
	}

	/**
	 * Read one of the plugin's settings.
	 *
	 * @param string $name     Setting key.
	 * @param mixed  $fallback Value to return when the setting is not stored.
	 * @return mixed The stored value, or the fallback.
	 */
	public static function opt( $name, $fallback = null ) {
		$o = self::get_options();
		return array_key_exists( $name, $o ) ? $o[ $name ] : $fallback;
	}

	// ── IP arithmetic ───────────────────────────────────────────────

	/**
	 * Tell whether a value is a valid IP address.
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public static function is_valid_ip( $ip ) {
		return BotStormRadar_IP_Resolver::is_valid_ip( $ip );
	}

	/**
	 * A routable internet address (see BotStormRadar_IP_Resolver::is_public_ip()). Same rule as WCAF_Helpers::is_public_ip().
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public static function is_public_ip( $ip ) {
		return BotStormRadar_IP_Resolver::is_public_ip( $ip );
	}

	/**
	 * An address that cannot belong to an internet client (the complement of is_public_ip, invalid input included).
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public static function is_private_ip( $ip ) {
		return ! self::is_public_ip( $ip );
	}

	/**
	 * CIDR match for IPv4 and IPv6 (see BotStormRadar_IP_Resolver::ip_in_cidr()).
	 *
	 * @param string $ip   IP address.
	 * @param string $cidr "a.b.c.d/nn", "x::/nn", or a bare address.
	 * @return bool
	 */
	public static function ip_in_cidr( $ip, $cidr ) {
		return BotStormRadar_IP_Resolver::ip_in_cidr( $ip, $cidr );
	}

	/**
	 * Tell whether an address falls inside any entry of a list.
	 *
	 * @param string       $ip      IP address to test.
	 * @param string|array $entries Newline-separated text or an array of entries (single addresses or CIDR ranges).
	 * @return bool True when the address matches an entry.
	 */
	public static function ip_in_list( $ip, $entries ) {
		return BotStormRadar_IP_Resolver::ip_in_list( $ip, $entries );
	}

	/**
	 * Split a textarea or file into trimmed, non-empty, non-comment entries.
	 *
	 * @param string|array $input Newline- or comma-separated text, or an array of entries.
	 * @return array The entries, trimmed, without blank lines and comments.
	 */
	public static function parse_list( $input ) {
		return BotStormRadar_IP_Resolver::parse_list( $input );
	}

	/**
	 * Network key for swarm counting: IPv4 /24, IPv6 /48.
	 *
	 * @param string $ip IP address.
	 * @return string "" when the address is invalid.
	 */
	public static function network_key( $ip ) {
		if ( ! self::is_valid_ip( $ip ) ) {
			return '';
		}
		if ( false !== strpos( $ip, ':' ) ) {
			$bin = inet_pton( $ip );
			if ( false === $bin ) {
				return '';
			}
			return 'n48:' . bin2hex( substr( $bin, 0, 6 ) );
		}
		$parts = explode( '.', $ip );
		return 'n24:' . $parts[0] . '.' . $parts[1] . '.' . $parts[2];
	}

	/**
	 * Short stable hash, used as a counter key for user agents and session ids. A session id is never stored in the clear; a sample of the user agent is kept for the Radar.
	 *
	 * @param string $s String to hash.
	 * @return string 16 hex chars.
	 */
	public static function short_hash( $s ) {
		return substr( hash( 'sha256', (string) $s ), 0, 16 );
	}

	/**
	 * Keep the valid addresses of a comma-separated list of emails.
	 *
	 * @param string $emails Comma-separated.
	 * @return array
	 */
	public static function sanitize_email_list( $emails ) {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) $emails ) ), 'is_email' ) );
	}

	/**
	 * Read a bundled list file from assets/data.
	 *
	 * @param string $file File name in assets/data.
	 * @return array
	 */
	public static function bundled_list( $file ) {
		$path = BOTSTORMRADAR_PLUGIN_DIR . 'assets/data/' . $file;
		if ( ! is_readable( $path ) ) {
			return array();
		}
		$lines = file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		return false === $lines ? array() : self::parse_list( $lines );
	}

	/**
	 * Minute bucket id for a timestamp.
	 *
	 * @param int|null $ts Unix timestamp; the current time when omitted.
	 * @return int
	 */
	public static function minute( $ts = null ) {
		return intdiv( null === $ts ? time() : (int) $ts, 60 );
	}

	/**
	 * Limit a number to a range.
	 *
	 * @param float $v  Number to limit.
	 * @param float $lo Lowest allowed value.
	 * @param float $hi Highest allowed value.
	 * @return float
	 */
	public static function clamp( $v, $lo, $hi ) {
		return max( $lo, min( $hi, (float) $v ) );
	}

	/**
	 * Return the path of the current request, without its query string.
	 *
	 * @return string
	 */
	public static function request_path() {
		$uri = self::request_uri();
		$q   = strpos( $uri, '?' );
		return false === $q ? $uri : substr( $uri, 0, $q );
	}

	/**
	 * The request URI, sanitized as a URL. It keeps its percent-encoding, so
	 * an encoded probe is still recognized. At most 2048 bytes; '/' when
	 * there is none.
	 *
	 * @return string
	 */
	public static function request_uri() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? substr( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), 0, 2048 ) : '';
		return '' === $uri ? '/' : $uri;
	}

	/**
	 * Return the current request's user agent, sanitized and cut to 512 characters.
	 *
	 * @return string
	 */
	public static function user_agent() {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 512 ) : '';
	}
}
