<?php
/**
 * GitHub Updater for Bot Storm Radar
 *
 * Hooks into WordPress's native plugin update system to check for
 * new releases on GitHub and enable one-click updates from wp-admin.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Offers updates from GitHub releases through WordPress's own plugin updater.
 */
class BotStormRadar_GitHub_Updater {

	const SLUG         = 'bot-storm-radar';
	const REPO         = 'ProWoos-Devs/bot-storm-radar';
	const ASSETS_URL   = 'https://raw.githubusercontent.com/ProWoos-Devs/bot-storm-radar/main/assets';
	const CACHE_KEY    = 'botstormradar_update_data';
	const CACHE_EXPIRY = 43200; // 12 hours

	/**
	 * Plugin basename (e.g. bot-storm-radar/bot-storm-radar.php)
	 *
	 * @var string
	 */
	private $plugin_basename;

	/**
	 * Register the update hooks.
	 */
	public function __construct() {
		$this->plugin_basename = BOTSTORMRADAR_PLUGIN_BASENAME;

		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( $this, 'clear_cache' ), 10, 2 );

		add_action( 'admin_init', array( $this, 'maybe_force_check' ) );
	}

	/**
	 * Clear the cached release data when an administrator asks WordPress to
	 * check for updates again (Dashboard > Updates > Check again).
	 *
	 * Note that is_admin() is also true for admin-ajax.php and admin-post.php,
	 * which answer logged-out visitors. Without the capability check any
	 * visitor could empty the cache on every request and so send a request to
	 * the GitHub API each time. Core's own "Check again" link
	 * (update-core.php?force-check=1) is only open to users who can update
	 * and carries no nonce, so none is added here either.
	 *
	 * @return void
	 */
	public function maybe_force_check() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only clears a cache, as core's update-core.php does.
		if ( isset( $_GET['force-check'] ) && current_user_can( 'update_plugins' ) ) {
			delete_transient( self::CACHE_KEY );
		}
	}

	/**
	 * Check GitHub for a newer release
	 *
	 * @param object $transient Update transient.
	 * @return object
	 */
	public function check_for_update( $transient ) {
		if ( empty( $transient->checked ) ) {
			return $transient;
		}

		// Only GitHub answers for this build. The Update URI header keeps the
		// wordpress.org API from offering its package, and anything another
		// source left here goes too: the wordpress.org build has no early
		// gate, so installing it over this one changes the site's protection.
		unset( $transient->response[ $this->plugin_basename ], $transient->no_update[ $this->plugin_basename ] );

		$remote = $this->get_remote_data();

		if ( ! $remote || empty( $remote['version'] ) ) {
			return $transient;
		}

		$current_version = $transient->checked[ $this->plugin_basename ] ?? BOTSTORMRADAR_VERSION;

		$icons = array(
			'1x' => self::ASSETS_URL . '/icon-128x128.png',
			'2x' => self::ASSETS_URL . '/icon-256x256.png',
		);

		if ( version_compare( $remote['version'], $current_version, '>' ) ) {
			$transient->response[ $this->plugin_basename ] = (object) array(
				'slug'         => self::SLUG,
				'plugin'       => $this->plugin_basename,
				'new_version'  => $remote['version'],
				'url'          => 'https://github.com/' . self::REPO,
				'package'      => $remote['package'],
				'tested'       => $remote['tested'] ?? '',
				'requires_php' => $remote['requires_php'] ?? '7.4',
				'requires'     => $remote['requires'] ?? '6.0',
				'icons'        => $icons,
			);
		} else {
			// Tell WP we checked and it's up to date (prevents WP.org lookup).
			$transient->no_update[ $this->plugin_basename ] = (object) array(
				'slug'        => self::SLUG,
				'plugin'      => $this->plugin_basename,
				'new_version' => $current_version,
				'url'         => 'https://github.com/' . self::REPO,
				'icons'       => $icons,
			);
		}

		return $transient;
	}

	/**
	 * Provide plugin info for the "View Details" popup
	 *
	 * @param false|object $result Default result.
	 * @param string       $action API action.
	 * @param object       $args   Request args.
	 * @return false|object
	 */
	public function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		if ( ! isset( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}

		$remote = $this->get_remote_data();

		if ( ! $remote || empty( $remote['version'] ) ) {
			return $result;
		}

		$changelog = '';
		if ( ! empty( $remote['changelog'] ) ) {
			$body      = esc_html( $remote['changelog'] );
			$body      = preg_replace( '/^### (.+)$/m', '<h4>$1</h4>', $body );
			$body      = preg_replace( '/^## (.+)$/m', '<h3>$1</h3>', $body );
			$body      = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $body );
			$body      = preg_replace( '/^- (.+)$/m', '<li>$1</li>', $body );
			$body      = preg_replace( '/(<li>.*<\/li>\n?)+/', '<ul>$0</ul>', $body );
			$changelog = nl2br( $body );
		}

		return (object) array(
			'name'          => 'Bot Storm Radar',
			'slug'          => self::SLUG,
			'version'       => $remote['version'],
			'author'        => '<a href="https://github.com/ProWoos-Devs">ProWoos</a>',
			'homepage'      => 'https://github.com/' . self::REPO,
			'requires'      => $remote['requires'] ?? '6.0',
			'tested'        => $remote['tested'] ?? '',
			'requires_php'  => $remote['requires_php'] ?? '7.4',
			'last_updated'  => $remote['updated'] ?? '',
			'download_link' => $remote['package'] ?? '',
			'banners'       => array(
				'low'  => self::ASSETS_URL . '/banner-772x250.png',
				'high' => self::ASSETS_URL . '/banner-1544x500.png',
			),
			'icons'         => array(
				'1x' => self::ASSETS_URL . '/icon-128x128.png',
				'2x' => self::ASSETS_URL . '/icon-256x256.png',
			),
			'sections'      => array(
				'description' => 'Detects bot swarms as swarms: request classes, sliding-window counters, swarm metrics, a learned baseline, a storm state machine and email alerts. Radar only in 0.1, nothing is blocked.',
				'changelog'   => $changelog,
			),
		);
	}

	/**
	 * Clear cache after plugin upgrades
	 *
	 * @param object $upgrader   Upgrader instance.
	 * @param array  $hook_extra Hook data.
	 */
	public function clear_cache( $upgrader, $hook_extra ) {
		if (
			isset( $hook_extra['action'], $hook_extra['type'] ) &&
			'update' === $hook_extra['action'] &&
			'plugin' === $hook_extra['type']
		) {
			delete_transient( self::CACHE_KEY );
		}
	}

	/**
	 * Fetch latest release data from GitHub API (cached 12h)
	 *
	 * @return array|false
	 */
	private function get_remote_data() {
		$cached = get_transient( self::CACHE_KEY );
		if ( false !== $cached ) {
			return $cached;
		}

		$url      = 'https://api.github.com/repos/' . self::REPO . '/releases/latest';
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'     => 'application/vnd.github.v3+json',
					'User-Agent' => 'BotStormRadar/' . BOTSTORMRADAR_VERSION . ' WordPress/' . get_bloginfo( 'version' ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		$release = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $release ) || empty( $release['tag_name'] ) ) {
			return false;
		}

		$version = ltrim( $release['tag_name'], 'v' );

		// Look for a .zip asset; fall back to the GitHub source zipball.
		$package = $release['zipball_url'] ?? '';
		if ( ! empty( $release['assets'] ) ) {
			foreach ( $release['assets'] as $asset ) {
				if ( '.zip' === substr( $asset['name'], -4 ) ) {
					$package = $asset['browser_download_url'];
					break;
				}
			}
		}

		$data = array(
			'version'      => $version,
			'package'      => $package,
			'changelog'    => $release['body'] ?? '',
			'updated'      => $release['published_at'] ?? '',
			'tested'       => '',
			'requires'     => '6.0',
			'requires_php' => '7.4',
		);

		set_transient( self::CACHE_KEY, $data, self::CACHE_EXPIRY );

		return $data;
	}
}
