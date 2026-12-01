<?php
// C2f: kad Restrictov cron označi pretplatu kao isteklu, i gleda li sat ili samo datum.
// Pokretanje iz foldera wp-local:
//   docker compose run --rm -T wpcli wp eval-file - < c2f-test.php

require_once ABSPATH . 'wp-admin/includes/user.php';

function mailpit_clear() {
	wp_remote_request( 'http://mailpit:8025/api/v1/messages', array( 'method' => 'DELETE' ) );
}

function mailpit_show() {
	$res = wp_remote_get( 'http://mailpit:8025/api/v1/messages' );
	if ( is_wp_error( $res ) ) {
		echo "  [Mailpit nedostupan]\n";
		return;
	}
	$data  = json_decode( wp_remote_retrieve_body( $res ), true );
	$items = isset( $data['messages'] ) ? $data['messages'] : array();
	echo '  mailova: ' . count( $items ) . "\n";
	foreach ( $items as $m ) {
		$to = isset( $m['To'][0]['Address'] ) ? $m['To'][0]['Address'] : '?';
		echo "    \"" . $m['Subject'] . "\" -> " . $to . "\n";
	}
	mailpit_clear();
}

echo "Vrijeme\n";
echo '  zona weba:        ' . wp_timezone_string() . "\n";
echo '  lokalno (web):    ' . current_time( 'mysql' ) . "\n";
echo '  UTC:              ' . current_time( 'mysql', true ) . "\n";

echo "\nRestrictovi cron eventi\n";
$crons = _get_cron_array();
$found = false;
foreach ( $crons as $timestamp => $hooks ) {
	foreach ( $hooks as $hook => $events ) {
		if ( strpos( $hook, 'rcp' ) === false ) {
			continue;
		}
		$found = true;
		foreach ( $events as $event ) {
			$schedule = isset( $event['schedule'] ) && $event['schedule'] ? $event['schedule'] : 'jednokratno';
			echo '  ' . str_pad( $hook, 40 ) . ' sljedeće: ' . wp_date( 'Y-m-d H:i:s', $timestamp ) . ' (lokalno) | ' . $schedule . "\n";
		}
	}
}
if ( ! $found ) {
	echo "  nema eventa s 'rcp' u nazivu\n";
}

// Testni slučajevi: naziv => datum isteka (lokalno vrijeme weba)
$now   = current_time( 'timestamp' );
$cases = array(
	'a' => array( 'jučer 23:59:59',          gmdate( 'Y-m-d', $now - DAY_IN_SECONDS ) . ' 23:59:59' ),
	'b' => array( 'danas, prije sat vremena', gmdate( 'Y-m-d H:i:s', $now - HOUR_IN_SECONDS ) ),
	'c' => array( 'danas, za sat vremena',    gmdate( 'Y-m-d H:i:s', $now + HOUR_IN_SECONDS ) ),
	'd' => array( 'danas 23:59:59',           gmdate( 'Y-m-d', $now ) . ' 23:59:59' ),
);

echo "\nPriprema testnih pretplata\n";
$memberships = array();
foreach ( $cases as $key => $case ) {
	$email = 'test-c2f-' . $key . '@example.com';
	$old   = get_user_by( 'email', $email );
	if ( $old ) {
		wp_delete_user( $old->ID );
	}
	$customer_id = rcp_add_customer( array(
		'user_args' => array(
			'user_login' => $email,
			'user_email' => $email,
			'user_pass'  => wp_generate_password( 24 ),
		),
	) );
	$memberships[ $key ] = rcp_add_membership( array(
		'customer_id'     => $customer_id,
		'object_id'       => 1,
		'status'          => 'active',
		'expiration_date' => $case[1],
	) );
	echo '  ' . $key . ') ' . str_pad( $case[0], 26 ) . ' istek ' . $case[1] . "\n";
}
mailpit_clear(); // mailovi o aktivaciji nas ovdje ne zanimaju

echo "\nPokrećem provjeru isteka\n";
$hook = 'rcp_check_for_expired_users';
if ( has_action( $hook ) ) {
	do_action( $hook );
	echo "  pokrenut: $hook\n";
} else {
	echo "  hook $hook ne postoji, pogledaj popis cron eventa iznad\n";
}

echo "\nRezultat\n";
foreach ( $memberships as $key => $membership_id ) {
	$m = rcp_get_membership( $membership_id );
	echo '  ' . $key . ') ' . str_pad( $cases[ $key ][0], 26 ) . ' status ' . str_pad( $m->get_status(), 8 ) . ' istek ' . $m->get_expiration_date( false ) . "\n";
}
mailpit_show();

echo "\nTestni korisnici test-c2f-a do d ostaju; skripta ih kod sljedećeg pokretanja sama obriše.\n";