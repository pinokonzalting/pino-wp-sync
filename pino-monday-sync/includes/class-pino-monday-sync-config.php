<?php
/**
 * Configuration from wp-config.php constants or the settings page options (spec section 3).
 *
 * @package Pino_Monday_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validated configuration: the token's SHA-256 hash and the Restrict level ID for each `level` value.
 *
 * Each setting comes from its wp-config.php constant when that is defined, otherwise from its option.
 */
final class Pino_Monday_Sync_Config {

	/**
	 * Token hash setting: constant and option name.
	 */
	public const TOKEN_HASH_CONSTANT = 'PINO_MONDAY_TOKEN_HASH';
	public const TOKEN_HASH_OPTION   = 'pino_monday_sync_token_hash';

	/**
	 * Option with the Unix time the token hash was last saved on the settings page.
	 */
	public const TOKEN_CHANGED_OPTION = 'pino_monday_sync_token_changed';

	/**
	 * Accepted `level` values, mapped to the constant holding the Restrict level ID.
	 */
	public const LEVEL_CONSTANTS = array(
		'standard' => 'PINO_LEVEL_STANDARD',
		'plus'     => 'PINO_LEVEL_PLUS',
		'premium'  => 'PINO_LEVEL_PREMIUM',
	);

	/**
	 * Accepted `level` values, mapped to the option holding the Restrict level ID.
	 */
	public const LEVEL_OPTIONS = array(
		'standard' => 'pino_monday_sync_level_standard',
		'plus'     => 'pino_monday_sync_level_plus',
		'premium'  => 'pino_monday_sync_level_premium',
	);

	/**
	 * Every option the plugin stores (all without autoload).
	 */
	public const OPTIONS = array(
		self::TOKEN_HASH_OPTION,
		self::TOKEN_CHANGED_OPTION,
		self::LEVEL_OPTIONS['standard'],
		self::LEVEL_OPTIONS['plus'],
		self::LEVEL_OPTIONS['premium'],
	);

	/**
	 * Constructor.
	 *
	 * @param string $token_hash Lowercase hex SHA-256 of the token.
	 * @param array  $level_ids  Restrict level ID per `level` value.
	 */
	private function __construct(
		private readonly string $token_hash,
		private readonly array $level_ids
	) {}

	/**
	 * Reads and validates every setting.
	 *
	 * The error's `detail` names the settings only, never their values: a value that is present but
	 * invalid is named after where it came from (constant or option); a setting that is in neither
	 * place is named after its constant.
	 *
	 * @return self|WP_Error `not_configured` (500) when anything is missing or invalid.
	 */
	public static function load(): self|WP_Error {
		$problems = array();

		$token_hash = null;
		$source     = self::source( self::TOKEN_HASH_CONSTANT, self::TOKEN_HASH_OPTION );
		if ( null === $source ) {
			$problems[] = 'missing:' . self::TOKEN_HASH_CONSTANT;
		} else {
			$token_hash = self::sha256_hex( $source['value'] );
			if ( null === $token_hash ) {
				$problems[] = 'invalid:' . $source['name'];
			}
		}

		$level_ids = array();
		foreach ( self::LEVEL_CONSTANTS as $level => $constant ) {
			$source = self::source( $constant, self::LEVEL_OPTIONS[ $level ] );
			if ( null === $source ) {
				$problems[] = 'missing:' . $constant;
				continue;
			}

			$level_id = self::positive_int( $source['value'] );
			if ( null === $level_id ) {
				$problems[] = 'invalid:' . $source['name'];
				continue;
			}

			if ( ! self::level_exists( $level_id ) ) {
				$problems[] = 'no_such_level:' . $source['name'];
				continue;
			}

			$level_ids[ $level ] = $level_id;
		}

		if ( $problems ) {
			return pino_monday_sync_error(
				'not_configured',
				'The endpoint is not configured.',
				500,
				array( 'detail' => implode( ',', $problems ) )
			);
		}

		return new self( $token_hash, $level_ids );
	}

	/**
	 * Lowercase hex SHA-256 of the token.
	 *
	 * @return string
	 */
	public function token_hash(): string {
		return $this->token_hash;
	}

	/**
	 * Restrict level ID for a validated `level` value.
	 *
	 * @param string $level One of the keys of LEVEL_CONSTANTS.
	 * @return int
	 */
	public function level_id( string $level ): int {
		return $this->level_ids[ $level ];
	}

	/**
	 * Where a setting's value comes from: the constant if defined, else the option if it is set.
	 *
	 * @param string $constant Constant name.
	 * @param string $option   Option name.
	 * @return array{name: string, value: mixed}|null Null when the setting is in neither place.
	 */
	public static function source( string $constant, string $option ): ?array {
		if ( defined( $constant ) ) {
			return array(
				'name'  => $constant,
				'value' => constant( $constant ),
			);
		}

		$value = get_option( $option, null );
		if ( null === $value || '' === $value || false === $value ) {
			return null;
		}

		return array(
			'name'  => $option,
			'value' => $value,
		);
	}

	/**
	 * Whether a Restrict membership level with this ID exists.
	 *
	 * @param int $level_id Level ID.
	 * @return bool
	 */
	public static function level_exists( int $level_id ): bool {
		return function_exists( 'rcp_get_membership_level' )
			&& rcp_get_membership_level( $level_id ) instanceof \RCP\Membership_Level;
	}

	/**
	 * Accepts a 64 character hex string (either case) and returns it in lowercase.
	 *
	 * @param mixed $value Setting value.
	 * @return string|null
	 */
	public static function sha256_hex( mixed $value ): ?string {
		if ( ! is_string( $value ) || ! preg_match( '/\A[0-9a-fA-F]{64}\z/', $value ) ) {
			return null;
		}

		return strtolower( $value );
	}

	/**
	 * Accepts an int, or a string of digits, greater than zero.
	 *
	 * @param mixed $value Setting value.
	 * @return int|null
	 */
	public static function positive_int( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : null;
		}

		if ( is_string( $value ) && ctype_digit( $value ) && (int) $value > 0 ) {
			return (int) $value;
		}

		return null;
	}
}
