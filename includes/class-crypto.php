<?php
/**
 * Encrypts connection secrets before they are written to WordPress options.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Crypto {
	/**
	 * @return string Binary key.
	 */
	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . AUTH_KEY, true );
	}

	/**
	 * @param string $value Plaintext secret.
	 * @return string|WP_Error
	 */
	public static function encrypt( $value ) {
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $value, $nonce, self::key() );
			return 's:' . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv     = random_bytes( 16 );
			$cipher = openssl_encrypt( $value, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
			if ( false === $cipher ) {
				return new WP_Error( 'wpsync_encrypt_failed', __( 'Could not securely encrypt the connection secret.', 'wp-selective-sync' ) );
			}
			$mac = hash_hmac( 'sha256', $iv . $cipher, self::key(), true );
			return 'o:' . base64_encode( $iv . $mac . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		return new WP_Error( 'wpsync_crypto_unavailable', __( 'OpenSSL or Sodium is required to store connection secrets securely.', 'wp-selective-sync' ) );
	}

	/**
	 * @param string $value Stored secret.
	 * @return string|WP_Error
	 */
	public static function decrypt( $value ) {
		if ( 0 === strpos( $value, 's:' ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$data  = base64_decode( substr( $value, 2 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$nonce = substr( $data, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plain = sodium_crypto_secretbox_open( substr( $data, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, self::key() );
			return false === $plain ? new WP_Error( 'wpsync_decrypt_failed', __( 'Could not decrypt the connection secret.', 'wp-selective-sync' ) ) : $plain;
		}

		if ( 0 === strpos( $value, 'o:' ) && function_exists( 'openssl_decrypt' ) ) {
			$data   = base64_decode( substr( $value, 2 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$iv     = substr( $data, 0, 16 );
			$mac    = substr( $data, 16, 32 );
			$cipher = substr( $data, 48 );
			if ( ! hash_equals( $mac, hash_hmac( 'sha256', $iv . $cipher, self::key(), true ) ) ) {
				return new WP_Error( 'wpsync_decrypt_failed', __( 'The stored connection secret failed its integrity check.', 'wp-selective-sync' ) );
			}
			$plain = openssl_decrypt( $cipher, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
			return false === $plain ? new WP_Error( 'wpsync_decrypt_failed', __( 'Could not decrypt the connection secret.', 'wp-selective-sync' ) ) : $plain;
		}

		return new WP_Error( 'wpsync_decrypt_failed', __( 'The stored connection secret uses an unavailable cipher.', 'wp-selective-sync' ) );
	}
}
