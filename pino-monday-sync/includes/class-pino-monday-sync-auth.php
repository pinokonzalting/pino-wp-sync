<?php
/**
 * Token check (spec section 4.1).
 *
 * @package Pino_Monday_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Verifies the X-Pino-Token header against the stored SHA-256 hash of the token.
 */
final class Pino_Monday_Sync_Auth {

	/**
	 * Request header carrying the token.
	 */
	public const HEADER = 'X-Pino-Token';

	/**
	 * Checks the token in the order of spec 4.1.
	 *
	 * The token itself is never stored, logged or returned; only its hash is compared.
	 *
	 * @param WP_REST_Request $request    Incoming request.
	 * @param string          $token_hash Stored lowercase hex SHA-256 of the token.
	 * @return true|WP_Error 401 `missing_token` or `invalid_token`.
	 */
	public static function verify( WP_REST_Request $request, string $token_hash ): true|WP_Error {
		$token = (string) $request->get_header( self::HEADER );

		if ( '' === $token ) {
			return pino_monday_sync_error( 'missing_token', 'Token header is missing.', 401 );
		}

		if ( ! hash_equals( $token_hash, hash( 'sha256', $token ) ) ) {
			return pino_monday_sync_error( 'invalid_token', 'Token does not match.', 401 );
		}

		return true;
	}
}
