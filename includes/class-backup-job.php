<?php
/**
 * Backup orchestration: dump, archive, local copy, upload, retention.
 *
 * @package BucketVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs a full backup.
 */
final class Bucket_Vault_Backup_Job {

	const LOCK_OPTION  = 'bucket_vault_lock';
	const STATE_OPTION = 'bucket_vault_state';
	const LOCK_TTL     = 7200;

	/**
	 * Run a backup.
	 *
	 * @param string $trigger manual|scheduled|restore-safety.
	 * @param bool   $safety  Whether this is a pre-restore safety backup.
	 * @return array|WP_Error
	 */
	public function run( $trigger = 'manual', $safety = false ) {
		if ( ! $this->acquire_lock() ) {
			return new WP_Error( 'bucket_vault_locked', __( 'A backup is already running.', 'bucket-vault' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		ignore_user_abort( true );

		Bucket_Vault_Logger::begin(
			'backup',
			array(
				'trigger' => $trigger,
				'safety'  => $safety ? 'yes' : 'no',
			)
		);

		try {
			$result = $this->do_backup( $trigger, $safety );
		} catch ( Throwable $e ) {
			$result = new WP_Error( 'bucket_vault_exception', $e->getMessage() );
		}

		Bucket_Vault_Logger::finish(
			is_wp_error( $result )
				? 'Backup failed: ' . $result->get_error_message()
				: 'Backup finished: ' . $result['filename']
		);
		$this->release_lock();
		return $result;
	}

	/**
	 * Perform the backup steps.
	 *
	 * @param string $trigger Trigger label.
	 * @param bool   $safety  Safety backup.
	 * @return array|WP_Error
	 */
	private function do_backup( $trigger, $safety ) {
		global $wpdb;

		$this->set_state(
			array(
				'status'     => 'running',
				'trigger'    => $trigger,
				'started_at' => time(),
				'finished_at' => null,
				'filename'   => '',
				'size'       => 0,
				'uploaded'   => false,
				'message'    => __( 'Backup running…', 'bucket-vault' ),
				'log_file'   => (string) Bucket_Vault_Logger::current(),
			)
		);

		$dir = Bucket_Vault_Local_Store::dir();
		$tmp = Bucket_Vault_Local_Store::tmp_dir();
		if ( ! Bucket_Vault_Local_Store::ensure_dir( $dir ) || ! Bucket_Vault_Local_Store::ensure_dir( $tmp ) ) {
			return $this->fail( __( 'Could not create the backup directories.', 'bucket-vault' ) );
		}

		$stamp    = gmdate( 'Y-m-d_H-i-s' );
		$filename = ( $safety ? 'safety-' : 'backup-' ) . $stamp . '-' . substr( md5( uniqid( '', true ) ), 0, 6 ) . '.zip';
		$zip_path = $dir . '/' . $filename;
		$db_file  = $tmp . '/dump-' . $stamp . '.sql';

		$dump   = new Bucket_Vault_DB_Dump();
		$tables = $dump->dump( $db_file );
		if ( is_wp_error( $tables ) ) {
			$this->cleanup( $db_file, $zip_path );
			return $this->fail( $tables->get_error_message() );
		}
		Bucket_Vault_Logger::log( sprintf( 'Database dumped: %d table(s).', count( $tables ) ) );

		$paths = array_merge( array( 'wp-content' ), Bucket_Vault_Settings::extra_paths() );
		$exclusions = $this->exclusions();

		$manifest = array(
			'format'         => 1,
			'plugin_version' => BUCKET_VAULT_VERSION,
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_VERSION,
			'created_at'     => gmdate( 'c' ),
			'site_url'       => site_url(),
			'home_url'       => home_url(),
			'abspath'        => ABSPATH,
			'table_prefix'   => $wpdb->prefix,
			'db_charset'     => defined( 'DB_CHARSET' ) && DB_CHARSET ? DB_CHARSET : $wpdb->charset,
			'db_collate'     => defined( 'DB_COLLATE' ) && DB_COLLATE ? DB_COLLATE : $wpdb->collate,
			'db_tables'      => $tables,
			'files'          => $paths,
			'exclusions'     => $exclusions,
		);

		$archive = Bucket_Vault_Archive::create( $zip_path, wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE ), $db_file, $paths, $exclusions );
		$this->cleanup( $db_file, null );
		if ( is_wp_error( $archive ) ) {
			$this->cleanup( null, $zip_path );
			return $this->fail( $archive->get_error_message() );
		}

		$size = (int) filesize( $zip_path );
		Bucket_Vault_Logger::log( sprintf( 'Archive created: %d entries, %s.', (int) $archive, size_format( $size ) ) );

		$uploaded     = false;
		$upload_error = null;
		$client       = null;
		if ( Bucket_Vault_Settings::is_configured() ) {
			$client = Bucket_Vault_Settings::client();
			if ( is_wp_error( $client ) ) {
				$upload_error = $client;
				$client       = null;
			} else {
				$key = $safety ? 'safety/' . $filename : Bucket_Vault_Settings::backup_key( $filename );
				Bucket_Vault_Logger::log( 'Uploading to ' . $key . ' …' );
				$uploaded = $client->upload_file( $key, $zip_path );
				if ( is_wp_error( $uploaded ) ) {
					$upload_error = $uploaded;
					$uploaded     = false;
				} else {
					$uploaded = true;
					Bucket_Vault_Logger::log( 'Upload finished.' );
				}
			}
		} else {
			Bucket_Vault_Logger::log( 'Storage not configured; backup kept locally.' );
		}

		if ( is_wp_error( $upload_error ) ) {
			Bucket_Vault_Logger::log( 'Upload failed: ' . $upload_error->get_error_message() );
			$this->set_state(
				array(
					'status'      => 'failed',
					'finished_at' => time(),
					'filename'    => $filename,
					'size'        => $size,
					'uploaded'    => false,
					'message'     => $upload_error->get_error_message(),
				)
			);
			$this->notify_failure( $upload_error->get_error_message() );
			return $upload_error;
		}

		if ( $uploaded && ! $safety && $client ) {
			$this->apply_remote_retention( $client, (int) Bucket_Vault_Settings::get( 'remote_retention', 10 ) );
		}

		if ( ! $safety ) {
			$mode = Bucket_Vault_Settings::get( 'local_retention_mode', 'keep_n' );
			if ( 'delete_after_upload' === $mode ) {
				if ( $uploaded && Bucket_Vault_Local_Store::delete( $filename ) ) {
					Bucket_Vault_Logger::log( 'Local copy deleted after upload.' );
				}
			} else {
				$deleted = Bucket_Vault_Local_Store::apply_retention( $mode, (int) Bucket_Vault_Settings::get( 'local_retention_count', 3 ) );
				if ( $deleted ) {
					Bucket_Vault_Logger::log( 'Local retention deleted ' . count( $deleted ) . ' old backup(s).' );
				}
			}
		}

		Bucket_Vault_Logger::log( 'Saved locally: ' . $filename . ' (' . size_format( $size ) . ').' );

		$this->set_state(
			array(
				'status'      => 'success',
				'finished_at' => time(),
				'filename'    => $filename,
				'size'        => $size,
				'uploaded'    => (bool) $uploaded,
				'message'     => $uploaded
					? __( 'Backup completed and uploaded.', 'bucket-vault' )
					: __( 'Backup completed and saved locally (storage not configured).', 'bucket-vault' ),
			)
		);

		return array(
			'filename' => $filename,
			'size'     => $size,
			'uploaded' => (bool) $uploaded,
		);
	}

	/**
	 * Delete old remote backups beyond the retention count.
	 *
	 * @param Bucket_Vault_S3_Client $client Client.
	 * @param int                    $keep   Number to keep.
	 */
	private function apply_remote_retention( $client, $keep ) {
		$objects = $client->list_objects( Bucket_Vault_Settings::get( 'prefix' ) );
		if ( is_wp_error( $objects ) || count( $objects ) <= $keep ) {
			return;
		}
		usort(
			$objects,
			function ( $a, $b ) {
				return strcmp( $b['last_modified'], $a['last_modified'] );
			}
		);
		foreach ( array_slice( $objects, max( 1, $keep ) ) as $object ) {
			$deleted = $client->delete_object( $object['key'] );
			if ( ! is_wp_error( $deleted ) ) {
				Bucket_Vault_Logger::log( 'Remote retention deleted ' . $object['key'] );
			}
		}
	}

	/**
	 * Paths that are never archived.
	 *
	 * @return string[]
	 */
	private function exclusions() {
		$exclusions = array(
			'wp-content/cache',
			'wp-content/bucket-vault-backups',
			'wp-content/bucket-vault-tmp',
			'wp-content/bucket-vault-logs',
			'wp-content/plugins/bucket-vault',
			'wp-content/upgrade',
			'node_modules',
			'.git',
		);
		return apply_filters( 'bucket_vault_backup_exclusions', $exclusions );
	}

	/**
	 * Save a short state summary.
	 *
	 * @param array $data State.
	 */
	private function set_state( array $data ) {
		$current = get_option( self::STATE_OPTION, array() );
		if ( ! is_array( $current ) ) {
			$current = array();
		}
		update_option( self::STATE_OPTION, array_merge( $current, $data ), false );
	}

	/**
	 * Mark the run failed.
	 *
	 * @param string $message Message.
	 * @return WP_Error
	 */
	private function fail( $message ) {
		Bucket_Vault_Logger::log( 'ERROR: ' . $message );
		$this->set_state(
			array(
				'status'      => 'failed',
				'finished_at' => time(),
				'message'     => $message,
			)
		);
		$this->notify_failure( $message );
		return new WP_Error( 'bucket_vault_backup_failed', $message );
	}

	/**
	 * Email the admin about a failure.
	 *
	 * @param string $message Message.
	 */
	private function notify_failure( $message ) {
		$email = get_option( 'admin_email' );
		if ( $email ) {
			wp_mail( $email, '[BucketVault] ' . __( 'Backup failed', 'bucket-vault' ), $message );
		}
	}

	/**
	 * Remove temporary files.
	 *
	 * @param string|null $db_file  SQL file.
	 * @param string|null $zip_path Zip file.
	 */
	private function cleanup( $db_file, $zip_path ) {
		if ( $db_file && file_exists( $db_file ) ) {
			@unlink( $db_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( $zip_path && file_exists( $zip_path ) ) {
			@unlink( $zip_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Try to take the backup lock.
	 *
	 * @return bool
	 */
	private function acquire_lock() {
		$lock = get_option( self::LOCK_OPTION );
		if ( $lock && ( time() - (int) $lock ) < self::LOCK_TTL ) {
			return false;
		}
		delete_option( self::LOCK_OPTION );
		return add_option( self::LOCK_OPTION, time(), '', false );
	}

	/**
	 * Release the lock.
	 */
	private function release_lock() {
		delete_option( self::LOCK_OPTION );
	}
}
