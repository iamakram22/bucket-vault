<?php
/**
 * Streaming database dump using $wpdb only (no mysqldump dependency).
 *
 * @package BucketVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Writes a SQL dump of every table in the database.
 */
final class Bucket_Vault_DB_Dump {

	const ROWS_PER_INSERT = 200;

	private $handle;
	private $tables = array();

	/**
	 * Dump the database to a file.
	 *
	 * @param string $file Destination path.
	 * @return string[]|WP_Error Table names dumped.
	 */
	public function dump( $file ) {
		global $wpdb;

		$handle = fopen( $file, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return new WP_Error( 'bucket_vault_dump', __( 'Could not create the database dump file.', 'bucket-vault' ) );
		}
		$this->handle = $handle;
		$this->tables = array();

		$this->write( "SET NAMES '" . $wpdb->charset . "';\n" );
		$this->write( "SET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET SQL_MODE='';\n\n" );

		$rows = $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N );
		if ( ! is_array( $rows ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new WP_Error( 'bucket_vault_dump', __( 'Could not list database tables.', 'bucket-vault' ) );
		}

		foreach ( $rows as $row ) {
			$table = $row[0];
			$type  = isset( $row[1] ) ? strtoupper( $row[1] ) : 'BASE TABLE';
			$this->tables[] = $table;
			if ( 'VIEW' === $type ) {
				$this->dump_view( $table );
			} else {
				$this->dump_table( $table );
			}
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $this->tables;
	}

	/**
	 * Lowest row count collected so far (used for the manifest).
	 *
	 * @return string[]
	 */
	public function tables() {
		return $this->tables;
	}

	/**
	 * Write a chunk to the dump.
	 *
	 * @param string $sql SQL text.
	 */
	private function write( $sql ) {
		fwrite( $this->handle, $sql ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}

	/**
	 * Dump one table.
	 *
	 * @param string $table Table name.
	 */
	private function dump_table( $table ) {
		global $wpdb;

		$quoted = '`' . str_replace( '`', '``', $table ) . '`';
		$create = $wpdb->get_row( 'SHOW CREATE TABLE ' . $quoted, ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $create || ! isset( $create[1] ) ) {
			return;
		}

		$this->write( 'DROP TABLE IF EXISTS ' . $quoted . ";\n" );
		$this->write( rtrim( $create[1], ';' ) . ";\n" );

		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . $quoted, 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( empty( $columns ) ) {
			return;
		}
		$column_list = '`' . implode( '`,`', $columns ) . '`';

		$offset = 0;
		do {
			$rows = $wpdb->get_results( 'SELECT * FROM ' . $quoted . ' LIMIT ' . (int) $offset . ', ' . self::ROWS_PER_INSERT, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( empty( $rows ) ) {
				break;
			}
			$values = array();
			foreach ( $rows as $row ) {
				$cells = array();
				foreach ( $columns as $column ) {
					$value = $row[ $column ];
					$cells[] = null === $value ? 'NULL' : "'" . $wpdb->_real_escape( $value ) . "'";
				}
				$values[] = '(' . implode( ',', $cells ) . ')';
			}
			$this->write( 'INSERT INTO ' . $quoted . ' (' . $column_list . ") VALUES\n" . implode( ",\n", $values ) . ";\n" );
			$offset += self::ROWS_PER_INSERT;
			if ( count( $rows ) < self::ROWS_PER_INSERT ) {
				break;
			}
		} while ( true );

		$this->write( "\n" );
	}

	/**
	 * Dump a view definition.
	 *
	 * @param string $view View name.
	 */
	private function dump_view( $view ) {
		global $wpdb;

		$quoted = '`' . str_replace( '`', '``', $view ) . '`';
		$create = $wpdb->get_row( 'SHOW CREATE VIEW ' . $quoted, ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $create || ! isset( $create[1] ) ) {
			return;
		}
		$this->write( 'DROP VIEW IF EXISTS ' . $quoted . ";\n" );
		$this->write( rtrim( $create[1], ';' ) . ";\n\n" );
	}
}
