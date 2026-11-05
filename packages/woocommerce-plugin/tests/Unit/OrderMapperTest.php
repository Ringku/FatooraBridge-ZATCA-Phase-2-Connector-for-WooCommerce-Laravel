<?php

namespace FatooraBridge\WooCommerce\Tests\Unit;

use FatooraBridge\WooCommerce\MappingError;
use FatooraBridge\WooCommerce\OrderMapper;
use FatooraBridge\WooCommerce\Settings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Order_Refund;
use WpStub;

final class OrderMapperTest extends TestCase {

	private const SITE = 'site-1';

	protected function setUp(): void {
		WpStub::reset();
	}

	#[Test]
	public function a_consumer_order_becomes_a_simplified_invoice_in_saudi_time(): void {
		$order = $this->order( array( 'paid' => '2026-11-01T21:30:00Z' ) );
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'قهوة <b>عربية</b>', 'qty' => 2, 'subtotal' => '100.00', 'total' => '100.00', 'tax' => '15.00' ) );

		$result  = $this->mapper()->invoice( $order );
		$payload = $result['payload'];

		$this->assertSame( 'WC-1001', $payload['number'] );
		$this->assertSame( 'simplified', $payload['kind'] );
		$this->assertSame( '2026-11-02', $payload['issue_date'], '21:30 UTC is the next day in Riyadh' );
		$this->assertSame( '00:30:00', $payload['issue_time'] );
		$this->assertArrayNotHasKey( 'supply_date', $payload );
		$this->assertSame( 'SAR', $payload['currency'] );
		$this->assertSame( array( 'means_code' => '10' ), $payload['payment'] );
		$this->assertSame( array( 'name' => 'سارة العتيبي' ), $payload['customer'] );
		$this->assertSame(
			array( array( 'name' => 'قهوة عربية', 'quantity' => '2', 'unit_price' => '50', 'vat_category' => 'S', 'vat_rate' => '15' ) ),
			$payload['lines']
		);
		$this->assertSame( 'woo:site-1:order:77', $payload['external_ref'] );
		$this->assertSame( 'woo:site-1:order:77', $result['external_ref'] );
		$this->assertMatchesRegularExpression( '/^woo:site-1:order:77:invoice:[0-9a-f]{16}$/', $result['idempotency_key'] );
	}

	#[Test]
	public function a_buyer_vat_number_makes_a_standard_invoice_with_the_national_address(): void {
		$order = $this->order(
			array(
				'completed' => '2026-11-03T08:00:00Z',
				'billing'   => array( 'first_name' => 'Ali', 'last_name' => 'Saleh', 'company' => 'شركة الأفق', 'address_1' => 'طريق الملك فهد', 'address_2' => 'العليا', 'city' => 'الرياض', 'postcode' => '12211', 'country' => 'sa', 'state' => '' ),
			)
		);
		$order->meta[ OrderMapper::META_VAT_NUMBER ] = '3000 0000 0000 003';
		$order->meta[ OrderMapper::META_BUILDING ]   = '1234';
		$order->meta[ OrderMapper::META_REGION ]     = 'Riyadh';
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Service', 'qty' => 1, 'subtotal' => '1000', 'total' => '1000', 'tax' => '150' ) );

		$payload = $this->mapper()->invoice( $order )['payload'];

		$this->assertSame( 'standard', $payload['kind'] );
		$this->assertSame( '2026-11-03', $payload['supply_date'], 'supplied when the order was completed' );
		$this->assertSame(
			array(
				'name'       => 'شركة الأفق',
				'vat_number' => '300000000000003',
				'address'    => array(
					'street'            => 'طريق الملك فهد',
					'building_number'   => '1234',
					'district'          => 'العليا',
					'city'              => 'الرياض',
					'postal_code'       => '12211',
					'country_subentity' => 'Riyadh',
					'country_code'      => 'SA',
				),
			),
			$payload['customer']
		);
	}

	#[Test]
	public function block_checkout_fields_are_read_too(): void {
		$order = $this->order();
		$order->meta['_wc_billing/fatoorabridge/vat_number'] = '300000000000003';

		$this->assertSame( '300000000000003', $this->mapper()->buyerVatNumber( $order ) );
	}

	#[Test]
	public function coupons_become_line_discounts_shipping_a_line_and_negative_fees_an_allowance(): void {
		$order = $this->order();
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Shirt', 'qty' => 3, 'subtotal' => '100.00', 'total' => '80.00', 'tax' => '12.00' ) );
		$order->items['shipping'][]  = new WC_Order_Item_Shipping( array( 'name' => 'Flat rate', 'total' => '20.00', 'tax' => '3.00' ) );
		$order->items['shipping'][]  = new WC_Order_Item_Shipping( array( 'name' => 'Free shipping', 'total' => '0', 'tax' => '0' ) );
		$order->items['fee'][]       = new WC_Order_Item_Fee( array( 'name' => 'Gift wrap', 'total' => '10.00', 'tax' => '1.50' ) );
		$order->items['fee'][]       = new WC_Order_Item_Fee( array( 'name' => 'Loyalty discount', 'total' => '-5.00', 'tax' => '-0.75' ) );

		$payload = $this->mapper()->invoice( $order )['payload'];

		$this->assertSame( array( 'name' => 'Shirt', 'quantity' => '3', 'unit_price' => '33.333333', 'vat_category' => 'S', 'vat_rate' => '15', 'discount' => '20.00' ), $payload['lines'][0] );
		$this->assertSame( array( 'name' => 'Flat rate', 'name_ar' => 'الشحن', 'quantity' => '1', 'unit_price' => '20.00', 'vat_category' => 'S', 'vat_rate' => '15' ), $payload['lines'][1] );
		$this->assertSame( 'Gift wrap', $payload['lines'][2]['name'] );
		$this->assertCount( 3, $payload['lines'], 'free shipping adds no line' );
		$this->assertSame( array( array( 'type' => 'allowance', 'amount' => '5.00', 'vat_category' => 'S', 'vat_rate' => '15', 'reason' => 'Loyalty discount' ) ), $payload['allowance_charges'] );
	}

	#[Test]
	public function zero_rated_classes_carry_the_exemption_reason(): void {
		$settings = $this->settings(
			array(
				'tax_map' => array(
					''          => array( 'category' => 'S', 'rate' => '15' ),
					'zero-rate' => array( 'category' => 'Z', 'rate' => '0', 'exemption_code' => 'VATEX-SA-34-4', 'exemption_text' => 'Supply of qualifying medicines' ),
				),
			)
		);
		$order = $this->order();
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Medicine', 'qty' => 1, 'subtotal' => '40', 'total' => '40', 'tax' => '0', 'tax_class' => 'zero-rate' ) );

		$line = ( new OrderMapper( $settings, self::SITE ) )->invoice( $order )['payload']['lines'][0];

		$this->assertSame( 'Z', $line['vat_category'] );
		$this->assertSame( '0', $line['vat_rate'] );
		$this->assertSame( 'VATEX-SA-34-4', $line['exemption_reason_code'] );
		$this->assertSame( 'Supply of qualifying medicines', $line['exemption_reason_text'] );
	}

	#[Test]
	public function an_unmapped_tax_class_is_not_sent(): void {
		$order = $this->order();
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Book', 'qty' => 1, 'total' => '10', 'tax' => '0.5', 'tax_class' => 'reduced-rate' ) );

		$this->expectException( MappingError::class );
		$this->expectExceptionMessage( 'The tax class "reduced-rate" (on "Book") has no VAT treatment yet.' );
		$this->mapper()->invoice( $order );
	}

	#[Test]
	public function a_standard_rated_item_without_vat_charged_is_not_sent(): void {
		$order = $this->order();
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Lamp', 'qty' => 1, 'total' => '100', 'tax' => '0' ) );

		$this->expectException( MappingError::class );
		$this->expectExceptionMessage( 'No VAT was charged on "Lamp"' );
		$this->mapper()->invoice( $order );
	}

	#[Test]
	public function a_charged_rate_that_contradicts_the_mapping_is_not_sent(): void {
		$order = $this->order();
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Lamp', 'qty' => 1, 'total' => '100', 'tax' => '5' ) );

		$this->expectException( MappingError::class );
		$this->expectExceptionMessage( 'WooCommerce charged 5.00% VAT on "Lamp", but its tax class is mapped to 15%.' );
		$this->mapper()->invoice( $order );
	}

	#[Test]
	public function only_sar_orders_are_mapped(): void {
		$this->expectException( MappingError::class );
		$this->expectExceptionMessage( 'Orders in USD need an exchange rate to SAR' );
		$this->mapper()->invoice( $this->order( array( 'currency' => 'USD' ) ) );
	}

	#[Test]
	public function numbers_keep_only_characters_the_api_accepts(): void {
		$order = $this->order( array( 'number' => 'أ 2026 / 15' ) );
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'X', 'qty' => 1, 'total' => '10', 'tax' => '1.5' ) );

		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9][A-Za-z0-9\-_\/.#]{0,63}$/', $this->mapper()->invoice( $order )['payload']['number'] );
	}

	#[Test]
	public function the_idempotency_key_changes_when_the_order_data_changes(): void {
		$order = $this->order();
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'X', 'qty' => 1, 'total' => '10', 'tax' => '1.5' ) );
		$first = $this->mapper()->invoice( $order )['idempotency_key'];
		$this->assertSame( $first, $this->mapper()->invoice( $order )['idempotency_key'], 'same order, same key: a retry is answered from the API cache' );

		$order->meta[ OrderMapper::META_VAT_NUMBER ] = '300000000000003';
		$this->assertNotSame( $first, $this->mapper()->invoice( $order )['idempotency_key'] );
	}

	#[Test]
	public function a_line_refund_becomes_a_credit_note_for_the_original_invoice(): void {
		$order  = $this->order();
		$refund = new WC_Order_Refund( array( 'id' => 900, 'parent_id' => 77, 'amount' => '57.50', 'reason' => 'Damaged on arrival', 'created' => '2026-11-04T10:00:00Z' ) );
		$refund->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Shirt', 'qty' => -1, 'subtotal' => '-50.00', 'total' => '-50.00', 'tax' => '-7.50' ) );
		$refund->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Not refunded', 'qty' => 0, 'subtotal' => '0', 'total' => '0', 'tax' => '0' ) );

		$result  = $this->mapper()->creditNote( $refund, $order, 'inv-uuid' );
		$payload = $result['payload'];

		$this->assertSame( 'WC-CN-900', $payload['number'] );
		$this->assertSame( 'inv-uuid', $payload['original_invoice_id'] );
		$this->assertSame( 'Damaged on arrival', $payload['reason'] );
		$this->assertSame( '2026-11-04', $payload['issue_date'] );
		$this->assertSame( array( array( 'name' => 'Shirt', 'quantity' => '1', 'unit_price' => '50', 'vat_category' => 'S', 'vat_rate' => '15' ) ), $payload['lines'] );
		$this->assertSame( 'woo:site-1:refund:900', $result['external_ref'] );
	}

	#[Test]
	public function an_amount_only_refund_uses_the_order_vat_treatment(): void {
		$order = $this->order();
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Shirt', 'qty' => 1, 'total' => '100', 'tax' => '15' ) );
		$refund = new WC_Order_Refund( array( 'id' => 901, 'parent_id' => 77, 'amount' => '23.00' ) );

		$payload = $this->mapper()->creditNote( $refund, $order, 'inv-uuid' )['payload'];

		$this->assertSame( 'Refund', $payload['reason'] );
		$this->assertSame( array( array( 'name' => 'Refund', 'name_ar' => 'مبلغ مسترد', 'quantity' => '1', 'unit_price' => '20.00', 'vat_category' => 'S', 'vat_rate' => '15' ) ), $payload['lines'] );
	}

	#[Test]
	public function an_amount_only_refund_of_a_mixed_vat_order_is_not_guessed(): void {
		$settings = $this->settings( array( 'tax_map' => array( '' => array( 'category' => 'S', 'rate' => '15' ), 'zero-rate' => array( 'category' => 'Z', 'rate' => '0', 'exemption_code' => 'VATEX-SA-35' ) ) ) );
		$order    = $this->order();
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'A', 'qty' => 1, 'total' => '100', 'tax' => '15' ) );
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'B', 'qty' => 1, 'total' => '50', 'tax' => '0', 'tax_class' => 'zero-rate' ) );

		$this->expectException( MappingError::class );
		( new OrderMapper( $settings, self::SITE ) )->creditNote( new WC_Order_Refund( array( 'id' => 902, 'parent_id' => 77, 'amount' => '10' ) ), $order, 'inv-uuid' );
	}

	private function mapper(): OrderMapper {
		return new OrderMapper( $this->settings(), self::SITE );
	}

	private function settings( array $values = array() ): Settings {
		return new Settings( $values, null, '' );
	}

	private function order( array $data = array() ): WC_Order {
		return new WC_Order(
			array_merge(
				array(
					'id'      => 77,
					'number'  => '1001',
					'billing' => array( 'first_name' => 'سارة', 'last_name' => 'العتيبي', 'company' => '' ),
				),
				$data
			)
		);
	}
}
