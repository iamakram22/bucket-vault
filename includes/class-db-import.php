<?php
/**
 * Streaming SQL import with a quote-aware statement parser.
 *
 * @package BucketVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads a SQL dump statement by statement and executes it.
 */
final class Bucket_Vault_DB_Import {

	private $handle = null;
	private $buffer = '';
	private $eof    = false;

	/**
	 * Open a dump file at a byte offset.
	 *
	 * @param string $file   Path.
	 * @param int    $offset Byte offset.
	 * @return true|WP_Error
	 */
	public function open( $file, $offset = 0 ) {
		$this->handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $this->handle ) {
			return new WP_Error( 'bucket_vault_import', __( 'Could not open the database dump.', 'bucket-vault' ) );
		}
		if ( $offset > 0 ) {
			fseek( $this->handle, $offset );
		}
		$this->buffer = '';
		$this->eof    = false;
		return true;
	}

	/**
	 * Close the file.
	 */
	public function close() {
		if ( $this->handle ) {
			fclose( $this->handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$this->handle = null;
		}
	}

	/**
	 * Current byte offset that would resume the import exactly.
	 *
	 * @return int
	 */
	public function offset() {
		if ( ! $this->handle ) {
			return 0;
		}
		$pos = ftell( $this->handle );
		return max( 0, $pos - strlen( $this->buffer ) );
	}

	/**
	 * Read one line, honoring the push-back buffer.
	 *
	 * @return string|false
	 */
	private function read_line() {
		if ( '' !== $this->buffer ) {
			$line         = $this->buffer;
			$this->buffer = '';
			return $line;
		}
		return fgets( $this->handle );
	}

	/**
	 * Next SQL statement (quote/escape aware).
	 *
	 * @return string|false
	 */
	public function next_statement() {
		if ( ! $this->handle ) {
			return false;
		}
		$sql      = '';
		$in_quote = false;
		$quote    = '';
		$escaped  = false;

		while ( ( $line = $this->read_line() ) !== false ) {
			$length = strlen( $line );
			for ( $i = 0; $i < $length; $i++ ) {
				$char = $line[ $i ];
				if ( $in_quote ) {
					$sql .= $char;
					if ( $escaped ) {
						$escaped = false;
					} elseif ( '\\' === $char ) {
						$escaped = true;
					} elseif ( $char === $quote ) {
						$in_quote = false;
					}
				} elseif ( "'" === $char || '"' === $char || '`' === $char ) {
					$in_quote = true;
					$quote    = $char;
					$sql     .= $char;
				} elseif ( ';' === $char ) {
					$this->buffer = substr( $line, $i + 1 );
					return trim( $sql );
				} else {
					$sql .= $char;
				}
			}
		}
		$this->eof = true;
		$sql       = trim( $sql );
		return '' === $sql ? false : $sql;
	}

	/**
	 * Execute a batch of statements within a time budget.
	 *
	 * @param int $max_seconds    Time budget.
	 * @param int $max_statements Statement cap.
	 * @return array{done: bool, offset: int, statements: int, errors: string[]}
	 */
	public function run_batch( $max_seconds = 20, $max_statements = 200 ) {
		global $wpdb;

		$start  = microtime( true );
		$count  = 0;
		$errors = array();
		$done   = false;

		$suppress = $wpdb->suppress_errors( true );
		while ( $count < $max_statements ) {
			$statement = $this->next_statement();
			if ( false === $statement ) {
				$done = true;
				break;
			}
			if ( '' !== $statement ) {
				$result = $wpdb->query( $statement ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				if ( false === $result ) {
					$errors[] = substr( $statement, 0, 100 ) . ' … ' . $wpdb->last_error;
				}
			}
			++$count;
			if ( microtime( true ) - $start >= $max_seconds ) {
				break;
			}
		}
		$wpdb->suppress_errors( $suppress );

		if ( ! $done ) {
			$done = $this->eof;
		}

		if ( $done ) {
			// Dumps may disable autocommit / FK checks for speed; never leave the
			// connection in a transaction that would be rolled back at shutdown.
			$wpdb->query( 'COMMIT' );
			$wpdb->query( 'SET AUTOCOMMIT=1' );
			$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
		}

		return array(
			'done'       => $done,
			'offset'     => $this->offset(),
			'statements' => $count,
			'errors'     => $errors,
		);
	}
}
