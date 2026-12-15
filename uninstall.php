<?php
/**
 * Uninstall: remove settings and state.
 *
 * Backups and the restore state file are intentionally kept to avoid data loss.
 *
 * @package BucketVault
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'bucket_vault_settings' );
delete_option( 'bucket_vault_state' );
delete_option( 'bucket_vault_lock' );
wp_clear_scheduled_hook( 'bucket_vault_run_backup' );
