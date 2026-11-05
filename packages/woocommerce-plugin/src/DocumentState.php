<?php
/**
 * FatooraBridge state stored on an order or refund.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the document state kept in order/refund meta (HPOS-safe: only WC CRUD).
 */
final class DocumentState {

	public const META_ID       = '_fatoorabridge_id';
	public const META_STATUS   = '_fatoorabridge_status';
	public const META_NUMBER   = '_fatoorabridge_number';
	public const META_MESSAGE  = '_fatoorabridge_message';
	public const META_ISSUES   = '_fatoorabridge_issues';
	public const META_ATTEMPTS = '_fatoorabridge_attempts';
	public const META_QR       = '_fatoorabridge_qr';
	public const META_ENV      = '_fatoorabridge_environment';

	/** Plugin-side states next to the API's document statuses. */
	public const SENDING         = 'SENDING';
	public const NEEDS_ATTENTION = 'NEEDS_ATTENTION';

	/** Accepted by ZATCA. */
	public const FINAL = array( 'REPORTED', 'REPORTED_WITH_WARNINGS', 'CLEARED', 'CLEARED_WITH_WARNINGS' );

	/** Still moving on the FatooraBridge side: worth checking again. */
	public const IN_PROGRESS = array( 'QUEUED', 'SIGNED', 'SUBMITTED', 'RETRYING', 'PARTIALLY_PROCESSED' );

	/**
	 * Constructor.
	 *
	 * @param \WC_Abstract_Order $object Order or refund.
	 */
	public function __construct( private $object ) {}

	/**
	 * FatooraBridge document id.
	 */
	public function id(): ?string {
		$id = (string) $this->object->get_meta( self::META_ID );

		return '' === $id ? null : $id;
	}

	/**
	 * Current status (API status or plugin state), or null when nothing was sent.
	 */
	public function status(): ?string {
		$status = (string) $this->object->get_meta( self::META_STATUS );

		return '' === $status ? null : $status;
	}

	/**
	 * Document number.
	 */
	public function number(): ?string {
		$number = (string) $this->object->get_meta( self::META_NUMBER );

		return '' === $number ? null : $number;
	}

	/**
	 * Explanation shown to the merchant (mapping or API error).
	 */
	public function message(): ?string {
		$message = (string) $this->object->get_meta( self::META_MESSAGE );

		return '' === $message ? null : $message;
	}

	/**
	 * Validation issues: code, message, solution.
	 *
	 * @return list<array<string, string|null>>
	 */
	public function issues(): array {
		$issues = json_decode( (string) $this->object->get_meta( self::META_ISSUES ), true );

		return is_array( $issues ) ? $issues : array();
	}

	/**
	 * Cached QR code SVG (base64), stored once the document is final.
	 */
	public function qrSvg(): ?string {
		$svg = (string) $this->object->get_meta( self::META_QR );

		return '' === $svg ? null : $svg;
	}

	/**
	 * Failed sending attempts in a row.
	 */
	public function attempts(): int {
		return (int) $this->object->get_meta( self::META_ATTEMPTS );
	}

	/**
	 * Whether ZATCA accepted the document.
	 */
	public function isFinal(): bool {
		return in_array( $this->status(), self::FINAL, true );
	}

	/**
	 * Whether the document is still being processed.
	 */
	public function isInProgress(): bool {
		return in_array( $this->status(), self::IN_PROGRESS, true ) || self::SENDING === $this->status();
	}

	/**
	 * Saves fields (null removes) and returns whether the status changed.
	 *
	 * @param array<string, mixed> $fields Meta key => value.
	 */
	public function save( array $fields ): bool {
		$before = $this->status();
		foreach ( $fields as $key => $value ) {
			if ( null === $value ) {
				$this->object->delete_meta_data( $key );
			} else {
				$this->object->update_meta_data( $key, is_array( $value ) ? wp_json_encode( $value ) : (string) $value );
			}
		}
		$this->object->save();

		return $before !== $this->status();
	}
}
