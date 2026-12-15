<?php
/**
 * Local backup storage and retention.
 *
 * @package BucketVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manages backup files kept on the local disk.
 */
final class Bucket_Vault_Local_Store {

	/**
	 * Directory for finished backups.
	 *
	 * @return string
	 */
	public static function dir() {
		return WP_CONTENT_DIR . '/bucket-vault-backups';
	}

	/**
	 * Directory for temporary files and restore state.
	 *
	 * @return string
	 */
	public static function tmp_dir() {
		return WP_CONTENT_DIR . '/bucket-vault-tmp';
	}

	/**
	 * Create a directory and protect it from web access.
	 *
	 * @param string $dir Directory.
	 * @return bool
	 */
	public static function ensure_dir( $dir ) {
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n";
			file_put_contents( $htaccess, $rules ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return true;
	}

	/**
	 * List local backup files, newest first.
	 *
	 * @return array[] Each: filename, path, size, mtime, safety(bool).
	 */
	public static function list_backups() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return array();
		}
		$items = array();
		foreach ( (array) glob( $dir . '/*.zip' ) as $path ) {
			$name = basename( $path );
			$items[] = array(
				'filename' => $name,
				'path'     => $path,
				'size'     => (int) filesize( $path ),
				'mtime'    => (int) filemtime( $path ),
				'safety'   => 0 === strpos( $name, 'safety-' ),
			);
		}
		usort(
			$items,
			function ( $a, $b ) {
				return $b['mtime'] - $a['mtime'];
			}
		);
		return $items;
	}

	/**
	 * Absolute path for a backup filename, or false when invalid.
	 *
	 * @param string $filename Filename.
	 * @return string|false
	 */
	public static function path( $filename ) {
		$filename = basename( (string) $filename );
		if ( '' === $filename || ! preg_match( '/^[A-Za-z0-9._-]+\.zip$/', $filename ) ) {
			return false;
		}
		return self::dir() . '/' . $filename;
	}

	/**
	 * Delete a local backup.
	 *
	 * @param string $filename Filename.
	 * @return bool
	 */
	public static function delete( $filename ) {
		$path = self::path( $filename );
		return $path && file_exists( $path ) ? unlink( $path ) : false;
	}

	/**
	 * Apply the local retention policy to non-safety backups.
	 *
	 * @param string $mode  keep_all|delete_after_upload|keep_n.
	 * @param int    $count Keep count for keep_n.
	 * @return string[] Deleted filenames.
	 */
	public static function apply_retention( $mode, $count ) {
		if ( 'keep_all' === $mode ) {
			return array();
		}
		$items = array_values(
			array_filter(
				self::list_backups(),
				function ( $item ) {
					return ! $item['safety'];
				}
			)
		);
		if ( 'delete_after_upload' === $mode ) {
			$keep = 0;
		} else {
			$keep = max( 1, (int) $count );
		}

		$deleted = array();
		foreach ( array_slice( $items, $keep ) as $item ) {
			if ( self::delete( $item['filename'] ) ) {
				$deleted[] = $item['filename'];
			}
		}
		return $deleted;
	}

	/**
	 * Delete a single file safely.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	public static function delete_path( $path ) {
		if ( is_string( $path ) && file_exists( $path ) ) {
			return unlink( $path );
		}
		return false;
	}
}
