<?php
defined( 'ABSPATH' ) || exit;

class FiscoBridge_Delivery {

	const ACTION_HOOK  = 'fiscobridge_deliver_receipt';
	const ACTION_GROUP = 'fiscobridge';
	const MAX_ATTEMPTS = 3;
	const MAX_PDF_SIZE = 10485760;

	public function register() {
		add_action( 'woocommerce_update_order', array( $this, 'on_order_updated' ), 20, 2 );
		add_action( 'woocommerce_rest_insert_shop_order_object', array( $this, 'on_order_inserted' ), 20, 1 );
		add_action( self::ACTION_HOOK, array( $this, 'deliver' ), 10, 2 );
	}

	public function on_order_updated( $order_id, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );

		$this->inspect( $order );
	}

	public function on_order_inserted( $order ) {
		$this->inspect( $order );
	}

	public function deliver( $order_id, $number ) {
		$order_id = absint( $order_id );
		$number   = (string) $number;
		$order    = null;

		if ( ! $order_id || ! $this->acquire_lock( $order_id, $number ) ) {
			return;
		}

		try {
			$order = wc_get_order( $order_id );

			if ( ! $order || FiscoBridge_Documents::is_delivered( $order, $number ) ) {
				return;
			}

			$document = FiscoBridge_Documents::find( $order, $number );

			if ( null === $document || ! FiscoBridge_Documents::is_for_plugin( $document ) ) {
				return;
			}

			$this->send_to_customer( $order, $document );
		} catch ( Throwable $failure ) {
			if ( $order instanceof WC_Order ) {
				$this->handle_failure( $order, $number );
			}
			throw $failure;
		} finally {
			delete_option( $this->lock_name( $order_id, $number ) );
		}
	}

	private function lock_name( $order_id, $number ) {
		return 'fiscobridge_lock_' . md5( $order_id . '|' . $number );
	}

	private function acquire_lock( $order_id, $number ) {
		$name = $this->lock_name( $order_id, $number );

		if ( $this->insert_lock( $name ) ) {
			return true;
		}

		if ( time() - $this->lock_age_reference( $name ) < 10 * MINUTE_IN_SECONDS ) {
			return false;
		}

		delete_option( $name );

		return $this->insert_lock( $name );
	}

	private function insert_lock( $name ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic per-document mutex; add_option() upserts and cannot detect an existing lock.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$name,
				(string) time()
			)
		);

		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );

		return 1 === $inserted;
	}

	private function lock_age_reference( $name ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the lock row uncached so a stale lock is seen by every runner.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	}

	private function inspect( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		foreach ( FiscoBridge_Documents::for_order( $order ) as $document ) {
			if ( ! FiscoBridge_Documents::is_for_plugin( $document ) ) {
				continue;
			}

			$number = $document['number'];

			if ( FiscoBridge_Documents::is_delivered( $order, $number ) ) {
				continue;
			}

			if ( FiscoBridge_Documents::attempts( $order, $number ) >= self::MAX_ATTEMPTS ) {
				continue;
			}

			$this->schedule( $order->get_id(), $number );
		}
	}

	private function schedule( $order_id, $number ) {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		$args = array( $order_id, $number );

		if ( as_has_scheduled_action( self::ACTION_HOOK, $args, self::ACTION_GROUP ) ) {
			return;
		}

		as_schedule_single_action( time(), self::ACTION_HOOK, $args, self::ACTION_GROUP );
	}

	private function send_to_customer( WC_Order $order, array $document ) {
		$number = $document['number'];

		$this->store_pdf( $order, $document );

		$emails = WC()->mailer()->get_emails();
		$email  = isset( $emails['FiscoBridge_Receipt_Email'] ) ? $emails['FiscoBridge_Receipt_Email'] : null;

		$sends  = $email && $email->is_enabled();

		if ( ! $sends ) {
			FiscoBridge_Documents::mark_delivered( $order, array( $number ) );
			return;
		}

		if ( '' === $order->get_billing_email() ) {
			FiscoBridge_Documents::mark_delivered( $order, array( $number ) );
			$order->add_order_note(
				sprintf(
					/* translators: %s: fiscal document number */
					__( 'FiscoBridge: receipt %s was not emailed because the order has no billing email.', 'fiscobridge-for-woocommerce' ),
					$number
				)
			);
			return;
		}

		FiscoBridge_Documents::mark_delivered( $order, array( $number ) );

		$handed_to_mailer = false;
		$track_mailer     = static function () use ( &$handed_to_mailer ) {
			$handed_to_mailer = true;
		};

		add_action( 'wp_mail_succeeded', $track_mailer );

		try {
			$sent = $email->trigger( $order->get_id(), $document );
		} catch ( Throwable $failure ) {
			if ( ! $handed_to_mailer ) {
				FiscoBridge_Documents::unmark_delivered( $order, $number );
				throw $failure;
			}

			$sent = true;
		} finally {
			remove_action( 'wp_mail_succeeded', $track_mailer );
		}

		if ( $sent || $handed_to_mailer ) {
			update_option( 'fiscobridge_last_delivery', time(), false );
			return;
		}

		FiscoBridge_Documents::unmark_delivered( $order, $number );

		throw new RuntimeException( sprintf( 'Fiscal receipt email for document %s could not be sent.', esc_html( $number ) ) );
	}

	private function store_pdf( WC_Order $order, array $document ) {
		$path = FiscoBridge_Documents::pdf_path( $order->get_id(), $document['number'] );

		if ( FiscoBridge_Documents::is_pdf_file( $path ) ) {
			return;
		}

		if ( ! FiscoBridge_Documents::is_allowed_receipt_url( $document['receipt_url'] ) ) {
			throw new RuntimeException( sprintf( 'Receipt host for document %s is not allowed.', esc_html( $document['number'] ) ) );
		}

		$response = wp_safe_remote_get(
			FiscoBridge_Documents::pdf_download_url( $document ),
			array(
				'timeout'             => 20,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_PDF_SIZE + 1,
				'headers'             => array( 'Accept' => 'application/pdf' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( esc_html( $response->get_error_message() ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = wp_remote_retrieve_body( $response );

		if ( 200 !== $status ) {
			throw new RuntimeException( sprintf( 'Receipt download returned HTTP %d.', absint( $status ) ) );
		}

		if ( strlen( $body ) > self::MAX_PDF_SIZE || 0 !== strpos( $body, '%PDF' ) ) {
			throw new RuntimeException( 'Receipt download is not a valid PDF.' );
		}

		if ( ! FiscoBridge_Documents::prepare_directory( $order->get_id() ) ) {
			throw new RuntimeException( 'Receipt directory could not be created.' );
		}

		if ( ! FiscoBridge_Documents::write_file( $path, $body ) ) {
			throw new RuntimeException( 'Receipt PDF could not be saved.' );
		}
	}

	private function handle_failure( WC_Order $order, $number ) {
		$attempts = FiscoBridge_Documents::increment_attempts( $order, $number );

		if ( $attempts < self::MAX_ATTEMPTS ) {
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + 5 * MINUTE_IN_SECONDS, self::ACTION_HOOK, array( $order->get_id(), $number ), self::ACTION_GROUP );
			}
			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: fiscal document number */
				__( 'FiscoBridge: could not deliver receipt %s to the customer.', 'fiscobridge-for-woocommerce' ),
				$number
			)
		);
	}
}
