<?php
/**
 * Pure PHP chunked SQL importer for Simple WP Vault.
 *
 * Reads database.sql.gz (via gzopen/gzgets) or plain database.sql (via fopen/fgets)
 * in resumable byte-offset batches using $wpdb (no exec() or mysql CLI).
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Streams and executes SQL statements across multiple AJAX restore ticks.
 */
class SWV_DB_Importer {

	/**
	 * Maximum SQL queries executed per restore step.
	 *
	 * @var int
	 */
	const MAX_QUERIES_PER_STEP = 200;

	/**
	 * Maximum wall-clock seconds spent importing per step.
	 *
	 * @var int
	 */
	const MAX_SECONDS_PER_STEP = 10;

	/**
	 * Import one resumable batch of SQL statements from a backup dump file.
	 *
	 * @param array<string, mixed> $state   Restore state array.
	 * @param string               $db_path Absolute path to database.sql.gz or database.sql.
	 * @return array{state: array<string, mixed>, done: bool, message: string, error?: bool}
	 */
	public static function import_batch( array $state, $db_path ) {
		global $wpdb;

		if ( ! is_readable( $db_path ) ) {
			return array(
				'state'   => $state,
				'done'    => false,
				'error'   => true,
				'message' => __( 'Database backup file is missing or unreadable.', 'simple-wp-vault' ),
			);
		}

		$is_gzip = ( 'gz' === strtolower( pathinfo( $db_path, PATHINFO_EXTENSION ) ) );
		if ( $is_gzip && ( ! function_exists( 'gzopen' ) || ! function_exists( 'gzgets' ) ) ) {
			return array(
				'state'   => $state,
				'done'    => false,
				'error'   => true,
				'message' => __( 'PHP zlib (gzopen) is required to import database.sql.gz.', 'simple-wp-vault' ),
			);
		}

		$handle = $is_gzip ? gzopen( $db_path, 'rb' ) : fopen( $db_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return array(
				'state'   => $state,
				'done'    => false,
				'error'   => true,
				'message' => __( 'Could not open database backup file for reading.', 'simple-wp-vault' ),
			);
		}

		$offset = isset( $state['db_byte_offset'] ) ? (int) $state['db_byte_offset'] : 0;
		if ( $offset > 0 ) {
			if ( $is_gzip ) {
				gzseek( $handle, $offset );
			} else {
				fseek( $handle, $offset );
			}
		}

		// Disable foreign key checks during batch import.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0;' );

		$start_time      = microtime( true );
		$queries_run     = 0;
		$errors_this_run = 0;
		$buffer          = '';
		$parser          = array(
			'in_single'   => false,
			'in_double'   => false,
			'in_backtick' => false,
		);
		$reached_eof     = false;
		$last_safe_pos   = $offset;

		while ( $queries_run < self::MAX_QUERIES_PER_STEP && ( microtime( true ) - $start_time ) < self::MAX_SECONDS_PER_STEP ) {
			$line = $is_gzip ? gzgets( $handle ) : fgets( $handle );
			if ( false === $line ) {
				$reached_eof = true;
				break;
			}

			$in_any_quote = $parser['in_single'] || $parser['in_double'] || $parser['in_backtick'];

			// Skip empty lines and SQL comment headers when outside a multi-line query string.
			if ( '' === trim( $buffer ) && ! $in_any_quote ) {
				$trimmed = ltrim( $line );
				if ( '' === $trimmed || 0 === strpos( $trimmed, '--' ) || '#' === $trimmed[0] ) {
					$last_safe_pos = $is_gzip ? (int) gztell( $handle ) : (int) ftell( $handle );
					continue;
				}
			}

			$buffer .= $line;

			if ( self::statement_is_complete( $buffer, $line, $parser ) ) {
				$sql = trim( $buffer );
				$buffer = '';
				$parser = array(
					'in_single'   => false,
					'in_double'   => false,
					'in_backtick' => false,
				);

				if ( '' !== $sql && ';' !== $sql ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$result = $wpdb->query( $sql );
					$queries_run++;

					if ( false === $result ) {
						$errors_this_run++;
						SWV_Logger::log(
							sprintf(
								'SQL import warning: %s | Query: %s',
								! empty( $wpdb->last_error ) ? $wpdb->last_error : 'Unknown DB error',
								substr( preg_replace( '/\s+/', ' ', $sql ), 0, 180 )
							),
							'WARNING'
						);
					}
				}

				$last_safe_pos = $is_gzip ? (int) gztell( $handle ) : (int) ftell( $handle );
			}
		}

		// Flush any trailing non-empty query on EOF.
		if ( $reached_eof && '' !== trim( $buffer ) ) {
			$sql = trim( $buffer );
			if ( ';' !== $sql ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$result = $wpdb->query( $sql );
				$queries_run++;
				if ( false === $result ) {
					$errors_this_run++;
				}
			}
			$last_safe_pos = $is_gzip ? (int) gztell( $handle ) : (int) ftell( $handle );
		}

		if ( ! $reached_eof && ( $is_gzip ? gzeof( $handle ) : feof( $handle ) ) ) {
			$reached_eof = true;
		}

		if ( $is_gzip ) {
			gzclose( $handle );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
		}

		// Re-enable foreign key checks cleanly after step.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1;' );

		$state['db_byte_offset']      = $last_safe_pos;
		$state['db_queries_executed'] = (int) ( $state['db_queries_executed'] ?? 0 ) + $queries_run;
		$state['db_import_errors']    = (int) ( $state['db_import_errors'] ?? 0 ) + $errors_this_run;

		if ( $reached_eof ) {
			return array(
				'state'   => $state,
				'done'    => true,
				'message' => sprintf(
					/* translators: %d: total SQL queries executed */
					__( 'Database import complete (%d queries executed).', 'simple-wp-vault' ),
					(int) $state['db_queries_executed']
				),
			);
		}

		return array(
			'state'   => $state,
			'done'    => false,
			'message' => sprintf(
				/* translators: %d: total SQL queries executed so far */
				__( 'Importing database... (%d queries executed)', 'simple-wp-vault' ),
				(int) $state['db_queries_executed']
			),
		);
	}

	/**
	 * Track quote/backtick state across a newly appended line and check for a terminating semicolon.
	 *
	 * @param string $buffer Full accumulated buffer.
	 * @param string $line   Newly appended line.
	 * @param array  $parser Quote state passed by reference.
	 * @return bool True when a complete SQL statement terminated outside quotes.
	 */
	private static function statement_is_complete( $buffer, $line, array &$parser ) {
		$len = strlen( $line );

		for ( $i = 0; $i < $len; $i++ ) {
			$ch   = $line[ $i ];
			$prev = $i > 0 ? $line[ $i - 1 ] : '';

			if ( $parser['in_single'] ) {
				if ( "'" === $ch ) {
					// Count consecutive preceding backslashes to distinguish escaped vs real quote.
					if ( ! self::is_escaped( $line, $i ) ) {
						// Handle SQL doubled single-quote escape ('').
						if ( ( $i + 1 ) < $len && "'" === $line[ $i + 1 ] ) {
							$i++;
						} else {
							$parser['in_single'] = false;
						}
					}
				}
				continue;
			}

			if ( $parser['in_double'] ) {
				if ( '"' === $ch && ! self::is_escaped( $line, $i ) ) {
					$parser['in_double'] = false;
				}
				continue;
			}

			if ( $parser['in_backtick'] ) {
				if ( '`' === $ch ) {
					if ( ( $i + 1 ) < $len && '`' === $line[ $i + 1 ] ) {
						$i++;
					} else {
						$parser['in_backtick'] = false;
					}
				}
				continue;
			}

			if ( "'" === $ch ) {
				$parser['in_single'] = true;
			} elseif ( '"' === $ch ) {
				$parser['in_double'] = true;
			} elseif ( '`' === $ch ) {
				$parser['in_backtick'] = true;
			} elseif ( '-' === $ch && '-' === $prev ) {
				// Inline SQL comment extends to end of line.
				break;
			}
		}

		if ( $parser['in_single'] || $parser['in_double'] || $parser['in_backtick'] ) {
			return false;
		}

		$trimmed = rtrim( $buffer );
		return '' !== $trimmed && ';' === substr( $trimmed, -1 );
	}

	/**
	 * Determine whether character at $index is escaped by an odd number of preceding backslashes.
	 *
	 * @param string $line  Current SQL line.
	 * @param int    $index Character index.
	 * @return bool
	 */
	private static function is_escaped( $line, $index ) {
		$backslashes = 0;
		for ( $j = $index - 1; $j >= 0 && '\\' === $line[ $j ]; $j-- ) {
			$backslashes++;
		}
		return 1 === ( $backslashes % 2 );
	}
}
