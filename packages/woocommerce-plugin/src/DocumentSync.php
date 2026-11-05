<?php
/**
 * Background issuing and status sync.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Sends invoices and credit notes from Action Scheduler jobs (never during checkout) and
 * keeps the order's FatooraBridge status current.
 */
class DocumentSync {

	public const GROUP          = 'fatoorabridge';
	public const ISSUE_INVOICE  = 'fatoorabridge_issue_invoice';
	public const ISSUE_CREDIT   = 'fatoorabridge_issue_credit_note';
	public const REFRESH        = 'fatoorabridge_refresh_document';
	public const SYNC_PENDING   = 'fatoorabridge_sync_pending';
	private const MAX_ATTEMPTS  = 6;
	private const SYNC_INTERVAL = 600;

	/**
	 * Constructor.
	 *
	 * @param Settings       $settings Settings.
	 * @param OrderMapper    $mapper   Mapper.
	 * @param ApiClient|null $client   Client (null when not connected).
	 */
	public function __construct( private Settings $settings, private OrderMapper $mapper, private ?ApiClient $client ) {}

	/**
	 * Registers WooCommerce and Action Scheduler hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_order_status_changed', array( $this, 'onStatusChanged' ), 20, 3 );
		add_action( 'woocommerce_order_refunded', array( $this, 'onRefunded' ), 20, 2 );
		add_action( self::ISSUE_INVOICE, array( $this, 'issueInvoice' ) );
		add_action( self::ISSUE_CREDIT, array( $this, 'issueCreditNote' ) );
		add_action( self::REFRESH, array( $this, 'refresh' ), 10, 2 );
		add_action( self::SYNC_PENDING, array( $this, 'syncPending' ) );
		// Action Scheduler functions are usable once its data store is initialized.
		add_action( 'action_scheduler_init', array( $this, 'scheduleSync' ) );
	}

	/**
	 * Recurring check of documents still in progress.
	 */
	public function scheduleSync(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::SYNC_PENDING, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + self::SYNC_INTERVAL, self::SYNC_INTERVAL, self::SYNC_PENDING, array(), self::GROUP );
		}
	}

	/**
	 * Queues the invoice when the order reaches a trigger status.
	 *
	 * @param int    $orderId Order id.
	 * @param string $from    Old status.
	 * @param string $to      New status.
	 */
	public function onStatusChanged( $orderId, $from, $to ): void {
		if ( $this->settings->isAutomatic() && in_array( $to, $this->settings->triggerStatuses(), true ) ) {
			$this->queueInvoice( (int) $orderId );
		}
	}

	/**
	 * Queues a credit note when an order with an issued invoice is refunded.
	 *
	 * @param int $orderId  Order id.
	 * @param int $refundId Refund id.
	 */
	public function onRefunded( $orderId, $refundId ): void {
		$order = wc_get_order( $orderId );
		if ( $order && null !== ( new DocumentState( $order ) )->id() ) {
			as_enqueue_async_action( self::ISSUE_CREDIT, array( 'refund_id' => (int) $refundId ), self::GROUP, true );
		}
	}

	/**
	 * Queues issuing the order's invoice unless it exists or is on its way.
	 *
	 * @param int $orderId Order id.
	 */
	public function queueInvoice( int $orderId ): bool {
		$order = wc_get_order( $orderId );
		if ( ! $order || $order instanceof \WC_Order_Refund ) {
			return false;
		}
		$state = new DocumentState( $order );
		if ( null !== $state->id() || $state->isInProgress() ) {
			return false;
		}
		$state->save( array( DocumentState::META_STATUS => DocumentState::SENDING, DocumentState::META_MESSAGE => null ) );
		as_enqueue_async_action( self::ISSUE_INVOICE, array( 'order_id' => $orderId ), self::GROUP, true );

		return true;
	}

	/**
	 * Job: sends the order's invoice.
	 *
	 * @param int $orderId Order id.
	 */
	public function issueInvoice( $orderId ): void {
		$order = wc_get_order( (int) $orderId );
		if ( ! $order ) {
			return;
		}
		$state = new DocumentState( $order );
		if ( null !== $state->id() ) {
			return; // Already issued (e.g. a duplicate job).
		}

		try {
			$document = $this->mapper->invoice( $order );
		} catch ( MappingError $e ) {
			$this->needsAttention( $order, $state, $e->getMessage() );

			return;
		}

		$this->send( $order, $order, $state, 'invoice', $document, self::ISSUE_INVOICE, array( 'order_id' => $order->get_id() ) );
	}

	/**
	 * Job: sends the credit note of a refund.
	 *
	 * @param int $refundId Refund id.
	 */
	public function issueCreditNote( $refundId ): void {
		$refund = wc_get_order( (int) $refundId );
		if ( ! $refund instanceof \WC_Order_Refund ) {
			return;
		}
		$order = wc_get_order( $refund->get_parent_id() );
		$state = new DocumentState( $refund );
		if ( ! $order || null !== $state->id() ) {
			return;
		}
		$invoiceId = ( new DocumentState( $order ) )->id();
		if ( null === $invoiceId ) {
			return;
		}

		try {
			$document = $this->mapper->creditNote( $refund, $order, $invoiceId );
		} catch ( MappingError $e ) {
			$this->needsAttention( $order, $state, $e->getMessage() );

			return;
		}

		$this->send( $refund, $order, $state, 'credit_note', $document, self::ISSUE_CREDIT, array( 'refund_id' => $refund->get_id() ) );
	}

	/**
	 * Job: refreshes one document's status from the API.
	 *
	 * @param int    $objectId Order or refund id.
	 * @param string $type     invoice | credit_note.
	 */
	public function refresh( $objectId, $type = 'invoice' ): void {
		$object = wc_get_order( (int) $objectId );
		if ( ! $object || null === $this->client ) {
			return;
		}
		$state = new DocumentState( $object );
		$id    = $state->id();
		if ( null === $id ) {
			return;
		}

		try {
			$document = $this->client->get( $type, $id );
		} catch ( ApiError $e ) {
			if ( ! $e->isRetryable() ) {
				$this->log( 'warning', "Refreshing {$type} {$id} failed: {$e->errorCode} {$e->getMessage()}" );
			}

			return;
		}

		$this->apply( $object, $state, $type, $document );
	}

	/**
	 * Job: refreshes documents still in progress (oldest checks first, in small batches).
	 */
	public function syncPending(): void {
		if ( null === $this->client ) {
			return;
		}
		$objects = wc_get_orders(
			array(
				'type'       => array( 'shop_order', 'shop_order_refund' ),
				'limit'      => 25,
				'orderby'    => 'modified',
				'order'      => 'ASC',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded batch.
					array(
						'key'     => DocumentState::META_STATUS,
						'value'   => DocumentState::IN_PROGRESS,
						'compare' => 'IN',
					),
				),
			)
		);
		foreach ( $objects as $object ) {
			$this->refresh( $object->get_id(), $object instanceof \WC_Order_Refund ? 'credit_note' : 'invoice' );
		}
	}

	/**
	 * Creates the document; recovers the existing one when the store already created it.
	 *
	 * @param \WC_Abstract_Order   $object   Order or refund holding the state.
	 * @param \WC_Order            $order    Order receiving notes.
	 * @param DocumentState        $state    State of $object.
	 * @param string               $type     Document type.
	 * @param array<string, mixed> $document Mapper result.
	 * @param string               $hook     Job to repeat on transient failures.
	 * @param array<string, int>   $args     Job arguments.
	 */
	private function send( $object, $order, DocumentState $state, string $type, array $document, string $hook, array $args ): void {
		if ( null === $this->client ) {
			$this->needsAttention( $order, $state, __( 'FatooraBridge is not connected. Enter the API URL and key in WooCommerce → Settings → FatooraBridge.', 'fatoorabridge-for-woocommerce' ) );

			return;
		}

		try {
			$created = $this->client->create( $type, $document['payload'], $document['idempotency_key'] );
		} catch ( ApiError $e ) {
			if ( 'DUPLICATE_EXTERNAL_REFERENCE' === $e->errorCode ) {
				$existing = $this->client->findByExternalRef( $type, $document['external_ref'] );
				if ( null !== $existing ) {
					$this->apply( $object, $state, $type, $existing );

					return;
				}
			}
			if ( $e->isRetryable() && $state->attempts() < self::MAX_ATTEMPTS ) {
				$attempt = $state->attempts() + 1;
				$state->save(
					array(
						DocumentState::META_STATUS   => DocumentState::SENDING,
						DocumentState::META_ATTEMPTS => $attempt,
						DocumentState::META_MESSAGE  => $e->getMessage(),
					)
				);
				as_schedule_single_action( time() + max( (int) $e->retryAfter, 60 * ( 2 ** $attempt ) ), $hook, $args, self::GROUP );

				return;
			}

			$this->needsAttention( $order, $state, $this->describe( $e ), $this->issuesFromDetails( $e->details ) );

			return;
		}

		$this->apply( $object, $state, $type, $created );
		as_schedule_single_action( time() + 60, self::REFRESH, array( $object->get_id(), $type ), self::GROUP );
	}

	/**
	 * Stores a document returned by the API and adds an order note when the status changes.
	 *
	 * @param \WC_Abstract_Order   $object   Order or refund.
	 * @param DocumentState        $state    State.
	 * @param string               $type     Document type.
	 * @param array<string, mixed> $document API document.
	 */
	private function apply( $object, DocumentState $state, string $type, array $document ): void {
		$status = (string) ( $document['status'] ?? '' );
		$fields = array(
			DocumentState::META_ID       => (string) ( $document['id'] ?? '' ),
			DocumentState::META_STATUS   => $status,
			DocumentState::META_NUMBER   => (string) ( $document['number'] ?? '' ),
			DocumentState::META_ENV      => (string) ( $document['environment'] ?? '' ),
			DocumentState::META_ATTEMPTS => null,
			DocumentState::META_MESSAGE  => null,
		);

		if ( null !== $this->client && in_array( $status, array( 'VALIDATION_FAILED', 'REJECTED' ), true ) ) {
			$fields[ DocumentState::META_ISSUES ] = $this->validationIssues( $type, (string) $document['id'] );
		}
		if ( null !== $this->client && in_array( $status, DocumentState::FINAL, true ) && null === $state->qrSvg() ) {
			try {
				$fields[ DocumentState::META_QR ] = base64_encode( $this->client->file( $type, (string) $document['id'], 'qr.svg' )['body'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- shown as a data URI.
			} catch ( ApiError $e ) {
				$this->log( 'warning', "QR code for {$document['id']} not cached: {$e->errorCode}" );
			}
		}

		if ( $state->save( $fields ) ) {
			$order = $object instanceof \WC_Order_Refund ? wc_get_order( $object->get_parent_id() ) : $object;
			$label = 'credit_note' === $type ? __( 'Credit note', 'fatoorabridge-for-woocommerce' ) : __( 'E-invoice', 'fatoorabridge-for-woocommerce' );
			if ( $order ) {
				/* translators: 1: "E-invoice" or "Credit note", 2: document number, 3: status */
				$order->add_order_note( sprintf( __( '%1$s %2$s: %3$s', 'fatoorabridge-for-woocommerce' ), $label, (string) ( $document['number'] ?? '' ), StatusLabels::label( $status ) ) );
			}
		}
	}

	/**
	 * Marks the order as needing the merchant and records why.
	 *
	 * @param \WC_Order                        $order   Order receiving the note.
	 * @param DocumentState                    $state   State to update.
	 * @param string                           $message Explanation.
	 * @param list<array<string, string|null>> $issues  Field issues.
	 */
	private function needsAttention( $order, DocumentState $state, string $message, array $issues = array() ): void {
		$state->save(
			array(
				DocumentState::META_STATUS   => DocumentState::NEEDS_ATTENTION,
				DocumentState::META_MESSAGE  => $message,
				DocumentState::META_ISSUES   => $issues,
				DocumentState::META_ATTEMPTS => null,
			)
		);
		/* translators: %s: explanation */
		$order->add_order_note( sprintf( __( 'E-invoice not issued: %s', 'fatoorabridge-for-woocommerce' ), $message ) );
		$this->log( 'notice', "Order {$order->get_id()} needs attention: {$message}" );
	}

	/**
	 * Issues of the latest validation, flattened.
	 *
	 * @param string $type Document type.
	 * @param string $id   Document id.
	 * @return list<array<string, string|null>>
	 */
	private function validationIssues( string $type, string $id ): array {
		try {
			$report = $this->client->validation( $type, $id );
		} catch ( ApiError $e ) {
			return array();
		}
		$issues = array();
		foreach ( (array) ( $report['layers'] ?? array() ) as $layer ) {
			foreach ( (array) ( $layer['issues'] ?? array() ) as $issue ) {
				if ( 'error' === ( $issue['severity'] ?? 'error' ) ) {
					$issues[] = array(
						'code'     => (string) ( $issue['code'] ?? '' ),
						'message'  => (string) ( $issue['message'] ?? '' ),
						'solution' => isset( $issue['solution'] ) ? (string) $issue['solution'] : null,
					);
				}
			}
		}

		return array_slice( $issues, 0, 20 );
	}

	/**
	 * Issues from an API error's details.
	 *
	 * @param list<array<string, string|null>> $details Details.
	 * @return list<array<string, string|null>>
	 */
	private function issuesFromDetails( array $details ): array {
		return array_map(
			static fn ( array $detail ) => array(
				'code'     => (string) ( $detail['code'] ?? $detail['field'] ?? '' ),
				'message'  => (string) ( $detail['message'] ?? '' ),
				'solution' => isset( $detail['solution'] ) ? (string) $detail['solution'] : null,
			),
			array_slice( $details, 0, 20 )
		);
	}

	/**
	 * Merchant-facing description of an API error.
	 *
	 * @param ApiError $e Error.
	 */
	private function describe( ApiError $e ): string {
		$text = $e->getMessage();
		if ( null !== $e->requestId ) {
			/* translators: %s: request id */
			$text .= ' ' . sprintf( __( '(request %s)', 'fatoorabridge-for-woocommerce' ), $e->requestId );
		}

		return $text;
	}

	/**
	 * WooCommerce log.
	 *
	 * @param string $level   Level.
	 * @param string $message Message (never contains the API key).
	 */
	private function log( string $level, string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'fatoorabridge' ) );
		}
	}
}
