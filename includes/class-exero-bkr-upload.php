<?php
/**
 * Upload of a backup from the browser, in small pieces, so that no upload
 * limit (PHP, the web server or a proxy such as Cloudflare) gets in the way.
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Chunked upload.
 */
class Exero_BKR_Upload {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_exero_bkr_upload_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_exero_bkr_upload_chunk', array( __CLASS__, 'ajax_chunk' ) );
		add_action( 'wp_ajax_exero_bkr_upload_abort', array( __CLASS__, 'ajax_abort' ) );
	}

	/**
	 * Size of each piece: below the PHP limits, at most 8 MB.
	 *
	 * @return int
	 */
	public static function chunk_size() {
		$max = (int) wp_max_upload_size();
		if ( $max <= 0 ) {
			$max = 2 * MB_IN_BYTES;
		}
		return (int) max( 256 * KB_IN_BYTES, min( 8 * MB_IN_BYTES, floor( $max * 0.9 ) - 64 * KB_IN_BYTES ) );
	}

	/**
	 * Only administrators, and only where restoring is possible.
	 */
	private static function authorize() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'exero-backup-restore-pro' ) ), 403 );
		}
		$blocked = Exero_BKR_Restore::unavailable();
		if ( '' !== $blocked ) {
			wp_send_json_error( array( 'message' => $blocked ) );
		}
	}

	/**
	 * Path of the file that receives the pieces of an upload.
	 *
	 * @param string $name Name given by ajax_start().
	 * @return string|false
	 */
	private static function part_path( $name ) {
		if ( ! Exero_BKR_Storage::valid_name( $name ) ) {
			return false;
		}
		return Exero_BKR_Storage::dir() . '/' . $name . '.part';
	}

	/**
	 * Starts an upload: gives the file its final name (with a random ending).
	 */
	public static function ajax_start() {
		check_ajax_referer( Exero_BKR_Restore::NONCE, 'nonce' );
		self::authorize();
		$original = isset( $_POST['filename'] ) ? sanitize_text_field( wp_unslash( $_POST['filename'] ) ) : '';
		$size     = isset( $_POST['size'] ) ? absint( $_POST['size'] ) : 0;
		if ( ! preg_match( '/\.' . Exero_BKR_Format::EXTENSION . '$/i', $original ) ) {
			wp_send_json_error( array( 'message' => __( 'Choose a backup file with the .exero extension.', 'exero-backup-restore-pro' ) ) );
		}
		if ( $size < Exero_BKR_Format::FILE_HEADER ) {
			wp_send_json_error( array( 'message' => __( 'The chosen file is empty or too small to be a backup.', 'exero-backup-restore-pro' ) ) );
		}
		if ( ! Exero_BKR_Storage::ensure() ) {
			wp_send_json_error( array( 'message' => __( 'The uploads folder is not writable, so the backup cannot be uploaded. Check its permissions.', 'exero-backup-restore-pro' ) ) );
		}
		$free = Exero_BKR_Storage::free_space();
		if ( false !== $free && $free < $size * 2 + 20 * MB_IN_BYTES ) {
			wp_send_json_error(
				array(
					/* translators: %s: free space */
					'message' => sprintf( __( 'There is not enough free space on the server to upload and restore this backup (free: %s).', 'exero-backup-restore-pro' ), size_format( $free, 1 ) ),
				)
			);
		}
		Exero_BKR_Storage::clean_stale_uploads();

		$name = Exero_BKR_Storage::stored_name( $original );
		Exero_BKR_IO::put( Exero_BKR_Storage::dir() . '/' . $name . '.part', '' );
		wp_send_json_success(
			array(
				'name'  => $name,
				'chunk' => self::chunk_size(),
			)
		);
	}

	/**
	 * Receives one piece and appends it.
	 */
	public static function ajax_chunk() {
		check_ajax_referer( Exero_BKR_Restore::NONCE, 'nonce' );
		self::authorize();
		$part   = self::part_path( isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '' );
		$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$total  = isset( $_POST['size'] ) ? absint( $_POST['size'] ) : 0;
		if ( ! $part || ! is_file( $part ) ) {
			wp_send_json_error( array( 'message' => __( 'The upload was interrupted. Choose the file and try again.', 'exero-backup-restore-pro' ) ) );
		}
		clearstatcache( true, $part );
		$received = (int) filesize( $part );
		if ( ! isset( $_POST['offset'] ) || $offset !== $received ) {
			// Out of step (a piece was repeated or lost): tell the panel where to continue.
			wp_send_json_success( array( 'received' => $received ) );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Temporary path set by PHP itself; checked with is_uploaded_file() on the next line.
		$tmp = isset( $_FILES['chunk']['tmp_name'] ) ? (string) $_FILES['chunk']['tmp_name'] : '';
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			wp_send_json_error( array( 'message' => __( 'The server rejected a piece of the upload. Try again; if it keeps failing, upload the file by FTP.', 'exero-backup-restore-pro' ) ) );
		}
		$in     = Exero_BKR_IO::open( $tmp, 'rb' );
		$out    = Exero_BKR_IO::open( $part, 'ab' );
		$copied = ( $in && $out ) ? stream_copy_to_stream( $in, $out ) : false;
		Exero_BKR_IO::close( $in );
		Exero_BKR_IO::close( $out );
		wp_delete_file( $tmp );
		if ( false === $copied ) {
			wp_send_json_error( array( 'message' => __( 'The server ran out of disk space while receiving the backup.', 'exero-backup-restore-pro' ) ) );
		}
		$received += (int) $copied;

		if ( $total > 0 && $received >= $total ) {
			$final = substr( $part, 0, -5 );
			Exero_BKR_IO::move( $part, $final );
			$handle = Exero_BKR_Format::open( $final );
			if ( is_wp_error( $handle ) ) {
				wp_delete_file( $final );
				wp_send_json_error( array( 'message' => $handle->get_error_message() ) );
			}
			Exero_BKR_IO::close( $handle );
			wp_send_json_success(
				array(
					'received' => $received,
					'complete' => true,
				)
			);
		}
		wp_send_json_success( array( 'received' => $received ) );
	}

	/**
	 * Cancels an upload and deletes what was received.
	 */
	public static function ajax_abort() {
		check_ajax_referer( Exero_BKR_Restore::NONCE, 'nonce' );
		self::authorize();
		$part = self::part_path( isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '' );
		if ( $part && is_file( $part ) ) {
			wp_delete_file( $part );
		}
		wp_send_json_success();
	}
}
