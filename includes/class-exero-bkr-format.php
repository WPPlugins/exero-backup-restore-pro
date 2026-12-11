<?php
/**
 * The .exero backup format.
 *
 * File   = 16-byte header ("EXEROBKP", format version, reserved) + entries.
 * Entry  = 20-byte header (type, flags, path length, data size, modified
 *          time) + path + data + CRC32 of the data (4 bytes).
 * Types  = M (manifest, JSON) · D (database) · F (file inside wp-content)
 *          · E (end: its size field holds the number of entries before it).
 *
 * The database entry is a sequence of independent gzip blocks, each one
 * preceded by its length (4 bytes). Every block holds whole records, so a
 * restore can stop between blocks and continue in the next request:
 *   T = table: name without prefix, CREATE statement, columns, the kind of
 *       each column (text, bit field or other) and the column whose values
 *       start with the table prefix.
 *   R = row: one value per column (length + bytes, or NULL).
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Format helpers and a reader.
 */
class Exero_BKR_Format {

	const MAGIC          = 'EXEROBKP';
	const VERSION        = 1;
	const FILE_HEADER    = 16;
	const ENTRY_HEADER   = 20;
	const TRAILER        = 4;
	const T_MANIFEST     = 'M';
	const T_DATABASE     = 'D';
	const T_FILE         = 'F';
	const T_END          = 'E';
	const FLAG_GZ_BLOCKS = 1;
	const NULL_LENGTH    = 4294967295;
	const TABLE_TOKEN    = '__EXERO_TABLE__';
	const EXTENSION      = 'exero';

	/**
	 * Header of the whole file.
	 *
	 * @return string
	 */
	public static function file_header() {
		return self::MAGIC . pack( 'n', self::VERSION ) . str_repeat( "\0", 6 );
	}

	/**
	 * Header of one entry (path included).
	 *
	 * @param string $type  Type.
	 * @param int    $flags Flags.
	 * @param string $path  Path.
	 * @param int    $size  Data size.
	 * @param int    $mtime Modified time.
	 * @return string
	 */
	public static function entry_header( $type, $flags, $path, $size, $mtime ) {
		return pack( 'a1CnJJ', $type, $flags, strlen( $path ), $size, max( 0, (int) $mtime ) ) . $path;
	}

	/**
	 * Bytes an entry takes in the file.
	 *
	 * @param int $path_length Path length.
	 * @param int $size        Data size.
	 * @return int
	 */
	public static function entry_length( $path_length, $size ) {
		return self::ENTRY_HEADER + $path_length + $size + self::TRAILER;
	}

	/**
	 * Whether this PHP can handle the format (64-bit integers and zlib).
	 *
	 * @return bool
	 */
	public static function supported() {
		return PHP_INT_SIZE >= 8 && function_exists( 'gzencode' ) && function_exists( 'gzdecode' ) && function_exists( 'hash_init' );
	}

	/**
	 * Opens a backup and checks its header.
	 *
	 * @param string $file Path.
	 * @return resource|WP_Error
	 */
	public static function open( $file ) {
		$handle = is_readable( $file ) ? Exero_BKR_IO::open( $file, 'rb' ) : false;
		if ( ! $handle ) {
			return new WP_Error( 'exero_open', __( 'The backup file could not be opened.', 'exero-backup-restore-pro' ) );
		}
		$head = (string) Exero_BKR_IO::read( $handle, self::FILE_HEADER );
		if ( strlen( $head ) !== self::FILE_HEADER || 0 !== strpos( $head, self::MAGIC ) ) {
			Exero_BKR_IO::close( $handle );
			return new WP_Error( 'exero_magic', __( 'This is not an Exero backup file (.exero).', 'exero-backup-restore-pro' ) );
		}
		$version = unpack( 'n', substr( $head, 8, 2 ) );
		if ( (int) $version[1] > self::VERSION ) {
			Exero_BKR_IO::close( $handle );
			return new WP_Error( 'exero_version', __( 'This backup was made with a newer version of the plugin. Update Exero Backup & Restore PRO and try again.', 'exero-backup-restore-pro' ) );
		}
		return $handle;
	}

	/**
	 * Reads the entry header at the current position.
	 *
	 * @param resource $handle Stream.
	 * @return array|false Type, flags, path, size, mtime and data offset.
	 */
	public static function read_entry( $handle ) {
		$bin = (string) Exero_BKR_IO::read( $handle, self::ENTRY_HEADER );
		if ( strlen( $bin ) !== self::ENTRY_HEADER ) {
			return false;
		}
		$h    = unpack( 'a1type/Cflags/npath/Jsize/Jmtime', $bin );
		$path = '';
		if ( $h['path'] > 0 ) {
			$path = (string) Exero_BKR_IO::read( $handle, $h['path'] );
			if ( strlen( $path ) !== $h['path'] ) {
				return false;
			}
		}
		return array(
			'type'   => $h['type'],
			'flags'  => $h['flags'],
			'path'   => $path,
			'size'   => $h['size'],
			'mtime'  => $h['mtime'],
			'offset' => ftell( $handle ),
		);
	}

	/**
	 * Walks the whole file without reading the data: checks the structure and
	 * returns the manifest and where the database and the files are.
	 *
	 * @param string $file Path.
	 * @return array|WP_Error
	 */
	public static function inspect( $file ) {
		$handle = self::open( $file );
		if ( is_wp_error( $handle ) ) {
			return $handle;
		}
		$total    = (int) filesize( $file );
		$info     = array(
			'manifest'  => null,
			'database'  => null,
			'files'     => 0,
			'bytes'     => 0,
			'first'     => self::FILE_HEADER,
			'file_size' => $total,
		);
		$entries  = 0;
		$complete = false;
		$error    = __( 'The backup file is incomplete or damaged (it may not have finished downloading or uploading).', 'exero-backup-restore-pro' );

		while ( true ) {
			$position = ftell( $handle );
			$entry    = self::read_entry( $handle );
			if ( false === $entry ) {
				break;
			}
			if ( self::T_END === $entry['type'] ) {
				$complete = ( (int) $entry['size'] === $entries ) && ( $entry['offset'] + self::TRAILER === $total );
				break;
			}
			$end = $entry['offset'] + $entry['size'] + self::TRAILER;
			if ( $end > $total ) {
				break;
			}
			if ( self::T_MANIFEST === $entry['type'] ) {
				if ( $entry['size'] > 1048576 ) {
					break;
				}
				$json             = (string) Exero_BKR_IO::read( $handle, $entry['size'] );
				$info['manifest'] = json_decode( $json, true );
			} elseif ( self::T_DATABASE === $entry['type'] ) {
				$info['database'] = array(
					'offset' => $entry['offset'],
					'size'   => $entry['size'],
					'flags'  => $entry['flags'],
					'entry'  => $position,
				);
			} elseif ( self::T_FILE === $entry['type'] ) {
				++$info['files'];
				$info['bytes'] += $entry['size'];
			}
			++$entries;
			fseek( $handle, $end );
		}
		Exero_BKR_IO::close( $handle );

		if ( ! $complete || ! is_array( $info['manifest'] ) || empty( $info['manifest']['format'] ) ) {
			return new WP_Error( 'exero_damaged', $error );
		}
		return $info;
	}

	/**
	 * Packs a value of a database row.
	 *
	 * @param string|null $value Value.
	 * @return string
	 */
	public static function pack_value( $value ) {
		if ( null === $value ) {
			return pack( 'N', self::NULL_LENGTH );
		}
		$value = (string) $value;
		return pack( 'N', strlen( $value ) ) . $value;
	}

	/**
	 * Packs a short string (up to 65535 bytes).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function pack_short( $value ) {
		return pack( 'n', strlen( $value ) ) . $value;
	}

	/**
	 * Packs a long string.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function pack_long( $value ) {
		return pack( 'N', strlen( $value ) ) . $value;
	}
}
