<?php
/**
 * Capability, nonce and HMAC authentication for the REST boundary.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Auth {
	const SITE_OPTION = 'wpsync_site_id';

	/**
	 * @return string
	 */
	public static function site_id() {
		$id = get_option( self::SITE_OPTION );
		if ( ! is_string( $id ) || ! preg_match( '/^[a-f0-9-]{36}$/i', $id ) ) {
			$id = wp_generate_uuid4();
			update_option( self::SITE_OPTION, $id, false );
		}
		return $id;
	}

	/**
	 * @param string $method HTTP method.
	 * @param string $route REST route.
	 * @param string $timestamp UNIX timestamp.
	 * @param string $nonce One-time nonce.
	 * @param string $body Raw JSON request body.
	 * @param string $secret Pair-specific receiver secret.
	 * @return string
	 */
	public static function sign( $method, $route, $timestamp, $nonce, $body, $secret ) {
		$canonical = strtoupper( $method ) . "\n" . $route . "\n" . $timestamp . "\n" . $nonce . "\n" . hash( 'sha256', $body );
		return hash_hmac( 'sha256', $canonical, $secret );
	}

	/**
	 * Permission callback used by every API endpoint.
	 *
	 * Browser-originated calls must have both the plugin capability and a REST
	 * nonce. Remote calls must be signed by a configured, enabled connection.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function rest_permission( WP_REST_Request $request ) {
		if ( self::is_local_admin_request( $request ) ) {
			return true;
		}

		if ( apply_filters( 'wpsync_require_https', true ) && ! is_ssl() ) {
			return new WP_Error( 'wpsync_https_required', __( 'WP Selective Sync only accepts HTTPS API requests.', 'wp-selective-sync' ), array( 'status' => 403 ) );
		}

		$site_id   = preg_replace( '/[^a-zA-Z0-9-]/', '', (string) $request->get_header( 'X-WPSync-Site' ) );
		$timestamp = (string) $request->get_header( 'X-WPSync-Timestamp' );
		$nonce     = preg_replace( '/[^a-zA-Z0-9-]/', '', (string) $request->get_header( 'X-WPSync-Nonce' ) );
		$signature = strtolower( preg_replace( '/[^a-f0-9]/', '', (string) $request->get_header( 'X-WPSync-Signature' ) ) );

		if ( ! $site_id || ! ctype_digit( $timestamp ) || ! $nonce || 64 !== strlen( $signature ) || abs( time() - (int) $timestamp ) > 300 ) {
			return new WP_Error( 'wpsync_auth_invalid', __( 'The remote authentication headers are missing, expired, or invalid.', 'wp-selective-sync' ), array( 'status' => 401 ) );
		}

		$connection = WPSS_Connection::by_remote_site_id( $site_id );
		if ( is_wp_error( $connection ) ) {
			return new WP_Error( 'wpsync_auth_invalid', $connection->get_error_message(), array( 'status' => 401 ) );
		}
		if ( ! $connection ) {
			return new WP_Error( 'wpsync_connection_untrusted', __( 'This site is not an enabled WP Selective Sync connection.', 'wp-selective-sync' ), array( 'status' => 403 ) );
		}

		$transient = 'wpsync_nonce_' . md5( $site_id . '|' . $nonce );
		if ( get_transient( $transient ) ) {
			return new WP_Error( 'wpsync_replay_detected', __( 'This signed request has already been used.', 'wp-selective-sync' ), array( 'status' => 401 ) );
		}

		$expected = self::sign( $request->get_method(), $request->get_route(), $timestamp, $nonce, $request->get_body(), $connection['incoming_secret'] );
		if ( ! hash_equals( $expected, $signature ) ) {
			return new WP_Error( 'wpsync_auth_invalid', __( 'The remote request signature did not match.', 'wp-selective-sync' ), array( 'status' => 401 ) );
		}
		set_transient( $transient, 1, 10 * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function is_local_admin_request( WP_REST_Request $request ) {
		$rest_nonce = $request->get_header( 'X-WP-Nonce' );
		return current_user_can( 'wpsync_manage' ) && $rest_nonce && wp_verify_nonce( $rest_nonce, 'wp_rest' );
	}
}
