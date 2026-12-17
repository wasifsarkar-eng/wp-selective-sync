<?php
/**
 * Limited, content-aware environment URL rewriting.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_URL_Rewriter {
	/**
	 * Rewrites only exported content and exported meta values. It never performs a
	 * database-wide replacement and does not touch arbitrary WordPress options.
	 *
	 * @param array $package Exported content package.
	 * @param array $attachment_id_map Source-to-destination attachment IDs.
	 * @return array
	 */
	public static function for_destination( array $package, array $attachment_id_map = array() ) {
		$source      = untrailingslashit( esc_url_raw( $package['site_url'] ?? '' ) );
		$destination = untrailingslashit( home_url() );

		foreach ( array( 'content', 'excerpt' ) as $field ) {
			$package[ $field ] = self::replace_url( (string) ( $package[ $field ] ?? '' ), $source, $destination );
			$package[ $field ] = self::replace_known_media_ids( $package[ $field ], $attachment_id_map );
		}
		if ( isset( $package['meta'] ) && is_array( $package['meta'] ) ) {
			$package['meta'] = self::replace_meta( $package['meta'], $source, $destination );
		}
		return $package;
	}

	/**
	 * @param mixed  $value Meta value.
	 * @param string $source Source URL.
	 * @param string $destination Destination URL.
	 * @return mixed
	 */
	private static function replace_meta( $value, $source, $destination ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				$value[ $key ] = self::replace_meta( $child, $source, $destination );
			}
			return $value;
		}
		return is_string( $value ) ? self::replace_url( $value, $source, $destination ) : $value;
	}

	/**
	 * @param string $value Content text.
	 * @param string $source Source URL.
	 * @param string $destination Destination URL.
	 * @return string
	 */
	private static function replace_url( $value, $source, $destination ) {
		if ( '' === $source || $source === $destination ) {
			return $value;
		}
		return str_replace( $source, $destination, $value );
	}

	/**
	 * Replaces IDs in WordPress' known wp-image-N class convention only. Other
	 * plugin markup is intentionally left to a future, explicit adapter.
	 *
	 * @param string $content Markup/block content.
	 * @param array  $map IDs keyed by source ID.
	 * @return string
	 */
	private static function replace_known_media_ids( $content, array $map ) {
		if ( ! $map ) {
			return $content;
		}
		return preg_replace_callback(
			'/wp-image-([0-9]+)/',
			static function ( $match ) use ( $map ) {
				$source = absint( $match[1] );
				return isset( $map[ $source ] ) ? 'wp-image-' . absint( $map[ $source ] ) : $match[0];
			},
			$content
		);
	}
}
