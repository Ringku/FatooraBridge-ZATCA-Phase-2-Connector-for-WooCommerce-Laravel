<?php
/**
 * Business buyer fields at checkout.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Optional VAT number and national address parts (building number, district, region) for
 * business buyers, on the classic and the block checkout. An order with a VAT number gets a
 * standard tax invoice, which needs the buyer's Saudi address (XML Std v1.2 BR-KSA-10, BR-KSA-63).
 */
final class CheckoutFields {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( private Settings $settings ) {}

	/**
	 * Registers hooks when the setting is on.
	 */
	public function register(): void {
		if ( ! $this->settings->collectsB2bFields() ) {
			return;
		}
		add_filter( 'woocommerce_billing_fields', array( $this, 'classicFields' ) );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validateClassic' ), 10, 2 );
		add_action( 'woocommerce_init', array( $this, 'blockFields' ) );
	}

	/**
	 * The 13 administrative regions (value sent to the API => label).
	 *
	 * @return array<string, string>
	 */
	public static function regions(): array {
		return array(
			''                 => __( 'Select a region', 'fatoorabridge-for-woocommerce' ),
			'Riyadh'           => __( 'Riyadh', 'fatoorabridge-for-woocommerce' ),
			'Makkah'           => __( 'Makkah', 'fatoorabridge-for-woocommerce' ),
			'Madinah'          => __( 'Madinah', 'fatoorabridge-for-woocommerce' ),
			'Eastern Province' => __( 'Eastern Province', 'fatoorabridge-for-woocommerce' ),
			'Qassim'           => __( 'Qassim', 'fatoorabridge-for-woocommerce' ),
			'Asir'             => __( 'Asir', 'fatoorabridge-for-woocommerce' ),
			'Tabuk'            => __( 'Tabuk', 'fatoorabridge-for-woocommerce' ),
			'Hail'             => __( 'Hail', 'fatoorabridge-for-woocommerce' ),
			'Northern Borders' => __( 'Northern Borders', 'fatoorabridge-for-woocommerce' ),
			'Jazan'            => __( 'Jazan', 'fatoorabridge-for-woocommerce' ),
			'Najran'           => __( 'Najran', 'fatoorabridge-for-woocommerce' ),
			'Al Bahah'         => __( 'Al Bahah', 'fatoorabridge-for-woocommerce' ),
			'Al Jouf'          => __( 'Al Jouf', 'fatoorabridge-for-woocommerce' ),
		);
	}

	/**
	 * Classic checkout fields (stored by WooCommerce as _billing_fatoorabridge_* order meta).
	 *
	 * @param array<string, array<string, mixed>> $fields Billing fields.
	 * @return array<string, array<string, mixed>>
	 */
	public function classicFields( $fields ) {
		$fields['billing_fatoorabridge_vat_number']      = array(
			'label'       => __( 'VAT number (businesses)', 'fatoorabridge-for-woocommerce' ),
			'description' => __( 'For a tax invoice in your company name. 15 digits, starting and ending with 3.', 'fatoorabridge-for-woocommerce' ),
			'required'    => false,
			'class'       => array( 'form-row-wide' ),
			'priority'    => 35,
			'custom_attributes' => array(
				'inputmode' => 'numeric',
				'dir'       => 'ltr',
				'maxlength' => '15',
			),
		);
		$fields['billing_fatoorabridge_building_number'] = array(
			'label'    => __( 'Building number', 'fatoorabridge-for-woocommerce' ),
			'required' => false,
			'class'    => array( 'form-row-first' ),
			'priority' => 55,
			'custom_attributes' => array(
				'inputmode' => 'numeric',
				'dir'       => 'ltr',
				'maxlength' => '4',
			),
		);
		$fields['billing_fatoorabridge_district']        = array(
			'label'    => __( 'District', 'fatoorabridge-for-woocommerce' ),
			'required' => false,
			'class'    => array( 'form-row-last' ),
			'priority' => 56,
		);
		$fields['billing_fatoorabridge_region']          = array(
			'type'     => 'select',
			'label'    => __( 'Region', 'fatoorabridge-for-woocommerce' ),
			'required' => false,
			'class'    => array( 'form-row-wide' ),
			'options'  => self::regions(),
			'priority' => 85,
		);

		return $fields;
	}

	/**
	 * Classic checkout: the VAT number format, and the address a standard invoice needs.
	 *
	 * @param array<string, mixed> $data   Posted checkout data.
	 * @param \WP_Error            $errors Errors.
	 */
	public function validateClassic( $data, $errors ): void {
		$vat = preg_replace( '/\D+/', '', (string) ( $data['billing_fatoorabridge_vat_number'] ?? '' ) ) ?? '';
		if ( '' === $vat ) {
			return;
		}
		foreach ( $this->problems( $vat, (string) ( $data['billing_country'] ?? '' ), (string) ( $data['billing_fatoorabridge_building_number'] ?? '' ), (string) ( $data['billing_fatoorabridge_district'] ?? '' ), (string) ( $data['billing_fatoorabridge_region'] ?? '' ) ) as $code => $message ) {
			$errors->add( 'fatoorabridge_' . $code, $message );
		}
	}

	/**
	 * Problems with business buyer data.
	 *
	 * @param string $vat      VAT number (digits).
	 * @param string $country  Billing country.
	 * @param string $building Building number.
	 * @param string $district District.
	 * @param string $region   Region.
	 * @return array<string, string>
	 */
	public function problems( string $vat, string $country, string $building, string $district, string $region ): array {
		$problems = array();
		if ( ! preg_match( '/^3\d{13}3$/', $vat ) ) {
			$problems['vat'] = __( 'The VAT number must have 15 digits and start and end with 3.', 'fatoorabridge-for-woocommerce' );
		}
		if ( 'SA' === strtoupper( $country ) ) {
			if ( ! preg_match( '/^\d{4}$/', trim( $building ) ) ) {
				$problems['building'] = __( 'A tax invoice needs the 4-digit building number of your national address.', 'fatoorabridge-for-woocommerce' );
			}
			if ( '' === trim( $district ) ) {
				$problems['district'] = __( 'A tax invoice needs the district of your national address.', 'fatoorabridge-for-woocommerce' );
			}
			if ( ! array_key_exists( $region, self::regions() ) || '' === $region ) {
				$problems['region'] = __( 'A tax invoice needs the region of your national address.', 'fatoorabridge-for-woocommerce' );
			}
		}

		return $problems;
	}

	/**
	 * Block checkout fields (stored as _wc_billing/fatoorabridge/* order meta).
	 */
	public function blockFields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'                => 'fatoorabridge/vat_number',
				'label'             => __( 'VAT number (businesses)', 'fatoorabridge-for-woocommerce' ),
				'optionalLabel'     => __( 'VAT number (businesses, optional)', 'fatoorabridge-for-woocommerce' ),
				'location'          => 'address',
				'type'              => 'text',
				'required'          => false,
				'attributes'        => array(
					'inputmode' => 'numeric',
					'maxLength' => 15,
				),
				'sanitize_callback' => static fn ( $value ) => preg_replace( '/\D+/', '', (string) $value ),
				'validate_callback' => static function ( $value ) {
					if ( '' !== (string) $value && ! preg_match( '/^3\d{13}3$/', (string) $value ) ) {
						return new \WP_Error( 'fatoorabridge_vat', __( 'The VAT number must have 15 digits and start and end with 3.', 'fatoorabridge-for-woocommerce' ) );
					}

					return true;
				},
			)
		);
		woocommerce_register_additional_checkout_field(
			array(
				'id'                => 'fatoorabridge/building_number',
				'label'             => __( 'Building number', 'fatoorabridge-for-woocommerce' ),
				'optionalLabel'     => __( 'Building number (optional)', 'fatoorabridge-for-woocommerce' ),
				'location'          => 'address',
				'type'              => 'text',
				'required'          => false,
				'attributes'        => array(
					'inputmode' => 'numeric',
					'maxLength' => 4,
				),
				'validate_callback' => static function ( $value ) {
					if ( '' !== (string) $value && ! preg_match( '/^\d{4}$/', (string) $value ) ) {
						return new \WP_Error( 'fatoorabridge_building', __( 'The building number has 4 digits.', 'fatoorabridge-for-woocommerce' ) );
					}

					return true;
				},
			)
		);
		woocommerce_register_additional_checkout_field(
			array(
				'id'            => 'fatoorabridge/district',
				'label'         => __( 'District', 'fatoorabridge-for-woocommerce' ),
				'optionalLabel' => __( 'District (optional)', 'fatoorabridge-for-woocommerce' ),
				'location'      => 'address',
				'type'          => 'text',
				'required'      => false,
			)
		);
		$options = array();
		foreach ( self::regions() as $value => $label ) {
			if ( '' !== $value ) {
				$options[] = array(
					'value' => $value,
					'label' => $label,
				);
			}
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'            => 'fatoorabridge/region',
				'label'         => __( 'Region', 'fatoorabridge-for-woocommerce' ),
				'optionalLabel' => __( 'Region (optional)', 'fatoorabridge-for-woocommerce' ),
				'location'      => 'address',
				'type'          => 'select',
				'required'      => false,
				'options'       => $options,
			)
		);
	}
}
