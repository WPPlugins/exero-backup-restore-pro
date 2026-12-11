<?php
/**
 * Direct file access, in one place.
 *
 * A backup is read and written in pieces (files of any size, positions inside
 * a large archive, appending upload chunks). WP_Filesystem has no way to
 * stream, seek or append, so these few PHP functions are used directly, only
 * from this class.
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * File helpers.
 */
class Exero_BKR_IO {

	/**
	 * Opens a file or a php:// stream.
	 *
	 * @param string $path Path.
	 * @param string $mode Mode.
	 * @return resource|false
	 */
	public static function open( $path, $mode ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- See the class description; a missing file is handled by the caller.
		return @fopen( $path, $mode );
	}

	/**
	 * Closes a stream.
	 *
	 * @param resource $handle Stream.
	 */
	public static function close( $handle ) {
		if ( is_resource( $handle ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See the class description.
			fclose( $handle );
		}
	}

	/**
	 * Reads up to $length bytes.
	 *
	 * @param resource $handle Stream.
	 * @param int      $length Bytes.
	 * @return string|false
	 */
	public static function read( $handle, $length ) {
		if ( $length <= 0 ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- See the class description.
		return fread( $handle, $length );
	}

	/**
	 * Writes to a stream.
	 *
	 * @param resource $handle Stream.
	 * @param string   $data   Data.
	 * @return bool Whether everything was written.
	 */
	public static function write( $handle, $data ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- See the class description.
		$written = fwrite( $handle, $data );
		return false !== $written && strlen( $data ) === $written;
	}

	/**
	 * Writes a small file.
	 *
	 * @param string $file     Path.
	 * @param string $contents Contents.
	 * @return bool
	 */
	public static function put( $file, $contents ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Small local files inside the plugin's own folder in uploads.
		return false !== @file_put_contents( $file, $contents );
	}

	/**
	 * Reads a small local file.
	 *
	 * @param string $file Path.
	 * @return string
	 */
	public static function get( $file ) {
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file, not a remote request.
		return (string) file_get_contents( $file );
	}

	/**
	 * Moves a file inside the same site.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return bool
	 */
	public static function move( $from, $to ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Moving one file at a time is what lets a restore be undone; the caller handles a failure.
		return @rename( $from, $to );
	}

	/**
	 * Removes an empty folder.
	 *
	 * @param string $dir Folder.
	 */
	public static function remove_dir( $dir ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Temporary folders of a restore; a folder that is not empty is simply left.
		@rmdir( $dir );
	}

	/**
	 * Sets the modification time of a restored file.
	 *
	 * @param string $file File.
	 * @param int    $time Time.
	 */
	public static function touch( $file, $time ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch, WordPress.PHP.NoSilencedErrors.Discouraged -- Keeping the original date is optional.
		@touch( $file, $time );
	}
}
