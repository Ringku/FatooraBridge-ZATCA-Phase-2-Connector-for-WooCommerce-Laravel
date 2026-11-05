<?php
/**
 * Status texts.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Merchant-facing labels and tones for document statuses, in ZATCA's own terms
 * (reported = إبلاغ, cleared = اعتماد).
 */
final class StatusLabels {

	/**
	 * Label of a status.
	 *
	 * @param string|null $status API status or plugin state.
	 */
	public static function label( ?string $status ): string {
		return match ( $status ) {
			null                     => __( 'Not issued', 'fatoorabridge-for-woocommerce' ),
			DocumentState::SENDING   => __( 'Sending', 'fatoorabridge-for-woocommerce' ),
			DocumentState::NEEDS_ATTENTION => __( 'Needs attention', 'fatoorabridge-for-woocommerce' ),
			'QUEUED'                 => __( 'Queued', 'fatoorabridge-for-woocommerce' ),
			'VALIDATION_FAILED'      => __( 'Failed validation', 'fatoorabridge-for-woocommerce' ),
			'SIGNED'                 => __( 'Signed', 'fatoorabridge-for-woocommerce' ),
			'SUBMITTED'              => __( 'Sent to ZATCA', 'fatoorabridge-for-woocommerce' ),
			'REPORTED'               => __( 'Reported', 'fatoorabridge-for-woocommerce' ),
			'REPORTED_WITH_WARNINGS' => __( 'Reported with warnings', 'fatoorabridge-for-woocommerce' ),
			'CLEARED'                => __( 'Cleared', 'fatoorabridge-for-woocommerce' ),
			'CLEARED_WITH_WARNINGS'  => __( 'Cleared with warnings', 'fatoorabridge-for-woocommerce' ),
			'REJECTED'               => __( 'Rejected by ZATCA', 'fatoorabridge-for-woocommerce' ),
			'RETRYING'               => __( 'Retrying', 'fatoorabridge-for-woocommerce' ),
			'FAILED'                 => __( 'Sending failed', 'fatoorabridge-for-woocommerce' ),
			'CANCELLED'              => __( 'Cancelled', 'fatoorabridge-for-woocommerce' ),
			default                  => (string) $status,
		};
	}

	/**
	 * Tone for badges: ok, warn, bad, neutral.
	 *
	 * @param string|null $status Status.
	 */
	public static function tone( ?string $status ): string {
		return match ( true ) {
			in_array( $status, array( 'REPORTED', 'CLEARED' ), true ) => 'ok',
			in_array( $status, array( 'REPORTED_WITH_WARNINGS', 'CLEARED_WITH_WARNINGS', 'RETRYING', DocumentState::SENDING, 'QUEUED', 'SIGNED', 'SUBMITTED' ), true ) => 'warn',
			in_array( $status, array( 'VALIDATION_FAILED', 'REJECTED', 'FAILED', DocumentState::NEEDS_ATTENTION ), true ) => 'bad',
			default => 'neutral',
		};
	}
}
