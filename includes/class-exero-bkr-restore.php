<?php
/**
 * Restore, in short steps (one request each) so that no server time limit
 * cuts it off. The live site is not touched until the very end:
 *
 * 1. files    → the files are unpacked into a temporary folder and checked.
 * 2. database → the tables are loaded under temporary names, with the
 *               addresses, folders and table prefix already adapted.
 * 3. move     → the files are put in place (the replaced ones are kept aside
 *               until the end, to go back if something fails).
 * 4. swap     → the temporary tables take the place of the current ones in a
 *               single operation; then everything temporary is deleted.
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Restore engine.
 */
class Exero_BKR_Restore {

	const NONCE = 'exero_bkr_restore';

	/**
	 * Current state.
	 *
	 * @var array
	 */
	private $state = array();

	/**
	 * Lock handle.
	 *
	 * @var resource|null
	 */
	private $lock = null;

	/**
	 * When this request must stop working.
	 *
	 * @var float
	 */
	private $deadline = 0;

	/**
	 * Hooks.
	 */
	public static function init() {
		foreach ( array( 'inspect', 'start', 'step', 'cancel', 'delete' ) as $action ) {
			add_action( 'wp_ajax_exero_bkr_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}
		add_action( 'admin_init', array( __CLASS__, 'tidy_on_admin' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Requests from the panel.
	 * ------------------------------------------------------------------ */

	/**
	 * Why backups cannot be restored on this site, or an empty string.
	 *
	 * @return string
	 */
	public static function unavailable() {
		if ( is_multisite() ) {
			return __( 'Multisite networks are not supported yet.', 'exero-backup-restore-pro' );
		}
		if ( ! Exero_BKR_Format::supported() ) {
			return __( 'This server needs 64-bit PHP with the zlib extension to restore backups.', 'exero-backup-restore-pro' );
		}
		if ( ! wp_is_file_mod_allowed( 'exero_bkr_restore' ) ) {
			return __( 'This site is set up not to allow changes to its plugins and themes (DISALLOW_FILE_MODS), so a backup cannot be restored here.', 'exero-backup-restore-pro' );
		}
		return '';
	}

	/**
	 * Only administrators.
	 *
	 * @param bool $restoring Whether the request needs restoring to be possible.
	 */
	private static function authorize( $restoring = true ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'exero-backup-restore-pro' ) ), 403 );
		}
		$blocked = $restoring ? self::unavailable() : '';
		if ( '' !== $blocked ) {
			wp_send_json_error( array( 'message' => $blocked ) );
		}
	}

	/**
	 * Reads a backup and returns what it holds, without changing anything.
	 */
	public static function ajax_inspect() {
		check_ajax_referer( self::NONCE, 'nonce' );
		self::authorize();
		$file = Exero_BKR_Storage::path( isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '' );
		if ( ! $file ) {
			wp_send_json_error( array( 'message' => __( 'The backup file was not found on the server.', 'exero-backup-restore-pro' ) ) );
		}
		Exero_BKR_Export::prepare_time();
		$info = Exero_BKR_Format::inspect( $file );
		if ( is_wp_error( $info ) ) {
			wp_send_json_error( array( 'message' => $info->get_error_message() ) );
		}
		wp_send_json_success( self::summary( $info ) );
	}

	/**
	 * Starts a restore.
	 */
	public static function ajax_start() {
		check_ajax_referer( self::NONCE, 'nonce' );
		self::authorize();
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$word = isset( $_POST['confirm'] ) ? strtoupper( trim( sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) ) ) : '';
		$file = Exero_BKR_Storage::path( $name );
		if ( ! in_array( $word, array( 'RESTORE', strtoupper( self::confirm_word() ) ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Type the confirmation word to continue.', 'exero-backup-restore-pro' ) ) );
		}
		if ( ! $file ) {
			wp_send_json_error( array( 'message' => __( 'The backup file was not found on the server.', 'exero-backup-restore-pro' ) ) );
		}
		if ( self::pending() ) {
			wp_send_json_error( array( 'message' => __( 'There is another restore in progress. Continue it or cancel it first.', 'exero-backup-restore-pro' ) ) );
		}
		Exero_BKR_Export::prepare_time();
		if ( ! self::tidy( 15.0 ) ) {
			wp_send_json_error( array( 'message' => __( 'The temporary files of the previous restore are still being deleted. Try again in a minute.', 'exero-backup-restore-pro' ) ) );
		}
		$info = Exero_BKR_Format::inspect( $file );
		if ( is_wp_error( $info ) ) {
			wp_send_json_error( array( 'message' => $info->get_error_message() ) );
		}
		$summary = self::summary( $info );
		if ( ! empty( $summary['blocking'] ) ) {
			wp_send_json_error( array( 'message' => $summary['blocking'] ) );
		}

		global $wpdb;
		$manifest = $info['manifest'];
		$from     = isset( $manifest['site'] ) && is_array( $manifest['site'] ) ? $manifest['site'] : array();
		$charset  = isset( $manifest['database']['charset'] ) ? strtolower( (string) $manifest['database']['charset'] ) : '';
		$id       = Exero_BKR_Storage::random( 4 );

		// Paths the backup left out on purpose: they are not deleted from this site either.
		$keep = array();
		if ( isset( $manifest['files']['excluded'] ) && is_array( $manifest['files']['excluded'] ) ) {
			foreach ( array_slice( $manifest['files']['excluded'], 0, 500 ) as $item ) {
				$item = is_string( $item ) ? trim( str_replace( '\\', '/', $item ), '/' ) : '';
				if ( '' !== $item && strlen( $item ) <= 1024 && ! preg_match( '/[\x00-\x1f]/', $item ) ) {
					$keep[] = $item;
				}
			}
		}
		// Parts of the site the backup read in full (null: an older backup, which does not say).
		$parts = null;
		if ( isset( $manifest['files']['parts'] ) && is_array( $manifest['files']['parts'] ) ) {
			$parts = array_values( array_intersect( array( 'plugins', 'mu-plugins', 'themes', 'uploads', 'content' ), $manifest['files']['parts'] ) );
		}

		$state = array(
			'id'         => $id,
			'token'      => Exero_BKR_Storage::random(),
			'archive'    => $name,
			'started'    => time(),
			'updated'    => time(),
			'running'    => false,
			'step'       => 'files',
			'source'     => isset( $from['home'] ) ? (string) $from['home'] : '',
			'old_prefix' => isset( $manifest['database']['prefix'] ) ? (string) $manifest['database']['prefix'] : '',
			'new_prefix' => $wpdb->base_prefix,
			'tmp_prefix' => 'ext' . $id . '_',
			'old_tables' => 'exo' . $id . '_',
			'charset'    => preg_match( '/^[a-z0-9_]+$/', $charset ) ? $charset : '',
			'pairs'      => Exero_BKR_Replace::pairs( $from, Exero_BKR_Paths::describe() ),
			'files'      => array(
				'pos'     => $info['first'],
				'total'   => (int) $info['files'],
				'bytes'   => (int) $info['bytes'],
				'done'    => 0,
				'written' => 0,
				'partial' => null,
				'skipped' => 0,
			),
			'db'         => array(
				'start'  => (int) $info['database']['offset'],
				'size'   => (int) $info['database']['size'],
				'pos'    => 0,
				'table'  => null,
				'tables' => array(),
				'rows'   => 0,
			),
			// Worked out now, while every plugin of this site is loaded: during the restore only this plugin runs, and the filters of the others would be missed.
			'keep'       => self::kept_paths( array( 'keep' => $keep ) ),
			'parts'      => $parts,
			'sweep'      => array(
				'listed'  => false,
				'index'   => 0,
				'total'   => 0,
				'removed' => 0,
				'failed'  => 0,
			),
			'move'       => array(
				'index' => 0,
				'total' => 0,
			),
			'errors'     => array(
				'files'  => 0,
				'rows'   => 0,
				'sample' => '',
			),
		);

		if ( ! Exero_BKR_Storage::ensure() || ! wp_mkdir_p( self::staging_dir( $state ) ) ) {
			wp_send_json_error( array( 'message' => __( 'The uploads folder is not writable, so the backup cannot be restored. Check its permissions.', 'exero-backup-restore-pro' ) ) );
		}
		$restore        = new self();
		$restore->state = $state;
		$restore->save();
		wp_send_json_success( $restore->progress() );
	}

	/**
	 * Runs the next piece of work.
	 */
	public static function ajax_step() {
		check_ajax_referer( self::NONCE, 'nonce' );
		self::authorize();
		Exero_BKR_Export::prepare_time();
		$restore = new self();
		if ( ! $restore->acquire() ) {
			wp_send_json_success( array( 'busy' => true ) );
		}
		$state = self::load_state();
		if ( ! $state ) {
			$restore->release();
			wp_send_json_error( array( 'message' => __( 'There is no restore in progress.', 'exero-backup-restore-pro' ) ) );
		}
		$restore->state    = $state;
		$restore->deadline = microtime( true ) + self::budget();

		// A step that never finished (the server stopped it) left its work half done.
		$interrupted               = ! empty( $state['running'] );
		$restore->state['running'] = true;
		$restore->save();

		try {
			if ( $interrupted && 'database' === $restore->state['step'] ) {
				$restore->restart_database();
			}
			switch ( $restore->state['step'] ) {
				case 'files':
					$restore->step_files();
					break;
				case 'database':
					$restore->step_database();
					break;
				case 'sweep':
					$restore->step_sweep();
					break;
				case 'move':
					$restore->step_move();
					break;
				case 'swap':
					$restore->step_swap();
					break;
			}
		} catch ( Exero_BKR_Abort $e ) {
			// The message was escaped when thrown; the panel shows it as plain text.
			$restore->abort( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
		} catch ( Throwable $e ) {
			$restore->abort( __( 'Unexpected error:', 'exero-backup-restore-pro' ) . ' ' . $e->getMessage() );
		}

		$progress = $restore->progress();
		// "clean": the restored site is already live and only temporary files are left to delete.
		$finished = in_array( $restore->state['step'], array( 'done', 'clean', 'failed' ), true );
		if ( ! $finished ) {
			$restore->state['running'] = false;
			$restore->save();
		}
		$restore->release();
		if ( $finished ) {
			wp_delete_file( Exero_BKR_Storage::dir() . '/.restore.lock' );
		}
		if ( 'failed' === $restore->state['step'] ) {
			wp_send_json_error( array( 'message' => $restore->state['message'] ) );
		}
		wp_send_json_success( $progress );
	}

	/**
	 * Cancels a restore and leaves the site as it was.
	 */
	public static function ajax_cancel() {
		check_ajax_referer( self::NONCE, 'nonce' );
		self::authorize( false );
		Exero_BKR_Export::prepare_time();
		$restore = new self();
		$state   = self::load_state();
		if ( $state && 'clean' === $state['step'] ) {
			// The restore already finished: there is nothing to undo, only temporary files to delete.
			self::tidy( 15.0 );
		} elseif ( $state ) {
			$restore->state = $state;
			$restore->rollback();
		}
		wp_send_json_success();
	}

	/**
	 * Deletes a backup from the server folder.
	 */
	public static function ajax_delete() {
		check_ajax_referer( self::NONCE, 'nonce' );
		self::authorize( false );
		$name    = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$file    = Exero_BKR_Storage::path( $name );
		$pending = self::pending();
		if ( $pending && $pending['archive'] === $name ) {
			wp_send_json_error( array( 'message' => __( 'This backup is being restored right now.', 'exero-backup-restore-pro' ) ) );
		}
		if ( $file ) {
			wp_delete_file( $file );
		}
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------ *
	 * Summary shown before restoring.
	 * ------------------------------------------------------------------ */

	/**
	 * Word to type to confirm (translated).
	 *
	 * @return string
	 */
	public static function confirm_word() {
		/* translators: Word the user must type to confirm a restore. Keep it short, in capital letters. */
		return __( 'RESTORE', 'exero-backup-restore-pro' );
	}

	/**
	 * What the backup holds, warnings and anything that blocks the restore.
	 *
	 * @param array $info Result of Exero_BKR_Format::inspect().
	 * @return array
	 */
	private static function summary( $info ) {
		global $wp_version;
		$m        = $info['manifest'];
		$warnings = array();
		$blocking = '';

		if ( empty( $info['database'] ) ) {
			$blocking = __( 'The backup file is incomplete or damaged (it may not have finished downloading or uploading).', 'exero-backup-restore-pro' );
		}

		$need = (int) $info['bytes'] + 20 * MB_IN_BYTES;
		$free = Exero_BKR_Storage::free_space();
		if ( false !== $free && $free < $need ) {
			$blocking = sprintf(
				/* translators: 1: space needed, 2: free space */
				__( 'There is not enough free space on the server: about %1$s are needed and only %2$s are free.', 'exero-backup-restore-pro' ),
				size_format( $need, 1 ),
				size_format( $free, 1 )
			);
		}

		if ( ! empty( $m['wordpress'] ) && version_compare( $m['wordpress'], $wp_version, '>' ) ) {
			$warnings[] = sprintf(
				/* translators: 1: WordPress version of the backup, 2: WordPress version of this site */
				__( 'The backup comes from WordPress %1$s and this site has WordPress %2$s. Update WordPress here first to avoid problems.', 'exero-backup-restore-pro' ),
				$m['wordpress'],
				$wp_version
			);
		}
		$old_home = untrailingslashit( isset( $m['site']['home'] ) ? (string) $m['site']['home'] : '' );
		$new_home = untrailingslashit( home_url() );
		if ( '' !== $old_home && $old_home !== $new_home ) {
			$warnings[] = sprintf(
				/* translators: 1: address of the backup, 2: address of this site */
				__( 'The site will move from %1$s to %2$s: the addresses are updated automatically.', 'exero-backup-restore-pro' ),
				$old_home,
				$new_home
			);
		}

		return array(
			'name'      => isset( $m['name'] ) ? (string) $m['name'] : '',
			'home'      => $old_home,
			'created'   => ! empty( $m['created'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $m['created'] ) : '',
			'wordpress' => isset( $m['wordpress'] ) ? (string) $m['wordpress'] : '',
			'tables'    => isset( $m['database']['tables'] ) ? (int) $m['database']['tables'] : 0,
			'files'     => (int) $info['files'],
			'size'      => size_format( $info['file_size'], 1 ),
			'warnings'  => $warnings,
			'blocking'  => $blocking,
			'word'      => self::confirm_word(),
		);
	}

	/* ------------------------------------------------------------------ *
	 * State.
	 * ------------------------------------------------------------------ */

	/**
	 * Seconds of work per request.
	 *
	 * @return float
	 */
	private static function budget() {
		$limit  = (int) ini_get( 'max_execution_time' );
		$budget = 8.0;
		if ( $limit > 0 ) {
			$budget = min( $budget, max( 2.0, $limit * 0.4 ) );
		}
		/**
		 * Filters how many seconds each restore request works before answering.
		 *
		 * @param float $budget Seconds.
		 */
		return (float) apply_filters( 'exero_bkr_step_seconds', $budget );
	}

	/**
	 * Whether the time of this request is up.
	 *
	 * @return bool
	 */
	private function time_up() {
		return microtime( true ) >= $this->deadline;
	}

	/**
	 * State file path.
	 *
	 * @return string
	 */
	private static function state_file() {
		return Exero_BKR_Storage::state_file();
	}

	/**
	 * Saved state (or null).
	 *
	 * @return array|null
	 */
	public static function load_state() {
		$state = json_decode( Exero_BKR_IO::get( self::state_file() ), true );
		return is_array( $state ) && ! empty( $state['id'] ) ? $state : null;
	}

	/**
	 * Saves the state (written aside and moved, so it is never half written).
	 */
	private function save() {
		$this->state['updated'] = time();
		$file                   = self::state_file();
		if ( Exero_BKR_IO::put( $file . '.tmp', wp_json_encode( $this->state ) ) ) {
			Exero_BKR_IO::move( $file . '.tmp', $file );
		}
	}

	/**
	 * Only one step at a time (two tabs, a double click…).
	 *
	 * @return bool
	 */
	private function acquire() {
		Exero_BKR_Storage::ensure();
		$this->lock = Exero_BKR_IO::open( Exero_BKR_Storage::dir() . '/.restore.lock', 'c' );
		if ( ! $this->lock ) {
			return true;
		}
		$busy = 0;
		if ( flock( $this->lock, LOCK_EX | LOCK_NB, $busy ) ) {
			return true;
		}
		// Where the server cannot lock files at all, the restore goes on without the lock.
		return ! $busy;
	}

	/**
	 * Releases the lock.
	 */
	private function release() {
		if ( $this->lock ) {
			flock( $this->lock, LOCK_UN );
			Exero_BKR_IO::close( $this->lock );
			$this->lock = null;
		}
	}

	/**
	 * Temporary folder where the files are unpacked.
	 *
	 * @param array $state State.
	 * @return string
	 */
	private static function staging_dir( $state ) {
		return Exero_BKR_Storage::dir() . '/.staging-' . $state['token'];
	}

	/**
	 * Folder where the replaced files wait until the end.
	 *
	 * @param array $state State.
	 * @return string
	 */
	private static function old_dir( $state ) {
		return Exero_BKR_Storage::dir() . '/.replaced-' . $state['token'];
	}

	/**
	 * List of the unpacked files.
	 *
	 * @param array $state State.
	 * @return string
	 */
	private static function list_file( $state ) {
		return Exero_BKR_Storage::dir() . '/.staging-' . $state['token'] . '.list';
	}

	/**
	 * Progress for the panel.
	 *
	 * @return array
	 */
	private function progress() {
		$s       = $this->state;
		$percent = 0;
		$message = '';
		switch ( $s['step'] ) {
			case 'files':
				$percent = $s['files']['bytes'] > 0 ? 45 * min( 1, $s['files']['written'] / $s['files']['bytes'] ) : 45;
				/* translators: 1: files done, 2: total files */
				$message = sprintf( __( 'Unpacking files: %1$s of %2$s', 'exero-backup-restore-pro' ), number_format_i18n( min( $s['files']['done'], $s['files']['total'] ) ), number_format_i18n( $s['files']['total'] ) );
				break;
			case 'database':
				$percent = 45 + ( $s['db']['size'] > 0 ? 40 * min( 1, $s['db']['pos'] / $s['db']['size'] ) : 40 );
				/* translators: %s: number of rows */
				$message = sprintf( __( 'Loading the database: %s rows', 'exero-backup-restore-pro' ), number_format_i18n( $s['db']['rows'] ) );
				break;
			case 'sweep':
				$percent = 85 + ( ! empty( $s['sweep']['total'] ) ? 2 * min( 1, $s['sweep']['index'] / $s['sweep']['total'] ) : 0 );
				$message = __( 'Removing the files that are not in the backup…', 'exero-backup-restore-pro' );
				break;
			case 'move':
				$percent = 87 + ( $s['move']['total'] > 0 ? 11 * min( 1, $s['move']['index'] / $s['move']['total'] ) : 11 );
				$message = __( 'Putting the files in place…', 'exero-backup-restore-pro' );
				break;
			case 'swap':
				$percent = 98;
				$message = __( 'Switching to the restored database…', 'exero-backup-restore-pro' );
				break;
			case 'clean':
			case 'done':
				$percent = 100;
				$message = __( 'Restore completed.', 'exero-backup-restore-pro' );
				break;
		}
		$done = in_array( $s['step'], array( 'done', 'clean' ), true );
		return array(
			'step'    => $done ? 'done' : $s['step'],
			'percent' => (int) min( 100, floor( $percent ) ),
			'message' => $message,
			'done'    => $done,
			'login'   => $done ? wp_login_url( Exero_BKR_Admin::page_url() ) : '',
			'report'  => $done ? $this->report() : '',
		);
	}

	/**
	 * Final report: anything that could not be restored.
	 *
	 * @return string
	 */
	private function report() {
		$e     = $this->state['errors'];
		$parts = array();
		$sweep = isset( $this->state['sweep'] ) ? $this->state['sweep'] : array();
		if ( ! empty( $sweep['failed'] ) ) {
			/* translators: %s: number of files */
			$parts[] = sprintf( _n( '%s file that is not in the backup could not be removed from this site.', '%s files that are not in the backup could not be removed from this site.', (int) $sweep['failed'], 'exero-backup-restore-pro' ), number_format_i18n( $sweep['failed'] ) );
		}
		if ( $e['files'] ) {
			/* translators: %s: number of files */
			$parts[] = sprintf( _n( '%s file could not be written (check the folder permissions).', '%s files could not be written (check the folder permissions).', (int) $e['files'], 'exero-backup-restore-pro' ), number_format_i18n( $e['files'] ) );
		}
		if ( $e['rows'] ) {
			/* translators: %s: number of rows */
			$parts[] = sprintf( _n( '%s database row could not be loaded.', '%s database rows could not be loaded.', (int) $e['rows'], 'exero-backup-restore-pro' ), number_format_i18n( $e['rows'] ) );
		}
		if ( $parts && $e['sample'] ) {
			/* translators: %s: error message from the server */
			$parts[] = sprintf( __( 'First error: %s', 'exero-backup-restore-pro' ), $e['sample'] );
		}
		if ( ! empty( $sweep['removed'] ) ) {
			/* translators: %s: number of files */
			array_unshift( $parts, sprintf( _n( '%s file that was on this site and is not in the backup was removed.', '%s files that were on this site and are not in the backup were removed.', (int) $sweep['removed'], 'exero-backup-restore-pro' ), number_format_i18n( $sweep['removed'] ) ) );
		}
		return implode( ' ', $parts );
	}

	/**
	 * Counts an error and keeps the first message.
	 *
	 * @param string $kind    files or rows.
	 * @param string $message Message.
	 */
	private function error( $kind, $message ) {
		++$this->state['errors'][ $kind ];
		if ( '' === $this->state['errors']['sample'] ) {
			$this->state['errors']['sample'] = wp_strip_all_tags( substr( (string) $message, 0, 300 ) );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Step 1: files into the temporary folder.
	 * ------------------------------------------------------------------ */

	/**
	 * Whether a path from the backup is safe to restore.
	 *
	 * @param string $path Path from the backup.
	 * @return string|false Clean path, or false to skip it.
	 */
	public static function safe_relative( $path ) {
		$path = str_replace( '\\', '/', (string) $path );
		if ( '' === $path || strlen( $path ) > 4096 || false !== strpos( $path, "\0" ) || false !== strpos( $path, ':' ) || '/' === $path[0] ) {
			return false;
		}
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}
		// This plugin's own files and folder are never replaced while it is working.
		$lower = strtolower( $path );
		$skip  = array(
			'plugins/' . strtolower( dirname( plugin_basename( EXERO_BKR_FILE ) ) ),
			'uploads/' . Exero_BKR_Storage::FOLDER,
			'mu-plugins/' . Exero_BKR_Storage::GUARD,
		);
		foreach ( $skip as $item ) {
			if ( $lower === $item || 0 === strpos( $lower, $item . '/' ) ) {
				return false;
			}
		}
		return $path;
	}

	/**
	 * Unpacks files until the time is up.
	 *
	 * @throws Exero_BKR_Abort When the backup is damaged or cannot be unpacked.
	 */
	private function step_files() {
		$damaged = __( 'The backup file is incomplete or damaged (it may not have finished downloading or uploading).', 'exero-backup-restore-pro' );
		$file    = Exero_BKR_Storage::path( $this->state['archive'] );
		$handle  = $file ? Exero_BKR_Format::open( $file ) : false;
		if ( ! $handle || is_wp_error( $handle ) ) {
			throw new Exero_BKR_Abort( esc_html__( 'The backup file is no longer on the server.', 'exero-backup-restore-pro' ) );
		}
		$f       = &$this->state['files'];
		$staging = self::staging_dir( $this->state );
		$list    = Exero_BKR_IO::open( self::list_file( $this->state ), 'ab' );

		$first = true;
		while ( $first || ! $this->time_up() ) {
			$first = false;
			if ( $f['partial'] ) {
				$entry = $f['partial'];
			} else {
				fseek( $handle, $f['pos'] );
				$entry = Exero_BKR_Format::read_entry( $handle );
				if ( false === $entry ) {
					throw new Exero_BKR_Abort( esc_html( $damaged ) );
				}
				if ( Exero_BKR_Format::T_END === $entry['type'] ) {
					$this->state['step'] = 'database';
					break;
				}
				$entry['next'] = $entry['offset'] + $entry['size'] + Exero_BKR_Format::TRAILER;
				$entry['done'] = 0;
				if ( Exero_BKR_Format::T_FILE !== $entry['type'] ) {
					$f['pos'] = $entry['next'];
					continue;
				}
				$entry['rel'] = self::safe_relative( $entry['path'] );
				if ( false === $entry['rel'] ) {
					++$f['skipped'];
					++$f['done'];
					$f['written'] += $entry['size'];
					$f['pos']      = $entry['next'];
					continue;
				}
			}

			$target = $staging . '/' . $entry['rel'];
			if ( ! is_dir( dirname( $target ) ) && ! wp_mkdir_p( dirname( $target ) ) ) {
				throw new Exero_BKR_Abort( esc_html__( 'The temporary folder inside uploads could not be created. Check the folder permissions.', 'exero-backup-restore-pro' ) );
			}
			$out = Exero_BKR_IO::open( $target, $entry['done'] > 0 && is_file( $target ) ? 'r+b' : 'wb' );
			if ( ! $out ) {
				throw new Exero_BKR_Abort( esc_html__( 'The temporary folder inside uploads is not writable. Check the folder permissions.', 'exero-backup-restore-pro' ) );
			}
			// Continue a large file exactly where the last request left it.
			ftruncate( $out, $entry['done'] );
			fseek( $out, $entry['done'] );
			fseek( $handle, $entry['offset'] + $entry['done'] );
			while ( $entry['done'] < $entry['size'] ) {
				$chunk = Exero_BKR_IO::read( $handle, (int) min( 1048576, $entry['size'] - $entry['done'] ) );
				if ( false === $chunk || '' === $chunk ) {
					break;
				}
				if ( ! Exero_BKR_IO::write( $out, $chunk ) ) {
					Exero_BKR_IO::close( $out );
					throw new Exero_BKR_Abort( esc_html__( 'The server ran out of disk space while unpacking the backup.', 'exero-backup-restore-pro' ) );
				}
				$entry['done'] += strlen( $chunk );
				$f['written']  += strlen( $chunk );
				if ( $entry['size'] > 4 * 1048576 && $this->time_up() ) {
					break;
				}
			}
			Exero_BKR_IO::close( $out );

			if ( $entry['done'] < $entry['size'] ) {
				if ( feof( $handle ) ) {
					throw new Exero_BKR_Abort( esc_html( $damaged ) );
				}
				$f['partial'] = $entry;
				break;
			}

			// Check that the file came out exactly as it was saved.
			fseek( $handle, $entry['offset'] + $entry['size'] );
			$crc = bin2hex( (string) Exero_BKR_IO::read( $handle, Exero_BKR_Format::TRAILER ) );
			if ( hash_file( 'crc32b', $target ) !== $crc ) {
				/* translators: %s: file path */
				throw new Exero_BKR_Abort( esc_html( sprintf( __( 'The backup file is damaged: %s does not match. The site was not changed.', 'exero-backup-restore-pro' ), $entry['rel'] ) ) );
			}
			if ( $entry['mtime'] > 0 ) {
				Exero_BKR_IO::touch( $target, (int) $entry['mtime'] );
			}
			Exero_BKR_IO::write( $list, $entry['rel'] . "\n" );
			$f['partial'] = null;
			++$f['done'];
			$f['pos'] = $entry['next'];
		}
		unset( $f );
		Exero_BKR_IO::close( $list );
		Exero_BKR_IO::close( $handle );
	}

	/* ------------------------------------------------------------------ *
	 * Step 2: database into temporary tables.
	 * ------------------------------------------------------------------ */

	/**
	 * Runs a statement of the restore.
	 *
	 * The statements are built by this class from the contents of the backup:
	 * table and column names are quoted as identifiers and every value is
	 * written by literal(). They cannot go through $wpdb->prepare(), which is
	 * meant for one value at a time, not for creating tables or inserting
	 * thousands of rows per statement.
	 *
	 * @param string $sql SQL.
	 * @return bool
	 */
	private static function run( $sql ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- See the method description.
		return false !== $wpdb->query( $sql );
	}

	/**
	 * A value, ready to go inside a statement.
	 *
	 * Plain ASCII values are escaped with esc_sql(). Anything else is written
	 * in hexadecimal, so the statement itself is always plain ASCII: text is
	 * marked with the character set it was read with (the server converts it
	 * to the one of each column) and binary data is stored byte by byte.
	 *
	 * @param string $value   Value.
	 * @param bool   $text    Whether the column holds text.
	 * @param string $charset Character set the text was read with.
	 * @return string
	 */
	private static function literal( $value, $text, $charset ) {
		if ( '' === $value ) {
			return "''";
		}
		if ( ! preg_match( '/[^\x00-\x7F]/', $value ) ) {
			return "'" . esc_sql( $value ) . "'";
		}
		return ( $text && '' !== $charset ? '_' . $charset . ' ' : '' ) . '0x' . bin2hex( $value );
	}

	/**
	 * Largest statement this server accepts.
	 *
	 * @return int
	 */
	private static function packet_limit() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads a server setting.
		$row = $wpdb->get_row( "SHOW VARIABLES LIKE 'max_allowed_packet'", ARRAY_N );
		$max = isset( $row[1] ) ? (int) $row[1] : 1048576;
		return (int) max( 65536, min( 4194304, $max - 16384 ) );
	}

	/**
	 * Tables of the database whose name starts with a prefix.
	 *
	 * @param string $prefix Prefix.
	 * @return string[]
	 */
	private static function tables_like( $prefix ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the live table list.
		return (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
	}

	/**
	 * Drops the temporary tables of a restore.
	 *
	 * @param string $prefix Prefix; only the temporary ext…_ and exo…_ prefixes are accepted.
	 */
	private static function drop_temporary( $prefix ) {
		if ( ! preg_match( '/^ex[to][0-9a-f]{4}_$/', $prefix ) ) {
			return;
		}
		$tables = self::tables_like( $prefix );
		if ( $tables ) {
			self::run( 'SET SESSION foreign_key_checks = 0' );
			self::run( 'DROP TABLE IF EXISTS ' . implode( ', ', array_map( array( 'Exero_BKR_Database', 'quote' ), $tables ) ) );
		}
	}

	/**
	 * Starts the database step again from the beginning.
	 */
	private function restart_database() {
		self::drop_temporary( $this->state['tmp_prefix'] );
		$this->state['db']['pos']      = 0;
		$this->state['db']['rows']     = 0;
		$this->state['db']['table']    = null;
		$this->state['db']['tables']   = array();
		$this->state['errors']['rows'] = 0;
	}

	/**
	 * Loads database blocks until the time is up.
	 *
	 * @throws Exero_BKR_Abort When the backup is damaged or a table cannot be created.
	 */
	private function step_database() {
		global $wpdb;
		$damaged = __( 'The database inside the backup is damaged. The site was not changed.', 'exero-backup-restore-pro' );
		$file    = Exero_BKR_Storage::path( $this->state['archive'] );
		$handle  = $file ? Exero_BKR_Format::open( $file ) : false;
		if ( ! $handle || is_wp_error( $handle ) ) {
			throw new Exero_BKR_Abort( esc_html__( 'The backup file is no longer on the server.', 'exero-backup-restore-pro' ) );
		}
		$wpdb->suppress_errors( true );
		if ( 0 === $this->state['db']['pos'] ) {
			self::drop_temporary( $this->state['tmp_prefix'] );
		}
		self::run( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
		self::run( 'SET SESSION foreign_key_checks = 0' );

		$db       = &$this->state['db'];
		$limit    = self::packet_limit();
		$replace  = new Exero_BKR_Replace( $this->state['pairs'] );
		$old_pref = $this->state['old_prefix'];
		$new_pref = $this->state['new_prefix'];
		$charset  = '' !== $this->state['charset'] ? $this->state['charset'] : (string) $wpdb->charset;
		$rename   = '' !== $old_pref && $old_pref !== $new_pref;

		$first = true;
		while ( $db['pos'] < $db['size'] && ( $first || ! $this->time_up() ) ) {
			$first = false;
			fseek( $handle, $db['start'] + $db['pos'] );
			$head = (string) Exero_BKR_IO::read( $handle, 4 );
			if ( 4 !== strlen( $head ) ) {
				throw new Exero_BKR_Abort( esc_html( $damaged ) );
			}
			$length = unpack( 'N', $head )[1];
			$raw    = (string) Exero_BKR_IO::read( $handle, $length );
			$block  = strlen( $raw ) === $length ? gzdecode( $raw ) : false;
			if ( false === $block ) {
				throw new Exero_BKR_Abort( esc_html( $damaged ) );
			}
			unset( $raw );

			$table  = $db['table'];
			$tuples = array();
			$bytes  = 0;
			$cursor = 0;
			$end    = strlen( $block );
			while ( $cursor < $end ) {
				$type = $block[ $cursor ];
				++$cursor;
				if ( 'T' === $type ) {
					$this->insert_rows( $table, $tuples );
					$tuples = array();
					$bytes  = 0;
					$table  = $this->create_table( self::read_table( $block, $cursor ) );
				} elseif ( 'R' === $type && $table ) {
					$values = array();
					for ( $i = 0; $i < $table['count']; $i++ ) {
						$len     = unpack( 'N', substr( $block, $cursor, 4 ) )[1];
						$cursor += 4;
						if ( Exero_BKR_Format::NULL_LENGTH === $len ) {
							$values[] = 'NULL';
							continue;
						}
						$value   = (string) substr( $block, $cursor, $len );
						$cursor += $len;
						$kind    = isset( $table['kinds'][ $i ] ) ? $table['kinds'][ $i ] : 'b';
						if ( $i + 1 === $table['prefixed'] && $rename ) {
							$value = self::adapt_key( $value, $old_pref, $new_pref, $table['roles_only'] );
						}
						if ( 'n' === $kind && ctype_digit( $value ) ) {
							// A bit field: a number, not a string.
							$values[] = $value;
							continue;
						}
						$values[] = self::literal( $replace->value( $value ), 't' === $kind, $charset );
					}
					++$db['rows'];
					$tuple = '(' . implode( ',', $values ) . ')';
					if ( $tuples && $bytes + strlen( $tuple ) > $limit ) {
						$this->insert_rows( $table, $tuples );
						$tuples = array();
						$bytes  = 0;
					}
					$tuples[] = $tuple;
					$bytes   += strlen( $tuple ) + 1;
				} else {
					throw new Exero_BKR_Abort( esc_html( $damaged ) );
				}
			}
			$this->insert_rows( $table, $tuples );
			unset( $block, $tuples );
			$db['table'] = $table;
			$db['pos']  += 4 + $length;
			// With SAVEQUERIES on, a long restore would keep every statement in memory.
			$wpdb->queries = array();
		}
		unset( $db );
		Exero_BKR_IO::close( $handle );

		if ( $this->state['db']['pos'] >= $this->state['db']['size'] ) {
			if ( ! $this->state['db']['tables'] ) {
				throw new Exero_BKR_Abort( esc_html__( 'The database could not be loaded from the backup. The site was not changed.', 'exero-backup-restore-pro' ) );
			}
			$this->state['step']          = 'sweep';
			$this->state['move']['total'] = count( $this->list_lines() );
		}
	}

	/**
	 * Reads a table record.
	 *
	 * @param string $block  Block.
	 * @param int    $cursor Position (moved forward).
	 * @return array
	 */
	private static function read_table( $block, &$cursor ) {
		$short   = static function () use ( $block, &$cursor ) {
			$len     = unpack( 'n', substr( $block, $cursor, 2 ) )[1];
			$value   = (string) substr( $block, $cursor + 2, $len );
			$cursor += 2 + $len;
			return $value;
		};
		$suffix  = $short();
		$len     = unpack( 'N', substr( $block, $cursor, 4 ) )[1];
		$create  = (string) substr( $block, $cursor + 4, $len );
		$cursor += 4 + $len;
		$count   = unpack( 'n', substr( $block, $cursor, 2 ) )[1];
		$cursor += 2;
		$columns = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$columns[] = $short();
		}
		$kinds    = $short();
		$prefixed = unpack( 'n', substr( $block, $cursor, 2 ) )[1];
		$cursor  += 2;
		return array(
			'suffix'   => $suffix,
			'create'   => $create,
			'columns'  => $columns,
			'count'    => $count,
			'kinds'    => $kinds,
			'prefixed' => $prefixed,
		);
	}

	/**
	 * Creates a temporary table. If this server does not know the collation
	 * or the storage engine of the original, close equivalents are tried.
	 *
	 * @param array $def Table definition.
	 * @return array Table context.
	 * @throws Exero_BKR_Abort When the table cannot be created.
	 */
	private function create_table( $def ) {
		global $wpdb;
		if ( strlen( $this->state['new_prefix'] . $def['suffix'] ) > 64 ) {
			/* translators: %s: table name */
			throw new Exero_BKR_Abort( esc_html( sprintf( __( 'The table %s cannot be restored here: with the table prefix of this site its name would be longer than the database allows. The site was not changed.', 'exero-backup-restore-pro' ), $def['suffix'] ) ) );
		}
		$index = count( $this->state['db']['tables'] );
		$name  = $this->state['tmp_prefix'] . $index;
		$sql   = preg_replace( '/`' . preg_quote( Exero_BKR_Format::TABLE_TOKEN, '/' ) . '`/', Exero_BKR_Database::quote( $name ), $def['create'], 1 );
		self::run( 'DROP TABLE IF EXISTS ' . Exero_BKR_Database::quote( $name ) );

		$attempts = array(
			$sql,
			preg_replace( '/\butf8mb4_[a-z0-9_]+\b/i', 'utf8mb4_unicode_520_ci', $sql ),
			preg_replace( '/\butf8mb4_[a-z0-9_]+\b/i', 'utf8mb4_unicode_ci', $sql ),
			preg_replace( array( '/\s+COLLATE[= ]+[a-z0-9_]+/i', '/\bENGINE=\w+/i', '/\s+ROW_FORMAT=\w+/i', '/\s+PAGE_CHECKSUM=\d/i', '/\s+TRANSACTIONAL=\d/i' ), array( '', 'ENGINE=InnoDB', '', '', '' ), $sql ),
		);
		$created = false;
		foreach ( array_unique( $attempts ) as $attempt ) {
			if ( self::run( $attempt ) ) {
				$created = true;
				break;
			}
		}
		if ( ! $created ) {
			/* translators: 1: table name, 2: error message from the database */
			throw new Exero_BKR_Abort( esc_html( sprintf( __( 'The table %1$s could not be created (%2$s). The site was not changed.', 'exero-backup-restore-pro' ), $def['suffix'], wp_strip_all_tags( (string) $wpdb->last_error ) ) ) );
		}
		$this->state['db']['tables'][ $index ] = $def['suffix'];
		return array(
			'name'       => $name,
			'columns'    => implode( ',', array_map( array( 'Exero_BKR_Database', 'quote' ), $def['columns'] ) ),
			'count'      => $def['count'],
			'kinds'      => $def['kinds'],
			'prefixed'   => $def['prefixed'],
			'roles_only' => 'options' === strtolower( $def['suffix'] ),
		);
	}

	/**
	 * Adapts a key that carries the table prefix to the prefix of this site.
	 *
	 * In the options table only the roles option depends on the prefix; other
	 * options that merely start with the same letters (wp_page_for_privacy_policy
	 * on a site whose prefix is wp_, for example) must keep their name. In the
	 * user meta table, per-site user settings are stored with the prefix in front.
	 *
	 * @param string $key        Option name or meta key.
	 * @param string $old        Prefix of the backup.
	 * @param string $new_prefix Prefix of this site.
	 * @param bool   $roles_only Whether only the roles option is adapted.
	 * @return string
	 */
	private static function adapt_key( $key, $old, $new_prefix, $roles_only ) {
		if ( $roles_only ) {
			return $old . 'user_roles' === $key ? $new_prefix . 'user_roles' : $key;
		}
		return 0 === strpos( $key, $old ) ? $new_prefix . substr( $key, strlen( $old ) ) : $key;
	}

	/**
	 * Inserts the pending rows; if the batch fails, row by row, so that one
	 * bad row does not lose the others.
	 *
	 * @param array|null $table  Table context.
	 * @param string[]   $tuples Rows ready for VALUES.
	 */
	private function insert_rows( $table, $tuples ) {
		global $wpdb;
		if ( ! $table || ! $tuples ) {
			return;
		}
		$head = 'INSERT INTO ' . Exero_BKR_Database::quote( $table['name'] ) . ' (' . $table['columns'] . ') VALUES ';
		if ( self::run( $head . implode( ',', $tuples ) ) ) {
			return;
		}
		if ( 1 === count( $tuples ) ) {
			$this->error( 'rows', $wpdb->last_error );
			return;
		}
		foreach ( $tuples as $tuple ) {
			if ( ! self::run( $head . $tuple ) ) {
				$this->error( 'rows', $wpdb->last_error );
			}
		}
	}

	/* ------------------------------------------------------------------ *
	 * Step 3: files in place.
	 * ------------------------------------------------------------------ */

	/**
	 * Copies the guard to the must-use plugins folder (see the description in
	 * includes/exero-bkr-guard.php).
	 */
	private function install_guard() {
		$this->state['guard'] = array(
			'plugin'  => plugin_basename( EXERO_BKR_FILE ),
			'message' => __( 'Site under maintenance. Please come back in a few minutes.', 'exero-backup-restore-pro' ),
		);
		$this->save();
		$path = Exero_BKR_Storage::guard_path();
		if ( wp_mkdir_p( dirname( $path ) ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Optional protection: the restore goes on without it where the folder is not writable.
			@copy( EXERO_BKR_DIR . 'includes/' . Exero_BKR_Storage::GUARD, $path );
		}
	}

	/**
	 * Removes the guard.
	 */
	private static function remove_guard() {
		$path = Exero_BKR_Storage::guard_path();
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * The unpacked files, in the order they will be put in place.
	 *
	 * @return string[]
	 */
	private function list_lines() {
		return self::lines( self::list_file( $this->state ) );
	}

	/**
	 * Lines of a list file, without repetitions.
	 *
	 * @param string $file File.
	 * @return string[]
	 */
	private static function lines( $file ) {
		$data = is_file( $file ) ? Exero_BKR_IO::get( $file ) : '';
		return '' === $data ? array() : array_values( array_unique( explode( "\n", rtrim( $data, "\n" ) ) ) );
	}

	/**
	 * List of the files of this site that are not in the backup.
	 *
	 * @param array $state State.
	 * @return string
	 */
	private static function extras_file( $state ) {
		return Exero_BKR_Storage::dir() . '/.staging-' . $state['token'] . '.extras';
	}

	/**
	 * Paths of this site (backup layout) that a restore never deletes, even
	 * when the backup does not have them: everything a backup leaves out on
	 * purpose (caches, backups of other plugins, logs…), on this site and on
	 * the site the backup comes from, and this plugin's own folder.
	 *
	 * @param array $state State.
	 * @return string[]
	 */
	private static function kept_paths( $state ) {
		$kept = array_merge(
			Exero_BKR_Files::excluded(),
			isset( $state['keep'] ) && is_array( $state['keep'] ) ? $state['keep'] : array(),
			array( 'plugins/' . dirname( plugin_basename( EXERO_BKR_FILE ) ) )
		);

		/**
		 * Filters the paths of this site that a restore leaves alone even
		 * when the backup does not have them. Same layout as the
		 * exero_bkr_excluded_paths filter.
		 *
		 * @param string[] $kept Paths.
		 */
		return array_values( array_unique( array_map( 'strval', (array) apply_filters( 'exero_bkr_kept_paths', $kept ) ) ) );
	}

	/**
	 * Takes away the files of this site that are not in the backup, so the
	 * site ends up exactly as the backup. They are moved next to the replaced
	 * files and only deleted at the very end: until then a cancel or an error
	 * puts every one of them back.
	 *
	 * Nothing is removed unless every file of the backup was unpacked, and
	 * only in the parts of the site (plugins, themes, uploads…) the backup
	 * covers.
	 */
	private function step_sweep() {
		if ( empty( $this->state['guard'] ) ) {
			$this->install_guard();
		}
		$file = self::extras_file( $this->state );
		$s    = &$this->state['sweep'];

		if ( empty( $s['listed'] ) ) {
			$lines      = $this->list_lines();
			$f          = $this->state['files'];
			$total      = 0;
			$s['index'] = 0;
			Exero_BKR_IO::put( $file, '' );
			if ( $lines && count( $lines ) + (int) $f['skipped'] >= (int) $f['total'] ) {
				$kept  = array_fill_keys( $lines, true );
				$parts = isset( $this->state['parts'] ) && is_array( $this->state['parts'] ) ? $this->state['parts'] : null;
				if ( null === $parts ) {
					// Older backups do not say which parts they cover: only the ones they have files of.
					$parts = array();
					foreach ( $lines as $rel ) {
						$parts[ Exero_BKR_Files::part( $rel ) ] = true;
					}
					$parts = array_keys( $parts );
				}
				$parts = array_fill_keys( $parts, true );
				$out   = Exero_BKR_IO::open( $file, 'wb' );
				// The translations of this plugin stay too, like its own folder.
				$own = 'languages/plugins/' . dirname( plugin_basename( EXERO_BKR_FILE ) ) . '-';
				if ( $out && $parts ) {
					Exero_BKR_Files::scan(
						self::kept_paths( $this->state ),
						static function ( $path ) use ( $kept, $parts, $out, $own, &$total ) {
							if ( ! isset( $kept[ $path ] ) && isset( $parts[ Exero_BKR_Files::part( $path ) ] ) && 0 !== strpos( $path, $own ) ) {
								Exero_BKR_IO::write( $out, $path . "\n" );
								++$total;
							}
						}
					);
				}
				if ( $out ) {
					Exero_BKR_IO::close( $out );
				}
				unset( $kept );
			}
			$s['total']  = $total;
			$s['listed'] = true;
			$this->save();
		}

		$extras = self::lines( $file );
		$total  = count( $extras );
		$old    = self::old_dir( $this->state );
		$stops  = array_fill_keys( array_merge( array_values( Exero_BKR_Paths::roots() ), array( Exero_BKR_Paths::content(), Exero_BKR_Storage::dir() ) ), true );

		$worked = 0;
		while ( $s['index'] < $total ) {
			// Time is checked every 50 files, so each request always moves forward.
			if ( $worked > 0 && 0 === $worked % 50 && $this->time_up() ) {
				break;
			}
			++$worked;
			$rel = $extras[ $s['index'] ];
			++$s['index'];
			$from = Exero_BKR_Paths::absolute( $rel );
			$dest = $old . '/' . $rel;
			if ( false === self::safe_relative( $rel ) || ( ! is_file( $from ) && ! is_link( $from ) ) || file_exists( $dest ) || is_link( $dest ) ) {
				continue;
			}
			if ( ! wp_mkdir_p( dirname( $dest ) ) ) {
				++$s['failed'];
				continue;
			}
			$moved = Exero_BKR_IO::move( $from, $dest );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Fallback for folders on another disk; a failure is handled just below.
			if ( ! $moved && @copy( $from, $dest ) ) {
				wp_delete_file( $from );
				$moved = ! file_exists( $from );
				if ( ! $moved ) {
					wp_delete_file( $dest );
				}
			}
			if ( ! $moved ) {
				++$s['failed'];
				continue;
			}
			++$s['removed'];
			if ( '.php' === substr( $from, -4 ) && function_exists( 'wp_opcache_invalidate' ) ) {
				wp_opcache_invalidate( $from, true );
			}
			self::prune( dirname( $from ), $stops );
		}
		if ( $s['index'] >= $total ) {
			$this->state['step'] = 'move';
		}
		unset( $s );
	}

	/**
	 * Removes a folder left empty, and the ones above it that are left empty
	 * too, without ever going past the main folders of the site.
	 *
	 * @param string $dir   Folder.
	 * @param array  $stops Folders that are never removed (as keys).
	 */
	private static function prune( $dir, $stops ) {
		$dir = untrailingslashit( wp_normalize_path( $dir ) );
		while ( strlen( $dir ) > 1 && ! isset( $stops[ $dir ] ) && is_dir( $dir ) && ! is_link( $dir ) ) {
			$items = scandir( $dir );
			if ( false === $items || count( $items ) > 2 ) {
				return;
			}
			Exero_BKR_IO::remove_dir( $dir );
			if ( is_dir( $dir ) ) {
				return;
			}
			$dir = dirname( $dir );
		}
	}

	/**
	 * Puts back the files taken away by step_sweep() (when a restore is
	 * cancelled or fails). It runs after undo_move(), so whatever is still in
	 * the folder of set-aside files is a file that was taken away: the folder
	 * itself is read, not a list, and nothing depends on how far the step got.
	 */
	private function undo_sweep() {
		$old = self::old_dir( $this->state );
		if ( is_dir( $old ) ) {
			$length = strlen( $old ) + 1;
			$found  = array();
			try {
				$items = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( $old, FilesystemIterator::SKIP_DOTS ),
					RecursiveIteratorIterator::LEAVES_ONLY,
					RecursiveIteratorIterator::CATCH_GET_CHILD
				);
				foreach ( $items as $item ) {
					if ( $item->isLink() || ! $item->isDir() ) {
						$found[] = substr( wp_normalize_path( $item->getPathname() ), $length );
					}
				}
			} catch ( Exception $e ) {
				unset( $e );
			}
			foreach ( $found as $rel ) {
				$back = $old . '/' . $rel;
				$to   = Exero_BKR_Paths::absolute( $rel );
				if ( false === self::safe_relative( $rel ) || file_exists( $to ) || is_link( $to ) || ! wp_mkdir_p( dirname( $to ) ) ) {
					continue;
				}
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Fallback for folders on another disk.
				if ( ! Exero_BKR_IO::move( $back, $to ) && @copy( $back, $to ) ) {
					wp_delete_file( $back );
				}
				if ( '.php' === substr( $to, -4 ) && function_exists( 'wp_opcache_invalidate' ) ) {
					wp_opcache_invalidate( $to, true );
				}
			}
		}
		if ( isset( $this->state['sweep'] ) ) {
			$this->state['sweep']['index'] = 0;
		}
	}

	/**
	 * Moves the unpacked files to their place until the time is up.
	 */
	private function step_move() {
		if ( empty( $this->state['guard'] ) ) {
			$this->install_guard();
		}
		$lines   = $this->list_lines();
		$staging = self::staging_dir( $this->state );
		$old     = self::old_dir( $this->state );
		$m       = &$this->state['move'];
		$total   = count( $lines );

		while ( $m['index'] < $total ) {
			$rel = $lines[ $m['index'] ];
			++$m['index'];
			$from = $staging . '/' . $rel;
			$to   = Exero_BKR_Paths::absolute( $rel );
			if ( ! is_file( $from ) ) {
				continue;
			}
			if ( ( is_dir( $to ) && ! is_link( $to ) ) || ( ! is_dir( dirname( $to ) ) && ! wp_mkdir_p( dirname( $to ) ) ) ) {
				$this->error( 'files', $rel );
				continue;
			}
			if ( file_exists( $to ) || is_link( $to ) ) {
				wp_mkdir_p( dirname( $old . '/' . $rel ) );
				if ( ! Exero_BKR_IO::move( $to, $old . '/' . $rel ) ) {
					$this->error( 'files', $rel );
					continue;
				}
			}
			$moved = Exero_BKR_IO::move( $from, $to );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Fallback for folders on another disk; a failure is handled just below.
			if ( ! $moved && @copy( $from, $to ) ) {
				wp_delete_file( $from );
				$moved = true;
			}
			if ( ! $moved ) {
				$this->error( 'files', $rel );
				if ( file_exists( $old . '/' . $rel ) ) {
					Exero_BKR_IO::move( $old . '/' . $rel, $to );
				}
			} elseif ( '.php' === substr( $to, -4 ) && function_exists( 'wp_opcache_invalidate' ) ) {
				wp_opcache_invalidate( $to, true );
			}
			if ( 0 === $m['index'] % 200 && $this->time_up() ) {
				break;
			}
		}
		if ( $m['index'] >= $total ) {
			$this->state['step'] = 'swap';
		}
		unset( $m );
	}

	/**
	 * Puts back every file moved so far (when a restore is cancelled or fails).
	 */
	private function undo_move() {
		$staging = self::staging_dir( $this->state );
		$old     = self::old_dir( $this->state );
		foreach ( array_reverse( $this->list_lines() ) as $rel ) {
			$to   = Exero_BKR_Paths::absolute( $rel );
			$back = $old . '/' . $rel;
			if ( file_exists( $back ) || is_link( $back ) ) {
				// The file that was there before the restore goes back.
				Exero_BKR_IO::move( $back, $to );
			} elseif ( ! file_exists( $staging . '/' . $rel ) && is_file( $to ) ) {
				// The restore added this file: it did not exist before.
				wp_delete_file( $to );
			} else {
				continue;
			}
			if ( '.php' === substr( $to, -4 ) && function_exists( 'wp_opcache_invalidate' ) ) {
				wp_opcache_invalidate( $to, true );
			}
		}
		$this->state['move']['index'] = 0;
	}

	/* ------------------------------------------------------------------ *
	 * Step 4: database swap and cleanup.
	 * ------------------------------------------------------------------ */

	/**
	 * Swaps the tables in one operation and cleans up.
	 *
	 * Only the tables that come in the backup are replaced; any other table
	 * of the database is left alone.
	 *
	 * @throws Exero_BKR_Abort When the swap fails (the site is put back as it was).
	 */
	private function step_swap() {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$tmp    = $this->state['tmp_prefix'];
		$old    = $this->state['old_tables'];
		$prefix = $this->state['new_prefix'];

		$existing = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the live table list.
		foreach ( (array) $wpdb->get_col( 'SHOW TABLES' ) as $table ) {
			$existing[ strtolower( $table ) ] = $table;
		}

		$renames = array();
		foreach ( $this->state['db']['tables'] as $index => $suffix ) {
			$loaded = strtolower( $tmp . $index );
			$final  = $prefix . $suffix;
			if ( ! isset( $existing[ $loaded ] ) ) {
				continue;
			}
			if ( isset( $existing[ strtolower( $final ) ] ) ) {
				$renames[] = Exero_BKR_Database::quote( $existing[ strtolower( $final ) ] ) . ' TO ' . Exero_BKR_Database::quote( $old . $index );
			}
			$renames[] = Exero_BKR_Database::quote( $existing[ $loaded ] ) . ' TO ' . Exero_BKR_Database::quote( $final );
		}

		if ( $renames ) {
			$this->state['swapping'] = true;
			$this->save();
			// One single RENAME: either every table changes or none does.
			if ( ! self::run( 'RENAME TABLE ' . implode( ', ', $renames ) ) ) {
				/* translators: %s: error message from the database */
				throw new Exero_BKR_Abort( esc_html( sprintf( __( 'The database could not be switched (%s). The site was put back as it was.', 'exero-backup-restore-pro' ), wp_strip_all_tags( (string) $wpdb->last_error ) ) ) );
			}
		} elseif ( empty( $this->state['swapping'] ) ) {
			throw new Exero_BKR_Abort( esc_html__( 'The database could not be loaded from the backup. The site was not changed.', 'exero-backup-restore-pro' ) );
		}

		// From here on the restored site is live: nothing below may undo it.
		$this->state['step'] = 'clean';
		unset( $this->state['guard'] );
		try {
			self::drop_temporary( $old );
			$this->keep_plugin_active();
		} catch ( Throwable $e ) {
			$this->error( 'rows', $e->getMessage() );
		}
		self::remove_guard();
		$this->save();

		/*
		 * Only temporary files are left. Whatever is not deleted within this
		 * request is deleted little by little on the next visits to the
		 * dashboard (see tidy()), because the session of this browser may no
		 * longer be valid on the restored site.
		 */
		if ( $this->cleanup( true, microtime( true ) + max( 5.0, self::budget() ) ) ) {
			$this->state['step'] = 'done';
		}
	}

	/**
	 * Keeps this plugin active in the restored site and leaves a note for the
	 * panel. The options table is the restored one by now.
	 */
	private function keep_plugin_active() {
		global $wpdb;
		wp_cache_flush();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The options API cannot be used here: its cache and the loaded plugins still belong to the site as it was before the restore.
		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'active_plugins' ) );
		$active = null === $stored ? array() : maybe_unserialize( $stored );
		$active = is_array( $active ) ? $active : array();
		$own    = plugin_basename( EXERO_BKR_FILE );
		if ( ! in_array( $own, $active, true ) ) {
			$active[] = $own;
			sort( $active );
			if ( null === $stored ) {
				$wpdb->insert(
					$wpdb->options,
					array(
						'option_name'  => 'active_plugins',
						'option_value' => maybe_serialize( array_values( $active ) ),
						'autoload'     => 'yes',
					)
				);
			} else {
				$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( array_values( $active ) ) ), array( 'option_name' => 'active_plugins' ) );
			}
		}
		// Rewrite rules are rebuilt on the next visit, with this site's addresses.
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'rewrite_rules' ) );
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'exero_bkr_restored' ) );
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => 'exero_bkr_restored',
				'option_value' => wp_json_encode(
					array(
						'time'   => time(),
						'source' => $this->state['source'],
						'report' => $this->report(),
					)
				),
				'autoload'     => 'no',
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_flush();
	}

	/**
	 * Deletes everything temporary. After a successful restore the backup
	 * file is deleted too; after a cancel it stays, to try again.
	 *
	 * @param bool  $success  Whether the restore finished.
	 * @param float $deadline Moment (microtime) to stop at, or 0 for no limit.
	 * @return bool False when the time ran out before finishing.
	 */
	private function cleanup( $success, $deadline = 0.0 ) {
		if ( $success ) {
			$file = Exero_BKR_Storage::path( $this->state['archive'] );
			if ( $file ) {
				wp_delete_file( $file );
			}
		}
		if ( ! Exero_BKR_Storage::delete_tree( self::staging_dir( $this->state ), $deadline ) || ! Exero_BKR_Storage::delete_tree( self::old_dir( $this->state ), $deadline ) ) {
			return false;
		}
		wp_delete_file( self::list_file( $this->state ) );
		wp_delete_file( self::extras_file( $this->state ) );
		wp_delete_file( self::state_file() );
		return true;
	}

	/**
	 * Finishes deleting the temporary files of a restore that already
	 * completed, and removes leftovers of restores that were cut off long ago.
	 * It never touches a restore that is in progress or waiting for an answer.
	 *
	 * @param float $seconds Seconds it may work.
	 * @return bool False when there is still something left to delete.
	 */
	public static function tidy( $seconds = 3.0 ) {
		$state = self::load_state();
		if ( $state && 'clean' !== $state['step'] ) {
			return true;
		}
		$deadline = microtime( true ) + $seconds;
		if ( $state ) {
			$restore        = new self();
			$restore->state = $state;
			if ( $restore->cleanup( true, $deadline ) ) {
				return true;
			}
			// Something cannot be deleted (permissions?): it must not block new restores for ever.
			if ( (int) $state['updated'] < time() - HOUR_IN_SECONDS ) {
				wp_delete_file( self::state_file() );
				return true;
			}
			return false;
		}
		$dir = Exero_BKR_Storage::dir();
		if ( ! is_dir( $dir ) ) {
			return true;
		}
		foreach ( (array) scandir( $dir ) as $name ) {
			if ( ! preg_match( '/^\.(staging|replaced)-[0-9a-f]+(\.list|\.extras)?$/', (string) $name ) ) {
				continue;
			}
			$item = $dir . '/' . $name;
			if ( (int) filemtime( $item ) > time() - HOUR_IN_SECONDS ) {
				continue;
			}
			if ( ! is_dir( $item ) ) {
				wp_delete_file( $item );
			} elseif ( ! Exero_BKR_Storage::delete_tree( $item, $deadline ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * On any dashboard page: goes on deleting the temporary files of a restore
	 * that already completed. Does nothing (one file check) the rest of the time.
	 */
	public static function tidy_on_admin() {
		if ( is_file( self::state_file() ) ) {
			self::tidy( 3.0 );
		}
	}

	/**
	 * Cancels: puts files back, drops the temporary tables and cleans up.
	 */
	private function rollback() {
		global $wpdb;
		$wpdb->suppress_errors( true );
		if ( in_array( $this->state['step'], array( 'sweep', 'move', 'swap' ), true ) ) {
			$this->undo_move();
			$this->undo_sweep();
		}
		self::remove_guard();
		self::drop_temporary( $this->state['tmp_prefix'] );
		$this->cleanup( false );
	}

	/**
	 * Stops a restore because of an error and leaves the site as it was.
	 *
	 * @param string $message Message.
	 */
	private function abort( $message ) {
		if ( in_array( $this->state['step'], array( 'done', 'clean' ), true ) ) {
			return;
		}
		$this->rollback();
		$this->state['step']    = 'failed';
		$this->state['message'] = $message;
	}

	/**
	 * Restore left unfinished (for the panel), or null.
	 *
	 * @return array|null
	 */
	public static function pending() {
		$state = self::load_state();
		if ( ! $state || in_array( $state['step'], array( 'done', 'clean', 'failed' ), true ) ) {
			return null;
		}
		return array(
			'archive' => $state['archive'],
			'updated' => (int) $state['updated'],
			'step'    => $state['step'],
		);
	}
}

/**
 * Error that stops a restore.
 */
class Exero_BKR_Abort extends Exception {
}
