<?php
namespace Okuricart\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GET /wp-json/okuricart/v1/postal-code/{zip7} — 郵便番号→住所候補。
 * ゲストチェックアウトからも呼ぶため読み取り専用・匿名アクセス許可（個人情報は扱わない）。
 */
class Postal_Code_Rest_Controller {

	const NAMESPACE_ = 'okuricart/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE_,
			'/postal-code/(?P<zip>[0-9]{7})',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'handle_lookup' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'zip' => array(
						'validate_callback' => function ( $value ) {
							return (bool) preg_match( '/^[0-9]{7}$/', $value );
						},
					),
				),
			)
		);
	}

	public static function handle_lookup( \WP_REST_Request $request ) {
		$candidates = Postal_Code_Lookup::resolve( $request->get_param( 'zip' ) );

		if ( empty( $candidates ) ) {
			return new \WP_REST_Response( array( 'candidates' => array() ), 404 );
		}

		return new \WP_REST_Response( array( 'candidates' => $candidates ), 200 );
	}
}
