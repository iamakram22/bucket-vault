<?php
/**
 * Persistent run logs, one file per backup/restore/upload run.
 *
 * @package BucketVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Writes and reads log files stored in wp-content/bucket-vault-logs.
 */
final class Bucket_Vault_Logger {

	private static $current = null;

	/**
	 * Log directory.
	 *
	 * @return string
	 */
	public static function dir() {
		return WP_CONTENT_DIR . '/bucket-vault-logs';
	}

	/**
	 * Start a new log for a run.
	 *
	 * @param string $type    backup|restore|upload.
	 * @param array  $context Key => value context lines.
	 * @return string Log file name.
	 */
	public static function begin( $type, array $context = array() ) {
		Bucket_Vault_Local_Store::ensure_dir( self::dir() );
		$type = preg_replace( '/[^a-z0-9_-]/i', '', (string) $type );
		if ( '' === $type ) {
			$type = 'run';
		}
		$name          = $type . '-' . gmdate( 'Y-m-d_H-i-s' ) . '-' . substr( md5( uniqid( '', true ) ), 0, 6 ) . '.log';
		self::$current = $name;

		$lines   = array();
		$lines[] = 'BucketVault ' . $type . ' log';
		$lines[] = 'Started: ' . gmdate( 'c' );
		foreach ( $context as $key => $value ) {
			$lines[] = $key . ': ' . ( is_scalar( $value ) ? $value : wp_json_encode( $value ) );
		}
		$lines[] = str_repeat( '-', 60 );
		file_put_contents( self::path( $name ), implode( "\n", $lines ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $name;
	}

	/**
	 * Continue an existing log (restore runs across requests).
	 *
	 * @param string $name Log file name.
	 */
	public static function set_current( $name ) {
		if ( is_string( $name ) && preg_match( '/^[A-Za-z0-9._-]+\.log$/', $name ) ) {
			self::$current = $name;
		}
	}

	/**
	 * Current log file name.
	 *
	 * @return string|null
	 */
	public static function current() {
		return self::$current;
	}

	/**
	 * Append a line.
	 *
	 * @param string|mixed $message Message.
	 */
	public static function log( $message ) {
		if ( null === self::$current ) {
			return;
		}
		$message = is_scalar( $message ) ? (string) $message : wp_json_encode( $message );
		$path    = self::path( self::$current );
		if ( $path ) {
			file_put_contents( $path, '[' . gmdate( 'H:i:s' ) . '] ' . $message . "\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Close the current log.
	 *
	 * @param string $message Final message.
	 */
	public static function finish( $message = 'Finished.' ) {
		self::log( $message );
		self::log( 'Ended: ' . gmdate( 'c' ) );
		self::$current = null;
	}

	/**
	 * Absolute path for a log name.
	 *
	 * @param string $name Log file name.
	 * @return string|false
	 */
	public static function path( $name ) {
		$name = basename( (string) $name );
		if ( ! preg_match( '/^[A-Za-z0-9._-]+\.log$/', $name ) ) {
			return false;
		}
		return self::dir() . '/' . $name;
	}

	/**
	 * List log files, newest first.
	 *
	 * @return array[]
	 */
	public static function list_logs() {
		$files = glob( self::dir() . '/*.log' );
		$out   = array();
		foreach ( (array) $files as $path ) {
			$name  = basename( $path );
			$out[] = array(
				'name'  => $name,
				'type'  => strtok( $name, '-' ),
				'size'  => (int) filesize( $path ),
				'mtime' => (int) filemtime( $path ),
			);
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['mtime'] - $a['mtime'];
			}
		);
		return $out;
	}

	/**
	 * Read a log (capped).
	 *
	 * @param string $name Log file name.
	 * @param int    $max  Max bytes.
	 * @return string|WP_Error
	 */
	public static function read( $name, $max = 1048576 ) {
		$path = self::path( $name );
		if ( ! $path || ! is_file( $path ) ) {
			return new WP_Error( 'bucket_vault_log_missing', __( 'Log file not found.', 'bucket-vault' ) );
		}
		$size    = filesize( $path );
		$content = file_get_contents( $path, false, null, 0, $max ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			return new WP_Error( 'bucket_vault_log_read', __( 'Could not read the log file.', 'bucket-vault' ) );
		}
		if ( $size > $max ) {
			$content .= "\n… (truncated)";
		}
		return $content;
	}

	/**
	 * Delete a log.
	 *
	 * @param string $name Log file name.
	 * @return bool
	 */
	public static function delete( $name ) {
		$path = self::path( $name );
		return $path && is_file( $path ) ? unlink( $path ) : false;
	}
}
