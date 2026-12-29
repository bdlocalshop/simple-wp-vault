<?php
/**
 * Chunked wp-content/ file archiver for Simple WP Vault.
 *
 * Scans WP_CONTENT_DIR to a flat file list, applies forced/default/custom exclusions,
 * and archives files in resumable batches split across wp-content-part-{N}.zip files.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles scanning and batched ZipArchive chunking of wp-content/.
 */
class SWV_File_Archiver {

	/**
	 * Temporary flat file list filename inside a backup job directory.
	 *
	 * @var string
	 */
	const FILE_LIST_NAME = 'file-list.txt';

	/**
	 * Maximum files processed per AJAX/cron step.
	 *
	 * @var int
	 */
	const MAX_FILES_PER_STEP = 150;

	/**
	 * Maximum wall-clock seconds spent zipping in a single step.
	 *
	 * @var int
	 */
	const MAX_SECONDS_PER_STEP = 12;

	/**
	 * Scan WP_CONTENT_DIR into file-list.txt honoring forced, default, and custom exclusions.
	 *
	 * @param string               $job_dir  Absolute backup job directory path.
	 * @param array<string, mixed> $settings Plugin settings array.
	 * @return array{success: bool, total_files: int, message: string}
	 */
	public static function scan_files( $job_dir, array $settings ) {
		$content_root = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$list_path    = untrailingslashit( wp_normalize_path( $job_dir ) ) . '/' . self::FILE_LIST_NAME;
		$exclusions   = self::get_all_exclusions( $settings );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $list_path, 'wb' );
		if ( false === $handle ) {
			return array(
				'success'     => false,
				'total_files' => 0,
				'message'     => __( 'Unable to create temporary file-list.txt for scanning.', 'simple-wp-vault' ),
			);
		}

		$root_len    = strlen( $content_root ) + 1;
		$total_files = 0;

		try {
			$dir_iterator = new RecursiveDirectoryIterator(
				$content_root,
				FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO
			);

			$filter_iterator = new RecursiveCallbackFilterIterator(
				$dir_iterator,
				static function ( $current ) use ( $root_len, $exclusions ) {
					/** @var SplFileInfo $current */
					if ( $current->isLink() ) {
						return false;
					}

					$full = wp_normalize_path( $current->getPathname() );
					$rel  = substr( $full, $root_len );

					if ( false === $rel || '' === $rel ) {
						return true;
					}

					if ( self::is_excluded( $rel, $current->isDir(), $exclusions ) ) {
						return false;
					}

					return true;
				}
			);

			$iterator = new RecursiveIteratorIterator( $filter_iterator, RecursiveIteratorIterator::LEAVES_ONLY );

			foreach ( $iterator as $item ) {
				/** @var SplFileInfo $item */
				if ( $item->isLink() || ! $item->isFile() || ! $item->isReadable() ) {
					continue;
				}

				$full = wp_normalize_path( $item->getPathname() );
				$rel  = substr( $full, $root_len );

				if ( false === $rel || '' === $rel ) {
					continue;
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, $rel . "\n" );
				$total_files++;
			}
		} catch ( Exception $e ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return array(
				'success'     => false,
				'total_files' => $total_files,
				'message'     => sprintf(
					/* translators: %s: error detail */
					__( 'Error scanning wp-content/: %s', 'simple-wp-vault' ),
					$e->getMessage()
				),
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		return array(
			'success'     => true,
			'total_files' => $total_files,
			'message'     => sprintf(
				/* translators: %d: number of files discovered */
				__( 'Scanned wp-content/: %d files queued for archiving.', 'simple-wp-vault' ),
				$total_files
			),
		);
	}

	/**
	 * Archive one resumable batch of files into chunked wp-content-part-{N}.zip archives.
	 *
	 * @param array<string, mixed> $state    Current backup job state.
	 * @param string               $job_dir  Absolute backup job directory path.
	 * @param array<string, mixed> $settings Plugin settings array.
	 * @return array{state: array<string, mixed>, done: bool, message: string, error?: bool}
	 */
	public static function archive_batch( array $state, $job_dir, array $settings ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return array(
				'state'   => $state,
				'done'    => false,
				'error'   => true,
				'message' => __( 'The PHP ZipArchive extension is required for file archiving in this step. Please enable php_zip in XAMPP.', 'simple-wp-vault' ),
			);
		}

		$job_dir      = untrailingslashit( wp_normalize_path( $job_dir ) );
		$content_root = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$list_path    = $job_dir . '/' . self::FILE_LIST_NAME;

		$chunk_mb          = isset( $settings['chunk_size_mb'] ) ? max( 10, min( 100, absint( $settings['chunk_size_mb'] ) ) ) : 50;
		$chunk_limit_bytes = $chunk_mb * 1024 * 1024;

		$total_files     = isset( $state['total_files'] ) ? (int) $state['total_files'] : 0;
		$processed_files = isset( $state['processed_files'] ) ? (int) $state['processed_files'] : 0;
		$byte_offset     = isset( $state['file_byte_offset'] ) ? (int) $state['file_byte_offset'] : 0;
		$current_part    = isset( $state['current_part'] ) ? max( 1, (int) $state['current_part'] ) : 1;
		$part_has_files  = ! empty( $state['current_part_files'] );

		if ( 0 === $total_files || ! is_readable( $list_path ) ) {
			$state['content_parts'] = self::collect_part_metadata( $job_dir );
			return array(
				'state'   => $state,
				'done'    => true,
				'message' => __( 'No wp-content/ files required archiving.', 'simple-wp-vault' ),
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $list_path, 'rb' );
		if ( false === $handle ) {
			return array(
				'state'   => $state,
				'done'    => false,
				'error'   => true,
				'message' => __( 'Unable to open file-list.txt for archiving.', 'simple-wp-vault' ),
			);
		}

		if ( $byte_offset > 0 ) {
			fseek( $handle, $byte_offset );
		}

		$start_time      = microtime( true );
		$files_this_step = 0;
		$zip             = null;
		$zip_open        = false;
		$part_name       = self::get_part_filename( $current_part );
		$part_path       = $job_dir . '/' . $part_name;
		$part_disk_size  = file_exists( $part_path ) ? (int) filesize( $part_path ) : 0;
		$batch_added     = 0;
		$reached_eof     = false;

		while ( true ) {
			if ( $files_this_step >= self::MAX_FILES_PER_STEP || ( microtime( true ) - $start_time ) >= self::MAX_SECONDS_PER_STEP ) {
				break;
			}

			$line = fgets( $handle );
			if ( false === $line ) {
				$reached_eof = true;
				break;
			}

			$next_offset = (int) ftell( $handle );
			$rel_path    = trim( str_replace( '\\', '/', $line ) );

			if ( '' === $rel_path ) {
				$byte_offset = $next_offset;
				continue;
			}

			$full_path = $content_root . '/' . $rel_path;

			// Skip files that disappeared or became unreadable after scanning.
			if ( is_link( $full_path ) || ! is_file( $full_path ) || ! is_readable( $full_path ) ) {
				$processed_files++;
				$files_this_step++;
				$byte_offset = $next_offset;
				continue;
			}

			$file_size = filesize( $full_path );
			$file_size = false !== $file_size ? (int) $file_size : 0;

			$is_oversized = $file_size >= $chunk_limit_bytes;

			// Roll over to a new part BEFORE adding a file if the chunk would exceed limit.
			$would_exceed = $part_has_files && ( ( $part_disk_size + $batch_added + $file_size ) > $chunk_limit_bytes );
			if ( $would_exceed || ( $is_oversized && $part_has_files ) ) {
				if ( $zip_open && $zip instanceof ZipArchive ) {
					$zip->close();
					$zip_open = false;
				}
				clearstatcache( true, $part_path );
				$current_part++;
				$part_name      = self::get_part_filename( $current_part );
				$part_path      = $job_dir . '/' . $part_name;
				$part_disk_size = file_exists( $part_path ) ? (int) filesize( $part_path ) : 0;
				$batch_added    = 0;
				$part_has_files = false;
			}

			// Open current ZipArchive part lazily.
			if ( ! $zip_open ) {
				$zip = new ZipArchive();
				$res = $zip->open( $part_path, ZipArchive::CREATE );
				if ( true !== $res ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $handle );
					return array(
						'state'   => $state,
						'done'    => false,
						'error'   => true,
						'message' => sprintf(
							/* translators: 1: zip filename, 2: ZipArchive error code */
							__( 'Could not open zip archive %1$s (error code: %2$d).', 'simple-wp-vault' ),
							$part_name,
							(int) $res
						),
					);
				}
				$zip_open = true;
			}

			$zip->addFile( $full_path, 'wp-content/' . $rel_path );
			$part_has_files = true;
			$batch_added   += $file_size;
			$processed_files++;
			$files_this_step++;
			$byte_offset = $next_offset;

			// If a single file exceeds chunk limit, isolate it in its own zip part.
			if ( $is_oversized ) {
				$zip->close();
				$zip_open = false;
				clearstatcache( true, $part_path );
				$current_part++;
				$part_name      = self::get_part_filename( $current_part );
				$part_path      = $job_dir . '/' . $part_name;
				$part_disk_size = 0;
				$batch_added    = 0;
				$part_has_files = false;
			}
		}

		// Flush current ZipArchive handle at end of batch.
		if ( $zip_open && $zip instanceof ZipArchive ) {
			$zip->close();
			clearstatcache( true, $part_path );
			$closed_size = file_exists( $part_path ) ? (int) filesize( $part_path ) : 0;

			// Check actual compressed zip size against limit before next batch.
			if ( ! $reached_eof && $part_has_files && $closed_size >= $chunk_limit_bytes ) {
				$current_part++;
				$part_has_files = false;
			}
		}

		if ( ! $reached_eof && feof( $handle ) ) {
			$reached_eof = true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		$state['processed_files']    = $processed_files;
		$state['file_cursor']        = $processed_files;
		$state['file_byte_offset']   = $byte_offset;
		$state['current_part']       = $current_part;
		$state['current_part_files'] = $part_has_files ? 1 : 0;
		$state['content_parts']      = self::collect_part_metadata( $job_dir );

		if ( $reached_eof ) {
			return array(
				'state'   => $state,
				'done'    => true,
				'message' => sprintf(
					/* translators: 1: processed files count, 2: zip parts count */
					__( 'Archived %1$d files across %2$d zip part(s).', 'simple-wp-vault' ),
					$processed_files,
					count( $state['content_parts'] )
				),
			);
		}

		return array(
			'state'   => $state,
			'done'    => false,
			'message' => sprintf(
				/* translators: 1: part number, 2: processed count, 3: total count */
				__( 'Archiving wp-content (part %1$d): %2$d / %3$d files', 'simple-wp-vault' ),
				$current_part,
				$processed_files,
				$total_files
			),
		);
	}

	/**
	 * Build the filename for a given 1-based archive part number.
	 *
	 * @param int $part_number 1-based part index.
	 * @return string
	 */
	public static function get_part_filename( $part_number ) {
		return sprintf( 'wp-content-part-%d.zip', max( 1, (int) $part_number ) );
	}

	/**
	 * Collect all generated wp-content-part-{N}.zip files with exact byte sizes.
	 *
	 * @param string $job_dir Absolute backup job directory path.
	 * @return array<int, array{file: string, size: int}>
	 */
	public static function collect_part_metadata( $job_dir ) {
		$job_dir = untrailingslashit( wp_normalize_path( $job_dir ) );
		$parts   = array();

		if ( ! is_dir( $job_dir ) ) {
			return $parts;
		}

		$entries = scandir( $job_dir );
		if ( ! is_array( $entries ) ) {
			return $parts;
		}

		foreach ( $entries as $entry ) {
			if ( 1 === preg_match( '/^wp-content-part-(\d+)\.zip$/', $entry, $matches ) ) {
				$path = $job_dir . '/' . $entry;
				clearstatcache( true, $path );
				$parts[] = array(
					'index' => (int) $matches[1],
					'file'  => $entry,
					'size'  => file_exists( $path ) ? (int) filesize( $path ) : 0,
				);
			}
		}

		usort(
			$parts,
			static function ( $a, $b ) {
				return $a['index'] <=> $b['index'];
			}
		);

		return array_map(
			static function ( $item ) {
				return array(
					'file' => $item['file'],
					'size' => $item['size'],
				);
			},
			$parts
		);
	}

	/**
	 * Merge forced, default, and admin-configured exclusion patterns.
	 *
	 * @param array<string, mixed> $settings Plugin settings array.
	 * @return array<int, string>
	 */
	public static function get_all_exclusions( array $settings ) {
		$defaults = array(
			SWV_BACKUP_DIR_NAME . '/',
			'cache/',
			'upgrade/',
			'debug.log',
		);

		$effective = SWV_Activator::get_effective_exclusions( $settings );
		$merged    = array();

		foreach ( array_merge( $defaults, $effective ) as $pattern ) {
			$norm = ltrim( str_replace( '\\', '/', trim( (string) $pattern ) ), '/' );
			if ( '' === $norm ) {
				continue;
			}
			if ( ! in_array( $norm, $merged, true ) ) {
				$merged[] = $norm;
			}
		}

		return $merged;
	}

	/**
	 * Determine whether a relative wp-content/ path matches any exclusion rule.
	 *
	 * @param string             $rel_path   Normalized relative path under WP_CONTENT_DIR.
	 * @param bool               $is_dir     Whether the candidate is a directory.
	 * @param array<int, string> $exclusions Normalized exclusion patterns.
	 * @return bool
	 */
	public static function is_excluded( $rel_path, $is_dir, array $exclusions ) {
		$is_win   = ( 0 === stripos( PHP_OS, 'WIN' ) );
		$path_cmp = $is_win ? strtolower( $rel_path ) : $rel_path;
		$base_cmp = basename( $path_cmp );

		foreach ( $exclusions as $rule ) {
			$rule_cmp = $is_win ? strtolower( $rule ) : $rule;
			$is_rule_dir = ( '/' === substr( $rule_cmp, -1 ) );
			$trimmed     = rtrim( $rule_cmp, '/' );

			if ( '' === $trimmed ) {
				continue;
			}

			if ( $is_rule_dir ) {
				if ( $path_cmp === $trimmed || 0 === strpos( $path_cmp, $trimmed . '/' ) ) {
					return true;
				}
			} else {
				if ( $path_cmp === $trimmed || 0 === strpos( $path_cmp, $trimmed . '/' ) ) {
					return true;
				}
				// Match top-level filename patterns like "debug.log" inside wp-content/.
				if ( false === strpos( $trimmed, '/' ) && ! $is_dir && $base_cmp === $trimmed ) {
					return true;
				}
			}
		}

		return false;
	}
}
