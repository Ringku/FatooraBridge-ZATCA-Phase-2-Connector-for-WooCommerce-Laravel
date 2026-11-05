<?php

namespace FatooraBridge\WooCommerce\Tests\Contract;

use FatooraBridge\WooCommerce\ApiClient;
use FatooraBridge\WooCommerce\DocumentState;
use FatooraBridge\WooCommerce\DocumentSync;
use FatooraBridge\WooCommerce\OrderMapper;
use FatooraBridge\WooCommerce\Settings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Order_Refund;
use WP_Error;
use WpStub;

/**
 * The mapper's payloads against a real FatooraBridge API (test key, queue worker running):
 * the API must accept them and its own validation must pass. Skipped without
 * FATOORABRIDGE_API_URL / FATOORABRIDGE_API_KEY.
 */
final class LiveApiTest extends TestCase {

	private ApiClient $client;

	private DocumentSync $sync;

	protected function setUp(): void {
		$url = (string) getenv( 'FATOORABRIDGE_API_URL' );
		$key = (string) getenv( 'FATOORABRIDGE_API_KEY' );
		if ( '' === $url || '' === $key ) {
			$this->markTestSkipped( 'Set FATOORABRIDGE_API_URL and FATOORABRIDGE_API_KEY to run the contract tests.' );
		}
		WpStub::reset();
		WpStub::$transport = static function ( string $requestUrl, array $args ) {
			$headers = array();
			foreach ( $args['headers'] as $name => $value ) {
				$headers[] = "{$name}: {$value}";
			}
			$responseHeaders = array();
			$curl            = curl_init( $requestUrl );
			curl_setopt_array(
				$curl,
				array(
					CURLOPT_CUSTOMREQUEST  => $args['method'],
					CURLOPT_HTTPHEADER     => $headers,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_TIMEOUT        => 30,
					CURLOPT_POSTFIELDS     => $args['body'] ?? null,
					CURLOPT_HEADERFUNCTION => static function ( $c, string $line ) use ( &$responseHeaders ) {
						if ( str_contains( $line, ':' ) ) {
							[ $name, $value ] = explode( ':', $line, 2 );
							$responseHeaders[ strtolower( trim( $name ) ) ] = trim( $value );
						}
						return strlen( $line );
					},
				)
			);
			$body = curl_exec( $curl );
			if ( false === $body ) {
				return new WP_Error( 'http_request_failed', curl_error( $curl ) );
			}

			return array(
				'response' => array( 'code' => curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ) ),
				'body'     => $body,
				'headers'  => $responseHeaders,
			);
		};

		$settings     = new Settings( array( 'payment_means' => array( 'cod' => '10' ) ), null, '' );
		$this->client = new ApiClient( $url, $key );
		$this->sync   = new DocumentSync( $settings, new OrderMapper( $settings, 'contract-' . bin2hex( random_bytes( 4 ) ) ), $this->client );
	}

	protected function tearDown(): void {
		WpStub::$transport = null;
	}

	#[Test]
	public function the_api_accepts_a_consumer_order_with_coupon_shipping_and_fees_and_its_validation_passes(): void {
		$order = new WC_Order( array( 'id' => random_int( 100000, 999999 ), 'billing' => array( 'first_name' => 'سارة', 'last_name' => 'العتيبي' ), 'created' => gmdate( 'c', time() - 600 ) ) );
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'قهوة عربية 500 جم', 'qty' => 3, 'subtotal' => '100.00', 'total' => '80.00', 'tax' => '12.00' ) );
		$order->items['shipping'][]  = new WC_Order_Item_Shipping( array( 'name' => 'Flat rate', 'total' => '20.00', 'tax' => '3.00' ) );
		$order->items['fee'][]       = new WC_Order_Item_Fee( array( 'name' => 'Gift wrap', 'total' => '10.00', 'tax' => '1.50' ) );

		$this->sync->issueInvoice( $order->get_id() );

		$state = new DocumentState( $order );
		$this->assertNotNull( $state->id(), (string) $state->message() . ' ' . wp_json_encode( $state->issues() ) );
		$document = $this->settled( 'invoice', (string) $state->id() );

		$this->assertSame( 'simplified', $document['kind'] );
		$this->assertSame( '126.50', $document['totals']['tax_inclusive'], 'same total WooCommerce charged (80+12 + 20+3 + 10+1.5)' );
		$this->assertSame( 'passed', $document['statuses']['local_validation'], wp_json_encode( $this->client->validation( 'invoice', (string) $state->id() ) ) );
	}

	#[Test]
	public function the_api_accepts_a_business_order_as_a_standard_invoice(): void {
		$order = new WC_Order(
			array(
				'id'      => random_int( 100000, 999999 ),
				'created' => gmdate( 'c', time() - 600 ),
				'billing' => array( 'company' => 'شركة الأفق للتجارة', 'address_1' => 'طريق الملك فهد', 'city' => 'الرياض', 'postcode' => '12211', 'country' => 'SA' ),
			)
		);
		$order->meta[ OrderMapper::META_VAT_NUMBER ] = '300000000000003';
		$order->meta[ OrderMapper::META_BUILDING ]   = '1234';
		$order->meta[ OrderMapper::META_DISTRICT ]   = 'العليا';
		$order->meta[ OrderMapper::META_REGION ]     = 'Riyadh';
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Consulting', 'qty' => 2, 'subtotal' => '500.00', 'total' => '500.00', 'tax' => '75.00' ) );

		$this->sync->issueInvoice( $order->get_id() );

		$state = new DocumentState( $order );
		$this->assertNotNull( $state->id(), (string) $state->message() . ' ' . wp_json_encode( $state->issues() ) );
		$document = $this->settled( 'invoice', (string) $state->id() );

		$this->assertSame( 'standard', $document['kind'] );
		$this->assertSame( 'passed', $document['statuses']['local_validation'], wp_json_encode( $this->client->validation( 'invoice', (string) $state->id() ) ) );
	}

	#[Test]
	public function a_credit_note_for_an_invoice_that_is_not_signed_yet_needs_attention(): void {
		$order = new WC_Order( array( 'id' => random_int( 100000, 999999 ), 'billing' => array(), 'created' => gmdate( 'c', time() - 600 ) ) );
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Item', 'qty' => 1, 'total' => '100', 'tax' => '15' ) );
		$this->sync->issueInvoice( $order->get_id() );
		$invoice = $this->settled( 'invoice', (string) ( new DocumentState( $order ) )->id() );

		$refund = new WC_Order_Refund( array( 'id' => random_int( 100000, 999999 ), 'parent_id' => $order->get_id(), 'amount' => '11.50', 'reason' => 'Returned' ) );
		$refund->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Item', 'qty' => -1, 'subtotal' => '-10', 'total' => '-10', 'tax' => '-1.5' ) );
		$this->sync->issueCreditNote( $refund->get_id() );

		$state = new DocumentState( $refund );
		if ( in_array( $invoice['status'], array( 'QUEUED', 'VALIDATION_FAILED' ), true ) ) {
			$this->assertSame( DocumentState::NEEDS_ATTENTION, $state->status() );
			$this->assertSame( 'ORIGINAL_INVOICE_NOT_ISSUED', $state->issues()[0]['code'] );
		} else {
			$this->assertNotNull( $state->id(), 'the invoice was signed, so the credit note is accepted' );
		}
	}

	/**
	 * The document once background validation has run.
	 *
	 * @return array<string, mixed>
	 */
	private function settled( string $type, string $id ): array {
		$deadline = time() + 30;
		do {
			$document = $this->client->get( $type, $id );
			if ( 'pending' !== $document['statuses']['local_validation'] ) {
				return $document;
			}
			usleep( 500_000 );
		} while ( time() < $deadline );

		$this->fail( 'Validation did not run within 30 s: is the queue worker running?' );
	}
}
