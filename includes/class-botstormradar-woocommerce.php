<?php
/**
 * WooCommerce module. In v0.1 it only contributes request classes:
 * wc-ajax (with the action), Store API cart and checkout, ?add-to-cart=.
 * No fraud signals yet. Inert when WooCommerce is absent.
 *
 * @package Bot_Storm_Radar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Request classes for WooCommerce checkout, cart and wc-ajax requests.
 */
class BotStormRadar_WooCommerce {

	/**
	 * Register the request class filter, when WooCommerce is active.
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_filter( 'botstormradar_request_class', array( __CLASS__, 'classify' ), 10, 3 );
	}

	/**
	 * Tell whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public static function active() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Name WooCommerce checkout, cart and wc-ajax requests as request classes of their own.
	 *
	 * @param array  $result Class and detail resolved so far.
	 * @param string $path   Request path.
	 * @param array  $query  Query arguments of the request.
	 * @return array The class and detail for the request.
	 */
	public static function classify( $result, $path, $query ) {
		if ( isset( $query['wc-ajax'] ) ) {
			$action = substr( sanitize_key( (string) $query['wc-ajax'] ), 0, 40 );
			if ( 'checkout' === $action ) {
				return array(
					'class'  => 'checkout',
					'detail' => 'wc-ajax',
				);
			}
			if ( 'add_to_cart' === $action ) {
				return array(
					'class'  => 'cart',
					'detail' => 'wc-ajax',
				);
			}
			return array(
				'class'  => 'wc-ajax',
				'detail' => $action,
			);
		}
		if ( isset( $query['add-to-cart'] ) ) {
			return array(
				'class'  => 'cart',
				'detail' => 'add-to-cart',
			);
		}
		if ( 'rest' === $result['class'] && 'wc-store' === $result['detail'] ) {
			$route = isset( $query['rest_route'] ) ? strtolower( (string) $query['rest_route'] ) : strtolower( (string) $path );
			if ( preg_match( '#/wc/store/v\d+/checkout#', $route ) ) {
				return array(
					'class'  => 'checkout',
					'detail' => 'store-api',
				);
			}
			if ( preg_match( '#/wc/store/v\d+/cart#', $route ) ) {
				return array(
					'class'  => 'cart',
					'detail' => 'store-api',
				);
			}
		}
		return $result;
	}
}
