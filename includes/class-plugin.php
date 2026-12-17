<?php
/**
 * Plugin lifecycle and service registration.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Plugin {
	/** @var WPSS_Plugin|null */
	private static $instance = null;

	/** @var bool */
	private $booted = false;

	/**
	 * @return WPSS_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Initialises runtime services.
	 *
	 * @return void
	 */
	public function boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		if ( version_compare( (string) get_option( 'wpsync_db_version', '0' ), WPSS_Database::VERSION, '<' ) ) {
			WPSS_Database::install();
			update_option( 'wpsync_db_version', WPSS_Database::VERSION, false );
		}
		WPSS_Auth::site_id();
		new WPSS_REST_API();

		if ( is_admin() ) {
			new WPSS_Admin();
		}
	}

	/**
	 * Installs schema and grants the narrowly scoped capability to administrators.
	 *
	 * @return void
	 */
	public static function activate() {
		WPSS_Database::install();
		WPSS_Auth::site_id();

		$administrator = get_role( 'administrator' );
		if ( $administrator ) {
			$administrator->add_cap( 'wpsync_manage' );
		}

		update_option( 'wpsync_db_version', WPSS_Database::VERSION, false );
	}

	/**
	 * The capability is retained on deactivation so a temporary deactivation does
	 * not unexpectedly revoke an administrator's explicit permissions.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'wpsync_cleanup_logs' );
	}
}
