<?php
/**
 * Good-bot verification (design v1, 5.4). Googlebot, Bingbot, Applebot and
 * Yandex are verified by reverse DNS plus forward confirmation; DuckDuckBot
 * publishes no reverse-DNS convention, only an address list, so it is
 * verified against that list (bundled, refreshed daily). Verdicts are cached
 * per IP for a day. A claim is never trusted on the user agent alone.
 *
 * DNS never runs on the request path: an unknown address claiming a
 * reverse-DNS bot is queued and verified by the minute tick, with a budget,
 * and counts as "pending" until then. The DNS check runs only when the owner
 * switched it on (`bot_dns`, off by default); off, such a claim stays
 * "unchecked" and its address is never banned, so a real crawler is never
 * refused.
 *
 * The host name endings come from each search engine's own documentation
 * on verifying its crawler (checked 2026-09-02).
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verifies search-bot claims by published address list, or by reverse and forward DNS.
 */
class BotStormRadar_Good_Bots {

	const VERDICT_TTL     = 86400;
	const PENDING_KEY     = 'g:bot_pending';
	const PENDING_CAP     = 200;
	const RECENT_KEY      = 'g:bot_recent';
	const RECENT_CAP      = 50;
	const DDG_OPTION      = 'botstormradar_duckduckbot_ranges';
	const DDG_URL         = 'https://duckduckgo.com/duckduckbot.json';
	const DDG_FILE        = 'duckduckbot-ips.txt';
	const VERIFY_PER_TICK = 20;
	const VERIFY_BUDGET_S = 8;

	/**
	 * Replacement for the reverse DNS lookup, used by tests.
	 *
	 * @var callable|null Test hook: fn( string $ip ) => string|false host name.
	 */
	public static $reverse_resolver = null;

	/**
	 * Replacement for the forward DNS check, used by tests.
	 *
	 * @var callable|null Test hook: fn( string $host, string $ip ) => bool forward match.
	 */
	public static $forward_resolver = null;

	/**
	 * Register the daily refresh of the address lists.
	 */
	public static function init() {
		// The DuckDuckBot list refreshes on the same daily hook as the Cloudflare ranges.
		add_action( BotStormRadar_Client_IP::CRON_HOOK, array( __CLASS__, 'refresh_ip_lists' ), 20 );
	}

	/**
	 * Whether the owner switched on the DNS check of claimed search bots.
	 *
	 * @return bool
	 */
	public static function dns_enabled() {
		return ! empty( BotStormRadar_Helpers::opt( 'bot_dns', 0 ) );
	}

	/**
	 * Host name endings each family's reverse DNS must have. They are compared
	 * with the answer of the server's own resolver; nothing is fetched from them.
	 *
	 * @return array name => [pattern, rdns host endings | ip list]
	 */
	public static function bots() {
		return array(
			'googlebot'   => array(
				'label'   => 'Googlebot',
				'pattern' => '~Googlebot|Google-InspectionTool|AdsBot-Google|Storebot-Google|GoogleOther~i',
				'rdns'    => array( '.googlebot.com', '.google.com' ),
			),
			'bingbot'     => array(
				'label'   => 'Bingbot',
				'pattern' => '~bingbot|BingPreview|msnbot|adidxbot|MicrosoftPreview~i',
				'rdns'    => array( '.search.msn.com' ),
			),
			'applebot'    => array(
				'label'   => 'Applebot',
				'pattern' => '~Applebot~i',
				'rdns'    => array( '.applebot.apple.com' ),
			),
			'duckduckbot' => array(
				'label'   => 'DuckDuckBot',
				'pattern' => '~DuckDuckBot|DuckDuckGo~i',
				'iplist'  => true,
			),
			'yandex'      => array(
				'label'   => 'Yandex',
				'pattern' => '~Yandex~i',
				'rdns'    => array( '.yandex.ru', '.yandex.net', '.yandex.com' ),
			),
		);
	}

	/**
	 * Which good bot the user agent claims to be, or "".
	 *
	 * @param string $ua User agent.
	 * @return string
	 */
	public static function claimed( $ua ) {
		if ( '' === $ua || ( false === stripos( $ua, 'bot' ) && false === stripos( $ua, 'google' ) && false === stripos( $ua, 'yandex' ) && false === stripos( $ua, 'preview' ) && false === stripos( $ua, 'duckduck' ) ) ) {
			return '';
		}
		foreach ( self::bots() as $name => $bot ) {
			if ( preg_match( $bot['pattern'], $ua ) ) {
				return $name;
			}
		}
		return '';
	}

	/**
	 * Cached verdict for an address claiming a bot: verified | fake | pending | unchecked. Address-list bots are resolved immediately (no DNS); the others are queued for the tick, or "unchecked" while the DNS check is off.
	 *
	 * @param string $ip   IP address.
	 * @param string $name Bot name in lower case, such as googlebot.
	 * @return string
	 */
	public static function verdict( $ip, $name ) {
		$cached = BotStormRadar_Counters::get_value( 'g:bot:' . $ip );
		if ( is_array( $cached ) && isset( $cached['v'] ) ) {
			return $cached['v'];
		}
		$bots = self::bots();
		if ( ! isset( $bots[ $name ] ) ) {
			return 'fake';
		}
		if ( ! empty( $bots[ $name ]['iplist'] ) ) {
			$v = self::verify_by_list( $ip, $name ) ? 'verified' : 'fake';
			self::store_verdict( $ip, $name, $v );
			return $v;
		}
		if ( ! self::dns_enabled() ) {
			return 'unchecked';
		}
		BotStormRadar_Counters::registry_add( self::PENDING_KEY, $ip, $name, self::PENDING_CAP, BotStormRadar_Counters::TTL_GLOBAL );
		return 'pending';
	}

	/**
	 * Verify queued addresses, bounded in count and wall time. Called by the tick.
	 *
	 * @return int Number verified.
	 */
	public static function verify_pending() {
		$pending = BotStormRadar_Counters::get_value( self::PENDING_KEY, array() );
		if ( ! is_array( $pending ) || empty( $pending ) ) {
			return 0;
		}
		if ( ! self::dns_enabled() ) {
			BotStormRadar_Counters::set_value( self::PENDING_KEY, array(), BotStormRadar_Counters::TTL_GLOBAL ); // Switched off with addresses queued.
			return 0;
		}
		$t0   = microtime( true );
		$done = 0;
		foreach ( $pending as $ip => $name ) {
			if ( $done >= self::VERIFY_PER_TICK || ( microtime( true ) - $t0 ) > self::VERIFY_BUDGET_S ) {
				break;
			}
			$v = self::verify_now( (string) $ip, (string) $name ) ? 'verified' : 'fake';
			self::store_verdict( (string) $ip, (string) $name, $v );
			unset( $pending[ $ip ] );
			++$done;
		}
		BotStormRadar_Counters::set_value( self::PENDING_KEY, $pending, BotStormRadar_Counters::TTL_GLOBAL );
		return $done;
	}

	/**
	 * Synchronous verification (DNS or list). A reverse-DNS bot is looked up only when the DNS check is on, or when `$explicit` says the owner asked for this one run (`wp bot-storm-radar replay --gate --verify-bots`).
	 *
	 * @param string $ip       IP address.
	 * @param string $name     Bot name in lower case, such as googlebot.
	 * @param bool   $explicit Whether the owner asked for this run, so that reverse DNS is used even when
	 *                         the DNS check is off.
	 * @return bool
	 */
	public static function verify_now( $ip, $name, $explicit = false ) {
		$bots = self::bots();
		if ( ! isset( $bots[ $name ] ) || ! BotStormRadar_Helpers::is_valid_ip( $ip ) ) {
			return false;
		}
		if ( ! empty( $bots[ $name ]['iplist'] ) ) {
			return self::verify_by_list( $ip, $name );
		}
		if ( ! $explicit && ! self::dns_enabled() ) {
			return false;
		}
		return self::verify_by_rdns( $ip, $bots[ $name ]['rdns'] );
	}

	/**
	 * Reverse lookup, suffix check, forward confirmation.
	 *
	 * @param string $ip       IP address.
	 * @param array  $suffixes Host name suffixes the bot's reverse lookup may end in.
	 * @return bool
	 */
	public static function verify_by_rdns( $ip, array $suffixes ) {
		$host = is_callable( self::$reverse_resolver ) ? call_user_func( self::$reverse_resolver, $ip ) : @gethostbyaddr( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! is_string( $host ) || '' === $host || $host === $ip ) {
			return false;
		}
		$host = strtolower( rtrim( $host, '.' ) );
		$ok   = false;
		foreach ( $suffixes as $s ) {
			$s = '.' . ltrim( strtolower( $s ), '.' );
			if ( substr( $s, 1 ) === $host || substr( $host, -strlen( $s ) ) === $s ) {
				$ok = true;
				break;
			}
		}
		if ( ! $ok ) {
			return false;
		}
		return self::forward_matches( $host, $ip );
	}

	/**
	 * Tell whether a host name resolves to the address (the forward confirmation).
	 *
	 * @param string $host Host name from the reverse lookup.
	 * @param string $ip   IP address.
	 * @return bool
	 */
	public static function forward_matches( $host, $ip ) {
		if ( is_callable( self::$forward_resolver ) ) {
			return (bool) call_user_func( self::$forward_resolver, $host, $ip );
		}
		$want = inet_pton( $ip );
		if ( false === $want ) {
			return false;
		}
		if ( false === strpos( $ip, ':' ) ) {
			$list = @gethostbynamel( $host ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return is_array( $list ) && in_array( $ip, $list, true );
		}
		$records = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! is_array( $records ) ) {
			return false;
		}
		foreach ( $records as $r ) {
			if ( isset( $r['ipv6'] ) && inet_pton( $r['ipv6'] ) === $want ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Verify a bot against its published address list.
	 *
	 * @param string $ip   IP address.
	 * @param string $name Bot name in lower case, such as googlebot.
	 * @return bool
	 */
	public static function verify_by_list( $ip, $name ) {
		if ( 'duckduckbot' !== $name ) {
			return false;
		}
		return BotStormRadar_Helpers::ip_in_list( $ip, self::duckduckbot_ranges() );
	}

	/**
	 * Return DuckDuckBot's address ranges: the downloaded copy, or the bundled list.
	 *
	 * @return array
	 */
	public static function duckduckbot_ranges() {
		static $ranges = null;
		if ( null !== $ranges ) {
			return $ranges;
		}
		$stored = get_option( self::DDG_OPTION );
		$ranges = ( is_array( $stored ) && ! empty( $stored['ranges'] ) ) ? $stored['ranges'] : BotStormRadar_Helpers::bundled_list( self::DDG_FILE );
		return $ranges;
	}

	/**
	 * Daily refresh of the DuckDuckBot list. Keeps the previous copy on failure.
	 */
	public static function refresh_ip_lists() {
		$r = wp_remote_get(
			self::DDG_URL,
			array(
				'timeout'    => 10,
				'user-agent' => 'BotStormRadar/' . BOTSTORMRADAR_VERSION,
			)
		);
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return;
		}
		$json = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( ! is_array( $json ) || empty( $json['prefixes'] ) || ! is_array( $json['prefixes'] ) ) {
			return;
		}
		$ranges = array();
		foreach ( $json['prefixes'] as $p ) {
			$c = $p['ipv4Prefix'] ?? ( $p['ipv6Prefix'] ?? '' );
			if ( is_string( $c ) && '' !== $c && BotStormRadar_Helpers::is_valid_ip( explode( '/', $c )[0] ) ) {
				$ranges[] = $c;
			}
		}
		if ( count( $ranges ) >= 10 ) {
			update_option(
				self::DDG_OPTION,
				array(
					'ranges'     => $ranges,
					'fetched_at' => time(),
				),
				false
			);
		}
	}

	/**
	 * Remember a bot verdict for an address and keep the list of recent verdicts.
	 *
	 * @param string $ip      IP address.
	 * @param string $name    Bot name in lower case, such as googlebot.
	 * @param string $verdict Verdict: verified or fake.
	 */
	public static function store_verdict( $ip, $name, $verdict ) {
		$before = BotStormRadar_Counters::get_value( 'g:bot:' . $ip );
		BotStormRadar_Counters::set_value(
			'g:bot:' . $ip,
			array(
				'v'   => $verdict,
				'bot' => $name,
				't'   => time(),
			),
			self::VERDICT_TTL
		);
		$recent = BotStormRadar_Counters::get_value( self::RECENT_KEY, array() );
		$recent = is_array( $recent ) ? $recent : array();
		$recent = array(
			$ip => array(
				'bot' => $name,
				'v'   => $verdict,
				't'   => time(),
			),
		) + $recent;
		if ( count( $recent ) > self::RECENT_CAP ) {
			$recent = array_slice( $recent, 0, self::RECENT_CAP, true );
		}
		BotStormRadar_Counters::set_value( self::RECENT_KEY, $recent, BotStormRadar_Counters::TTL_GLOBAL );
		if ( 'verified' === $verdict && ! ( is_array( $before ) && 'verified' === ( $before['v'] ?? '' ) ) ) {
			/** A newly verified bot is a protected address (the state file rebuilds). */
			do_action( 'botstormradar_protected_changed' );
		}
	}

	/**
	 * Recently verified or rejected addresses, newest first.
	 *
	 * @return array ip => [bot, v, t]
	 */
	public static function recent() {
		$r = BotStormRadar_Counters::get_value( self::RECENT_KEY, array() );
		return is_array( $r ) ? $r : array();
	}

	/**
	 * Return how many addresses wait for DNS verification.
	 *
	 * @return int
	 */
	public static function pending_count() {
		$p = BotStormRadar_Counters::get_value( self::PENDING_KEY, array() );
		return is_array( $p ) ? count( $p ) : 0;
	}
}
