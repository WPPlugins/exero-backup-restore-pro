<?php
/**
 * The plugin's own folder: "exero-backups" inside the uploads directory.
 *
 * It only holds backups waiting to be restored (uploaded from the browser or
 * by FTP) and the temporary work of a restore. Downloads never go through it.
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Storage helpers.
 */
class Exero_BKR_Storage {

	const FOLDER = 'exero-backups';
	const GUARD  = 'exero-bkr-guard.php';
	const STATE  = '.restore-state.json'; // Name used up to version 1.3.0.

	/**
	 * Folder path (no trailing slash).
	 *
	 * @return string
	 */
	public static function dir() {
		$uploads = wp_get_upload_dir();
		return untrailingslashit( wp_normalize_path( $uploads['basedir'] ) ) . '/' . self::FOLDER;
	}

	/**
	 * Folder path as people see it by FTP (from the content folder on).
	 *
	 * @return string
	 */
	public static function display_path() {
		$dir     = self::dir();
		$content = Exero_BKR_Paths::content();
		if ( 0 === strpos( $dir, $content . '/' ) ) {
			return basename( $content ) . substr( $dir, strlen( $content ) ) . '/';
		}
		return $dir . '/';
	}

	/**
	 * Creates the folder and blocks direct web access to it.
	 *
	 * @return bool
	 */
	public static function ensure() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'index.html' => '',
			'.htaccess'  => "# Exero Backup & Restore PRO: no direct access.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $files as $name => $contents ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				Exero_BKR_IO::put( $dir . '/' . $name, $contents );
			}
		}
		return wp_is_writable( $dir );
	}

	/**
	 * File that keeps the state of a restore. Like the backups, its name ends
	 * in a long random part, so that it cannot be guessed on servers that do
	 * not read .htaccess (Nginx): it names the backup being restored and the
	 * temporary folders.
	 *
	 * @return string Path (the file may not exist yet).
	 */
	public static function state_file() {
		static $file = null;
		$dir = self::dir();
		if ( null !== $file && 0 === strpos( $file, $dir . '/' ) && ( is_file( $file ) || ! self::find_state( $dir ) ) ) {
			return $file;
		}
		$found = self::find_state( $dir );
		if ( $found ) {
			$file = $found;
			return $file;
		}
		$file = $dir . '/.restore-state-' . self::random( 32 ) . '.json';
		// A restore started with version 1.3.0 or older: its state gets a hidden name too.
		$legacy = $dir . '/' . self::STATE;
		if ( is_file( $legacy ) && ! Exero_BKR_IO::move( $legacy, $file ) ) {
			$file = $legacy;
		}
		return $file;
	}

	/**
	 * Existing state file, if any (the newest one).
	 *
	 * @param string $dir Folder.
	 * @return string Path, or empty.
	 */
	private static function find_state( $dir ) {
		$found = '';
		$time  = -1;
		foreach ( (array) glob( $dir . '/.restore-state-*.json' ) as $path ) {
			if ( is_string( $path ) && preg_match( '/^\.restore-state-[0-9a-f]{32}\.json$/', basename( $path ) ) && is_file( $path ) && (int) filemtime( $path ) > $time ) {
				$found = wp_normalize_path( $path );
				$time  = (int) filemtime( $path );
			}
		}
		return $found;
	}

	/**
	 * Random lowercase hex string.
	 *
	 * @param int $length Length.
	 * @return string
	 */
	public static function random( $length = 16 ) {
		return substr( bin2hex( random_bytes( (int) ceil( $length / 2 ) ) ), 0, $length );
	}

	/**
	 * Name for a backup stored in the folder: a clean version of the original
	 * name plus a random ending, so that its address cannot be guessed.
	 *
	 * @param string $original Original file name.
	 * @return string
	 */
	public static function stored_name( $original ) {
		$base = preg_replace( '/\.' . Exero_BKR_Format::EXTENSION . '$/i', '', (string) $original );
		// No dots besides the extension, so the name can never be read as another file type.
		$base = trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $base ), '-' );
		return substr( '' !== $base ? $base : 'backup', 0, 140 ) . '-' . self::random() . '.' . Exero_BKR_Format::EXTENSION;
	}

	/**
	 * Whether a name is a valid backup file name inside the folder.
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public static function valid_name( $name ) {
		return is_string( $name ) && (bool) preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,180}\.' . Exero_BKR_Format::EXTENSION . '$/', $name ) && false === strpos( $name, '..' );
	}

	/**
	 * Full path of a backup in the folder, or false.
	 *
	 * @param string $name Name.
	 * @return string|false
	 */
	public static function path( $name ) {
		if ( ! self::valid_name( $name ) ) {
			return false;
		}
		$file = self::dir() . '/' . $name;
		return is_file( $file ) ? $file : false;
	}

	/**
	 * Backups waiting in the folder. Files copied by FTP get their random
	 * ending the first time they are seen.
	 *
	 * @return array[] name, size, time.
	 */
	public static function backups() {
		$dir  = self::dir();
		$list = array();
		if ( ! is_dir( $dir ) ) {
			return $list;
		}
		foreach ( (array) glob( $dir . '/*.' . Exero_BKR_Format::EXTENSION ) as $file ) {
			if ( ! is_file( $file ) ) {
				continue;
			}
			$name = basename( $file );
			if ( ! preg_match( '/-[0-9a-f]{16}\.' . Exero_BKR_Format::EXTENSION . '$/', $name ) || ! self::valid_name( $name ) ) {
				$new = self::stored_name( $name );
				if ( ! Exero_BKR_IO::move( $file, $dir . '/' . $new ) ) {
					continue;
				}
				$file = $dir . '/' . $new;
				$name = $new;
			}
			$list[] = array(
				'name' => $name,
				'size' => (int) filesize( $file ),
				'time' => (int) filemtime( $file ),
			);
		}
		usort(
			$list,
			static function ( $a, $b ) {
				return $b['time'] <=> $a['time'];
			}
		);
		return $list;
	}

	/**
	 * Deletes a folder inside ours, with everything in it.
	 *
	 * @param string $path     Folder.
	 * @param float  $deadline Moment (microtime) to stop at, or 0 for no limit.
	 * @return bool False when the time ran out before finishing.
	 */
	public static function delete_tree( $path, $deadline = 0.0 ) {
		$path = wp_normalize_path( $path );
		if ( 0 !== strpos( $path, self::dir() . '/' ) || ! is_dir( $path ) || is_link( $path ) ) {
			return true;
		}
		try {
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);
			$count = 0;
			foreach ( $items as $item ) {
				if ( $item->isDir() && ! $item->isLink() ) {
					Exero_BKR_IO::remove_dir( $item->getPathname() );
				} else {
					wp_delete_file( $item->getPathname() );
				}
				if ( $deadline > 0 && 0 === ++$count % 200 && microtime( true ) >= $deadline ) {
					return false;
				}
			}
		} catch ( Exception $e ) {
			// Another request is deleting the same folder: whatever is left goes next time.
			return ! is_dir( $path );
		}
		Exero_BKR_IO::remove_dir( $path );
		return true;
	}

	/**
	 * Removes leftovers of uploads that never finished (older than a day).
	 */
	public static function clean_stale_uploads() {
		foreach ( (array) glob( self::dir() . '/*.part' ) as $file ) {
			if ( is_file( $file ) && filemtime( $file ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Free space where the folder is, or false when the server does not tell.
	 *
	 * @return float|false
	 */
	public static function free_space() {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return false;
		}
		$dir = is_dir( self::dir() ) ? self::dir() : dirname( self::dir() );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Some hosts disable this function or restrict the path.
		return @disk_free_space( $dir );
	}

	/**
	 * Where the restore guard goes while files are being put in place.
	 *
	 * @return string
	 */
	public static function guard_path() {
		$roots = Exero_BKR_Paths::roots();
		return $roots['mu-plugins'] . '/' . self::GUARD;
	}
}
