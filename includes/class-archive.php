<?php
/**
 * Zip creation and validated extraction.
 *
 * @package BucketVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Archive helpers.
 */
final class Bucket_Vault_Archive {

	/**
	 * Whether the zip extension is available.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return class_exists( 'ZipArchive' );
	}

	/**
	 * Create a backup zip.
	 *
	 * @param string $zip_path     Destination zip.
	 * @param string $manifest_json Manifest contents.
	 * @param string $db_file      SQL dump path.
	 * @param array  $paths        Relative paths to add.
	 * @param array  $exclusions   Relative path prefixes to skip.
	 * @return int|WP_Error Number of file entries added.
	 */
	public static function create( $zip_path, $manifest_json, $db_file, array $paths, array $exclusions ) {
		if ( ! self::is_available() ) {
			return new WP_Error( 'bucket_vault_no_zip', __( 'The PHP zip extension is required.', 'bucket-vault' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'bucket_vault_zip_open', __( 'Could not create the backup archive.', 'bucket-vault' ) );
		}

		$zip->addFromString( 'manifest.json', $manifest_json );
		if ( ! $zip->addFile( $db_file, 'db.sql' ) ) {
			$zip->close();
			return new WP_Error( 'bucket_vault_zip_db', __( 'Could not add the database dump to the archive.', 'bucket-vault' ) );
		}

		$exclusions = array_map(
			function ( $path ) {
				return trim( str_replace( '\\', '/', $path ), '/' );
			},
			$exclusions
		);

		$count = 2;
		foreach ( $paths as $relative ) {
			$relative = trim( str_replace( '\\', '/', $relative ), '/' );
			$absolute = trailingslashit( ABSPATH ) . $relative;
			if ( is_file( $absolute ) ) {
				if ( ! self::is_excluded( $relative, $exclusions ) && $zip->addFile( $absolute, $relative ) ) {
					++$count;
				}
				continue;
			}
			if ( ! is_dir( $absolute ) ) {
				continue;
			}
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $absolute, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY
			);
			foreach ( $iterator as $file ) {
				if ( ! $file->isFile() ) {
					continue;
				}
				$name = self::relative_name( $file->getPathname() );
				if ( null === $name || self::is_excluded( $name, $exclusions ) ) {
					continue;
				}
				if ( $zip->addFile( $file->getPathname(), $name ) ) {
					++$count;
				}
			}
		}

		if ( ! $zip->close() ) {
			return new WP_Error( 'bucket_vault_zip_close', __( 'Could not finalize the backup archive.', 'bucket-vault' ) );
		}
		return $count;
	}

	/**
	 * Extract an archive into the WordPress root in chunks.
	 *
	 * @param string $zip_path    Archive.
	 * @param array  $skip        Entry names to skip.
	 * @param array  $skip_prefix Entry path prefixes to skip.
	 * @param int    $start_index Entry index to start at.
	 * @param int    $max_entries Max entries per call.
	 * @return array|WP_Error [next_index, done, extracted]
	 */
	public static function extract_chunk( $zip_path, array $skip, array $skip_prefix, $start_index, $max_entries = 200 ) {
		if ( ! self::is_available() ) {
			return new WP_Error( 'bucket_vault_no_zip', __( 'The PHP zip extension is required.', 'bucket-vault' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'bucket_vault_zip_open', __( 'Could not open the backup archive.', 'bucket-vault' ) );
		}

		$total     = $zip->numFiles;
		$index     = (int) $start_index;
		$extracted = 0;
		$failed    = array();
		$root      = trailingslashit( ABSPATH );

		for ( ; $index < $total && $extracted < $max_entries; $index++ ) {
			$name = $zip->getNameIndex( $index );
			if ( false === $name ) {
				continue;
			}
			$name = str_replace( '\\', '/', $name );
			$norm = trim( $name, '/' );
			if ( '' === $norm || in_array( $norm, $skip, true ) || self::is_excluded( $norm, $skip_prefix ) ) {
				continue;
			}

			$error = self::validate_entry( $name, $norm );
			if ( null !== $error ) {
				$zip->close();
				return new WP_Error( 'bucket_vault_zip_unsafe', $error );
			}

			$dest = $root . $norm;
			if ( '/' === substr( $name, -1 ) ) {
				if ( ! is_dir( $dest ) && ! wp_mkdir_p( $dest ) ) {
					$failed[] = $norm;
				}
				continue;
			}

			$stream = $zip->getStream( $name );
			if ( false === $stream ) {
				$failed[] = $norm;
				continue;
			}
			if ( ! is_dir( dirname( $dest ) ) ) {
				wp_mkdir_p( dirname( $dest ) );
			}
			$out = fopen( $dest, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $out ) {
				fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				$failed[] = $norm;
				continue;
			}
			$copied = stream_copy_to_stream( $stream, $out );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			if ( false === $copied ) {
				$failed[] = $norm;
				continue;
			}
			++$extracted;
		}

		$zip->close();
		return array(
			'next_index' => $index,
			'done'       => $index >= $total,
			'extracted'  => $extracted,
			'failed'     => $failed,
		);
	}

	/**
	 * Read one entry from an archive without extracting.
	 *
	 * @param string $zip_path Archive.
	 * @param string $entry    Entry name.
	 * @return string|WP_Error
	 */
	public static function read_entry( $zip_path, $entry ) {
		if ( ! self::is_available() ) {
			return new WP_Error( 'bucket_vault_no_zip', __( 'The PHP zip extension is required.', 'bucket-vault' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'bucket_vault_zip_open', __( 'Could not open the backup archive.', 'bucket-vault' ) );
		}
		$content = $zip->getFromName( $entry );
		$zip->close();
		if ( false === $content ) {
			return new WP_Error( 'bucket_vault_zip_entry', sprintf( /* translators: %s: entry */ __( 'Archive entry %s is missing.', 'bucket-vault' ), $entry ) );
		}
		return $content;
	}

	/**
	 * Stream one entry from an archive into a local file.
	 *
	 * @param string $zip_path Archive.
	 * @param string $entry    Entry name.
	 * @param string $dest     Destination path.
	 * @return true|WP_Error
	 */
	public static function extract_entry_to_file( $zip_path, $entry, $dest ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'bucket_vault_zip_open', __( 'Could not open the backup archive.', 'bucket-vault' ) );
		}
		$stream = $zip->getStream( $entry );
		if ( false === $stream ) {
			$zip->close();
			return new WP_Error( 'bucket_vault_zip_entry', sprintf( /* translators: %s: entry */ __( 'Archive entry %s is missing.', 'bucket-vault' ), $entry ) );
		}
		$out = fopen( $dest, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $out ) {
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$zip->close();
			return new WP_Error( 'bucket_vault_extract', __( 'Could not write the temporary file.', 'bucket-vault' ) );
		}
		stream_copy_to_stream( $stream, $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$zip->close();
		return true;
	}

	/**
	 * Validate a zip entry name.
	 *
	 * @param string $name Original name.
	 * @param string $norm Normalized name.
	 * @return string|null Error message or null when safe.
	 */
	private static function validate_entry( $name, $norm ) {
		if ( false !== strpos( $name, "\0" ) ) {
			return __( 'The archive contains an invalid entry name.', 'bucket-vault' );
		}
		if ( '/' === $name[0] || preg_match( '#^[A-Za-z]:#', $norm ) ) {
			return sprintf( /* translators: %s: entry */ __( 'The archive contains an absolute path: %s', 'bucket-vault' ), $norm );
		}
		if ( preg_match( '#(^|/)\.\.(/|$)#', $norm ) ) {
			return sprintf( /* translators: %s: entry */ __( 'The archive contains an unsafe path: %s', 'bucket-vault' ), $norm );
		}
		return null;
	}

	/**
	 * Whether a relative path is excluded.
	 *
	 * @param string $relative   Relative path.
	 * @param array  $exclusions Normalized prefixes.
	 * @return bool
	 */
	private static function is_excluded( $relative, array $exclusions ) {
		foreach ( $exclusions as $exclusion ) {
			if ( '' !== $exclusion && ( $relative === $exclusion || 0 === strpos( $relative, $exclusion . '/' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Absolute path → path relative to the WP root.
	 *
	 * @param string $absolute Absolute path.
	 * @return string|null
	 */
	private static function relative_name( $absolute ) {
		$root = str_replace( '\\', '/', untrailingslashit( ABSPATH ) ) . '/';
		$path = str_replace( '\\', '/', $absolute );
		if ( 0 === stripos( $path, $root ) ) {
			return substr( $path, strlen( $root ) );
		}
		return null;
	}
}
