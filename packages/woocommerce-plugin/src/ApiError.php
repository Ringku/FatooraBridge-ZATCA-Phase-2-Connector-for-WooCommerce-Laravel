<?php
/**
 * API failure.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * A failed FatooraBridge API call: the error envelope (code, message, details, request id), or
 * status 0 for network failures.
 */
final class ApiError extends \RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param int                              $status    HTTP status (0: no response).
	 * @param string                           $errorCode API error code, e.g. INVALID_INVOICE.
	 * @param string                           $message   Message from the API.
	 * @param list<array<string, string|null>> $details   Per-field issues.
	 * @param string|null                      $requestId Request id to quote to support.
	 * @param int|null                         $retryAfter Seconds from Retry-After.
	 */
	public function __construct(
		public readonly int $status,
		public readonly string $errorCode,
		string $message,
		public readonly array $details = array(),
		public readonly ?string $requestId = null,
		public readonly ?int $retryAfter = null,
	) {
		parent::__construct( $message, $status );
	}

	/**
	 * Network failures, timeouts, rate limits, server errors and in-flight duplicates are worth retrying.
	 */
	public function isRetryable(): bool {
		return 0 === $this->status || 429 === $this->status || $this->status >= 500 || 'IDEMPOTENCY_IN_PROGRESS' === $this->errorCode;
	}
}
