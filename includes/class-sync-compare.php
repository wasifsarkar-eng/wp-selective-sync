<?php
/**
 * Deterministic comparison and conflict detection for an exported object.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Sync_Compare {
	/** @var WPSS_Core_Adapter */
	private $adapter;

	/**
	 * @param WPSS_Core_Adapter|null $adapter Core adapter.
	 */
	public function __construct( $adapter = null ) {
		$this->adapter = $adapter ?: new WPSS_Core_Adapter();
	}

	/**
	 * Treats $source as the object selected for transfer and compares it with the
	 * local destination. Map hashes are always local/remote, never directional.
	 *
	 * @param array  $source Source package.
	 * @param string $connection_id Local connection scope.
	 * @return array|WP_Error
	 */
	public function compare_to_local( array $source, $connection_id ) {
		if ( empty( $source['sync_uuid'] ) || empty( $source['post_type'] ) ) {
			return new WP_Error( 'wpsync_compare_package', __( 'The source object has no sync UUID.', 'wp-selective-sync' ) );
		}

		$source_hash = $source['hash'] ?? WPSS_Hash::package( $source );
		$local_id    = $this->adapter->find_by_uuid( $source['sync_uuid'] );
		$mapping     = WPSS_Database::find_item( $connection_id, $source['sync_uuid'] );
		$destination = $local_id ? $this->adapter->export( $local_id ) : null;
		if ( is_wp_error( $destination ) ) {
			return $destination;
		}

		$local_hash = $destination ? $destination['hash'] : '';
		$status     = 'unchanged';
		if ( ! $destination ) {
			$status = 'missing_destination';
		} elseif ( hash_equals( $source_hash, $local_hash ) ) {
			$status = 'unchanged';
		} elseif ( ! $mapping ) {
			$status = 'conflict';
		} else {
			$source_changed      = ! hash_equals( $source_hash, (string) $mapping->remote_hash );
			$destination_changed = ! hash_equals( $local_hash, (string) $mapping->local_hash );
			if ( $source_changed && $destination_changed ) {
				$status = 'conflict';
			} elseif ( $source_changed ) {
				$status = 'source_changes';
			} elseif ( $destination_changed ) {
				$status = 'destination_changes';
			} else {
				$status = 'different';
			}
		}

		return array(
			'sync_uuid'              => $source['sync_uuid'],
			'source_id'              => absint( $source['id'] ?? 0 ),
			'destination_id'         => $local_id,
			'post_type'              => $source['post_type'],
			'title'                  => $source['title'] ?? '',
			'status'                 => $status,
			'source_hash'            => $source_hash,
			'destination_hash'       => $local_hash,
			'source_modified_gmt'    => $source['modified_gmt'] ?? '',
			'destination_modified_gmt' => $destination['modified_gmt'] ?? '',
			'changes'                => $this->change_summary( $source, $destination ?: array() ),
		);
	}

	/**
	 * Builds human-readable, field-level change descriptions for the preview.
	 *
	 * @param array $source Source package.
	 * @param array $destination Local destination package or empty.
	 * @return array
	 */
	private function change_summary( array $source, array $destination ) {
		$changes = array();
		$labels  = array(
			'title'               => __( 'Title', 'wp-selective-sync' ),
			'content'             => __( 'Content', 'wp-selective-sync' ),
			'excerpt'             => __( 'Excerpt', 'wp-selective-sync' ),
			'slug'                => __( 'Slug', 'wp-selective-sync' ),
			'status'              => __( 'Status', 'wp-selective-sync' ),
			'publish_date_gmt'    => __( 'Publish date', 'wp-selective-sync' ),
			'menu_order'          => __( 'Menu order', 'wp-selective-sync' ),
			'comment_status'      => __( 'Comment status', 'wp-selective-sync' ),
			'password'            => __( 'Password', 'wp-selective-sync' ),
			'featured_image_uuid' => __( 'Featured image', 'wp-selective-sync' ),
		);
		foreach ( $labels as $field => $label ) {
			if ( ( $source[ $field ] ?? null ) !== ( $destination[ $field ] ?? null ) ) {
				$changes[] = array( 'field' => $field, 'label' => $label, 'action' => 'source_to_destination' );
			}
		}
		foreach ( array( 'meta' => __( 'Meta', 'wp-selective-sync' ), 'taxonomies' => __( 'Taxonomies', 'wp-selective-sync' ) ) as $field => $label ) {
			if ( WPSS_Hash::normalise( $source[ $field ] ?? array() ) !== WPSS_Hash::normalise( $destination[ $field ] ?? array() ) ) {
				$changes[] = array( 'field' => $field, 'label' => $label, 'action' => 'source_to_destination' );
			}
		}
		return $changes;
	}
}
