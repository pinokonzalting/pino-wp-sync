<?php
/**
 * Configuration from wp-config.php constants (spec section 3).
 *
 * @package Pino_Monday_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validated configuration: the shared secret and the Restrict level ID for each `level` value.
 */
final class Pino_Monday_Sync_Config {

	/**
	 * Accepted `level` values, mapped to the constant holding the Restrict level ID.
	 */
	public const LEVEL_CONSTANTS = array(
		'standard' => 'PINO_LEVEL_STANDARD',
		'plus'     => 'PINO_LEVEL_PLUS',
		'premium'  => 'PINO_LEVEL_PREMIUM',
	);

	/**
	 * Constructor.
	 *
	 * @param string $secret    Shared HMAC secret.
	 * @param array  $level_ids Restrict level ID per `level` value.
	 */
	private function __construct(
		private readonly string $secret,
		private readonly array $level_ids
	) {}

	/**
	 * Reads and validates the constants.
	 *
	 * The error's `detail` names the missing or invalid constants only, never their values.
	 *
	 * @return self|WP_Error `not_configured` (500) when anything is missing or invalid.
	 */
	public static function load(): self|WP_Error {
		$problems = array();

		$secret = defined( 'PINO_MONDAY_SECRET' ) ? constant( 'PINO_MONDAY_SECRET' ) : null;
		if ( ! defined( 'PINO_MONDAY_SECRET' ) ) {
			$problems[] = 'missing:PINO_MONDAY_SECRET';
		} elseif ( ! is_string( $secret ) || '' === $secret ) {
			$problems[] = 'invalid:PINO_MONDAY_SECRET';
		}

		$level_ids = array();
		foreach ( self::LEVEL_CONSTANTS as $level => $constant ) {
			if ( ! defined( $constant ) ) {
				$problems[] = 'missing:' . $constant;
				continue;
			}

			$level_id = self::positive_int( constant( $constant ) );
			if ( null === $level_id ) {
				$problems[] = 'invalid:' . $constant;
				continue;
			}

			if ( ! rcp_get_membership_level( $level_id ) instanceof \RCP\Membership_Level ) {
				$problems[] = 'no_such_level:' . $constant;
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

		return new self( $secret, $level_ids );
	}

	/**
	 * Shared HMAC secret.
	 *
	 * @return string
	 */
	public function secret(): string {
		return $this->secret;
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
	 * Accepts an int, or a string of digits, greater than zero.
	 *
	 * @param mixed $value Constant value.
	 * @return int|null
	 */
	private static function positive_int( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : null;
		}

		if ( is_string( $value ) && ctype_digit( $value ) && (int) $value > 0 ) {
			return (int) $value;
		}

		return null;
	}
}
