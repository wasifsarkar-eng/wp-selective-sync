<?php
/**
 * Safe export and replacement of supported post metadata.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Meta_Sync {
	/**
	 * @return array
	 */
	public static function excluded_keys() {
		$defaults = array(
			'_edit_lock',
			'_edit_last',
			'_wp_old_slug',
			'_thumbnail_id',
			'_wp_attached_file',
			'_wp_attachment_metadata',
			'_wp_attachment_image_alt',
		);
		$custom   = preg_split( '/\r\n|\r|\n/', (string) get_option( 'wpsync_excluded_meta_keys', '' ) );
		$keys     = array_filter( array_map( 'sanitize_key', array_merge( $defaults, $custom ?: array() ) ) );
		return (array) apply_filters( 'wpsync_excluded_meta_keys', array_unique( $keys ) );
	}

	/**
	 * @param string $key Meta key.
	 * @return bool
	 */
	public static function is_excluded( $key ) {
		$key = (string) $key;
		return 0 === strpos( $key, '_wpsync_' ) || in_array( $key, self::excluded_keys(), true ) || (bool) apply_filters( 'wpsync_exclude_meta_key', false, $key );
	}

	/**
	 * @param int $post_id Post ID.
	 * @return array
	 */
	public static function export( $post_id ) {
		$all    = get_post_meta( $post_id );
		$export = array();
		foreach ( $all as $key => $values ) {
			if ( self::is_excluded( $key ) || ! self::valid_key( $key ) ) {
				continue;
			}
			$export[ $key ] = array_map( 'maybe_unserialize', is_array( $values ) ? $values : array( $values ) );
		}
		ksort( $export, SORT_STRING );
		return $export;
	}

	/**
	 * Replaces only included metadata; excluded and platform-managed metadata are
	 * never deleted or copied.
	 *
	 * @param int   $post_id Destination post ID.
	 * @param array $meta Validated exported meta.
	 * @return true|WP_Error
	 */
	public static function apply( $post_id, array $meta ) {
		$current = get_post_meta( $post_id );
		foreach ( $current as $key => $values ) {
			if ( ! self::is_excluded( $key ) && self::valid_key( $key ) ) {
				delete_post_meta( $post_id, $key );
			}
		}

		foreach ( $meta as $key => $values ) {
			if ( ! self::valid_key( $key ) || self::is_excluded( $key ) || ! is_array( $values ) ) {
				continue;
			}
			foreach ( $values as $value ) {
				if ( ! self::valid_value( $value ) ) {
					return new WP_Error( 'wpsync_invalid_meta', __( 'The remote package contains an unsupported metadata value.', 'wp-selective-sync' ), array( 'meta_key' => $key ) );
				}
				add_post_meta( $post_id, $key, $value );
			}
		}
		return true;
	}

	/**
	 * @param string $key Meta key.
	 * @return bool
	 */
	private static function valid_key( $key ) {
		return is_string( $key ) && (bool) preg_match( '/^[A-Za-z0-9_:-]{1,191}$/', $key );
	}

	/**
	 * Limits data to serializable, bounded values; objects/resources are rejected.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Current depth.
	 * @return bool
	 */
	private static function valid_value( $value, $depth = 0 ) {
		if ( $depth > 8 ) {
			return false;
		}
		if ( is_null( $value ) || is_scalar( $value ) ) {
			return ! is_string( $value ) || strlen( $value ) <= 1048576;
		}
		if ( ! is_array( $value ) || count( $value ) > 500 ) {
			return false;
		}
		foreach ( $value as $key => $child ) {
			if ( ! is_int( $key ) && ! is_string( $key ) || ! self::valid_value( $child, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}
}
