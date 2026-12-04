<?php
/**
 * Plugin Name:       Pino monday Sync
 * Description:       Token-protected REST endpoint (POST /wp-json/pino/v1/membership) through which monday.com creates or updates a member's WordPress user, Kadence Memberships customer and membership. Settings → Pino monday sync.
 * Version:           1.3.0
 * Requires at least: 6.5
 * Requires PHP:      8.2
 * Requires Plugins:  restrict-content
 * License:           GPL-2.0-or-later
 * Text Domain:       pino-monday-sync
 *
 * @package Pino_Monday_Sync
 */

defined( 'ABSPATH' ) || exit;

define( 'PINO_MONDAY_SYNC_VERSION', '1.3.0' );

require_once __DIR__ . '/includes/class-pino-monday-sync-config.php';
require_once __DIR__ . '/includes/class-pino-monday-sync-auth.php';
require_once __DIR__ . '/includes/class-pino-monday-sync-settings.php';
require_once __DIR__ . '/includes/class-pino-monday-sync-request.php';
require_once __DIR__ . '/includes/class-pino-monday-sync-sync.php';
require_once __DIR__ . '/includes/class-pino-monday-sync-rest.php';

/**
 * Builds a WP_Error carrying the HTTP status and any extra response fields.
 *
 * @param string $code    Error code from spec section 6.2.
 * @param string $message Human readable message (English, no personal data).
 * @param int    $status  HTTP status.
 * @param array  $data    Extra data: `field`, `conflicting_wp_user_id` (sent to the client) or `detail` (log only).
 * @return WP_Error
 */
function pino_monday_sync_error( string $code, string $message, int $status, array $data = array() ): WP_Error {
	return new WP_Error( $code, $message, array( 'status' => $status ) + $data );
}

/**
 * Whether every Kadence Memberships (Restrict) function and class the plugin uses is loaded.
 *
 * @return bool
 */
function pino_monday_sync_restrict_available(): bool {
	$functions = array(
		'rcp_get_customer',
		'rcp_get_customer_by_user_id',
		'rcp_add_customer',
		'rcp_add_membership',
		'rcp_get_membership_level',
	);
	foreach ( $functions as $function ) {
		if ( ! function_exists( $function ) ) {
			return false;
		}
	}

	foreach ( array( 'RCP_Customer', 'RCP_Membership', 'RCP\Membership_Level' ) as $class ) {
		if ( ! class_exists( $class ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Registers the route, or logs a single warning when Restrict is not active.
 *
 * Hooked to `rest_api_init`, so the warning is written only on REST requests, never on normal page loads.
 *
 * @return void
 */
function pino_monday_sync_rest_init(): void {
	if ( ! pino_monday_sync_restrict_available() ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logging to error_log is required by the spec.
		error_log( '[pino-monday-sync] warning: Kadence Memberships (restrict-content) is not active; route pino/v1/membership is not registered' );
		return;
	}

	( new Pino_Monday_Sync_Rest() )->register();
}
add_action( 'rest_api_init', 'pino_monday_sync_rest_init' );

Pino_Monday_Sync_Settings::register();
