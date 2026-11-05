<?php
/**
 * Plugin settings.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Typed access to the plugin options. The API key is stored sealed (SecretBox) in its own
 * option and is never sent to the browser.
 */
final class Settings {

	public const OPTION         = 'fatoorabridge_settings';
	public const KEY_OPTION     = 'fatoorabridge_api_key';
	public const SITE_ID_OPTION = 'fatoorabridge_site_id';

	/** Payment means codes accepted by ZATCA (UNTDID 4461 subset, XML Std v1.2 BR-KSA-16). */
	public const PAYMENT_MEANS = array( '1', '10', '30', '42', '48' );

	/** VAT categories (XML Std v1.2 §11.2.4). */
	public const VAT_CATEGORIES = array( 'S', 'Z', 'E', 'O' );

	/**
	 * Saved option values.
	 *
	 * @var array<string, mixed>
	 */
	private array $values;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed>|null $values    Option values (defaults to the stored option).
	 * @param SecretBox|null            $secrets   Decrypts the API key.
	 * @param string|null               $sealedKey Sealed API key (defaults to the stored option).
	 */
	public function __construct( ?array $values = null, private ?SecretBox $secrets = null, private ?string $sealedKey = null ) {
		$stored       = $values ?? get_option( self::OPTION, array() );
		$this->values = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Default values.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'api_base_url'          => '',
			'mode'                  => 'auto',
			'trigger_statuses'      => array( 'processing', 'completed' ),
			'number_prefix'         => 'WC-',
			'credit_note_prefix'    => 'WC-CN-',
			'default_payment_means' => '48',
			'payment_means'         => array(
				'cod'  => '10',
				'bacs' => '30',
			),
			'b2b_fields'            => 'yes',
			'tax_map'               => array(
				'' => array(
					'category' => 'S',
					'rate'     => '15',
				),
			),
			'shipping_tax_class'    => '',
		);
	}

	/**
	 * Raw value.
	 *
	 * @param string $key Option key.
	 */
	public function get( string $key ): mixed {
		return $this->values[ $key ] ?? null;
	}

	/**
	 * Base URL of the FatooraBridge API, without a trailing slash.
	 */
	public function apiBaseUrl(): string {
		return rtrim( (string) $this->values['api_base_url'], '/' );
	}

	/**
	 * Decrypted API key, or null when none is stored or it cannot be decrypted.
	 */
	public function apiKey(): ?string {
		$sealed = $this->sealedKey ?? (string) get_option( self::KEY_OPTION, '' );
		if ( '' === $sealed ) {
			return null;
		}

		return ( $this->secrets ?? new SecretBox() )->open( $sealed );
	}

	/**
	 * Whether the plugin can talk to the API.
	 */
	public function isConnected(): bool {
		return '' !== $this->apiBaseUrl() && null !== $this->apiKey();
	}

	/**
	 * Issue automatically on the trigger statuses, or only by hand.
	 */
	public function isAutomatic(): bool {
		return 'auto' === $this->values['mode'];
	}

	/**
	 * Order statuses (without "wc-") that issue the invoice.
	 *
	 * @return list<string>
	 */
	public function triggerStatuses(): array {
		return array_values( array_map( static fn ( $status ) => preg_replace( '/^wc-/', '', (string) $status ), (array) $this->values['trigger_statuses'] ) );
	}

	/**
	 * Invoice number prefix.
	 */
	public function numberPrefix(): string {
		return (string) $this->values['number_prefix'];
	}

	/**
	 * Credit note number prefix.
	 */
	public function creditNotePrefix(): string {
		return (string) $this->values['credit_note_prefix'];
	}

	/**
	 * Payment means code for a payment gateway id.
	 *
	 * @param string $gateway Gateway id, e.g. "cod".
	 */
	public function paymentMeansFor( string $gateway ): string {
		$map  = (array) $this->values['payment_means'];
		$code = (string) ( $map[ $gateway ] ?? $this->values['default_payment_means'] );

		return in_array( $code, self::PAYMENT_MEANS, true ) ? $code : '1';
	}

	/**
	 * Whether checkout collects the buyer VAT number and national address (B2B).
	 */
	public function collectsB2bFields(): bool {
		return 'yes' === $this->values['b2b_fields'];
	}

	/**
	 * VAT treatment of a WooCommerce tax class, or null when it is not mapped.
	 *
	 * @param string $taxClass Tax class slug ('' is the standard class).
	 * @return array{category: string, rate: string, exemption_code?: string, exemption_text?: string}|null
	 */
	public function vatFor( string $taxClass ): ?array {
		$map   = (array) $this->values['tax_map'];
		$entry = $map[ $taxClass ] ?? null;
		if ( ! is_array( $entry ) || ! in_array( $entry['category'] ?? '', self::VAT_CATEGORIES, true ) ) {
			return null;
		}

		return array_filter(
			array(
				'category'       => (string) $entry['category'],
				'rate'           => (string) ( $entry['rate'] ?? ( 'S' === $entry['category'] ? '15' : '0' ) ),
				'exemption_code' => isset( $entry['exemption_code'] ) && '' !== $entry['exemption_code'] ? (string) $entry['exemption_code'] : null,
				'exemption_text' => isset( $entry['exemption_text'] ) && '' !== $entry['exemption_text'] ? (string) $entry['exemption_text'] : null,
			),
			static fn ( $value ) => null !== $value
		);
	}

	/**
	 * Tax class whose VAT treatment applies to shipping lines.
	 */
	public function shippingTaxClass(): string {
		return (string) $this->values['shipping_tax_class'];
	}

	/**
	 * Stable id of this store, used in idempotency keys and external references.
	 */
	public static function siteId(): string {
		$id = (string) get_option( self::SITE_ID_OPTION, '' );
		if ( '' === $id ) {
			$id = wp_generate_uuid4();
			update_option( self::SITE_ID_OPTION, $id, false );
		}

		return $id;
	}
}
