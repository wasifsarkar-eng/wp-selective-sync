<?php
/**
 * Public taxonomy export/import using term slugs rather than term IDs.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Taxonomy_Sync {
	/**
	 * @param int $post_id Post ID.
	 * @return array
	 */
	public static function export( $post_id ) {
		$result = array();
		foreach ( get_object_taxonomies( get_post_type( $post_id ), 'objects' ) as $taxonomy => $object ) {
			if ( empty( $object->public ) || 'nav_menu' === $taxonomy ) {
				continue;
			}
			$terms = wp_get_object_terms( $post_id, $taxonomy );
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			$result[ $taxonomy ] = array();
			foreach ( $terms as $term ) {
				$parent = $term->parent ? get_term( $term->parent, $taxonomy ) : null;
				$result[ $taxonomy ][] = array(
					'slug'        => $term->slug,
					'name'        => $term->name,
					'description' => $term->description,
					'parent_slug' => $parent && ! is_wp_error( $parent ) ? $parent->slug : '',
				);
			}
		}
		ksort( $result, SORT_STRING );
		return $result;
	}

	/**
	 * @param int   $post_id Destination post ID.
	 * @param array $taxonomies Exported terms.
	 * @return true|WP_Error
	 */
	public static function apply( $post_id, array $taxonomies ) {
		$post_type = get_post_type( $post_id );
		foreach ( $taxonomies as $taxonomy => $terms ) {
			$taxonomy = sanitize_key( $taxonomy );
			if ( ! taxonomy_exists( $taxonomy ) || ! is_object_in_taxonomy( $post_type, $taxonomy ) || ! is_array( $terms ) ) {
				continue;
			}
			$ids = array();
			foreach ( $terms as $term ) {
				if ( ! is_array( $term ) || empty( $term['slug'] ) ) {
					continue;
				}
				$slug     = sanitize_title( $term['slug'] );
				$existing = term_exists( $slug, $taxonomy );
				if ( ! $existing ) {
					$parent_id = 0;
					if ( ! empty( $term['parent_slug'] ) ) {
						$parent = get_term_by( 'slug', sanitize_title( $term['parent_slug'] ), $taxonomy );
						$parent_id = $parent ? (int) $parent->term_id : 0;
					}
					$existing = wp_insert_term(
						sanitize_text_field( $term['name'] ?? $slug ),
						$taxonomy,
						array(
							'slug'        => $slug,
							'description' => sanitize_textarea_field( $term['description'] ?? '' ),
							'parent'      => $parent_id,
						)
					);
				}
				if ( is_wp_error( $existing ) ) {
					return $existing;
				}
				$ids[] = is_array( $existing ) ? (int) $existing['term_id'] : (int) $existing;
			}
			$set = wp_set_object_terms( $post_id, $ids, $taxonomy, false );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
		}
		return true;
	}
}
