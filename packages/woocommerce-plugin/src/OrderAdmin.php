<?php
/**
 * Order screens.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Status column, order meta box (status, QR code, issues with fixes, actions), bulk action and
 * file downloads. Works with HPOS and with the legacy posts screen.
 */
final class OrderAdmin {

	private const ACTION_ISSUE = 'fatoorabridge_issue';
	private const ACTION_FILE  = 'fatoorabridge_file';
	private const BULK         = 'fatoorabridge_issue';
	private const CAPABILITY   = 'edit_shop_orders';

	/**
	 * Constructor.
	 *
	 * @param DocumentSync   $sync   Sync service.
	 * @param ApiClient|null $client Client.
	 */
	public function __construct( private DocumentSync $sync, private ?ApiClient $client ) {}

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		// HPOS screen.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'addColumn' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'renderColumn' ), 10, 2 );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( $this, 'addBulkAction' ) );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( $this, 'handleBulkAction' ), 10, 3 );
		// Legacy posts screen.
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'addColumn' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'renderColumn' ), 10, 2 );
		add_filter( 'bulk_actions-edit-shop_order', array( $this, 'addBulkAction' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( $this, 'handleBulkAction' ), 10, 3 );

		add_action( 'add_meta_boxes', array( $this, 'addMetaBox' ) );
		add_action( 'admin_post_' . self::ACTION_ISSUE, array( $this, 'handleIssue' ) );
		add_action( 'admin_post_' . self::ACTION_FILE, array( $this, 'handleFile' ) );
		add_action( 'admin_notices', array( $this, 'bulkNotice' ) );
		add_action( 'admin_head', array( $this, 'styles' ) );
	}

	/**
	 * Adds the status column after the order status.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public function addColumn( $columns ) {
		$result = array();
		foreach ( $columns as $key => $label ) {
			$result[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$result['fatoorabridge'] = __( 'E-invoice', 'fatoorabridge-for-woocommerce' );
			}
		}

		return $result + array( 'fatoorabridge' => __( 'E-invoice', 'fatoorabridge-for-woocommerce' ) );
	}

	/**
	 * Renders the status column.
	 *
	 * @param string        $column Column key.
	 * @param int|\WC_Order $order  Order or post id.
	 */
	public function renderColumn( $column, $order ): void {
		if ( 'fatoorabridge' !== $column ) {
			return;
		}
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order );
		if ( $order ) {
			$this->badge( ( new DocumentState( $order ) )->status() );
		}
	}

	/**
	 * Adds the bulk action.
	 *
	 * @param array<string, string> $actions Actions.
	 * @return array<string, string>
	 */
	public function addBulkAction( $actions ) {
		$actions[ self::BULK ] = __( 'Issue e-invoices', 'fatoorabridge-for-woocommerce' );

		return $actions;
	}

	/**
	 * Queues invoices for the selected orders.
	 *
	 * @param string    $redirect Redirect URL.
	 * @param string    $action   Action.
	 * @param list<int> $ids      Order ids.
	 */
	public function handleBulkAction( $redirect, $action, $ids ): string {
		if ( self::BULK !== $action || ! current_user_can( self::CAPABILITY ) ) {
			return $redirect;
		}
		$queued = 0;
		foreach ( (array) $ids as $id ) {
			$queued += $this->sync->queueInvoice( (int) $id ) ? 1 : 0;
		}

		return add_query_arg( 'fatoorabridge_queued', $queued, $redirect );
	}

	/**
	 * Notice after the bulk action.
	 */
	public function bulkNotice(): void {
		if ( ! isset( $_GET['fatoorabridge_queued'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			return;
		}
		$count = absint( $_GET['fatoorabridge_queued'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		/* translators: %d: number of orders */
		$text = sprintf( _n( '%d order queued for an e-invoice.', '%d orders queued for e-invoices.', $count, 'fatoorabridge-for-woocommerce' ), $count );
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Adds the meta box on both order screens.
	 */
	public function addMetaBox(): void {
		$screen = class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled()
			? wc_get_page_screen_id( 'shop-order' )
			: 'shop_order';
		add_meta_box( 'fatoorabridge', __( 'ZATCA e-invoice', 'fatoorabridge-for-woocommerce' ), array( $this, 'renderMetaBox' ), $screen, 'side', 'high' );
	}

	/**
	 * Renders the meta box.
	 *
	 * @param \WP_Post|\WC_Order $object Order or post.
	 */
	public function renderMetaBox( $object ): void {
		$order = $object instanceof \WC_Order ? $object : wc_get_order( $object->ID );
		if ( ! $order ) {
			return;
		}
		$state = new DocumentState( $order );

		echo '<div class="fb-box">';
		$this->badge( $state->status() );
		if ( null !== $state->number() ) {
			echo '<p class="fb-number" dir="ltr">' . esc_html( $state->number() ) . '</p>';
		}
		if ( 'test' === $order->get_meta( DocumentState::META_ENV ) ) {
			echo '<p class="fb-test">' . esc_html__( 'Test environment: not a valid tax invoice.', 'fatoorabridge-for-woocommerce' ) . '</p>';
		}
		if ( null !== $state->qrSvg() ) {
			echo '<img class="fb-qr" alt="' . esc_attr__( 'QR code', 'fatoorabridge-for-woocommerce' ) . '" src="data:image/svg+xml;base64,' . esc_attr( $state->qrSvg() ) . '">';
		}
		if ( null !== $state->message() ) {
			echo '<p class="fb-message">' . esc_html( $state->message() ) . '</p>';
		}
		$this->issues( $state->issues() );

		echo '<p class="fb-actions">';
		if ( null === $state->id() && ! $state->isInProgress() ) {
			$this->actionButton( self::ACTION_ISSUE, $order->get_id(), array(), null === $state->status() ? __( 'Issue e-invoice', 'fatoorabridge-for-woocommerce' ) : __( 'Try again', 'fatoorabridge-for-woocommerce' ), 'button-primary' );
		}
		if ( 'FAILED' === $state->status() ) {
			$this->actionButton( self::ACTION_ISSUE, $order->get_id(), array( 'retry' => '1' ), __( 'Retry sending', 'fatoorabridge-for-woocommerce' ), 'button-primary' );
		}
		if ( null !== $state->id() && ! in_array( $state->status(), array( 'QUEUED', 'VALIDATION_FAILED', DocumentState::SENDING ), true ) ) {
			$this->actionButton( self::ACTION_FILE, $order->get_id(), array( 'file' => 'pdf' ), __( 'PDF', 'fatoorabridge-for-woocommerce' ) );
			$this->actionButton( self::ACTION_FILE, $order->get_id(), array( 'file' => 'xml' ), __( 'XML', 'fatoorabridge-for-woocommerce' ) );
		}
		echo '</p>';

		foreach ( $order->get_refunds() as $refund ) {
			$refundState = new DocumentState( $refund );
			if ( null === $refundState->status() ) {
				continue;
			}
			echo '<div class="fb-refund"><strong>' . esc_html__( 'Credit note', 'fatoorabridge-for-woocommerce' ) . '</strong> ';
			$this->badge( $refundState->status() );
			if ( null !== $refundState->message() ) {
				echo '<p class="fb-message">' . esc_html( $refundState->message() ) . '</p>';
			}
			$this->issues( $refundState->issues() );
			if ( $refundState->isFinal() ) {
				$this->actionButton( self::ACTION_FILE, $refund->get_id(), array( 'file' => 'pdf' ), __( 'PDF', 'fatoorabridge-for-woocommerce' ) );
			}
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * Admin action: issue (or retry) the order's invoice.
	 */
	public function handleIssue(): void {
		$orderId = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked next.
		$this->authorize( $orderId );
		$order = wc_get_order( $orderId );
		$state = $order ? new DocumentState( $order ) : null;

		if ( $order && $state && isset( $_GET['retry'] ) && null !== $state->id() && null !== $this->client ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked in authorize().
			try {
				$this->client->retry( 'invoice', $state->id() );
				$state->save( array( DocumentState::META_STATUS => 'RETRYING' ) );
				as_schedule_single_action( time() + 60, DocumentSync::REFRESH, array( $orderId, 'invoice' ), DocumentSync::GROUP );
			} catch ( ApiError $e ) {
				$state->save( array( DocumentState::META_MESSAGE => $e->getMessage() ) );
			}
		} elseif ( $order && $state && ! $state->isInProgress() ) {
			$state->save( array( DocumentState::META_STATUS => null, DocumentState::META_MESSAGE => null, DocumentState::META_ISSUES => null ) );
			$this->sync->queueInvoice( $orderId );
		}

		wp_safe_redirect( wp_get_referer() ?: admin_url() );
		exit;
	}

	/**
	 * Admin action: streams the PDF or XML of an order's invoice or a refund's credit note.
	 */
	public function handleFile(): void {
		$objectId = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked next.
		$this->authorize( $objectId );
		$file   = isset( $_GET['file'] ) && 'xml' === $_GET['file'] ? 'xml' : 'pdf'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked in authorize().
		$object = wc_get_order( $objectId );
		$id     = $object ? ( new DocumentState( $object ) )->id() : null;
		if ( null === $id || null === $this->client ) {
			wp_die( esc_html__( 'No e-invoice for this order yet.', 'fatoorabridge-for-woocommerce' ), '', array( 'response' => 404 ) );
		}

		self::stream( $this->client, $object instanceof \WC_Order_Refund ? 'credit_note' : 'invoice', $id, $file );
	}

	/**
	 * Sends a document file to the browser.
	 *
	 * @param ApiClient $client Client.
	 * @param string    $type   Document type.
	 * @param string    $id     Document id.
	 * @param string    $file   pdf | xml.
	 */
	public static function stream( ApiClient $client, string $type, string $id, string $file ): void {
		try {
			$download = $client->file( $type, $id, $file );
		} catch ( ApiError $e ) {
			wp_die( esc_html( $e->getMessage() ), '', array( 'response' => 503 === $e->status ? 503 : 502 ) );
		}
		$name = sanitize_file_name( $download['filename'] ?? ( $id . '.' . $file ) );
		nocache_headers();
		header( 'Content-Type: ' . ( 'pdf' === $file ? 'application/pdf' : 'application/xml; charset=UTF-8' ) );
		header( 'Content-Disposition: ' . ( 'pdf' === $file ? 'inline' : 'attachment' ) . '; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $download['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary file from the API.
		exit;
	}

	/**
	 * Admin styles for the badges and meta box.
	 */
	public function styles(): void {
		echo '<style>
			.fb-badge{display:inline-block;padding:2px 8px;border-radius:3px;font-size:12px;line-height:18px;white-space:nowrap}
			.fb-ok{background:#e6f2ec;color:#0d5c3f}.fb-warn{background:#fbf1dc;color:#7a5600}.fb-bad{background:#fbe9e7;color:#9b1c1c}.fb-neutral{background:#f0f0f1;color:#50575e}
			.fb-box .fb-number{font-family:monospace;margin:.5em 0}.fb-box .fb-qr{display:block;width:140px;height:140px;margin:.5em 0;border:1px solid #dcdcde;padding:4px;background:#fff}
			.fb-box .fb-test{color:#7a5600}.fb-box .fb-message{color:#9b1c1c}.fb-box .fb-issues{margin:.5em 0;padding-inline-start:1.2em;list-style:disc}
			.fb-box .fb-issues code{font-size:11px}.fb-box .fb-actions .button{margin:0 0 4px}.fb-refund{border-top:1px solid #dcdcde;margin-top:.8em;padding-top:.6em}
		</style>';
	}

	/**
	 * Status badge.
	 *
	 * @param string|null $status Status.
	 */
	private function badge( ?string $status ): void {
		echo '<span class="fb-badge fb-' . esc_attr( StatusLabels::tone( $status ) ) . '">' . esc_html( StatusLabels::label( $status ) ) . '</span>';
	}

	/**
	 * Issue list with the suggested fix.
	 *
	 * @param list<array<string, string|null>> $issues Issues.
	 */
	private function issues( array $issues ): void {
		if ( array() === $issues ) {
			return;
		}
		echo '<ul class="fb-issues">';
		foreach ( $issues as $issue ) {
			echo '<li><code dir="ltr">' . esc_html( (string) $issue['code'] ) . '</code> ' . esc_html( (string) $issue['message'] );
			if ( ! empty( $issue['solution'] ) ) {
				echo '<br><em>' . esc_html( (string) $issue['solution'] ) . '</em>';
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Button to an admin-post action, with a nonce bound to the object.
	 *
	 * @param string                $action   Action.
	 * @param int                   $objectId Order or refund id.
	 * @param array<string, string> $args     Extra query args.
	 * @param string                $label    Label.
	 * @param string                $class    Extra CSS class.
	 */
	private function actionButton( string $action, int $objectId, array $args, string $label, string $class = '' ): void {
		$url = wp_nonce_url( add_query_arg( array_merge( array( 'action' => $action, 'order_id' => $objectId ), $args ), admin_url( 'admin-post.php' ) ), $action . '_' . $objectId );
		echo '<a class="button ' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a> ';
	}

	/**
	 * Capability and nonce check for an order action.
	 *
	 * @param int $objectId Order or refund id.
	 */
	private function authorize( int $objectId ): void {
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'fatoorabridge-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action . '_' . $objectId );
	}
}
