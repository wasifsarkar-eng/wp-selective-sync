<?php
/** @var string $site_id */
/** @var WP_User[] $users */
defined( 'ABSPATH' ) || exit;
?>
<div class="wrap wpsync-wrap">
	<h1><?php esc_html_e( 'WP Selective Sync Settings', 'wp-selective-sync' ); ?></h1>
	<?php if ( ! empty( $notice ) ) : ?><div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div><?php endif; ?>
	<div class="wpsync-card"><h2><?php esc_html_e( 'Site identity', 'wp-selective-sync' ); ?></h2><p><?php esc_html_e( 'Use this immutable ID when creating reciprocal connections on other installations. It contains no credentials.', 'wp-selective-sync' ); ?></p><p><code class="wpsync-site-id"><?php echo esc_html( $site_id ); ?></code></p></div>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'wpsync_save_settings' ); ?><input type="hidden" name="action" value="wpsync_save_settings">
		<div class="wpsync-card"><h2><?php esc_html_e( 'Content safeguards', 'wp-selective-sync' ); ?></h2>
			<table class="form-table" role="presentation"><tbody>
				<tr><th><label for="wpsync-author"><?php esc_html_e( 'Fallback author', 'wp-selective-sync' ); ?></label></th><td><select id="wpsync-author" name="fallback_author_id"><option value="0"><?php esc_html_e( 'First administrator (default)', 'wp-selective-sync' ); ?></option><?php foreach ( $users as $user ) : ?><option value="<?php echo esc_attr( $user->ID ); ?>" <?php selected( (int) get_option( 'wpsync_fallback_author_id' ), $user->ID ); ?>><?php echo esc_html( $user->display_name . ' (' . $user->user_login . ')' ); ?></option><?php endforeach; ?></select><p class="description"><?php esc_html_e( 'Used only when a source author login does not exist on this installation.', 'wp-selective-sync' ); ?></p></td></tr>
				<tr><th><label for="wpsync-excluded-meta"><?php esc_html_e( 'Additional excluded meta keys', 'wp-selective-sync' ); ?></label></th><td><textarea id="wpsync-excluded-meta" name="excluded_meta_keys" class="large-text code" rows="8" placeholder="api_token&#10;private_key"><?php echo esc_textarea( get_option( 'wpsync_excluded_meta_keys', '' ) ); ?></textarea><p class="description"><?php esc_html_e( 'One exact meta key per line. Core edit locks, old slugs, sync internals, attachment file metadata, and featured-image IDs are already excluded.', 'wp-selective-sync' ); ?></p></td></tr>
			</tbody></table>
		</div>
		<div class="wpsync-card wpsync-danger"><h2><?php esc_html_e( 'Uninstall behavior', 'wp-selective-sync' ); ?></h2><label><input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( (bool) get_option( 'wpsync_delete_data_on_uninstall' ) ); ?>> <?php esc_html_e( 'Delete WP Selective Sync tables, mappings, logs, and settings when the plugin is deleted.', 'wp-selective-sync' ); ?></label><p class="description"><?php esc_html_e( 'Leave unchecked to retain audit records and mappings after uninstall.', 'wp-selective-sync' ); ?></p></div>
		<?php submit_button( __( 'Save settings', 'wp-selective-sync' ) ); ?>
	</form>
</div>
