<?php
/**
 * What makes this plugin the SEO Connector: its names, its role (main), its actions and its hooks.
 * The Course Connector has the same shared classes in the DSAxis\Course namespace.
 *
 * @package DSAxis\Seo
 */

namespace DSAxis\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {

	const VERSION = '1.0.0';

	/** ping's "plugin". */
	const KIND = 'seo';

	/** The connection code's role. */
	const ROLE = 'main';

	/** Options, transients and hooks start with it. */
	const PREFIX = 'dsaxis_seo';

	const NAME  = 'DS AXIS SEO Connector';
	const SHORT = 'DS AXIS SEO';
	const PAGE  = 'dsaxis-seo';

	/** Defined when the other DS AXIS plugin runs here too. */
	const OTHER_CONSTANT = 'DSAXIS_COURSE_VERSION';

	/** @var string */
	private static $file = '';

	public static function boot( $file ) {
		self::$file = (string) $file;
		add_action( 'rest_api_init', array( __NAMESPACE__ . '\\Router', 'register' ) );
		add_filter( 'dsaxis_v1_handlers', array( __NAMESPACE__ . '\\Api', 'add_handler' ) );
		add_action( Connection::cron_hook(), array( __NAMESPACE__ . '\\Connection', 'hello' ) );
		Front::init();
		if ( is_admin() ) {
			Admin::init();
		}
		register_deactivation_hook( self::$file, array( __CLASS__, 'deactivate' ) );
	}

	public static function file() {
		return self::$file;
	}

	/** action => callable( array $body ): array. */
	public static function actions() {
		$a = __NAMESPACE__ . '\\Actions';

		return array(
			'ping'            => array( $a, 'ping' ),
			'content_list'    => array( $a, 'content_list' ),
			'content_get'     => array( $a, 'content_get' ),
			'content_update'  => array( $a, 'content_update' ),
			'media_update'    => array( $a, 'media_update' ),
			'create_post'     => array( $a, 'create_post' ),
			'trash_post'      => array( $a, 'trash_post' ),
			'redirects'       => array( $a, 'redirects' ),
			'redirect_add'    => array( $a, 'redirect_add' ),
			'redirect_remove' => array( $a, 'redirect_remove' ),
			'site_health'     => array( $a, 'site_health' ),
			'settings_set'    => array( $a, 'settings_set' ),
		);
	}

	public static function wrong_role() {
		return 'This code is for the course plugin (DS AXIS Course Connector): paste it on the course site. For this website, use the code of the main website in DS AXIS.';
	}

	public static function intro() {
		return 'Connects this website to DS AXIS (SEO Manager). DS AXIS reads your pages and, only after a person approves each change in DS AXIS, changes SEO titles and descriptions, texts, image alt texts and redirects here. WordPress keeps a revision of every text it changes.';
	}

	public static function where_code() {
		return 'Connection code (in DS AXIS: Veterinary Dentistry > WordPress sites > this website > Connection code):';
	}

	/** The hello's answer: the SEO plugin saves DS AXIS's visitor snippet as settings_set would. */
	public static function on_hello( array $data ) {
		$conn = Connection::get();

		return Snippet::from_hello( $data, $conn ? $conn['axis'] : '' );
	}

	/** Disconnect: DS AXIS's snippet leaves the pages (its redirects stay: they are the site's addresses). */
	public static function on_disconnect() {
		Snippet::clear();
	}

	/** More lines for the settings page's Connection table. */
	public static function status_rows() {
		$names = array(
			'yoast'    => 'Yoast SEO',
			'rankmath' => 'Rank Math',
			'aioseo'   => 'All in One SEO',
			'seopress' => 'SEOPress',
			'none'     => 'none (this plugin prints the SEO title and description DS AXIS sets)',
		);
		$seo   = Env::seo_plugin();

		return array(
			array( 'SEO plugin', $names[ $seo ] ),
			array( 'DS AXIS redirects', (string) Redirects::count() ),
			array( 'Visitor snippet', null !== Snippet::get() ? 'on (not shown to people who can edit posts)' : 'off' ),
		);
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( Connection::cron_hook() );
	}
}
