<?php
/**
 * Encryption of the API key at rest.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts secrets stored in wp_options with libsodium (XSalsa20-Poly1305). The key is derived
 * from the site's AUTH_KEY and SECURE_AUTH_SALT, so a copied database alone does not reveal the
 * API key. Rotating those salts makes stored secrets unreadable: the merchant enters the key again.
 */
final class SecretBox {

	private const PREFIX = 'fbsb1:';

	/**
	 * Derivation input (normally AUTH_KEY . SECURE_AUTH_SALT).
	 *
	 * @var string
	 */
	private string $material;

	/**
	 * Constructor.
	 *
	 * @param string|null $material Key material; defaults to the site's salts.
	 */
	public function __construct( ?string $material = null ) {
		$this->material = $material ?? ( ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' ) );
	}

	/**
	 * Encrypts a secret.
	 *
	 * @param string $plaintext Secret.
	 */
	public function seal( string $plaintext ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plaintext, $nonce, $this->key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext.
	}

	/**
	 * Decrypts a secret; null when it was sealed with other salts or was tampered with.
	 *
	 * @param string $sealed Output of seal().
	 */
	public function open( string $sealed ): ?string {
		if ( ! str_starts_with( $sealed, self::PREFIX ) ) {
			return null;
		}
		$raw = base64_decode( substr( $sealed, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary ciphertext.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $this->key() );

		return false === $plain ? null : $plain;
	}

	/**
	 * Secretbox key from the material.
	 */
	private function key(): string {
		return sodium_crypto_generichash( 'fatoorabridge-api-key|' . $this->material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
