<?php
/**
 * Plugin Name:       Exero Backup & Restore PRO
 * Description:       Back up your whole site (database, media, themes and plugins) in one click, and restore it on the same site or a new one. Nothing else needed. 100% free, with no ads.
 * Version:           1.3.1
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            Exero Estudios
 * Author URI:        https://exero.ar
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       exero-backup-restore-pro
 * Domain Path:       /languages
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EXERO_BKR_VERSION', '1.3.1' );
define( 'EXERO_BKR_FILE', __FILE__ );
define( 'EXERO_BKR_DIR', plugin_dir_path( __FILE__ ) );
define( 'EXERO_BKR_URL', plugin_dir_url( __FILE__ ) );

require_once EXERO_BKR_DIR . 'includes/class-exero-bkr-io.php';
require_once EXERO_BKR_DIR . 'includes/class-exero-bkr-paths.php';
require_once EXERO_BKR_DIR . 'includes/class-exero-bkr-format.php';
require_once EXERO_BKR_DIR . 'includes/class-exero-bkr-storage.php';
require_once EXERO_BKR_DIR . 'includes/class-exero-bkr-writer.php';
require_once EXERO_BKR_DIR . 'includes/class-exero-bkr-database.php';
require_once EXERO_BKR_DIR . 'includes/class-exero-bkr-files.php';
require_once EXERO_BKR_DIR . 'includes/class-exero-bkr-export.php';
require_once EXERO_BKR_DIR . 'includes/class-exero-bkr-replace.php';
require_once EXERO_BKR_DIR . 'includes/class-exero-bkr-upload.php';
require_once EXERO_BKR_DIR . 'includes/class-exero-bkr-restore.php';
require_once EXERO_BKR_DIR . 'includes/class-exero-bkr-admin.php';

add_action( 'plugins_loaded', array( 'Exero_BKR_Admin', 'init' ) );
