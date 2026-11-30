<?php
defined( 'ABSPATH' ) || exit;

class FiscoBridge_Rest {

	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route(
			'fiscobridge/v1',
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'status' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public function status() {
		return rest_ensure_response(
			array(
				'plugin'  => 'fiscobridge-for-woocommerce',
				'version' => FISCOBRIDGE_VERSION,
			)
		);
	}
}
