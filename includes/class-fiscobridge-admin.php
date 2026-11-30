<?php
defined( 'ABSPATH' ) || exit;

class FiscoBridge_Admin {

	const PORTAL_URL = 'https://client.fiscobridge.com/new-integration';

	const WEBHOOK_NAME = 'FiscoBridge order updated';

	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
	}

	public function add_meta_box() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

		add_meta_box(
			'fiscobridge-documents',
			__( 'FiscoBridge', 'fiscobridge-for-woocommerce' ),
			array( $this, 'render_meta_box' ),
			$screen,
			'side',
			'default'
		);
	}

	public function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$documents = FiscoBridge_Documents::for_order( $order );

		if ( empty( $documents ) ) {
			echo '<p>' . esc_html__( 'No fiscal documents yet. If FiscoBridge could not fiscalize this order, the reason is in the order notes.', 'fiscobridge-for-woocommerce' ) . '</p>';
			return;
		}

		echo '<ul>';

		foreach ( $documents as $document ) {
			echo '<li>';
			echo '<strong>' . esc_html( $document['number'] ) . '</strong> ';
			echo esc_html( 'refund' === $document['kind'] ? __( 'Refund', 'fiscobridge-for-woocommerce' ) : __( 'Sale', 'fiscobridge-for-woocommerce' ) );

			if ( $document['training'] ) {
				echo ' <mark class="order-status status-on-hold"><span>' . esc_html__( 'Training', 'fiscobridge-for-woocommerce' ) . '</span></mark>';
			}

			if ( '' !== $document['verification_url'] ) {
				echo '<br><a href="' . esc_url( $document['verification_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Verify', 'fiscobridge-for-woocommerce' ) . '</a>';
			}

			if ( ! $document['training'] ) {
				echo ' | <a href="' . esc_url( FiscoBridge_Frontend::download_url( $order, $document ) ) . '">' . esc_html__( 'Download PDF', 'fiscobridge-for-woocommerce' ) . '</a>';
			}

			echo '</li>';
		}

		echo '</ul>';
	}

	public function add_settings_page() {
		add_submenu_page(
			'woocommerce',
			__( 'FiscoBridge', 'fiscobridge-for-woocommerce' ),
			__( 'FiscoBridge', 'fiscobridge-for-woocommerce' ),
			'manage_woocommerce',
			'fiscobridge',
			array( $this, 'render_settings_page' )
		);
	}

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$last_delivery = (int) get_option( 'fiscobridge_last_delivery', 0 );
		$connect_url   = add_query_arg(
			array(
				'provider' => 'woocommerce',
				'store'    => rawurlencode( home_url() ),
			),
			self::portal_url()
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'FiscoBridge', 'fiscobridge-for-woocommerce' ); ?></h1>
			<p>
				<?php
				if ( $last_delivery > 0 ) {
					printf(
						/* translators: %s: date and time of the last delivered receipt */
						esc_html__( 'Plugin active. Last receipt delivered: %s.', 'fiscobridge-for-woocommerce' ),
						esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_delivery ) )
					);
				} else {
					esc_html_e( 'Plugin active. No receipts delivered yet.', 'fiscobridge-for-woocommerce' );
				}
				?>
			</p>
			<?php if ( $this->is_connected() ) : ?>
				<p><?php esc_html_e( 'This store is connected to FiscoBridge. Receipts are delivered automatically after FiscoBridge fiscalizes an order.', 'fiscobridge-for-woocommerce' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Receipts are delivered automatically after FiscoBridge fiscalizes an order. Connect your store to your FiscoBridge account to start.', 'fiscobridge-for-woocommerce' ); ?></p>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( $connect_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Connect to FiscoBridge', 'fiscobridge-for-woocommerce' ); ?></a>
				</p>
			<?php endif; ?>
			<p>
				<?php
				echo wp_kses_post(
					sprintf(
						/* translators: %s: link to the WooCommerce email settings */
						__( 'The customer email can be edited under %s.', 'fiscobridge-for-woocommerce' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email&section=fiscobridge_receipt_email' ) ) . '">' . esc_html__( 'WooCommerce > Settings > Emails', 'fiscobridge-for-woocommerce' ) . '</a>'
					)
				);
				?>
			</p>
		</div>
		<?php
	}

	private static function portal_url() {
		$portal_url = apply_filters( 'fiscobridge_portal_url', self::PORTAL_URL );

		return is_string( $portal_url ) && '' !== $portal_url ? $portal_url : self::PORTAL_URL;
	}

	private function is_connected() {
		if ( ! class_exists( 'WC_Data_Store' ) ) {
			return false;
		}

		$webhook_ids = WC_Data_Store::load( 'webhook' )->search_webhooks(
			array(
				'search' => self::WEBHOOK_NAME,
				'limit'  => 1,
			)
		);

		return ! empty( $webhook_ids );
	}
}
