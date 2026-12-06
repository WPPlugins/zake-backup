<?php
/**
 * Interface d'administration + endpoints AJAX.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Zake_Backup_Admin {

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_ajax_zake_backup_start', array( $this, 'ajax_start' ) );
		add_action( 'wp_ajax_zake_backup_db', array( $this, 'ajax_db' ) );
		add_action( 'wp_ajax_zake_backup_scan', array( $this, 'ajax_scan' ) );
		add_action( 'wp_ajax_zake_backup_zip', array( $this, 'ajax_zip' ) );
		add_action( 'wp_ajax_zake_backup_delete', array( $this, 'ajax_delete' ) );
		add_action( 'wp_ajax_zake_backup_download', array( $this, 'ajax_download' ) );
	}

	public function menu() {
		add_management_page(
			'Zake Backup',
			'Zake Backup',
			'manage_options',
			'zake-backup',
			array( $this, 'render_page' )
		);
	}

	public function assets( $hook ) {
		if ( 'tools_page_zake-backup' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'zake-backup', ZAKE_BACKUP_URL . 'assets/admin.css', array(), ZAKE_BACKUP_VERSION );
		wp_enqueue_script( 'zake-backup', ZAKE_BACKUP_URL . 'assets/admin.js', array( 'jquery' ), ZAKE_BACKUP_VERSION, true );
		wp_localize_script( 'zake-backup', 'ZakeBackup', array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'zake_backup_nonce' ),
			'i18n'  => array(
				'initializing'   => __( 'Initializing…', 'zake-backup' ),
				'error'          => __( 'Error: ', 'zake-backup' ),
				'retry'          => __( 'Retry', 'zake-backup' ),
				'db_done'        => __( 'Database exported. Scanning files…', 'zake-backup' ),
				'network_error'  => __( 'Network error', 'zake-backup' ),
				'in_progress'    => __( 'Backup in progress…', 'zake-backup' ),
				'start_error'    => __( 'Could not start backup', 'zake-backup' ),
				'confirm_delete' => __( 'Permanently delete this backup?', 'zake-backup' ),
				'exporting'      => __( 'Exporting database…', 'zake-backup' ),
				'compressing'    => __( 'Compressing files…', 'zake-backup' ),
				'done'           => __( 'Done!', 'zake-backup' ),
			),
		) );
	}

	private function check() {
		check_ajax_referer( 'zake_backup_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied', 'zake-backup' ), 403 );
		}
	}

	/**
	 * Téléchargement d'un backup via admin-ajax : le dossier est protégé
	 * par .htaccess, le lien direct serait bloqué même pour l'admin.
	 */
	public function ajax_download() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'zake_backup_dl', '_wpnonce', false ) ) {
			wp_die( 'Forbidden', 403 );
		}
		$file = sanitize_file_name( isset( $_GET['file'] ) ? wp_unslash( $_GET['file'] ) : '' );
		$path = Zake_Backup_Core::backup_dir() . '/' . $file;
		if ( ! $file || ! file_exists( $path ) || 'zip' !== pathinfo( $path, PATHINFO_EXTENSION ) ) {
			wp_die( 'Backup introuvable', 404 );
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $file . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		set_time_limit( 0 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming requis pour télécharger une archive volumineuse sans saturer la mémoire.
		$fp = fopen( $path, 'rb' );
		if ( ! $fp ) {
			wp_die( 'Backup illisible', 500 );
		}
		while ( ! feof( $fp ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.Security.EscapeOutput.OutputNotEscaped -- Flux binaire d'une archive ZIP, pas du HTML.
			echo fread( $fp, 1024 * 1024 );
			flush();
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming téléchargement.
		fclose( $fp );
		exit;
	}

	public function ajax_start() {
		$this->check();
		wp_send_json_success( Zake_Backup_Core::start_job() );
	}

	public function ajax_db() {
		$this->check();
		$result = Zake_Backup_Core::dump_db_step( sanitize_file_name( $_POST['job_id'] ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}
		wp_send_json_success( $result );
	}

	public function ajax_scan() {
		$this->check();
		$result = Zake_Backup_Core::scan_files_step( sanitize_file_name( $_POST['job_id'] ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}
		wp_send_json_success( $result );
	}

	public function ajax_zip() {
		$this->check();
		$result = Zake_Backup_Core::zip_files_step( sanitize_file_name( $_POST['job_id'] ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}
		wp_send_json_success( $result );
	}

	public function ajax_delete() {
		$this->check();
		Zake_Backup_Core::delete_backup( sanitize_file_name( $_POST['file'] ) );
		wp_send_json_success();
	}

	public function render_page() {
		$backups = Zake_Backup_Core::list_backups();
		$is_pro  = Zake_Backup_Core::is_pro();
		?>
		<div class="wrap zake-backup">
			<h1>Zake Backup <?php echo $is_pro ? '<span class="zake-badge">PRO</span>' : ''; ?></h1>

			<div class="zake-card">
				<h2><?php esc_html_e( 'Create a backup', 'zake-backup' ); ?></h2>
				<p><?php esc_html_e( 'Full backup: WordPress files + database, in a downloadable ZIP archive.', 'zake-backup' ); ?></p>
				<button id="zake-start" class="button button-primary button-hero"><?php esc_html_e( 'Start backup', 'zake-backup' ); ?></button>
				<div id="zake-progress" style="display:none;">
					<div class="zake-bar"><div id="zake-bar-fill"></div></div>
					<p id="zake-status"><?php esc_html_e( 'Initializing…', 'zake-backup' ); ?></p>
				</div>
			</div>

			<?php if ( ! $is_pro ) : ?>
			<div class="zake-card zake-upsell">
				<h2><?php esc_html_e( 'Upgrade to Zake Backup Pro', 'zake-backup' ); ?></h2>
				<ul>
					<li>✔ <?php esc_html_e( 'Migration to a new domain / host (automatic URL replacement)', 'zake-backup' ); ?></li>
					<li>✔ <?php esc_html_e( 'One-click restore + standalone restore.php script', 'zake-backup' ); ?></li>
					<li>✔ <?php esc_html_e( 'Scheduled backups (daily / weekly)', 'zake-backup' ); ?></li>
					<li>✔ <?php esc_html_e( 'S3 cloud upload (Amazon, Backblaze, Wasabi…)', 'zake-backup' ); ?></li>
					<li>✔ <?php esc_html_e( 'Configurable exclusions + multisite support', 'zake-backup' ); ?></li>
				</ul>
				<a class="button button-primary" href="https://zake.pro/zake-backup-pro" target="_blank"><?php esc_html_e( 'Buy — one-time payment', 'zake-backup' ); ?></a>
			</div>
			<?php endif; ?>

			<div class="zake-card">
				<h2><?php esc_html_e( 'Existing backups', 'zake-backup' ); ?></h2>
				<?php if ( empty( $backups ) ) : ?>
					<p><?php esc_html_e( 'No backups yet.', 'zake-backup' ); ?></p>
				<?php else : ?>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'File', 'zake-backup' ); ?></th><th><?php esc_html_e( 'Date', 'zake-backup' ); ?></th><th><?php esc_html_e( 'Size', 'zake-backup' ); ?></th><th><?php esc_html_e( 'Actions', 'zake-backup' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $backups as $b ) : ?>
						<tr>
							<td><code><?php echo esc_html( $b['file'] ); ?></code></td>
							<td><?php echo esc_html( $b['date'] ); ?></td>
							<td><?php echo esc_html( $b['size'] ); ?></td>
							<td>
								<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=zake_backup_download&file=' . rawurlencode( $b['file'] ) ), 'zake_backup_dl' ) ); ?>"><?php esc_html_e( 'Download', 'zake-backup' ); ?></a>
								<button class="button zake-delete" data-file="<?php echo esc_attr( $b['file'] ); ?>"><?php esc_html_e( 'Delete', 'zake-backup' ); ?></button>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
