<?php
/**
 * Pure PHP streaming database exporter for Simple WP Vault.
 *
 * Uses WordPress $wpdb exclusively (no exec() or mysqldump).
 * Streams compressed SQL directly to database.sql.gz via gzopen()/gzwrite()/gzclose(),
 * falling back cleanly to plain database.sql if zlib is unavailable.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Exports site database tables in resumable row batches.
 */
class SWV_DB_Exporter {

	/**
	 * Number of rows fetched per export step.
	 *
	 * @var int
	 */
	const ROW_BATCH_SIZE = 500;

	/**
	 * Number of rows combined into each SQL INSERT statement.
	 *
	 * @var int
	 */
	const INSERT_GROUP_SIZE = 50;

	/**
	 * Discover all database tables matching the current site's $wpdb->prefix.
	 *
	 * @return array<int, string> Sorted list of table names.
	 */
	public static function get_tables() {
		global $wpdb;

		$prefix  = (string) $wpdb->prefix;
		$pattern = $wpdb->esc_like( $prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pattern ) );

		if ( ! is_array( $results ) ) {
			return array();
		}

		$tables = array();
		foreach ( $results as $table ) {
			$table = (string) $table;
			if ( 0 === strpos( $table, $prefix ) && self::is_safe_identifier( $table ) ) {
				$tables[] = $table;
			}
		}

		sort( $tables );

		return $tables;
	}

	/**
	 * Export one resumable batch of the database into the job folder.
	 *
	 * @param array<string, mixed> $state   Current backup job state.
	 * @param string               $job_dir Absolute backup job directory path.
	 * @return array{state: array<string, mixed>, done: bool, message: string, error?: bool}
	 */
	public static function export_batch( array $state, $job_dir ) {
		global $wpdb;

		$use_gzip = function_exists( 'gzopen' ) && function_exists( 'gzwrite' ) && function_exists( 'gzclose' );
		$filename = ! empty( $state['db_file'] ) ? (string) $state['db_file'] : ( $use_gzip ? 'database.sql.gz' : 'database.sql' );
		$db_path  = untrailingslashit( wp_normalize_path( $job_dir ) ) . '/' . basename( $filename );

		$state['db_file'] = $filename;

		// Write header on the very first DB step.
		if ( empty( $state['db_header_written'] ) ) {
			$header = self::build_header( $state );
			if ( ! self::write_chunk( $db_path, $header, $use_gzip, true ) ) {
				return array(
					'state'   => $state,
					'done'    => false,
					'error'   => true,
					'message' => __( 'Failed to create database dump file inside backup folder.', 'simple-wp-vault' ),
				);
			}

			$state['db_header_written'] = true;
			clearstatcache( true, $db_path );
			$state['db_size'] = file_exists( $db_path ) ? (int) filesize( $db_path ) : 0;
		}

		$tables       = isset( $state['db_tables'] ) && is_array( $state['db_tables'] ) ? $state['db_tables'] : array();
		$total_tables = count( $tables );
		$table_index  = isset( $state['db_table_index'] ) ? (int) $state['db_table_index'] : 0;
		$row_offset   = isset( $state['db_row_offset'] ) ? (int) $state['db_row_offset'] : 0;

		// All tables finished: append footer and complete DB export phase.
		if ( $table_index >= $total_tables ) {
			$footer = "\nSET FOREIGN_KEY_CHECKS = 1;\n-- End of Simple WP Vault Database Export\n";
			if ( ! self::write_chunk( $db_path, $footer, $use_gzip, false ) ) {
				return array(
					'state'   => $state,
					'done'    => false,
					'error'   => true,
					'message' => __( 'Failed to finalize database dump footer.', 'simple-wp-vault' ),
				);
			}

			clearstatcache( true, $db_path );
			$state['db_size'] = file_exists( $db_path ) ? (int) filesize( $db_path ) : 0;

			return array(
				'state'   => $state,
				'done'    => true,
				'message' => sprintf(
					/* translators: %d: total number of exported tables */
					__( 'Database export complete (%d tables).', 'simple-wp-vault' ),
					$total_tables
				),
			);
		}

		$table = (string) $tables[ $table_index ];
		if ( ! self::is_safe_identifier( $table ) ) {
			$state['db_table_index'] = $table_index + 1;
			$state['db_row_offset']  = 0;

			return array(
				'state'   => $state,
				'done'    => false,
				'message' => __( 'Skipped invalid table identifier.', 'simple-wp-vault' ),
			);
		}

		$quoted_table = self::escape_identifier( $table );
		$sql_buffer   = '';

		// Emit table structure before the first row batch.
		if ( 0 === $row_offset ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$create_row = $wpdb->get_row( "SHOW CREATE TABLE {$quoted_table}", ARRAY_N );
			if ( ! is_array( $create_row ) || ! isset( $create_row[1] ) ) {
				SWV_Logger::log( sprintf( 'Could not read schema for table %s; skipping.', $table ), 'WARNING' );
				$state['db_table_index'] = $table_index + 1;
				$state['db_row_offset']  = 0;

				return array(
					'state'   => $state,
					'done'    => false,
					'message' => sprintf(
						/* translators: %s: table name */
						__( 'Skipped unreadable table: %s', 'simple-wp-vault' ),
						$table
					),
				);
			}

			$sql_buffer .= "\n-- --------------------------------------------------------\n";
			$sql_buffer .= sprintf( "-- Table structure for table %s\n", $quoted_table );
			$sql_buffer .= "-- --------------------------------------------------------\n";
			$sql_buffer .= "DROP TABLE IF EXISTS {$quoted_table};\n";
			$sql_buffer .= rtrim( (string) $create_row[1], "; \t\n\r" ) . ";\n\n";
		}

		// Detect binary/blob columns so binary payloads are safely hex-encoded.
		$binary_map = self::get_binary_columns( $table );

		// Fetch one batch of rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$quoted_table} LIMIT %d OFFSET %d", self::ROW_BATCH_SIZE, $row_offset ),
			ARRAY_A
		);

		$row_count = is_array( $rows ) ? count( $rows ) : 0;

		if ( $row_count > 0 ) {
			$columns        = array_keys( $rows[0] );
			$quoted_columns = implode( ', ', array_map( array( __CLASS__, 'escape_identifier' ), $columns ) );
			$value_groups   = array();

			foreach ( $rows as $row ) {
				$values = array();
				foreach ( $columns as $col ) {
					$is_binary = ! empty( $binary_map[ $col ] );
					$values[]  = self::format_sql_value( $row[ $col ], $is_binary );
				}

				$value_groups[] = '(' . implode( ', ', $values ) . ')';

				if ( count( $value_groups ) >= self::INSERT_GROUP_SIZE ) {
					$sql_buffer  .= "INSERT INTO {$quoted_table} ({$quoted_columns}) VALUES " . implode( ', ', $value_groups ) . ";\n";
					$value_groups = array();
				}
			}

			if ( ! empty( $value_groups ) ) {
				$sql_buffer .= "INSERT INTO {$quoted_table} ({$quoted_columns}) VALUES " . implode( ', ', $value_groups ) . ";\n";
			}
		}

		if ( '' !== $sql_buffer && ! self::write_chunk( $db_path, $sql_buffer, $use_gzip, false ) ) {
			return array(
				'state'   => $state,
				'done'    => false,
				'error'   => true,
				'message' => sprintf(
					/* translators: %s: table name */
					__( 'Failed to write SQL batch for table %s.', 'simple-wp-vault' ),
					$table
				),
			);
		}

		clearstatcache( true, $db_path );
		$state['db_size'] = file_exists( $db_path ) ? (int) filesize( $db_path ) : 0;

		if ( $row_count < self::ROW_BATCH_SIZE ) {
			$state['db_table_index'] = $table_index + 1;
			$state['db_row_offset']  = 0;
		} else {
			$state['db_row_offset'] = $row_offset + $row_count;
		}

		$display_index = min( $table_index + 1, $total_tables );

		return array(
			'state'   => $state,
			'done'    => false,
			'message' => sprintf(
				/* translators: 1: current table number, 2: total tables, 3: table name */
				__( 'Exporting database (%1$d/%2$d): %3$s', 'simple-wp-vault' ),
				$display_index,
				$total_tables,
				$table
			),
		);
	}

	/**
	 * Build SQL dump header comment recording site metadata for Phase 4 restore.
	 *
	 * @param array<string, mixed> $state Current backup job state.
	 * @return string
	 */
	private static function build_header( array $state ) {
		global $wpdb, $wp_version;

		$charset    = ! empty( $wpdb->charset ) ? $wpdb->charset : 'utf8mb4';
		$backup_id  = isset( $state['backup_id'] ) ? (string) $state['backup_id'] : '';
		$created_at = isset( $state['started_at'] ) ? (string) $state['started_at'] : gmdate( 'c' );
		$site_url   = function_exists( 'site_url' ) ? site_url() : '';
		$home_url   = function_exists( 'home_url' ) ? home_url() : '';
		$wp_ver     = isset( $wp_version ) ? (string) $wp_version : '';

		return implode(
			"\n",
			array(
				'-- Simple WP Vault Database Export',
				'-- Plugin Version: ' . SWV_VERSION,
				'-- Backup ID: ' . $backup_id,
				'-- Timestamp (UTC): ' . $created_at,
				'-- site_url: ' . $site_url,
				'-- home_url: ' . $home_url,
				'-- table_prefix: ' . $wpdb->prefix,
				'-- wp_version: ' . $wp_ver,
				'-- php_version: ' . PHP_VERSION,
				'',
				'SET NAMES ' . self::sanitize_charset( $charset ) . ';',
				"SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';",
				'SET FOREIGN_KEY_CHECKS = 0;',
				'',
			)
		) . "\n";
	}

	/**
	 * Map column names that use binary/blob storage types.
	 *
	 * @param string $table Unquoted table name.
	 * @return array<string, bool>
	 */
	private static function get_binary_columns( $table ) {
		global $wpdb;

		$quoted_table = self::escape_identifier( $table );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$columns = $wpdb->get_results( "SHOW COLUMNS FROM {$quoted_table}", ARRAY_A );
		$map     = array();

		if ( ! is_array( $columns ) ) {
			return $map;
		}

		foreach ( $columns as $col ) {
			if ( empty( $col['Field'] ) || empty( $col['Type'] ) ) {
				continue;
			}

			$type = strtolower( (string) $col['Type'] );
			if ( preg_match( '/\b(blob|tinyblob|mediumblob|longblob|binary|varbinary|bit)\b/', $type ) ) {
				$map[ (string) $col['Field'] ] = true;
			}
		}

		return $map;
	}

	/**
	 * Format a single database value safely for SQL INSERT syntax.
	 *
	 * @param mixed $value     Column value.
	 * @param bool  $is_binary Whether the column uses a binary/blob type.
	 * @return string
	 */
	private static function format_sql_value( $value, $is_binary ) {
		global $wpdb;

		if ( null === $value ) {
			return 'NULL';
		}

		$str = (string) $value;

		if ( $is_binary || false !== strpos( $str, "\0" ) ) {
			return '' === $str ? "''" : '0x' . bin2hex( $str );
		}

		if ( is_object( $wpdb ) && method_exists( $wpdb, '_real_escape' ) ) {
			$escaped = $wpdb->_real_escape( $str );
		} else {
			$escaped = addslashes( $str );
		}

		return "'" . $escaped . "'";
	}

	/**
	 * Write a SQL chunk to either a gzip file or plain SQL file.
	 *
	 * @param string $path     Target dump file path.
	 * @param string $content  SQL content to write.
	 * @param bool   $use_gzip Whether to compress with zlib.
	 * @param bool   $truncate True to create/overwrite, false to append.
	 * @return bool
	 */
	private static function write_chunk( $path, $content, $use_gzip, $truncate ) {
		if ( $use_gzip ) {
			$mode   = $truncate ? 'wb6' : 'ab6';
			$handle = gzopen( $path, $mode );
			if ( false === $handle ) {
				return false;
			}

			$length  = strlen( $content );
			$written = ( 0 === $length ) ? 0 : gzwrite( $handle, $content );
			gzclose( $handle );

			return false !== $written && $written === $length;
		}

		$flags = $truncate ? LOCK_EX : ( FILE_APPEND | LOCK_EX );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false !== file_put_contents( $path, $content, $flags );
	}

	/**
	 * Safely quote a SQL identifier with backticks.
	 *
	 * @param string $identifier Table or column name.
	 * @return string
	 */
	public static function escape_identifier( $identifier ) {
		return '`' . str_replace( '`', '``', (string) $identifier ) . '`';
	}

	/**
	 * Check whether a table name contains only safe SQL identifier characters.
	 *
	 * @param string $identifier Raw table name.
	 * @return bool
	 */
	private static function is_safe_identifier( $identifier ) {
		return 1 === preg_match( '/^[a-zA-Z0-9_\-$]+$/', (string) $identifier );
	}

	/**
	 * Restrict charset name to safe identifier characters.
	 *
	 * @param string $charset Raw charset string.
	 * @return string
	 */
	private static function sanitize_charset( $charset ) {
		$clean = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $charset );
		return '' !== $clean ? $clean : 'utf8mb4';
	}
}
