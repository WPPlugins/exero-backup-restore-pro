<?php
/**
 * One-click download of the whole site as a .exero file.
 *
 * Everything happens in a single request and goes straight to the browser:
 * no backup is saved on the server. The database is prepared first in a
 * php://temp stream (memory up to 8 MB, then a temporary system file that
 * PHP deletes on its own), so that the exact download size can be sent and
 * the browser shows a real progress bar.
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exporter.
 */
class Exero_BKR_Export {

	const ACTION = 'exero_bkr_download';

	/**
	 * Handles the download (admin-post.php).
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'exero-backup-restore-pro' ), 403 );
		}
		check_admin_referer( self::ACTION );

		if ( is_multisite() ) {
			wp_die( esc_html__( 'Multisite networks are not supported yet.', 'exero-backup-restore-pro' ) );
		}
		if ( ! Exero_BKR_Format::supported() ) {
			wp_die( esc_html__( 'This server needs 64-bit PHP with the zlib extension to make backups.', 'exero-backup-restore-pro' ) );
		}

		$token = isset( $_POST['exero_token'] ) ? preg_replace( '/[^a-z0-9]/', '', strtolower( sanitize_text_field( wp_unslash( $_POST['exero_token'] ) ) ) ) : '';
		$token = substr( (string) $token, 0, 32 );

		self::prepare_environment();

		// 1. Database (memory up to 8 MB; beyond that PHP uses a temporary file it deletes on its own).
		$database = Exero_BKR_IO::open( 'php://temp/maxmemory:8388608', 'w+b' );
		$list     = Exero_BKR_IO::open( 'php://temp/maxmemory:2097152', 'w+b' );
		if ( ! $database || ! $list ) {
			wp_die( esc_html__( 'The server did not allow PHP to create a temporary stream. Ask your hosting provider to check the PHP temporary folder.', 'exero-backup-restore-pro' ) );
		}

		try {
			$dump = new Exero_BKR_Database( $database );
			$dump->export();
		} catch ( Throwable $e ) {
			wp_die( esc_html__( 'The database could not be read. Nothing was downloaded. Please try again in a few minutes.', 'exero-backup-restore-pro' ) );
		}
		$database_size = ftell( $database );
		rewind( $database );

		// 2. File list (sizes are measured now so the total size is exact).
		$files = Exero_BKR_Files::build( $list );
		rewind( $list );

		// 3. Manifest.
		$manifest = wp_json_encode( self::manifest( $dump->stats(), $files ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		$total = Exero_BKR_Format::FILE_HEADER
			+ Exero_BKR_Format::entry_length( strlen( 'manifest.json' ), strlen( $manifest ) )
			+ Exero_BKR_Format::entry_length( strlen( 'database' ), $database_size )
			+ $files['headers']
			+ $files['bytes']
			+ Exero_BKR_Format::entry_length( 0, 0 );

		self::send_headers( self::file_name(), $total, $token );

		$writer = new Exero_BKR_Writer();
		$writer->begin();
		$writer->add_string( Exero_BKR_Format::T_MANIFEST, 'manifest.json', $manifest );
		$writer->add_stream( Exero_BKR_Format::T_DATABASE, 'database', $database, $database_size, time(), Exero_BKR_Format::FLAG_GZ_BLOCKS );
		Exero_BKR_IO::close( $database );

		while ( ! feof( $list ) ) {
			$parts = explode( "\t", rtrim( (string) fgets( $list ), "\n" ), 4 );
			if ( 4 === count( $parts ) ) {
				$writer->add_file( $parts[2], $parts[3], (int) $parts[0], (int) $parts[1] );
			}
		}
		Exero_BKR_IO::close( $list );

		$writer->finish();
		flush();

		update_option(
			'exero_bkr_last',
			array(
				'time'  => time(),
				'size'  => $writer->sent(),
				'files' => $files['count'],
			),
			false
		);
		exit;
	}

	/**
	 * No time limit and enough memory.
	 */
	public static function prepare_time() {
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- A full backup can take several minutes; some hosts disable this function.
			@set_time_limit( 0 );
		}
		wp_raise_memory_limit( 'admin' );

		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}
	}

	/**
	 * No time limit, no compression, no output buffers.
	 */
	public static function prepare_environment() {
		self::prepare_time();

		// The file is sent as is: compressing it on the fly would hide the real size.
		// phpcs:ignore WordPress.PHP.IniSet.Risky, WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Only for this download.
		@ini_set( 'zlib.output_compression', '0' );
		if ( function_exists( 'apache_setenv' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not available on every server setup.
			@apache_setenv( 'no-gzip', '1' );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
	}

	/**
	 * Download headers. The cookie tells the panel that the download has started.
	 *
	 * @param string $name  File name.
	 * @param int    $total Exact size in bytes.
	 * @param string $token Token sent by the panel.
	 */
	private static function send_headers( $name, $total, $token ) {
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . $total );
		header( 'Content-Transfer-Encoding: binary' );
		header( 'X-Content-Type-Options: nosniff' );

		if ( '' !== $token ) {
			setcookie(
				'exero_bkr_' . $token,
				'1',
				array(
					'expires'  => time() + 600,
					'path'     => self::cookie_path(),
					'secure'   => is_ssl(),
					'httponly' => false,
					'samesite' => 'Lax',
				)
			);
		}
	}

	/**
	 * Path of the short-lived cookie that tells the panel the download began.
	 *
	 * @return string
	 */
	public static function cookie_path() {
		$path = wp_parse_url( admin_url(), PHP_URL_PATH );
		return $path ? $path : '/';
	}

	/**
	 * File name: domain-date-time.exero (in the site's time zone).
	 *
	 * @return string
	 */
	public static function file_name() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$path = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		// Only letters, digits, dots and hyphens: "example.com-20260131-101500.exero".
		$base = trim( (string) preg_replace( '/[^A-Za-z0-9.-]+/', '-', $host . ( $path ? '-' . $path : '' ) ), '.-' );
		if ( '' === $base ) {
			$base = 'site';
		}
		return $base . '-' . wp_date( 'Ymd-His' ) . '.' . Exero_BKR_Format::EXTENSION;
	}

	/**
	 * Manifest: what the backup holds and where it came from.
	 *
	 * @param array $database Database statistics.
	 * @param array $files    File statistics.
	 * @return array
	 */
	public static function manifest( $database, $files ) {
		global $wpdb, $wp_version;

		$site = Exero_BKR_Paths::describe();
		return array(
			'format'    => Exero_BKR_Format::VERSION,
			'generator' => 'Exero Backup & Restore PRO ' . EXERO_BKR_VERSION,
			'created'   => time(),
			'name'      => get_bloginfo( 'name' ),
			'site'      => $site,
			'wordpress' => $wp_version,
			'php'       => PHP_VERSION,
			'database'  => array(
				'prefix'  => $wpdb->base_prefix,
				'charset' => $wpdb->charset,
				'server'  => $wpdb->db_server_info(),
				'tables'  => (int) $database['tables'],
				'rows'    => (int) $database['rows'],
				'bytes'   => (int) $database['bytes'],
			),
			'files'     => array(
				'count'    => (int) $files['count'],
				'bytes'    => (int) $files['bytes'],
				// What a restore needs to know to leave the site exactly as the backup: which parts of the site were read and which paths were left out on purpose.
				'parts'    => isset( $files['roots'] ) ? array_values( (array) $files['roots'] ) : array(),
				'excluded' => array_values( array_map( 'strval', Exero_BKR_Files::excluded() ) ),
			),
			'theme'     => array(
				'template'   => get_template(),
				'stylesheet' => get_stylesheet(),
			),
			'plugins'   => array_values( (array) get_option( 'active_plugins', array() ) ),
		);
	}
}
