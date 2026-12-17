<?php
/** @var array $connections */
/** @var string $site_id */
defined( 'ABSPATH' ) || exit;
?>
<div class="wrap wpsync-wrap">
	<h1><?php esc_html_e( 'Connections', 'wp-selective-sync' ); ?></h1>
	<?php if ( ! empty( $notice ) ) : ?><div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div><?php endif; ?>
	<div class="wpsync-card">
		<h2><?php esc_html_e( 'Reciprocal secure pairing', 'wp-selective-sync' ); ?></h2>
		<p><?php esc_html_e( 'Every site needs this plugin and a matching connection record. Use HTTPS. Secrets are encrypted at rest and are never displayed again after saving.', 'wp-selective-sync' ); ?></p>
		<p><strong><?php esc_html_e( 'This site ID:', 'wp-selective-sync' ); ?></strong> <code><?php echo esc_html( $site_id ); ?></code></p>
		<ol>
			<li><?php esc_html_e( 'Create a record here using the remote site ID. Before saving, generate and exchange both 32+ character secrets with an administrator on the remote site.', 'wp-selective-sync' ); ?></li>
			<li><?php esc_html_e( 'On the remote site, create the reciprocal record using this site ID. Its incoming secret is this record’s remote access secret; this record’s incoming secret is the remote record’s remote access secret.', 'wp-selective-sync' ); ?></li>
			<li><?php esc_html_e( 'Save both records, then test from each site. This mutual setup authorizes both directions.', 'wp-selective-sync' ); ?></li>
		</ol>
	</div>
	<div class="wpsync-card">
		<h2><?php esc_html_e( 'Add connection', 'wp-selective-sync' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wpsync-connection-form">
			<?php wp_nonce_field( 'wpsync_save_connection' ); ?><input type="hidden" name="action" value="wpsync_save_connection">
			<table class="form-table" role="presentation"><tbody>
				<tr><th><label for="wpsync-name"><?php esc_html_e( 'Connection name', 'wp-selective-sync' ); ?></label></th><td><input required id="wpsync-name" name="name" class="regular-text" placeholder="Staging"></td></tr>
				<tr><th><label for="wpsync-url"><?php esc_html_e( 'Remote HTTPS URL', 'wp-selective-sync' ); ?></label></th><td><input required id="wpsync-url" name="remote_url" type="url" class="regular-text" placeholder="https://staging.example.com"><p class="description"><?php esc_html_e( 'HTTP and redirects are rejected.', 'wp-selective-sync' ); ?></p></td></tr>
				<tr><th><label for="wpsync-site-id"><?php esc_html_e( 'Remote site ID', 'wp-selective-sync' ); ?></label></th><td><input required id="wpsync-site-id" name="remote_site_id" class="regular-text" minlength="16"></td></tr>
				<tr><th><label for="wpsync-incoming-secret"><?php esc_html_e( 'Incoming request secret', 'wp-selective-sync' ); ?></label></th><td><input required id="wpsync-incoming-secret" name="incoming_secret" class="large-text code" minlength="32" autocomplete="new-password"><button type="button" class="button wpsync-generate-secret" data-target="wpsync-incoming-secret"><?php esc_html_e( 'Generate', 'wp-selective-sync' ); ?></button><p class="description"><?php esc_html_e( 'Give this to the remote site as this connection’s Remote access secret.', 'wp-selective-sync' ); ?></p></td></tr>
				<tr><th><label for="wpsync-outbound-secret"><?php esc_html_e( 'Remote access secret', 'wp-selective-sync' ); ?></label></th><td><input required id="wpsync-outbound-secret" name="outbound_secret" class="large-text code" minlength="32" autocomplete="new-password"><button type="button" class="button wpsync-generate-secret" data-target="wpsync-outbound-secret"><?php esc_html_e( 'Generate', 'wp-selective-sync' ); ?></button><p class="description"><?php esc_html_e( 'Paste the remote record’s Incoming request secret.', 'wp-selective-sync' ); ?></p></td></tr>
				<tr><th><?php esc_html_e( 'Enabled', 'wp-selective-sync' ); ?></th><td><label><input type="checkbox" name="enabled" value="1" checked> <?php esc_html_e( 'Allow this connection to send and receive sync requests', 'wp-selective-sync' ); ?></label></td></tr>
			</tbody></table>
			<?php submit_button( __( 'Save connection', 'wp-selective-sync' ) ); ?>
		</form>
	</div>
	<div class="wpsync-card"><h2><?php esc_html_e( 'Configured connections', 'wp-selective-sync' ); ?></h2>
		<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Name', 'wp-selective-sync' ); ?></th><th><?php esc_html_e( 'Remote site', 'wp-selective-sync' ); ?></th><th><?php esc_html_e( 'Status', 'wp-selective-sync' ); ?></th><th><?php esc_html_e( 'Last test', 'wp-selective-sync' ); ?></th><th><?php esc_html_e( 'Actions', 'wp-selective-sync' ); ?></th></tr></thead><tbody>
		<?php foreach ( $connections as $connection ) : ?><tr><td><?php echo esc_html( $connection['name'] ); ?></td><td><code><?php echo esc_html( $connection['remote_url'] ); ?></code><br><small><?php echo esc_html( $connection['remote_site_id'] ); ?></small></td><td><?php echo ! empty( $connection['enabled'] ) ? esc_html__( 'Enabled', 'wp-selective-sync' ) : esc_html__( 'Disabled', 'wp-selective-sync' ); ?></td><td><?php echo esc_html( $connection['last_tested_at'] ?: '—' ); ?><br><small><?php echo esc_html( $connection['last_test'] ?: '' ); ?></small></td><td class="wpsync-actions"><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'wpsync_test_connection' ); ?><input type="hidden" name="action" value="wpsync_test_connection"><input type="hidden" name="connection_id" value="<?php echo esc_attr( $connection['id'] ); ?>"><button class="button" type="submit"><?php esc_html_e( 'Test', 'wp-selective-sync' ); ?></button></form><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Remove this connection? Its history remains intact.', 'wp-selective-sync' ) ); ?>');"><?php wp_nonce_field( 'wpsync_delete_connection' ); ?><input type="hidden" name="action" value="wpsync_delete_connection"><input type="hidden" name="connection_id" value="<?php echo esc_attr( $connection['id'] ); ?>"><button class="button-link-delete" type="submit"><?php esc_html_e( 'Remove', 'wp-selective-sync' ); ?></button></form></td></tr><?php endforeach; ?>
		<?php if ( ! $connections ) : ?><tr><td colspan="5"><?php esc_html_e( 'No connections configured.', 'wp-selective-sync' ); ?></td></tr><?php endif; ?>
		</tbody></table>
	</div>
</div>
