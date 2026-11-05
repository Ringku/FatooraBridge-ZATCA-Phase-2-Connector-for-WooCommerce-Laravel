<?php
/**
 * Plugin bootstrap.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin's services into WordPress and WooCommerce.
 */
final class Plugin {

	/**
	 * Instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Singleton.
	 */
	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/**
	 * Registers everything once WooCommerce is loaded.
	 */
	public function boot(): void {
		// Translations load on init (WordPress 6.7+ warns when they load earlier).
		add_action( 'init', static fn () => load_plugin_textdomain( 'fatoorabridge-for-woocommerce', false, dirname( plugin_basename( FATOORABRIDGE_WC_FILE ) ) . '/languages' ) );

		$settings = new Settings();
		$client   = ApiClient::fromSettings( $settings );
		$sync     = new DocumentSync( $settings, new OrderMapper( $settings, Settings::siteId() ), $client );

		$sync->register();
		( new CheckoutFields( $settings ) )->register();
		( new CustomerView( $client ) )->register();

		if ( is_admin() ) {
			( new SettingsPage() )->register();
			( new OrderAdmin( $sync, $client ) )->register();
			add_filter( 'plugin_action_links_' . plugin_basename( FATOORABRIDGE_WC_FILE ), array( $this, 'actionLinks' ) );
			add_action( 'admin_notices', array( $this, 'notConnectedNotice' ) );
		}
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param list<string> $links Links.
	 * @return list<string>
	 */
	public function actionLinks( $links ) {
		array_unshift( $links, '<a href="' . esc_url( SettingsPage::url() ) . '">' . esc_html__( 'Settings', 'fatoorabridge-for-woocommerce' ) . '</a>' );

		return $links;
	}

	/**
	 * Reminder on WooCommerce screens until the store is connected.
	 */
	public function notConnectedNotice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! current_user_can( 'manage_woocommerce' ) || ( new Settings() )->isConnected() || ! $screen || ! str_contains( (string) $screen->id, 'woocommerce' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . wp_kses(
			sprintf(
				/* translators: %s: settings URL */
				__( 'FatooraBridge is not connected yet, so no e-invoices are issued. <a href="%s">Connect your store</a>.', 'fatoorabridge-for-woocommerce' ),
				esc_url( SettingsPage::url() )
			),
			array( 'a' => array( 'href' => array() ) )
		) . '</p></div>';
	}

	/**
	 * Activation: creates the store id.
	 */
	public static function activate(): void {
		Settings::siteId();
	}

	/**
	 * Deactivation: removes scheduled jobs (order data is kept).
	 */
	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), DocumentSync::GROUP );
		}
	}
}
