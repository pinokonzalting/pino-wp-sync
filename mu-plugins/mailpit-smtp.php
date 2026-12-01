<?php
/**
 * Lokalno: svi mailovi iz WordPressa idu u Mailpit (http://localhost:8026).
 * Samo za lokalni Docker, ne kopirati na produkciju.
 */
if ( defined( 'WP_ENVIRONMENT_TYPE' ) && WP_ENVIRONMENT_TYPE === 'local' ) {
	add_action( 'phpmailer_init', function ( $phpmailer ) {
		$phpmailer->isSMTP();
		$phpmailer->Host     = 'mailpit';
		$phpmailer->Port     = 1025;
		$phpmailer->SMTPAuth = false;
	} );

	// WordPress na localhostu šalje s wordpress@localhost, što PHPMailer odbija kao neispravnu adresu.
	add_filter( 'wp_mail_from', function () {
		return 'wordpress@pino.test';
	} );

	// Razlog svake neuspjele pošiljke ide u wp-content/debug.log.
	add_action( 'wp_mail_failed', function ( $error ) {
		error_log( 'wp_mail_failed: ' . $error->get_error_message() );
	} );
}   