<?php

namespace FatooraBridge\WooCommerce\Tests\Unit;

use FatooraBridge\WooCommerce\ApiClient;
use FatooraBridge\WooCommerce\ApiError;
use FatooraBridge\WooCommerce\CheckoutFields;
use FatooraBridge\WooCommerce\SecretBox;
use FatooraBridge\WooCommerce\Settings;
use FatooraBridge\WooCommerce\SettingsPage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpStub;

/**
 * Secret storage, API client, settings sanitizing and checkout validation.
 */
final class SupportTest extends TestCase {

	protected function setUp(): void {
		WpStub::reset();
	}

	#[Test]
	public function the_api_key_is_sealed_and_only_opens_with_the_same_salts(): void {
		$box    = new SecretBox( 'auth-key-and-salt' );
		$sealed = $box->seal( 'fb_test_secret' );

		$this->assertStringStartsWith( 'fbsb1:', $sealed );
		$this->assertStringNotContainsString( 'fb_test_secret', $sealed );
		$this->assertSame( 'fb_test_secret', $box->open( $sealed ) );
		$this->assertNull( ( new SecretBox( 'other-salts' ) )->open( $sealed ) );
		$this->assertNull( $box->open( substr( $sealed, 0, -4 ) . 'AAAA' ), 'tampered ciphertext is refused' );
		$this->assertNull( $box->open( 'plain-text-key' ) );
	}

	#[Test]
	public function settings_decrypt_the_stored_key_and_report_the_connection(): void {
		$box      = new SecretBox( 'salts' );
		$settings = new Settings( array( 'api_base_url' => 'https://api.example.test/' ), $box, $box->seal( 'fb_live_key' ) );

		$this->assertSame( 'fb_live_key', $settings->apiKey() );
		$this->assertSame( 'https://api.example.test', $settings->apiBaseUrl() );
		$this->assertTrue( $settings->isConnected() );
		$this->assertSame( '48', $settings->paymentMeansFor( 'stripe' ), 'unknown gateways use the default' );
		$this->assertSame( '10', $settings->paymentMeansFor( 'cod' ) );
	}

	#[Test]
	public function the_client_sends_the_key_idempotency_key_and_language_and_unwraps_data(): void {
		WpStub::respond( 202, array( 'success' => true, 'data' => array( 'id' => 'doc-1', 'status' => 'QUEUED' ) ) );

		$created = ( new ApiClient( 'https://api.example.test', 'fb_test_key' ) )->create( 'credit_note', array( 'number' => 'CN-1' ), 'woo:s:refund:1:credit_note:abc' );

		$this->assertSame( array( 'id' => 'doc-1', 'status' => 'QUEUED' ), $created );
		$request = WpStub::$requests[0];
		$this->assertSame( 'https://api.example.test/api/v1/credit-notes', $request['url'] );
		$this->assertSame( 'POST', $request['args']['method'] );
		$this->assertSame( 'Bearer fb_test_key', $request['args']['headers']['Authorization'] );
		$this->assertSame( 'woo:s:refund:1:credit_note:abc', $request['args']['headers']['Idempotency-Key'] );
		$this->assertSame( 'ar', $request['args']['headers']['Accept-Language'] );
		$this->assertSame( 0, $request['args']['redirection'], 'the key is never forwarded to another host' );
		$this->assertSame( '{"number":"CN-1"}', $request['args']['body'] );
	}

	#[Test]
	public function error_envelopes_and_network_failures_become_api_errors(): void {
		$client = new ApiClient( 'https://api.example.test', 'k' );

		WpStub::respond( 422, array( 'success' => false, 'error' => array( 'code' => 'INVALID_INVOICE', 'message' => 'Invoice validation failed.', 'details' => array( array( 'code' => 'BUYER_REQUIRED', 'message' => 'Standard (B2B) documents need buyer details.' ) ) ), 'request_id' => 'req_1' ) );
		try {
			$client->create( 'invoice', array(), 'k1' );
			$this->fail( 'expected an ApiError' );
		} catch ( ApiError $e ) {
			$this->assertSame( 422, $e->status );
			$this->assertSame( 'INVALID_INVOICE', $e->errorCode );
			$this->assertSame( 'BUYER_REQUIRED', $e->details[0]['code'] );
			$this->assertSame( 'req_1', $e->requestId );
			$this->assertFalse( $e->isRetryable() );
		}

		WpStub::respond( 429, array( 'success' => false, 'error' => array( 'code' => 'RATE_LIMITED', 'message' => 'Too many requests.' ) ), array( 'Retry-After' => '30' ) );
		try {
			$client->get( 'invoice', 'x' );
		} catch ( ApiError $e ) {
			$this->assertTrue( $e->isRetryable() );
			$this->assertSame( 30, $e->retryAfter );
		}

		try {
			$client->ping(); // No stubbed response: network failure.
		} catch ( ApiError $e ) {
			$this->assertSame( 0, $e->status );
			$this->assertTrue( $e->isRetryable() );
		}
	}

	#[Test]
	public function existing_documents_are_found_by_external_reference(): void {
		WpStub::respond( 200, array( 'success' => true, 'data' => array( array( 'id' => 'doc-9' ) ), 'meta' => array() ) );

		$found = ( new ApiClient( 'https://api.example.test', 'k' ) )->findByExternalRef( 'invoice', 'woo:s:order:5' );

		$this->assertSame( 'doc-9', $found['id'] );
		$this->assertStringContainsString( '/api/v1/invoices?filter%5Bexternal_ref%5D=woo%3As%3Aorder%3A5&limit=1', WpStub::$requests[0]['url'] );
	}

	#[Test]
	public function settings_are_sanitized_before_saving(): void {
		$current = Settings::defaults();
		$values  = SettingsPage::sanitize(
			array(
				'api_base_url'          => 'http://evil.example.com/',
				'mode'                  => 'manual',
				'trigger_statuses'      => array( 'completed', '<script>' ),
				'number_prefix'         => 'INV/',
				'credit_note_prefix'    => '***',
				'default_payment_means' => '99',
				'payment_means'         => array( 'cod' => '10', 'stripe' => '7' ),
				'tax_map'               => array(
					''          => array( 'category' => 'S', 'rate' => '15' ),
					'zero-rate' => array( 'category' => 'z', 'rate' => '15', 'exemption_code' => 'vatex-sa-35', 'exemption_text' => '<b>Export</b>' ),
					'bad'       => array( 'category' => 'X' ),
				),
				'b2b_fields'            => 'no',
			),
			$current
		);

		$this->assertSame( '', $values['api_base_url'], 'plain HTTP is only accepted for a local API' );
		$this->assertSame( 'http://127.0.0.1:8000', SettingsPage::sanitize( array( 'api_base_url' => 'http://127.0.0.1:8000/' ), $current )['api_base_url'] );
		$this->assertSame( 'manual', $values['mode'] );
		$this->assertSame( array( 'completed', 'script' ), $values['trigger_statuses'] );
		$this->assertSame( 'INV/', $values['number_prefix'] );
		$this->assertSame( 'WC-CN-', $values['credit_note_prefix'], 'invalid prefix keeps the current one' );
		$this->assertSame( '48', $values['default_payment_means'] );
		$this->assertSame( array( 'cod' => '10' ), $values['payment_means'] );
		$this->assertSame( array( 'category' => 'Z', 'rate' => '0', 'exemption_code' => 'VATEX-SA-35', 'exemption_text' => 'Export' ), $values['tax_map']['zero-rate'] );
		$this->assertArrayNotHasKey( 'bad', $values['tax_map'] );
		$this->assertSame( 'no', $values['b2b_fields'] );
	}

	#[Test]
	public function business_buyers_need_a_valid_vat_number_and_a_saudi_national_address(): void {
		$fields = new CheckoutFields( new Settings( array(), null, '' ) );

		$this->assertSame( array(), $fields->problems( '300000000000003', 'SA', '1234', 'Al Olaya', 'Riyadh' ) );
		$this->assertSame( array( 'vat', 'building', 'district', 'region' ), array_keys( $fields->problems( '12345', 'SA', '12', '', '' ) ) );
		$this->assertSame( array(), $fields->problems( '300000000000003', 'AE', '', '', '' ), 'the Saudi address parts apply to Saudi buyers' );
	}
}
