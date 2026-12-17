<?php
/**
 * Connection configuration and the signed remote HTTP client.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Connection {
	const OPTION = 'wpsync_connections';

	/**
	 * Returns records without exposing decryptable values to an admin view.
	 *
	 * @return array
	 */
	public static function all() {
		$connections = get_option( self::OPTION, array() );
		return is_array( $connections ) ? $connections : array();
	}

	/**
	 * @param string $id Connection ID.
	 * @param bool   $with_secrets Whether to decrypt secrets.
	 * @return array|WP_Error|null
	 */
	public static function get( $id, $with_secrets = false ) {
		$connections = self::all();
		if ( empty( $connections[ $id ] ) || ! is_array( $connections[ $id ] ) ) {
			return null;
		}

		$connection = $connections[ $id ];
		if ( ! $with_secrets ) {
			unset( $connection['incoming_secret'], $connection['outbound_secret'] );
			return $connection;
		}

		foreach ( array( 'incoming_secret', 'outbound_secret' ) as $key ) {
			$secret = WPSS_Crypto::decrypt( $connection[ $key ] ?? '' );
			if ( is_wp_error( $secret ) ) {
				return $secret;
			}
			$connection[ $key ] = $secret;
		}
		return $connection;
	}

	/**
	 * Locates the configured sender for an incoming REST request.
	 *
	 * @param string $remote_site_id Sender's immutable site ID.
	 * @return array|WP_Error|null
	 */
	public static function by_remote_site_id( $remote_site_id ) {
		foreach ( self::all() as $id => $connection ) {
			if ( ! empty( $connection['enabled'] ) && hash_equals( (string) ( $connection['remote_site_id'] ?? '' ), (string) $remote_site_id ) ) {
				return self::get( $id, true );
			}
		}
		return null;
	}

	/**
	 * Creates or updates a pairing. Both per-connection secrets must be entered
	 * explicitly and are encrypted at rest before the option is persisted.
	 *
	 * @param array  $input Untrusted form data.
	 * @param string $id Existing ID, if any.
	 * @return string|WP_Error Connection ID.
	 */
	public static function save( array $input, $id = '' ) {
		$connections = self::all();
		$existing    = $id && isset( $connections[ $id ] ) ? $connections[ $id ] : array();
		$remote_url  = esc_url_raw( trim( (string) ( $input['remote_url'] ?? '' ) ) );
		$remote_host = wp_parse_url( $remote_url, PHP_URL_HOST );

		if ( ! $remote_host || 'https' !== strtolower( (string) wp_parse_url( $remote_url, PHP_URL_SCHEME ) ) ) {
			return new WP_Error( 'wpsync_https_required', __( 'A connection must use a valid HTTPS URL.', 'wp-selective-sync' ) );
		}

		$remote_site_id = preg_replace( '/[^a-zA-Z0-9-]/', '', (string) ( $input['remote_site_id'] ?? '' ) );
		if ( strlen( $remote_site_id ) < 16 ) {
			return new WP_Error( 'wpsync_remote_site_id', __( 'Enter the remote site ID shown in its WP Selective Sync settings.', 'wp-selective-sync' ) );
		}

		$id = $id ? sanitize_key( $id ) : strtolower( wp_generate_password( 16, false, false ) );
		if ( ! $id ) {
			return new WP_Error( 'wpsync_connection_id', __( 'Could not create a connection identifier.', 'wp-selective-sync' ) );
		}

		$record = array(
			'id'             => $id,
			'name'           => sanitize_text_field( $input['name'] ?? $remote_host ),
			'remote_url'     => untrailingslashit( $remote_url ),
			'remote_site_id' => $remote_site_id,
			'enabled'        => empty( $input['enabled'] ) ? 0 : 1,
			'created_at'     => $existing['created_at'] ?? current_time( 'mysql', true ),
			'updated_at'     => current_time( 'mysql', true ),
			'last_tested_at' => $existing['last_tested_at'] ?? '',
			'last_test'      => $existing['last_test'] ?? '',
		);

		foreach ( array( 'incoming_secret', 'outbound_secret' ) as $field ) {
			$value = trim( (string) ( $input[ $field ] ?? '' ) );
			if ( '' === $value && isset( $existing[ $field ] ) ) {
				$record[ $field ] = $existing[ $field ];
				continue;
			}
			if ( strlen( $value ) < 32 ) {
				return new WP_Error( 'wpsync_secret_short', __( 'Connection secrets must be at least 32 characters long.', 'wp-selective-sync' ) );
			}
			$encrypted = WPSS_Crypto::encrypt( $value );
			if ( is_wp_error( $encrypted ) ) {
				return $encrypted;
			}
			$record[ $field ] = $encrypted;
		}

		$connections[ $id ] = $record;
		update_option( self::OPTION, $connections, false );
		return $id;
	}

	/**
	 * @param string $id Connection ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		$connections = self::all();
		if ( ! isset( $connections[ $id ] ) ) {
			return false;
		}
		unset( $connections[ $id ] );
		return update_option( self::OPTION, $connections, false );
	}

	/**
	 * Checks that the other installation accepts this site's signed request.
	 *
	 * @param string $id Connection ID.
	 * @return array|WP_Error
	 */
	public static function test( $id ) {
		$response = WPSS_Remote_Client::for_connection( $id )->request( 'GET', 'status' );
		$connections = self::all();
		if ( isset( $connections[ $id ] ) ) {
			$connections[ $id ]['last_tested_at'] = current_time( 'mysql', true );
			$connections[ $id ]['last_test']      = is_wp_error( $response ) ? $response->get_error_message() : 'connected';
			update_option( self::OPTION, $connections, false );
		}
		return $response;
	}
}

class WPSS_Remote_Client {
	/** @var array|WP_Error|null */
	private $connection;

	/**
	 * @param array|WP_Error|null $connection Connection data.
	 */
	private function __construct( $connection ) {
		$this->connection = $connection;
	}

	/**
	 * @param string $id Connection ID.
	 * @return WPSS_Remote_Client
	 */
	public static function for_connection( $id ) {
		return new self( WPSS_Connection::get( $id, true ) );
	}

	/**
	 * Sends a signed JSON request. All remote URLs are HTTPS-only at save time and
	 * redirects are disabled so credentials can never leak to another host.
	 *
	 * @param string $method HTTP method.
	 * @param string $endpoint Endpoint path after /wpsync/v1/.
	 * @param array  $payload JSON body.
	 * @param array  $query Query arguments.
	 * @return array|WP_Error
	 */
	public function request( $method, $endpoint, array $payload = array(), array $query = array() ) {
		if ( is_wp_error( $this->connection ) ) {
			return $this->connection;
		}
		if ( ! is_array( $this->connection ) ) {
			return new WP_Error( 'wpsync_connection_missing', __( 'The selected connection no longer exists.', 'wp-selective-sync' ) );
		}

		$method    = strtoupper( $method );
		$endpoint  = trim( $endpoint, '/' );
		$route     = '/wpsync/v1/' . $endpoint;
		$body      = in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ? wp_json_encode( $payload ) : '';
		$timestamp = (string) time();
		$nonce     = wp_generate_uuid4();
		$signature = WPSS_Auth::sign( $method, $route, $timestamp, $nonce, $body, $this->connection['outbound_secret'] );
		$url       = trailingslashit( $this->connection['remote_url'] ) . 'wp-json/wpsync/v1/' . $endpoint;
		if ( $query ) {
			$url = add_query_arg( $query, $url );
		}

		$response = wp_remote_request(
			$url,
			array(
				'method'      => $method,
				'timeout'     => (int) apply_filters( 'wpsync_http_timeout', 30 ),
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'       => 'application/json; charset=utf-8',
					'Accept'             => 'application/json',
					'X-WPSync-Site'      => WPSS_Auth::site_id(),
					'X-WPSync-Timestamp' => $timestamp,
					'X-WPSync-Nonce'     => $nonce,
					'X-WPSync-Signature' => $signature,
				),
				'body'        => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpsync_remote_request', $response->get_error_message(), array( 'operation' => $endpoint ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status >= 300 ) {
			return new WP_Error(
				'wpsync_remote_http',
				is_array( $data ) && ! empty( $data['message'] ) ? $data['message'] : __( 'The remote site rejected the request.', 'wp-selective-sync' ),
				array( 'status' => $status, 'operation' => $endpoint, 'response' => $data )
			);
		}
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'wpsync_remote_response', __( 'The remote site returned an invalid response.', 'wp-selective-sync' ), array( 'operation' => $endpoint ) );
		}
		return $data;
	}
}
