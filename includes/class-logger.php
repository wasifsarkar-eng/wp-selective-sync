<?php
/**
 * Sync identifiers and high-level audit logging.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Logger {
	/**
	 * @return string
	 */
	public static function new_sync_id() {
		return 'SYNC-' . gmdate( 'Ymd-His' ) . '-' . strtoupper( substr( wp_generate_password( 8, false, false ), 0, 8 ) );
	}

	/**
	 * @param array $data Data passed to the log repository.
	 * @return int|WP_Error
	 */
	public static function start( array $data ) {
		$connection_id = sanitize_key( $data['connection_id'] ?? '' );
		$connection    = $connection_id ? WPSS_Connection::get( $connection_id ) : null;
		$data['status']  = 'running';
		$data['message'] = $data['message'] ?? __( 'Synchronization started.', 'wp-selective-sync' );
		$data['details'] = array_merge(
			array(
				'initiator_user_id' => get_current_user_id(),
				'initiator_site_id' => WPSS_Auth::site_id(),
				'local_site_url'    => home_url(),
				'remote_site_id'    => is_array( $connection ) ? $connection['remote_site_id'] : '',
				'remote_site_url'   => is_array( $connection ) ? $connection['remote_url'] : '',
			),
			is_array( $data['details'] ?? null ) ? $data['details'] : array()
		);
		return WPSS_Database::insert_log( $data );
	}

	/**
	 * @param int   $id Audit-row ID.
	 * @param string $status Completion state.
	 * @param string $message Administrator-safe summary.
	 * @param array  $details Technical, administrator-only details.
	 * @param array|null $snapshot Snapshot used by rollback.
	 * @return bool
	 */
	public static function finish( $id, $status, $message, array $details = array(), $snapshot = null ) {
		$data = array(
			'status'  => $status,
			'message' => $message,
			'details' => $details,
		);
		if ( null !== $snapshot ) {
			$data['rollback_data'] = $snapshot;
		}
		return WPSS_Database::finish_log( $id, $data );
	}
}
