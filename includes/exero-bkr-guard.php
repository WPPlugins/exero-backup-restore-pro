<?php
/**
 * Exero Backup & Restore PRO – restore guard.
 *
 * This file does nothing where it is. While a restore is putting the files of
 * the backup in place (a few seconds), the plugin copies it to the must-use
 * plugins folder and deletes it when the restore ends or is cancelled.
 * During that moment the plugins and themes on disk are a mix of old and new
 * files, so:
 *
 * - the restore's own requests, and the plugin's own screen, load no other
 *   plugin and no theme, so that a half-replaced plugin cannot break them;
 * - visitors get a short "maintenance" answer (HTTP 503) instead of an error.
 *
 * It only acts while the restore state file exists. If it is ever left
 * behind, it is harmless and can be deleted.
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

( static function () {
	$uploads = wp_get_upload_dir();
	$dir     = $uploads['basedir'] . '/exero-backups';
	$file    = '';
	foreach ( (array) glob( $dir . '/.restore-state-*.json' ) as $path ) {
		if ( is_string( $path ) && preg_match( '/^\.restore-state-[0-9a-f]{32}\.json$/', basename( $path ) ) ) {
			$file = $path;
			break;
		}
	}
	if ( '' === $file ) {
		$file = $dir . '/.restore-state.json'; // Version 1.3.0 or older.
	}
	if ( ! is_readable( $file ) ) {
		return;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file, not a remote request.
	$state = json_decode( (string) file_get_contents( $file ), true );
	if ( ! is_array( $state ) || empty( $state['guard']['plugin'] ) ) {
		return;
	}

	// Read-only routing: which request is this? Nothing is changed here, and the plugin checks the nonce of its own requests.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

	$own_request = ( wp_doing_ajax() && 0 === strpos( $action, 'exero_bkr_' ) ) || ( is_admin() && 'exero-backup-restore' === $page );
	if ( $own_request ) {
		$plugin = (string) $state['guard']['plugin'];
		add_filter(
			'option_active_plugins',
			static function () use ( $plugin ) {
				return array( $plugin );
			},
			0
		);
		add_filter( 'pre_option_template', '__return_empty_string', 0 );
		add_filter( 'pre_option_stylesheet', '__return_empty_string', 0 );
		return;
	}

	$script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) ) : '';
	if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || 'wp-login.php' === $script ) {
		return;
	}

	$message = ! empty( $state['guard']['message'] ) ? (string) $state['guard']['message'] : 'Site under maintenance. Please come back in a few minutes.';
	header( 'Retry-After: 120' );
	wp_die( esc_html( $message ), '', array( 'response' => 503 ) );
} )();
