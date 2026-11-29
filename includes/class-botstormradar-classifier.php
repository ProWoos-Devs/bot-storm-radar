<?php
/**
 * Request classifier (design v1, 5.1). One class per request, resolved once,
 * cheap string matching on the path and a handful of query keys. Modules add
 * or override classes through the `botstormradar_request_class` filter.
 *
 * Classes: probe (detail: the BotStormRadar_Probe class), html, search, rest (detail:
 * users, wc-store, other), xmlrpc,
 * login, register, comment, admin-ajax (detail: action), wc-ajax (detail:
 * action), checkout, cart, asset, 404, beacon, cron, other.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Names the kind of each request (page, asset, REST, login and so on), once per request.
 */
class BotStormRadar_Classifier {

	const ASSET_EXTENSIONS = array( 'css', 'js', 'mjs', 'map', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'mp4', 'webm', 'mp3', 'pdf', 'txt', 'xml' );

	/**
	 * The class and detail resolved for this request.
	 *
	 * @var array|null {class, detail}
	 */
	private static $result = null;

	/**
	 * Fixed set of classes the metrics enumerate. Modules may report others;
	 * they are counted under their own name but only these are multi-fetched
	 * by the tick.
	 *
	 * @return array
	 */
	public static function known_classes() {
		return apply_filters( 'botstormradar_known_classes', array( 'html', 'search', 'rest', 'xmlrpc', 'login', 'register', 'comment', 'admin-ajax', 'wc-ajax', 'checkout', 'cart', 'asset', '404', 'special', 'revision', 'probe', 'other' ) );
	}

	/**
	 * Return the class of the current request.
	 *
	 * @return string
	 */
	public static function get_class() {
		return self::get()['class'];
	}

	/**
	 * Return the detail of the current request's class.
	 *
	 * @return string
	 */
	public static function get_detail() {
		return self::get()['detail'];
	}

	/**
	 * Return the class and detail of the current request, working them out on the first call.
	 *
	 * @return array {class: string, detail: string}
	 */
	public static function get() {
		if ( null === self::$result ) {
			self::$result = self::classify( BotStormRadar_Helpers::request_path(), self::query_vars(), self::server_vars() );
		}
		return self::$result;
	}

	/**
	 * The query variables, sanitized as text. Only read to name the request
	 * class (never stored, never acted on), so no nonce applies.
	 *
	 * @return array
	 */
	public static function query_vars() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- classification only, see above.
		return map_deep( wp_unslash( $_GET ), 'sanitize_text_field' );
	}

	/**
	 * The server variables the classifier and its filter read, sanitized.
	 *
	 * @return array
	 */
	public static function server_vars() {
		$out = array();
		foreach ( array( 'REQUEST_METHOD', 'SCRIPT_FILENAME' ) as $k ) {
			if ( isset( $_SERVER[ $k ] ) && is_string( $_SERVER[ $k ] ) ) {
				$out[ $k ] = substr( sanitize_text_field( wp_unslash( $_SERVER[ $k ] ) ), 0, 2048 );
			}
		}
		$out['REQUEST_URI'] = BotStormRadar_Helpers::request_uri();
		return $out;
	}

	/**
	 * Override the resolved class (beacon, late 404 detection).
	 *
	 * @param string $request_class Class to record for this request, such as "beacon" or "404".
	 * @param string $detail        Optional detail for the class, such as "feed".
	 * @return void
	 */
	public static function set( $request_class, $detail = '' ) {
		self::$result = array(
			'class'  => (string) $request_class,
			'detail' => (string) $detail,
		);
	}

	/**
	 * Forget the per-request result (tests).
	 */
	public static function reset() {
		self::$result = null;
	}

	/**
	 * Paths of the WordPress endpoints the classifier names, from WordPress
	 * itself (so a moved admin or login page is recognized), relative to the
	 * site's base path, so a site in a subdirectory and a log line written
	 * without that base both match.
	 *
	 * @return array name => lower-case path starting with '/'
	 */
	public static function endpoint_paths() {
		static $paths = null;
		if ( null === $paths ) {
			$base  = rtrim( strtolower( (string) wp_parse_url( site_url( '/' ), PHP_URL_PATH ) ), '/' );
			$urls  = array(
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'login'   => wp_login_url(),
				'xmlrpc'  => site_url( 'xmlrpc.php' ),
				'comment' => site_url( 'wp-comments-post.php' ),
				'cron'    => site_url( 'wp-cron.php' ),
				'admin'   => admin_url( '/' ),
			);
			$paths = array();
			foreach ( $urls as $name => $url ) {
				$path = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_PATH ) );
				if ( '' !== $base && 0 === strpos( $path, $base . '/' ) ) {
					$path = substr( $path, strlen( $base ) );
				}
				$paths[ $name ] = '/' . ltrim( $path, '/' );
				if ( 'admin' === $name ) {
					$paths[ $name ] = rtrim( $paths[ $name ], '/' ) . '/';
				}
			}
		}
		return $paths;
	}

	/**
	 * Whether a lower-case request path ends with one of the endpoint paths (the site's base path or a language prefix may come before it).
	 *
	 * @param string $lower Lower-case request path.
	 * @param string $name  Endpoint name, a key of endpoint_paths().
	 * @return bool
	 */
	private static function is_endpoint( $lower, $name ) {
		$want = self::endpoint_paths()[ $name ];
		if ( '/' === $want ) {
			return false;
		}
		return $lower === $want || substr( $lower, -strlen( $want ) ) === $want;
	}

	/**
	 * Pure classification so tests can feed synthetic requests.
	 *
	 * @param string $path   Request path without the query string.
	 * @param array  $query  Query variables.
	 * @param array  $server Server variables.
	 * @return array {class, detail}
	 */
	public static function classify( $path, array $query, array $server ) {
		$path   = '/' . ltrim( (string) $path, '/' );
		$lower  = strtolower( $path );
		$class  = 'html';
		$detail = '';

		$ext  = strtolower( (string) pathinfo( $lower, PATHINFO_EXTENSION ) );
		$rest = '/' . trim( strtolower( rest_get_url_prefix() ), '/' );

		// A probe that reached WordPress (gate off, or not loaded early enough).
		$probe = BotStormRadar_Probe::classify( $path, BotStormRadar_Projection::probe_config(), (string) ( $server['SCRIPT_FILENAME'] ?? '' ) );
		if ( '' !== $probe ) {
			$class  = 'probe';
			$detail = $probe;
		} elseif ( isset( $query['rest_route'] ) || false !== strpos( $lower, $rest . '/' ) || substr( $lower, -strlen( $rest ) ) === $rest ) {
			$route  = isset( $query['rest_route'] ) ? strtolower( (string) $query['rest_route'] ) : substr( $lower, (int) strpos( $lower, $rest ) + strlen( $rest ) );
			$class  = 'rest';
			$detail = 'other';
			if ( false !== strpos( $route, '/wp/v2/users' ) ) {
				$detail = 'users';
			} elseif ( false !== strpos( $route, '/wc/store' ) ) {
				$detail = 'wc-store';
			}
		} elseif ( self::is_endpoint( $lower, 'xmlrpc' ) ) {
			$class = 'xmlrpc';
		} elseif ( self::is_endpoint( $lower, 'login' ) ) {
			$class = ( isset( $query['action'] ) && 'register' === $query['action'] ) ? 'register' : 'login';
		} elseif ( self::is_endpoint( $lower, 'comment' ) ) {
			$class = 'comment';
		} elseif ( self::is_endpoint( $lower, 'ajax' ) ) {
			$class  = 'admin-ajax';
			$detail = isset( $query['action'] ) ? substr( sanitize_key( (string) $query['action'] ), 0, 40 ) : '';
			// Classification only: the action name of an admin-ajax POST is counted, never acted on, so no nonce applies.
			if ( '' === $detail && isset( $server['REQUEST_METHOD'] ) && 'POST' === $server['REQUEST_METHOD'] && isset( $_POST['action'] ) && is_string( $_POST['action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$detail = substr( sanitize_key( wp_unslash( $_POST['action'] ) ), 0, 40 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
		} elseif ( self::is_endpoint( $lower, 'cron' ) ) {
			$class = 'cron';
		} elseif ( '' !== $ext && in_array( $ext, self::ASSET_EXTENSIONS, true ) ) {
			$class  = 'asset';
			$detail = $ext;
		} elseif ( isset( $query['s'] ) || false !== strpos( $lower, '/search/' ) || '/search' === substr( $lower, -7 ) ) {
			$class = 'search';
		} elseif ( '/' !== self::endpoint_paths()['admin'] && false !== strpos( $lower, self::endpoint_paths()['admin'] ) ) {
			$class = 'other';
		}

		/**
		 * Let modules (WooCommerce, others) add or override request classes.
		 *
		 * @param array  $result {class: string, detail: string}
		 * @param string $path
		 * @param array  $query
		 * @param array  $server
		 */
		$result = apply_filters(
			'botstormradar_request_class',
			array(
				'class'  => $class,
				'detail' => $detail,
			),
			$path,
			$query,
			$server
		);
		if ( ! is_array( $result ) || empty( $result['class'] ) ) {
			$result = array(
				'class'  => $class,
				'detail' => $detail,
			);
		}
		$result['class']  = substr( sanitize_key( (string) $result['class'] ), 0, 20 );
		$result['detail'] = substr( (string) ( $result['detail'] ?? '' ), 0, 40 );
		return $result;
	}
}
