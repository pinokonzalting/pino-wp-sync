<?php
/**
 * Test helper for tests/run-tests.sh. Runs inside the wpcli container and prints JSON:
 *
 *   docker compose run --rm -T wpcli wp eval-file - <command> [args...] < tests/wp-helper.php
 *
 * Commands:
 *   cleanup                remove every pino-test-* user with their customer and membership rows, and the
 *                          plugin's options (locally all settings are constants, so the options are test data)
 *   state <id|email>...    JSON list of snapshots (user, customer, memberships), read straight from the DB
 *   expire <user_id>       membership: status expired, expiration yesterday 23:59:59 (no hooks, no mail)
 *   stale <user_id>        membership: status active, expiration an hour ago (no hooks, no mail)
 *   login-mark <user_id>   customer: last_login = now (as if the member had logged in)
 *   set-pass <user_id> <p> set a known password (no mail)
 *   make-user <email> [r]  plain WP user without a customer, role r (default: the site's default role)
 *   rest-call <body> [tok] POST the body to the route via rest_do_request(), with X-Pino-Token tok if given
 *   settings-reset         delete the plugin's options
 *   settings-get [needle]  the plugin's options (value, autoload) straight from the DB; with needle, also the
 *                          number of wp_options rows whose name or value contains it
 *   settings-save <user_id> <valid|bad|none> <json>
 *                          as that user, call the settings page's save handler with the JSON fields and a
 *                          valid nonce, a wrong one or none; prints the result (true or the error code)
 *   settings-page <user_id> the settings page's HTML as rendered for that user
 *   log-count              number of lines in wp-content/debug.log
 *   log-since <n>          [pino-monday-sync] lines after line n of debug.log
 *
 * Only for the local Docker stack.
 *
 * @package Pino_Monday_Sync
 */

require_once ABSPATH . 'wp-admin/includes/user.php';

/**
 * Snapshot of a member, read directly from the database so reading has no side effects.
 *
 * @param string $key User ID or e-mail.
 * @return array
 */
function pino_test_state( string $key ): array {
	global $wpdb;

	$user = ctype_digit( $key ) ? get_userdata( (int) $key ) : get_user_by( 'email', $key );
	if ( ! $user instanceof WP_User ) {
		return array(
			'user'        => null,
			'customer'    => null,
			'memberships' => array(),
		);
	}

	$customer = $wpdb->get_row(
		$wpdb->prepare( "SELECT id, user_id, email_verification, last_login, has_trialed, notes FROM {$wpdb->prefix}rcp_customers WHERE user_id = %d", $user->ID ),
		ARRAY_A
	);

	$memberships = $customer ? $wpdb->get_results(
		$wpdb->prepare( "SELECT id, object_id, status, expiration_date, activated_date, trial_end_date, date_modified, disabled, notes FROM {$wpdb->prefix}rcp_memberships WHERE customer_id = %d ORDER BY id", $customer['id'] ),
		ARRAY_A
	) : array();

	return array(
		'user'        => array(
			'ID'           => (int) $user->ID,
			'user_login'   => $user->user_login,
			'user_email'   => $user->user_email,
			'first_name'   => get_user_meta( $user->ID, 'first_name', true ),
			'last_name'    => get_user_meta( $user->ID, 'last_name', true ),
			'display_name' => $user->display_name,
			'pass_md5'     => md5( $user->user_pass ),
			'roles'        => array_values( $user->roles ),
		),
		'customer'    => $customer,
		'memberships' => $memberships,
	);
}

/**
 * Restrict customer ID of a user.
 *
 * @param int $user_id User ID.
 * @return int
 */
function pino_test_customer_id( int $user_id ): int {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}rcp_customers WHERE user_id = %d", $user_id ) );
}

/**
 * Lines of wp-content/debug.log.
 *
 * @return string[]
 */
function pino_test_log_lines(): array {
	$path = WP_CONTENT_DIR . '/debug.log';

	return is_readable( $path ) ? file( $path, FILE_IGNORE_NEW_LINES ) : array();
}

global $wpdb;

$pino_command = $args[0] ?? '';
$pino_args    = array_slice( $args, 1 );
$pino_out     = null;

switch ( $pino_command ) {
	case 'cleanup':
		$pino_ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE user_email LIKE 'pino-test-%' OR user_login LIKE 'pino-test-%'" );
		foreach ( $pino_ids as $pino_id ) {
			$pino_cid = pino_test_customer_id( (int) $pino_id );
			if ( $pino_cid ) {
				$pino_mids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}rcp_memberships WHERE customer_id = %d", $pino_cid ) );
				foreach ( $pino_mids as $pino_mid ) {
					$wpdb->delete( $wpdb->prefix . 'rcp_membershipmeta', array( 'rcp_membership_id' => (int) $pino_mid ) );
				}
				$wpdb->delete( $wpdb->prefix . 'rcp_memberships', array( 'customer_id' => $pino_cid ) );
			}
			// Restrict's delete_user hook removes the customer row.
			wp_delete_user( (int) $pino_id );
		}
		foreach ( Pino_Monday_Sync_Config::OPTIONS as $pino_option ) {
			delete_option( $pino_option );
		}
		$pino_out = array( 'deleted' => count( $pino_ids ) );
		break;

	case 'state':
		$pino_out = array_map( 'pino_test_state', $pino_args );
		break;

	case 'expire':
	case 'stale':
		$pino_uid = (int) $pino_args[0];
		$pino_set = 'expire' === $pino_command
			? array(
				'status'          => 'expired',
				'expiration_date' => wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) . ' 23:59:59',
			)
			: array(
				'status'          => 'active',
				'expiration_date' => wp_date( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			);
		$wpdb->update(
			$wpdb->prefix . 'rcp_memberships',
			$pino_set,
			array(
				'customer_id' => pino_test_customer_id( $pino_uid ),
				'disabled'    => 0,
			)
		);
		$pino_out = array( pino_test_state( (string) $pino_uid ) );
		break;

	case 'login-mark':
		$pino_uid = (int) $pino_args[0];
		$wpdb->update( $wpdb->prefix . 'rcp_customers', array( 'last_login' => current_time( 'mysql' ) ), array( 'user_id' => $pino_uid ) );
		$pino_out = array( pino_test_state( (string) $pino_uid ) );
		break;

	case 'set-pass':
		wp_set_password( $pino_args[1], (int) $pino_args[0] );
		$pino_out = array( 'ok' => true );
		break;

	case 'make-user':
		$pino_id  = wp_insert_user(
			array(
				'user_login' => $pino_args[0],
				'user_email' => $pino_args[0],
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => $pino_args[1] ?? get_option( 'default_role' ),
			)
		);
		$pino_out = is_wp_error( $pino_id ) ? array( 'error' => $pino_id->get_error_code() ) : array( 'id' => $pino_id );
		break;

	case 'rest-call':
		// Dispatches the route inside this process, so wp-cli flags and env overrides apply to it.
		$pino_request = new WP_REST_Request( 'POST', '/pino/v1/membership' );
		$pino_request->set_header( 'Content-Type', 'application/json' );
		$pino_request->set_body( $pino_args[0] ?? '{}' );
		if ( isset( $pino_args[1] ) ) {
			$pino_request->set_header( 'X-Pino-Token', $pino_args[1] );
		}
		$pino_response = rest_do_request( $pino_request );
		$pino_out      = array(
			'status' => $pino_response->get_status(),
			'data'   => $pino_response->get_data(),
		);
		break;

	case 'settings-reset':
		foreach ( Pino_Monday_Sync_Config::OPTIONS as $pino_option ) {
			delete_option( $pino_option );
		}
		$pino_out = array( 'ok' => true );
		break;

	case 'settings-get':
		$pino_rows    = $wpdb->get_results(
			$wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $wpdb->esc_like( 'pino_monday_sync_' ) . '%' ),
			ARRAY_A
		);
		$pino_options = array();
		foreach ( $pino_rows as $pino_row ) {
			$pino_options[ $pino_row['option_name'] ] = array(
				'value'    => $pino_row['option_value'],
				'autoload' => $pino_row['autoload'],
			);
		}
		$pino_out = array( 'options' => (object) $pino_options );
		if ( isset( $pino_args[0] ) ) {
			$pino_like           = '%' . $wpdb->esc_like( $pino_args[0] ) . '%';
			$pino_out['contains'] = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_value LIKE %s", $pino_like, $pino_like )
			);
		}
		break;

	case 'settings-save':
		wp_set_current_user( (int) $pino_args[0] );
		$pino_input = json_decode( $pino_args[2] ?? '{}', true );
		$pino_input = is_array( $pino_input ) ? $pino_input : array();
		if ( 'valid' === ( $pino_args[1] ?? '' ) ) {
			$pino_input['_wpnonce'] = wp_create_nonce( Pino_Monday_Sync_Settings::ACTION );
		} elseif ( 'bad' === ( $pino_args[1] ?? '' ) ) {
			$pino_input['_wpnonce'] = '0123456789';
		}
		$pino_result = Pino_Monday_Sync_Settings::save( $pino_input );
		$pino_out    = array( 'result' => is_wp_error( $pino_result ) ? $pino_result->get_error_code() : $pino_result );
		break;

	case 'settings-page':
		require_once ABSPATH . 'wp-admin/includes/template.php'; // submit_button().
		wp_set_current_user( (int) $pino_args[0] );
		ob_start();
		Pino_Monday_Sync_Settings::render();
		$pino_out = array( 'html' => ob_get_clean() );
		break;

	case 'log-count':
		$pino_out = array( 'count' => count( pino_test_log_lines() ) );
		break;

	case 'log-since':
		$pino_lines = array_slice( pino_test_log_lines(), (int) $pino_args[0] );
		$pino_out   = array_values(
			array_filter(
				$pino_lines,
				static fn( $line ) => str_contains( $line, '[pino-monday-sync]' )
			)
		);
		break;

	default:
		$pino_out = array( 'error' => 'unknown command: ' . $pino_command );
}

echo wp_json_encode( $pino_out ), "\n";
