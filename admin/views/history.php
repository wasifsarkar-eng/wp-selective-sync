<?php
/** @var array $logs */
defined( 'ABSPATH' ) || exit;
?>
<div class="wrap wpsync-wrap" id="wpsync-history">
	<h1><?php esc_html_e( 'Synchronization History', 'wp-selective-sync' ); ?></h1>
	<?php if ( ! empty( $notice ) ) : ?><div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div><?php endif; ?>
	<div class="wpsync-card"><p><?php esc_html_e( 'Each row is an administrator audit record. A rollback restores the pre-sync snapshot where one was captured; media files that have since changed may require manual review.', 'wp-selective-sync' ); ?></p>
	<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Date', 'wp-selective-sync' ); ?></th><th><?php esc_html_e( 'Sync ID', 'wp-selective-sync' ); ?></th><th><?php esc_html_e( 'Direction', 'wp-selective-sync' ); ?></th><th><?php esc_html_e( 'Object', 'wp-selective-sync' ); ?></th><th><?php esc_html_e( 'Status', 'wp-selective-sync' ); ?></th><th><?php esc_html_e( 'Message', 'wp-selective-sync' ); ?></th><th><?php esc_html_e( 'Actions', 'wp-selective-sync' ); ?></th></tr></thead><tbody>
	<?php foreach ( $logs as $log ) : ?>
		<tr><td><?php echo esc_html( get_date_from_gmt( $log->created_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?></td><td><code><?php echo esc_html( $log->sync_id ); ?></code></td><td><?php echo esc_html( str_replace( '_', ' → ', $log->direction ) ); ?></td><td><?php echo esc_html( $log->post_type . ' #' . $log->object_id ); ?></td><td><span class="wpsync-status wpsync-status-<?php echo esc_attr( $log->status ); ?>"><?php echo esc_html( strtoupper( $log->status ) ); ?></span></td><td><?php echo esc_html( $log->message ); ?></td><td><?php if ( 'success' === $log->status && ( ! empty( $log->rollback_data ) || false !== strpos( $log->details, 'remote_log_id' ) ) ) : ?><button type="button" class="button wpsync-rollback" data-log-id="<?php echo esc_attr( $log->id ); ?>"><?php esc_html_e( 'Rollback', 'wp-selective-sync' ); ?></button><?php else : ?>—<?php endif; ?></td></tr>
	<?php endforeach; ?>
	<?php if ( ! $logs ) : ?><tr><td colspan="7"><?php esc_html_e( 'No synchronization activity has been recorded yet.', 'wp-selective-sync' ); ?></td></tr><?php endif; ?>
	</tbody></table></div>
</div>
