<?php
defined( 'ABSPATH' ) || exit;

class FiscoBridge_Frontend {

	const DOWNLOAD_ACTION = 'fiscobridge_download_receipt';

	private $rendered_orders = array();

	public function register() {
		add_action( 'woocommerce_thankyou', array( $this, 'render_downloads' ), 20 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_downloads' ) );
		add_action( 'admin_post_' . self::DOWNLOAD_ACTION, array( $this, 'handle_download' ) );
		add_action( 'admin_post_nopriv_' . self::DOWNLOAD_ACTION, array( $this, 'handle_download' ) );
	}

	public static function download_url( WC_Order $order, array $document ) {
		return add_query_arg(
			array(
				'action'   => self::DOWNLOAD_ACTION,
				'order_id' => $order->get_id(),
				'document' => rawurlencode( $document['number'] ),
				'key'      => $order->get_order_key(),
				'_wpnonce' => wp_create_nonce( self::nonce_action( $order->get_id(), $document['number'] ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	public function render_downloads( $order ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );

		if ( ! $order instanceof WC_Order || isset( $this->rendered_orders[ $order->get_id() ] ) ) {
			return;
		}

		$documents = array_filter(
			FiscoBridge_Documents::for_order( $order ),
			static function ( $document ) {
				return ! $document['training'];
			}
		);

		if ( empty( $documents ) ) {
			return;
		}

		$this->rendered_orders[ $order->get_id() ] = true;
		?>
		<section class="woocommerce-fiscobridge-receipts">
			<h2><?php esc_html_e( 'Fiscal receipts', 'fiscobridge-for-woocommerce' ); ?></h2>
			<ul>
				<?php foreach ( $documents as $document ) : ?>
					<li>
						<a href="<?php echo esc_url( self::download_url( $order, $document ) ); ?>">
							<?php echo esc_html( 'refund' === $document['kind'] ? __( 'Download fiscal refund receipt', 'fiscobridge-for-woocommerce' ) : __( 'Download fiscal receipt', 'fiscobridge-for-woocommerce' ) ); ?>
						</a>
						<span class="fiscobridge-receipt-number">(<?php echo esc_html( $document['number'] ); ?>)</span>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	public function handle_download() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The nonce action is built from order_id and document, so they are read before wp_verify_nonce() below.
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		$number   = isset( $_GET['document'] ) ? sanitize_text_field( wp_unslash( $_GET['document'] ) ) : '';
		$nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! $order_id || '' === $number || ! wp_verify_nonce( $nonce, self::nonce_action( $order_id, $number ) ) ) {
			$this->deny( 403 );
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || ! $this->may_view( $order, $key ) ) {
			$this->deny( 403 );
		}

		$document = FiscoBridge_Documents::find( $order, $number );

		if ( null === $document || $document['training'] ) {
			$this->deny( 404 );
		}

		$path = FiscoBridge_Documents::pdf_path( $order->get_id(), $document['number'] );

		if ( $this->is_servable( $path ) ) {
			$this->stream( $path, FiscoBridge_Documents::display_file_name( $document['number'] ) );
		}

		if ( FiscoBridge_Documents::is_allowed_receipt_url( $document['receipt_url'] ) ) {
			add_filter( 'allowed_redirect_hosts', array( 'FiscoBridge_Documents', 'allowed_hosts' ) );
			wp_safe_redirect( esc_url_raw( $document['receipt_url'] ) );
			exit;
		}

		$this->deny( 404 );
	}

	private static function nonce_action( $order_id, $number ) {
		return 'fiscobridge_download_' . absint( $order_id ) . '_' . md5( (string) $number );
	}

	private function may_view( WC_Order $order, $key ) {
		if ( current_user_can( 'view_order', $order->get_id() ) || current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}

		return ! $order->get_user_id() && '' !== $key && hash_equals( $order->get_order_key(), $key );
	}

	private function is_servable( $path ) {
		$real_path = realpath( $path );
		$real_root = realpath( FiscoBridge_Documents::receipts_root() );

		if ( false === $real_path || false === $real_root || 0 !== strpos( $real_path, $real_root . DIRECTORY_SEPARATOR ) ) {
			return false;
		}

		return FiscoBridge_Documents::is_pdf_file( $real_path );
	}

	private function stream( $path, $file_name ) {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $file_name . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );

		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams a permission-checked PDF from the protected receipts folder.
		exit;
	}

	private function deny( $status ) {
		$message = 404 === $status
			? __( 'Receipt not found.', 'fiscobridge-for-woocommerce' )
			: __( 'You are not allowed to download this receipt.', 'fiscobridge-for-woocommerce' );

		wp_die( esc_html( $message ), '', array( 'response' => (int) $status ) );
	}
}
