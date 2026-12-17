<?php
/**
 * Attachment transfer over the authenticated REST channel.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Media_Sync {
	/**
	 * @param int $attachment_id Attachment ID.
	 * @return array|WP_Error
	 */
	public static function export_attachment( $attachment_id ) {
		$attachment = get_post( $attachment_id );
		$file       = get_attached_file( $attachment_id );
		$max        = (int) apply_filters( 'wpsync_max_media_bytes', 10 * MB_IN_BYTES );
		if ( ! $attachment || 'attachment' !== $attachment->post_type || ! $file || ! is_readable( $file ) ) {
			return new WP_Error( 'wpsync_media_missing', __( 'The source attachment file is not available.', 'wp-selective-sync' ) );
		}
		$size = filesize( $file );
		if ( false === $size || $size > $max ) {
			return new WP_Error( 'wpsync_media_too_large', __( 'The attachment exceeds the configured sync size limit.', 'wp-selective-sync' ), array( 'max_bytes' => $max ) );
		}
		$mime    = get_post_mime_type( $attachment_id );
		$checked = wp_check_filetype_and_ext( $file, wp_basename( $file ) );
		if ( empty( $checked['type'] ) || $checked['type'] !== $mime ) {
			return new WP_Error( 'wpsync_media_type', __( 'The attachment has an untrusted file type.', 'wp-selective-sync' ) );
		}
		$binary = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $binary ) {
			return new WP_Error( 'wpsync_media_read', __( 'The source attachment could not be read.', 'wp-selective-sync' ) );
		}

		return array(
			'action'      => 'import',
			'id'          => (int) $attachment_id,
			'sync_uuid'   => ( new WPSS_Core_Adapter() )->ensure_uuid( $attachment_id ),
			'filename'    => sanitize_file_name( wp_basename( $file ) ),
			'mime_type'   => $mime,
			'size'        => (int) $size,
			'sha256'      => hash( 'sha256', $binary ),
			'contents'    => base64_encode( $binary ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'title'       => $attachment->post_title,
			'caption'     => $attachment->post_excerpt,
			'description' => $attachment->post_content,
			'alt'         => get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
		);
	}

	/**
	 * @param array  $payload Validated media payload.
	 * @param string $connection_id Connection map scope.
	 * @return array|WP_Error
	 */
	public static function import_attachment( array $payload, $connection_id ) {
		$uuid     = (string) ( $payload['sync_uuid'] ?? '' );
		$filename = sanitize_file_name( $payload['filename'] ?? '' );
		$mime     = sanitize_mime_type( $payload['mime_type'] ?? '' );
		$max      = (int) apply_filters( 'wpsync_max_media_bytes', 10 * MB_IN_BYTES );
		if ( ! preg_match( '/^[a-f0-9-]{36}$/i', $uuid ) || ! $filename || empty( $payload['contents'] ) || ! $mime ) {
			return new WP_Error( 'wpsync_media_invalid', __( 'The media package is incomplete or invalid.', 'wp-selective-sync' ) );
		}
		$binary = base64_decode( (string) $payload['contents'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $binary || strlen( $binary ) > $max || strlen( $binary ) !== absint( $payload['size'] ?? 0 ) || ! hash_equals( (string) $payload['sha256'], hash( 'sha256', $binary ) ) ) {
			return new WP_Error( 'wpsync_media_integrity', __( 'The media package did not pass size or integrity validation.', 'wp-selective-sync' ) );
		}
		$checked = wp_check_filetype( $filename );
		if ( empty( $checked['type'] ) || $checked['type'] !== $mime || ! in_array( $mime, get_allowed_mime_types(), true ) ) {
			return new WP_Error( 'wpsync_media_type', __( 'The media package has a disallowed MIME type.', 'wp-selective-sync' ) );
		}

		$existing = self::find_attachment_by_uuid( $uuid );
		if ( $existing && hash_equals( (string) get_post_meta( $existing, '_wpsync_media_hash', true ), (string) $payload['sha256'] ) ) {
			return array( 'attachment_id' => $existing, 'sync_uuid' => $uuid, 'unchanged' => true );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$tmp = wp_tempnam( $filename );
		if ( ! $tmp || false === file_put_contents( $tmp, $binary, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new WP_Error( 'wpsync_media_write', __( 'A temporary media file could not be created.', 'wp-selective-sync' ) );
		}

		$file_array = array(
			'name'     => $filename,
			'tmp_name' => $tmp,
			'type'     => $mime,
			'error'    => 0,
			'size'     => strlen( $binary ),
		);
		$attachment_id = media_handle_sideload( $file_array, 0, sanitize_text_field( $payload['title'] ?? '' ), array( 'test_form' => false ) );
		if ( is_wp_error( $attachment_id ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return $attachment_id;
		}
		if ( $existing ) {
			delete_post_meta( $existing, '_wpsync_uuid' );
			update_post_meta( $existing, '_wpsync_superseded_by', $attachment_id );
		}
		wp_update_post(
			array(
				'ID'           => $attachment_id,
				'post_content' => wp_kses_post( $payload['description'] ?? '' ),
				'post_excerpt' => wp_kses_post( $payload['caption'] ?? '' ),
			)
		);
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $payload['alt'] ?? '' ) );
		update_post_meta( $attachment_id, '_wpsync_uuid', $uuid );
		update_post_meta( $attachment_id, '_wpsync_media_hash', $payload['sha256'] );

		WPSS_Database::save_item(
			array(
				'connection_id'  => $connection_id,
				'sync_uuid'      => $uuid,
				'object_type'    => 'attachment',
				'post_type'      => 'attachment',
				'local_post_id'  => $attachment_id,
				'remote_post_id' => absint( $payload['id'] ?? 0 ),
				'local_hash'     => $payload['sha256'],
				'remote_hash'    => $payload['sha256'],
				'last_direction' => 'media',
			)
		);
		return array( 'attachment_id' => (int) $attachment_id, 'sync_uuid' => $uuid, 'unchanged' => false );
	}

	/**
	 * @param string $uuid UUID.
	 * @return int
	 */
	public static function find_attachment_by_uuid( $uuid ) {
		$posts = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'meta_key'       => '_wpsync_uuid', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $uuid, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);
		return $posts ? absint( $posts[0] ) : 0;
	}

	/**
	 * Transfers a source package's image dependencies to a remote destination.
	 *
	 * @param array              $package Source package.
	 * @param WPSS_Remote_Client $client Remote client.
	 * @param string             $sync_id Audit ID.
	 * @return array|WP_Error Source ID -> destination ID map.
	 */
	public static function send_dependencies( array $package, WPSS_Remote_Client $client, $sync_id ) {
		$map = array();
		foreach ( array_slice( array_unique( array_map( 'absint', $package['media_ids'] ?? array() ) ), 0, 30 ) as $attachment_id ) {
			$media = self::export_attachment( $attachment_id );
			if ( is_wp_error( $media ) ) {
				return $media;
			}
			$media['sync_id']  = sanitize_text_field( $sync_id );
			$media['confirmed'] = true;
			$response = $client->request( 'POST', 'media', $media );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			if ( empty( $response['attachment_id'] ) ) {
				return new WP_Error( 'wpsync_media_response', __( 'The remote site did not return a media mapping.', 'wp-selective-sync' ) );
			}
			$map[ $attachment_id ] = absint( $response['attachment_id'] );
		}
		return $map;
	}

	/**
	 * Fetches and imports a source attachment when this site is the destination.
	 *
	 * @param int                $source_attachment_id Remote attachment ID.
	 * @param WPSS_Remote_Client $client Remote client.
	 * @param string             $connection_id Local connection ID.
	 * @return array|WP_Error
	 */
	public static function fetch_dependency( $source_attachment_id, WPSS_Remote_Client $client, $connection_id ) {
		$payload = $client->request( 'POST', 'media', array( 'action' => 'export', 'attachment_id' => absint( $source_attachment_id ) ) );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		return self::import_attachment( $payload, $connection_id );
	}
}
