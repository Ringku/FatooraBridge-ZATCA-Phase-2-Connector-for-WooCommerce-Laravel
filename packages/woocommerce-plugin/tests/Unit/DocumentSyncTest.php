<?php

namespace FatooraBridge\WooCommerce\Tests\Unit;

use FatooraBridge\WooCommerce\ApiClient;
use FatooraBridge\WooCommerce\DocumentState;
use FatooraBridge\WooCommerce\DocumentSync;
use FatooraBridge\WooCommerce\OrderMapper;
use FatooraBridge\WooCommerce\Settings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Refund;
use WpStub;

/**
 * Background issuing: what is stored on the order, what is retried, what needs the merchant.
 */
final class DocumentSyncTest extends TestCase {

	private Settings $settings;

	protected function setUp(): void {
		WpStub::reset();
		$this->settings = new Settings( array(), null, '' );
	}

	#[Test]
	public function trigger_statuses_queue_the_invoice_once(): void {
		$order = $this->order();
		$sync  = $this->sync();

		$sync->onStatusChanged( 77, 'pending', 'processing' );
		$sync->onStatusChanged( 77, 'processing', 'completed' );
		$sync->onStatusChanged( 77, 'completed', 'on-hold' );

		$this->assertCount( 1, WpStub::$scheduled );
		$this->assertSame( DocumentSync::ISSUE_INVOICE, WpStub::$scheduled[0]['hook'] );
		$this->assertSame( DocumentState::SENDING, $order->meta[ DocumentState::META_STATUS ] );
	}

	#[Test]
	public function manual_mode_never_issues_on_status_changes(): void {
		$this->order();
		$sync = new DocumentSync( new Settings( array( 'mode' => 'manual' ), null, '' ), new OrderMapper( $this->settings, 's' ), $this->client() );

		$sync->onStatusChanged( 77, 'pending', 'completed' );

		$this->assertSame( array(), WpStub::$scheduled );
	}

	#[Test]
	public function an_accepted_invoice_is_stored_on_the_order_and_checked_again_soon(): void {
		$order = $this->order();
		WpStub::respond( 202, array( 'success' => true, 'data' => array( 'id' => 'doc-1', 'number' => 'WC-1001', 'status' => 'QUEUED', 'environment' => 'test' ) ) );

		$this->sync()->issueInvoice( 77 );

		$this->assertSame( 'doc-1', $order->meta[ DocumentState::META_ID ] );
		$this->assertSame( 'QUEUED', $order->meta[ DocumentState::META_STATUS ] );
		$this->assertSame( 'test', $order->meta[ DocumentState::META_ENV ] );
		$this->assertSame( array( 'E-invoice WC-1001: Queued' ), $order->notes );
		$this->assertSame( DocumentSync::REFRESH, WpStub::$scheduled[0]['hook'] );
		$this->assertSame( array( 77, 'invoice' ), WpStub::$scheduled[0]['args'] );
	}

	#[Test]
	public function orders_that_cannot_be_mapped_need_attention_and_nothing_is_sent(): void {
		$order = $this->order( '100', '0' ); // standard rate mapped, no VAT charged

		$this->sync()->issueInvoice( 77 );

		$this->assertSame( array(), WpStub::$requests );
		$this->assertSame( DocumentState::NEEDS_ATTENTION, $order->meta[ DocumentState::META_STATUS ] );
		$this->assertStringContainsString( 'No VAT was charged on "Item"', $order->meta[ DocumentState::META_MESSAGE ] );
		$this->assertStringStartsWith( 'E-invoice not issued:', $order->notes[0] );
	}

	#[Test]
	public function transient_failures_are_retried_later_with_backoff(): void {
		$order = $this->order();
		WpStub::respond( 503, array( 'success' => false, 'error' => array( 'code' => 'HTTP_503', 'message' => 'Unavailable' ) ) );

		$this->sync()->issueInvoice( 77 );

		$this->assertSame( DocumentState::SENDING, $order->meta[ DocumentState::META_STATUS ] );
		$this->assertSame( '1', $order->meta[ DocumentState::META_ATTEMPTS ] );
		$this->assertSame( DocumentSync::ISSUE_INVOICE, WpStub::$scheduled[0]['hook'] );
		$this->assertGreaterThanOrEqual( time() + 119, WpStub::$scheduled[0]['when'] );
	}

	#[Test]
	public function rejected_input_needs_attention_with_the_api_issues(): void {
		$order = $this->order();
		WpStub::respond( 422, array( 'success' => false, 'error' => array( 'code' => 'INVALID_INVOICE', 'message' => 'Invoice validation failed.', 'details' => array( array( 'code' => 'ISSUE_DATE_IN_FUTURE', 'message' => 'The issue date cannot be later than today.', 'solution' => 'Use today.' ) ) ), 'request_id' => 'req_7' ) );

		$this->sync()->issueInvoice( 77 );

		$this->assertSame( DocumentState::NEEDS_ATTENTION, $order->meta[ DocumentState::META_STATUS ] );
		$this->assertSame( 'Invoice validation failed. (request req_7)', $order->meta[ DocumentState::META_MESSAGE ] );
		$this->assertSame( array( array( 'code' => 'ISSUE_DATE_IN_FUTURE', 'message' => 'The issue date cannot be later than today.', 'solution' => 'Use today.' ) ), json_decode( $order->meta[ DocumentState::META_ISSUES ], true ) );
		$this->assertSame( array(), WpStub::$scheduled, 'not retried: the order must change first' );
	}

	#[Test]
	public function a_document_created_earlier_is_recovered_instead_of_issued_twice(): void {
		$order = $this->order();
		WpStub::respond( 409, array( 'success' => false, 'error' => array( 'code' => 'DUPLICATE_EXTERNAL_REFERENCE', 'message' => 'Exists.' ) ) );
		WpStub::respond( 200, array( 'success' => true, 'data' => array( array( 'id' => 'doc-old', 'number' => 'WC-1001', 'status' => 'SIGNED' ) ) ) );

		$this->sync()->issueInvoice( 77 );

		$this->assertSame( 'doc-old', $order->meta[ DocumentState::META_ID ] );
		$this->assertSame( 'SIGNED', $order->meta[ DocumentState::META_STATUS ] );
	}

	#[Test]
	public function a_final_status_caches_the_qr_code_and_validation_failures_store_their_issues(): void {
		$order = $this->order();
		$order->meta[ DocumentState::META_ID ]     = 'doc-1';
		$order->meta[ DocumentState::META_STATUS ] = 'SUBMITTED';

		WpStub::respond( 200, array( 'success' => true, 'data' => array( 'id' => 'doc-1', 'number' => 'WC-1001', 'status' => 'REPORTED' ) ) );
		WpStub::$responses[] = array( 'response' => array( 'code' => 200 ), 'body' => '<svg>qr</svg>', 'headers' => array( 'content-type' => 'image/svg+xml' ) );
		$this->sync()->refresh( 77, 'invoice' );

		$this->assertSame( 'REPORTED', $order->meta[ DocumentState::META_STATUS ] );
		$this->assertSame( base64_encode( '<svg>qr</svg>' ), $order->meta[ DocumentState::META_QR ] );
		$this->assertSame( array( 'E-invoice WC-1001: Reported' ), $order->notes );

		$other = $this->order( '100', '15', 78 );
		$other->meta[ DocumentState::META_ID ] = 'doc-2';
		WpStub::respond( 200, array( 'success' => true, 'data' => array( 'id' => 'doc-2', 'number' => 'WC-1002', 'status' => 'VALIDATION_FAILED' ) ) );
		WpStub::respond( 200, array( 'success' => true, 'data' => array( 'layers' => array( array( 'layer' => 'business_rules', 'issues' => array( array( 'code' => 'SUPPLY_DATE_REQUIRED', 'message' => 'الفاتورة الضريبية تتطلب تاريخ التوريد.', 'severity' => 'error', 'solution' => null ), array( 'code' => 'W', 'message' => 'warning', 'severity' => 'warning' ) ) ) ) ) ) );
		$this->sync()->refresh( 78, 'invoice' );

		$this->assertSame( array( array( 'code' => 'SUPPLY_DATE_REQUIRED', 'message' => 'الفاتورة الضريبية تتطلب تاريخ التوريد.', 'solution' => null ) ), json_decode( $other->meta[ DocumentState::META_ISSUES ], true ) );
	}

	#[Test]
	public function refunds_of_issued_orders_queue_a_credit_note_for_the_invoice(): void {
		$order = $this->order();
		$this->sync()->onRefunded( 77, 900 );
		$this->assertSame( array(), WpStub::$scheduled, 'no invoice yet: no credit note' );

		$order->meta[ DocumentState::META_ID ] = 'doc-1';
		$refund = new WC_Order_Refund( array( 'id' => 900, 'parent_id' => 77, 'amount' => '11.50' ) );
		$refund->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Item', 'qty' => -1, 'subtotal' => '-10', 'total' => '-10', 'tax' => '-1.5' ) );

		$this->sync()->onRefunded( 77, 900 );
		$this->assertSame( DocumentSync::ISSUE_CREDIT, WpStub::$scheduled[0]['hook'] );

		WpStub::respond( 202, array( 'success' => true, 'data' => array( 'id' => 'cn-1', 'number' => 'WC-CN-900', 'status' => 'QUEUED' ) ) );
		$this->sync()->issueCreditNote( 900 );

		$body = json_decode( WpStub::$requests[0]['args']['body'], true );
		$this->assertStringEndsWith( '/api/v1/credit-notes', WpStub::$requests[0]['url'] );
		$this->assertSame( 'doc-1', $body['original_invoice_id'] );
		$this->assertSame( 'cn-1', $refund->meta[ DocumentState::META_ID ] );
		$this->assertSame( array( 'Credit note WC-CN-900: Queued' ), $order->notes, 'notes go on the order' );
	}

	private function sync(): DocumentSync {
		return new DocumentSync( $this->settings, new OrderMapper( $this->settings, 's' ), $this->client() );
	}

	private function client(): ApiClient {
		return new ApiClient( 'https://api.example.test', 'k' );
	}

	private function order( string $net = '100', string $tax = '15', int $id = 77 ): WC_Order {
		$order = new WC_Order( array( 'id' => $id, 'number' => (string) ( 1001 + $id - 77 ), 'billing' => array() ) );
		$order->items['line_item'][] = new WC_Order_Item_Product( array( 'name' => 'Item', 'qty' => 1, 'total' => $net, 'tax' => $tax ) );

		return $order;
	}
}
