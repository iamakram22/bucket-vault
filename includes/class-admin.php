<?php
/**
 * Admin menu, settings screen, backups list, logs and restore panel.
 *
 * @package BucketVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI and AJAX endpoints.
 */
final class Bucket_Vault_Admin {

	const PAGE      = 'bucket-vault';
	const CACHE_TTL = 300;

	/**
	 * Wire up hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_bucket_vault_download_local', array( $this, 'download_local' ) );
		add_action( 'admin_post_bucket_vault_delete_log', array( $this, 'delete_log' ) );

		$actions = array(
			'test_connection' => 'ajax_test_connection',
			'backup_now'      => 'ajax_backup_now',
			'status'          => 'ajax_status',
			'list_backups'    => 'ajax_list_backups',
			'upload_backup'   => 'ajax_upload_backup',
			'delete_backup'   => 'ajax_delete_backup',
			'restore_start'   => 'ajax_restore_start',
			'restore_state'   => 'ajax_restore_state',
		);
		foreach ( $actions as $action => $method ) {
			add_action( 'wp_ajax_bucket_vault_' . $action, array( $this, $method ) );
		}
		add_action( 'wp_ajax_bucket_vault_restore_step', array( $this, 'ajax_restore_step' ) );
		add_action( 'wp_ajax_nopriv_bucket_vault_restore_step', array( $this, 'ajax_restore_step' ) );
	}

	/**
	 * Menu entry.
	 */
	public function menu() {
		add_menu_page(
			'BucketVault',
			'BucketVault',
			'manage_options',
			self::PAGE,
			array( $this, 'render' ),
			'dashicons-cloud',
			80
		);
	}

	/**
	 * Assets for our page only.
	 *
	 * @param string $hook Current admin page.
	 */
	public function assets( $hook ) {
		if ( 'toplevel_page_' . self::PAGE !== $hook ) {
			return;
		}
		$css_file = BUCKET_VAULT_DIR . 'assets/admin.css';
		$js_file  = BUCKET_VAULT_DIR . 'assets/admin.js';
		$css_ver  = BUCKET_VAULT_VERSION . ( file_exists( $css_file ) ? '.' . filemtime( $css_file ) : '' );
		$js_ver   = BUCKET_VAULT_VERSION . ( file_exists( $js_file ) ? '.' . filemtime( $js_file ) : '' );
		wp_enqueue_style( 'bucket-vault-admin', BUCKET_VAULT_URL . 'assets/admin.css', array(), $css_ver );
		wp_enqueue_script( 'bucket-vault-admin', BUCKET_VAULT_URL . 'assets/admin.js', array(), $js_ver, true );
		wp_localize_script(
			'bucket-vault-admin',
			'bucketVault',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'bucket_vault_ajax' ),
			)
		);
	}

	/**
	 * Register the settings option.
	 */
	public function register_settings() {
		register_setting(
			'bucket_vault',
			Bucket_Vault_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'Bucket_Vault_Settings', 'sanitize' ),
				'default'           => Bucket_Vault_Settings::defaults(),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Page rendering
	 * ------------------------------------------------------------------ */

	/**
	 * Render the admin page.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'backups';
		$tab = in_array( $tab, array( 'backups', 'logs', 'settings' ), true ) ? $tab : 'backups';

		$tabs = array(
			'backups'  => __( 'Backups', 'bucket-vault' ),
			'logs'     => __( 'Logs', 'bucket-vault' ),
			'settings' => __( 'Settings', 'bucket-vault' ),
		);
		?>
		<div class="wrap bv-wrap">
			<header class="bv-header">
				<div class="bv-logo" aria-hidden="true">
					<svg width="26" height="26" viewBox="0 0 24 24" fill="none"><path d="M7 18h10a4 4 0 0 0 .6-7.95A6 6 0 0 0 6.1 9.1 4.5 4.5 0 0 0 7 18Z" stroke="currentColor" stroke-width="1.8"/><path d="M12 10.5v5m0 0-2-2m2 2 2-2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
				</div>
				<div class="bv-heading">
					<h1>BucketVault</h1>
					<p><?php esc_html_e( 'Backups and restores for Cloudflare R2 & S3-compatible storage', 'bucket-vault' ); ?></p>
				</div>
			</header>

			<nav class="bv-tabs" aria-label="<?php esc_attr_e( 'BucketVault sections', 'bucket-vault' ); ?>">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a class="bv-tab <?php echo $tab === $slug ? 'is-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . ( 'backups' === $slug ? '' : '&tab=' . $slug ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php
			if ( 'settings' === $tab ) {
				$this->render_settings();
			} elseif ( 'logs' === $tab ) {
				$this->render_logs();
			} else {
				$this->render_backups();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Backups screen.
	 */
	private function render_backups() {
		$state        = $this->current_state();
		$restore      = Bucket_Vault_Restore_Job::load_state();
		$configured   = Bucket_Vault_Settings::is_configured();
		$has_settings = Bucket_Vault_Settings::has_stored_credentials();
		$status       = is_array( $state ) && ! empty( $state['status'] ) ? $state['status'] : 'idle';
		$pill_class   = 'bv-pill-idle';
		if ( 'success' === $status ) {
			$pill_class = 'bv-pill-ok';
		} elseif ( 'failed' === $status ) {
			$pill_class = 'bv-pill-err';
		} elseif ( 'running' === $status ) {
			$pill_class = 'bv-pill-run';
		}
		?>
		<div class="bv-grid">
			<section class="bv-card">
				<div class="bv-card-head">
					<h2><?php esc_html_e( 'Backup status', 'bucket-vault' ); ?></h2>
					<span class="bv-pill <?php echo esc_attr( $pill_class ); ?>" id="bv-status-pill"><?php echo esc_html( $status ); ?></span>
				</div>
				<p class="bv-status-text" id="bv-status"><?php echo esc_html( $this->describe_state( $state ) ); ?></p>
				<p class="bv-status-meta" id="bv-status-meta"><?php echo esc_html( $this->state_meta_text( $state ) ); ?></p>
				<div class="bv-row-actions">
					<button type="button" class="button button-primary" id="bv-backup-now"><?php esc_html_e( 'Backup now', 'bucket-vault' ); ?></button>
					<?php if ( is_array( $state ) && ! empty( $state['log_file'] ) ) : ?>
						<a class="bv-link" id="bv-view-log" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&tab=logs&log=' . rawurlencode( $state['log_file'] ) ) ); ?>"><?php esc_html_e( 'View last log', 'bucket-vault' ); ?></a>
					<?php endif; ?>
				</div>
			</section>

			<section class="bv-card">
				<div class="bv-card-head">
					<h2><?php esc_html_e( 'Storage', 'bucket-vault' ); ?></h2>
					<span class="bv-pill <?php echo $configured ? 'bv-pill-ok' : 'bv-pill-idle'; ?>"><?php echo $configured ? esc_html__( 'connected', 'bucket-vault' ) : esc_html__( 'not configured', 'bucket-vault' ); ?></span>
				</div>
				<?php if ( $configured ) : ?>
					<p class="bv-kv"><span><?php esc_html_e( 'Bucket', 'bucket-vault' ); ?></span><code><?php echo esc_html( Bucket_Vault_Settings::get( 'bucket' ) ); ?></code></p>
					<p class="bv-kv"><span><?php esc_html_e( 'Endpoint', 'bucket-vault' ); ?></span><code><?php echo esc_html( Bucket_Vault_Settings::endpoint() ); ?></code></p>
				<?php else : ?>
					<p class="bv-muted">
						<?php
						echo $has_settings
							? esc_html__( 'Credentials are saved but cannot be read (salts changed?). Fix them in Settings.', 'bucket-vault' )
							: esc_html__( 'Backups stay on this server until you add storage credentials.', 'bucket-vault' );
						?>
					</p>
				<?php endif; ?>
				<p><a class="bv-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&tab=settings' ) ); ?>"><?php esc_html_e( 'Manage storage settings →', 'bucket-vault' ); ?></a></p>
			</section>
		</div>

		<?php if ( $restore && 'done' !== $restore['step'] ) : ?>
			<div class="bv-notice bv-notice-warn" id="bv-resume-notice">
				<div>
					<strong><?php esc_html_e( 'A restore is in progress', 'bucket-vault' ); ?></strong>
					<p><code><?php echo esc_html( $restore['archive'] . ' · ' . $restore['step'] ); ?></code></p>
				</div>
				<div class="bv-row-actions">
					<button type="button" class="button" id="bv-resume-restore"><?php esc_html_e( 'Resume restore', 'bucket-vault' ); ?></button>
					<button type="button" class="button bv-danger" id="bv-cancel-restore"><?php esc_html_e( 'Cancel restore', 'bucket-vault' ); ?></button>
				</div>
			</div>
		<?php endif; ?>

		<section class="bv-card">
			<div class="bv-card-head">
				<h2><?php esc_html_e( 'Backups', 'bucket-vault' ); ?></h2>
				<div class="bv-row-actions">
					<span class="spinner" id="bv-refresh-spinner" hidden></span>
					<button type="button" class="button" id="bv-refresh-backups"><?php esc_html_e( 'Refresh from R2', 'bucket-vault' ); ?></button>
				</div>
			</div>
			<p class="bv-muted" id="bv-cache-note"><?php esc_html_e( 'Local copies live on this server; R2 entries are cached for 5 minutes.', 'bucket-vault' ); ?></p>
			<div class="bv-table-wrap">
				<table class="bv-table" id="bv-backups-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Backup', 'bucket-vault' ); ?></th>
							<th><?php esc_html_e( 'Location', 'bucket-vault' ); ?></th>
							<th><?php esc_html_e( 'Size', 'bucket-vault' ); ?></th>
							<th><?php esc_html_e( 'Date', 'bucket-vault' ); ?></th>
							<th class="bv-col-actions"><?php esc_html_e( 'Actions', 'bucket-vault' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<tr><td colspan="5" class="bv-loading"><span class="spinner is-active"></span> <?php esc_html_e( 'Loading…', 'bucket-vault' ); ?></td></tr>
					</tbody>
				</table>
			</div>
		</section>

		<section class="bv-card" id="bv-restore-panel" hidden>
			<div class="bv-card-head">
				<h2><?php esc_html_e( 'Restore', 'bucket-vault' ); ?> <code id="bv-restore-archive"></code></h2>
				<button type="button" class="button-link" id="bv-restore-close"><?php esc_html_e( 'Close', 'bucket-vault' ); ?></button>
			</div>

			<div id="bv-restore-options">
				<p class="bv-warning"><strong><?php esc_html_e( 'This overwrites your site with the backup contents.', 'bucket-vault' ); ?></strong> <?php esc_html_e( 'Take a safety backup first unless you have one.', 'bucket-vault' ); ?></p>
				<div class="bv-check-grid">
					<label><input type="checkbox" id="bv-opt-db" checked> <?php esc_html_e( 'Restore the database', 'bucket-vault' ); ?></label>
					<label><input type="checkbox" id="bv-opt-files" checked> <?php esc_html_e( 'Restore files (wp-content + extra paths)', 'bucket-vault' ); ?></label>
					<label><input type="checkbox" id="bv-opt-safety" checked> <?php esc_html_e( 'Take a safety backup of the current site first', 'bucket-vault' ); ?></label>
					<label><input type="checkbox" id="bv-opt-prefix" checked> <?php esc_html_e( 'Update the table prefix in wp-config if it differs', 'bucket-vault' ); ?></label>
					<label><input type="checkbox" id="bv-opt-drop"> <?php esc_html_e( 'Drop the previous tables after importing (destructive)', 'bucket-vault' ); ?></label>
				</div>
				<p><button type="button" class="button button-primary" id="bv-restore-start"><?php esc_html_e( 'Start restore', 'bucket-vault' ); ?></button></p>
			</div>

			<div id="bv-restore-confirm" hidden>
				<h3><?php esc_html_e( 'Review before restoring', 'bucket-vault' ); ?></h3>
				<table class="bv-table bv-diff-table"><tbody id="bv-diff"></tbody></table>
				<p class="bv-field">
					<label for="bv-pairs"><strong><?php esc_html_e( 'Search and replace', 'bucket-vault' ); ?></strong> <span class="bv-muted"><?php esc_html_e( 'one pair per line: old => new', 'bucket-vault' ); ?></span></label>
					<textarea id="bv-pairs" rows="5" class="large-text code"></textarea>
				</p>
				<p>
					<button type="button" class="button button-primary" id="bv-confirm-restore"><?php esc_html_e( 'Restore now', 'bucket-vault' ); ?></button>
					<button type="button" class="button" id="bv-restore-cancel"><?php esc_html_e( 'Cancel', 'bucket-vault' ); ?></button>
				</p>
			</div>

			<div id="bv-restore-progress" hidden>
				<p class="bv-progress-line"><span class="spinner is-active"></span> <span id="bv-restore-step">…</span></p>
				<pre id="bv-restore-log" class="bv-log"></pre>
				<p id="bv-restore-done" hidden>
					<a class="button button-primary" href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( 'Go to login', 'bucket-vault' ); ?></a>
					<span class="bv-muted"><?php esc_html_e( 'Log in with the restored site’s admin credentials.', 'bucket-vault' ); ?></span>
				</p>
				<p id="bv-restore-actions">
					<button type="button" class="button" id="bv-restore-hide"><?php esc_html_e( 'Hide', 'bucket-vault' ); ?></button>
				</p>
			</div>
		</section>
		<?php
	}

	/**
	 * Logs screen.
	 */
	private function render_logs() {
		$view = isset( $_GET['log'] ) ? sanitize_file_name( rawurldecode( wp_unslash( $_GET['log'] ) ) ) : '';
		if ( '' !== $view ) {
			$content = Bucket_Vault_Logger::read( $view );
			?>
			<section class="bv-card">
				<div class="bv-card-head">
					<h2><?php esc_html_e( 'Log', 'bucket-vault' ); ?> <code><?php echo esc_html( $view ); ?></code></h2>
					<a class="bv-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&tab=logs' ) ); ?>">← <?php esc_html_e( 'All logs', 'bucket-vault' ); ?></a>
				</div>
				<?php if ( is_wp_error( $content ) ) : ?>
					<div class="bv-notice bv-notice-err"><?php echo esc_html( $content->get_error_message() ); ?></div>
				<?php else : ?>
					<pre class="bv-log bv-log-full"><?php echo esc_html( $content ); ?></pre>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-confirm="<?php esc_attr_e( 'Delete this log?', 'bucket-vault' ); ?>">
						<input type="hidden" name="action" value="bucket_vault_delete_log">
						<input type="hidden" name="log" value="<?php echo esc_attr( $view ); ?>">
						<?php wp_nonce_field( 'bucket_vault_delete_log' ); ?>
						<button class="button bv-danger"><?php esc_html_e( 'Delete log', 'bucket-vault' ); ?></button>
					</form>
				<?php endif; ?>
			</section>
			<?php
			return;
		}

		$logs = Bucket_Vault_Logger::list_logs();
		?>
		<section class="bv-card">
			<div class="bv-card-head">
				<h2><?php esc_html_e( 'Logs', 'bucket-vault' ); ?></h2>
				<span class="bv-muted"><?php esc_html_e( 'One file per backup, restore or upload run.', 'bucket-vault' ); ?></span>
			</div>
			<?php if ( empty( $logs ) ) : ?>
				<div class="bv-empty">
					<span class="dashicons dashicons-media-text" aria-hidden="true"></span>
					<p><?php esc_html_e( 'No logs yet. Run a backup to see one here.', 'bucket-vault' ); ?></p>
				</div>
			<?php else : ?>
				<div class="bv-table-wrap">
					<table class="bv-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Type', 'bucket-vault' ); ?></th>
								<th><?php esc_html_e( 'File', 'bucket-vault' ); ?></th>
								<th><?php esc_html_e( 'Size', 'bucket-vault' ); ?></th>
								<th><?php esc_html_e( 'Date', 'bucket-vault' ); ?></th>
								<th class="bv-col-actions"><?php esc_html_e( 'Actions', 'bucket-vault' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $logs as $log ) : ?>
							<tr>
								<td><span class="bv-badge bv-badge-<?php echo esc_attr( $log['type'] ); ?>"><?php echo esc_html( $log['type'] ); ?></span></td>
								<td><code><?php echo esc_html( $log['name'] ); ?></code></td>
								<td><?php echo esc_html( size_format( $log['size'] ) ); ?></td>
								<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $log['mtime'] ) ); ?></td>
								<td class="bv-col-actions">
									<a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&tab=logs&log=' . rawurlencode( $log['name'] ) ) ); ?>"><?php esc_html_e( 'View', 'bucket-vault' ); ?></a>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bv-inline-form" data-confirm="<?php esc_attr_e( 'Delete this log?', 'bucket-vault' ); ?>">
										<input type="hidden" name="action" value="bucket_vault_delete_log">
										<input type="hidden" name="log" value="<?php echo esc_attr( $log['name'] ); ?>">
										<?php wp_nonce_field( 'bucket_vault_delete_log' ); ?>
										<button class="button button-small bv-danger"><?php esc_html_e( 'Delete', 'bucket-vault' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Settings screen.
	 */
	private function render_settings() {
		$s             = Bucket_Vault_Settings::get_all();
		$cred          = Bucket_Vault_Settings::credentials();
		$undecryptable = Bucket_Vault_Settings::has_stored_credentials() && ( false === $cred['access_key'] || false === $cred['secret_key'] );
		$name          = Bucket_Vault_Settings::OPTION;
		?>
		<?php settings_errors(); ?>
		<form method="post" action="options.php">
			<?php settings_fields( 'bucket_vault' ); ?>

			<section class="bv-card">
				<h2><?php esc_html_e( 'Connection', 'bucket-vault' ); ?></h2>
				<div class="bv-fields">
					<div class="bv-field">
						<label for="bv-provider"><?php esc_html_e( 'Provider', 'bucket-vault' ); ?></label>
						<select id="bv-provider" name="<?php echo esc_attr( $name ); ?>[provider]">
							<option value="r2" <?php selected( $s['provider'], 'r2' ); ?>><?php esc_html_e( 'Cloudflare R2', 'bucket-vault' ); ?></option>
							<option value="s3" <?php selected( $s['provider'], 's3' ); ?>><?php esc_html_e( 'S3-compatible', 'bucket-vault' ); ?></option>
						</select>
					</div>
					<div class="bv-field" id="bv-r2-fields">
						<label for="bv-account-id"><?php esc_html_e( 'R2 Account ID', 'bucket-vault' ); ?></label>
						<input type="text" id="bv-account-id" name="<?php echo esc_attr( $name ); ?>[account_id]" value="<?php echo esc_attr( $s['account_id'] ); ?>" autocomplete="off">
					</div>
					<div class="bv-field" id="bv-s3-fields">
						<label for="bv-endpoint"><?php esc_html_e( 'Endpoint URL', 'bucket-vault' ); ?></label>
						<input type="url" id="bv-endpoint" name="<?php echo esc_attr( $name ); ?>[endpoint]" value="<?php echo esc_attr( $s['endpoint'] ); ?>" placeholder="https://s3.example.com">
					</div>
					<div class="bv-field">
						<label for="bv-region"><?php esc_html_e( 'Region', 'bucket-vault' ); ?></label>
						<input type="text" id="bv-region" name="<?php echo esc_attr( $name ); ?>[region]" value="<?php echo esc_attr( $s['region'] ); ?>" placeholder="auto">
						<p class="bv-muted"><?php esc_html_e( 'Use "auto" for R2.', 'bucket-vault' ); ?></p>
					</div>
					<div class="bv-field">
						<label for="bv-bucket"><?php esc_html_e( 'Bucket', 'bucket-vault' ); ?></label>
						<input type="text" id="bv-bucket" name="<?php echo esc_attr( $name ); ?>[bucket]" value="<?php echo esc_attr( $s['bucket'] ); ?>">
					</div>
					<div class="bv-field">
						<label for="bv-prefix"><?php esc_html_e( 'Path prefix', 'bucket-vault' ); ?></label>
						<input type="text" id="bv-prefix" name="<?php echo esc_attr( $name ); ?>[prefix]" value="<?php echo esc_attr( $s['prefix'] ); ?>" placeholder="bucket-vault/">
					</div>
				</div>
			</section>

			<section class="bv-card">
				<h2><?php esc_html_e( 'Credentials', 'bucket-vault' ); ?></h2>
				<div class="bv-fields">
					<div class="bv-field">
						<label for="bv-access-key"><?php esc_html_e( 'Access Key ID', 'bucket-vault' ); ?></label>
						<input type="password" id="bv-access-key" name="<?php echo esc_attr( $name ); ?>[access_key]" value="" autocomplete="new-password" placeholder="<?php echo $s['access_key'] ? esc_attr__( '•••••••• saved (leave blank to keep)', 'bucket-vault' ) : ''; ?>">
					</div>
					<div class="bv-field">
						<label for="bv-secret-key"><?php esc_html_e( 'Secret Access Key', 'bucket-vault' ); ?></label>
						<input type="password" id="bv-secret-key" name="<?php echo esc_attr( $name ); ?>[secret_key]" value="" autocomplete="new-password" placeholder="<?php echo $s['secret_key'] ? esc_attr__( '•••••••• saved (leave blank to keep)', 'bucket-vault' ) : ''; ?>">
						<p class="bv-muted"><?php esc_html_e( 'Encrypted with AES-256-GCM before being stored in the database.', 'bucket-vault' ); ?></p>
					</div>
				</div>
				<?php if ( $undecryptable ) : ?>
					<div class="bv-notice bv-notice-err"><?php esc_html_e( 'The saved credentials cannot be decrypted (the site salts probably changed). Re-enter the Access Key ID and Secret Access Key.', 'bucket-vault' ); ?></div>
				<?php endif; ?>
				<?php if ( ! Bucket_Vault_Crypto::is_available() ) : ?>
					<div class="bv-notice bv-notice-err"><?php esc_html_e( 'OpenSSL AES-256-GCM is unavailable; credentials cannot be stored securely.', 'bucket-vault' ); ?></div>
				<?php endif; ?>
				<?php if ( ! Bucket_Vault_Archive::is_available() ) : ?>
					<div class="bv-notice bv-notice-err"><?php esc_html_e( 'The PHP zip extension is missing; backups are disabled.', 'bucket-vault' ); ?></div>
				<?php endif; ?>
			</section>

			<section class="bv-card">
				<h2><?php esc_html_e( 'Retention', 'bucket-vault' ); ?></h2>
				<div class="bv-fields">
					<div class="bv-field">
						<label for="bv-remote-retention"><?php esc_html_e( 'Remote backups to keep', 'bucket-vault' ); ?></label>
						<input type="number" min="1" id="bv-remote-retention" name="<?php echo esc_attr( $name ); ?>[remote_retention]" value="<?php echo esc_attr( $s['remote_retention'] ); ?>" class="small-text">
					</div>
					<div class="bv-field">
						<label for="bv-local-mode"><?php esc_html_e( 'Local copies', 'bucket-vault' ); ?></label>
						<div class="bv-inline">
							<select id="bv-local-mode" name="<?php echo esc_attr( $name ); ?>[local_retention_mode]">
								<option value="keep_n" <?php selected( $s['local_retention_mode'], 'keep_n' ); ?>><?php esc_html_e( 'Keep the latest N', 'bucket-vault' ); ?></option>
								<option value="keep_all" <?php selected( $s['local_retention_mode'], 'keep_all' ); ?>><?php esc_html_e( 'Keep all (delete manually)', 'bucket-vault' ); ?></option>
								<option value="delete_after_upload" <?php selected( $s['local_retention_mode'], 'delete_after_upload' ); ?>><?php esc_html_e( 'Delete after successful upload', 'bucket-vault' ); ?></option>
							</select>
							<input type="number" min="1" id="bv-local-count" name="<?php echo esc_attr( $name ); ?>[local_retention_count]" value="<?php echo esc_attr( $s['local_retention_count'] ); ?>" class="small-text">
						</div>
						<p class="bv-muted"><?php esc_html_e( 'Stored in wp-content/bucket-vault-backups. Restores use the local copy when present.', 'bucket-vault' ); ?></p>
					</div>
				</div>
			</section>

			<section class="bv-card">
				<h2><?php esc_html_e( 'Schedule & files', 'bucket-vault' ); ?></h2>
				<div class="bv-fields">
					<div class="bv-field">
						<label for="bv-schedule"><?php esc_html_e( 'Schedule', 'bucket-vault' ); ?></label>
						<select id="bv-schedule" name="<?php echo esc_attr( $name ); ?>[schedule]">
							<option value="off" <?php selected( $s['schedule'], 'off' ); ?>><?php esc_html_e( 'Off', 'bucket-vault' ); ?></option>
							<option value="daily" <?php selected( $s['schedule'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'bucket-vault' ); ?></option>
							<option value="twicedaily" <?php selected( $s['schedule'], 'twicedaily' ); ?>><?php esc_html_e( 'Twice daily', 'bucket-vault' ); ?></option>
							<option value="weekly" <?php selected( $s['schedule'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'bucket-vault' ); ?></option>
						</select>
						<p class="bv-muted"><?php esc_html_e( 'WP-Cron needs site traffic, or a real cron job hitting wp-cron.php.', 'bucket-vault' ); ?></p>
					</div>
					<div class="bv-field bv-field-wide">
						<label for="bv-extra-paths"><?php esc_html_e( 'Extra paths to back up', 'bucket-vault' ); ?></label>
						<textarea id="bv-extra-paths" rows="4" class="code" name="<?php echo esc_attr( $name ); ?>[extra_paths]" placeholder="my-plugin-data&#10;private-uploads"><?php echo esc_textarea( $s['extra_paths'] ); ?></textarea>
						<p class="bv-muted"><?php esc_html_e( 'One path per line, relative to the WordPress root. wp-content is included already.', 'bucket-vault' ); ?></p>
					</div>
				</div>
			</section>

			<div class="bv-save-row">
				<?php submit_button( __( 'Save changes', 'bucket-vault' ), 'primary', 'submit', false ); ?>
				<button type="button" class="button" id="bv-test-connection"><?php esc_html_e( 'Test connection', 'bucket-vault' ); ?></button>
				<span id="bv-test-result" class="bv-inline-result"></span>
			</div>
		</form>
		<?php
	}

	/**
	 * Human readable state message.
	 *
	 * @param array $state State.
	 * @return string
	 */
	private function describe_state( $state ) {
		if ( ! is_array( $state ) || empty( $state['status'] ) ) {
			return __( 'No backup has run yet.', 'bucket-vault' );
		}
		return (string) ( $state['message'] ?? ucfirst( $state['status'] ) );
	}

	/**
	 * Secondary state line: date · file · size.
	 *
	 * @param array $state State.
	 * @return string
	 */
	private function state_meta_text( $state ) {
		if ( ! is_array( $state ) ) {
			return '';
		}
		$parts = array();
		if ( ! empty( $state['finished_at'] ) ) {
			$parts[] = wp_date( 'Y-m-d H:i:s', (int) $state['finished_at'] );
		}
		if ( ! empty( $state['filename'] ) ) {
			$parts[] = $state['filename'];
		}
		if ( ! empty( $state['size'] ) ) {
			$parts[] = size_format( (int) $state['size'] );
		}
		return implode( ' · ', $parts );
	}

	/* ---------------------------------------------------------------------
	 * AJAX
	 * ------------------------------------------------------------------ */

	/**
	 * Shared AJAX guard.
	 */
	private function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'bucket-vault' ) ), 403 );
		}
		check_ajax_referer( 'bucket_vault_ajax', 'nonce' );
	}

	/**
	 * Transient key for the remote listing.
	 *
	 * @return string
	 */
	private function remote_cache_key() {
		return 'bucket_vault_remote_' . md5( Bucket_Vault_Settings::endpoint() . '|' . Bucket_Vault_Settings::get( 'bucket' ) . '|' . Bucket_Vault_Settings::get( 'prefix' ) );
	}

	/**
	 * Remote object listing, cached unless refreshed.
	 *
	 * @param bool $refresh Force a fetch.
	 * @return array{items: array, warning: string, fetched_at: int}
	 */
	private function remote_objects( $refresh = false ) {
		$cache_key = $this->remote_cache_key();
		if ( ! $refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$out   = array(
			'items'      => array(),
			'warning'    => '',
			'fetched_at' => 0,
		);
		$client = Bucket_Vault_Settings::client();
		if ( is_wp_error( $client ) ) {
			$out['warning'] = $client->get_error_message();
			return $out;
		}
		foreach ( array( Bucket_Vault_Settings::get( 'prefix' ), 'safety/' ) as $prefix ) {
			$objects = $client->list_objects( $prefix );
			if ( is_wp_error( $objects ) ) {
				$out['warning'] = $objects->get_error_message();
				return $out;
			}
			$out['items'] = array_merge( $out['items'], $objects );
		}
		foreach ( $out['items'] as $index => $object ) {
			$out['items'][ $index ]['download_url'] = $client->presign_get( $object['key'], 900 );
		}
		$out['fetched_at'] = time();
		set_transient( $cache_key, $out, self::CACHE_TTL );
		return $out;
	}

	/**
	 * AJAX: test storage connection.
	 */
	public function ajax_test_connection() {
		$this->guard();
		$client = Bucket_Vault_Settings::client();
		if ( is_wp_error( $client ) ) {
			wp_send_json_error( array( 'message' => $client->get_error_message() ) );
		}
		$result = $client->test();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => __( 'Connected. The bucket is reachable.', 'bucket-vault' ) ) );
	}

	/**
	 * AJAX: run a backup now (synchronously; the browser waits).
	 */
	public function ajax_backup_now() {
		$this->guard();
		$job    = new Bucket_Vault_Backup_Job();
		$result = $job->run( 'manual' );
		delete_transient( $this->remote_cache_key() );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
					'state'   => $this->current_state(),
				)
			);
		}
		wp_send_json_success(
			array(
				'message' => __( 'Backup finished.', 'bucket-vault' ),
				'result'  => $result,
				'state'   => $this->current_state(),
			)
		);
	}

	/**
	 * AJAX: backup state.
	 */
	public function ajax_status() {
		$this->guard();
		$state = $this->current_state();
		wp_send_json_success(
			array(
				'state' => $state,
				'text'  => $this->describe_state( $state ),
				'meta'  => $this->state_meta_text( $state ),
			)
		);
	}

	/**
	 * Backup state, with stale "running" entries marked as interrupted.
	 *
	 * @return array
	 */
	private function current_state() {
		$state = get_option( Bucket_Vault_Backup_Job::STATE_OPTION, array() );
		if ( ! is_array( $state ) ) {
			return array();
		}
		if ( 'running' === ( $state['status'] ?? '' ) && ! empty( $state['started_at'] ) && ( time() - (int) $state['started_at'] ) > Bucket_Vault_Backup_Job::LOCK_TTL ) {
			$state['status']  = 'failed';
			$state['message'] = __( 'The last backup was interrupted.', 'bucket-vault' );
		}
		return $state;
	}

	/**
	 * AJAX: merged local + remote backups (remote cached for 5 minutes).
	 */
	public function ajax_list_backups() {
		$this->guard();
		$refresh = ! empty( $_POST['refresh'] );

		$merged = array();
		foreach ( Bucket_Vault_Local_Store::list_backups() as $item ) {
			$merged[ $item['filename'] ] = array(
				'name'   => $item['filename'],
				'local'  => array(
					'size'  => $item['size'],
					'mtime' => $item['mtime'],
					'url'   => add_query_arg(
						array(
							'action'   => 'bucket_vault_download_local',
							'file'     => rawurlencode( $item['filename'] ),
							'_wpnonce' => wp_create_nonce( 'bucket_vault_download' ),
						),
						admin_url( 'admin-post.php' )
					),
				),
				'remote' => null,
			);
		}

		$remote = $this->remote_objects( $refresh );
		foreach ( $remote['items'] as $object ) {
			$name = basename( $object['key'] );
			if ( ! isset( $merged[ $name ] ) ) {
				$merged[ $name ] = array(
					'name'   => $name,
					'local'  => null,
					'remote' => null,
				);
			}
			$merged[ $name ]['remote'] = array(
				'size'          => $object['size'],
				'last_modified' => $object['last_modified'],
				'key'           => $object['key'],
			);
		}

		$backups = array_values( $merged );
		usort(
			$backups,
			function ( $a, $b ) {
				$ta = $a['local']['mtime'] ?? strtotime( $a['remote']['last_modified'] ?? '' );
				$tb = $b['local']['mtime'] ?? strtotime( $b['remote']['last_modified'] ?? '' );
				return (int) $tb - (int) $ta;
			}
		);

		wp_send_json_success(
			array(
				'backups'           => $backups,
				'warning'           => $remote['warning'],
				'remote_fetched_at' => $remote['fetched_at'],
			)
		);
	}

	/**
	 * AJAX: upload one local backup to R2.
	 */
	public function ajax_upload_backup() {
		$this->guard();
		$name = isset( $_POST['name'] ) ? sanitize_file_name( wp_unslash( $_POST['name'] ) ) : '';
		$path = Bucket_Vault_Local_Store::path( $name );
		if ( ! $path || ! file_exists( $path ) ) {
			wp_send_json_error( array( 'message' => __( 'Local backup not found.', 'bucket-vault' ) ) );
		}
		$client = Bucket_Vault_Settings::client();
		if ( is_wp_error( $client ) ) {
			wp_send_json_error( array( 'message' => $client->get_error_message() ) );
		}
		$key = Bucket_Vault_Settings::backup_key( $name );
		Bucket_Vault_Logger::begin( 'upload', array( 'file' => $name, 'key' => $key ) );
		$result = $client->upload_file( $key, $path );
		if ( is_wp_error( $result ) ) {
			Bucket_Vault_Logger::finish( 'Upload failed: ' . $result->get_error_message() );
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		Bucket_Vault_Logger::finish( 'Uploaded ' . $key . ' (' . size_format( (int) filesize( $path ) ) . ').' );
		delete_transient( $this->remote_cache_key() );
		wp_send_json_success( array( 'message' => __( 'Backup uploaded to R2.', 'bucket-vault' ) ) );
	}

	/**
	 * AJAX: delete a backup (local and/or remote).
	 */
	public function ajax_delete_backup() {
		$this->guard();
		$location = isset( $_POST['location'] ) ? sanitize_key( wp_unslash( $_POST['location'] ) ) : '';
		$name     = isset( $_POST['name'] ) ? sanitize_file_name( wp_unslash( $_POST['name'] ) ) : '';
		if ( '' === $name ) {
			wp_send_json_error( array( 'message' => __( 'Missing backup name.', 'bucket-vault' ) ) );
		}

		if ( 'local' === $location ) {
			if ( ! Bucket_Vault_Local_Store::delete( $name ) ) {
				wp_send_json_error( array( 'message' => __( 'Could not delete the local backup.', 'bucket-vault' ) ) );
			}
			wp_send_json_success( array( 'message' => __( 'Local backup deleted.', 'bucket-vault' ) ) );
		}

		if ( 'remote' === $location ) {
			$key    = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
			$prefix = Bucket_Vault_Settings::get( 'prefix' );
			if ( 0 !== strpos( $key, $prefix ) && 0 !== strpos( $key, 'safety/' ) ) {
				wp_send_json_error( array( 'message' => __( 'Invalid object key.', 'bucket-vault' ) ) );
			}
			$client = Bucket_Vault_Settings::client();
			if ( is_wp_error( $client ) ) {
				wp_send_json_error( array( 'message' => $client->get_error_message() ) );
			}
			$result = $client->delete_object( $key );
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			}
			delete_transient( $this->remote_cache_key() );
			wp_send_json_success( array( 'message' => __( 'Remote backup deleted.', 'bucket-vault' ) ) );
		}

		wp_send_json_error( array( 'message' => __( 'Unknown location.', 'bucket-vault' ) ) );
	}

	/**
	 * AJAX: begin a restore.
	 */
	public function ajax_restore_start() {
		$this->guard();
		$archive = isset( $_POST['archive'] ) ? sanitize_file_name( wp_unslash( $_POST['archive'] ) ) : '';
		$source  = isset( $_POST['source'] ) && 'remote' === $_POST['source'] ? 'remote' : 'local';
		$key     = isset( $_POST['remote_key'] ) ? sanitize_text_field( wp_unslash( $_POST['remote_key'] ) ) : '';

		$options = array(
			'db'            => ! empty( $_POST['db'] ),
			'files'         => ! empty( $_POST['files'] ),
			'safety'        => ! empty( $_POST['safety'] ),
			'update_prefix' => ! empty( $_POST['update_prefix'] ),
			'drop_old'      => ! empty( $_POST['drop_old'] ),
		);

		$result = Bucket_Vault_Restore_Job::start( $archive, $source, $key, $options );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		$state = Bucket_Vault_Restore_Job::load_state();
		wp_send_json_success(
			array(
				'token'   => $state['token'],
				'summary' => $result,
			)
		);
	}

	/**
	 * AJAX: advance a restore. Token-authorized (also works after the DB swap
	 * logs the browser session out).
	 */
	public function ajax_restore_step() {
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		if ( '' === $token ) {
			wp_send_json_error( array( 'message' => __( 'Missing restore token.', 'bucket-vault' ) ), 400 );
		}
		$payload = array();
		if ( isset( $_POST['bv_action'] ) ) {
			$payload['action'] = sanitize_key( wp_unslash( $_POST['bv_action'] ) );
		}
		if ( isset( $_POST['pairs'] ) ) {
			$payload['pairs'] = wp_unslash( $_POST['pairs'] );
		}
		$result = Bucket_Vault_Restore_Job::step( $token, $payload );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( $result );
	}

	/**
	 * AJAX: current restore state (for resuming from the UI).
	 */
	public function ajax_restore_state() {
		$this->guard();
		$state = Bucket_Vault_Restore_Job::load_state();
		if ( ! $state ) {
			wp_send_json_error( array( 'message' => __( 'No restore in progress.', 'bucket-vault' ) ) );
		}
		wp_send_json_success(
			array(
				'token'   => $state['token'],
				'summary' => array(
					'step'    => $state['step'],
					'archive' => $state['archive'],
					'error'   => $state['error'],
					'log'     => array_slice( $state['log'], -20 ),
				),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * admin-post
	 * ------------------------------------------------------------------ */

	/**
	 * Stream a local backup to the browser.
	 */
	public function download_local() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'bucket_vault_download' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'bucket-vault' ) );
		}
		$file = isset( $_GET['file'] ) ? sanitize_file_name( rawurldecode( wp_unslash( $_GET['file'] ) ) ) : '';
		$path = Bucket_Vault_Local_Store::path( $file );
		if ( ! $path || ! file_exists( $path ) ) {
			wp_die( esc_html__( 'Backup not found.', 'bucket-vault' ) );
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $file . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/**
	 * Delete a log file.
	 */
	public function delete_log() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'bucket-vault' ) );
		}
		check_admin_referer( 'bucket_vault_delete_log' );
		$log = isset( $_POST['log'] ) ? sanitize_file_name( wp_unslash( $_POST['log'] ) ) : '';
		if ( $log ) {
			Bucket_Vault_Logger::delete( $log );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&tab=logs' ) );
		exit;
	}
}
