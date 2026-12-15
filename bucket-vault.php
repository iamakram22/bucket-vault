<?php
/**
 * Plugin Name:       BucketVault
 * Plugin URI:        https://github.com/iamakram22
 * Description:       Back up and restore your WordPress site to Cloudflare R2 or any S3-compatible storage.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Mohd Akram
 * Author URI:        https://github.com/iamakram22
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bucket-vault
 *
 * @package BucketVault
 */

defined( 'ABSPATH' ) || exit;

define( 'BUCKET_VAULT_VERSION', '0.1.0' );
define( 'BUCKET_VAULT_FILE', __FILE__ );
define( 'BUCKET_VAULT_DIR', plugin_dir_path( __FILE__ ) );
define( 'BUCKET_VAULT_URL', plugin_dir_url( __FILE__ ) );
define( 'BUCKET_VAULT_CRON_HOOK', 'bucket_vault_run_backup' );

require_once BUCKET_VAULT_DIR . 'includes/class-crypto.php';
require_once BUCKET_VAULT_DIR . 'includes/class-settings.php';
require_once BUCKET_VAULT_DIR . 'includes/class-s3-client.php';
require_once BUCKET_VAULT_DIR . 'includes/class-local-store.php';
require_once BUCKET_VAULT_DIR . 'includes/class-logger.php';
require_once BUCKET_VAULT_DIR . 'includes/class-archive.php';
require_once BUCKET_VAULT_DIR . 'includes/class-db-dump.php';
require_once BUCKET_VAULT_DIR . 'includes/class-db-import.php';
require_once BUCKET_VAULT_DIR . 'includes/class-search-replace.php';
require_once BUCKET_VAULT_DIR . 'includes/class-backup-job.php';
require_once BUCKET_VAULT_DIR . 'includes/class-restore-job.php';
require_once BUCKET_VAULT_DIR . 'includes/class-admin.php';

register_activation_hook( __FILE__, 'bucket_vault_activate' );
register_deactivation_hook( __FILE__, 'bucket_vault_deactivate' );

/**
 * Activation: prepare storage folders and schedule the first backup.
 */
function bucket_vault_activate() {
	Bucket_Vault_Local_Store::ensure_dir( Bucket_Vault_Local_Store::dir() );
	Bucket_Vault_Local_Store::ensure_dir( Bucket_Vault_Local_Store::tmp_dir() );
	bucket_vault_schedule();
}

/**
 * Deactivation: stop scheduled backups. Data and backups are kept.
 */
function bucket_vault_deactivate() {
	wp_clear_scheduled_hook( BUCKET_VAULT_CRON_HOOK );
}

/**
 * (Re)schedule the recurring backup event from the current settings.
 */
function bucket_vault_schedule() {
	wp_clear_scheduled_hook( BUCKET_VAULT_CRON_HOOK );

	$schedule = Bucket_Vault_Settings::get( 'schedule' );
	if ( in_array( $schedule, array( 'daily', 'twicedaily', 'weekly' ), true ) ) {
		wp_schedule_event( time() + 60, $schedule, BUCKET_VAULT_CRON_HOOK );
	}
}

add_action( BUCKET_VAULT_CRON_HOOK, 'bucket_vault_run_backup' );

/**
 * Cron callback: run the backup.
 */
function bucket_vault_run_backup() {
	$job = new Bucket_Vault_Backup_Job();
	$job->run( 'scheduled' );
}

add_action( 'update_option_bucket_vault_settings', 'bucket_vault_schedule' );
add_action( 'add_option_bucket_vault_settings', 'bucket_vault_schedule' );

if ( is_admin() ) {
	new Bucket_Vault_Admin();
}
