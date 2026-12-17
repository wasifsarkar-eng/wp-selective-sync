<?php
/** @var array $connections */
/** @var array $types */
defined( 'ABSPATH' ) || exit;
?>
<div class="wrap wpsync-wrap" id="wpsync-sync">
	<h1><?php esc_html_e( 'WP Selective Sync', 'wp-selective-sync' ); ?></h1>
	<p class="description"><?php esc_html_e( 'Compare first, review every change, then explicitly confirm the selected direction. No content is changed until you apply the final confirmation.', 'wp-selective-sync' ); ?></p>
	<?php if ( ! empty( $notice ) ) : ?>
		<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
	<?php endif; ?>
	<?php if ( ! array_filter( $connections, static function ( $connection ) { return ! empty( $connection['enabled'] ); } ) ) : ?>
		<div class="notice notice-warning"><p><?php esc_html_e( 'Add and test a reciprocal HTTPS connection before starting a sync.', 'wp-selective-sync' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=wpsync-connections' ) ); ?>"><?php esc_html_e( 'Open Connections', 'wp-selective-sync' ); ?></a></p></div>
	<?php endif; ?>

	<div class="wpsync-card">
		<h2><span>1</span><?php esc_html_e( 'Connection', 'wp-selective-sync' ); ?></h2>
		<label for="wpsync-connection" class="screen-reader-text"><?php esc_html_e( 'Remote site', 'wp-selective-sync' ); ?></label>
		<select id="wpsync-connection" class="regular-text">
			<option value=""><?php esc_html_e( 'Select remote site', 'wp-selective-sync' ); ?></option>
			<?php foreach ( $connections as $connection ) : ?>
				<?php if ( ! empty( $connection['enabled'] ) ) : ?>
					<option value="<?php echo esc_attr( $connection['id'] ); ?>"><?php echo esc_html( $connection['name'] . ' — ' . $connection['remote_url'] ); ?></option>
				<?php endif; ?>
			<?php endforeach; ?>
		</select>
	</div>

	<div class="wpsync-card">
		<h2><span>2</span><?php esc_html_e( 'Direction', 'wp-selective-sync' ); ?></h2>
		<label><input type="radio" name="wpsync-direction" value="local_to_remote" checked> <?php esc_html_e( 'Local → Remote', 'wp-selective-sync' ); ?></label>
		<label><input type="radio" name="wpsync-direction" value="remote_to_local"> <?php esc_html_e( 'Remote → Local', 'wp-selective-sync' ); ?></label>
	</div>

	<div class="wpsync-card">
		<h2><span>3</span><?php esc_html_e( 'Content type', 'wp-selective-sync' ); ?></h2>
		<select id="wpsync-post-type" class="regular-text">
			<?php foreach ( $types as $name => $type ) : ?>
				<option value="<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $type->labels->singular_name ); ?></option>
			<?php endforeach; ?>
		</select>
		<button type="button" class="button" id="wpsync-load-items"><?php esc_html_e( 'Load items', 'wp-selective-sync' ); ?></button>
	</div>

	<div class="wpsync-card">
		<h2><span>4</span><?php esc_html_e( 'Items', 'wp-selective-sync' ); ?></h2>
		<div class="wpsync-inline"><label for="wpsync-search"><?php esc_html_e( 'Search', 'wp-selective-sync' ); ?></label><input id="wpsync-search" type="search"><button type="button" class="button" id="wpsync-search-items"><?php esc_html_e( 'Search', 'wp-selective-sync' ); ?></button></div>
		<div id="wpsync-items" class="wpsync-items" aria-live="polite"><p><?php esc_html_e( 'Choose a connection and load content items.', 'wp-selective-sync' ); ?></p></div>
		<p><button type="button" class="button button-primary" id="wpsync-compare" disabled><?php esc_html_e( 'Compare selected items', 'wp-selective-sync' ); ?></button></p>
	</div>

	<div class="wpsync-card" id="wpsync-preview-card" hidden>
		<h2><span>5</span><?php esc_html_e( 'Compare and preview', 'wp-selective-sync' ); ?></h2>
		<div id="wpsync-preview" aria-live="polite"></div>
		<h2><span>6</span><?php esc_html_e( 'Confirmation', 'wp-selective-sync' ); ?></h2>
		<p><label><input type="checkbox" id="wpsync-understand"> <?php esc_html_e( 'I understand that selected content will be modified on the destination site.', 'wp-selective-sync' ); ?></label></p>
		<p><label for="wpsync-confirmation"><?php esc_html_e( 'Type the confirmation sentence exactly:', 'wp-selective-sync' ); ?></label><br><input id="wpsync-confirmation" class="large-text" autocomplete="off" spellcheck="false" data-confirmation="<?php echo esc_attr( WPSS_REST_API::CONFIRMATION ); ?>"></p>
		<p><button type="button" class="button button-primary" id="wpsync-apply" disabled><?php esc_html_e( 'Apply sync', 'wp-selective-sync' ); ?></button></p>
		<div id="wpsync-result" aria-live="polite"></div>
	</div>
</div>
