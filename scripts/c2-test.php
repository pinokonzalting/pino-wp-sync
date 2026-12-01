<?php
// C2b, C2d, C2e, C2g: kako se Restrict ponaša kad pretplatu mijenjamo iz koda.
// Pokretanje iz foldera wp-local:
//   docker compose run --rm -T wpcli wp eval-file - < c2-test.php
// Nakon svakog koraka ispisuje mailove koji su u međuvremenu stigli u Mailpit.

$email = 'test-c2@example.com';

function mailpit_clear() {
	wp_remote_request( 'http://mailpit:8025/api/v1/messages', array( 'method' => 'DELETE' ) );
}

function mailpit_show( $step ) {
	$res = wp_remote_get( 'http://mailpit:8025/api/v1/messages' );
	if ( is_wp_error( $res ) ) {
		echo "    [Mailpit nedostupan: " . $res->get_error_message() . "]\n";
		return;
	}
	$data  = json_decode( wp_remote_retrieve_body( $res ), true );
	$items = isset( $data['messages'] ) ? $data['messages'] : array();
	if ( ! $items ) {
		echo "    mailovi: nema\n";
	} else {
		foreach ( $items as $m ) {
			$to = isset( $m['To'][0]['Address'] ) ? $m['To'][0]['Address'] : '?';
			echo "    mail: \"" . $m['Subject'] . "\" -> " . $to . "\n";
		}
	}
	mailpit_clear();
}

function show_membership( $membership ) {
	$membership = rcp_get_membership( $membership->get_id() );
	echo '    membership #' . $membership->get_id()
		. ' | level ' . $membership->get_object_id()
		. ' | status ' . $membership->get_status()
		. ' | istek ' . $membership->get_expiration_date( false ) . "\n";
}

if ( get_user_by( 'email', $email ) ) {
	echo "Korisnik $email već postoji. Obriši ga pa pokreni ponovno:\n";
	echo "  docker compose run --rm wpcli wp user delete $email --yes\n";
	return;
}

mailpit_clear();

echo "1. Novi korisnik i customer (rcp_add_customer s user_args)\n";
$customer_id = rcp_add_customer( array(
	'user_args' => array(
		'user_login' => $email,
		'user_email' => $email,
		'user_pass'  => wp_generate_password( 24 ),
		'first_name' => 'Test',
		'last_name'  => 'C2',
	),
) );
if ( ! $customer_id ) {
	echo "    rcp_add_customer nije uspio\n";
	return;
}
$customer = rcp_get_customer( $customer_id );
echo '    customer #' . $customer_id . ' | user #' . $customer->get_user_id();
if ( method_exists( $customer, 'get_email_verification_status' ) ) {
	echo ' | email_verification: ' . $customer->get_email_verification_status();
}
echo "\n";
mailpit_show( 1 );

echo "\n2. Nova pretplata: Plus (2), active, istek 2027-02-28 23:59:59\n";
$membership_id = rcp_add_membership( array(
	'customer_id'     => $customer_id,
	'object_id'       => 2,
	'status'          => 'active',
	'expiration_date' => '2027-02-28 23:59:59',
) );
$membership = rcp_get_membership( $membership_id );
show_membership( $membership );
mailpit_show( 2 );

echo "\n3. PIN u notes customera\n";
$customer->add_note( 'PIN: 5123 (monday item TEST)' );
$customer = rcp_get_customer( $customer_id );
echo '    notes: ' . trim( preg_replace( '/\s+/', ' ', $customer->get_notes() ) ) . "\n";
mailpit_show( 3 );

echo "\n4. Promjena razine: update object_id na Premium (3)\n";
$membership->update( array( 'object_id' => 3 ) );
show_membership( $membership );
echo '    broj pretplata customera: ' . count( $customer->get_memberships() ) . "\n";
mailpit_show( 4 );

echo "\n5. Produljenje: update expiration_date na 2027-08-31 23:59:59\n";
$membership->update( array( 'expiration_date' => '2027-08-31 23:59:59' ) );
show_membership( $membership );
mailpit_show( 5 );

echo "\n6. Istek: expire()\n";
$membership = rcp_get_membership( $membership_id );
$membership->expire();
show_membership( $membership );
mailpit_show( 6 );

echo "\n7. Reaktivacija: update status active + novi istek 2028-02-29 23:59:59\n";
$membership = rcp_get_membership( $membership_id );
$membership->update( array(
	'status'          => 'active',
	'expiration_date' => '2028-02-29 23:59:59',
) );
show_membership( $membership );
mailpit_show( 7 );

echo "\nGotovo. Testni korisnik ostaje za pregled u wp-adminu (Restrict -> Customers / Memberships).\n";
echo "Brisanje: docker compose run --rm wpcli wp user delete $email --yes\n";