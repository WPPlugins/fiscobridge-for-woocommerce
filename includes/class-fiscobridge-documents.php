<?php
defined( 'ABSPATH' ) || exit;

class FiscoBridge_Documents {

	const META_DOCUMENTS = '_fiscobridge_documents';
	const META_DELIVERED = '_fiscobridge_delivered';
	const META_ATTEMPTS  = '_fiscobridge_attempts';
	const DEFAULT_HOST   = 'pos.fiscobridge.com';
	const NOTIFY_PLUGIN  = 'plugin';

	public static function for_order( WC_Order $order ) {
		$raw = $order->get_meta( self::META_DOCUMENTS, true );

		if ( is_string( $raw ) && '' !== $raw ) {
			$raw = json_decode( $raw, true );
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$documents = array();

		foreach ( $raw as $entry ) {
			$document = self::normalize( $entry );
			if ( null !== $document ) {
				$documents[] = $document;
			}
		}

		return $documents;
	}

	public static function find( WC_Order $order, $number ) {
		foreach ( self::for_order( $order ) as $document ) {
			if ( $document['number'] === (string) $number ) {
				return $document;
			}
		}

		return null;
	}

	public static function is_for_plugin( array $document ) {
		return self::NOTIFY_PLUGIN === $document['notify'] && ! $document['training'];
	}

	public static function is_delivered( WC_Order $order, $number ) {
		$legacy = $order->get_meta( self::META_DELIVERED, true );

		if ( is_array( $legacy ) && in_array( (string) $number, array_map( 'strval', $legacy ), true ) ) {
			return true;
		}

		return '' !== (string) $order->get_meta( self::delivered_key( $number ), true );
	}

	public static function mark_delivered( WC_Order $order, array $numbers ) {
		foreach ( $numbers as $number ) {
			$order->update_meta_data( self::delivered_key( $number ), time() );
		}

		$order->save_meta_data();
	}

	public static function unmark_delivered( WC_Order $order, $number ) {
		$order->delete_meta_data( self::delivered_key( $number ) );
		$order->save_meta_data();
	}

	public static function attempts( WC_Order $order, $number ) {
		return absint( $order->get_meta( self::attempts_key( $number ), true ) );
	}

	public static function increment_attempts( WC_Order $order, $number ) {
		$attempts = self::attempts( $order, $number ) + 1;

		$order->update_meta_data( self::attempts_key( $number ), $attempts );
		$order->save_meta_data();

		return $attempts;
	}

	private static function delivered_key( $number ) {
		return self::META_DELIVERED . '_' . md5( (string) $number );
	}

	private static function attempts_key( $number ) {
		return self::META_ATTEMPTS . '_' . md5( (string) $number );
	}

	public static function allowed_hosts() {
		$hosts = apply_filters( 'fiscobridge_allowed_receipt_hosts', array( self::DEFAULT_HOST ) );

		if ( ! is_array( $hosts ) ) {
			$hosts = array( self::DEFAULT_HOST );
		}

		return array_map( 'strtolower', array_filter( array_map( 'strval', $hosts ) ) );
	}

	public static function is_allowed_receipt_url( $url ) {
		$parts = wp_parse_url( (string) $url );

		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );

		if ( ! in_array( $host, self::allowed_hosts(), true ) ) {
			return false;
		}

		if ( 'https' === $scheme ) {
			return true;
		}

		return 'http' === $scheme && self::DEFAULT_HOST !== $host;
	}

	public static function pdf_download_url( array $document ) {
		return untrailingslashit( $document['receipt_url'] ) . '/download?format=a4';
	}

	public static function receipts_root() {
		$uploads = wp_upload_dir( null, false );

		return trailingslashit( $uploads['basedir'] ) . 'fiscobridge-receipts';
	}

	public static function display_file_name( $number ) {
		$file_name = sanitize_file_name( (string) $number );

		if ( '' === $file_name ) {
			$file_name = md5( (string) $number );
		}

		return $file_name . '.pdf';
	}

	public static function pdf_path( $order_id, $number ) {
		$file_name = substr( self::display_file_name( $number ), 0, -4 );

		return self::receipts_root() . '/' . absint( $order_id ) . '/' . $file_name . '-' . wp_hash( absint( $order_id ) . '|' . $number ) . '.pdf';
	}

	public static function prepare_directory( $order_id ) {
		$root      = self::receipts_root();
		$order_dir = $root . '/' . absint( $order_id );

		if ( ! wp_mkdir_p( $order_dir ) ) {
			return false;
		}

		self::write_if_missing( $root . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n" );
		self::write_if_missing( $root . '/web.config', '<?xml version="1.0" encoding="UTF-8"?><configuration><system.webServer><security><authorization><remove users="*" roles="" verbs="" /><add accessType="Deny" users="*" /></authorization></security></system.webServer></configuration>' );
		self::write_if_missing( $root . '/index.html', '' );
		self::write_if_missing( $order_dir . '/index.html', '' );

		return true;
	}

	public static function is_pdf_file( $path ) {
		return is_readable( $path ) && 0 === strpos( (string) self::filesystem()->get_contents( $path ), '%PDF' );
	}

	public static function write_file( $path, $contents ) {
		return self::filesystem()->put_contents( $path, $contents, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
	}

	private static function filesystem() {
		static $filesystem = null;

		if ( null === $filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';

			$filesystem = new WP_Filesystem_Direct( null );
		}

		return $filesystem;
	}

	private static function write_if_missing( $path, $contents ) {
		if ( ! file_exists( $path ) ) {
			self::write_file( $path, $contents );
		}
	}

	private static function normalize( $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['number'] ) || ! is_scalar( $entry['number'] ) ) {
			return null;
		}

		$number = trim( (string) $entry['number'] );

		if ( '' === $number ) {
			return null;
		}

		$kind      = ( isset( $entry['kind'] ) && 'refund' === $entry['kind'] ) ? 'refund' : 'sale';
		$refund_id = ( isset( $entry['refund_id'] ) && is_numeric( $entry['refund_id'] ) ) ? (int) $entry['refund_id'] : null;

		return array(
			'kind'             => $kind,
			'number'           => $number,
			'verification_url' => isset( $entry['verification_url'] ) ? esc_url_raw( (string) $entry['verification_url'] ) : '',
			'receipt_url'      => isset( $entry['receipt_url'] ) ? esc_url_raw( (string) $entry['receipt_url'] ) : '',
			'training'         => isset( $entry['training'] ) && filter_var( $entry['training'], FILTER_VALIDATE_BOOLEAN ),
			'refund_id'        => $refund_id,
			'notify'           => ( isset( $entry['notify'] ) && is_string( $entry['notify'] ) ) ? $entry['notify'] : '',
		);
	}
}
