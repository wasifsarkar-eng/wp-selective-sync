<?php
/**
 * Confirmed sync orchestration, snapshots, mappings and rollback.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Sync_Engine {
	/** @var WPSS_Core_Adapter */
	private $adapter;

	/** @var WPSS_Sync_Compare */
	private $compare;

	/**
	 * @param WPSS_Core_Adapter|null $adapter Core adapter.
	 */
	public function __construct( $adapter = null ) {
		$this->adapter = $adapter ?: new WPSS_Core_Adapter();
		$this->compare = new WPSS_Sync_Compare( $this->adapter );
	}

	/**
	 * Provides a paginated, lightweight local item list for the admin interface.
	 *
	 * @param string $post_type Supported type.
	 * @param string $search Search string.
	 * @param int    $page Page number.
	 * @return array|WP_Error
	 */
	public function list_local_items( $post_type, $search = '', $page = 1, $connection_id = '' ) {
		if ( ! $this->adapter->supports( $post_type ) ) {
			return new WP_Error( 'wpsync_type', __( 'That content type is not supported by WP Selective Sync.', 'wp-selective-sync' ) );
		}
		$query = new WP_Query(
			array(
				'post_type'      => $post_type,
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				's'              => sanitize_text_field( $search ),
				'posts_per_page' => min( 50, max( 1, (int) apply_filters( 'wpsync_items_per_page', 20 ) ) ),
				'paged'          => max( 1, absint( $page ) ),
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);
		$items = array();
		foreach ( $query->posts as $post ) {
			$uuid = $this->adapter->ensure_uuid( $post->ID );
			$map  = $connection_id ? WPSS_Database::find_item( $connection_id, $uuid ) : null;
			$items[] = array(
				'id'           => (int) $post->ID,
				'sync_uuid'    => $uuid,
				'title'        => get_the_title( $post ) ?: __( '(no title)', 'wp-selective-sync' ),
				'status'       => $post->post_status,
				'modified_gmt' => $post->post_modified_gmt,
				'post_type'    => $post->post_type,
				'sync_status'  => $map ? sprintf( __( 'Synced %s', 'wp-selective-sync' ), $map->last_synced_at ) : __( 'Not synced', 'wp-selective-sync' ),
			);
		}
		return array(
			'items'       => $items,
			'page'        => max( 1, absint( $page ) ),
			'total_pages' => max( 1, (int) $query->max_num_pages ),
			'total'       => (int) $query->found_posts,
		);
	}

	/**
	 * @param int[]  $ids Source local post IDs.
	 * @param string $post_type Expected type.
	 * @return array|WP_Error
	 */
	public function export_ids( array $ids, $post_type = '' ) {
		$packages = array();
		foreach ( array_slice( array_unique( array_map( 'absint', $ids ) ), 0, 20 ) as $id ) {
			$post = get_post( $id );
			if ( ! $post || ( $post_type && $post_type !== $post->post_type ) ) {
				return new WP_Error( 'wpsync_item', __( 'One selected item does not exist or is the wrong content type.', 'wp-selective-sync' ), array( 'object_id' => $id ) );
			}
			$package = $this->adapter->export( $id );
			if ( is_wp_error( $package ) ) {
				return $package;
			}
			$packages[] = $package;
		}
		return $packages;
	}

	/**
	 * @param array  $source_packages Packages selected for this direction.
	 * @param string $connection_id Local map scope.
	 * @return array
	 */
	public function compare_packages( array $source_packages, $connection_id ) {
		$results = array();
		foreach ( $source_packages as $package ) {
			$result = $this->compare->compare_to_local( $package, $connection_id );
			$results[] = is_wp_error( $result ) ? array( 'status' => 'error', 'message' => $result->get_error_message() ) : $result;
		}
		return $results;
	}

	/**
	 * Applies source packages to this site after local confirmation. An optional
	 * client is used only when source media must be fetched from a remote site.
	 *
	 * @param array                   $packages Source packages.
	 * @param string                  $connection_id Local map scope.
	 * @param string                  $direction Administrator-selected direction.
	 * @param string                  $sync_id Stable operation ID.
	 * @param array                   $resolutions UUID keyed conflict choices.
	 * @param WPSS_Remote_Client|null $media_client Remote source client.
	 * @return array
	 */
	public function apply_to_local( array $packages, $connection_id, $direction, $sync_id, array $resolutions = array(), $media_client = null ) {
		$results = array();
		foreach ( $packages as $package ) {
			$results[] = $this->apply_one_to_local( $package, $connection_id, $direction, $sync_id, $resolutions[ $package['sync_uuid'] ?? '' ] ?? '', $media_client );
		}
		return $results;
	}

	/**
	 * Sends locally selected items to the remote destination one at a time. This
	 * keeps media failures isolated, creates a log on both sides, and avoids a
	 * huge all-or-nothing request body.
	 *
	 * @param int[]  $ids Local source IDs.
	 * @param string $post_type Expected post type.
	 * @param string $connection_id Selected connection.
	 * @param array  $resolutions UUID keyed conflict decisions.
	 * @param string $sync_id Operation identifier.
	 * @return array|WP_Error
	 */
	public function push_local_to_remote( array $ids, $post_type, $connection_id, array $resolutions, $sync_id ) {
		$packages = $this->export_ids( $ids, $post_type );
		if ( is_wp_error( $packages ) ) {
			return $packages;
		}
		$client  = WPSS_Remote_Client::for_connection( $connection_id );
		$results = array();
		foreach ( $packages as $package ) {
			$log_id = WPSS_Logger::start(
				array(
					'sync_id'       => $sync_id,
					'connection_id' => $connection_id,
					'direction'     => 'local_to_remote',
					'object_type'   => 'post',
					'post_type'     => $package['post_type'],
					'object_id'     => $package['id'],
					'message'       => __( 'Sending item to remote destination.', 'wp-selective-sync' ),
				)
			);
			if ( is_wp_error( $log_id ) ) {
				$results[] = $this->error_result( $package, 'log', $log_id );
				continue;
			}
			$media_map = WPSS_Media_Sync::send_dependencies( $package, $client, $sync_id );
			if ( is_wp_error( $media_map ) ) {
				WPSS_Logger::finish( $log_id, 'failed', __( 'Remote media transfer failed; the post was not sent.', 'wp-selective-sync' ), $this->technical_error( 'media', $media_map ) );
				$results[] = $this->error_result( $package, 'media', $media_map );
				continue;
			}
			$package['attachment_id_map'] = $media_map;
			$response = $client->request(
				'POST',
				'push',
				array(
					'sync_id'     => $sync_id,
					'confirmed'   => true,
					'items'       => array( $package ),
					'resolutions' => array( $package['sync_uuid'] => $resolutions[ $package['sync_uuid'] ] ?? '' ),
				)
			);
			if ( is_wp_error( $response ) || empty( $response['results'][0] ) ) {
				$error = is_wp_error( $response ) ? $response : new WP_Error( 'wpsync_push_response', __( 'The remote site returned no item result.', 'wp-selective-sync' ) );
				WPSS_Logger::finish( $log_id, 'failed', __( 'Remote post synchronization failed.', 'wp-selective-sync' ), $this->technical_error( 'push', $error ) );
				$results[] = $this->error_result( $package, 'push', $error );
				continue;
			}
			$result = $response['results'][0];
			if ( 'success' === ( $result['status'] ?? '' ) ) {
				WPSS_Database::save_item(
					array(
						'connection_id'  => $connection_id,
						'sync_uuid'      => $package['sync_uuid'],
						'object_type'    => 'post',
						'post_type'      => $package['post_type'],
						'local_post_id'  => $package['id'],
						'remote_post_id' => absint( $result['destination_id'] ?? 0 ),
						'local_hash'     => $package['hash'],
						'remote_hash'    => $result['destination_hash'] ?? $package['hash'],
						'last_direction' => 'local_to_remote',
					)
				);
				WPSS_Logger::finish( $log_id, 'success', __( 'Remote synchronization completed.', 'wp-selective-sync' ), array( 'remote_log_id' => absint( $result['log_id'] ?? 0 ), 'remote_result' => $result ) );
			} else {
				WPSS_Logger::finish( $log_id, sanitize_key( $result['status'] ?? 'failed' ), $result['message'] ?? __( 'The remote site did not apply this item.', 'wp-selective-sync' ), array( 'remote_result' => $result ) );
			}
			$results[] = $result;
		}
		return $results;
	}

	/**
	 * @param array                   $package Source data.
	 * @param string                  $connection_id Map scope.
	 * @param string                  $direction Direction.
	 * @param string                  $sync_id Operation ID.
	 * @param string                  $resolution Conflict selection.
	 * @param WPSS_Remote_Client|null $media_client Remote media client.
	 * @return array
	 */
	private function apply_one_to_local( array $package, $connection_id, $direction, $sync_id, $resolution, $media_client ) {
		$comparison = $this->compare->compare_to_local( $package, $connection_id );
		if ( is_wp_error( $comparison ) ) {
			return $this->error_result( $package, 'compare', $comparison );
		}
		if ( 'unchanged' === $comparison['status'] ) {
			return array_merge( $comparison, array( 'status' => 'unchanged', 'message' => __( 'No supported changes were required.', 'wp-selective-sync' ) ) );
		}
		if ( 'conflict' === $comparison['status'] && 'source_to_destination' !== $resolution ) {
			return array_merge( $comparison, array( 'status' => 'conflict', 'message' => __( 'Conflict skipped. Choose Source to Destination explicitly to overwrite it.', 'wp-selective-sync' ) ) );
		}

		$destination_id = absint( $comparison['destination_id'] );
		$snapshot       = $destination_id ? array( 'exists' => true, 'package' => $this->adapter->export( $destination_id ) ) : array( 'exists' => false );
		if ( ! empty( $snapshot['package'] ) && is_wp_error( $snapshot['package'] ) ) {
			return $this->error_result( $package, 'backup', $snapshot['package'] );
		}
		$log_id = WPSS_Logger::start(
			array(
				'sync_id'       => $sync_id,
				'connection_id' => $connection_id,
				'direction'     => $direction,
				'object_type'   => 'post',
				'post_type'     => $package['post_type'] ?? '',
				'object_id'     => $destination_id,
				'remote_object_id' => absint( $package['id'] ?? 0 ),
				'details'       => array( 'source_uuid' => $package['sync_uuid'] ?? '', 'comparison' => $comparison ),
			)
		);
		if ( is_wp_error( $log_id ) ) {
			return $this->error_result( $package, 'log', $log_id );
		}

		$attachment_map = is_array( $package['attachment_id_map'] ?? null ) ? $package['attachment_id_map'] : array();
		if ( $media_client instanceof WPSS_Remote_Client ) {
			foreach ( array_slice( array_unique( array_map( 'absint', $package['media_ids'] ?? array() ) ), 0, 30 ) as $source_attachment_id ) {
				$media = WPSS_Media_Sync::fetch_dependency( $source_attachment_id, $media_client, $connection_id );
				if ( is_wp_error( $media ) ) {
					WPSS_Logger::finish( $log_id, 'failed', __( 'Media transfer failed; post content was not modified.', 'wp-selective-sync' ), $this->technical_error( 'featured_image_or_content_media', $media ), $snapshot );
					return $this->error_result( $package, 'media', $media, $comparison );
				}
				$attachment_map[ $source_attachment_id ] = absint( $media['attachment_id'] );
			}
		}

		$applied = $this->adapter->apply( $package, $connection_id, $attachment_map );
		if ( is_wp_error( $applied ) ) {
			$recovery = $this->restore_snapshot( $snapshot, $connection_id );
			WPSS_Logger::finish( $log_id, 'failed', __( 'Synchronization failed; an automatic recovery was attempted.', 'wp-selective-sync' ), array_merge( $this->technical_error( 'post_apply', $applied ), array( 'recovery' => $recovery ) ), $snapshot );
			return $this->error_result( $package, 'post_apply', $applied, $comparison );
		}

		WPSS_Database::save_item(
			array(
				'connection_id'  => $connection_id,
				'sync_uuid'      => $package['sync_uuid'],
				'object_type'    => 'post',
				'post_type'      => $package['post_type'],
				'local_post_id'  => $applied['post_id'],
				'remote_post_id' => absint( $package['id'] ?? 0 ),
				'local_hash'     => $applied['package']['hash'],
				'remote_hash'    => $package['hash'] ?? WPSS_Hash::package( $package ),
				'last_direction' => $direction,
			)
		);
		if ( empty( $snapshot['exists'] ) ) {
			$snapshot['created_post_id'] = $applied['post_id'];
		}
		WPSS_Logger::finish( $log_id, 'success', __( 'Synchronization completed.', 'wp-selective-sync' ), array( 'attachment_map' => $attachment_map, 'comparison' => $comparison ), $snapshot );
		return array_merge(
			$comparison,
			array(
				'status'          => 'success',
				'message'         => __( 'Synchronization completed.', 'wp-selective-sync' ),
				'destination_id'  => $applied['post_id'],
				'destination_hash' => $applied['package']['hash'],
				'log_id'          => $log_id,
				'attachment_map'  => $attachment_map,
			)
		);
	}

	/**
	 * Rolls a destination back to its state before a successful operation.
	 *
	 * @param int $log_id Audit log ID.
	 * @param string $connection_id Expected scope.
	 * @return array|WP_Error
	 */
	public function rollback( $log_id, $connection_id = '' ) {
		$log = WPSS_Database::get_log( $log_id );
		if ( ! $log || 'success' !== $log->status || ( $connection_id && $connection_id !== $log->connection_id ) ) {
			return new WP_Error( 'wpsync_rollback_unavailable', __( 'No successful, matching synchronization snapshot is available for rollback.', 'wp-selective-sync' ) );
		}
		$snapshot = json_decode( (string) $log->rollback_data, true );
		if ( ! is_array( $snapshot ) || ! array_key_exists( 'exists', $snapshot ) ) {
			return new WP_Error( 'wpsync_rollback_unavailable', __( 'This synchronization has no rollback snapshot.', 'wp-selective-sync' ) );
		}
		$rollback_sync = WPSS_Logger::new_sync_id();
		$new_log       = WPSS_Logger::start(
			array(
				'sync_id'       => $rollback_sync,
				'connection_id' => $log->connection_id,
				'direction'     => 'rollback',
				'object_type'   => $log->object_type,
				'post_type'     => $log->post_type,
				'object_id'     => $log->object_id,
				'message'       => __( 'Rollback started.', 'wp-selective-sync' ),
			)
		);
		if ( is_wp_error( $new_log ) ) {
			return $new_log;
		}
		$result = $this->restore_snapshot( $snapshot, $log->connection_id );
		if ( is_wp_error( $result ) ) {
			WPSS_Logger::finish( $new_log, 'failed', __( 'Rollback failed.', 'wp-selective-sync' ), $this->technical_error( 'rollback', $result ) );
			return $result;
		}
		if ( ! empty( $snapshot['package']['sync_uuid'] ) ) {
			WPSS_Database::delete_item( $log->connection_id, $snapshot['package']['sync_uuid'] );
		}
		WPSS_Logger::finish( $new_log, 'success', __( 'Rollback completed.', 'wp-selective-sync' ), array( 'rolled_back_log_id' => (int) $log_id ) );
		return array( 'status' => 'success', 'log_id' => $new_log, 'message' => __( 'Rollback completed.', 'wp-selective-sync' ) );
	}

	/**
	 * @param array  $snapshot Snapshot.
	 * @param string $connection_id Scope.
	 * @return true|array|WP_Error
	 */
	private function restore_snapshot( array $snapshot, $connection_id ) {
		if ( empty( $snapshot['exists'] ) ) {
			if ( ! empty( $snapshot['created_post_id'] ) ) {
				wp_trash_post( absint( $snapshot['created_post_id'] ) );
			}
			return true;
		}
		if ( empty( $snapshot['package'] ) || ! is_array( $snapshot['package'] ) ) {
			return new WP_Error( 'wpsync_snapshot_invalid', __( 'The rollback snapshot is invalid.', 'wp-selective-sync' ) );
		}
		return $this->adapter->apply( $snapshot['package'], $connection_id );
	}

	/**
	 * @param array $package Package.
	 * @param string $operation Operation name.
	 * @param WP_Error $error Error.
	 * @param array $comparison Optional comparison.
	 * @return array
	 */
	private function error_result( array $package, $operation, WP_Error $error, array $comparison = array() ) {
		return array_merge(
			$comparison,
			array(
				'status'    => 'failed',
				'title'     => $package['title'] ?? '',
				'source_id' => absint( $package['id'] ?? 0 ),
				'operation' => $operation,
				'error'     => $error->get_error_message(),
				'error_data' => $error->get_error_data(),
			)
		);
	}

	/**
	 * @param string $operation Operation.
	 * @param WP_Error $error Error.
	 * @return array
	 */
	private function technical_error( $operation, WP_Error $error ) {
		return array(
			'operation'  => $operation,
			'error_code' => $error->get_error_code(),
			'error'      => $error->get_error_message(),
			'error_data' => $error->get_error_data(),
		);
	}
}
