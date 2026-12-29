<?php
/**
 * Pure PHP serialization-safe search-and-replace helper for Simple WP Vault.
 *
 * Safely handles plain strings, JSON-escaped URLs (e.g., Elementor/Gutenberg),
 * PHP serialized arrays/objects (stdClass), and nested serialized strings without
 * instantiating arbitrary third-party classes or relying on exec()/WP-CLI.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Performs batched, serialization-safe URL/domain replacement across database tables.
 */
class SWV_Serializer {

	/**
	 * Default rows processed per batch step.
	 *
	 * @var int
	 */
	const ROW_BATCH_SIZE = 200;

	/**
	 * Maximum wall-clock seconds spent per step.
	 *
	 * @var int
	 */
	const MAX_SECONDS_PER_STEP = 10;

	/**
	 * Build normalized replacement pairs covering exact, protocol, and JSON-escaped URL forms.
	 *
	 * @param string $old_url Original site/home URL.
	 * @param string $new_url Current site/home URL.
	 * @return array<int, array{from: string, to: string}> Sorted longest-first.
	 */
	public static function build_url_pairs( $old_url, $new_url ) {
		$old = rtrim( trim( (string) $old_url ), '/' );
		$new = rtrim( trim( (string) $new_url ), '/' );

		if ( '' === $old || '' === $new || $old === $new ) {
			return array();
		}

		$candidates = array(
			array( $old, $new ),
		);

		// Also cover opposite scheme (http:// vs https://) of the old URL.
		if ( 0 === stripos( $old, 'https://' ) ) {
			$candidates[] = array( 'http://' . substr( $old, 8 ), $new );
		} elseif ( 0 === stripos( $old, 'http://' ) ) {
			$candidates[] = array( 'https://' . substr( $old, 7 ), $new );
		}

		$pairs = array();
		$seen  = array();

		foreach ( $candidates as $cand ) {
			$from = $cand[0];
			$to   = $cand[1];

			if ( $from !== $to && ! isset( $seen[ $from ] ) ) {
				$seen[ $from ] = true;
				$pairs[]       = array(
					'from' => $from,
					'to'   => $to,
				);
			}

			// JSON-escaped slash variant (e.g., https:\/\/example.com).
			$json_from = str_replace( '/', '\\/', $from );
			$json_to   = str_replace( '/', '\\/', $to );

			if ( $json_from !== $from && $json_from !== $json_to && ! isset( $seen[ $json_from ] ) ) {
				$seen[ $json_from ] = true;
				$pairs[]            = array(
					'from' => $json_from,
					'to'   => $json_to,
				);
			}
		}

		usort(
			$pairs,
			static function ( $a, $b ) {
				return strlen( $b['from'] ) <=> strlen( $a['from'] );
			}
		);

		return $pairs;
	}

	/**
	 * Recursively replace $search with $replace in strings, arrays, objects, and serialized payloads.
	 *
	 * @param mixed                                        $data    Value to transform.
	 * @param string|array<int, array{from:string,to:string}> $search  Search string or prebuilt pairs array.
	 * @param string                                       $replace Replacement string (ignored if $search is pairs array).
	 * @return mixed Transformed value.
	 */
	public static function replace_in_value( $data, $search, $replace = '' ) {
		if ( is_array( $search ) ) {
			$pairs = $search;
		} else {
			$pairs = self::build_url_pairs( (string) $search, (string) $replace );
			if ( empty( $pairs ) && '' !== (string) $search && (string) $search !== (string) $replace ) {
				$pairs = array(
					array(
						'from' => (string) $search,
						'to'   => (string) $replace,
					),
				);
			}
		}

		if ( empty( $pairs ) ) {
			return $data;
		}

		return self::recursive_replace( $data, $pairs, 0 );
	}

	/**
	 * Run one batched step of serialization-safe search-and-replace across prefixed tables.
	 *
	 * @param string               $old_url      Original URL from backup manifest.
	 * @param string               $new_url      Current site URL.
	 * @param string               $table_prefix Database table prefix.
	 * @param array<string, mixed> $batch_state  State array holding cursor fields.
	 * @return array{state: array<string, mixed>, done: bool, rows_updated: int, message: string}
	 */
	public static function search_replace_tables( $old_url, $new_url, $table_prefix, array $batch_state ) {
		global $wpdb;

		$pairs = self::build_url_pairs( $old_url, $new_url );
		if ( empty( $pairs ) ) {
			return array(
				'state'        => $batch_state,
				'done'         => true,
				'rows_updated' => 0,
				'message'      => __( 'No URL changes required.', 'simple-wp-vault' ),
			);
		}

		// Initialize table list on the first step.
		if ( ! isset( $batch_state['sr_tables'] ) || ! is_array( $batch_state['sr_tables'] ) ) {
			$batch_state['sr_tables']      = self::get_prefixed_tables( $table_prefix );
			$batch_state['sr_table_index'] = 0;
			$batch_state['sr_row_offset']  = 0;
			$batch_state['sr_rows_updated'] = 0;
		}

		$tables        = $batch_state['sr_tables'];
		$total_tables  = count( $tables );
		$table_index   = (int) ( $batch_state['sr_table_index'] ?? 0 );
		$row_offset    = (int) ( $batch_state['sr_row_offset'] ?? 0 );
		$rows_updated  = 0;
		$start_time    = microtime( true );
		$current_table = '';

		while ( $table_index < $total_tables && ( microtime( true ) - $start_time ) < self::MAX_SECONDS_PER_STEP ) {
			$table         = (string) $tables[ $table_index ];
			$current_table = $table;
			$quoted_table  = SWV_DB_Exporter::escape_identifier( $table );

			$meta          = self::get_table_columns_meta( $table );
			$primary_keys  = $meta['primary'];
			$text_columns  = $meta['text'];

			// Skip guid column on posts table to preserve immutable feed identifiers.
			if ( $table === $table_prefix . 'posts' ) {
				$text_columns = array_values( array_diff( $text_columns, array( 'guid' ) ) );
			}

			if ( empty( $primary_keys ) || empty( $text_columns ) ) {
				$table_index++;
				$row_offset = 0;
				continue;
			}

			$select_cols = array_values( array_unique( array_merge( $primary_keys, $text_columns ) ) );
			$select_sql  = implode( ', ', array_map( array( 'SWV_DB_Exporter', 'escape_identifier' ), $select_cols ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT {$select_sql} FROM {$quoted_table} LIMIT %d OFFSET %d", self::ROW_BATCH_SIZE, $row_offset ),
				ARRAY_A
			);

			$row_count = is_array( $rows ) ? count( $rows ) : 0;

			if ( $row_count > 0 ) {
				foreach ( $rows as $row ) {
					$update_data = array();

					foreach ( $text_columns as $col ) {
						if ( ! array_key_exists( $col, $row ) || null === $row[ $col ] || '' === $row[ $col ] ) {
							continue;
						}

						$original = (string) $row[ $col ];
						$replaced = self::recursive_replace( $original, $pairs, 0 );

						if ( is_string( $replaced ) && $replaced !== $original ) {
							$update_data[ $col ] = $replaced;
						}
					}

					if ( ! empty( $update_data ) ) {
						$where = array();
						foreach ( $primary_keys as $pk ) {
							$where[ $pk ] = $row[ $pk ];
						}

						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$updated = $wpdb->update( $table, $update_data, $where );
						if ( false !== $updated && $updated > 0 ) {
							$rows_updated++;
						}
					}
				}
			}

			if ( $row_count < self::ROW_BATCH_SIZE ) {
				$table_index++;
				$row_offset = 0;
			} else {
				$row_offset += $row_count;
				// Yield back after a full batch on large tables.
				break;
			}
		}

		$batch_state['sr_table_index']  = $table_index;
		$batch_state['sr_row_offset']   = $row_offset;
		$batch_state['sr_rows_updated'] = (int) ( $batch_state['sr_rows_updated'] ?? 0 ) + $rows_updated;

		if ( $table_index >= $total_tables ) {
			return array(
				'state'        => $batch_state,
				'done'         => true,
				'rows_updated' => $rows_updated,
				'message'      => sprintf(
					/* translators: %d: total rows updated */
					__( 'URL replacement complete (%d rows updated).', 'simple-wp-vault' ),
					(int) $batch_state['sr_rows_updated']
				),
			);
		}

		return array(
			'state'        => $batch_state,
			'done'         => false,
			'rows_updated' => $rows_updated,
			'message'      => sprintf(
				/* translators: 1: table index, 2: total tables, 3: table name */
				__( 'Updating URLs (%1$d/%2$d): %3$s', 'simple-wp-vault' ),
				min( $table_index + 1, $total_tables ),
				$total_tables,
				$current_table
			),
		);
	}

	/**
	 * Recursive engine handling serialized strings, nested serialized data, arrays, and stdClass objects.
	 *
	 * @param mixed                                       $data  Current value.
	 * @param array<int, array{from:string,to:string}>    $pairs Replacement pairs.
	 * @param int                                         $depth Recursion depth guard.
	 * @return mixed
	 */
	private static function recursive_replace( $data, array $pairs, $depth ) {
		if ( $depth > 25 ) {
			return $data;
		}

		if ( is_string( $data ) ) {
			if ( self::looks_serialized( $data ) ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
				$unserialized = @unserialize( $data, array( 'allowed_classes' => array( 'stdClass' ) ) );

				if ( false !== $unserialized || 'b:0;' === $data ) {
					if ( self::contains_incomplete_class( $unserialized ) ) {
						// Fallback: rebuild serialized string tokens safely without instantiating unknown classes.
						return self::replace_in_raw_serialized( $data, $pairs, $depth + 1 );
					}

					$replaced = self::recursive_replace( $unserialized, $pairs, $depth + 1 );
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
					return serialize( $replaced );
				}
			}

			return self::apply_pairs( $data, $pairs );
		}

		if ( is_array( $data ) ) {
			$result = array();
			foreach ( $data as $key => $value ) {
				$new_key            = is_string( $key ) ? self::recursive_replace( $key, $pairs, $depth + 1 ) : $key;
				$result[ $new_key ] = self::recursive_replace( $value, $pairs, $depth + 1 );
			}
			return $result;
		}

		if ( is_object( $data ) ) {
			if ( $data instanceof __PHP_Incomplete_Class ) {
				return $data;
			}

			$copy = clone $data;
			foreach ( get_object_vars( $copy ) as $prop => $value ) {
				$copy->$prop = self::recursive_replace( $value, $pairs, $depth + 1 );
			}
			return $copy;
		}

		return $data;
	}

	/**
	 * Safely replace strings inside raw PHP serialized payloads containing unknown/incomplete classes,
	 * recalculating exact byte lengths for every s:N:"..."; token.
	 *
	 * @param string                                   $serialized Raw serialized string.
	 * @param array<int, array{from:string,to:string}> $pairs      Replacement pairs.
	 * @param int                                      $depth      Recursion guard.
	 * @return string
	 */
	private static function replace_in_raw_serialized( $serialized, array $pairs, $depth ) {
		$len    = strlen( $serialized );
		$pos    = 0;
		$output = '';

		while ( $pos < $len ) {
			// Match serialized string token header: s:<digits>:"
			if ( 's' === $serialized[ $pos ] && ( $pos + 2 ) < $len && ':' === $serialized[ $pos + 1 ] ) {
				if ( preg_match( '/\Gs:(\d+):"/', $serialized, $match, 0, $pos ) ) {
					$str_len    = (int) $match[1];
					$header_len = strlen( $match[0] );
					$value_pos  = $pos + $header_len;
					$close_pos  = $value_pos + $str_len;

					if ( ( $close_pos + 1 ) < $len && '";' === substr( $serialized, $close_pos, 2 ) ) {
						$raw_value = substr( $serialized, $value_pos, $str_len );
						$new_value = self::recursive_replace( $raw_value, $pairs, $depth + 1 );
						$output   .= 's:' . strlen( $new_value ) . ':"' . $new_value . '";';
						$pos       = $close_pos + 2;
						continue;
					}
				}
			}

			$output .= $serialized[ $pos ];
			$pos++;
		}

		return $output;
	}

	/**
	 * Apply replacement pairs to a plain string.
	 *
	 * @param string                                   $text  Input text.
	 * @param array<int, array{from:string,to:string}> $pairs Replacement pairs.
	 * @return string
	 */
	private static function apply_pairs( $text, array $pairs ) {
		foreach ( $pairs as $pair ) {
			if ( false !== strpos( $text, $pair['from'] ) ) {
				$text = str_replace( $pair['from'], $pair['to'], $text );
			}
		}
		return $text;
	}

	/**
	 * Check whether a string looks like PHP serialized data.
	 *
	 * @param string $data Candidate string.
	 * @return bool
	 */
	private static function looks_serialized( $data ) {
		if ( function_exists( 'is_serialized' ) ) {
			return is_serialized( $data, true );
		}

		$data = trim( $data );
		if ( 'N;' === $data ) {
			return true;
		}
		if ( strlen( $data ) < 4 || ':' !== $data[1] ) {
			return false;
		}
		$last = substr( $data, -1 );
		if ( ';' !== $last && '}' !== $last ) {
			return false;
		}

		return in_array( $data[0], array( 's', 'a', 'O', 'b', 'i', 'd', 'C' ), true );
	}

	/**
	 * Detect whether a decoded value contains any __PHP_Incomplete_Class object.
	 *
	 * @param mixed $value Decoded value.
	 * @param int   $depth Guard against circular refs.
	 * @return bool
	 */
	private static function contains_incomplete_class( $value, $depth = 0 ) {
		if ( $depth > 25 ) {
			return false;
		}

		if ( $value instanceof __PHP_Incomplete_Class ) {
			return true;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::contains_incomplete_class( $item, $depth + 1 ) ) {
					return true;
				}
			}
		} elseif ( is_object( $value ) ) {
			foreach ( get_object_vars( $value ) as $item ) {
				if ( self::contains_incomplete_class( $item, $depth + 1 ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * List tables matching the given table prefix.
	 *
	 * @param string $table_prefix Table prefix.
	 * @return array<int, string>
	 */
	private static function get_prefixed_tables( $table_prefix ) {
		global $wpdb;

		$pattern = $wpdb->esc_like( $table_prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pattern ) );

		if ( ! is_array( $results ) ) {
			return array();
		}

		$tables = array();
		foreach ( $results as $table ) {
			$table = (string) $table;
			if ( 0 === strpos( $table, $table_prefix ) ) {
				$tables[] = $table;
			}
		}

		sort( $tables );
		return $tables;
	}

	/**
	 * Discover primary key and text-based columns for a table.
	 *
	 * @param string $table Table name.
	 * @return array{primary: array<int, string>, text: array<int, string>}
	 */
	private static function get_table_columns_meta( $table ) {
		global $wpdb;

		$quoted_table = SWV_DB_Exporter::escape_identifier( $table );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$columns = $wpdb->get_results( "SHOW COLUMNS FROM {$quoted_table}", ARRAY_A );

		$primary = array();
		$text    = array();

		if ( ! is_array( $columns ) ) {
			return array(
				'primary' => $primary,
				'text'    => $text,
			);
		}

		foreach ( $columns as $col ) {
			if ( empty( $col['Field'] ) ) {
				continue;
			}

			$field = (string) $col['Field'];
			$type  = isset( $col['Type'] ) ? strtolower( (string) $col['Type'] ) : '';
			$key   = isset( $col['Key'] ) ? strtoupper( (string) $col['Key'] ) : '';

			if ( 'PRI' === $key ) {
				$primary[] = $field;
				continue;
			}

			if ( preg_match( '/\b(char|varchar|tinytext|text|mediumtext|longtext)\b/', $type ) ) {
				$text[] = $field;
			}
		}

		return array(
			'primary' => $primary,
			'text'    => $text,
		);
	}
}
