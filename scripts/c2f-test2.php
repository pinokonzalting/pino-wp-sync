<?php
// C2f, drugi krug: prava cron putanja.
// Pretplatu kreiramo s istekom u budućnosti, pa joj istek izravno u bazi pomaknemo u prošlost
// (bez Restrictovih hookova, kao da je vrijeme samo prošlo). Onda gledamo:
//   1) mijenja li se status već kod čitanja, prije crona
//   2) što napravi cron rcp_expired_users_check i koje mailove pošalje
// Pokretanje iz foldera wp-local:
//   docker compose run --rm -T wpcli wp eval-file - < c2f-test2.php

require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;

function mailpit_list() {
	$res = wp_remote_get( 'http://mailpit:8025/api/v1/messages' );
	if ( is_wp_error( $res ) ) {
		return array( '[Mailpit nedostupan]' );
	}
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	$out  = array();
	foreach ( isset( $data['messages'] ) ? $data['messages'] : array() as $m ) {
		$to    = isset( $m['To'][0]['Address'] ) ? $m['To'][0]['Address'] : '?';
		$out[] = '"' . $m['Subject'] . '" -> ' . $to;
	}
	wp_remote_request( 'http://mailpit:8025/api/v1/messages', array( 'method' => 'DELETE' ) );
	return $out;
}

function print_mails( $label ) {
	$mails = mailpit_list();
	echo '  mailovi (' . $label . '): ' . ( $mails ? '' : 'nema' ) . "\n";
	foreach ( $mails as $line ) {
		echo '    ' . $line . "\n";
	}
}

$table = $wpdb->prefix . 'rcp_memberships';
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
	echo "Tablica $table ne postoji. Popis rcp tablica:\n";
	foreach ( $wpdb->get_col( "SHOW TABLES LIKE '%rcp%'" ) as $t ) {
		echo "  $t\n";
	}
	return;
}

// Čišćenje prethodnih testova
foreach ( array( 'a', 'b', 'c', 'd', 'x', 'y' ) as $key ) {
	$old = get_user_by( 'email', 'test-c2f-' . $key . '@example.com' );
	if ( $old ) {
		wp_delete_user( $old->ID );
	}
}
mailpit_list();

$now    = current_time( 'timestamp' );
$future = gmdate( 'Y-m-d H:i:s', $now + HOUR_IN_SECONDS );

echo "Lokalno vrijeme: " . current_time( 'mysql' ) . "\n\n";
echo "1. Dvije Plus pretplate s istekom za sat vremena ($future)\n";
$ids = array();
foreach ( array( 'x', 'y' ) as $key ) {
	$email       = 'test-c2f-' . $key . '@example.com';
	$customer_id = rcp_add_customer( array(
		'user_args' => array(
			'user_login' => $email,
			'user_email' => $email,
			'user_pass'  => wp_generate_password( 24 ),
		),
	) );
	$ids[ $key ] = rcp_add_membership( array(
		'customer_id'     => $customer_id,
		'object_id'       => 2,
		'status'          => 'active',
		'expiration_date' => $future,
	) );
}
print_mails( 'kod kreiranja' );

$past = gmdate( 'Y-m-d H:i:s', $now - HOUR_IN_SECONDS );
echo "\n2. U bazi pomičem istek za x u prošlost ($past), y ostaje u budućnosti\n";
$wpdb->update( $table, array( 'expiration_date' => $past ), array( 'id' => $ids['x'] ) );
wp_cache_flush();
echo '  x u bazi prije čitanja: status ' . $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $table WHERE id = %d", $ids['x'] ) ) . "\n";

echo "\n3. Čitanje pretplate i provjera pristupa, prije crona\n";
$x       = rcp_get_membership( $ids['x'] );
$user_id = $x->get_customer()->get_user_id();
echo '  x get_status():     ' . $x->get_status() . "\n";
echo '  x u bazi nakon čitanja: status ' . $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $table WHERE id = %d", $ids['x'] ) ) . "\n";
if ( function_exists( 'rcp_user_can_access' ) ) {
	$post = get_posts( array( 'numberposts' => 1, 'title' => 'Test Plus', 'post_type' => 'post' ) );
	if ( $post ) {
		echo '  x pristup članku "Test Plus": ' . ( rcp_user_can_access( $user_id, $post[0]->ID ) ? 'DA' : 'NE' ) . " (x je Plus s isteklim datumom)\n";
	}
}
if ( method_exists( $x, 'is_active' ) ) {
	echo '  x is_active():      ' . ( $x->is_active() ? 'DA' : 'NE' ) . "\n";
}
if ( method_exists( $x, 'is_expired' ) ) {
	echo '  x is_expired():     ' . ( $x->is_expired() ? 'DA' : 'NE' ) . "\n";
}
print_mails( 'nakon čitanja' );

echo "\n4. Pokrećem cron rcp_expired_users_check\n";
do_action( 'rcp_expired_users_check' );
wp_cache_flush();
foreach ( $ids as $key => $id ) {
	$m = rcp_get_membership( $id );
	echo '  ' . $key . ': status ' . str_pad( $m->get_status(), 8 ) . ' istek ' . $m->get_expiration_date( false ) . "\n";
}
print_mails( 'nakon crona' );

echo "\nTestni korisnici test-c2f-x i y ostaju; skripta ih kod sljedećeg pokretanja sama obriše.\n";