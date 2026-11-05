<?php
/**
 * WooCommerce order and refund to FatooraBridge payloads.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Maps orders to invoices and refunds to credit notes.
 *
 * Amounts come from WooCommerce's stored line totals (excluding tax); the FatooraBridge API
 * computes VAT and totals itself. When the order's tax setup cannot produce a correct invoice
 * (unmapped tax class, VAT not charged on a standard-rated item, VAT charged on a zero-rated
 * item, rate mismatch) nothing is sent and a MappingError explains what to fix.
 */
final class OrderMapper {

	public const META_VAT_NUMBER = '_billing_fatoorabridge_vat_number';
	public const META_BUILDING   = '_billing_fatoorabridge_building_number';
	public const META_DISTRICT   = '_billing_fatoorabridge_district';
	public const META_REGION     = '_billing_fatoorabridge_region';

	/** Block checkout stores additional fields under this prefix. */
	private const BLOCK_PREFIX = '_wc_billing/fatoorabridge/';

	/** Allowed difference (percentage points) between WooCommerce's tax and the mapped rate. */
	private const RATE_TOLERANCE = 0.5;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param string   $siteId   Store id for references and idempotency keys.
	 */
	public function __construct( private Settings $settings, private string $siteId ) {}

	/**
	 * Invoice for an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{payload: array<string, mixed>, external_ref: string, idempotency_key: string}
	 * @throws MappingError When the order cannot become a correct invoice.
	 */
	public function invoice( $order ): array {
		$this->assertCurrency( $order->get_currency() );

		$vatNumber = $this->buyerVatNumber( $order );
		$issued    = $this->riyadhTime( $order->get_date_paid() ?? $order->get_date_created() );
		$completed = $order->get_date_completed();
		[ $lines, $allowances ] = $this->lines( $order, false );

		$payload = array_filter(
			array(
				'number'            => $this->number( $this->settings->numberPrefix() . $order->get_order_number() ),
				'kind'              => null !== $vatNumber ? 'standard' : 'simplified',
				'issue_date'        => $issued->format( 'Y-m-d' ),
				'issue_time'        => $issued->format( 'H:i:s' ),
				// BR-KSA-15: standard invoices carry the supply date; for a web order that is when it was completed, else issued.
				'supply_date'       => null !== $vatNumber ? ( null !== $completed ? $this->riyadhTime( $completed )->format( 'Y-m-d' ) : $issued->format( 'Y-m-d' ) ) : null,
				'currency'          => strtoupper( $order->get_currency() ),
				'payment'           => array( 'means_code' => $this->settings->paymentMeansFor( (string) $order->get_payment_method() ) ),
				'customer'          => $this->customer( $order, $vatNumber ),
				'lines'             => $lines,
				'allowance_charges' => $allowances,
				'external_ref'      => $this->orderRef( $order ),
				'metadata'          => array(
					'woocommerce_order_id' => (string) $order->get_id(),
					'woocommerce_order_number' => (string) $order->get_order_number(),
				),
			),
			static fn ( $value ) => null !== $value && array() !== $value
		);

		return $this->result( $payload, $this->orderRef( $order ), 'invoice' );
	}

	/**
	 * Credit note for a refund of an order whose invoice was issued through FatooraBridge.
	 *
	 * @param \WC_Order_Refund $refund            Refund.
	 * @param \WC_Order        $order             Refunded order.
	 * @param string           $originalInvoiceId FatooraBridge id of the order's invoice.
	 * @return array{payload: array<string, mixed>, external_ref: string, idempotency_key: string}
	 * @throws MappingError When the refund cannot become a correct credit note.
	 */
	public function creditNote( $refund, $order, string $originalInvoiceId ): array {
		$this->assertCurrency( $order->get_currency() );

		$issued = $this->riyadhTime( $refund->get_date_created() );
		[ $lines, $allowances ] = $this->lines( $refund, true );
		if ( array() === $lines ) {
			$lines = array( $this->amountOnlyRefundLine( $refund, $order ) );
		}

		$reason  = trim( (string) $refund->get_reason() );
		$ref     = 'woo:' . $this->siteId . ':refund:' . $refund->get_id();
		$payload = array_filter(
			array(
				'number'              => $this->number( $this->settings->creditNotePrefix() . $refund->get_id() ),
				'original_invoice_id' => $originalInvoiceId,
				'reason'              => '' !== $reason ? $reason : __( 'Refund', 'fatoorabridge-for-woocommerce' ),
				'issue_date'          => $issued->format( 'Y-m-d' ),
				'issue_time'          => $issued->format( 'H:i:s' ),
				'currency'            => strtoupper( $order->get_currency() ),
				'payment'             => array( 'means_code' => $this->settings->paymentMeansFor( (string) $order->get_payment_method() ) ),
				'lines'               => $lines,
				'allowance_charges'   => $allowances,
				'external_ref'        => $ref,
				'metadata'            => array(
					'woocommerce_order_id'  => (string) $order->get_id(),
					'woocommerce_refund_id' => (string) $refund->get_id(),
				),
			),
			static fn ( $value ) => null !== $value && array() !== $value
		);

		return $this->result( $payload, $ref, 'credit_note' );
	}

	/**
	 * Buyer VAT number from the classic or block checkout field (digits only), or null.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function buyerVatNumber( $order ): ?string {
		$value = (string) ( $order->get_meta( self::META_VAT_NUMBER ) ?: $order->get_meta( self::BLOCK_PREFIX . 'vat_number' ) );
		$value = preg_replace( '/\D+/', '', $value ) ?? '';

		return '' === $value ? null : $value;
	}

	/**
	 * External reference of an order's invoice.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function orderRef( $order ): string {
		return 'woo:' . $this->siteId . ':order:' . $order->get_id();
	}

	/**
	 * Product, shipping and fee lines; negative fees become document-level allowances.
	 *
	 * @param \WC_Abstract_Order $source Order or refund.
	 * @param bool               $refund Amounts are negative on refunds.
	 * @return array{0: list<array<string, string>>, 1: list<array<string, string>>}
	 */
	private function lines( $source, bool $refund ): array {
		$lines      = array();
		$allowances = array();

		foreach ( $source->get_items( 'line_item' ) as $item ) {
			$subtotal = abs( (float) $item->get_subtotal() );
			$total    = abs( (float) $item->get_total() );
			$tax      = abs( (float) $item->get_total_tax() );
			$quantity = abs( (float) $item->get_quantity() );
			if ( $refund && 0.0 === $total && 0.0 === $tax ) {
				continue; // Line listed on the refund with nothing refunded.
			}
			if ( 0.0 === $quantity ) {
				// Amount refunded without restocking a quantity: one unit of the refunded amount.
				$quantity = 1.0;
				$subtotal = $total;
			}

			$line = array_merge(
				array(
					'name'       => $this->text( $item->get_name() ),
					'quantity'   => $this->decimal( $quantity, 6 ),
					'unit_price' => $this->decimal( $subtotal / $quantity, 6 ),
				),
				$this->vat( (string) $item->get_tax_class(), $total, $tax, $item->get_name() )
			);
			$discount = round( $subtotal - $total, 2 );
			if ( $discount > 0 ) {
				$line['discount'] = $this->decimal( $discount, 2 );
			}
			$lines[] = $line;
		}

		foreach ( $source->get_items( 'shipping' ) as $item ) {
			$total = abs( (float) $item->get_total() );
			$tax   = abs( (float) $item->get_total_tax() );
			if ( 0.0 === $total && 0.0 === $tax ) {
				continue; // Free shipping adds nothing to the invoice.
			}
			$lines[] = array_merge(
				array(
					'name'       => $this->text( $item->get_name() ),
					'name_ar'    => 'الشحن',
					'quantity'   => '1',
					'unit_price' => $this->decimal( $total, 2 ),
				),
				$this->vat( $this->settings->shippingTaxClass(), $total, $tax, $item->get_name() )
			);
		}

		foreach ( $source->get_items( 'fee' ) as $item ) {
			$total = (float) $item->get_total();
			$tax   = (float) $item->get_total_tax();
			if ( $refund ) {
				$total = -$total;
				$tax   = -$tax;
			}
			if ( 0.0 === $total ) {
				continue;
			}
			$vat = $this->vat( (string) $item->get_tax_class(), abs( $total ), abs( $tax ), $item->get_name() );
			if ( $total > 0 ) {
				$lines[] = array_merge(
					array(
						'name'       => $this->text( $item->get_name() ),
						'quantity'   => '1',
						'unit_price' => $this->decimal( $total, 2 ),
					),
					$vat
				);
			} else {
				$allowances[] = array(
					'type'         => 'allowance',
					'amount'       => $this->decimal( -$total, 2 ),
					'vat_category' => $vat['vat_category'],
					'vat_rate'     => $vat['vat_rate'],
					'reason'       => $this->text( $item->get_name() ),
				);
			}
		}

		return array( $lines, $allowances );
	}

	/**
	 * A refund of an amount with no lines: one line at the order's single VAT treatment.
	 *
	 * @param \WC_Order_Refund $refund Refund.
	 * @param \WC_Order        $order  Order.
	 * @return array<string, string>
	 * @throws MappingError When the order mixes VAT treatments.
	 */
	private function amountOnlyRefundLine( $refund, $order ): array {
		$treatments = array();
		foreach ( array_merge( array_values( $order->get_items( 'line_item' ) ), array_values( $order->get_items( 'shipping' ) ) ) as $item ) {
			$class                = $item instanceof \WC_Order_Item_Shipping ? $this->settings->shippingTaxClass() : (string) $item->get_tax_class();
			$treatment            = $this->settings->vatFor( $class );
			$treatments[ wp_json_encode( $treatment ) ] = $treatment;
		}
		if ( 1 !== count( $treatments ) || null === reset( $treatments ) ) {
			throw new MappingError( __( 'This refund has no items and the order has more than one VAT treatment, so the VAT of the refunded amount is unknown. Refund by item instead.', 'fatoorabridge-for-woocommerce' ) );
		}

		$vat    = reset( $treatments );
		$amount = abs( (float) $refund->get_amount() );
		$net    = round( $amount / ( 1 + (float) $vat['rate'] / 100 ), 2 );

		return array_filter(
			array(
				'name'                  => __( 'Refund', 'fatoorabridge-for-woocommerce' ),
				'name_ar'               => 'مبلغ مسترد',
				'quantity'              => '1',
				'unit_price'            => $this->decimal( $net, 2 ),
				'vat_category'          => $vat['category'],
				'vat_rate'              => $vat['rate'],
				'exemption_reason_code' => $vat['exemption_code'] ?? null,
				'exemption_reason_text' => $vat['exemption_text'] ?? null,
			),
			static fn ( $value ) => null !== $value
		);
	}

	/**
	 * VAT fields for a line, checked against the tax WooCommerce actually charged.
	 *
	 * @param string $taxClass Tax class slug.
	 * @param float  $net      Line net amount.
	 * @param float  $tax      Tax charged on the line.
	 * @param string $name     Line name for messages.
	 * @return array<string, string>
	 * @throws MappingError When the charged tax contradicts the mapping.
	 */
	private function vat( string $taxClass, float $net, float $tax, string $name ): array {
		$vat = $this->settings->vatFor( $taxClass );
		if ( null === $vat ) {
			/* translators: 1: tax class, 2: line name */
			throw new MappingError( sprintf( __( 'The tax class "%1$s" (on "%2$s") has no VAT treatment yet. Map it in WooCommerce → Settings → FatooraBridge.', 'fatoorabridge-for-woocommerce' ), '' === $taxClass ? 'standard' : $taxClass, $name ) );
		}

		if ( 'S' === $vat['category'] && $net > 0 ) {
			if ( $tax <= 0 ) {
				/* translators: %s: line name */
				throw new MappingError( sprintf( __( 'No VAT was charged on "%s", but its tax class is mapped to the standard rate. Check the product tax status or the tax class mapping.', 'fatoorabridge-for-woocommerce' ), $name ) );
			}
			$charged = $tax / $net * 100;
			if ( abs( $charged - (float) $vat['rate'] ) > self::RATE_TOLERANCE ) {
				/* translators: 1: line name, 2: charged rate, 3: mapped rate */
				throw new MappingError( sprintf( __( 'WooCommerce charged %2$s%% VAT on "%1$s", but its tax class is mapped to %3$s%%. Correct the tax rate or the mapping.', 'fatoorabridge-for-woocommerce' ), $name, number_format( $charged, 2 ), $vat['rate'] ) );
			}
		} elseif ( 'S' !== $vat['category'] && $tax > 0.004 ) {
			/* translators: %s: line name */
			throw new MappingError( sprintf( __( 'VAT was charged on "%s", but its tax class is mapped to a zero-rated, exempt or out-of-scope category.', 'fatoorabridge-for-woocommerce' ), $name ) );
		}

		return array_filter(
			array(
				'vat_category'          => $vat['category'],
				'vat_rate'              => $vat['rate'],
				'exemption_reason_code' => $vat['exemption_code'] ?? null,
				'exemption_reason_text' => $vat['exemption_text'] ?? null,
			),
			static fn ( $value ) => null !== $value
		);
	}

	/**
	 * Buyer: name for simplified invoices (optional), full details for standard (B2B) ones.
	 *
	 * @param \WC_Order   $order     Order.
	 * @param string|null $vatNumber Buyer VAT number.
	 * @return array<string, mixed>|null
	 */
	private function customer( $order, ?string $vatNumber ): ?array {
		$person  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$company = trim( (string) $order->get_billing_company() );
		$name    = '' !== $company ? $company : $person;
		if ( null === $vatNumber ) {
			return '' === $name ? null : array( 'name' => $this->text( $name ) );
		}

		$meta = fn ( string $key, string $block ) => trim( (string) ( $order->get_meta( $key ) ?: $order->get_meta( self::BLOCK_PREFIX . $block ) ) );

		return array(
			'name'       => $this->text( '' !== $name ? $name : $vatNumber ),
			'vat_number' => $vatNumber,
			'address'    => array_filter(
				array(
					'street'            => $this->text( $order->get_billing_address_1() ),
					'building_number'   => $meta( self::META_BUILDING, 'building_number' ),
					'district'          => '' !== $meta( self::META_DISTRICT, 'district' ) ? $meta( self::META_DISTRICT, 'district' ) : $this->text( $order->get_billing_address_2() ),
					'city'              => $this->text( $order->get_billing_city() ),
					'postal_code'       => trim( (string) $order->get_billing_postcode() ),
					'country_subentity' => '' !== $meta( self::META_REGION, 'region' ) ? $meta( self::META_REGION, 'region' ) : trim( (string) $order->get_billing_state() ),
					'country_code'      => strtoupper( (string) $order->get_billing_country() ),
				),
				static fn ( $value ) => '' !== $value
			),
		);
	}

	/**
	 * Payload with its external reference and an idempotency key that changes when the payload
	 * changes (a corrected order is sent again; an unchanged retry is answered from the API's cache).
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @param string               $ref     External reference.
	 * @param string               $type    Document type.
	 * @return array{payload: array<string, mixed>, external_ref: string, idempotency_key: string}
	 */
	private function result( array $payload, string $ref, string $type ): array {
		return array(
			'payload'         => $payload,
			'external_ref'    => $ref,
			'idempotency_key' => $ref . ':' . $type . ':' . substr( hash( 'sha256', (string) wp_json_encode( $payload ) ), 0, 16 ),
		);
	}

	/**
	 * Only SAR is mapped; other currencies need an exchange rate the store does not provide.
	 *
	 * @param string $currency Order currency.
	 * @throws MappingError For other currencies.
	 */
	private function assertCurrency( string $currency ): void {
		if ( 'SAR' !== strtoupper( $currency ) ) {
			/* translators: %s: currency code */
			throw new MappingError( sprintf( __( 'Orders in %s need an exchange rate to SAR, which this plugin does not set yet. Only SAR orders are issued.', 'fatoorabridge-for-woocommerce' ), $currency ) );
		}
	}

	/**
	 * Date in Saudi time.
	 *
	 * @param \DateTimeInterface|null $date Date.
	 */
	private function riyadhTime( ?\DateTimeInterface $date ): \DateTimeImmutable {
		$date ??= new \DateTimeImmutable( 'now' );

		return \DateTimeImmutable::createFromInterface( $date )->setTimezone( new \DateTimeZone( 'Asia/Riyadh' ) );
	}

	/**
	 * Document number limited to the characters and length the API accepts.
	 *
	 * @param string $value Raw number.
	 */
	private function number( string $value ): string {
		$clean = preg_replace( '/[^A-Za-z0-9\-_\/.#]/', '-', $value ) ?? '';
		$clean = ltrim( $clean, '-_/.#' );

		return substr( '' === $clean ? 'WC' : $clean, 0, 64 );
	}

	/**
	 * Plain text without markup.
	 *
	 * @param string $value Text.
	 */
	private function text( string $value ): string {
		return trim( wp_strip_all_tags( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * Decimal string with up to $scale decimals (at least two for amounts).
	 *
	 * @param float $value Value.
	 * @param int   $scale Maximum decimals.
	 */
	private function decimal( float $value, int $scale ): string {
		$text = number_format( round( $value, $scale ), $scale, '.', '' );
		if ( $scale > 2 ) {
			$text = rtrim( rtrim( $text, '0' ), '.' );
		}

		return $text;
	}
}
