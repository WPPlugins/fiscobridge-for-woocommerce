<?php
defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email );

$fiscobridge_is_refund = 'refund' === $document['kind'];
?>

<p>
	<?php
	if ( $fiscobridge_is_refund ) {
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
	?>
</p>

<?php if ( ! empty( $document['verification_url'] ) ) : ?>
<p>
	<a href="<?php echo esc_url( $document['verification_url'] ); ?>"><?php esc_html_e( 'Verify this receipt online', 'fiscobridge-for-woocommerce' ); ?></a>
</p>
<?php endif; ?>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
