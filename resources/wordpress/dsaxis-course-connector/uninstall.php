<?php
/**
 * Deleting the plugin: its options (connection, log, state) and transients (nonces, notices)
 * go. Users, enrolments and the _dsaxis_last_login user meta stay.
 *
 * @package DSAxis\Course
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! function_exists( 'dsaxis_course_uninstall_site' ) ) {
	/** One site's options and transients. */
	function dsaxis_course_uninstall_site() {
		global $wpdb;
		foreach ( array( 'dsaxis_course_connect', 'dsaxis_course_state', 'dsaxis_course_log' ) as $option ) {
			delete_option( $option );
		}
		foreach ( array( '_transient_dsaxis_course_', '_transient_timeout_dsaxis_course_' ) as $prefix ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		wp_clear_scheduled_hook( 'dsaxis_course_daily_hello' );
	}
}

if ( is_multisite() && function_exists( 'get_sites' ) ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 10000,
		)
	) as $dsaxis_course_blog ) {
		switch_to_blog( (int) $dsaxis_course_blog );
		dsaxis_course_uninstall_site();
		restore_current_blog();
	}
} else {
	dsaxis_course_uninstall_site();
}
