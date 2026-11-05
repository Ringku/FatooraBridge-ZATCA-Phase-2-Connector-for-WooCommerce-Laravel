<?php
/**
 * Uninstall: removes settings and the stored API key. Order meta (e-invoice ids, numbers,
 * statuses) stays with the orders, because it belongs to the store's tax records. The store id
 * stays too: it is part of every document's external reference, so a reinstalled plugin can
 * never issue a second invoice for an order.
 *
 * @package FatooraBridge\WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'fatoorabridge_settings' );
delete_option( 'fatoorabridge_api_key' );
delete_transient( 'fatoorabridge_connection_test' );
