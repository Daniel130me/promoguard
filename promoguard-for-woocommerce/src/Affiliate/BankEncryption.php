<?php
/**
 * Authenticated bank-profile encryption.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use PromoGuard\Support\Options;
use RuntimeException;

/** Encrypts sensitive bank fields and binds ciphertext to its owning record. */
final class BankEncryption {
	public const VERSION = 1;

	/**
	 * Whether XChaCha20-Poly1305 is usable. The native Sodium extension is used
	 * when loaded; otherwise WordPress core's bundled sodium_compat polyfill
	 * provides the same algorithm, so no server extension is required.
	 */
	public static function available(): bool {
		if ( ! function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) && defined( 'ABSPATH' ) && defined( 'WPINC' ) ) {
			$polyfill = ABSPATH . WPINC . '/sodium_compat/autoload.php';
			if ( is_readable( $polyfill ) ) {
				require_once $polyfill;
			}
		}
		return function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' )
			&& function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' );
	}

	/** @return array{version:int,nonce:string,ciphertext:string} */
	/**
	 * Encrypt a bank destination with authenticated context binding.
	 *
	 * @param array<string, string> $payload Bank destination values.
	 * @return array{version: int, nonce: string, ciphertext: string}
	 */
	public function encrypt( array $payload, string $context ): array {
		if ( ! self::available() ) {
			throw new RuntimeException( 'Secure bank-detail encryption is unavailable on this server.' );
		}
		$json = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) {
			throw new RuntimeException( 'Bank details could not be encoded.' );
		}
		$nonce      = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $json, $context, $nonce, $this->key() );
		return array(
			'version'    => self::VERSION,
			'nonce'      => $nonce,
			'ciphertext' => $ciphertext,
		);
	}

	/** Return decrypted fields or fail closed when integrity/key context changed. */
	/** @return array<string, string> */
	public function decrypt( int $version, string $nonce, string $ciphertext, string $context ): array {
		if ( self::VERSION !== $version || ! self::available() ) {
			throw new RuntimeException( 'The bank-detail encryption version is unavailable.' );
		}
		$json = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $ciphertext, $context, $nonce, $this->key() );
		if ( false === $json ) {
			throw new RuntimeException( 'Bank details could not be authenticated. Reject this request and ask the affiliate to resubmit it.' );
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			throw new RuntimeException( 'Bank details are malformed.' );
		}
		return $data;
	}

	private function key(): string {
		$installation = (string) get_option( Options::INSTALLATION_ID, '' );
		if ( '' === $installation ) {
			throw new RuntimeException( 'PromoGuard installation identity is unavailable.' );
		}
		return hash_hkdf( 'sha256', wp_salt( 'secure_auth' ), SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, 'promoguard-bank-v1', $installation );
	}
}
