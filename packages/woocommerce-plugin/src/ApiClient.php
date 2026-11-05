<?php
/**
 * FatooraBridge API client.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Thin client for /api/v1 over wp_remote_request. No XML, signing or ZATCA calls happen in
 * WordPress: the plugin sends order data and reads results.
 */
class ApiClient {

	/** Path segment per document type. */
	private const PATHS = array(
		'invoice'     => 'invoices',
		'credit_note' => 'credit-notes',
		'debit_note'  => 'debit-notes',
	);

	/**
	 * Constructor.
	 *
	 * @param string $baseUrl API base URL.
	 * @param string $apiKey  API key (Bearer token).
	 * @param int    $timeout Seconds.
	 */
	public function __construct( private string $baseUrl, private string $apiKey, private int $timeout = 20 ) {}

	/**
	 * Client from the saved settings, or null when not connected.
	 *
	 * @param Settings $settings Settings.
	 */
	public static function fromSettings( Settings $settings ): ?self {
		$key = $settings->apiKey();

		return '' !== $settings->apiBaseUrl() && null !== $key ? new self( $settings->apiBaseUrl(), $key ) : null;
	}

	/**
	 * Connection test: organization, environment and scopes of the key.
	 *
	 * @return array<string, mixed>
	 */
	public function ping(): array {
		return $this->json( 'GET', '/api/v1/ping' );
	}

	/**
	 * Creates an invoice, credit note or debit note (202: processed asynchronously).
	 *
	 * @param string               $type           invoice | credit_note | debit_note.
	 * @param array<string, mixed> $payload        Request body.
	 * @param string               $idempotencyKey Idempotency-Key header.
	 * @return array<string, mixed>
	 */
	public function create( string $type, array $payload, string $idempotencyKey ): array {
		return $this->json( 'POST', '/api/v1/' . self::PATHS[ $type ], $payload, array( 'Idempotency-Key' => $idempotencyKey ) );
	}

	/**
	 * One document.
	 *
	 * @param string $type Document type.
	 * @param string $id   Document id.
	 * @return array<string, mixed>
	 */
	public function get( string $type, string $id ): array {
		return $this->json( 'GET', '/api/v1/' . self::PATHS[ $type ] . '/' . rawurlencode( $id ) );
	}

	/**
	 * The document created earlier for an external reference, if any.
	 *
	 * @param string $type        Document type.
	 * @param string $externalRef External reference.
	 * @return array<string, mixed>|null
	 */
	public function findByExternalRef( string $type, string $externalRef ): ?array {
		$query = http_build_query(
			array(
				'filter' => array( 'external_ref' => $externalRef ),
				'limit'  => 1,
			)
		);
		$page  = $this->json( 'GET', '/api/v1/' . self::PATHS[ $type ] . '?' . $query );

		return $page[0] ?? null;
	}

	/**
	 * Latest validation results per layer.
	 *
	 * @param string $type Document type.
	 * @param string $id   Document id.
	 * @return array<string, mixed>
	 */
	public function validation( string $type, string $id ): array {
		return $this->json( 'GET', '/api/v1/' . self::PATHS[ $type ] . '/' . rawurlencode( $id ) . '/validation' );
	}

	/**
	 * Asks for a new submission round of a failed document.
	 *
	 * @param string $type Document type.
	 * @param string $id   Document id.
	 * @return array<string, mixed>
	 */
	public function retry( string $type, string $id ): array {
		return $this->json( 'POST', '/api/v1/' . self::PATHS[ $type ] . '/' . rawurlencode( $id ) . '/retry', array(), array( 'Idempotency-Key' => 'retry:' . $id . ':' . gmdate( 'YmdHi' ) ) );
	}

	/**
	 * A document file: pdf, xml or qr.svg.
	 *
	 * @param string $type Document type.
	 * @param string $id   Document id.
	 * @param string $file pdf | xml | qr.svg.
	 * @return array{body: string, content_type: string, filename: string|null}
	 */
	public function file( string $type, string $id, string $file ): array {
		$response = $this->send( 'GET', '/api/v1/' . self::PATHS[ $type ] . '/' . rawurlencode( $id ) . '/' . $file );
		$this->throwIfFailed( $response );
		$disposition = (string) wp_remote_retrieve_header( $response, 'content-disposition' );

		return array(
			'body'         => (string) wp_remote_retrieve_body( $response ),
			'content_type' => (string) wp_remote_retrieve_header( $response, 'content-type' ),
			'filename'     => preg_match( '/filename="?([^";]+)"?/', $disposition, $m ) ? $m[1] : null,
		);
	}

	/**
	 * Sends a request and unwraps the success envelope.
	 *
	 * @param string               $method  HTTP method.
	 * @param string               $path    Path below the base URL.
	 * @param array<string, mixed> $body    JSON body.
	 * @param array<string, string> $headers Extra headers.
	 * @return array<mixed>
	 */
	private function json( string $method, string $path, array $body = array(), array $headers = array() ): array {
		$response = $this->send( $method, $path, $body, $headers );
		$this->throwIfFailed( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return is_array( $decoded['data'] ?? null ) ? $decoded['data'] : array();
	}

	/**
	 * Raw request.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $path    Path.
	 * @param array<string, mixed>  $body    JSON body.
	 * @param array<string, string> $headers Extra headers.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function send( string $method, string $path, array $body = array(), array $headers = array() ): mixed {
		$args = array(
			'method'      => $method,
			'timeout'     => $this->timeout,
			'redirection' => 0,
			'headers'     => array_merge(
				array(
					'Authorization'   => 'Bearer ' . $this->apiKey,
					'Accept'          => 'application/json',
					'Accept-Language' => str_starts_with( (string) get_locale(), 'ar' ) ? 'ar' : 'en',
					'User-Agent'      => 'FatooraBridge-WooCommerce/' . ( defined( 'FATOORABRIDGE_WC_VERSION' ) ? FATOORABRIDGE_WC_VERSION : 'dev' ),
				),
				$headers
			),
		);
		if ( 'GET' !== $method ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( (object) $body );
		}

		return wp_remote_request( rtrim( $this->baseUrl, '/' ) . $path, $args );
	}

	/**
	 * Turns WP errors and error envelopes into ApiError.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response.
	 * @throws ApiError On failure.
	 */
	private function throwIfFailed( mixed $response ): void {
		if ( is_wp_error( $response ) ) {
			throw new ApiError( 0, 'NETWORK_ERROR', $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 200 && $status < 300 ) {
			return;
		}

		$decoded    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$error      = is_array( $decoded['error'] ?? null ) ? $decoded['error'] : array();
		$retryAfter = wp_remote_retrieve_header( $response, 'retry-after' );

		throw new ApiError(
			$status,
			(string) ( $error['code'] ?? 'HTTP_' . $status ),
			(string) ( $error['message'] ?? 'The FatooraBridge API answered HTTP ' . $status . '.' ),
			is_array( $error['details'] ?? null ) ? $error['details'] : array(),
			isset( $decoded['request_id'] ) ? (string) $decoded['request_id'] : null,
			is_numeric( $retryAfter ) ? (int) $retryAfter : null,
		);
	}
}
