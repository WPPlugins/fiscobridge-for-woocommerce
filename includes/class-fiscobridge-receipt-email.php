<?php
defined( 'ABSPATH' ) || exit;

class FiscoBridge_Receipt_Email extends WC_Email {

	public $document = array();

	public $pdf_path = '';

	public function __construct() {
		$this->id             = 'fiscobridge_fiscal_receipt';
		$this->customer_email = true;
		$this->title          = __( 'Fiscal receipt', 'fiscobridge-for-woocommerce' );
		$this->description    = __( 'Sent to the customer with the FiscoBridge fiscal receipt attached as a PDF.', 'fiscobridge-for-woocommerce' );
		$this->template_html  = 'emails/fiscal-receipt.php';
		$this->template_plain = 'emails/plain/fiscal-receipt.php';
		$this->template_base  = FISCOBRIDGE_PATH . 'templates/';
		$this->placeholders   = array(
			'{order_date}'   => '',
			'{order_number}' => '',
		);

		parent::__construct();
	}

	public function get_default_subject() {
		return __( 'Your fiscal receipt for order #{order_number}', 'fiscobridge-for-woocommerce' );
	}

	public function get_default_heading() {
		return __( 'Your fiscal receipt', 'fiscobridge-for-woocommerce' );
	}

	public function get_default_additional_content() {
		return __( 'Thanks for shopping with us.', 'fiscobridge-for-woocommerce' );
	}

	public function get_subject() {
		if ( $this->is_refund_document() && '' === (string) $this->get_option( 'subject', '' ) ) {
			return apply_filters(
				'woocommerce_email_subject_' . $this->id,
				$this->format_string( __( 'Your fiscal refund receipt for order #{order_number}', 'fiscobridge-for-woocommerce' ) ),
				$this->object,
				$this
			);
		}

		return parent::get_subject();
	}

	public function get_heading() {
		if ( $this->is_refund_document() && '' === (string) $this->get_option( 'heading', '' ) ) {
			return apply_filters(
				'woocommerce_email_heading_' . $this->id,
				$this->format_string( __( 'Your fiscal refund receipt', 'fiscobridge-for-woocommerce' ) ),
				$this->object,
				$this
			);
		}

		return parent::get_heading();
	}

	public function trigger( $order_id, array $document ) {
		$this->setup_locale();

		$order = wc_get_order( $order_id );
		$sent  = false;

		if ( $order instanceof WC_Order ) {
			$this->object                         = $order;
			$this->document                       = $document;
			$this->pdf_path                       = FiscoBridge_Documents::pdf_path( $order->get_id(), $document['number'] );
			$this->recipient                      = $order->get_billing_email();
			$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
			$this->placeholders['{order_number}'] = $order->get_order_number();

			if ( $this->is_enabled() && $this->get_recipient() && is_readable( $this->pdf_path ) ) {
				$sent = $this->send_with_attachment( $document );
			}
		}

		$this->restore_locale();

		return $sent;
	}

	public function get_attachments() {
		$attachments = is_readable( $this->pdf_path ) ? array( $this->pdf_path ) : array();

		return apply_filters( 'woocommerce_email_attachments', $attachments, $this->id, $this->object, $this );
	}

	public function get_content_html() {
		return wc_get_template_html(
			$this->template_html,
			$this->template_arguments( false ),
			'',
			$this->template_base
		);
	}

	public function get_content_plain() {
		return wc_get_template_html(
			$this->template_plain,
			$this->template_arguments( true ),
			'',
			$this->template_base
		);
	}

	private function send_with_attachment( array $document ) {
		$display_name = FiscoBridge_Documents::display_file_name( $document['number'] );
		$pdf_path     = $this->pdf_path;
		$rename       = static function ( $phpmailer ) use ( $pdf_path, $display_name ) {
			$attachments = $phpmailer->getAttachments();

			$phpmailer->clearAttachments();

			foreach ( $attachments as $attachment ) {
				$name = $attachment[0] === $pdf_path ? $display_name : $attachment[2];

				$phpmailer->addAttachment( $attachment[0], $name, $attachment[3], $attachment[4], $attachment[6] );
			}
		};

		add_action( 'phpmailer_init', $rename );

		try {
			return $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		} finally {
			remove_action( 'phpmailer_init', $rename );
		}
	}

	private function is_refund_document() {
		return isset( $this->document['kind'] ) && 'refund' === $this->document['kind'];
	}

	private function template_arguments( $plain_text ) {
		return array(
			'order'              => $this->object,
			'document'           => array_merge(
				array(
					'kind'             => 'sale',
					'number'           => '',
					'verification_url' => '',
				),
				$this->document
			),
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => false,
			'plain_text'         => $plain_text,
			'email'              => $this,
		);
	}
}
