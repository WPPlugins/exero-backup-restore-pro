<?php
/**
 * Panel: back up, restore and a short guide. No dashboard notices.
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Administration.
 */
class Exero_BKR_Admin {

	const PAGE = 'exero-backup-restore';

	/**
	 * Menu icon: the official Exero X, painted by WordPress with the colors
	 * of the admin color scheme.
	 */
	const ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9Ii0yMCAtMjAgMTA2NSAxMDY1Ij48ZyBmaWxsPSJibGFjayI+PHBhdGggZD0iTSA3NjguNSA1ODEuMyBDIDc3OSA1OTEuOSA3ODkuNSA2MDIuNiA4MDAuMSA2MTMuMiBDIDg1MS43IDY2NC44IDkwMy40IDcxNi40IDk1NS4xIDc2OCBDIDk1Ny41IDc3MC40IDk1OC41IDc3Mi43IDk1OC41IDc3Ni4xIEMgOTU4LjQgODE3LjIgOTU4LjUgODU4LjMgOTU4LjUgODk5LjMgTCA5NTguNSA5MDMuNiBDIDk1NyA5MDQuMiA5NTYuNyA5MDIuNCA5NTUuNiA5MDIuNSBDIDk1NC41IDkwMS41IDk1My4zIDkwMC40IDk1Mi4yIDg5OS4zIEMgODI0LjQgNzcxLjYgNjk2LjYgNjQzLjkgNTY4LjcgNTE2LjMgQyA1NjUuNSA1MTMuMSA1NjUuNCA1MTEuNiA1NjguNyA1MDguNCBDIDYzMi44IDQ0NC41IDY5Ni44IDM4MC41IDc2MC44IDMxNi42IEMgNzYyLjEgMzE1LjMgNzYzIDMxMy41IDc2NS4xIDMxMy4yIEMgNzY2LjIgMzE0LjMgNzY1LjcgMzE1LjYgNzY1LjcgMzE2LjggQyA3NjUuNyAzNTguNSA3NjUuNyA0MDAuMSA3NjUuOCA0NDEuOCBDIDc2NS44IDQ0NC42IDc2NSA0NDYuNSA3NjMgNDQ4LjQgQyA3NDIuNyA0NjguNiA3MjIuNSA0ODguOSA3MDIuMSA1MDkgQyA2OTkuNSA1MTEuNyA2OTkuNiA1MTMgNzAyLjIgNTE1LjYgQyA3MjMuMyA1MzYuNSA3NDQuMyA1NTcuNiA3NjUuNCA1NzguNiBDIDc2Ni40IDU3OS41IDc2Ny41IDU4MC40IDc2OC41IDU4MS4zIi8+PHBhdGggZD0iTSA3OTAuMyA0OC41IEMgNzk0LjUgNDUuNSA3OTcuOCA0MS41IDgwMS40IDM3LjkgQyA4MTIuOCAyNi42IDgyNC4xIDE1LjMgODM1LjQgMy45IEMgODM2LjUgMi44IDgzNy4xIDEuMyA4MzcuOSAwIEwgODM5LjQgMSBDIDgzOS40IDIuNyA4MzkuNCA0LjMgODM5LjQgNiBDIDgzOS40IDQxLjYgODM5LjUgNzcuMyA4MzkuNiAxMTIuOSBDIDgzOS41IDExOC42IDgzOS4zIDEyNC4yIDgzOS41IDEyOS45IEMgODM5LjUgMTMyLjMgODM4LjcgMTMzLjkgODM3IDEzNS42IEMgNzI5LjggMjQyLjcgNjIyLjUgMzQ5LjkgNTE1LjMgNDU3LjEgQyA1MTMuNCA0NTkgNTEyLjQgNDYwIDUwOS44IDQ1Ny40IEMgNDQ0LjkgMzkyLjQgMzc5LjggMzI3LjQgMzE0LjggMjYyLjQgQyAzMTQuMyAyNjEuOSAzMTMuOCAyNjEuNCAzMTIuOCAyNjAuMiBMIDMxNy43IDI2MC4yIEMgMzU5LjIgMjYwLjIgNDAwLjggMjYwLjIgNDQyLjQgMjYwLjEgQyA0NDUuNSAyNjAuMSA0NDcuNiAyNjEgNDQ5LjggMjYzLjIgQyA0NjkuNCAyODMgNDg5LjIgMzAyLjYgNTA4LjggMzIyLjQgQyA1MTEuNiAzMjUuMyA1MTIuOSAzMjUuNSA1MTYgMzIyLjUgQyA2MDYuMSAyMzIuMyA2OTYuMyAxNDIuMiA3ODYuNSA1MiBDIDc4Ny43IDUwLjggNzg5IDQ5LjcgNzkwLjMgNDguNSIvPjxwYXRoIGQ9Ik0gMTg2LjUgMTAyMy41IEwgMTg2LjUgMTAxOS45IEMgMTg2LjUgOTc4LjIgMTg2LjUgOTM2LjUgMTg2LjQgODk0LjggQyAxODYuNCA4OTEuNyAxODcuNCA4ODkuNiAxODkuNSA4ODcuNCBDIDI5NS44IDc4MS4zIDQwMiA2NzUuMiA1MDguMiA1NjkgQyA1MTAuMSA1NjcuMSA1MTEuMyA1NjUuMyA1MTQuMyA1NjguMyBDIDU3OS4yIDYzMy40IDY0NC4zIDY5OC40IDcwOS4zIDc2My40IEMgNzA5LjcgNzYzLjggNzEwLjEgNzY0LjMgNzEwLjYgNzY0LjggQyA3MDkuNSA3NjYgNzA4LjIgNzY1LjQgNzA3IDc2NS40IEMgNjY1LjMgNzY1LjQgNjIzLjYgNzY1LjQgNTgxLjkgNzY1LjUgQyA1NzguNiA3NjUuNSA1NzYuNCA3NjQuNiA1NzQuMSA3NjIuMyBDIDU1NC42IDc0Mi42IDUzNC45IDcyMy4xIDUxNS40IDcwMy40IEMgNTEyLjUgNzAwLjQgNTExIDcwMC4yIDUwNy44IDcwMy4zIEMgNDAyLjMgODA5IDI5Ni42IDkxNC41IDE5MC45IDEwMjAuMSBDIDE4OS43IDEwMjEuMyAxODguNiAxMDIyLjcgMTg3LjUgMTAyNCBDIDE4Ny4yIDEwMjMuOCAxODYuOCAxMDIzLjcgMTg2LjUgMTAyMy41Ii8+PHBhdGggZD0iTSAyNTguMyA3MTAuOCBMIDI1OC4zIDY4Mi4zIEMgMjU4LjMgNjQ4LjYgMjU4LjMgNjE0LjkgMjU4LjIgNTgxLjIgQyAyNTguMiA1NzguNiAyNTguNiA1NzYuNCAyNjAuOCA1NzQuNiBDIDI3Mi45IDU2NC42IDI4My4zIDU1Mi43IDI5NC41IDU0MS44IEMgMzAzLjggNTMyLjggMzEyLjggNTIzLjUgMzIyIDUxNC41IEMgMzI0IDUxMi41IDMyNC43IDUxMS40IDMyMi4zIDUwOSBDIDMwMy4xIDQ5MC4xIDI4NC4zIDQ3MC44IDI2NS4xIDQ1MiBDIDE5OC44IDM4NyAxMzMuNyAzMjAuNyA2Ny43IDI1NS40IEMgNjYuMyAyNTQgNjUuNSAyNTIuNyA2NS41IDI1MC41IEMgNjUuNSAyMDcuMSA2NS41IDE2My43IDY1LjUgMTIwLjIgQyA2Ny40IDEyMCA2Ny45IDEyMS41IDY4LjggMTIyLjQgQyAxOTcuNiAyNTEuMSAzMjYuMyAzNzkuNyA0NTUuMSA1MDguMyBDIDQ1Ny4xIDUxMC4zIDQ1OC4yIDUxMS40IDQ1NS41IDUxNC4xIEMgMzkwLjMgNTc5LjEgMzI1LjIgNjQ0LjMgMjYwIDcwOS40IEMgMjU5LjcgNzA5LjcgMjU5LjMgNzA5LjkgMjU4LjMgNzEwLjgiLz48L2c+PC9zdmc+';

	/**
	 * Panel URL.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_' . Exero_BKR_Export::ACTION, array( 'Exero_BKR_Export', 'handle' ) );
		Exero_BKR_Restore::init();
		Exero_BKR_Upload::init();

		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( EXERO_BKR_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Own menu in the left-hand bar.
	 */
	public static function menu() {
		add_menu_page(
			__( 'Exero Backup & Restore PRO', 'exero-backup-restore-pro' ),
			__( 'Exero Backup', 'exero-backup-restore-pro' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' ),
			self::ICON,
			'80.5'
		);
	}

	/**
	 * Link in the plugin list.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Backup & restore', 'exero-backup-restore-pro' ) . '</a>' );
		return $links;
	}

	/**
	 * CSS and JS only on our screen.
	 *
	 * @param string $hook Screen.
	 */
	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'exero-bkr-admin', EXERO_BKR_URL . 'assets/admin.css', array(), EXERO_BKR_VERSION );
		wp_enqueue_script( 'exero-bkr-admin', EXERO_BKR_URL . 'assets/admin.js', array(), EXERO_BKR_VERSION, true );
		wp_localize_script(
			'exero-bkr-admin',
			'ExeroBKR',
			array(
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( Exero_BKR_Restore::NONCE ),
				'path'    => Exero_BKR_Export::cookie_path(),
				'pending' => Exero_BKR_Restore::pending(),
				'i18n'    => array(
					/* translators: %s: elapsed time, for example "0:42" */
					'preparing'   => __( 'Preparing the backup… %s', 'exero-backup-restore-pro' ),
					'hint'        => __( 'First the database and the file list are prepared; then the download starts on its own. Do not close or reload this tab until it starts.', 'exero-backup-restore-pro' ),
					'started'     => __( 'The download has started. Follow its progress in your browser downloads. You can keep working or close this tab: the download continues.', 'exero-backup-restore-pro' ),
					'slow'        => __( 'Still preparing. Large sites can take a few minutes; please wait.', 'exero-backup-restore-pro' ),
					'choose'      => __( 'Choose a backup file (.exero) first.', 'exero-backup-restore-pro' ),
					'wrongType'   => __( 'Choose a backup file with the .exero extension.', 'exero-backup-restore-pro' ),
					/* translators: 1: percentage, 2: uploaded size, 3: total size */
					'uploading'   => __( 'Uploading… %1$s%% (%2$s of %3$s)', 'exero-backup-restore-pro' ),
					'checking'    => __( 'Checking the backup file…', 'exero-backup-restore-pro' ),
					'failed'      => __( 'It stopped because of an error:', 'exero-backup-restore-pro' ),
					'network'     => __( 'The server did not answer. Check your connection and try again.', 'exero-backup-restore-pro' ),
					'confirmDel'  => __( 'Delete this backup from the server? Your own copies are not affected.', 'exero-backup-restore-pro' ),
					'confirmStop' => __( 'Cancel the restore? The site stays exactly as it was.', 'exero-backup-restore-pro' ),
					'starting'    => __( 'Starting the restore…', 'exero-backup-restore-pro' ),
					'site'        => __( 'Site', 'exero-backup-restore-pro' ),
					'address'     => __( 'Address', 'exero-backup-restore-pro' ),
					'date'        => __( 'Backup date', 'exero-backup-restore-pro' ),
					'content'     => __( 'Content', 'exero-backup-restore-pro' ),
					/* translators: 1: number of tables, 2: number of files */
					'contentFmt'  => __( '%1$s database tables and %2$s files', 'exero-backup-restore-pro' ),
					'size'        => __( 'Size', 'exero-backup-restore-pro' ),
					'wordpress'   => __( 'WordPress', 'exero-backup-restore-pro' ),
				),
			)
		);
	}

	/**
	 * Approximate database size (from the table statistics).
	 *
	 * @return int Bytes.
	 */
	private static function database_size() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only estimate for the panel.
		$size = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s',
				$wpdb->dbname,
				$wpdb->esc_like( $wpdb->base_prefix ) . '%'
			)
		);
		return (int) $size;
	}

	/**
	 * A small line at the top of the plugin's own screen (and only there)
	 * inviting people to rate it on WordPress.org. It is not shown on the
	 * dashboard or on other screens, stores nothing and makes no requests.
	 */
	private static function rate_line() {
		$stars = '<span class="exero-stars" aria-hidden="true">&#9733;&#9733;&#9733;&#9733;&#9733;</span>';
		?>
		<p class="exero-rate">
			<?php
			/* translators: %s: plugin name */
			echo esc_html( sprintf( __( 'Finding %s useful?', 'exero-backup-restore-pro' ), __( 'Exero Backup & Restore PRO', 'exero-backup-restore-pro' ) ) );
			?>
			<a href="https://wordpress.org/support/plugin/exero-backup-restore-pro/reviews/#new-post" target="_blank" rel="noopener noreferrer">
				<?php
				/* translators: %s: five stars */
				echo wp_kses( sprintf( esc_html__( 'Help us with a %s rating on WordPress.org', 'exero-backup-restore-pro' ), $stars ), array( 'span' => array( 'class' => true, 'aria-hidden' => true ) ) );
				?>
				<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'exero-backup-restore-pro' ); ?></span>
			</a>
		</p>
		<?php
	}

	/**
	 * Panel.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$last     = get_option( 'exero_bkr_last' );
		$restored = get_option( 'exero_bkr_restored' );
		if ( $restored ) {
			delete_option( 'exero_bkr_restored' );
			$restored = json_decode( (string) $restored, true );
		}
		$supported = Exero_BKR_Format::supported();
		$blocked   = Exero_BKR_Restore::unavailable();
		$can       = '' === $blocked;
		if ( $can ) {
			Exero_BKR_Storage::ensure();
			Exero_BKR_Storage::clean_stale_uploads();
			Exero_BKR_Restore::tidy( 3.0 );
		}
		$backups = $can ? Exero_BKR_Storage::backups() : array();
		$folder  = Exero_BKR_Storage::display_path();
		?>
		<div class="wrap exero-wrap">
			<?php self::rate_line(); ?>
			<h1 class="exero-title"><img src="<?php echo esc_url( EXERO_BKR_URL . 'assets/exero-icon.svg' ); ?>" width="30" height="30" alt=""> <?php esc_html_e( 'Exero Backup & Restore PRO', 'exero-backup-restore-pro' ); ?></h1>

			<?php if ( is_multisite() ) : ?>
				<div class="exero-alert"><?php esc_html_e( 'Multisite networks are not supported yet.', 'exero-backup-restore-pro' ); ?></div>
			<?php else : ?>

				<?php if ( ! $supported ) : ?>
					<div class="exero-alert"><?php esc_html_e( 'This server needs 64-bit PHP with the zlib extension to make backups. Ask your hosting provider.', 'exero-backup-restore-pro' ); ?></div>
				<?php endif; ?>

				<?php if ( is_array( $restored ) ) : ?>
					<div class="exero-ok">
						<strong><?php esc_html_e( 'Restore completed.', 'exero-backup-restore-pro' ); ?></strong>
						<?php
						if ( ! empty( $restored['source'] ) ) {
							/* translators: %s: address of the site the backup came from */
							echo ' ' . esc_html( sprintf( __( 'This site now has the content of the backup of %s.', 'exero-backup-restore-pro' ), $restored['source'] ) );
						}
						if ( ! empty( $restored['report'] ) ) {
							echo ' ' . esc_html( $restored['report'] );
						}
						?>
					</div>
				<?php endif; ?>

				<div class="exero-alert" id="exero-pending" hidden>
					<strong><?php esc_html_e( 'There is a restore that did not finish.', 'exero-backup-restore-pro' ); ?></strong>
					<?php esc_html_e( 'The site keeps working as before. You can continue it or cancel it.', 'exero-backup-restore-pro' ); ?>
					<span class="exero-actions">
						<button type="button" class="button button-primary" id="exero-pending-continue"><?php esc_html_e( 'Continue', 'exero-backup-restore-pro' ); ?></button>
						<button type="button" class="button" id="exero-pending-cancel"><?php esc_html_e( 'Cancel restore', 'exero-backup-restore-pro' ); ?></button>
					</span>
				</div>

				<div class="exero-card exero-hero">
					<h2><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Back up', 'exero-backup-restore-pro' ); ?></h2>
					<p class="exero-muted"><?php esc_html_e( 'Database, media, themes and plugins in a single .exero file, straight to your computer. Nothing is stored on the server.', 'exero-backup-restore-pro' ); ?></p>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="exero-backup-form">
						<input type="hidden" name="action" value="<?php echo esc_attr( Exero_BKR_Export::ACTION ); ?>">
						<input type="hidden" name="exero_token" id="exero-backup-token" value="">
						<?php wp_nonce_field( Exero_BKR_Export::ACTION ); ?>
						<button type="submit" class="button button-primary button-hero exero-button" id="exero-backup-button" <?php disabled( ! $supported ); ?>>
							<span class="dashicons dashicons-download" aria-hidden="true"></span>
							<?php esc_html_e( 'Download backup', 'exero-backup-restore-pro' ); ?>
						</button>
					</form>

					<div class="exero-status" id="exero-backup-status" aria-live="polite" hidden>
						<span class="spinner is-active"></span>
						<div>
							<strong id="exero-backup-text"></strong>
							<p class="exero-muted" id="exero-backup-hint"></p>
						</div>
					</div>

					<ul class="exero-facts">
						<li>
							<?php
							/* translators: %s: size, for example "24 MB" */
							echo esc_html( sprintf( __( 'Database: about %s', 'exero-backup-restore-pro' ), size_format( self::database_size(), 1 ) ) );
							?>
						</li>
						<?php if ( is_array( $last ) && ! empty( $last['time'] ) ) : ?>
							<li>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: date and time, 2: file size */
										__( 'Last backup: %1$s · %2$s', 'exero-backup-restore-pro' ),
										wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['time'] ),
										size_format( (int) $last['size'], 1 )
									)
								);
								?>
							</li>
						<?php endif; ?>
					</ul>
				</div>

				<div class="exero-card" id="exero-restore">
					<h2><span class="dashicons dashicons-backup" aria-hidden="true"></span> <?php esc_html_e( 'Restore', 'exero-backup-restore-pro' ); ?></h2>
					<p class="exero-muted"><?php esc_html_e( 'Replaces this whole site (content, users, settings, media, themes and plugins) with a backup made with this plugin, from this site or from another one.', 'exero-backup-restore-pro' ); ?></p>

					<?php if ( ! $can ) : ?>
						<div class="exero-alert"><?php echo esc_html( $blocked ); ?></div>
					<?php endif; ?>

					<div id="exero-choose">
						<h3><?php esc_html_e( 'From your computer', 'exero-backup-restore-pro' ); ?></h3>
						<div class="exero-upload">
							<input type="file" id="exero-file" accept=".exero" <?php disabled( ! $can ); ?>>
							<button type="button" class="button button-primary" id="exero-upload-button" <?php disabled( ! $can ); ?>><?php esc_html_e( 'Upload and check', 'exero-backup-restore-pro' ); ?></button>
						</div>
						<div class="exero-progress" id="exero-upload-progress" hidden><span></span></div>
						<p class="exero-muted" id="exero-upload-text" aria-live="polite"></p>

						<h3><?php esc_html_e( 'Backups on the server', 'exero-backup-restore-pro' ); ?></h3>
						<?php if ( $backups ) : ?>
							<table class="widefat striped exero-table">
								<thead>
									<tr>
										<th><?php esc_html_e( 'File', 'exero-backup-restore-pro' ); ?></th>
										<th><?php esc_html_e( 'Size', 'exero-backup-restore-pro' ); ?></th>
										<th><?php esc_html_e( 'Uploaded', 'exero-backup-restore-pro' ); ?></th>
										<th></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $backups as $backup ) : ?>
										<tr>
											<td class="exero-name"><?php echo esc_html( $backup['name'] ); ?></td>
											<td><?php echo esc_html( size_format( $backup['size'], 1 ) ); ?></td>
											<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $backup['time'] ) ); ?></td>
											<td class="exero-row-actions">
												<button type="button" class="button button-primary exero-inspect" data-name="<?php echo esc_attr( $backup['name'] ); ?>"><?php esc_html_e( 'Check and restore', 'exero-backup-restore-pro' ); ?></button>
												<button type="button" class="button-link exero-delete" data-name="<?php echo esc_attr( $backup['name'] ); ?>"><?php esc_html_e( 'Delete', 'exero-backup-restore-pro' ); ?></button>
											</td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						<?php else : ?>
							<p class="exero-muted">
								<?php
								/* translators: %s: folder path */
								echo esc_html( sprintf( __( 'There are no backups in the %s folder. You can upload one from your computer above, or copy it there by FTP (see the guide below).', 'exero-backup-restore-pro' ), $folder ) );
								?>
							</p>
						<?php endif; ?>
						<p><a href="<?php echo esc_url( self::page_url() ); ?>#exero-restore" class="button" id="exero-refresh"><?php esc_html_e( 'Refresh list', 'exero-backup-restore-pro' ); ?></a></p>
					</div>

					<div class="exero-review" id="exero-review" hidden>
						<h3><?php esc_html_e( 'Check before restoring', 'exero-backup-restore-pro' ); ?></h3>
						<table class="exero-summary" id="exero-summary"></table>
						<ul class="exero-warnings" id="exero-warnings"></ul>
						<div class="exero-danger">
							<p><strong><?php esc_html_e( 'Everything on this site will be replaced by the backup: content, users, passwords, settings, media, themes and plugins. This cannot be undone once it finishes.', 'exero-backup-restore-pro' ); ?></strong></p>
							<p><?php esc_html_e( 'The site ends up exactly as the backup: plugins, themes, media and other files that are on this site but not in the backup are deleted.', 'exero-backup-restore-pro' ); ?></p>
							<p><?php esc_html_e( 'When it ends you will have to log in again with the username and password of the restored site.', 'exero-backup-restore-pro' ); ?></p>
							<label for="exero-confirm">
								<?php
								/* translators: %s: word to type, for example RESTORE */
								printf( esc_html__( 'To continue, type %s:', 'exero-backup-restore-pro' ), '<code>' . esc_html( Exero_BKR_Restore::confirm_word() ) . '</code>' );
								?>
							</label>
							<input type="text" id="exero-confirm" autocomplete="off" spellcheck="false">
						</div>
						<p class="exero-actions">
							<button type="button" class="button button-primary button-large" id="exero-restore-button" disabled><?php esc_html_e( 'Restore now', 'exero-backup-restore-pro' ); ?></button>
							<button type="button" class="button button-large" id="exero-review-cancel"><?php esc_html_e( 'Cancel', 'exero-backup-restore-pro' ); ?></button>
						</p>
					</div>

					<div class="exero-running" id="exero-running" hidden>
						<h3><?php esc_html_e( 'Restoring…', 'exero-backup-restore-pro' ); ?></h3>
						<div class="exero-progress exero-progress-big"><span id="exero-run-bar"></span></div>
						<p><strong id="exero-run-text" aria-live="polite"></strong></p>
						<p class="exero-muted"><?php esc_html_e( 'Do not close this tab. If it gets interrupted, come back to this page: you can continue or cancel, and the site stays as it was until the last moment.', 'exero-backup-restore-pro' ); ?></p>
						<p><button type="button" class="button" id="exero-run-cancel"><?php esc_html_e( 'Cancel restore', 'exero-backup-restore-pro' ); ?></button></p>
					</div>

					<div class="exero-done" id="exero-done" hidden>
						<h3><?php esc_html_e( 'Restore completed', 'exero-backup-restore-pro' ); ?> &#10004;</h3>
						<p><?php esc_html_e( 'Log in again with the username and password of the restored site. The backup file was deleted from the server.', 'exero-backup-restore-pro' ); ?></p>
						<p class="exero-muted" id="exero-done-report"></p>
						<p><a class="button button-primary button-hero" id="exero-login" href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( 'Log in', 'exero-backup-restore-pro' ); ?></a></p>
					</div>

					<div class="exero-error" id="exero-error" hidden></div>
				</div>

				<div class="exero-card exero-guide">
					<h2><span class="dashicons dashicons-book-alt" aria-hidden="true"></span> <?php esc_html_e( 'Quick guide', 'exero-backup-restore-pro' ); ?></h2>

					<h3><?php esc_html_e( 'Make a backup', 'exero-backup-restore-pro' ); ?></h3>
					<ol>
						<li><?php esc_html_e( 'Press "Download backup".', 'exero-backup-restore-pro' ); ?></li>
						<li><?php esc_html_e( 'Wait a few seconds: the download starts on its own and appears in your browser downloads.', 'exero-backup-restore-pro' ); ?></li>
						<li><?php esc_html_e( 'Keep the .exero file in a safe place (an external drive, your cloud storage…). It holds the whole site, including users.', 'exero-backup-restore-pro' ); ?></li>
					</ol>

					<h3><?php esc_html_e( 'Restore from your computer', 'exero-backup-restore-pro' ); ?></h3>
					<ol>
						<li><?php esc_html_e( 'If the site is new, install WordPress first and then this plugin.', 'exero-backup-restore-pro' ); ?></li>
						<li><?php esc_html_e( 'In "Restore", choose the .exero file and press "Upload and check". It uploads in small pieces, so the size of the file does not matter.', 'exero-backup-restore-pro' ); ?></li>
						<li>
							<?php
							/* translators: %s: confirmation word */
							echo esc_html( sprintf( __( 'Check the details shown, type %s and press "Restore now".', 'exero-backup-restore-pro' ), Exero_BKR_Restore::confirm_word() ) );
							?>
						</li>
						<li><?php esc_html_e( 'Do not close the tab until it finishes. Then log in with the username and password of the restored site.', 'exero-backup-restore-pro' ); ?></li>
					</ol>

					<h3><?php esc_html_e( 'Restore by uploading the file by FTP (ideal for very large sites)', 'exero-backup-restore-pro' ); ?></h3>
					<ol>
						<li><?php esc_html_e( 'Connect to your hosting by FTP or SFTP (for example with FileZilla) or open the file manager of your hosting panel.', 'exero-backup-restore-pro' ); ?></li>
						<li>
							<?php
							/* translators: %s: folder path */
							printf( esc_html__( 'Copy the .exero file into the %s folder (it is created when this page opens).', 'exero-backup-restore-pro' ), '<code>' . esc_html( $folder ) . '</code>' );
							?>
						</li>
						<li><?php esc_html_e( 'Come back here and press "Refresh list": the file appears under "Backups on the server".', 'exero-backup-restore-pro' ); ?></li>
						<li><?php esc_html_e( 'Press "Check and restore" and follow the same steps.', 'exero-backup-restore-pro' ); ?></li>
					</ol>

					<h3><?php esc_html_e( 'Good to know', 'exero-backup-restore-pro' ); ?></h3>
					<ul class="exero-list">
						<li><?php esc_html_e( 'Moving to another domain is automatic: the old addresses are replaced with the ones of this site.', 'exero-backup-restore-pro' ); ?></li>
						<li><?php esc_html_e( 'Nothing changes until the very end: if the restore stops halfway or you cancel it, the site stays as it was.', 'exero-backup-restore-pro' ); ?></li>
						<li><?php esc_html_e( 'A restore leaves the site exactly as the backup: files that are not in the backup are removed. Caches, logs and backups made by other plugins are left alone.', 'exero-backup-restore-pro' ); ?></li>
						<li><?php esc_html_e( 'The backup file uploaded to the server is deleted automatically when the restore finishes. Unfinished uploads are deleted after one day.', 'exero-backup-restore-pro' ); ?></li>
						<li><?php esc_html_e( 'Not included in the backup: caches, backups made by other plugins, logs and the WordPress core files (they come with the WordPress installed at the destination).', 'exero-backup-restore-pro' ); ?></li>
						<li><?php esc_html_e( 'Backups are not encrypted: do not share them, because they contain all the data of the site.', 'exero-backup-restore-pro' ); ?></li>
					</ul>
				</div>

			<?php endif; ?>

			<p class="exero-footer">
				<?php
				printf(
					/* translators: %s: link to Exero Estudios */
					esc_html__( 'Exero Backup & Restore PRO is professional and 100%% free: no paid versions and no ads. Made by %s.', 'exero-backup-restore-pro' ),
					'<a href="https://exero.ar" target="_blank" rel="noopener">Exero Estudios</a>'
				);
				?>
			</p>
		</div>
		<?php
	}
}
