<?php
/**
 * Settings page: token and level IDs (spec section 3).
 *
 * @package Pino_Monday_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Pino monday sync.
 *
 * Saving goes through an admin-post.php handler rather than the Settings API, so that the options are
 * stored without autoload, the token is hashed before anything is written, an empty token field keeps
 * the current hash, and settings defined as wp-config.php constants are never written.
 */
final class Pino_Monday_Sync_Settings {

	/**
	 * Page slug under Settings.
	 */
	public const PAGE = 'pino-monday-sync';

	/**
	 * admin-post.php action and nonce action.
	 */
	public const ACTION = 'pino_monday_sync_save';

	/**
	 * Capability needed to see the page and save it.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Shortest accepted token.
	 */
	public const MIN_TOKEN_LENGTH = 32;

	/**
	 * Form field names: the token and one field per `level` value.
	 */
	public const TOKEN_FIELD  = 'token';
	public const LEVEL_FIELDS = array(
		'standard' => 'level_standard',
		'plus'     => 'level_plus',
		'premium'  => 'level_premium',
	);

	/**
	 * Labels shown on the page, per `level` value.
	 */
	private const LEVEL_LABELS = array(
		'standard' => 'Standard',
		'plus'     => 'Plus',
		'premium'  => 'Premium',
	);

	/**
	 * Messages for the `pino-status` query argument after a save.
	 */
	private const STATUS_MESSAGES = array(
		'saved'           => array( 'success', 'Postavke su spremljene.' ),
		'token_too_short' => array( 'error', 'Token mora imati najmanje 32 znaka. Ništa nije spremljeno.' ),
		'unknown_level'   => array( 'error', 'Odabrani level ne postoji u Restrictu. Ništa nije spremljeno.' ),
	);

	/**
	 * Hooks the page and the save handler.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_post' ) );
	}

	/**
	 * Adds the page under Settings.
	 *
	 * @return void
	 */
	public static function add_page(): void {
		add_options_page( 'Pino monday sync', 'Pino monday sync', self::CAPABILITY, self::PAGE, array( self::class, 'render' ) );
	}

	/**
	 * admin-post.php handler: saves, then redirects back to the page with a status.
	 *
	 * A failed capability or nonce check stops with 403 and writes nothing.
	 *
	 * @return void
	 */
	public static function handle_post(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- save() checks the capability and the nonce first.
		$result = self::save( wp_unslash( $_POST ) );

		if ( is_wp_error( $result ) && in_array( $result->get_error_code(), array( 'forbidden', 'invalid_nonce' ), true ) ) {
			wp_die(
				esc_html( $result->get_error_message() ),
				'Pino monday sync',
				array(
					'response'  => 403,
					'back_link' => true,
				)
			);
		}

		$status = is_wp_error( $result ) ? $result->get_error_code() : 'saved';
		wp_safe_redirect( add_query_arg( 'pino-status', $status, self::page_url() ) );
		exit;
	}

	/**
	 * Checks and saves submitted settings for the current user. All or nothing.
	 *
	 * Capability first, then the nonce, then the values. Settings defined as constants are skipped.
	 * A non-empty token is trimmed, checked for length and stored only as its SHA-256 hash, together
	 * with the time of the change; an empty token keeps the current hash. An empty level choice
	 * removes that option. A level field that was not submitted is left as it is.
	 *
	 * @param array $input Unslashed form data (`_wpnonce`, `token`, `level_*`).
	 * @return true|WP_Error `forbidden`, `invalid_nonce`, `token_too_short` or `unknown_level`.
	 */
	public static function save( array $input ): true|WP_Error {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return new WP_Error( 'forbidden', 'Nemate ovlasti za promjenu ovih postavki.' );
		}

		$nonce = isset( $input['_wpnonce'] ) && is_string( $input['_wpnonce'] ) ? $input['_wpnonce'] : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			return new WP_Error( 'invalid_nonce', 'Sigurnosna provjera nije uspjela. Otvorite stranicu s postavkama ponovno i pokušajte još jednom.' );
		}

		$writes = array();

		if ( ! defined( Pino_Monday_Sync_Config::TOKEN_HASH_CONSTANT ) ) {
			$token = isset( $input[ self::TOKEN_FIELD ] ) && is_string( $input[ self::TOKEN_FIELD ] ) ? trim( $input[ self::TOKEN_FIELD ] ) : '';
			if ( '' !== $token ) {
				if ( strlen( $token ) < self::MIN_TOKEN_LENGTH ) {
					return new WP_Error( 'token_too_short', self::STATUS_MESSAGES['token_too_short'][1] );
				}

				$writes[ Pino_Monday_Sync_Config::TOKEN_HASH_OPTION ]    = hash( 'sha256', $token );
				$writes[ Pino_Monday_Sync_Config::TOKEN_CHANGED_OPTION ] = (string) time();
			}
			unset( $token );
		}

		foreach ( self::LEVEL_FIELDS as $level => $field ) {
			if ( defined( Pino_Monday_Sync_Config::LEVEL_CONSTANTS[ $level ] ) || ! array_key_exists( $field, $input ) ) {
				continue;
			}

			$option = Pino_Monday_Sync_Config::LEVEL_OPTIONS[ $level ];
			if ( '' === $input[ $field ] ) {
				$writes[ $option ] = null;
				continue;
			}

			$level_id = Pino_Monday_Sync_Config::positive_int( $input[ $field ] );
			if ( null === $level_id || ! Pino_Monday_Sync_Config::level_exists( $level_id ) ) {
				return new WP_Error( 'unknown_level', self::STATUS_MESSAGES['unknown_level'][1] );
			}

			$writes[ $option ] = (string) $level_id;
		}

		foreach ( $writes as $option => $value ) {
			if ( null === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value, false );
			}
		}

		return true;
	}

	/**
	 * Renders the page.
	 *
	 * Never prints the token or its hash: only whether a token is set and when it was last changed.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$levels = self::restrict_levels();

		echo '<div class="wrap"><h1>Pino monday sync</h1>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only selects which fixed message to show.
		$status = isset( $_GET['pino-status'] ) ? sanitize_key( wp_unslash( $_GET['pino-status'] ) ) : '';
		if ( isset( self::STATUS_MESSAGES[ $status ] ) ) {
			[ $type, $message ] = self::STATUS_MESSAGES[ $status ];
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $type ), esc_html( $message ) );
		}

		if ( is_wp_error( Pino_Monday_Sync_Config::load() ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( 'Sync još ne radi: potrebni su token i sva tri levela, a odabrani leveli moraju postojati u Restrictu.' ) . '</p></div>';
		}

		echo '<p>' . esc_html( 'Postavke za endpoint preko kojeg monday kreira i ažurira članove. Postavka definirana u wp-config.php ima prednost i ovdje se ne može mijenjati.' ) . '</p>';

		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::ACTION ) );
		wp_nonce_field( self::ACTION );

		echo '<table class="form-table" role="presentation"><tbody>';
		self::render_token_row();
		foreach ( self::LEVEL_FIELDS as $level => $field ) {
			self::render_level_row( $level, $field, $levels );
		}
		echo '</tbody></table>';

		submit_button( 'Spremi postavke' );
		echo '</form></div>';
	}

	/**
	 * Token row: read-only when the constant is defined, otherwise status plus an empty password field.
	 *
	 * @return void
	 */
	private static function render_token_row(): void {
		echo '<tr><th scope="row"><label for="pino-monday-sync-token">' . esc_html( 'Token' ) . '</label></th><td>';

		if ( defined( Pino_Monday_Sync_Config::TOKEN_HASH_CONSTANT ) ) {
			echo '<input type="password" id="pino-monday-sync-token" class="regular-text" value="" disabled> ';
			echo '<p class="description">' . esc_html( 'postavljeno u wp-config' ) . '</p></td></tr>';
			return;
		}

		$hash = get_option( Pino_Monday_Sync_Config::TOKEN_HASH_OPTION, '' );
		if ( is_string( $hash ) && '' !== $hash ) {
			$changed = (int) get_option( Pino_Monday_Sync_Config::TOKEN_CHANGED_OPTION, 0 );
			$status  = $changed > 0
				? sprintf( 'Token je postavljen. Zadnja promjena: %s.', wp_date( 'j. n. Y. \u H:i', $changed ) )
				: 'Token je postavljen.';
		} else {
			$status = 'Token nije postavljen.';
		}
		echo '<p><strong>' . esc_html( $status ) . '</strong></p>';

		printf(
			'<input type="password" id="pino-monday-sync-token" name="%s" class="regular-text" value="" autocomplete="new-password" spellcheck="false">',
			esc_attr( self::TOKEN_FIELD )
		);
		echo '<p class="description">' . esc_html( 'Upišite novi token (najmanje 32 znaka) samo kad ga mijenjate; prazno polje zadržava postojeći. Isti token mora biti postavljen na monday strani. Token se ne sprema i ne prikazuje, sprema se samo njegov hash.' ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * Level row: dropdown of Restrict levels, read-only when the constant is defined.
	 *
	 * @param string                     $level  `level` value.
	 * @param string                     $field  Form field name.
	 * @param array<int, string>|null    $levels Level labels by ID, or null when Restrict is not active.
	 * @return void
	 */
	private static function render_level_row( string $level, string $field, ?array $levels ): void {
		$id       = 'pino-monday-sync-' . $field;
		$constant = Pino_Monday_Sync_Config::LEVEL_CONSTANTS[ $level ];
		$is_const = defined( $constant );

		printf( '<tr><th scope="row"><label for="%s">%s</label></th><td>', esc_attr( $id ), esc_html( self::LEVEL_LABELS[ $level ] ) );

		if ( null === $levels ) {
			echo '<p>' . esc_html( 'Kadence Memberships nije aktivan, pa se leveli ne mogu odabrati.' ) . '</p></td></tr>';
			return;
		}

		$source   = Pino_Monday_Sync_Config::source( $constant, Pino_Monday_Sync_Config::LEVEL_OPTIONS[ $level ] );
		$selected = null === $source ? null : Pino_Monday_Sync_Config::positive_int( $source['value'] );

		if ( $is_const ) {
			printf( '<select id="%s" disabled>', esc_attr( $id ) );
		} else {
			printf( '<select id="%s" name="%s">', esc_attr( $id ), esc_attr( $field ) );
		}

		echo '<option value="">' . esc_html( '— odaberite level —' ) . '</option>';
		foreach ( $levels as $level_id => $label ) {
			printf( '<option value="%d"%s>%s</option>', (int) $level_id, selected( $selected, $level_id, false ), esc_html( $label ) );
		}
		if ( $is_const && null !== $selected && ! isset( $levels[ $selected ] ) ) {
			printf( '<option value="%d" selected>%s</option>', (int) $selected, esc_html( sprintf( 'ID %d (ne postoji u Restrictu)', $selected ) ) );
		}
		echo '</select>';

		if ( $is_const ) {
			echo '<p class="description">' . esc_html( 'postavljeno u wp-config' ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Restrict membership levels as "Name (ID n)" by ID, or null when Restrict is not active.
	 *
	 * @return array<int, string>|null
	 */
	private static function restrict_levels(): ?array {
		if ( ! function_exists( 'rcp_get_membership_levels' ) ) {
			return null;
		}

		$labels = array();
		foreach ( (array) rcp_get_membership_levels( array( 'number' => 999 ) ) as $level ) {
			if ( ! $level instanceof \RCP\Membership_Level ) {
				continue;
			}

			$label = sprintf( '%s (ID %d)', $level->get_name(), $level->get_id() );
			if ( 'active' !== $level->get_status() ) {
				$label .= ' – neaktivan';
			}
			$labels[ (int) $level->get_id() ] = $label;
		}

		return $labels;
	}

	/**
	 * URL of the settings page.
	 *
	 * @return string
	 */
	public static function page_url(): string {
		return add_query_arg( 'page', self::PAGE, admin_url( 'options-general.php' ) );
	}
}
