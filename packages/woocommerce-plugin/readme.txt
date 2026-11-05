=== FatooraBridge for WooCommerce ===
Contributors: fatoorabridge
Tags: zatca, e-invoicing, fatoora, saudi arabia, vat
Requires at least: 6.5
Tested up to: 6.8
Requires PHP: 8.1
Stable tag: 0.1.0
WC requires at least: 8.6
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Issues ZATCA Phase 2 e-invoices for WooCommerce orders and refunds through the FatooraBridge API.

== Description ==

FatooraBridge for WooCommerce sends your orders to the FatooraBridge API, which builds the UBL XML, validates it, applies the cryptographic stamp and QR code, and reports or clears it with ZATCA. The plugin itself never handles XML, keys or ZATCA calls.

This plugin is not affiliated with, endorsed or certified by the Zakat, Tax and Customs Authority (ZATCA).

* Orders become simplified tax invoices; orders with a buyer VAT number become standard tax invoices.
* Refunds become credit notes that reference the original invoice.
* Issuing runs in the background (Action Scheduler), never during checkout.
* Order screen: status, QR code, validation issues with the suggested fix, PDF and XML download, retry.
* Optional checkout fields for business buyers (VAT number, building number, district, region), on the classic and the block checkout.
* Shoppers see the invoice number, QR code and a PDF download on their order page.
* Compatible with High-Performance Order Storage (HPOS).
* Arabic and English.

You need a FatooraBridge account and an API key.

== Installation ==

1. Upload the plugin and activate it (WooCommerce must be active).
2. Go to WooCommerce → Settings → FatooraBridge.
3. Enter the API URL and an API key from the FatooraBridge dashboard (Developers → API keys). Start with a test key.
4. Map each tax class to a VAT category. Zero-rated, exempt and out-of-scope categories need a VAT exemption reason code.
5. Choose when invoices are issued (for example when an order is processing or completed) and press "Test connection".

== Frequently Asked Questions ==

= Why was an order not sent? =

The order screen explains it, for example an unmapped tax class, VAT not charged on a standard-rated product, or an order in a currency other than SAR. Fix it and press "Try again".

= Where is the API key stored? =

In the WordPress options table, encrypted with a key derived from your site's AUTH_KEY and SECURE_AUTH_SALT. It is never shown again or sent to the browser. If you change those salts, enter the key again.

= Are other currencies supported? =

Not yet: invoices need an exchange rate to SAR, which the plugin does not set. Orders in other currencies are marked "Needs attention".

== Changelog ==

= 0.1.0 =
* First version: invoices for orders, credit notes for refunds, order screen, checkout fields, shopper downloads, Arabic translation.
