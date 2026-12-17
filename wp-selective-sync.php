<?php
/**
 * Plugin Name:       WP Selective Sync
 * Plugin URI:        https://example.com/wp-selective-sync
 * Description:       Secure, administrator-confirmed synchronization of selected WordPress content between WordPress sites.
 * Version:           1.0.3
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Muhammad Wasif
 * License:           GPL-2.0-or-later
 * Text Domain:       wp-selective-sync
 */

defined( 'ABSPATH' ) || exit;

define( 'WPSS_VERSION', '1.0.3' );
define( 'WPSS_FILE', __FILE__ );
define( 'WPSS_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPSS_URL', plugin_dir_url( __FILE__ ) );

/**
 * Small, dependency-free class loader. Plugin classes are deliberately kept in
 * separate files so integrations can be added without growing the bootstrap.
 *
 * @param string $class Fully qualified class name.
 * @return void
 */
spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'WPSS_' ) ) {
			return;
		}

		$name = strtolower( str_replace( '_', '-', substr( $class, 5 ) ) );
		$base = WPSS_DIR . 'includes/class-' . $name . '.php';

		if ( 'WPSS_Core_Adapter' === $class ) {
			$base = WPSS_DIR . 'adapters/class-core-adapter.php';
		} elseif ( 'WPSS_Admin' === $class ) {
			$base = WPSS_DIR . 'admin/class-admin.php';
		}

		if ( is_readable( $base ) ) {
			require_once $base;
		}
	}
);

register_activation_hook( __FILE__, array( 'WPSS_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WPSS_Plugin', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		WPSS_Plugin::instance()->boot();
	}
);
