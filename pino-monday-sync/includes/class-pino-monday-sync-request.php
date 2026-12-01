<?php
/**
 * Request body parsing and validation (spec section 4.2).
 *
 * @package Pino_Monday_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * A validated, normalized request body.
 */
final class Pino_Monday_Sync_Request {

	/**
	 * Constructor.
	 *
	 * @param string      $monday_item_id monday item ID (digits).
	 * @param int|null    $wp_user_id     Known WP user ID, or null on the first call.
	 * @param string      $email          Trimmed, lowercase, valid e-mail.
	 * @param string|null $first_name     Trimmed first name, or null when not sent or empty.
	 * @param string|null $last_name      Trimmed last name, or null when not sent or empty.
	 * @param string|null $level          One of the keys of Pino_Monday_Sync_Config::LEVEL_CONSTANTS, or null when not sent.
	 * @param string      $expiration     `Y-m-d H:i:s`, site local time, later than now.
	 * @param string      $pin            Four digits.
	 * @param bool        $dry_run        Whether to skip all writes.
	 */
	private function __construct(
		public readonly string $monday_item_id,
		public readonly ?int $wp_user_id,
		public readonly string $email,
		public readonly ?string $first_name,
		public readonly ?string $last_name,
		public readonly ?string $level,
		public readonly string $expiration,
		public readonly string $pin,
		public readonly bool $dry_run
	) {}

	/**
	 * Parses and validates the raw body.
	 *
	 * Format and type errors (400) are checked for every field first, in the order of the spec table;
	 * `unknown_level` and `expiration_in_past` (422) only after the body is well formed.
	 * Unknown fields are ignored.
	 *
	 * @param string $raw Raw request body.
	 * @return self|WP_Error
	 */
	public static function from_body( string $raw ): self|WP_Error {
		$decoded = json_decode( $raw );
		if ( ! $decoded instanceof stdClass ) {
			return pino_monday_sync_error( 'invalid_body', 'Request body must be a JSON object.', 400 );
		}
		$data = get_object_vars( $decoded );

		$monday_item_id = $data['monday_item_id'] ?? null;
		if ( ! self::is_digits( $monday_item_id, 1, 20 ) ) {
			return self::invalid_field( 'monday_item_id' );
		}

		$wp_user_id = $data['wp_user_id'] ?? null;
		if ( null !== $wp_user_id && ( ! is_int( $wp_user_id ) || $wp_user_id < 1 ) ) {
			return self::invalid_field( 'wp_user_id' );
		}

		$email = $data['email'] ?? null;
		if ( ! is_string( $email ) ) {
			return self::invalid_field( 'email' );
		}
		$email = strtolower( trim( $email ) );
		if ( strlen( $email ) > 100 || ! is_email( $email ) ) {
			return self::invalid_field( 'email' );
		}

		$names = array();
		foreach ( array( 'first_name', 'last_name' ) as $field ) {
			$value = $data[ $field ] ?? null;
			if ( null !== $value && ! is_string( $value ) ) {
				return self::invalid_field( $field );
			}
			$value           = null === $value ? '' : trim( $value );
			$names[ $field ] = '' === $value ? null : $value;
		}

		// Optional: a missing key or null means "keep the membership's level" (spec 4.2).
		$level = $data['level'] ?? null;
		if ( null !== $level && ( ! is_string( $level ) || '' === $level ) ) {
			return self::invalid_field( 'level' );
		}

		$expiration = $data['expiration'] ?? null;
		if ( ! is_string( $expiration ) || ! self::is_valid_datetime( $expiration ) ) {
			return self::invalid_field( 'expiration' );
		}

		$pin = $data['pin'] ?? null;
		if ( ! self::is_digits( $pin, 4, 4 ) ) {
			return self::invalid_field( 'pin' );
		}

		$dry_run = $data['dry_run'] ?? false;
		if ( ! is_bool( $dry_run ) ) {
			return self::invalid_field( 'dry_run' );
		}

		if ( null !== $level && ! array_key_exists( $level, Pino_Monday_Sync_Config::LEVEL_CONSTANTS ) ) {
			return pino_monday_sync_error( 'unknown_level', 'Unknown membership level.', 422 );
		}

		// Restrict stores and compares expiration dates as site-local wall-clock strings; do the same.
		if ( $expiration <= current_time( 'mysql' ) ) {
			return pino_monday_sync_error( 'expiration_in_past', 'Expiration must be later than now.', 422 );
		}

		return new self(
			$monday_item_id,
			$wp_user_id,
			$email,
			$names['first_name'],
			$names['last_name'],
			$level,
			$expiration,
			$pin,
			$dry_run
		);
	}

	/**
	 * Reads `monday_item_id` from a body that may be invalid or unauthenticated, for the log line only.
	 *
	 * @param string $raw Raw request body.
	 * @return string|null Digits only, or null.
	 */
	public static function peek_monday_item_id( string $raw ): ?string {
		$data  = json_decode( $raw, true );
		$value = is_array( $data ) ? ( $data['monday_item_id'] ?? null ) : null;

		return self::is_digits( $value, 1, 20 ) ? $value : null;
	}

	/**
	 * Reads `wp_user_id` from a body that may be invalid, for the log line only.
	 *
	 * @param string $raw Raw request body.
	 * @return int|null
	 */
	public static function peek_wp_user_id( string $raw ): ?int {
		$data  = json_decode( $raw, true );
		$value = is_array( $data ) ? ( $data['wp_user_id'] ?? null ) : null;

		return is_int( $value ) && $value > 0 ? $value : null;
	}

	/**
	 * Whether a value is a string of digits with a length in the given range.
	 *
	 * @param mixed $value Value to check.
	 * @param int   $min   Minimum length.
	 * @param int   $max   Maximum length.
	 * @return bool
	 */
	private static function is_digits( mixed $value, int $min, int $max ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A\d{' . $min . ',' . $max . '}\z/', $value );
	}

	/**
	 * Whether a string is an existing calendar date and time in `Y-m-d H:i:s` format.
	 *
	 * @param string $value Value to check.
	 * @return bool
	 */
	private static function is_valid_datetime( string $value ): bool {
		if ( 1 !== preg_match( '/\A(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})\z/', $value, $parts ) ) {
			return false;
		}

		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] )
			&& (int) $parts[4] < 24
			&& (int) $parts[5] < 60
			&& (int) $parts[6] < 60;
	}

	/**
	 * Builds a `400 invalid_field` error.
	 *
	 * @param string $field Name of the first invalid field.
	 * @return WP_Error
	 */
	private static function invalid_field( string $field ): WP_Error {
		return pino_monday_sync_error( 'invalid_field', 'Invalid or missing field.', 400, array( 'field' => $field ) );
	}
}
