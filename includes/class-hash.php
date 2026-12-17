<?php
/**
 * Deterministic normalisation and hashing of supported sync data.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Hash {
	/**
	 * @param mixed $value Source value.
	 * @return mixed
	 */
	public static function normalise( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				$value[ $key ] = self::normalise( $child );
			}
			if ( self::is_associative( $value ) ) {
				ksort( $value, SORT_STRING );
			} else {
				usort(
					$value,
					static function ( $left, $right ) {
						return strcmp( wp_json_encode( $left ), wp_json_encode( $right ) );
					}
				);
			}
			return $value;
		}
		if ( is_object( $value ) ) {
			return self::normalise( (array) $value );
		}
		return is_string( $value ) ? str_replace( array( "\r\n", "\r" ), "\n", $value ) : $value;
	}

	/**
	 * @param array $package Exported package.
	 * @return string SHA-256 digest.
	 */
	public static function package( array $package ) {
		$hashable = $package;
		$site_url = untrailingslashit( esc_url_raw( $hashable['site_url'] ?? '' ) );
		if ( $site_url ) {
			$hashable = self::replace_site_url( $hashable, $site_url );
		}
		if ( isset( $hashable['content'] ) && is_string( $hashable['content'] ) ) {
			$hashable['content'] = preg_replace( '/wp-image-[0-9]+/', 'wp-image-{media}', $hashable['content'] );
		}
		unset( $hashable['id'], $hashable['modified_gmt'], $hashable['sync_uuid'], $hashable['hash'], $hashable['media'], $hashable['media_ids'], $hashable['site_url'], $hashable['attachment_id_map'] );
		return hash( 'sha256', wp_json_encode( self::normalise( $hashable ) ) );
	}

	/**
	 * @param mixed  $value Value to canonicalise.
	 * @param string $site_url Current source's URL.
	 * @return mixed
	 */
	private static function replace_site_url( $value, $site_url ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				$value[ $key ] = self::replace_site_url( $child, $site_url );
			}
			return $value;
		}
		return is_string( $value ) ? str_replace( $site_url, '{site-url}', $value ) : $value;
	}

	/**
	 * @param array $array Value.
	 * @return bool
	 */
	private static function is_associative( array $array ) {
		if ( ! $array ) {
			return false;
		}
		return array_keys( $array ) !== range( 0, count( $array ) - 1 );
	}
}
