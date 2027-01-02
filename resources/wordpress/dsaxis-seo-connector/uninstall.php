<?php
/**
 * Deleting the plugin: its options (connection, log, state, snippet, redirects) and transients
 * (nonces, notices) go. Posts, revisions and post meta (_dsaxis_title, _dsaxis_description,
 * _dsaxis_created) stay: they are the site's content.
 *
 * @package DSAxis\Seo
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! function_exists( 'dsaxis_seo_uninstall_site' ) ) {
	/** One site's options and transients. */
	function dsaxis_seo_uninstall_site() {
		global $wpdb;
		foreach ( array( 'dsaxis_seo_connect', 'dsaxis_seo_state', 'dsaxis_seo_log', 'dsaxis_seo_snippet', 'dsaxis_redirects' ) as $option ) {
			delete_option( $option );
		}
		foreach ( array( '_transient_dsaxis_seo_', '_transient_timeout_dsaxis_seo_' ) as $prefix ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		wp_clear_scheduled_hook( 'dsaxis_seo_daily_hello' );
	}
}

if ( is_multisite() && function_exists( 'get_sites' ) ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 10000,
		)
	) as $dsaxis_seo_blog ) {
		switch_to_blog( (int) $dsaxis_seo_blog );
		dsaxis_seo_uninstall_site();
		restore_current_blog();
	}
} else {
	dsaxis_seo_uninstall_site();
}
