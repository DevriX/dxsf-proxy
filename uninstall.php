<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * When populating this file, consider the following flow of control:
 *
 * - This method should be static
 * - Check if the $_REQUEST content actually is the plugin name
 * - Run an admin referrer check to make sure it goes through authentication
 * - Verify the output of $_GET makes sense
 * - Repeat with other user roles. Best directly by using the links/query string parameters.
 * - Repeat things for multisite. Once for a single site in the network, once sitewide.
 *
 * This file may be updated more in future version of the Boilerplate; however, this is the
 * general skeleton and outline for how the file should work.
 *
 * @link       https://devrix.com
 * @since      1.0.0
 *
 * @package    Dxsf_Proxy
 * @author     DevriX <contact@devrix.com>
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$dxsf_options = array(
	'dxsf_core_url',
	'dxsf_site_id',
	'dxsf_site_key',
	'dxsf_site_status',
	'dxsf_min_version',
	'dxsf_latest_version',
	'dxsf_last_push',
	'dxsf_error_log_file',
	'dxsf_date_format',
	'dxsf_remote_address',
	'dxsf_email_extensions',
	'dxsf_file_watch_result',
	'dxsf_file_watch_known',
	'dxsf_file_watch_baseline',
	'dxsf_file_watch_baseline_data',
	'dxsf_file_watch_exclusions',
	'dxsf_file_watch_default_excludes',
	'dxsf_file_watch_alert_emails',
	'dxsf_file_watch_slack_webhook',
);

// The file watch baseline under uploads: a random-named JSON file and the guards of its folder.
$dxsf_uploads = wp_upload_dir( null, false );
$dxsf_storage = ! empty( $dxsf_uploads['basedir'] ) ? $dxsf_uploads['basedir'] . '/dxsf-proxy' : '';

if ( $dxsf_storage && is_dir( $dxsf_storage ) ) {
	$dxsf_files = array_merge( (array) glob( $dxsf_storage . '/baseline-*.json' ), array( $dxsf_storage . '/.htaccess', $dxsf_storage . '/index.html' ) );

	foreach ( $dxsf_files as $dxsf_file ) {
		if ( is_string( $dxsf_file ) && file_exists( $dxsf_file ) ) {
			wp_delete_file( $dxsf_file );
		}
	}

	rmdir( $dxsf_storage ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- own empty folder.
}

foreach ( $dxsf_options as $dxsf_option ) {
	delete_option( $dxsf_option );
}

wp_clear_scheduled_hook( 'dxsf_proxy_push' );
wp_clear_scheduled_hook( 'dxsf_proxy_file_watch' );
delete_transient( 'dxsf_file_watch_lock' );
delete_transient( 'dxsf_proxy_update' );
