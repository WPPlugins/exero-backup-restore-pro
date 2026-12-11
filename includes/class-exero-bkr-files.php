<?php
/**
 * List of the files that go into the backup: plugins, must-use plugins,
 * themes, uploads and the rest of the content folder, minus caches, backups
 * and logs. Paths are written in the fixed layout described in
 * Exero_BKR_Paths.
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * File list.
 */
class Exero_BKR_Files {

	/**
	 * Paths (in the backup layout) that are never copied.
	 *
	 * @return string[]
	 */
	public static function excluded() {
		$paths = array(
			// Caches: they rebuild themselves and may hold stale or private pages.
			'cache',
			'et-cache',
			'litespeed',
			// Leftovers of WordPress updates.
			'upgrade',
			'upgrade-temp-backup',
			// Backups made by other plugins (they would make the file huge).
			'ai1wm-backups',
			'updraft',
			'backups-dup-lite',
			'backups-dup-pro',
			'wpvividbackups',
			'backup-db',
			'uploads/backup-guard',
			// Logs.
			'wflogs',
			'debug.log',
			// Drop-ins tied to this server: on another server they can stop the site from loading.
			'advanced-cache.php',
			'object-cache.php',
			'db.php',
			// Our own folder (backups waiting to be restored) and the restore guard.
			'uploads/' . Exero_BKR_Storage::FOLDER,
			'mu-plugins/' . Exero_BKR_Storage::GUARD,
		);

		/**
		 * Filters the paths left out of the backup. Paths use the backup
		 * layout: "plugins/…", "mu-plugins/…", "themes/…", "uploads/…", or a
		 * path relative to the content folder for anything else.
		 *
		 * @param string[] $paths Paths.
		 */
		return (array) apply_filters( 'exero_bkr_excluded_paths', $paths );
	}

	/**
	 * Whether a path is excluded.
	 *
	 * @param string   $path     Path in the backup layout.
	 * @param string[] $excluded Excluded paths.
	 * @return bool
	 */
	public static function is_excluded( $path, $excluded ) {
		$lower = strtolower( $path );
		foreach ( $excluded as $item ) {
			$item = strtolower( trim( (string) $item, '/' ) );
			if ( '' !== $item && ( $lower === $item || 0 === strpos( $lower, $item . '/' ) ) ) {
				return true;
			}
		}
		$name = basename( $lower );
		return '.git' === $name || '.svn' === $name;
	}

	/**
	 * Writes the list to a stream, one "size TAB mtime TAB path TAB real path"
	 * line per file.
	 *
	 * @param resource $list Stream.
	 * @return array{count:int,bytes:int,headers:int,roots:string[]} Number of files, bytes of content, bytes of entry headers and the parts of the site that were read.
	 */
	public static function build( $list ) {
		$totals          = array(
			'count'   => 0,
			'bytes'   => 0,
			'headers' => 0,
		);
		$totals['roots'] = self::scan(
			self::excluded(),
			static function ( $path, $absolute, $size, $mtime ) use ( $list, &$totals ) {
				Exero_BKR_IO::write( $list, $size . "\t" . $mtime . "\t" . $path . "\t" . $absolute . "\n" );
				++$totals['count'];
				$totals['bytes']   += $size;
				$totals['headers'] += Exero_BKR_Format::entry_length( strlen( $path ), 0 );
			}
		);
		return $totals;
	}

	/**
	 * Name of the part of the site a path belongs to: "plugins", "mu-plugins",
	 * "themes", "uploads", or "content" for the rest of the content folder.
	 *
	 * @param string $path Path in the backup layout.
	 * @return string
	 */
	public static function part( $path ) {
		$first = strtok( (string) $path, '/' );
		return in_array( $first, array( 'plugins', 'mu-plugins', 'themes', 'uploads' ), true ) && false !== strpos( $path, '/' ) ? $first : 'content';
	}

	/**
	 * Goes through every file of the site that belongs in a backup.
	 *
	 * @param string[] $excluded Paths to leave out (backup layout).
	 * @param callable $callback Called with: path in the backup layout, real path, size, modification time.
	 * @return string[] Parts of the site that could be read ("plugins", "mu-plugins", "themes", "uploads", "content"). A folder that does not exist counts as read: it simply has no files.
	 */
	public static function scan( $excluded, $callback ) {
		$roots = Exero_BKR_Paths::roots();
		$seen  = array();
		$read  = array();

		foreach ( $roots as $name => $dir ) {
			// Two names pointing at the same folder are only walked once.
			if ( isset( $seen[ $dir ] ) ) {
				continue;
			}
			$seen[ $dir ] = true;
			if ( self::walk( $dir, $name . '/', $excluded, array(), $callback ) ) {
				$read[] = $name;
			}
		}

		// The rest of the content folder, without the folders already walked.
		$skip = array_merge( array_keys( $seen ), array_keys( $roots ) );
		if ( self::walk( Exero_BKR_Paths::content(), '', $excluded, $skip, $callback ) ) {
			$read[] = 'content';
		}
		return $read;
	}

	/**
	 * Walks one folder.
	 *
	 * @param string   $root     Folder.
	 * @param string   $prefix   Prefix of its files in the backup layout.
	 * @param string[] $excluded Excluded paths.
	 * @param string[] $skip     Real folders, or first-level names, to leave out.
	 * @param callable $callback See scan().
	 * @return bool Whether the folder could be read (true as well when it does not exist).
	 */
	private static function walk( $root, $prefix, $excluded, $skip, $callback ) {
		if ( '' === $root || ! is_dir( $root ) ) {
			return true;
		}
		$length = strlen( $root ) + 1;
		try {
			$directory = new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO );
		} catch ( Exception $e ) {
			return false;
		}
		$filter    = new RecursiveCallbackFilterIterator(
			$directory,
			static function ( $current ) use ( $excluded, $skip, $prefix, $length ) {
				$absolute = wp_normalize_path( $current->getPathname() );
				$relative = substr( $absolute, $length );
				// Names with line breaks or tabs cannot be listed safely.
				if ( preg_match( '/[\r\n\t]/', $relative ) ) {
					return false;
				}
				if ( $skip && ( in_array( $absolute, $skip, true ) || in_array( $relative, $skip, true ) ) ) {
					return false;
				}
				return ! self::is_excluded( $prefix . $relative, $excluded );
			}
		);
		$iterator = new RecursiveIteratorIterator( $filter, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD );

		foreach ( $iterator as $file ) {
			try {
				if ( ! $file->isFile() || ! $file->isReadable() ) {
					continue;
				}
				$absolute = wp_normalize_path( $file->getPathname() );
				$size     = $file->getSize();
				$mtime    = $file->getMTime();
			} catch ( RuntimeException $e ) {
				continue;
			}
			$path = $prefix . substr( $absolute, $length );
			if ( strlen( $path ) > 4096 ) {
				continue;
			}
			call_user_func( $callback, $path, $absolute, $size, $mtime );
		}
		return true;
	}
}
