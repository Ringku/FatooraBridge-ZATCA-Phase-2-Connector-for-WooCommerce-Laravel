<?php
/**
 * Plugin Name:          FatooraBridge for WooCommerce
 * Plugin URI:           https://github.com/Ringku/FatooraBridge-ZATCA-Phase-2-Connector-for-WooCommerce-Laravel
 * Description:          Issues ZATCA e-invoices (Phase 2) for WooCommerce orders and refunds through the FatooraBridge API. Not affiliated with ZATCA.
 * Version:              0.1.0
 * Requires at least:    6.5
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.6
 * Author:               FatooraBridge
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          fatoorabridge-for-woocommerce
 * Domain Path:          /languages
 *
 * @package FatooraBridge\WooCommerce
 */

defined( 'ABSPATH' ) || exit;

const FATOORABRIDGE_WC_VERSION = '0.1.0';
const FATOORABRIDGE_WC_FILE    = __FILE__;

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'FatooraBridge\\WooCommerce\\';
		if ( str_starts_with( $class_name, $prefix ) ) {
			$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $file ) ) {
				require $file;
			}
		}
	}
);

// HPOS and the block checkout are supported.
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', FATOORABRIDGE_WC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', FATOORABRIDGE_WC_FILE, true );
		}
	}
);

register_activation_hook( __FILE__, array( \FatooraBridge\WooCommerce\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \FatooraBridge\WooCommerce\Plugin::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		\FatooraBridge\WooCommerce\Plugin::instance()->boot();
	}
);
