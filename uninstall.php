<?php
/**
 * When the plugin is deleted: removes its settings and its temporary files.
 * Backup files (.exero) left in the plugin's folder inside uploads are kept:
 * they belong to the site owner, who can delete them from the plugin before
 * removing it, or by FTP.
 *
 * @package ExeroBKR
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'exero_bkr_last' );
delete_option( 'exero_bkr_restored' );

require_once __DIR__ . '/includes/class-exero-bkr-io.php';
require_once __DIR__ . '/includes/class-exero-bkr-paths.php';
require_once __DIR__ . '/includes/class-exero-bkr-format.php';
require_once __DIR__ . '/includes/class-exero-bkr-storage.php';

// The guard of a restore that never finished.
if ( is_file( Exero_BKR_Storage::guard_path() ) ) {
	wp_delete_file( Exero_BKR_Storage::guard_path() );
}

$exero_bkr_dir = Exero_BKR_Storage::dir();

if ( is_dir( $exero_bkr_dir ) ) {
	$exero_bkr_own  = array( 'index.php', 'index.html', '.htaccess', 'web.config' );
	$exero_bkr_left = 0;
	foreach ( (array) scandir( $exero_bkr_dir ) as $exero_bkr_name ) {
		if ( '.' === $exero_bkr_name || '..' === $exero_bkr_name || in_array( $exero_bkr_name, $exero_bkr_own, true ) ) {
			continue;
		}
		$exero_bkr_item = $exero_bkr_dir . '/' . $exero_bkr_name;
		// Temporary work of a restore, unfinished uploads and notes: everything whose name starts with a dot or ends in .part.
		if ( '.' === $exero_bkr_name[0] || '.part' === substr( $exero_bkr_name, -5 ) ) {
			if ( is_dir( $exero_bkr_item ) ) {
				Exero_BKR_Storage::delete_tree( $exero_bkr_item );
			} else {
				wp_delete_file( $exero_bkr_item );
			}
			continue;
		}
		++$exero_bkr_left;
	}
	if ( 0 === $exero_bkr_left ) {
		foreach ( $exero_bkr_own as $exero_bkr_name ) {
			wp_delete_file( $exero_bkr_dir . '/' . $exero_bkr_name );
		}
		Exero_BKR_IO::remove_dir( $exero_bkr_dir );
	}
}
