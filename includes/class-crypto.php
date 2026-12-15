<?php
/**
 * Symmetric encryption for credentials stored in the options table.
 *
 * AES-256-GCM with a key derived from the site's wp-config salts, so a
 * database dump alone cannot recover the storage token.
 *
 * @package BucketVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts/decrypts stored secrets.
 */
final class Bucket_Vault_Crypto {

	const PREFIX = 'bv1:';
	const CIPHER = 'aes-256-gcm';
	const IV_LEN = 12;
	const TAG_LEN = 16;

	/**
	 * Whether openssl with GCM support is available.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return function_exists( 'openssl_encrypt' ) && in_array( self::CIPHER, openssl_get_cipher_methods(), true );
	}

	/**
	 * Derive the 32-byte encryption key from the wp-config salts.
	 *
	 * @return string
	 */
	private static function key() {
		$material = wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
		return hash_hkdf( 'sha256', $material, 32, 'bucket-vault-credentials' );
	}

	/**
	 * Encrypt a plaintext value.
	 *
	 * @param string $plaintext Value.
	 * @return string Encoded ciphertext, or '' when encryption is unavailable.
	 */
	public static function encrypt( $plaintext ) {
		$plaintext = (string) $plaintext;
		if ( '' === $plaintext || ! self::is_available() ) {
			return '';
		}
		$iv  = random_bytes( self::IV_LEN );
		$tag = '';
		$ct  = openssl_encrypt( $plaintext, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LEN );
		if ( false === $ct ) {
			return '';
		}
		return self::PREFIX . base64_encode( $iv . $tag . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a stored value.
	 *
	 * @param string $stored Encoded ciphertext.
	 * @return string|false Plaintext, or false when it cannot be decrypted
	 *                      (encryption unavailable, salts changed, corrupt value).
	 */
	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( '' === $stored || 0 !== strpos( $stored, self::PREFIX ) || ! self::is_available() ) {
			return false;
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= self::IV_LEN + self::TAG_LEN ) {
			return false;
		}
		$iv  = substr( $raw, 0, self::IV_LEN );
		$tag = substr( $raw, self::IV_LEN, self::TAG_LEN );
		$ct  = substr( $raw, self::IV_LEN + self::TAG_LEN );
		$pt  = openssl_decrypt( $ct, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		return false === $pt ? false : $pt;
	}

	/**
	 * Whether a stored value looks encrypted.
	 *
	 * @param string $stored Value.
	 * @return bool
	 */
	public static function is_encrypted( $stored ) {
		return is_string( $stored ) && 0 === strpos( $stored, self::PREFIX );
	}
}
