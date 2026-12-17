<?php
/**
 * WordPress administration screens and protected form actions.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_Admin {
	/** @var string[] */
	private $hooks = array();

	/**
	 * @return void
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_wpsync_save_connection', array( $this, 'save_connection' ) );
		add_action( 'admin_post_wpsync_delete_connection', array( $this, 'delete_connection' ) );
		add_action( 'admin_post_wpsync_test_connection', array( $this, 'test_connection' ) );
		add_action( 'admin_post_wpsync_save_settings', array( $this, 'save_settings' ) );
	}

	/**
	 * @return void
	 */
	public function menu() {
		$this->hooks[] = add_menu_page( __( 'WP Selective Sync', 'wp-selective-sync' ), __( 'WP Selective Sync', 'wp-selective-sync' ), 'wpsync_manage', 'wp-selective-sync', array( $this, 'render_sync' ), 'dashicons-update-alt', 58 );
		$this->hooks[] = add_submenu_page( 'wp-selective-sync', __( 'Sync', 'wp-selective-sync' ), __( 'Sync', 'wp-selective-sync' ), 'wpsync_manage', 'wp-selective-sync', array( $this, 'render_sync' ) );
		$this->hooks[] = add_submenu_page( 'wp-selective-sync', __( 'Connections', 'wp-selective-sync' ), __( 'Connections', 'wp-selective-sync' ), 'wpsync_manage', 'wpsync-connections', array( $this, 'render_connections' ) );
		$this->hooks[] = add_submenu_page( 'wp-selective-sync', __( 'History', 'wp-selective-sync' ), __( 'History', 'wp-selective-sync' ), 'wpsync_manage', 'wpsync-history', array( $this, 'render_history' ) );
		$this->hooks[] = add_submenu_page( 'wp-selective-sync', __( 'Settings', 'wp-selective-sync' ), __( 'Settings', 'wp-selective-sync' ), 'wpsync_manage', 'wpsync-settings', array( $this, 'render_settings' ) );
	}

	/**
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public function assets( $hook ) {
		if ( ! in_array( $hook, $this->hooks, true ) ) {
			return;
		}
		wp_enqueue_style( 'wpsync-admin', WPSS_URL . 'admin/css/admin.css', array(), WPSS_VERSION );
		wp_enqueue_script( 'wpsync-admin', WPSS_URL . 'admin/js/admin.js', array(), WPSS_VERSION, true );
		wp_localize_script(
			'wpsync-admin',
			'WPSSAdmin',
			array(
				'restUrl'      => esc_url_raw( rest_url( WPSS_REST_API::NAMESPACE . '/' ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'confirmation' => WPSS_REST_API::CONFIRMATION,
				'i18n'         => array(
					'networkError' => __( 'The request failed. Check the detailed response and connection status.', 'wp-selective-sync' ),
					'loading'      => __( 'Loading…', 'wp-selective-sync' ),
				),
			)
		);
	}

	/** @return void */
	public function render_sync() {
		$this->render( 'sync', array( 'connections' => WPSS_Connection::all(), 'types' => ( new WPSS_Core_Adapter() )->content_types() ) );
	}

	/** @return void */
	public function render_connections() {
		$this->render( 'connection', array( 'connections' => WPSS_Connection::all(), 'site_id' => WPSS_Auth::site_id() ) );
	}

	/** @return void */
	public function render_history() {
		$this->render( 'history', array( 'logs' => WPSS_Database::recent_logs( 150 ) ) );
	}

	/** @return void */
	public function render_settings() {
		$users = get_users( array( 'role' => 'administrator', 'orderby' => 'display_name', 'order' => 'ASC' ) );
		$this->render( 'settings', array( 'site_id' => WPSS_Auth::site_id(), 'users' => $users ) );
	}

	/**
	 * @param string $view View basename.
	 * @param array  $data Template variables.
	 * @return void
	 */
	private function render( $view, array $data ) {
		if ( ! current_user_can( 'wpsync_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage WP Selective Sync.', 'wp-selective-sync' ) );
		}
		$notice = get_transient( 'wpsync_notice_' . get_current_user_id() );
		delete_transient( 'wpsync_notice_' . get_current_user_id() );
		extract( $data, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
		include WPSS_DIR . 'admin/views/' . $view . '.php';
	}

	/** @return void */
	public function save_connection() {
		$this->guard( 'wpsync_save_connection' );
		$id     = sanitize_key( $_POST['connection_id'] ?? '' );
		$result = WPSS_Connection::save( wp_unslash( $_POST ), $id );
		$this->notice_and_redirect( is_wp_error( $result ) ? $result->get_error_message() : __( 'Connection saved. Its secrets are encrypted and will not be shown again.', 'wp-selective-sync' ), is_wp_error( $result ) ? 'error' : 'success', 'wpsync-connections' );
	}

	/** @return void */
	public function delete_connection() {
		$this->guard( 'wpsync_delete_connection' );
		$deleted = WPSS_Connection::delete( sanitize_key( $_POST['connection_id'] ?? '' ) );
		$this->notice_and_redirect( $deleted ? __( 'Connection removed.', 'wp-selective-sync' ) : __( 'Connection could not be found.', 'wp-selective-sync' ), $deleted ? 'success' : 'error', 'wpsync-connections' );
	}

	/** @return void */
	public function test_connection() {
		$this->guard( 'wpsync_test_connection' );
		$result = WPSS_Connection::test( sanitize_key( $_POST['connection_id'] ?? '' ) );
		if ( is_wp_error( $result ) ) {
			$this->notice_and_redirect( sprintf( __( 'Connection failed: %s', 'wp-selective-sync' ), $result->get_error_message() ), 'error', 'wpsync-connections' );
		}
		$message = sprintf( __( 'Connected to %1$s. WordPress %2$s, WP Selective Sync %3$s.', 'wp-selective-sync' ), esc_url_raw( $result['site_url'] ?? '' ), sanitize_text_field( $result['wordpress'] ?? '' ), sanitize_text_field( $result['plugin_version'] ?? '' ) );
		$this->notice_and_redirect( $message, 'success', 'wpsync-connections' );
	}

	/** @return void */
	public function save_settings() {
		$this->guard( 'wpsync_save_settings' );
		update_option( 'wpsync_excluded_meta_keys', sanitize_textarea_field( wp_unslash( $_POST['excluded_meta_keys'] ?? '' ) ), false );
		update_option( 'wpsync_fallback_author_id', absint( $_POST['fallback_author_id'] ?? 0 ), false );
		update_option( 'wpsync_delete_data_on_uninstall', empty( $_POST['delete_data_on_uninstall'] ) ? 0 : 1, false );
		$this->notice_and_redirect( __( 'Settings saved.', 'wp-selective-sync' ), 'success', 'wpsync-settings' );
	}

	/**
	 * @param string $action Nonce action.
	 * @return void
	 */
	private function guard( $action ) {
		if ( ! current_user_can( 'wpsync_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage WP Selective Sync.', 'wp-selective-sync' ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * @param string $message Notice message.
	 * @param string $type Notice type.
	 * @param string $page Destination page.
	 * @return void
	 */
	private function notice_and_redirect( $message, $type, $page ) {
		set_transient( 'wpsync_notice_' . get_current_user_id(), array( 'message' => $message, 'type' => $type ), MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=' . $page ) );
		exit;
	}
}
