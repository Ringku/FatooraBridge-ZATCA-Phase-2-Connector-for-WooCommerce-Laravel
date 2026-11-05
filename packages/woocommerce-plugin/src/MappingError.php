<?php
/**
 * Order data that cannot become a correct invoice.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * The order cannot be turned into a correct document without the merchant's help (unmapped
 * tax class, VAT not charged on a standard-rated item, non-SAR currency without a rate, ...).
 * Nothing is sent; the message is shown on the order.
 */
final class MappingError extends \RuntimeException {}
