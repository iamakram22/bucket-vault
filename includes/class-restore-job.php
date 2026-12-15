<?php
/**
 * Restore orchestration: a resumable, file-backed state machine.
 *
 * Restore state lives in a JSON file, not the database, because the database
 * is overwritten during the restore.
 *
 * @package BucketVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs a restore step by step.
 */
final class Bucket_Vault_Restore_Job {

	const STATE_FILE = 'restore-state.json';
	const CHUNK_ROWS = 200;

	/**
	 * Steps that run automatically in the loop.
	 *
	 * @var string[]
	 */
	private static $runnable = array( 'download', 'prepare', 'safety', 'maintenance', 'extract', 'import', 'post_import', 'replace', 'finish' );

	/**
	 * State file path.
	 *
	 * @return string
	 */
	public static function state_path() {
		return Bucket_Vault_Local_Store::tmp_dir() . '/' . self::STATE_FILE;
	}

	/**
	 * Load state.
	 *
	 * @return array|null
	 */
	public static function load_state() {
		$path = self::state_path();
		if ( ! file_exists( $path ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Persist state.
	 *
	 * @param array $state State.
	 */
	private static function save_state( array $state ) {
		Bucket_Vault_Local_Store::ensure_dir( Bucket_Vault_Local_Store::tmp_dir() );
		$state['updated'] = time();
		file_put_contents( self::state_path(), wp_json_encode( $state ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Append a log line.
	 *
	 * @param array  $state   State (by reference).
	 * @param string $message Message.
	 */
	private static function log( array &$state, $message ) {
		$state['log'][] = gmdate( 'H:i:s' ) . ' ' . $message;
		Bucket_Vault_Logger::log( $message );
		if ( count( $state['log'] ) > 300 ) {
			$state['log'] = array_slice( $state['log'], -300 );
		}
	}

	/**
	 * Start a restore.
	 *
	 * @param string $archive    Backup filename.
	 * @param string $source     local|remote.
	 * @param string $remote_key Object key when remote.
	 * @param array  $options    db, files, safety, update_prefix, drop_old.
	 * @return array|WP_Error
	 */
	public static function start( $archive, $source, $remote_key, array $options ) {
		global $wpdb;

		$existing = self::load_state();
		if ( $existing && 'done' !== $existing['step'] ) {
			return new WP_Error( 'bucket_vault_restore_exists', __( 'A restore is already in progress. Resume or cancel it first.', 'bucket-vault' ) );
		}
		if ( $existing ) {
			@unlink( self::state_path() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( ! Bucket_Vault_Archive::is_available() ) {
			return new WP_Error( 'bucket_vault_no_zip', __( 'The PHP zip extension is required.', 'bucket-vault' ) );
		}
		$archive = basename( (string) $archive );
		if ( ! preg_match( '/^[A-Za-z0-9._-]+\.zip$/', $archive ) ) {
			return new WP_Error( 'bucket_vault_bad_archive', __( 'Invalid backup file name.', 'bucket-vault' ) );
		}
		if ( 'remote' === $source ) {
			$prefix = Bucket_Vault_Settings::get( 'prefix' );
			if ( 0 !== strpos( $remote_key, $prefix ) && 0 !== strpos( $remote_key, 'safety/' ) ) {
				return new WP_Error( 'bucket_vault_bad_key', __( 'Invalid storage object.', 'bucket-vault' ) );
			}
		}
		if ( ! Bucket_Vault_Local_Store::ensure_dir( Bucket_Vault_Local_Store::tmp_dir() ) ) {
			return new WP_Error( 'bucket_vault_tmp', __( 'Could not create the temporary directory.', 'bucket-vault' ) );
		}

		$state = array(
			'token'              => bin2hex( random_bytes( 16 ) ),
			'archive'            => $archive,
			'source'             => 'remote' === $source ? 'remote' : 'local',
			'remote_key'         => (string) $remote_key,
			'zip_path'           => '',
			'db_path'            => '',
			'step'               => 'download',
			'options'            => array(
				'db'            => ! empty( $options['db'] ),
				'files'         => ! empty( $options['files'] ),
				'safety'        => ! empty( $options['safety'] ),
				'update_prefix' => ! empty( $options['update_prefix'] ),
				'drop_old'      => ! empty( $options['drop_old'] ),
			),
			'pairs'              => array(),
			'default_pairs'      => array(),
			'manifest'           => array(),
			'target'             => array(
				'prefix'  => $wpdb->prefix,
				'siteurl' => (string) get_option( 'siteurl' ),
				'home'    => (string) get_option( 'home' ),
				'tables'  => array_values( (array) $wpdb->get_col( 'SHOW TABLES' ) ),
			),
			'extract_index'      => 0,
			'db_offset'          => 0,
			'replace_table_index' => 0,
			'replace_offset'     => 0,
			'log'                => array(),
			'log_file'           => '',
			'error'              => '',
			'started'            => time(),
			'updated'            => time(),
			'finished'           => 0,
		);

		$state['log_file'] = Bucket_Vault_Logger::begin(
			'restore',
			array(
				'archive' => $archive,
				'source'  => $state['source'],
				'target'  => $state['target']['siteurl'],
			)
		);
		self::log( $state, sprintf( 'Restore queued for %s.', $archive ) );
		self::save_state( $state );

		return self::summary( $state );
	}

	/**
	 * Advance the restore.
	 *
	 * @param string $token   Restore token.
	 * @param array  $payload Optional action (confirm/cancel) and pairs.
	 * @return array|WP_Error
	 */
	public static function step( $token, array $payload = array() ) {
		$state = self::load_state();
		if ( ! $state ) {
			return new WP_Error( 'bucket_vault_no_restore', __( 'No restore is in progress.', 'bucket-vault' ) );
		}
		if ( ! hash_equals( (string) $state['token'], (string) $token ) ) {
			return new WP_Error( 'bucket_vault_bad_token', __( 'Invalid restore token.', 'bucket-vault' ) );
		}
		Bucket_Vault_Logger::set_current( $state['log_file'] ?? '' );

		if ( isset( $payload['action'] ) ) {
			if ( 'cancel' === $payload['action'] ) {
				self::cancel( $state );
				return array(
					'step' => 'cancelled',
					'done' => true,
				);
			}
			if ( 'confirm' === $payload['action'] && 'await_confirm' === $state['step'] ) {
				$state['pairs'] = self::parse_pairs( $payload['pairs'] ?? '' );
				$state['step']  = 'safety';
				self::log( $state, sprintf( 'Confirmed with %d search/replace pair(s).', count( $state['pairs'] ) ) );
				self::save_state( $state );
			}
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		ignore_user_abort( true );
		self::touch_maintenance();

		$start = microtime( true );
		$guard = 0;
		while ( in_array( $state['step'], self::$runnable, true ) && ( microtime( true ) - $start ) < 25 && $guard < 200 ) {
			++$guard;
			$next = self::run_step( $state );
			if ( is_wp_error( $next ) ) {
				$state['step']  = 'error';
				$state['error'] = $next->get_error_message();
				self::log( $state, 'ERROR: ' . $state['error'] );
				self::save_state( $state );
				self::remove_maintenance();
				return self::summary( $state );
			}
			$state['step'] = $next;
			self::save_state( $state );
		}

		return self::summary( $state );
	}

	/**
	 * Run the current step once.
	 *
	 * @param array $state State (by reference).
	 * @return string|WP_Error Next step.
	 */
	private static function run_step( array &$state ) {
		switch ( $state['step'] ) {
			case 'download':
				return self::step_download( $state );
			case 'prepare':
				return self::step_prepare( $state );
			case 'safety':
				return self::step_safety( $state );
			case 'maintenance':
				self::enable_maintenance();
				return 'extract';
			case 'extract':
				return self::step_extract( $state );
			case 'import':
				return self::step_import( $state );
			case 'post_import':
				return self::step_post_import( $state );
			case 'replace':
				return self::step_replace( $state );
			case 'finish':
				return self::step_finish( $state );
		}
		return new WP_Error( 'bucket_vault_step', __( 'Unknown restore step.', 'bucket-vault' ) );
	}

	/**
	 * Step: make the archive available locally.
	 *
	 * @param array $state State.
	 * @return string|WP_Error
	 */
	private static function step_download( array &$state ) {
		$local = Bucket_Vault_Local_Store::path( $state['archive'] );
		if ( $local && file_exists( $local ) ) {
			$state['zip_path'] = $local;
			self::log( $state, 'Using the local archive.' );
			return 'prepare';
		}
		if ( 'remote' !== $state['source'] ) {
			return new WP_Error( 'bucket_vault_missing_archive', __( 'The backup file no longer exists locally.', 'bucket-vault' ) );
		}
		$client = Bucket_Vault_Settings::client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		$dest   = Bucket_Vault_Local_Store::tmp_dir() . '/restore-' . $state['archive'];
		$result = $client->download( $state['remote_key'], $dest );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$state['zip_path'] = $dest;
		self::log( $state, 'Downloaded the archive from storage.' );
		return 'prepare';
	}

	/**
	 * Step: read the manifest and stage db.sql.
	 *
	 * @param array $state State.
	 * @return string|WP_Error
	 */
	private static function step_prepare( array &$state ) {
		$raw = Bucket_Vault_Archive::read_entry( $state['zip_path'], 'manifest.json' );
		if ( is_wp_error( $raw ) ) {
			return new WP_Error( 'bucket_vault_bad_archive', __( 'This is not a BucketVault backup (manifest.json missing).', 'bucket-vault' ) );
		}
		$manifest = json_decode( $raw, true );
		if ( ! is_array( $manifest ) || empty( $manifest['table_prefix'] ) || empty( $manifest['db_tables'] ) ) {
			return new WP_Error( 'bucket_vault_bad_archive', __( 'The backup manifest is invalid.', 'bucket-vault' ) );
		}
		$state['manifest'] = $manifest;

		$db_path = Bucket_Vault_Local_Store::tmp_dir() . '/restore-db.sql';
		$result  = Bucket_Vault_Archive::extract_entry_to_file( $state['zip_path'], 'db.sql', $db_path );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$state['db_path'] = $db_path;

		$pairs   = array();
		$old     = trailingslashit( $manifest['site_url'] ?? '' );
		$new     = trailingslashit( $state['target']['siteurl'] );
		$old_home = trailingslashit( $manifest['home_url'] ?? '' );
		$new_home = trailingslashit( $state['target']['home'] );
		if ( '' !== trim( $old, '/' ) && rtrim( $old, '/' ) !== rtrim( $new, '/' ) ) {
			$pairs[] = array( rtrim( $old, '/' ), rtrim( $new, '/' ) );
		}
		if ( '' !== trim( $old_home, '/' ) && rtrim( $old_home, '/' ) !== rtrim( $new_home, '/' ) && rtrim( $old_home, '/' ) !== rtrim( $old, '/' ) ) {
			$pairs[] = array( rtrim( $old_home, '/' ), rtrim( $new_home, '/' ) );
		}
		$state['default_pairs'] = $pairs;

		self::log( $state, 'Manifest loaded: ' . ( $manifest['site_url'] ?? '?' ) . ' (prefix ' . $manifest['table_prefix'] . ').' );
		return 'await_confirm';
	}

	/**
	 * Step: pre-restore safety backup.
	 *
	 * @param array $state State.
	 * @return string|WP_Error
	 */
	private static function step_safety( array &$state ) {
		if ( empty( $state['options']['safety'] ) ) {
			return 'maintenance';
		}
		$job    = new Bucket_Vault_Backup_Job();
		$result = $job->run( 'restore-safety', true );
		if ( is_wp_error( $result ) ) {
			return new WP_Error(
				'bucket_vault_safety_failed',
				sprintf( /* translators: %s: error */ __( 'The safety backup failed (%s). Uncheck the safety backup option to continue anyway.', 'bucket-vault' ), $result->get_error_message() )
			);
		}
		self::log( $state, 'Safety backup created: ' . $result['filename'] );
		return 'maintenance';
	}

	/**
	 * Step: extract files.
	 *
	 * @param array $state State.
	 * @return string|WP_Error
	 */
	private static function step_extract( array &$state ) {
		if ( empty( $state['options']['files'] ) ) {
			return 'import';
		}
		$result = Bucket_Vault_Archive::extract_chunk(
			$state['zip_path'],
			array( 'db.sql', 'manifest.json' ),
			array(
				'wp-content/plugins/bucket-vault',
				'wp-content/bucket-vault-backups',
				'wp-content/bucket-vault-tmp',
				'wp-content/bucket-vault-logs',
			),
			(int) $state['extract_index'],
			250
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$state['extract_index'] = $result['next_index'];
		if ( ! empty( $result['failed'] ) ) {
			foreach ( array_slice( $result['failed'], 0, 10 ) as $failed ) {
				self::log( $state, 'Could not write: ' . $failed );
			}
		}
		return $result['done'] ? 'import' : 'extract';
	}

	/**
	 * Step: import the database dump in chunks.
	 *
	 * @param array $state State.
	 * @return string|WP_Error
	 */
	private static function step_import( array &$state ) {
		if ( empty( $state['options']['db'] ) ) {
			return 'post_import';
		}
		$importer = new Bucket_Vault_DB_Import();
		$opened   = $importer->open( $state['db_path'], (int) $state['db_offset'] );
		if ( is_wp_error( $opened ) ) {
			return $opened;
		}
		$result = $importer->run_batch( 20, 300 );
		$importer->close();

		$state['db_offset'] = $result['offset'];
		foreach ( array_slice( $result['errors'], 0, 5 ) as $error ) {
			self::log( $state, 'SQL: ' . $error );
		}
		if ( $result['done'] ) {
			self::log( $state, 'Database import finished.' );
			return 'post_import';
		}
		return 'import';
	}

	/**
	 * Step: keep the plugin active, repoint the prefix, optionally drop old tables.
	 *
	 * @param array $state State.
	 * @return string|WP_Error
	 */
	private static function step_post_import( array &$state ) {
		global $wpdb;

		$prefix        = $state['manifest']['table_prefix'];
		$options_table = $prefix . 'options';

		// 1. Make sure the restored active_plugins list keeps BucketVault running.
		$active  = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM `' . str_replace( '`', '``', $options_table ) . '` WHERE option_name = %s', 'active_plugins' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$plugins = maybe_unserialize( $active );
		if ( ! is_array( $plugins ) ) {
			$plugins = array();
		}
		$self = plugin_basename( BUCKET_VAULT_FILE );
		if ( ! in_array( $self, $plugins, true ) ) {
			$plugins[] = $self;
			$wpdb->update( $options_table, array( 'option_value' => serialize( $plugins ) ), array( 'option_name' => 'active_plugins' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			self::log( $state, 'Re-activated BucketVault in the restored database.' );
		}

		// 2. Repoint the table prefix in wp-config when restoring into another install.
		if ( $state['target']['prefix'] !== $prefix && ! empty( $state['options']['update_prefix'] ) ) {
			$updated = self::update_wp_config_prefix( $prefix );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
			self::log( $state, sprintf( 'wp-config table prefix updated from %s to %s.', $state['target']['prefix'], $prefix ) );
		}

		// 3. Optionally drop the target's previous tables (only ones with its prefix).
		if ( ! empty( $state['options']['drop_old'] ) ) {
			foreach ( $state['target']['tables'] as $table ) {
				if ( 0 !== strpos( $table, $state['target']['prefix'] ) ) {
					continue;
				}
				if ( in_array( $table, $state['manifest']['db_tables'], true ) ) {
					continue;
				}
				$wpdb->query( 'DROP TABLE IF EXISTS `' . str_replace( '`', '``', $table ) . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
			self::log( $state, 'Dropped the previous tables.' );
		}

		return 'replace';
	}

	/**
	 * Step: serialization-safe search/replace in chunks.
	 *
	 * @param array $state State.
	 * @return string|WP_Error
	 */
	private static function step_replace( array &$state ) {
		global $wpdb;

		if ( empty( $state['pairs'] ) ) {
			return 'finish';
		}
		$tables   = $state['manifest']['db_tables'];
		$total    = count( $tables );
		$index    = (int) $state['replace_table_index'];
		$offset   = (int) $state['replace_offset'];
		$replacer = new Bucket_Vault_Search_Replace( $state['pairs'] );
		$start    = microtime( true );

		while ( $index < $total && ( microtime( true ) - $start ) < 20 ) {
			$table = $tables[ $index ];
			$quoted = '`' . str_replace( '`', '``', $table ) . '`';

			$columns = self::replaceable_columns( $table );
			$pk      = self::primary_key( $table );
			if ( empty( $columns ) || empty( $pk ) ) {
				if ( empty( $pk ) && ! empty( $columns ) ) {
					self::log( $state, 'Skipped search/replace (no primary key): ' . $table );
				}
				++$index;
				$offset = 0;
				continue;
			}

			$rows = $wpdb->get_results( 'SELECT * FROM ' . $quoted . ' LIMIT ' . (int) $offset . ', ' . self::CHUNK_ROWS, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( empty( $rows ) ) {
				++$index;
				$offset = 0;
				continue;
			}

			foreach ( $rows as $row ) {
				$changes = array();
				foreach ( $columns as $column ) {
					if ( ! isset( $row[ $column ] ) ) {
						continue;
					}
					$new = $replacer->replace( $row[ $column ] );
					if ( $new !== $row[ $column ] ) {
						$changes[ $column ] = $new;
					}
				}
				if ( $changes ) {
					$where = array();
					foreach ( $pk as $pk_column ) {
						if ( isset( $row[ $pk_column ] ) ) {
							$where[ $pk_column ] = $row[ $pk_column ];
						}
					}
					if ( $where ) {
						$updated = $wpdb->update( $table, $changes, $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
						if ( false === $updated ) {
							self::log( $state, 'Update failed in ' . $table . ': ' . $wpdb->last_error );
						}
					}
				}
			}
			$offset += self::CHUNK_ROWS;
		}

		$state['replace_table_index'] = $index;
		$state['replace_offset']      = $offset;
		if ( $index >= $total ) {
			self::log( $state, 'Search/replace finished.' );
			return 'finish';
		}
		return 'replace';
	}

	/**
	 * Step: final cleanup.
	 *
	 * @param array $state State.
	 * @return string
	 */
	private static function step_finish( array &$state ) {
		global $wpdb;

		$prefix        = $state['manifest']['table_prefix'];
		$options_table = '`' . str_replace( '`', '``', $prefix . 'options' ) . '`';

		// Drop stale caches from the restored database.
		$wpdb->query( "DELETE FROM $options_table WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// The restored DB contains a snapshot of the backup state from when it was
		// taken ("running"); clear it so the UI is not misleading.
		$wpdb->query( $wpdb->prepare( "DELETE FROM $options_table WHERE option_name IN (%s, %s)", 'bucket_vault_state', 'bucket_vault_lock' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// Guarantee the restored site knows its address.
		$wpdb->update( $prefix . 'options', array( 'option_value' => $state['target']['siteurl'] ), array( 'option_name' => 'siteurl' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->update( $prefix . 'options', array( 'option_value' => $state['target']['home'] ), array( 'option_name' => 'home' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		wp_cache_flush();
		self::remove_maintenance();
		$state['finished'] = time();
		self::log( $state, 'Restore finished.' );
		Bucket_Vault_Logger::finish();
		return 'done';
	}

	/**
	 * Cancel a restore.
	 *
	 * @param array $state State.
	 */
	private static function cancel( array $state ) {
		self::remove_maintenance();
		Bucket_Vault_Logger::set_current( $state['log_file'] ?? '' );
		Bucket_Vault_Logger::log( 'Restore cancelled by user.' );
		$tmp = str_replace( '\\', '/', Bucket_Vault_Local_Store::tmp_dir() );
		foreach ( array( $state['db_path'], $state['zip_path'] ) as $path ) {
			if ( $path && file_exists( $path ) && 0 === strpos( str_replace( '\\', '/', $path ), $tmp ) ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
		@unlink( self::state_path() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		Bucket_Vault_Logger::finish( 'Restore cancelled.' );
	}

	/**
	 * Parse a "old => new" textarea.
	 *
	 * @param string $text Text.
	 * @return array[]
	 */
	private static function parse_pairs( $text ) {
		$pairs = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || false === strpos( $line, '=>' ) ) {
				continue;
			}
			list( $old, $new ) = array_map( 'trim', explode( '=>', $line, 2 ) );
			if ( '' !== $old ) {
				$pairs[] = array( $old, $new );
			}
		}
		return $pairs;
	}

	/**
	 * Columns worth running search/replace on.
	 *
	 * @param string $table Table name.
	 * @return string[]
	 */
	private static function replaceable_columns( $table ) {
		global $wpdb;
		$columns = $wpdb->get_results( 'SHOW COLUMNS FROM `' . str_replace( '`', '``', $table ) . '`', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out     = array();
		foreach ( (array) $columns as $column ) {
			$type = strtolower( $column['Type'] );
			if ( preg_match( '/char|text|json|enum|set/', $type ) ) {
				$out[] = $column['Field'];
			}
		}
		return $out;
	}

	/**
	 * Primary key columns.
	 *
	 * @param string $table Table name.
	 * @return string[]
	 */
	private static function primary_key( $table ) {
		global $wpdb;
		$rows = $wpdb->get_results( 'SHOW KEYS FROM `' . str_replace( '`', '``', $table ) . "` WHERE Key_name = 'PRIMARY'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( empty( $rows ) ) {
			return array();
		}
		usort(
			$rows,
			function ( $a, $b ) {
				return (int) $a['Seq_in_index'] - (int) $b['Seq_in_index'];
			}
		);
		return array_map(
			function ( $row ) {
				return $row['Column_name'];
			},
			$rows
		);
	}

	/**
	 * Update $table_prefix in wp-config.php (with a .bak copy).
	 *
	 * @param string $prefix New prefix.
	 * @return true|WP_Error
	 */
	private static function update_wp_config_prefix( $prefix ) {
		$config = ABSPATH . 'wp-config.php';
		if ( ! file_exists( $config ) ) {
			$config = dirname( untrailingslashit( ABSPATH ) ) . '/wp-config.php';
		}
		if ( ! file_exists( $config ) ) {
			return new WP_Error( 'bucket_vault_wpconfig', __( 'wp-config.php was not found.', 'bucket-vault' ) );
		}
		if ( ! is_writable( $config ) ) {
			return new WP_Error( 'bucket_vault_wpconfig', __( 'wp-config.php is not writable.', 'bucket-vault' ) );
		}
		$contents = file_get_contents( $config ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $contents || ! preg_match( '/\$table_prefix\s*=\s*([\'"])(.*?)\1\s*;/', $contents, $match, PREG_OFFSET_CAPTURE ) ) {
			return new WP_Error( 'bucket_vault_wpconfig', __( 'Could not find $table_prefix in wp-config.php.', 'bucket-vault' ) );
		}
		$replacement = '$table_prefix = \'' . addcslashes( $prefix, "\\'" ) . '\';';
		$updated     = substr_replace( $contents, $replacement, $match[0][1], strlen( $match[0][0] ) );

		copy( $config, $config . '.bak' );
		$tmp = $config . '.tmp';
		if ( false === file_put_contents( $tmp, $updated ) || ! rename( $tmp, $config ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return new WP_Error( 'bucket_vault_wpconfig', __( 'Could not write wp-config.php.', 'bucket-vault' ) );
		}
		return true;
	}

	/**
	 * Summary for the browser.
	 *
	 * @param array $state State.
	 * @return array
	 */
	private static function summary( array $state ) {
		$manifest = $state['manifest'];
		return array(
			'step'          => $state['step'],
			'done'          => 'done' === $state['step'],
			'await_confirm' => 'await_confirm' === $state['step'],
			'error'         => $state['error'],
			'archive'       => $state['archive'],
			'manifest'      => array(
				'site_url'     => $manifest['site_url'] ?? '',
				'home_url'     => $manifest['home_url'] ?? '',
				'table_prefix' => $manifest['table_prefix'] ?? '',
				'wp_version'   => $manifest['wp_version'] ?? '',
				'created_at'   => $manifest['created_at'] ?? '',
				'db_tables'    => count( $manifest['db_tables'] ?? array() ),
				'files'        => $manifest['files'] ?? array(),
			),
			'target'        => array(
				'siteurl' => $state['target']['siteurl'],
				'home'    => $state['target']['home'],
				'prefix'  => $state['target']['prefix'],
			),
			'default_pairs' => $state['default_pairs'],
			'pairs'         => $state['pairs'],
			'log'           => array_slice( $state['log'], -20 ),
			'progress'      => array(
				'db_offset'             => $state['db_offset'],
				'extract_index'         => $state['extract_index'],
				'replace_table_index'   => $state['replace_table_index'],
				'replace_offset'        => $state['replace_offset'],
			),
		);
	}

	/**
	 * Create the .maintenance file.
	 */
	private static function enable_maintenance() {
		$file = ABSPATH . '.maintenance';
		file_put_contents( $file, "<?php\n\$upgrading = " . time() . ";\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Refresh the maintenance timestamp (WP only honors it for 10 minutes).
	 */
	private static function touch_maintenance() {
		$file = ABSPATH . '.maintenance';
		if ( file_exists( $file ) ) {
			file_put_contents( $file, "<?php\n\$upgrading = " . time() . ";\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Remove the .maintenance file.
	 */
	private static function remove_maintenance() {
		$file = ABSPATH . '.maintenance';
		if ( file_exists( $file ) ) {
			@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}
}
