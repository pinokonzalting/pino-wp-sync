<?php
/**
 * User, customer, membership and PIN note processing (spec section 5).
 *
 * @package Pino_Monday_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Brings a member's WP user, Restrict customer and membership to the requested state.
 *
 * Work is split in two steps. `plan()` only reads and decides what would change; `apply()` performs
 * the writes. A dry run returns the plan's response without calling `apply()`.
 *
 * Restrict's `is_active()`, `is_expired()`, `is_trialing()` and `is_paid()` mark a membership whose
 * date has passed as expired (which sends the expiry e-mail), so this class only uses the plain
 * getters `get_status()`, `get_object_id()`, `get_expiration_date( false )`, `get_notes()` and
 * `get_last_login( false )`.
 */
final class Pino_Monday_Sync_Sync {

	/**
	 * Seconds to wait for the write lock before giving up with `internal_error`.
	 */
	private const LOCK_TIMEOUT = 10;

	/**
	 * Warnings for the log line (codes only, never personal data).
	 *
	 * @var string[]
	 */
	private array $warnings = array();

	/**
	 * Constructor.
	 *
	 * @param Pino_Monday_Sync_Config $config Validated configuration.
	 */
	public function __construct( private readonly Pino_Monday_Sync_Config $config ) {}

	/**
	 * Warnings collected while processing, for the log line.
	 *
	 * @return string[]
	 */
	public function warnings(): array {
		return $this->warnings;
	}

	/**
	 * Processes a validated request.
	 *
	 * Real calls run under a MySQL named lock, so a monday retry that overlaps a slow first call
	 * cannot create a second user or membership.
	 *
	 * @param Pino_Monday_Sync_Request $request Validated request.
	 * @return array|WP_Error Response body for 200, or an error.
	 */
	public function run( Pino_Monday_Sync_Request $request ): array|WP_Error {
		if ( $request->dry_run ) {
			$plan = $this->plan( $request );

			return is_wp_error( $plan ) ? $plan : $this->respond( $plan, self::ids_of( $plan ), true );
		}

		if ( ! $this->lock() ) {
			return self::internal_error( 'lock_timeout' );
		}

		try {
			$plan = $this->plan( $request );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}

			$applied = $this->apply( $plan, $request );
			if ( is_wp_error( $applied ) ) {
				return $applied;
			}

			return $this->respond( $applied['plan'], $applied['ids'], false );
		} finally {
			$this->unlock();
		}
	}

	/**
	 * Finds the user (spec 5.1) and works out everything that would change. Read-only.
	 *
	 * @param Pino_Monday_Sync_Request $request Validated request.
	 * @return array|WP_Error Plan, or `wp_user_not_found` / `email_conflict` / `level_required`.
	 */
	private function plan( Pino_Monday_Sync_Request $request ): array|WP_Error {
		$this->warnings = array();

		if ( null !== $request->wp_user_id ) {
			$user = get_userdata( $request->wp_user_id );
			if ( ! $user instanceof WP_User ) {
				return pino_monday_sync_error( 'wp_user_not_found', 'No WordPress user with this ID.', 422 );
			}

			return $this->plan_existing_user( $request, $user );
		}

		$user = get_user_by( 'email', $request->email );

		return $user instanceof WP_User
			? $this->plan_existing_user( $request, $user )
			: $this->plan_new_user( $request );
	}

	/**
	 * Plan for a member without a WP user: create everything.
	 *
	 * @param Pino_Monday_Sync_Request $request Validated request.
	 * @return array|WP_Error Plan, or `level_required`.
	 */
	private function plan_new_user( Pino_Monday_Sync_Request $request ): array|WP_Error {
		if ( null === $request->level ) {
			return self::level_required();
		}

		return array(
			'user'               => null,
			'email_change'       => false,
			'name_changes'       => array(),
			'customer'           => null,
			'membership'         => null,
			'membership_changes' => $this->target_membership( $request, null ),
			'pin_note'           => true,
			'had_access'         => false,
			'is_new_user'        => true,
		);
	}

	/**
	 * Plan for an existing WP user (spec 5.2 to 5.5).
	 *
	 * @param Pino_Monday_Sync_Request $request Validated request.
	 * @param WP_User                  $user    The member's user.
	 * @return array|WP_Error Plan, or `email_conflict` / `level_required`.
	 */
	private function plan_existing_user( Pino_Monday_Sync_Request $request, WP_User $user ): array|WP_Error {
		$email_change = 0 !== strcasecmp( $user->user_email, $request->email );
		if ( $email_change ) {
			$owner = get_user_by( 'email', $request->email );
			if ( $owner instanceof WP_User && (int) $owner->ID !== (int) $user->ID ) {
				return pino_monday_sync_error(
					'email_conflict',
					'Email already belongs to another user.',
					409,
					array( 'conflicting_wp_user_id' => (int) $owner->ID )
				);
			}
		}

		$name_changes = array();
		$names        = array(
			'first_name' => $request->first_name,
			'last_name'  => $request->last_name,
		);
		foreach ( $names as $key => $value ) {
			if ( null !== $value && self::stored_form( $key, $value ) !== (string) get_user_meta( $user->ID, $key, true ) ) {
				$name_changes[ $key ] = $value;
			}
		}
		// Spec 5.3: a changed first name also becomes the display name. Nothing else touches display_name.
		if ( isset( $name_changes['first_name'] ) ) {
			$name_changes['display_name'] = $name_changes['first_name'];
		}

		$customer   = rcp_get_customer_by_user_id( $user->ID );
		$customer   = $customer instanceof RCP_Customer ? $customer : null;
		$membership = null === $customer ? null : $this->newest_membership( $customer );
		if ( null === $membership && null === $request->level ) {
			return self::level_required();
		}
		$target = $this->target_membership( $request, $membership );

		return array(
			'user'               => $user,
			'email_change'       => $email_change,
			'name_changes'       => $name_changes,
			'customer'           => $customer,
			'membership'         => $membership,
			'membership_changes' => null === $membership ? $target : self::membership_diff( $membership, $target ),
			'pin_note'           => null === $customer || ! self::notes_have_pin( (string) $customer->get_notes(), $request->pin ),
			'had_access'         => self::had_access( $membership ),
			'is_new_user'        => null === $customer || '' === (string) $customer->get_last_login( false ),
		);
	}

	/**
	 * Performs the writes of a plan.
	 *
	 * @param array                    $plan    Plan from `plan()`.
	 * @param Pino_Monday_Sync_Request $request Validated request.
	 * @param bool                     $retried Whether this is the second attempt after the e-mail race.
	 * @return array|WP_Error `plan` (the plan that was applied) and `ids`, or an error.
	 */
	private function apply( array $plan, Pino_Monday_Sync_Request $request, bool $retried = false ): array|WP_Error {
		$user = $plan['user'];

		if ( null === $user ) {
			$user_id = $this->create_user( $request );
			if ( is_wp_error( $user_id ) ) {
				// Spec 5.3: the e-mail was registered since the lookup; continue with that user, once.
				// wp_insert_user() checks the login before the e-mail, so a race can surface as either code.
				$race_codes = array( 'existing_user_email', 'existing_user_login' );
				if ( in_array( $user_id->get_error_code(), $race_codes, true ) && ! $retried ) {
					$existing = get_user_by( 'email', $request->email );
					if ( $existing instanceof WP_User ) {
						$plan = $this->plan_existing_user( $request, $existing );

						return is_wp_error( $plan ) ? $plan : $this->apply( $plan, $request, true );
					}
				}

				return self::internal_error( 'wp_insert_user:' . $user_id->get_error_code() );
			}

			$user = get_userdata( $user_id );
			if ( ! $user instanceof WP_User ) {
				return self::internal_error( 'wp_insert_user:not_found' );
			}
		} elseif ( $plan['email_change'] || $plan['name_changes'] ) {
			$updated = $this->update_user( $user, $plan, $request );
			if ( is_wp_error( $updated ) ) {
				return self::internal_error( 'wp_update_user:' . $updated->get_error_code() );
			}
		}

		$customer = $plan['customer'];
		if ( null === $customer ) {
			$customer_id = rcp_add_customer( array( 'user_id' => $user->ID ) );
			$customer    = $customer_id ? rcp_get_customer( $customer_id ) : false;
			if ( ! $customer instanceof RCP_Customer ) {
				return self::internal_error( 'rcp_add_customer' );
			}
		}

		$membership = $plan['membership'];
		$changes    = $plan['membership_changes'];
		if ( null === $membership ) {
			// Status "active" makes Restrict run activate(), which sends its "activated" e-mails.
			$membership_id = rcp_add_membership( array( 'customer_id' => $customer->get_id() ) + $changes );
			if ( ! $membership_id ) {
				return self::internal_error( 'rcp_add_membership' );
			}
		} else {
			$membership_id = $membership->get_id();
			// One update() call, so Restrict's transition hooks already see the new expiration date.
			if ( $changes && ! $membership->update( $changes ) ) {
				return self::internal_error( 'rcp_update_membership' );
			}
		}

		if ( $plan['pin_note'] ) {
			$added = $this->add_pin_note( (int) $customer->get_id(), $request );
			if ( is_wp_error( $added ) ) {
				return $added;
			}
		}

		return array(
			'plan' => $plan,
			'ids'  => array(
				'wp_user_id'    => (int) $user->ID,
				'customer_id'   => (int) $customer->get_id(),
				'membership_id' => (int) $membership_id,
			),
		);
	}

	/**
	 * Creates the WP user (spec 5.3). WordPress sends no "new user" e-mail from wp_insert_user().
	 *
	 * With `first_name`, the display name is the first name; without it, WordPress picks its default.
	 *
	 * @param Pino_Monday_Sync_Request $request Validated request.
	 * @return int|WP_Error New user ID, or the error from wp_insert_user().
	 */
	private function create_user( Pino_Monday_Sync_Request $request ): int|WP_Error {
		$userdata = array(
			'user_login' => $this->pick_login( $request->email ),
			'user_email' => $request->email,
			'first_name' => (string) $request->first_name,
			'last_name'  => (string) $request->last_name,
		);
		if ( null !== $request->first_name ) {
			$userdata['display_name'] = $request->first_name;
		}

		// wp_insert_user() expects slashed data, like wp_create_user() passes it.
		$userdata              = wp_slash( $userdata );
		$userdata['user_pass'] = wp_generate_password( 32 );

		return wp_insert_user( $userdata );
	}

	/**
	 * Updates the e-mail and names of an existing user (spec 5.2, 5.3). `user_login` never changes.
	 *
	 * @param WP_User                  $user    The member's user.
	 * @param array                    $plan    Plan from `plan()`.
	 * @param Pino_Monday_Sync_Request $request Validated request.
	 * @return int|WP_Error
	 */
	private function update_user( WP_User $user, array $plan, Pino_Monday_Sync_Request $request ): int|WP_Error {
		$userdata = $plan['name_changes'];
		if ( $plan['email_change'] ) {
			$userdata['user_email'] = $request->email;
		}

		$userdata       = wp_slash( $userdata );
		$userdata['ID'] = $user->ID;

		// Spec 8: the plugin sends no e-mails, so skip WordPress's "Email Changed" notice for this call only.
		$skip_notice = static fn() => false;
		add_filter( 'send_email_change_email', $skip_notice, PHP_INT_MAX );

		try {
			return wp_update_user( $userdata );
		} finally {
			remove_filter( 'send_email_change_email', $skip_notice, PHP_INT_MAX );
		}
	}

	/**
	 * Adds the PIN note to the customer (spec 5.5) and confirms it was saved.
	 *
	 * @param int                      $customer_id Customer ID.
	 * @param Pino_Monday_Sync_Request $request     Validated request.
	 * @return true|WP_Error
	 */
	private function add_pin_note( int $customer_id, Pino_Monday_Sync_Request $request ): true|WP_Error {
		// Reload: Restrict's own hooks may have added customer notes while the membership was written,
		// and add_note() saves the whole notes string it holds.
		$customer = rcp_get_customer( $customer_id );
		if ( ! $customer instanceof RCP_Customer ) {
			return self::internal_error( 'add_note:customer' );
		}

		$customer->add_note( sprintf( 'PIN: %s (monday item %s)', $request->pin, $request->monday_item_id ) );

		// add_note() always returns true, so read the notes back.
		$saved = rcp_get_customer( $customer_id );
		if ( ! $saved instanceof RCP_Customer || ! self::notes_have_pin( (string) $saved->get_notes(), $request->pin ) ) {
			return self::internal_error( 'add_note' );
		}

		return true;
	}

	/**
	 * Builds the 200 response body (spec 6.1, 5.6).
	 *
	 * @param array $plan    The plan that was applied, or would be applied in a dry run.
	 * @param array $ids     `wp_user_id`, `customer_id`, `membership_id`; null for records not created yet.
	 * @param bool  $dry_run Whether this was a dry run.
	 * @return array
	 */
	private function respond( array $plan, array $ids, bool $dry_run ): array {
		$changes = array();
		if ( null === $plan['user'] || $plan['email_change'] || $plan['name_changes'] ) {
			$changes[] = 'user';
		}
		if ( null === $plan['customer'] ) {
			$changes[] = 'customer';
		}
		if ( $plan['membership_changes'] ) {
			$changes[] = 'membership';
		}
		if ( $plan['pin_note'] ) {
			$changes[] = 'pin_note';
		}

		if ( null === $plan['user'] ) {
			$action = 'created';
		} elseif ( ! $plan['had_access'] ) {
			// Without access before the call, the membership always changes, so this never means "nothing written".
			$action = 'reactivated';
		} elseif ( $changes ) {
			$action = 'updated';
		} else {
			$action = 'unchanged';
		}

		return array(
			'action'        => $action,
			'wp_user_id'    => $ids['wp_user_id'],
			'customer_id'   => $ids['customer_id'],
			'membership_id' => $ids['membership_id'],
			'is_new_user'   => $plan['is_new_user'],
			'changes'       => $changes,
			'dry_run'       => $dry_run,
		);
	}

	/**
	 * Target membership state (spec 5.4). Without `level`, the membership keeps its current level.
	 *
	 * @param Pino_Monday_Sync_Request $request    Validated request.
	 * @param RCP_Membership|null      $membership Existing membership; never null when `level` is null (see `level_required`).
	 * @return array Restrict membership columns.
	 */
	private function target_membership( Pino_Monday_Sync_Request $request, ?RCP_Membership $membership ): array {
		return array(
			'object_id'       => null === $request->level
				? (int) $membership->get_object_id()
				: $this->config->level_id( $request->level ),
			'status'          => 'active',
			'expiration_date' => $request->expiration,
		);
	}

	/**
	 * The customer's newest enabled membership (highest ID). Logs a warning when there is more than one.
	 *
	 * @param RCP_Customer $customer Customer.
	 * @return RCP_Membership|null
	 */
	private function newest_membership( RCP_Customer $customer ): ?RCP_Membership {
		$memberships = $customer->get_memberships(
			array(
				'orderby' => 'id',
				'order'   => 'DESC',
			)
		);

		if ( ! is_array( $memberships ) || ! $memberships ) {
			return null;
		}

		if ( count( $memberships ) > 1 ) {
			$this->warnings[] = 'multiple_memberships:' . count( $memberships );
		}

		$newest = reset( $memberships );

		return $newest instanceof RCP_Membership ? $newest : null;
	}

	/**
	 * Fields of the target state that differ from the membership.
	 *
	 * @param RCP_Membership $membership Existing membership.
	 * @param array          $target     Target state.
	 * @return array Only the columns to update.
	 */
	private static function membership_diff( RCP_Membership $membership, array $target ): array {
		$current = array(
			'object_id'       => (int) $membership->get_object_id(),
			'status'          => (string) $membership->get_status(),
			'expiration_date' => (string) $membership->get_expiration_date( false ),
		);

		$changes = array();
		foreach ( $target as $key => $value ) {
			if ( $current[ $key ] !== $value ) {
				$changes[ $key ] = $value;
			}
		}

		return $changes;
	}

	/**
	 * Whether the member had access before the call: status `active` and the expiration not passed.
	 *
	 * Missing, expired, cancelled and pending memberships, and active ones whose date has passed but
	 * which Restrict has not marked expired yet, count as no access.
	 *
	 * @param RCP_Membership|null $membership Existing membership.
	 * @return bool
	 */
	private static function had_access( ?RCP_Membership $membership ): bool {
		if ( null === $membership || 'active' !== $membership->get_status() ) {
			return false;
		}

		$expiration = (string) $membership->get_expiration_date( false );

		return 'none' === $expiration || $expiration >= current_time( 'mysql' );
	}

	/**
	 * Whether the customer notes already contain "PIN: {pin}".
	 *
	 * @param string $notes Customer notes.
	 * @param string $pin   Four digits.
	 * @return bool
	 */
	private static function notes_have_pin( string $notes, string $pin ): bool {
		return 1 === preg_match( '/(?<!\d)PIN: ' . preg_quote( $pin, '/' ) . '(?!\d)/', $notes );
	}

	/**
	 * The value WordPress would store for a name, so unchanged names never count as a change.
	 *
	 * Mirrors wp_insert_user(): slashed input, the `pre_user_{$key}` filters, then unslashed by update_user_meta().
	 *
	 * @param string $key   `first_name` or `last_name`.
	 * @param string $value Name from the request.
	 * @return string
	 */
	private static function stored_form( string $key, string $value ): string {
		/** This filter is documented in wp-includes/user.php */
		return (string) wp_unslash( apply_filters( "pre_user_{$key}", wp_slash( $value ) ) );
	}

	/**
	 * Login for a new user: the e-mail, or `{e-mail}-2`, `-3`, ... when that login is taken or too long.
	 *
	 * @param string $email Validated e-mail.
	 * @return string
	 */
	private function pick_login( string $email ): string {
		$base      = sanitize_user( $email, true );
		$base      = '' === $base ? 'member' : $base;
		$candidate = $base;

		for ( $n = 2; mb_strlen( $candidate ) > 60 || username_exists( $candidate ); $n++ ) {
			$suffix    = '-' . $n;
			$candidate = mb_substr( $base, 0, 60 - strlen( $suffix ) ) . $suffix;
		}

		return $candidate;
	}

	/**
	 * IDs of the records that already exist, for a dry run.
	 *
	 * @param array $plan Plan from `plan()`.
	 * @return array
	 */
	private static function ids_of( array $plan ): array {
		return array(
			'wp_user_id'    => $plan['user'] ? (int) $plan['user']->ID : null,
			'customer_id'   => $plan['customer'] ? (int) $plan['customer']->get_id() : null,
			'membership_id' => $plan['membership'] ? (int) $plan['membership']->get_id() : null,
		);
	}

	/**
	 * Takes the server-wide write lock.
	 *
	 * @return bool
	 */
	private function lock(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock, not data.
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', self::lock_name(), self::LOCK_TIMEOUT ) );

		return '1' === (string) $locked;
	}

	/**
	 * Releases the write lock.
	 *
	 * @return void
	 */
	private function unlock(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock, not data.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name() ) );
	}

	/**
	 * Lock name, scoped to this site's table prefix (named locks are server-wide).
	 *
	 * @return string
	 */
	private static function lock_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'pino_monday_sync';
	}

	/**
	 * Builds a `422 level_required`: no `level` for a member without a membership (spec 5.4). Nothing is written.
	 *
	 * @return WP_Error
	 */
	private static function level_required(): WP_Error {
		return pino_monday_sync_error( 'level_required', 'Level is required for a member without a membership.', 422 );
	}

	/**
	 * Builds a `500 internal_error`; `detail` goes to the log only.
	 *
	 * @param string $detail Short error code.
	 * @return WP_Error
	 */
	private static function internal_error( string $detail ): WP_Error {
		return pino_monday_sync_error( 'internal_error', 'Internal error.', 500, array( 'detail' => $detail ) );
	}
}
