<?php
/**
 * Request signature check (spec section 4.1).
 *
 * @package Pino_Monday_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Verifies X-Pino-Timestamp and X-Pino-Signature against the raw request body.
 */
final class Pino_Monday_Sync_Auth {

	/**
	 * Largest accepted difference between the request timestamp and now, in seconds.
	 */
	public const MAX_SKEW = 300;

	/**
	 * Checks the headers in the order of spec 4.1.
	 *
	 * The signature is lowercase hex HMAC-SHA256 of "{timestamp}.{raw_body}", where raw_body is the
	 * exact request body as received, not re-encoded JSON.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @param string          $secret  Shared secret.
	 * @return true|WP_Error 401 `missing_signature`, `stale_timestamp` or `invalid_signature`.
	 */
	public static function verify( WP_REST_Request $request, string $secret ): true|WP_Error {
		$timestamp = (string) $request->get_header( 'X-Pino-Timestamp' );
		$signature = (string) $request->get_header( 'X-Pino-Signature' );

		if ( '' === $timestamp || '' === $signature ) {
			return pino_monday_sync_error( 'missing_signature', 'Signature headers are missing.', 401 );
		}

		if ( ! ctype_digit( $timestamp ) || abs( time() - (int) $timestamp ) > self::MAX_SKEW ) {
			return pino_monday_sync_error( 'stale_timestamp', 'Timestamp is outside the allowed window.', 401 );
		}

		$expected = hash_hmac( 'sha256', $timestamp . '.' . $request->get_body(), $secret );
		if ( ! hash_equals( $expected, $signature ) ) {
			return pino_monday_sync_error( 'invalid_signature', 'Signature does not match.', 401 );
		}

		return true;
	}
}
