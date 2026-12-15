<?php
/**
 * Plugin settings, credential handling and path normalization.
 *
 * @package BucketVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings access and sanitization.
 */
final class Bucket_Vault_Settings {

	const OPTION = 'bucket_vault_settings';

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'provider'              => 'r2',
			'account_id'            => '',
			'endpoint'              => '',
			'region'                => 'auto',
			'access_key'            => '',
			'secret_key'            => '',
			'bucket'                => '',
			'prefix'                => 'bucket-vault/',
			'remote_retention'      => 10,
			'local_retention_mode'  => 'keep_n',
			'local_retention_count' => 3,
			'extra_paths'           => '',
			'schedule'              => 'off',
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_all() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::defaults() );
	}

	/**
	 * A single setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::get_all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Storage endpoint for the configured provider.
	 *
	 * @return string
	 */
	public static function endpoint() {
		$all = self::get_all();
		if ( 'r2' === $all['provider'] && '' !== $all['account_id'] ) {
			return 'https://' . trim( $all['account_id'] ) . '.r2.cloudflarestorage.com';
		}
		return untrailingslashit( trim( $all['endpoint'] ) );
	}

	/**
	 * Signing region.
	 *
	 * @return string
	 */
	public static function region() {
		$all = self::get_all();
		if ( 'r2' === $all['provider'] ) {
			return 'auto';
		}
		return '' !== trim( $all['region'] ) ? trim( $all['region'] ) : 'us-east-1';
	}

	/**
	 * Decrypt a stored secret, unwrapping double-encrypted legacy values.
	 *
	 * @param string $stored Stored value.
	 * @return string|false
	 */
	private static function decrypt_value( $stored ) {
		$value = Bucket_Vault_Crypto::decrypt( $stored );
		$guard = 0;
		// A value can only be unwrapped when the same site key encrypted it; otherwise decrypt() fails.
		while ( is_string( $value ) && Bucket_Vault_Crypto::is_encrypted( $value ) && $guard < 2 ) {
			$next = Bucket_Vault_Crypto::decrypt( $value );
			if ( false === $next ) {
				break;
			}
			$value = $next;
			++$guard;
		}
		return $value;
	}

	/**
	 * Decrypted credentials.
	 *
	 * @return array{access_key: string|false, secret_key: string|false}
	 */
	public static function credentials() {
		$all = self::get_all();
		return array(
			'access_key' => self::decrypt_value( $all['access_key'] ),
			'secret_key' => self::decrypt_value( $all['secret_key'] ),
		);
	}

	/**
	 * Whether credentials are stored (they may still fail to decrypt).
	 *
	 * @return bool
	 */
	public static function has_stored_credentials() {
		$all = self::get_all();
		return Bucket_Vault_Crypto::is_encrypted( $all['access_key'] ) && Bucket_Vault_Crypto::is_encrypted( $all['secret_key'] );
	}

	/**
	 * Whether everything needed for remote storage is configured and readable.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		if ( '' === self::endpoint() || '' === self::get( 'bucket' ) ) {
			return false;
		}
		$creds = self::credentials();
		return false !== $creds['access_key'] && false !== $creds['secret_key'];
	}

	/**
	 * Build the storage client.
	 *
	 * @return Bucket_Vault_S3_Client|WP_Error
	 */
	public static function client() {
		$all = self::get_all();
		if ( '' === self::endpoint() || '' === $all['bucket'] ) {
			return new WP_Error( 'bucket_vault_not_configured', __( 'Add your storage endpoint, bucket and credentials in BucketVault → Settings.', 'bucket-vault' ) );
		}
		$creds = self::credentials();
		if ( false === $creds['access_key'] || false === $creds['secret_key'] ) {
			return new WP_Error( 'bucket_vault_no_credentials', __( 'Storage credentials are missing or could not be decrypted (salts changed?). Re-enter them in Settings.', 'bucket-vault' ) );
		}
		return new Bucket_Vault_S3_Client( self::endpoint(), self::region(), $all['bucket'], $creds['access_key'], $creds['secret_key'] );
	}

	/**
	 * Object key for a local backup filename.
	 *
	 * @param string $filename Filename.
	 * @return string
	 */
	public static function backup_key( $filename ) {
		return self::get( 'prefix' ) . $filename;
	}

	/**
	 * Normalize the extra-paths textarea.
	 *
	 * @param string $raw Raw textarea value.
	 * @return array{paths: string[], notices: string[]}
	 */
	public static function normalize_extra_paths( $raw ) {
		$notices = array();
		$paths   = array();
		$abspath = untrailingslashit( str_replace( '\\', '/', ABSPATH ) );

		$lines = preg_split( '/\r\n|\r|\n/', (string) $raw );
		foreach ( (array) $lines as $line ) {
			$p = trim( $line );
			if ( '' === $p ) {
				continue;
			}
			$p = str_replace( '\\', '/', $p );

			// Absolute paths are trimmed to a path relative to the WP root.
			if ( preg_match( '#^[A-Za-z]:/#', $p ) || 0 === strpos( $p, '/' ) ) {
				if ( 0 === stripos( $p, $abspath . '/' ) ) {
					$p = substr( $p, strlen( $abspath ) + 1 );
				} else {
					$notices[] = sprintf( /* translators: %s: path */ __( '"%s" is outside the WordPress installation and was skipped.', 'bucket-vault' ), $line );
					continue;
				}
			}

			$p = trim( preg_replace( '#/+#', '/', $p ), '/' );
			if ( '' === $p || '.' === $p ) {
				$notices[] = sprintf( /* translators: %s: path */ __( '"%s" is the WordPress root and was skipped.', 'bucket-vault' ), $line );
				continue;
			}
			if ( preg_match( '#(^|/)\.\.(/|$)#', $p ) ) {
				$notices[] = sprintf( /* translators: %s: path */ __( '"%s" contains ".." and was skipped.', 'bucket-vault' ), $line );
				continue;
			}
			if ( 'wp-content' === $p || 0 === strpos( $p, 'wp-content/' ) ) {
				$notices[] = sprintf( /* translators: %s: path */ __( '"%s" is already included with wp-content.', 'bucket-vault' ), $p );
				continue;
			}
			if ( ! file_exists( ABSPATH . $p ) ) {
				$notices[] = sprintf( /* translators: %s: path */ __( '"%s" does not exist right now; it will be skipped at backup time.', 'bucket-vault' ), $p );
			}
			$paths[] = $p;
		}

		$paths = array_values( array_unique( $paths ) );
		usort(
			$paths,
			function ( $a, $b ) {
				return strlen( $a ) - strlen( $b );
			}
		);

		// Drop children of paths that are already covered.
		$kept = array();
		foreach ( $paths as $p ) {
			$covered = false;
			foreach ( $kept as $k ) {
				if ( $p === $k || 0 === strpos( $p, $k . '/' ) ) {
					$covered = true;
					break;
				}
			}
			if ( ! $covered ) {
				$kept[] = $p;
			}
		}

		return array(
			'paths'   => $kept,
			'notices' => array_values( array_unique( $notices ) ),
		);
	}

	/**
	 * Extra paths as a normalized list.
	 *
	 * @return string[]
	 */
	public static function extra_paths() {
		$result = self::normalize_extra_paths( self::get( 'extra_paths' ) );
		return $result['paths'];
	}

	/**
	 * Sanitize settings submitted from the settings form.
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$old = self::get_all();
		$out = $old;
		if ( ! is_array( $input ) ) {
			return $out;
		}

		$out['provider']   = in_array( $input['provider'] ?? '', array( 'r2', 's3' ), true ) ? $input['provider'] : 'r2';
		$out['account_id'] = sanitize_text_field( $input['account_id'] ?? '' );
		$out['endpoint']   = esc_url_raw( trim( $input['endpoint'] ?? '' ) );
		$out['region']     = sanitize_text_field( $input['region'] ?? 'auto' );
		$out['bucket']     = trim( sanitize_text_field( $input['bucket'] ?? '' ) );

		$prefix = trim( sanitize_text_field( $input['prefix'] ?? '' ) );
		$prefix = trim( $prefix, '/' );
		$out['prefix'] = '' === $prefix ? '' : $prefix . '/';

		$out['remote_retention']      = max( 1, absint( $input['remote_retention'] ?? 10 ) );
		$out['local_retention_count'] = max( 1, absint( $input['local_retention_count'] ?? 3 ) );
		$out['local_retention_mode']  = in_array( $input['local_retention_mode'] ?? '', array( 'keep_all', 'delete_after_upload', 'keep_n' ), true )
			? $input['local_retention_mode']
			: 'keep_n';
		$out['schedule'] = in_array( $input['schedule'] ?? '', array( 'off', 'daily', 'twicedaily', 'weekly' ), true )
			? $input['schedule']
			: 'off';

		// Credentials: blank input keeps the stored value; non-empty input is re-encrypted.
		foreach ( array( 'access_key', 'secret_key' ) as $key ) {
			$value = trim( (string) ( $input[ $key ] ?? '' ) );
			if ( '' === $value ) {
				continue;
			}
			// Already encrypted with this site's key (e.g. resubmitted) → keep as-is.
			if ( Bucket_Vault_Crypto::is_encrypted( $value ) && false !== Bucket_Vault_Crypto::decrypt( $value ) ) {
				$out[ $key ] = $value;
				continue;
			}
			$encrypted = Bucket_Vault_Crypto::encrypt( $value );
			if ( '' === $encrypted ) {
				add_settings_error( self::OPTION, 'bucket_vault_crypto', __( 'Credentials could not be encrypted (OpenSSL unavailable). Nothing was saved for them.', 'bucket-vault' ) );
			} else {
				$out[ $key ] = $encrypted;
			}
		}

		$normalized = self::normalize_extra_paths( $input['extra_paths'] ?? '' );
		foreach ( $normalized['notices'] as $notice ) {
			add_settings_error( self::OPTION, 'bucket_vault_paths', $notice );
		}
		$out['extra_paths'] = implode( "\n", $normalized['paths'] );

		return $out;
	}
}
