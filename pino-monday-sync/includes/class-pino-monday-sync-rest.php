<?php
/**
 * REST route, error bodies and the log line (spec sections 4, 6 and 7).
 *
 * @package Pino_Monday_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * POST /wp-json/pino/v1/membership
 */
final class Pino_Monday_Sync_Rest {

	/**
	 * Route namespace.
	 */
	public const ROUTE_NAMESPACE = 'pino/v1';

	/**
	 * Route path.
	 */
	public const ROUTE = '/membership';

	/**
	 * Configuration loaded in the permission check.
	 *
	 * @var Pino_Monday_Sync_Config|null
	 */
	private ?Pino_Monday_Sync_Config $config = null;

	/**
	 * `monday_item_id` for the log line (digits only).
	 *
	 * @var string|null
	 */
	private ?string $log_item_id = null;

	/**
	 * `wp_user_id` for the log line.
	 *
	 * @var int|null
	 */
	private ?int $log_user_id = null;

	/**
	 * Extra codes for the log line's `detail=` field.
	 *
	 * @var string[]
	 */
	private array $log_details = array();

	/**
	 * Registers the route and the two filters that keep its responses in the spec's shape.
	 *
	 * @return void
	 */
	public function register(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);

		add_filter( 'rest_request_before_callbacks', array( $this, 'before_callbacks' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'after_callbacks' ), 10, 3 );
	}

	/**
	 * Permission callback: configuration first (500 `not_configured`), then the token (401).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public function permission( WP_REST_Request $request ): true|WP_Error {
		$config = Pino_Monday_Sync_Config::load();
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		$this->config = $config;

		return Pino_Monday_Sync_Auth::verify( $request, $config->token_hash() );
	}

	/**
	 * Route callback.
	 *
	 * @param WP_REST_Request $request Incoming, authenticated request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$this->log_user_id = Pino_Monday_Sync_Request::peek_wp_user_id( $request->get_body() );

		try {
			$input = Pino_Monday_Sync_Request::from_body( $request->get_body() );
			if ( is_wp_error( $input ) ) {
				return $input;
			}

			$config = $this->config ?? Pino_Monday_Sync_Config::load();
			if ( is_wp_error( $config ) ) {
				return $config;
			}

			if ( $input->dry_run ) {
				$this->log_details[] = 'dry_run';
			}

			$sync              = new Pino_Monday_Sync_Sync( $config );
			$result            = $sync->run( $input );
			$this->log_details = array_merge( $this->log_details, $sync->warnings() );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$this->log_user_id = $result['wp_user_id'];

			return new WP_REST_Response( $result, 200 );
		} catch ( Throwable $e ) {
			return pino_monday_sync_error( 'internal_error', 'Internal error.', 500, array( 'detail' => 'exception:' . get_class( $e ) ) );
		}
	}

	/**
	 * Runs before the permission check for every matched route.
	 *
	 * For this route it resets the log state, and drops WordPress's own `rest_invalid_json` error: that
	 * error would otherwise skip the token check and answer with a code the spec doesn't know.
	 * The callback then reports the body as `400 invalid_body` after the token has been checked.
	 *
	 * @param mixed $response Response so far: null, or an error found while parsing the request.
	 * @param mixed $handler  Matched route handler.
	 * @param mixed $request  Incoming request.
	 * @return mixed
	 */
	public function before_callbacks( $response, $handler, $request ) {
		if ( ! $this->is_ours( $handler ) ) {
			return $response;
		}

		$this->config      = null;
		$this->log_user_id = null;
		$this->log_details = array();
		$this->log_item_id = $request instanceof WP_REST_Request
			? Pino_Monday_Sync_Request::peek_monday_item_id( $request->get_body() )
			: null;

		if ( is_wp_error( $response ) && 'rest_invalid_json' === $response->get_error_code() ) {
			return null;
		}

		return $response;
	}

	/**
	 * Runs after the callback (or after a failed permission check) for every matched route.
	 *
	 * For this route it turns errors into the spec 6.2 body, `{code, message, field?, conflicting_wp_user_id?}`,
	 * instead of WordPress's `{code, message, data}`, and writes the call's single log line.
	 *
	 * @param mixed $response Callback result or error.
	 * @param mixed $handler  Matched route handler.
	 * @param mixed $request  Incoming request.
	 * @return mixed
	 */
	public function after_callbacks( $response, $handler, $request ) {
		if ( ! $this->is_ours( $handler ) ) {
			return $response;
		}

		if ( is_wp_error( $response ) ) {
			$data = $response->get_error_data();
			$data = is_array( $data ) ? $data : array();
			$body = array(
				'code'    => (string) $response->get_error_code(),
				'message' => $response->get_error_message(),
			);

			foreach ( array( 'field', 'conflicting_wp_user_id' ) as $key ) {
				if ( isset( $data[ $key ] ) ) {
					$body[ $key ] = $data[ $key ];
				}
			}

			if ( isset( $data['field'] ) ) {
				$this->log_details[] = 'field:' . $data['field'];
			}
			if ( isset( $data['detail'] ) ) {
				$this->log_details[] = (string) $data['detail'];
			}

			$this->write_log( 'code=' . $body['code'] );

			return new WP_REST_Response( $body, (int) ( $data['status'] ?? 500 ) );
		}

		$data   = $response instanceof WP_REST_Response ? $response->get_data() : $response;
		$action = is_array( $data ) && isset( $data['action'] ) ? (string) $data['action'] : '-';
		$this->write_log( 'action=' . $action );

		return $response;
	}

	/**
	 * Whether a matched handler is this route's.
	 *
	 * @param mixed $handler Matched route handler.
	 * @return bool
	 */
	private function is_ours( $handler ): bool {
		return is_array( $handler )
			&& isset( $handler['callback'] )
			&& is_array( $handler['callback'] )
			&& ( $handler['callback'][0] ?? null ) === $this;
	}

	/**
	 * Writes the call's log line (spec 7): monday_item_id, action or error code, wp_user_id.
	 *
	 * Never the token, its hash, the PIN or e-mail. `detail=` carries internal codes only.
	 *
	 * @param string $outcome `action=...` or `code=...`.
	 * @return void
	 */
	private function write_log( string $outcome ): void {
		$line = sprintf(
			'[pino-monday-sync] monday_item_id=%s %s wp_user_id=%s',
			$this->log_item_id ?? '-',
			$outcome,
			null === $this->log_user_id ? '-' : (string) $this->log_user_id
		);

		if ( $this->log_details ) {
			$line .= ' detail=' . preg_replace( '/[^A-Za-z0-9_:.,\\\\-]/', '', implode( ',', $this->log_details ) );
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logging to error_log is required by the spec.
		error_log( $line );
	}
}
