<?php
/**
 * Plugin Name:       FiscoBridge for WooCommerce
 * Plugin URI:        https://www.fiscobridge.com/integrations/woocommerce
 * Description:       Delivers FiscoBridge fiscal receipts to your customers by email, on the thank-you page and in My Account.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            FiscoBridge
 * Author URI:        https://www.fiscobridge.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       fiscobridge-for-woocommerce
 * WC requires at least: 8.0
 * WC tested up to:     11.3
 *
 * @package FiscoBridge_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'FISCOBRIDGE_VERSION', '1.0.0' );
define( 'FISCOBRIDGE_FILE', __FILE__ );
define( 'FISCOBRIDGE_PATH', plugin_dir_path( __FILE__ ) );

add_action( 'before_woocommerce_init', 'fiscobridge_declare_hpos_compatibility' );

function fiscobridge_declare_hpos_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', FISCOBRIDGE_FILE, true );
	}
}

add_action( 'plugins_loaded', 'fiscobridge_bootstrap' );

function fiscobridge_bootstrap() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'fiscobridge_missing_woocommerce_notice' );
		return;
	}

	require_once FISCOBRIDGE_PATH . 'includes/class-fiscobridge-documents.php';
	require_once FISCOBRIDGE_PATH . 'includes/class-fiscobridge-delivery.php';
	require_once FISCOBRIDGE_PATH . 'includes/class-fiscobridge-frontend.php';
	require_once FISCOBRIDGE_PATH . 'includes/class-fiscobridge-admin.php';
	require_once FISCOBRIDGE_PATH . 'includes/class-fiscobridge-rest.php';

	add_filter( 'woocommerce_email_classes', 'fiscobridge_register_email' );

	( new FiscoBridge_Delivery() )->register();
	( new FiscoBridge_Frontend() )->register();
	( new FiscoBridge_Admin() )->register();
	( new FiscoBridge_Rest() )->register();
}

function fiscobridge_register_email( $emails ) {
	require_once FISCOBRIDGE_PATH . 'includes/class-fiscobridge-receipt-email.php';

	$emails['FiscoBridge_Receipt_Email'] = new FiscoBridge_Receipt_Email();

	return $emails;
}

function fiscobridge_missing_woocommerce_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	echo '<div class="notice notice-error"><p>' . esc_html__( 'FiscoBridge for WooCommerce requires WooCommerce to be installed and active.', 'fiscobridge-for-woocommerce' ) . '</p></div>';
}
