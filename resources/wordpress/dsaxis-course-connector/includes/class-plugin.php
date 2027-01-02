<?php
/**
 * What makes this plugin the Course Connector: its names, its role (course), its actions and its
 * hooks. The SEO Connector has the same shared classes in the DSAxis\Seo namespace.
 *
 * @package DSAxis\Course
 */

namespace DSAxis\Course;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {

	const VERSION = '1.0.0';

	/** ping's "plugin". */
	const KIND = 'course';

	/** The connection code's role. */
	const ROLE = 'course';

	/** Options, transients and hooks start with it. */
	const PREFIX = 'dsaxis_course';

	const NAME  = 'DS AXIS Course Connector';
	const SHORT = 'DS AXIS Courses';
	const PAGE  = 'dsaxis-course';

	/** Defined when the other DS AXIS plugin runs here too. */
	const OTHER_CONSTANT = 'DSAXIS_SEO_VERSION';

	/** @var string */
	private static $file = '';

	public static function boot( $file ) {
		self::$file = (string) $file;
		add_action( 'rest_api_init', array( __NAMESPACE__ . '\\Router', 'register' ) );
		add_filter( 'dsaxis_v1_handlers', array( __NAMESPACE__ . '\\Api', 'add_handler' ) );
		add_action( Connection::cron_hook(), array( __NAMESPACE__ . '\\Connection', 'hello' ) );
		add_action( 'wp_login', array( __CLASS__, 'login' ), 10, 2 );
		if ( is_admin() ) {
			Admin::init();
		}
		register_deactivation_hook( self::$file, array( __CLASS__, 'deactivate' ) );
	}

	public static function file() {
		return self::$file;
	}

	/** wp_login: keeps the user's last login for user_lookup. */
	public static function login( $login, $user = null ) {
		if ( is_object( $user ) && isset( $user->ID ) && (int) $user->ID > 0 ) {
			update_user_meta( (int) $user->ID, '_dsaxis_last_login', time() );
		}
	}

	/** action => callable( array $body ): array. */
	public static function actions() {
		$a = __NAMESPACE__ . '\\Actions';

		return array(
			'ping'          => array( $a, 'ping' ),
			'user_lookup'   => array( $a, 'user_lookup' ),
			'courses'       => array( $a, 'courses' ),
			'password_link' => array( $a, 'password_link' ),
			'enroll'        => array( $a, 'enroll' ),
			'unenroll'      => array( $a, 'unenroll' ),
			'sync_tags'     => array( $a, 'sync_tags' ),
		);
	}

	public static function wrong_role() {
		return 'This code is for the SEO plugin (DS AXIS SEO Connector): paste it on the main website. For this course site, use the code of the course site in DS AXIS.';
	}

	public static function intro() {
		return 'Connects this course site to DS AXIS (Email support). DS AXIS looks up a customer by email (their courses, progress, groups and Keap tags) and, only after a person approves it in DS AXIS, makes a password link, enrols or unenrols them, or loads their tags from Keap again.';
	}

	public static function where_code() {
		return 'Connection code (in DS AXIS: Veterinary Dentistry > WordPress sites > the course site > Connection code):';
	}

	/** The hello's answer: nothing to keep on the course site. */
	public static function on_hello( array $data ) {
		return '';
	}

	public static function on_disconnect() {
	}

	/** More lines for the settings page's Connection table. */
	public static function status_rows() {
		$bridges = array(
			'wpfusion'  => 'WP Fusion',
			'memberium' => 'Memberium',
			'none'      => 'none found (Keap contact and tags are not shown)',
		);
		$bridge  = Env::keap_bridge();

		return array(
			array( 'LearnDash', defined( 'LEARNDASH_VERSION' ) ? (string) constant( 'LEARNDASH_VERSION' ) : 'not active' ),
			array( 'Keap bridge', $bridges[ $bridge ] ),
		);
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( Connection::cron_hook() );
	}
}
