<?php
/**
 * The version-one adapter for WordPress core posts, pages, taxonomies and meta.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Core_Adapter {
	/**
	 * @return array Post type objects keyed by post type.
	 */
	public function content_types() {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'], $types['product'] ); // Products require a dedicated future adapter.
		return (array) apply_filters( 'wpsync_supported_post_types', $types );
	}

	/**
	 * @param string $post_type Type name.
	 * @return bool
	 */
	public function supports( $post_type ) {
		return isset( $this->content_types()[ $post_type ] );
	}

	/**
	 * @param int $post_id WordPress post ID.
	 * @return string
	 */
	public function ensure_uuid( $post_id ) {
		$uuid = get_post_meta( $post_id, '_wpsync_uuid', true );
		if ( ! is_string( $uuid ) || ! preg_match( '/^[a-f0-9-]{36}$/i', $uuid ) ) {
			$uuid = wp_generate_uuid4();
			update_post_meta( $post_id, '_wpsync_uuid', $uuid );
		}
		return $uuid;
	}

	/**
	 * @param int $post_id WordPress post ID.
	 * @return array|WP_Error
	 */
	public function export( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! $this->supports( $post->post_type ) ) {
			return new WP_Error( 'wpsync_invalid_post', __( 'The requested item is not a supported public post type.', 'wp-selective-sync' ) );
		}

		$author = get_userdata( $post->post_author );
		$parent_uuid = $post->post_parent ? $this->ensure_uuid( $post->post_parent ) : '';
		$featured_id = get_post_thumbnail_id( $post_id );
		$media_ids   = $this->content_media_ids( $post->post_content );
		if ( $featured_id ) {
			$media_ids[] = $featured_id;
		}
		$media_ids = array_values( array_unique( array_filter( array_map( 'absint', $media_ids ) ) ) );

		$package = array(
			'id'                  => (int) $post->ID,
			'sync_uuid'           => $this->ensure_uuid( $post->ID ),
			'object_type'         => 'post',
			'post_type'           => $post->post_type,
			'title'               => $post->post_title,
			'content'             => $post->post_content,
			'excerpt'             => $post->post_excerpt,
			'slug'                => $post->post_name,
			'status'              => $post->post_status,
			'author_login'        => $author ? $author->user_login : '',
			'publish_date_gmt'    => $post->post_date_gmt,
			'modified_gmt'        => $post->post_modified_gmt,
			'menu_order'          => (int) $post->menu_order,
			'comment_status'      => $post->comment_status,
			'ping_status'         => $post->ping_status,
			'password'            => $post->post_password,
			'parent_uuid'         => $parent_uuid,
			'featured_image_uuid' => $featured_id ? $this->ensure_uuid( $featured_id ) : '',
			'media_ids'           => $media_ids,
			'meta'                => WPSS_Meta_Sync::export( $post->ID ),
			'taxonomies'          => WPSS_Taxonomy_Sync::export( $post->ID ),
			'site_url'            => home_url(),
		);
		$package['hash'] = WPSS_Hash::package( $package );
		return $package;
	}

	/**
	 * @param string $uuid Synchronization UUID.
	 * @return int
	 */
	public function find_by_uuid( $uuid ) {
		$posts = get_posts(
			array(
				'post_type'      => 'any',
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
	 * Applies a verified source package to this installation. The caller must
	 * create a snapshot before calling this method.
	 *
	 * @param array  $package Export package.
	 * @param string $connection_id Local connection ID.
	 * @param array  $attachment_id_map Source attachment ID -> local attachment ID.
	 * @return array|WP_Error
	 */
	public function apply( array $package, $connection_id, array $attachment_id_map = array() ) {
		if ( empty( $package['sync_uuid'] ) || ! preg_match( '/^[a-f0-9-]{36}$/i', (string) $package['sync_uuid'] ) || ! $this->supports( $package['post_type'] ?? '' ) ) {
			return new WP_Error( 'wpsync_invalid_package', __( 'The content package is missing a valid UUID or supported post type.', 'wp-selective-sync' ) );
		}

		$package = WPSS_URL_Rewriter::for_destination( $package, $attachment_id_map );
		$post_id = $this->find_by_uuid( $package['sync_uuid'] );
		$parent  = ! empty( $package['parent_uuid'] ) ? $this->find_by_uuid( $package['parent_uuid'] ) : 0;
		$author  = $this->resolve_author( $package['author_login'] ?? '' );
		$status  = in_array( $package['status'] ?? '', array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ), true ) ? $package['status'] : 'draft';

		$publish_date_gmt = $this->valid_gmt_date( $package['publish_date_gmt'] ?? '' );
		$postarr = array(
			'ID'                    => $post_id,
			'post_type'             => sanitize_key( $package['post_type'] ),
			'post_title'            => wp_kses_post( $package['title'] ?? '' ),
			'post_content'          => wp_kses_post( $package['content'] ?? '' ),
			'post_excerpt'          => wp_kses_post( $package['excerpt'] ?? '' ),
			'post_name'             => sanitize_title( $package['slug'] ?? '' ),
			'post_status'           => $status,
			'post_author'           => $author,
			'post_date_gmt'         => $publish_date_gmt,
			'post_date'             => get_date_from_gmt( $publish_date_gmt ),
			'menu_order'            => absint( $package['menu_order'] ?? 0 ),
			'comment_status'        => in_array( $package['comment_status'] ?? '', array( 'open', 'closed' ), true ) ? $package['comment_status'] : 'closed',
			'ping_status'           => in_array( $package['ping_status'] ?? '', array( 'open', 'closed' ), true ) ? $package['ping_status'] : 'closed',
			'post_password'         => (string) ( $package['password'] ?? '' ),
			'post_parent'           => $parent,
			'edit_date'             => true,
		);

		$result = $post_id ? wp_update_post( wp_slash( $postarr ), true ) : wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$post_id = (int) $result;
		update_post_meta( $post_id, '_wpsync_uuid', $package['sync_uuid'] );

		$meta_result = WPSS_Meta_Sync::apply( $post_id, is_array( $package['meta'] ?? null ) ? $package['meta'] : array() );
		if ( is_wp_error( $meta_result ) ) {
			return $meta_result;
		}
		$tax_result = WPSS_Taxonomy_Sync::apply( $post_id, is_array( $package['taxonomies'] ?? null ) ? $package['taxonomies'] : array() );
		if ( is_wp_error( $tax_result ) ) {
			return $tax_result;
		}

		if ( ! empty( $package['featured_image_uuid'] ) ) {
			$attachment_id = WPSS_Media_Sync::find_attachment_by_uuid( $package['featured_image_uuid'] );
			if ( $attachment_id ) {
				set_post_thumbnail( $post_id, $attachment_id );
			}
		} else {
			delete_post_thumbnail( $post_id );
		}

		$applied = $this->export( $post_id );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}
		return array( 'post_id' => $post_id, 'package' => $applied );
	}

	/**
	 * @param string $content Post content.
	 * @return int[]
	 */
	private function content_media_ids( $content ) {
		$ids = array();
		if ( preg_match_all( '/wp-image-([0-9]+)/', (string) $content, $matches ) ) {
			$ids = array_merge( $ids, array_map( 'absint', $matches[1] ) );
		}
		if ( preg_match_all( '/<img[^>]+src=["\']([^"\']+)/i', (string) $content, $matches ) ) {
			foreach ( $matches[1] as $url ) {
				$id = attachment_url_to_postid( esc_url_raw( $url ) );
				if ( $id ) {
					$ids[] = $id;
				}
			}
		}
		return $ids;
	}

	/**
	 * @param string $login User login from source.
	 * @return int
	 */
	private function resolve_author( $login ) {
		$user = $login ? get_user_by( 'login', sanitize_user( $login, true ) ) : false;
		if ( $user ) {
			return (int) $user->ID;
		}
		$fallback = absint( get_option( 'wpsync_fallback_author_id' ) );
		if ( $fallback && get_user_by( 'id', $fallback ) ) {
			return $fallback;
		}
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		return $admins ? absint( $admins[0] ) : 0;
	}

	/**
	 * @param string $date GMT date.
	 * @return string
	 */
	private function valid_gmt_date( $date ) {
		return preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $date ) ? $date : current_time( 'mysql', true );
	}
}
