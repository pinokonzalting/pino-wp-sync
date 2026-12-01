<?php
// C2: provjera funkcija i klasa u Kadence Memberships (bivši Restrict Content).
// Pokretanje iz foldera wp-local:
//   docker compose run --rm -T wpcli wp eval-file - < c2-check.php

echo 'Verzija plugina: ' . ( defined( 'RCP_PLUGIN_VERSION' ) ? RCP_PLUGIN_VERSION : 'nepoznata' ) . "\n\n";

echo "Funkcije\n";
$functions = array(
	'rcp_get_customer_by_user_id',
	'rcp_get_customer',
	'rcp_add_customer',
	'rcp_get_membership',
	'rcp_get_memberships',
	'rcp_add_membership',
	'rcp_get_membership_levels',
	'rcp_get_membership_level',
	'rcp_multiple_memberships_enabled',
);
foreach ( $functions as $fn ) {
	echo '  ' . str_pad( $fn, 36 ) . ( function_exists( $fn ) ? 'OK' : 'NEMA' ) . "\n";
}

echo "\nKlase i metode\n";
$classes = array(
	'RCP_Customer'   => array( 'get_user_id', 'get_memberships', 'add_note', 'get_notes', 'update' ),
	'RCP_Membership' => array( 'get_status', 'set_status', 'get_object_id', 'get_expiration_date', 'set_expiration_date', 'update', 'add_note', 'get_notes', 'activate', 'renew', 'expire', 'cancel' ),
);
foreach ( $classes as $class => $methods ) {
	echo '  ' . $class . ': ' . ( class_exists( $class ) ? 'OK' : 'NEMA' ) . "\n";
	if ( ! class_exists( $class ) ) {
		continue;
	}
	foreach ( $methods as $method ) {
		echo '    ' . str_pad( $method, 22 ) . ( method_exists( $class, $method ) ? 'OK' : 'NEMA' ) . "\n";
	}
}

echo "\nPostavke\n";
echo '  Vise pretplata po korisniku: ';
echo function_exists( 'rcp_multiple_memberships_enabled' ) ? ( rcp_multiple_memberships_enabled() ? 'DA' : 'NE' ) : 'funkcija ne postoji';
echo "\n";
echo '  Vremenska zona weba: ' . wp_timezone_string() . "\n";