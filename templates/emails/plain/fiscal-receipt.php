<?php
defined( 'ABSPATH' ) || exit;

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";

if ( 'refund' === $document['kind'] ) {
	printf(
		/* translators: 1: document number, 2: order number */
		esc_html__( 'Your fiscal refund receipt %1$s for order #%2$s is attached to this email as a PDF.', 'fiscobridge-for-woocommerce' ),
		esc_html( $document['number'] ),
		esc_html( $order->get_order_number() )
	);
} else {
	printf(
		/* translators: 1: document number, 2: order number */
		esc_html__( 'Your fiscal receipt %1$s for order #%2$s is attached to this email as a PDF.', 'fiscobridge-for-woocommerce' ),
		esc_html( $document['number'] ),
		esc_html( $order->get_order_number() )
	);
}

echo "\n\n";

if ( ! empty( $document['verification_url'] ) ) {
	echo esc_html__( 'Verify this receipt online:', 'fiscobridge-for-woocommerce' ) . ' ' . esc_url_raw( $document['verification_url'] ) . "\n\n";
}

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
