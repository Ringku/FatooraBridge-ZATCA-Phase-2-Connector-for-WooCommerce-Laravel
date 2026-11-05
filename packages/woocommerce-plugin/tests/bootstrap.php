<?php
/**
 * Unit test bootstrap: minimal WordPress, WooCommerce and Action Scheduler stand-ins, so the
 * plugin's own logic runs without a WordPress install. Anything rendering or hooking into
 * WordPress itself belongs in the WordPress test suite / E2E, not here.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'FATOORABRIDGE_WC_VERSION', 'test' );
define( 'MINUTE_IN_SECONDS', 60 );

require __DIR__ . '/../vendor/autoload.php';

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'FatooraBridge\\WooCommerce\\';
		if ( str_starts_with( $class_name, $prefix ) && ! str_starts_with( $class_name, $prefix . 'Tests\\' ) ) {
			$file = __DIR__ . '/../src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $file ) ) {
				require $file;
			}
		}
	}
);

/** State the stubs record, reset per test. */
final class WpStub {
	/** @var array<string, mixed> */
	public static array $options = array();
	/** @var list<array{url: string, args: array<string, mixed>}> */
	public static array $requests = array();
	/** @var list<array<string, mixed>|WP_Error> */
	public static array $responses = array();
	/** @var list<array{hook: string, args: array<mixed>, when: int|null}> */
	public static array $scheduled = array();
	/** @var array<int, WC_Abstract_Order> */
	public static array $orders = array();
	/** @var list<string> */
	public static array $logs = array();
	/** Real HTTP for the contract tests: fn (string $url, array $args): array|WP_Error. */
	public static ?Closure $transport = null;

	public static function reset(): void {
		self::$options   = array();
		self::$requests  = array();
		self::$responses = array();
		self::$scheduled = array();
		self::$orders    = array();
		self::$logs      = array();
	}

	/** Queues a JSON response for the next wp_remote_request(). */
	public static function respond( int $status, array $body, array $headers = array() ): void {
		self::$responses[] = array(
			'response' => array( 'code' => $status ),
			'body'     => json_encode( $body ),
			'headers'  => array_change_key_case( $headers ),
		);
	}
}

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_message(): string {
		return $this->message;
	}
	public function get_error_code(): string {
		return $this->code;
	}
}

function __( $text, $domain = null ) {
	return $text;
}
function _n( $single, $plural, $number, $domain = null ) {
	return 1 === $number ? $single : $plural;
}
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function get_option( $name, $default = false ) {
	return WpStub::$options[ $name ] ?? $default;
}
function update_option( $name, $value, $autoload = null ) {
	WpStub::$options[ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	unset( WpStub::$options[ $name ] );
	return true;
}
function wp_generate_uuid4() {
	return '6f1c2a5e-1111-4abc-9def-000000000001';
}
function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, $flags );
}
function wp_strip_all_tags( $text ) {
	return trim( strip_tags( (string) $text ) );
}
function get_locale() {
	return 'ar';
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
function wp_remote_request( $url, $args ) {
	WpStub::$requests[] = array(
		'url'  => $url,
		'args' => $args,
	);
	if ( null !== WpStub::$transport ) {
		return ( WpStub::$transport )( $url, $args );
	}
	return array_shift( WpStub::$responses ) ?? new WP_Error( 'http_request_failed', 'No stub response' );
}
function wp_remote_retrieve_response_code( $response ) {
	return $response['response']['code'] ?? '';
}
function wp_remote_retrieve_body( $response ) {
	return $response['body'] ?? '';
}
function wp_remote_retrieve_header( $response, $header ) {
	return $response['headers'][ strtolower( $header ) ] ?? '';
}
function esc_url_raw( $url, $protocols = null ) {
	return filter_var( $url, FILTER_VALIDATE_URL ) ? $url : '';
}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function sanitize_title( $title ) {
	return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $title ) ), '-' );
}
function sanitize_text_field( $text ) {
	return trim( strip_tags( (string) $text ) );
}
function untrailingslashit( $value ) {
	return rtrim( (string) $value, '/\\' );
}
function wc_get_order( $id ) {
	return WpStub::$orders[ (int) $id ] ?? false;
}
function wc_get_logger() {
	return new class() {
		public function log( $level, $message, $context = array() ) {
			WpStub::$logs[] = "{$level}: {$message}";
		}
	};
}
function as_enqueue_async_action( $hook, $args = array(), $group = '', $unique = false ) {
	WpStub::$scheduled[] = array( 'hook' => $hook, 'args' => $args, 'when' => null );
	return 1;
}
function as_schedule_single_action( $timestamp, $hook, $args = array(), $group = '' ) {
	WpStub::$scheduled[] = array( 'hook' => $hook, 'args' => $args, 'when' => $timestamp );
	return 1;
}

/** Order item stand-ins with the getters the plugin uses. */
class WC_Order_Item {
	public function __construct( protected array $data ) {}
	public function get_name() {
		return $this->data['name'] ?? '';
	}
	public function get_total() {
		return (string) ( $this->data['total'] ?? '0' );
	}
	public function get_total_tax() {
		return (string) ( $this->data['tax'] ?? '0' );
	}
	public function get_tax_class() {
		return $this->data['tax_class'] ?? '';
	}
}
class WC_Order_Item_Product extends WC_Order_Item {
	public function get_quantity() {
		return $this->data['qty'] ?? 1;
	}
	public function get_subtotal() {
		return (string) ( $this->data['subtotal'] ?? $this->data['total'] ?? '0' );
	}
}
class WC_Order_Item_Shipping extends WC_Order_Item {}
class WC_Order_Item_Fee extends WC_Order_Item {}

/** Orders and refunds: meta storage, items and the getters the plugin uses. */
abstract class WC_Abstract_Order {
	public array $meta   = array();
	public array $notes  = array();
	public int $saves    = 0;
	/** @var array<string, list<WC_Order_Item>> */
	public array $items  = array( 'line_item' => array(), 'shipping' => array(), 'fee' => array() );

	public function __construct( public array $data = array() ) {
		WpStub::$orders[ $this->get_id() ] = $this;
	}
	public function get_id() {
		return (int) ( $this->data['id'] ?? 1 );
	}
	public function get_items( $type = 'line_item' ) {
		return $this->items[ $type ] ?? array();
	}
	public function get_meta( $key ) {
		return $this->meta[ $key ] ?? '';
	}
	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}
	public function delete_meta_data( $key ) {
		unset( $this->meta[ $key ] );
	}
	public function save() {
		++$this->saves;
		return $this->get_id();
	}
	public function get_currency() {
		return $this->data['currency'] ?? 'SAR';
	}
	public function get_date_created() {
		return new DateTimeImmutable( $this->data['created'] ?? '2026-11-01T07:30:00Z' );
	}
}
class WC_Order extends WC_Abstract_Order {
	public function get_order_number() {
		return (string) ( $this->data['number'] ?? $this->get_id() );
	}
	public function get_date_paid() {
		return isset( $this->data['paid'] ) ? new DateTimeImmutable( $this->data['paid'] ) : null;
	}
	public function get_date_completed() {
		return isset( $this->data['completed'] ) ? new DateTimeImmutable( $this->data['completed'] ) : null;
	}
	public function get_payment_method() {
		return $this->data['payment_method'] ?? 'cod';
	}
	public function add_order_note( $note ) {
		$this->notes[] = $note;
	}
	public function get_refunds() {
		return array();
	}
	public function __call( $name, $args ) {
		if ( str_starts_with( $name, 'get_billing_' ) ) {
			return $this->data['billing'][ substr( $name, 12 ) ] ?? '';
		}
		throw new BadMethodCallException( $name );
	}
}
class WC_Order_Refund extends WC_Abstract_Order {
	public function get_parent_id() {
		return (int) ( $this->data['parent_id'] ?? 0 );
	}
	public function get_amount() {
		return (string) ( $this->data['amount'] ?? '0' );
	}
	public function get_reason() {
		return $this->data['reason'] ?? '';
	}
}
