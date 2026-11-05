<?php
/**
 * What the shopper sees.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * E-invoice number, QR code and PDF download on the order page (My Account and order-received),
 * and the invoice number in order emails, once ZATCA accepted the invoice.
 */
final class CustomerView {

	private const ACTION = 'fatoorabridge_customer_pdf';

	/**
	 * Constructor.
	 *
	 * @param ApiClient|null $client Client.
	 */
	public function __construct( private ?ApiClient $client ) {}

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'orderDetails' ) );
		add_action( 'woocommerce_email_order_meta', array( $this, 'emailMeta' ), 20, 3 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'download' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'download' ) );
	}

	/**
	 * Order page block.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function orderDetails( $order ): void {
		$state = new DocumentState( $order );
		if ( ! $state->isFinal() ) {
			return;
		}
		$url = add_query_arg(
			array(
				'action'   => self::ACTION,
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
			),
			admin_url( 'admin-post.php' )
		);
		?>
		<section class="woocommerce-fatoorabridge">
			<h2><?php esc_html_e( 'E-invoice', 'fatoorabridge-for-woocommerce' ); ?></h2>
			<p><?php esc_html_e( 'Invoice number:', 'fatoorabridge-for-woocommerce' ); ?> <bdi dir="ltr"><?php echo esc_html( (string) $state->number() ); ?></bdi></p>
			<?php if ( null !== $state->qrSvg() ) : ?>
				<img src="data:image/svg+xml;base64,<?php echo esc_attr( $state->qrSvg() ); ?>" alt="<?php esc_attr_e( 'Invoice QR code', 'fatoorabridge-for-woocommerce' ); ?>" width="140" height="140" style="background:#fff;padding:4px;border:1px solid #ddd">
			<?php endif; ?>
			<p><a class="button" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Download invoice (PDF)', 'fatoorabridge-for-woocommerce' ); ?></a></p>
		</section>
		<?php
	}

	/**
	 * Invoice number in order emails.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sentToAdmin   Admin email.
	 * @param bool      $plainText     Plain text email.
	 */
	public function emailMeta( $order, $sentToAdmin, $plainText ): void {
		$state = new DocumentState( $order );
		if ( ! $state->isFinal() ) {
			return;
		}
		/* translators: %s: invoice number */
		$line = sprintf( __( 'E-invoice number: %s', 'fatoorabridge-for-woocommerce' ), (string) $state->number() );
		echo $plainText ? esc_html( $line ) . "\n" : '<p>' . esc_html( $line ) . '</p>';
	}

	/**
	 * Streams the invoice PDF to the order's owner (logged in) or to whoever holds the order key.
	 */
	public function download(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- authorized by order ownership or the secret order key.
		$order = wc_get_order( isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0 );
		$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$owner = $order && is_user_logged_in() && (int) $order->get_customer_id() === get_current_user_id();
		$keyed = $order && '' !== $key && hash_equals( (string) $order->get_order_key(), $key );
		if ( ! $order || ! ( $owner || $keyed ) || $order instanceof \WC_Order_Refund ) {
			wp_die( esc_html__( 'This invoice is not available.', 'fatoorabridge-for-woocommerce' ), '', array( 'response' => 404 ) );
		}

		$state = new DocumentState( $order );
		if ( ! $state->isFinal() || null === $this->client ) {
			wp_die( esc_html__( 'This invoice is not available yet.', 'fatoorabridge-for-woocommerce' ), '', array( 'response' => 404 ) );
		}

		OrderAdmin::stream( $this->client, 'invoice', (string) $state->id(), 'pdf' );
	}
}
