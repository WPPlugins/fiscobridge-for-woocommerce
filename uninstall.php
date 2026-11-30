<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'fiscobridge_last_delivery' );
delete_option( 'woocommerce_fiscobridge_fiscal_receipt_settings' );
