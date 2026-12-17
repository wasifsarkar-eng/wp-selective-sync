<?php
/**
 * Database schema and data access for persistent maps and audit logs.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Database {
	const VERSION = '1.0.3';

	/**
	 * @return string
	 */
	public static function items_table() {
		global $wpdb;
		return $wpdb->prefix . 'wpsync_items';
	}

	/**
	 * @return string
	 */
	public static function logs_table() {
		global $wpdb;
		return $wpdb->prefix . 'wpsync_logs';
	}

	/**
	 * Creates or upgrades both tables with WordPress' schema upgrader.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset_collate = $wpdb->get_charset_collate();
		$items           = self::items_table();
		$logs            = self::logs_table();

		$sql_items = "CREATE TABLE {$items} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			connection_id varchar(64) NOT NULL DEFAULT '',
			sync_uuid char(36) NOT NULL,
			object_type varchar(20) NOT NULL DEFAULT 'post',
			post_type varchar(64) NOT NULL,
			local_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			remote_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			local_hash char(64) NOT NULL DEFAULT '',
			remote_hash char(64) NOT NULL DEFAULT '',
			last_synced_at datetime NULL,
			last_direction varchar(32) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY connection_uuid (connection_id, sync_uuid),
			KEY local_post_id (local_post_id),
			KEY remote_post_id (remote_post_id)
		) {$charset_collate};";

		$sql_logs = "CREATE TABLE {$logs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			sync_id varchar(64) NOT NULL,
			connection_id varchar(64) NOT NULL DEFAULT '',
			direction varchar(32) NOT NULL,
			object_type varchar(20) NOT NULL DEFAULT 'post',
			post_type varchar(64) NOT NULL DEFAULT '',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			remote_object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL,
			message text NOT NULL,
			details longtext NULL,
			rollback_data longtext NULL,
			started_at datetime NULL,
			ended_at datetime NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY sync_id (sync_id),
			KEY connection_id (connection_id),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql_items );
		dbDelta( $sql_logs );
	}

	/**
	 * Returns an object mapping for one logical object on one connection.
	 *
	 * @param string $connection_id Connection identifier.
	 * @param string $sync_uuid UUID.
	 * @return object|null
	 */
	public static function find_item( $connection_id, $sync_uuid ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::items_table() . ' WHERE connection_id = %s AND sync_uuid = %s',
				$connection_id,
				$sync_uuid
			)
		);
	}

	/**
	 * Stores a durable local/remote identity and most recent comparison hashes.
	 *
	 * @param array $map Mapping values.
	 * @return bool
	 */
	public static function save_item( array $map ) {
		global $wpdb;
		$now      = current_time( 'mysql', true );
		$existing = self::find_item( $map['connection_id'], $map['sync_uuid'] );
		$data     = array(
			'connection_id'  => sanitize_key( $map['connection_id'] ),
			'sync_uuid'      => sanitize_text_field( $map['sync_uuid'] ),
			'object_type'    => sanitize_key( $map['object_type'] ?? 'post' ),
			'post_type'      => sanitize_key( $map['post_type'] ),
			'local_post_id'  => absint( $map['local_post_id'] ),
			'remote_post_id' => absint( $map['remote_post_id'] ),
			'local_hash'     => preg_replace( '/[^a-f0-9]/', '', strtolower( (string) $map['local_hash'] ) ),
			'remote_hash'    => preg_replace( '/[^a-f0-9]/', '', strtolower( (string) $map['remote_hash'] ) ),
			'last_synced_at' => $now,
			'last_direction' => sanitize_key( $map['last_direction'] ),
			'updated_at'     => $now,
		);

		if ( $existing ) {
			return false !== $wpdb->update( self::items_table(), $data, array( 'id' => absint( $existing->id ) ) );
		}

		$data['created_at'] = $now;
		return false !== $wpdb->insert( self::items_table(), $data );
	}

	/**
	 * Inserts an immutable audit row and returns its database ID.
	 *
	 * @param array $entry Log data.
	 * @return int|WP_Error
	 */
	public static function insert_log( array $entry ) {
		global $wpdb;
		$data = array(
			'sync_id'          => sanitize_text_field( $entry['sync_id'] ),
			'connection_id'    => sanitize_key( $entry['connection_id'] ?? '' ),
			'direction'        => sanitize_key( $entry['direction'] ),
			'object_type'      => sanitize_key( $entry['object_type'] ?? 'post' ),
			'post_type'        => sanitize_key( $entry['post_type'] ?? '' ),
			'object_id'        => absint( $entry['object_id'] ?? 0 ),
			'remote_object_id' => absint( $entry['remote_object_id'] ?? 0 ),
			'status'           => sanitize_key( $entry['status'] ),
			'message'          => sanitize_textarea_field( $entry['message'] ),
			'details'          => wp_json_encode( $entry['details'] ?? array() ),
			'rollback_data'    => isset( $entry['rollback_data'] ) ? wp_json_encode( $entry['rollback_data'] ) : null,
			'started_at'       => $entry['started_at'] ?? current_time( 'mysql', true ),
			'ended_at'         => $entry['ended_at'] ?? null,
			'created_at'       => current_time( 'mysql', true ),
		);

		if ( false === $wpdb->insert( self::logs_table(), $data ) ) {
			return new WP_Error( 'wpsync_log_failed', __( 'Could not write the synchronization audit log.', 'wp-selective-sync' ) );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Completes an existing audit entry with a result and optional snapshot.
	 *
	 * @param int   $id Log row ID.
	 * @param array $data Completion data.
	 * @return bool
	 */
	public static function finish_log( $id, array $data ) {
		global $wpdb;
		$update = array(
			'status'  => sanitize_key( $data['status'] ),
			'message' => sanitize_textarea_field( $data['message'] ),
			'details' => wp_json_encode( $data['details'] ?? array() ),
			'ended_at' => current_time( 'mysql', true ),
		);
		if ( array_key_exists( 'rollback_data', $data ) ) {
			$update['rollback_data'] = wp_json_encode( $data['rollback_data'] );
		}
		return false !== $wpdb->update( self::logs_table(), $update, array( 'id' => absint( $id ) ) );
	}

	/**
	 * @param int $limit Number of rows.
	 * @return array
	 */
	public static function recent_logs( $limit = 100 ) {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . self::logs_table() . ' ORDER BY id DESC LIMIT %d', min( 500, max( 1, absint( $limit ) ) ) )
		);
	}

	/**
	 * @param int $id Row ID.
	 * @return object|null
	 */
	public static function get_log( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::logs_table() . ' WHERE id = %d', absint( $id ) ) );
	}

	/**
	 * Removes a stale baseline after rollback so the next comparison is safely
	 * treated as a new divergence rather than silently using old hashes.
	 *
	 * @param string $connection_id Connection scope.
	 * @param string $sync_uuid Object UUID.
	 * @return bool
	 */
	public static function delete_item( $connection_id, $sync_uuid ) {
		global $wpdb;
		return false !== $wpdb->delete( self::items_table(), array( 'connection_id' => sanitize_key( $connection_id ), 'sync_uuid' => sanitize_text_field( $sync_uuid ) ) );
	}
}
