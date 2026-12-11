<?php
/**
 * Where things are on this site.
 *
 * The backup stores files in a fixed layout (plugins/…, mu-plugins/…,
 * themes/…, uploads/… and everything else of the content folder), whatever
 * the real location of each folder is. This class translates between that
 * layout and the real folders, so sites with relocated plugins, uploads or
 * content folders are backed up and restored correctly.
 *
 * Uploads and themes come from WordPress functions. For the content, plugins
 * and must-use plugins folders WordPress offers no function that returns the
 * path, only the constants WP_CONTENT_DIR, WP_PLUGIN_DIR and WPMU_PLUGIN_DIR;
 * they are read here and nowhere else in the plugin.
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site folders.
 */
class Exero_BKR_Paths {

	/**
	 * Content folder (no trailing slash).
	 *
	 * @return string
	 */
	public static function content() {
		return untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
	}

	/**
	 * Folders with a name of their own in the backup: name => real folder.
	 *
	 * @return array
	 */
	public static function roots() {
		$uploads = wp_get_upload_dir();
		$roots   = array(
			'plugins'    => WP_PLUGIN_DIR,
			'mu-plugins' => WPMU_PLUGIN_DIR,
			'themes'     => get_theme_root(),
			'uploads'    => $uploads['basedir'],
		);
		foreach ( $roots as $name => $dir ) {
			$roots[ $name ] = untrailingslashit( wp_normalize_path( (string) $dir ) );
		}
		return $roots;
	}

	/**
	 * Real path on this site of a path of the backup.
	 *
	 * @param string $path Path in the backup layout, with forward slashes.
	 * @return string
	 */
	public static function absolute( $path ) {
		$parts = explode( '/', $path, 2 );
		$roots = self::roots();
		if ( isset( $parts[1], $roots[ $parts[0] ] ) ) {
			return $roots[ $parts[0] ] . '/' . $parts[1];
		}
		return self::content() . '/' . $path;
	}

	/**
	 * Folder of the site itself, when WordPress can tell.
	 *
	 * @return string
	 */
	public static function site_root() {
		if ( ! function_exists( 'get_home_path' ) ) {
			return '';
		}
		$root = untrailingslashit( wp_normalize_path( (string) get_home_path() ) );
		return strlen( $root ) > 1 ? $root : '';
	}

	/**
	 * Addresses and folders of this site, for the manifest of a backup and
	 * for adapting a restored database.
	 *
	 * @return array
	 */
	public static function describe() {
		$roots   = self::roots();
		$uploads = wp_get_upload_dir();
		return array(
			'home'        => untrailingslashit( home_url() ),
			'siteurl'     => untrailingslashit( site_url() ),
			'uploads_url' => untrailingslashit( $uploads['baseurl'] ),
			'root'        => self::site_root(),
			'content'     => self::content(),
			'plugins'     => $roots['plugins'],
			'themes'      => $roots['themes'],
			'uploads'     => $roots['uploads'],
		);
	}
}
