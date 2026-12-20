<?php
/**
 * The gate's decision for one request, pure: no output, no files, no
 * globals. Shared by the early gate (bundled into its file, renamed
 * BotStormRadar_Gate_Decision) and the plugin's own refusal, so both decide
 * the same way from the same projection (BotStormRadar_Projection).
 *
 * @package Bot_Storm_Radar
 */

// Loadable inside WordPress or by the gate, which defines BOTSTORMRADAR_GATE first.
defined( 'BOTSTORMRADAR_GATE' ) || defined( 'ABSPATH' ) || exit;

class BotStormRadar_Decision {

	/**
	 * Headers in which a sender claims to forward for another address.
	 */
	const FORWARD_KEYS = array( 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_FORWARDED' );

	/**
	 * Fetch Metadata headers a browser sends with every request over HTTPS.
	 */
	const FETCH_KEYS = array( 'HTTP_SEC_FETCH_SITE', 'HTTP_SEC_FETCH_DEST' );

	/**
	 * Why a refused probe or a page 404 must not count toward an automatic
	 * ban of its address, '' when it may (#162). The request is refused all
	 * the same; it only adds nothing to any per-address count.
	 *
	 *   embedded   a browser says another site made it fetch this, or that
	 *              it is fetching it as part of a page (an image, a script, a
	 *              frame): a visitor of a page that embeds the path never
	 *              chose to ask for it;
	 *   forwarded  the sender is neither a CDN edge nor a declared or local
	 *              proxy, yet claims to forward for another public address:
	 *              it may be an undeclared proxy whose ban would refuse
	 *              everyone behind it.
	 *
	 * A forwarding claim is never believed: it only withholds this request
	 * from the counts. It never picks the address to ban, lifts a ban or
	 * protects anyone. A scanner that adds such a header still gets its 403.
	 *
	 * @param array $server
	 * @param array $trust  cloudflare, proxies, trust_all.
	 * @return string embedded | forwarded | ''
	 */
	public static function withheld( array $server, array $trust ) {
		if ( self::embedded( $server ) ) {
			return 'embedded';
		}
		return self::forwarded_claim( $server, $trust ) ? 'forwarded' : '';
	}

	/**
	 * Whether Fetch Metadata marks the request as made for another site or as
	 * part of a page. A request without these headers is not marked.
	 *
	 * @param array $server
	 * @return bool
	 */
	public static function embedded( array $server ) {
		$site = self::server_value( $server, 'HTTP_SEC_FETCH_SITE' );
		$dest = self::server_value( $server, 'HTTP_SEC_FETCH_DEST' );
		return in_array( $site, array( 'cross-site', 'same-site' ), true ) || ! in_array( $dest, array( '', 'document', 'empty' ), true );
	}

	/**
	 * Whether a public sender that is no known proxy claims, in any
	 * forwarding header, to forward for a different public address. Nothing
	 * to check when the owner trusts every forwarding header, or when the
	 * sender is a CDN edge, a declared proxy or a private address (the
	 * resolver already reads the forwarded address then).
	 *
	 * @param array $server
	 * @param array $trust
	 * @return bool
	 */
	public static function forwarded_claim( array $server, array $trust ) {
		if ( ! empty( $trust['trust_all'] ) ) {
			return false;
		}
		$remote = BotStormRadar_IP_Resolver::normalize( self::server_value( $server, 'REMOTE_ADDR', false ) );
		if ( '' === $remote || ! BotStormRadar_IP_Resolver::is_public_ip( $remote ) ) {
			return false;
		}
		$cf      = isset( $trust['cloudflare'] ) && is_array( $trust['cloudflare'] ) ? $trust['cloudflare'] : array();
		$proxies = isset( $trust['proxies'] ) ? BotStormRadar_IP_Resolver::parse_list( $trust['proxies'] ) : array();
		if ( BotStormRadar_IP_Resolver::ip_in_list( $remote, $cf ) || BotStormRadar_IP_Resolver::ip_in_list( $remote, $proxies ) ) {
			return false;
		}
		$self = inet_pton( $remote );
		foreach ( self::FORWARD_KEYS as $key ) {
			$value = self::server_value( $server, $key, false );
			if ( '' === $value ) {
				continue;
			}
			if ( 'HTTP_FORWARDED' === $key ) {
				// RFC 7239 names each hop in a for= pair; an IPv6 address
				// comes quoted in brackets, either may carry a port.
				preg_match_all( '/for\s*=\s*"?\[?([0-9a-fA-F.:]+)/i', $value, $m );
				$parts = $m[1];
			} else {
				$parts = explode( ',', $value );
			}
			foreach ( $parts as $part ) {
				$ip = BotStormRadar_IP_Resolver::normalize( $part );
				if ( '' !== $ip && BotStormRadar_IP_Resolver::is_public_ip( $ip ) && inet_pton( $ip ) !== $self ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * One server variable as a trimmed string, '' when absent.
	 *
	 * @param array  $server
	 * @param string $key
	 * @param bool   $lower
	 * @return string
	 */
	private static function server_value( array $server, $key, $lower = true ) {
		if ( ! isset( $server[ $key ] ) || ! is_scalar( $server[ $key ] ) ) {
			return '';
		}
		$v = trim( (string) $server[ $key ] );
		return $lower ? strtolower( $v ) : $v;
	}

	/**
	 * Whether a provisional ban still holds: not expired, decided under the
	 * current generation (any unban, mode switch or settings change since
	 * raised it), and the address not unbanned after it was decided.
	 *
	 * @param array|null $pb    exp, gen, reason, t
	 * @param string     $ip
	 * @param array      $state
	 * @param int        $now
	 * @return bool
	 */
	public static function provisional_holds( $pb, $ip, array $state, $now ) {
		if ( ! is_array( $pb ) || (int) ( $pb['exp'] ?? 0 ) <= $now || (int) ( $pb['gen'] ?? -1 ) !== (int) ( $state['generation'] ?? 0 ) ) {
			return false;
		}
		foreach ( (array) ( $state['unbans'] ?? array() ) as $u ) {
			if ( is_array( $u ) && isset( $u[0], $u[2] ) && (int) $u[2] >= (int) ( $pb['t'] ?? 0 ) && BotStormRadar_IP_Resolver::ip_in_cidr( $ip, $u[0] . '/' . (int) ( $u[1] ?? 32 ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The decision for one request, pure: no output, no globals.
	 *
	 * @param array         $server
	 * @param array         $state       Decoded state (with or without the index).
	 * @param int           $now
	 * @param callable|null $provisional fn( $ip ) => provisional ban or null.
	 * @return array {action: pass|ban|probe, why: string, ip: string|false}
	 */
	public static function decide( array $server, array $state, $now, $provisional = null ) {
		$trust = isset( $state['trust'] ) && is_array( $state['trust'] ) ? $state['trust'] : array();
		$ip    = BotStormRadar_IP_Resolver::resolve( $server, $trust )['ip'];
		// Probes first, for every address: these paths are never served by
		// WordPress, so refusing them only turns a 404 into a cheap 403.
		$probe = BotStormRadar_Probe::classify( (string) ( $server['REQUEST_URI'] ?? '' ), isset( $state['probe'] ) && is_array( $state['probe'] ) ? $state['probe'] : array(), (string) ( $server['SCRIPT_FILENAME'] ?? '' ) );
		if ( '' !== $probe ) {
			return array(
				'action'   => 'probe',
				'why'      => $probe,
				'ip'       => $ip,
				'withheld' => self::withheld( $server, $trust ),
			);
		}
		if ( false === $ip ) {
			return array(
				'action' => 'pass',
				'why'    => 'no-address',
				'ip'     => false,
			);
		}
		if ( self::is_protected( $ip, $state ) ) {
			return array(
				'action' => 'pass',
				'why'    => 'protected',
				'ip'     => $ip,
			);
		}
		// An undeclared proxy seems to sit in front of the site: every address
		// may be the proxy's, so no ban applies until the owner settles it.
		if ( ! empty( $state['suspended'] ) ) {
			return array(
				'action' => 'pass',
				'why'    => 'suspended',
				'ip'     => $ip,
			);
		}
		if ( 'enforce' !== ( $state['mode'] ?? 'observe' ) ) {
			return array(
				'action' => 'pass',
				'why'    => 'observe',
				'ip'     => $ip,
			);
		}
		if ( self::banned( $ip, $state, (int) $now ) ) {
			return array(
				'action' => 'ban',
				'why'    => 'banned',
				'ip'     => $ip,
			);
		}
		if ( is_callable( $provisional ) && self::provisional_holds( call_user_func( $provisional, $ip ), $ip, $state, (int) $now ) ) {
			return array(
				'action' => 'ban',
				'why'    => 'provisional',
				'ip'     => $ip,
			);
		}
		return array(
			'action' => 'pass',
			'why'    => 'clear',
			'ip'     => $ip,
		);
	}

	/**
	 * Never refused: private and reserved addresses, the CDN and declared
	 * proxy ranges, the allowlist, administrator addresses, verified bots.
	 *
	 * @param string $ip
	 * @param array  $state
	 * @return bool
	 */
	public static function is_protected( $ip, array $state ) {
		if ( ! BotStormRadar_IP_Resolver::is_public_ip( $ip ) ) {
			return true;
		}
		$trust = $state['trust'] ?? array();
		$prot  = $state['protected'] ?? array();
		foreach ( array( $trust['cloudflare'] ?? array(), $trust['proxies'] ?? array(), $prot['allowlist'] ?? array(), $prot['admins'] ?? array(), $prot['bots'] ?? array() ) as $list ) {
			if ( ! empty( $list ) && BotStormRadar_IP_Resolver::ip_in_list( $ip, $list ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an active ban covers the address. Single-address bans are
	 * looked up by their binary form (so any spelling of an IPv6 address
	 * matches); prefix bans are matched as ranges.
	 *
	 * @param string $ip
	 * @param array  $state
	 * @param int    $now
	 * @return bool
	 */
	public static function banned( $ip, array $state, $now ) {
		$index = isset( $state['_index'] ) ? $state['_index'] : self::index( $state );
		$bin   = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- validated already; defensive.
		if ( false === $bin ) {
			return false;
		}
		$hex = bin2hex( $bin );
		if ( isset( $index['single'][ $hex ] ) && $index['single'][ $hex ] > $now ) {
			return true;
		}
		foreach ( $index['ranges'] as $r ) {
			if ( $r[1] > $now && BotStormRadar_IP_Resolver::ip_in_cidr( $ip, $r[0] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Lookup index for the bans: single addresses by hex binary => expiry,
	 * prefixes as [cidr, expiry].
	 *
	 * @param array $state
	 * @return array {single: array, ranges: array}
	 */
	public static function index( array $state ) {
		$single = array();
		$ranges = array();
		foreach ( (array) ( $state['bans'] ?? array() ) as $b ) {
			if ( ! is_array( $b ) || count( $b ) < 3 ) {
				continue;
			}
			$bin = @inet_pton( (string) $b[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $bin ) {
				continue;
			}
			$len = (int) $b[1];
			if ( strlen( $bin ) * 8 === $len ) {
				$hex            = bin2hex( $bin );
				$single[ $hex ] = max( (int) $b[2], $single[ $hex ] ?? 0 );
			} else {
				$ranges[] = array( $b[0] . '/' . $len, (int) $b[2] );
			}
		}
		return array(
			'single' => $single,
			'ranges' => $ranges,
		);
	}
}
