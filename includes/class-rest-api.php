<?php
/**
 * Authenticated REST API and local admin-to-remote proxy operations.
 *
 * @package WP_Selective_Sync
 */

defined( 'ABSPATH' ) || exit;

class WPSS_REST_API {
	const NAMESPACE = 'wpsync/v1';
	const CONFIRMATION = 'I understand that selected content will be modified on the destination site.';

	/** @var WPSS_Sync_Engine */
	private $engine;

	/**
	 * @return void
	 */
	public function __construct() {
		$this->engine = new WPSS_Sync_Engine();
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * @return void
	 */
	public function register_routes() {
		$permission = array( 'permission_callback' => array( 'WPSS_Auth', 'rest_permission' ) );
		$this->route( '/status', WP_REST_Server::READABLE, array( $this, 'status' ), $permission );
		$this->route( '/site', WP_REST_Server::READABLE, array( $this, 'site' ), $permission );
		$this->route( '/content-types', WP_REST_Server::READABLE, array( $this, 'content_types' ), $permission );
		$this->route( '/items', WP_REST_Server::READABLE, array( $this, 'items' ), $permission );
		$this->route( '/compare', WP_REST_Server::CREATABLE, array( $this, 'compare' ), $permission );
		$this->route( '/push', WP_REST_Server::CREATABLE, array( $this, 'push' ), $permission );
		$this->route( '/pull', WP_REST_Server::CREATABLE, array( $this, 'pull' ), $permission );
		$this->route( '/media', WP_REST_Server::CREATABLE, array( $this, 'media' ), $permission );
		$this->route( '/sync-history', WP_REST_Server::READABLE, array( $this, 'sync_history' ), $permission );
		$this->route( '/rollback', WP_REST_Server::CREATABLE, array( $this, 'rollback' ), $permission );
	}

	/**
	 * @param string $path Route suffix.
	 * @param string $methods Methods.
	 * @param array  $callback Callback.
	 * @param array  $extra Shared args.
	 * @return void
	 */
	private function route( $path, $methods, $callback, array $extra ) {
		register_rest_route(
			self::NAMESPACE,
			$path,
			array_merge(
				$extra,
				array(
					'methods'  => $methods,
					'callback' => $callback,
				)
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function status( WP_REST_Request $request ) {
		return rest_ensure_response(
			array(
				'connected'      => true,
				'site_id'        => WPSS_Auth::site_id(),
				'site_url'       => home_url(),
				'wordpress'      => get_bloginfo( 'version' ),
				'plugin_version' => WPSS_VERSION,
				'php_version'    => PHP_VERSION,
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function site( WP_REST_Request $request ) {
		return rest_ensure_response(
			array(
				'site_id'  => WPSS_Auth::site_id(),
				'site_name' => get_bloginfo( 'name' ),
				'site_url' => home_url(),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function content_types( WP_REST_Request $request ) {
		$types = array();
		foreach ( ( new WPSS_Core_Adapter() )->content_types() as $name => $type ) {
			$types[] = array( 'name' => $name, 'label' => $type->labels->singular_name );
		}
		return rest_ensure_response( array( 'types' => $types ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function items( WP_REST_Request $request ) {
		$post_type = sanitize_key( $request->get_param( 'post_type' ) );
		$search    = sanitize_text_field( $request->get_param( 'search' ) );
		$page      = max( 1, absint( $request->get_param( 'page' ) ) );

		if ( WPSS_Auth::is_local_admin_request( $request ) && 'remote_to_local' === $request->get_param( 'direction' ) ) {
			$connection_id = $this->local_connection_id( $request );
			if ( is_wp_error( $connection_id ) ) {
				return $connection_id;
			}
			$result = WPSS_Remote_Client::for_connection( $connection_id )->request( 'GET', 'items', array(), compact( 'post_type', 'search', 'page' ) );
			return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
		}

		$scope = '';
		if ( WPSS_Auth::is_local_admin_request( $request ) && $request->get_param( 'connection_id' ) ) {
			$scope = $this->local_connection_id( $request );
		} elseif ( ! WPSS_Auth::is_local_admin_request( $request ) ) {
			$scope = $this->remote_connection_id( $request );
		}
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}
		$result = $this->engine->list_local_items( $post_type, $search, $page, $scope );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function compare( WP_REST_Request $request ) {
		if ( ! WPSS_Auth::is_local_admin_request( $request ) ) {
			$connection_id = $this->remote_connection_id( $request );
			if ( is_wp_error( $connection_id ) ) {
				return $connection_id;
			}
			$packages = $this->packages_param( $request );
			return is_wp_error( $packages ) ? $packages : rest_ensure_response( array( 'results' => $this->engine->compare_packages( $packages, $connection_id ) ) );
		}

		$connection_id = $this->local_connection_id( $request );
		if ( is_wp_error( $connection_id ) ) {
			return $connection_id;
		}
		$direction = $this->direction( $request );
		$ids       = $this->ids_param( $request );
		$post_type = sanitize_key( $request->get_param( 'post_type' ) );
		if ( is_wp_error( $ids ) || ! $post_type ) {
			return is_wp_error( $ids ) ? $ids : new WP_Error( 'wpsync_type', __( 'Choose a supported content type.', 'wp-selective-sync' ), array( 'status' => 400 ) );
		}

		$client = WPSS_Remote_Client::for_connection( $connection_id );
		if ( 'local_to_remote' === $direction ) {
			$packages = $this->engine->export_ids( $ids, $post_type );
			if ( is_wp_error( $packages ) ) {
				return $packages;
			}
			$result = $client->request( 'POST', 'compare', array( 'items' => $packages ) );
			return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
		}

		$pulled = $client->request( 'POST', 'pull', array( 'ids' => $ids, 'post_type' => $post_type ) );
		if ( is_wp_error( $pulled ) ) {
			return $pulled;
		}
		return rest_ensure_response( array( 'results' => $this->engine->compare_packages( $pulled['items'] ?? array(), $connection_id ) ) );
	}

	/**
	 * Executes only after the exact confirmation sentence is supplied by a local
	 * administrator. A remote request has already crossed that local boundary and
	 * is required to carry an explicit confirmed flag.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function push( WP_REST_Request $request ) {
		if ( ! WPSS_Auth::is_local_admin_request( $request ) ) {
			if ( true !== $request->get_param( 'confirmed' ) ) {
				return new WP_Error( 'wpsync_confirmation', __( 'The remote synchronization was not explicitly confirmed.', 'wp-selective-sync' ), array( 'status' => 400 ) );
			}
			$connection_id = $this->remote_connection_id( $request );
			$packages      = $this->packages_param( $request );
			$sync_id       = sanitize_text_field( $request->get_param( 'sync_id' ) );
			if ( is_wp_error( $connection_id ) || is_wp_error( $packages ) || ! preg_match( '/^SYNC-[A-Z0-9-]{10,64}$/', $sync_id ) ) {
				return is_wp_error( $connection_id ) ? $connection_id : ( is_wp_error( $packages ) ? $packages : new WP_Error( 'wpsync_sync_id', __( 'A valid sync ID is required.', 'wp-selective-sync' ), array( 'status' => 400 ) ) );
			}
			$resolutions = is_array( $request->get_param( 'resolutions' ) ) ? $request->get_param( 'resolutions' ) : array();
			return rest_ensure_response( array( 'sync_id' => $sync_id, 'results' => $this->engine->apply_to_local( $packages, $connection_id, 'remote_to_local', $sync_id, $resolutions ) ) );
		}

		if ( self::CONFIRMATION !== trim( (string) $request->get_param( 'confirmation' ) ) ) {
			return new WP_Error( 'wpsync_confirmation', __( 'Type the required confirmation sentence before applying synchronization.', 'wp-selective-sync' ), array( 'status' => 400 ) );
		}
		$connection_id = $this->local_connection_id( $request );
		$ids           = $this->ids_param( $request );
		$direction     = $this->direction( $request );
		$post_type     = sanitize_key( $request->get_param( 'post_type' ) );
		$resolutions   = is_array( $request->get_param( 'resolutions' ) ) ? $request->get_param( 'resolutions' ) : array();
		if ( is_wp_error( $connection_id ) || is_wp_error( $ids ) || ! $post_type ) {
			return is_wp_error( $connection_id ) ? $connection_id : ( is_wp_error( $ids ) ? $ids : new WP_Error( 'wpsync_type', __( 'Choose a supported content type.', 'wp-selective-sync' ), array( 'status' => 400 ) ) );
		}

		$sync_id = WPSS_Logger::new_sync_id();
		if ( 'local_to_remote' === $direction ) {
			$result = $this->engine->push_local_to_remote( $ids, $post_type, $connection_id, $resolutions, $sync_id );
			return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'sync_id' => $sync_id, 'results' => $result ) );
		}

		$client = WPSS_Remote_Client::for_connection( $connection_id );
		$pulled = $client->request( 'POST', 'pull', array( 'ids' => $ids, 'post_type' => $post_type ) );
		if ( is_wp_error( $pulled ) ) {
			return $pulled;
		}
		return rest_ensure_response( array( 'sync_id' => $sync_id, 'results' => $this->engine->apply_to_local( $pulled['items'] ?? array(), $connection_id, 'remote_to_local', $sync_id, $resolutions, $client ) ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function pull( WP_REST_Request $request ) {
		$ids       = $this->ids_param( $request );
		$post_type = sanitize_key( $request->get_param( 'post_type' ) );
		if ( is_wp_error( $ids ) || ! $post_type ) {
			return is_wp_error( $ids ) ? $ids : new WP_Error( 'wpsync_type', __( 'A supported content type is required.', 'wp-selective-sync' ), array( 'status' => 400 ) );
		}
		$packages = $this->engine->export_ids( $ids, $post_type );
		return is_wp_error( $packages ) ? $packages : rest_ensure_response( array( 'items' => $packages ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function media( WP_REST_Request $request ) {
		$action = sanitize_key( $request->get_param( 'action' ) );
		if ( 'export' === $action ) {
			$attachment = WPSS_Media_Sync::export_attachment( absint( $request->get_param( 'attachment_id' ) ) );
			return is_wp_error( $attachment ) ? $attachment : rest_ensure_response( $attachment );
		}
		if ( 'import' !== $action || true !== $request->get_param( 'confirmed' ) || ! sanitize_text_field( $request->get_param( 'sync_id' ) ) ) {
			return new WP_Error( 'wpsync_media_confirmation', __( 'Media import requires a confirmed synchronization ID.', 'wp-selective-sync' ), array( 'status' => 400 ) );
		}
		$connection_id = WPSS_Auth::is_local_admin_request( $request ) ? $this->local_connection_id( $request ) : $this->remote_connection_id( $request );
		if ( is_wp_error( $connection_id ) ) {
			return $connection_id;
		}
		$result = WPSS_Media_Sync::import_attachment( $request->get_params(), $connection_id );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function sync_history( WP_REST_Request $request ) {
		$rows = array();
		foreach ( WPSS_Database::recent_logs( min( 200, max( 1, absint( $request->get_param( 'limit' ) ?: 100 ) ) ) ) as $log ) {
			$rows[] = array(
				'id'             => (int) $log->id,
				'sync_id'        => $log->sync_id,
				'connection_id'  => $log->connection_id,
				'direction'      => $log->direction,
				'post_type'      => $log->post_type,
				'object_id'      => (int) $log->object_id,
				'remote_object_id' => (int) $log->remote_object_id,
				'status'         => $log->status,
				'message'        => $log->message,
				'created_at'     => $log->created_at,
				'ended_at'       => $log->ended_at,
				'can_rollback'   => 'success' === $log->status && ! empty( $log->rollback_data ),
			);
		}
		return rest_ensure_response( array( 'logs' => $rows ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function rollback( WP_REST_Request $request ) {
		if ( WPSS_Auth::is_local_admin_request( $request ) && self::CONFIRMATION !== trim( (string) $request->get_param( 'confirmation' ) ) ) {
			return new WP_Error( 'wpsync_confirmation', __( 'Type the required confirmation sentence before rollback.', 'wp-selective-sync' ), array( 'status' => 400 ) );
		}
		if ( ! WPSS_Auth::is_local_admin_request( $request ) && true !== $request->get_param( 'confirmed' ) ) {
			return new WP_Error( 'wpsync_confirmation', __( 'The remote rollback was not explicitly confirmed.', 'wp-selective-sync' ), array( 'status' => 400 ) );
		}
		$log_id = absint( $request->get_param( 'log_id' ) );

		if ( WPSS_Auth::is_local_admin_request( $request ) ) {
			$log = WPSS_Database::get_log( $log_id );
			if ( $log && empty( $log->rollback_data ) ) {
				$details = json_decode( $log->details, true );
				if ( ! empty( $details['remote_log_id'] ) ) {
					$response = WPSS_Remote_Client::for_connection( $log->connection_id )->request( 'POST', 'rollback', array( 'log_id' => absint( $details['remote_log_id'] ), 'confirmed' => true ) );
					return is_wp_error( $response ) ? $response : rest_ensure_response( $response );
				}
			}
			return $this->engine->rollback( $log_id );
		}

		$connection_id = $this->remote_connection_id( $request );
		if ( is_wp_error( $connection_id ) ) {
			return $connection_id;
		}
		return $this->engine->rollback( $log_id, $connection_id );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return string|WP_Error
	 */
	private function local_connection_id( WP_REST_Request $request ) {
		$id         = sanitize_key( $request->get_param( 'connection_id' ) );
		$connection = WPSS_Connection::get( $id );
		return $connection && ! empty( $connection['enabled'] ) ? $id : new WP_Error( 'wpsync_connection', __( 'Choose an enabled remote connection.', 'wp-selective-sync' ), array( 'status' => 400 ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return string|WP_Error
	 */
	private function remote_connection_id( WP_REST_Request $request ) {
		$connection = WPSS_Connection::by_remote_site_id( (string) $request->get_header( 'X-WPSync-Site' ) );
		return is_array( $connection ) && ! empty( $connection['id'] ) ? $connection['id'] : new WP_Error( 'wpsync_connection', __( 'Could not identify the authenticated remote connection.', 'wp-selective-sync' ), array( 'status' => 403 ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return string
	 */
	private function direction( WP_REST_Request $request ) {
		return 'remote_to_local' === $request->get_param( 'direction' ) ? 'remote_to_local' : 'local_to_remote';
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return int[]|WP_Error
	 */
	private function ids_param( WP_REST_Request $request ) {
		$ids = $request->get_param( 'ids' );
		if ( ! is_array( $ids ) || ! $ids || count( $ids ) > 20 ) {
			return new WP_Error( 'wpsync_items', __( 'Select between one and twenty content items per synchronization.', 'wp-selective-sync' ), array( 'status' => 400 ) );
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		return $ids ? $ids : new WP_Error( 'wpsync_items', __( 'The selected content item IDs are invalid.', 'wp-selective-sync' ), array( 'status' => 400 ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	private function packages_param( WP_REST_Request $request ) {
		$items = $request->get_param( 'items' );
		if ( ! is_array( $items ) || ! $items || count( $items ) > 20 ) {
			return new WP_Error( 'wpsync_packages', __( 'The request must contain between one and twenty content packages.', 'wp-selective-sync' ), array( 'status' => 400 ) );
		}
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['sync_uuid'] ) || empty( $item['post_type'] ) ) {
				return new WP_Error( 'wpsync_package', __( 'One supplied content package is invalid.', 'wp-selective-sync' ), array( 'status' => 400 ) );
			}
		}
		return $items;
	}
}
