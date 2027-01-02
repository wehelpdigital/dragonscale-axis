<?php
/**
 * A tiny in-memory WordPress for the DS AXIS plugins' tests (there is no WordPress here):
 * hooks, options, transients, posts with meta and revisions, users with meta and capabilities,
 * WP_Query, the REST request / response classes, register_rest_route, wp_remote_post (faked),
 * $wpdb (no tables), and stubs of LearnDash and WP Fusion.
 *
 * Only what the plugins call is here, and only as far as the tests need it. Values are slashed
 * and unslashed as WordPress does (wp_update_post, wp_insert_post and update_post_meta unslash),
 * so a plugin that forgets wp_slash() loses its backslashes here too.
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

define( 'ABSPATH', rtrim( str_replace( '\\', '/', sys_get_temp_dir() ), '/' ) . '/dsaxis-wp-harness-' . getmypid() . '/' );
if ( ! is_dir( ABSPATH ) ) {
	mkdir( ABSPATH, 0777, true );
}
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );

$GLOBALS['__wp'] = array(
	'options'      => array(),
	'transients'   => array(),
	'posts'        => array(),
	'meta'         => array(),
	'users'        => array(),
	'usermeta'     => array(),
	'filters'      => array(),
	'did'          => array(),
	'routes'       => array(),
	'current_user' => 0,
	'next_id'      => 100,
	'cron'         => array(),
	'http'         => array(),
	'http_handler' => null,
	'flags'        => array(),
	'status'       => null,
	'reset_keys'   => array(),
	'menu'         => array(),
);

/** A PHP warning or notice in a plugin is a failed test. */
$GLOBALS['__php_errors'] = array();
set_error_handler(
	function ( $no, $str, $file, $line ) {
		$GLOBALS['__php_errors'][] = $str . ' in ' . $file . ':' . $line;

		return true;
	}
);

/* ---------- hooks ---------- */

function add_filter( $hook, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['__wp']['filters'][ $hook ][ $prio ][] = array( $cb, $args );

	return true;
}
function add_action( $hook, $cb, $prio = 10, $args = 1 ) {
	return add_filter( $hook, $cb, $prio, $args );
}
function apply_filters( $hook, $value ) {
	$all = func_get_args();
	if ( empty( $GLOBALS['__wp']['filters'][ $hook ] ) ) {
		return $value;
	}
	$byprio = $GLOBALS['__wp']['filters'][ $hook ];
	ksort( $byprio );
	foreach ( $byprio as $list ) {
		foreach ( $list as $item ) {
			$args    = array_slice( $all, 1 );
			$args[0] = $value;
			$value   = call_user_func_array( $item[0], array_slice( $args, 0, max( 1, $item[1] ) ) );
		}
	}

	return $value;
}
function do_action( $hook ) {
	$GLOBALS['__wp']['did'][ $hook ] = ( isset( $GLOBALS['__wp']['did'][ $hook ] ) ? $GLOBALS['__wp']['did'][ $hook ] : 0 ) + 1;
	$all = func_get_args();
	if ( empty( $GLOBALS['__wp']['filters'][ $hook ] ) ) {
		return;
	}
	$byprio = $GLOBALS['__wp']['filters'][ $hook ];
	ksort( $byprio );
	foreach ( $byprio as $list ) {
		foreach ( $list as $item ) {
			call_user_func_array( $item[0], array_slice( array_slice( $all, 1 ), 0, $item[1] ) );
		}
	}
}
function did_action( $hook ) {
	return isset( $GLOBALS['__wp']['did'][ $hook ] ) ? $GLOBALS['__wp']['did'][ $hook ] : 0;
}
function __return_true() {
	return true;
}
function register_deactivation_hook( $file, $cb ) {
	$GLOBALS['__wp']['deactivation'][ $file ] = $cb;
}
function register_rest_route( $namespace, $route, $args ) {
	$GLOBALS['__wp']['routes'][ $namespace ][ $route ][] = $args;

	return true;
}

/* ---------- options, transients, cron ---------- */

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['__wp']['options'] ) ? $GLOBALS['__wp']['options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['__wp']['options'][ $name ] = $value;
	$GLOBALS['__wp']['autoload'][ $name ] = $autoload;

	return true;
}
function add_option( $name, $value = '', $dep = '', $autoload = 'yes' ) {
	if ( ! array_key_exists( $name, $GLOBALS['__wp']['options'] ) ) {
		$GLOBALS['__wp']['options'][ $name ] = $value;
	}

	return true;
}
function delete_option( $name ) {
	unset( $GLOBALS['__wp']['options'][ $name ] );

	return true;
}
function get_site_transient( $name ) {
	return get_option( '_site_transient_' . $name );
}
function set_transient( $name, $value, $ttl = 0 ) {
	$GLOBALS['__wp']['transients'][ $name ] = array( $value, $ttl ? time() + $ttl : 0 );

	return true;
}
function get_transient( $name ) {
	if ( ! isset( $GLOBALS['__wp']['transients'][ $name ] ) ) {
		return false;
	}
	list( $value, $until ) = $GLOBALS['__wp']['transients'][ $name ];
	if ( $until && $until < time() ) {
		unset( $GLOBALS['__wp']['transients'][ $name ] );

		return false;
	}

	return $value;
}
function delete_transient( $name ) {
	unset( $GLOBALS['__wp']['transients'][ $name ] );

	return true;
}
function wp_next_scheduled( $hook ) {
	return isset( $GLOBALS['__wp']['cron'][ $hook ] ) ? $GLOBALS['__wp']['cron'][ $hook ] : false;
}
function wp_schedule_event( $ts, $rec, $hook ) {
	$GLOBALS['__wp']['cron'][ $hook ] = $ts;

	return true;
}
function wp_clear_scheduled_hook( $hook ) {
	unset( $GLOBALS['__wp']['cron'][ $hook ] );

	return 1;
}

/* ---------- text ---------- */

function wp_slash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_slash', $value );
	}

	return is_string( $value ) ? addslashes( $value ) : $value;
}
function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}

	return is_string( $value ) ? stripslashes( $value ) : $value;
}
function esc_html( $t ) {
	return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( $t ) {
	return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' );
}
function esc_html__( $t, $d = '' ) {
	return esc_html( $t );
}
function __( $t, $d = '' ) {
	return $t;
}
function esc_url_raw( $url, $protocols = null ) {
	$url = trim( (string) $url );
	if ( ! preg_match( '#^https?://[^\s<>"]+$#i', $url ) && ! preg_match( '#^/[^\s<>"]*$#', $url ) ) {
		return '';
	}

	return str_replace( ' ', '%20', $url );
}
/** As WordPress's esc_url(): & becomes &#038;, ' becomes &#039;, nothing else is escaped. */
function esc_url( $url ) {
	return str_replace( array( '&', "'" ), array( '&#038;', '&#039;' ), esc_url_raw( $url ) );
}
function sanitize_text_field( $t ) {
	$t = strip_tags( (string) $t );

	return trim( preg_replace( '/[\r\n\t ]+/', ' ', $t ) );
}
function sanitize_textarea_field( $t ) {
	return trim( strip_tags( (string) $t ) );
}
function sanitize_title( $t ) {
	$t = strtolower( strip_tags( (string) $t ) );
	$t = preg_replace( '/[^a-z0-9]+/', '-', $t );

	return trim( $t, '-' );
}
function sanitize_email( $e ) {
	return trim( (string) $e );
}
function is_email( $e ) {
	return false !== filter_var( $e, FILTER_VALIDATE_EMAIL ) ? $e : false;
}
function wp_strip_all_tags( $t ) {
	$t = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $t );

	return trim( strip_tags( $t ) );
}
function strip_shortcodes( $t ) {
	return $t;
}
function wp_json_encode( $data, $options = 0, $depth = 512 ) {
	return json_encode( $data, $options, $depth );
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function untrailingslashit( $s ) {
	return rtrim( $s, '/\\' );
}
function trailingslashit( $s ) {
	return untrailingslashit( $s ) . '/';
}
function wp_generate_password( $len = 12, $special = true, $extra = false ) {
	return substr( bin2hex( random_bytes( $len ) ), 0, $len );
}
function wp_date( $format, $ts = null ) {
	return gmdate( $format, null === $ts ? time() : $ts );
}
function human_time_diff( $from, $to = 0 ) {
	return max( 1, (int) round( abs( ( $to ? $to : time() ) - $from ) / 60 ) ) . ' mins';
}
function current_time( $type, $gmt = 0 ) {
	return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s' ) : time();
}
function get_gmt_from_date( $date ) {
	return $date;
}

/* ---------- the site ---------- */

function get_bloginfo( $what ) {
	return 'version' === $what ? '6.7.1' : ( 'name' === $what ? 'Harness Site' : '' );
}
function home_url( $path = '' ) {
	return 'https://site.test' . ( $path ? '/' . ltrim( $path, '/' ) : '' );
}
function site_url( $path = '' ) {
	return home_url( $path );
}
function network_site_url( $path = '', $scheme = null ) {
	return home_url( $path );
}
function admin_url( $path = '' ) {
	return 'https://site.test/wp-admin/' . ltrim( $path, '/' );
}
function wp_timezone_string() {
	return 'America/New_York';
}
function is_multisite() {
	return false;
}
function is_admin() {
	return ! empty( $GLOBALS['__wp']['flags']['admin'] );
}
function is_404() {
	return ! empty( $GLOBALS['__wp']['flags']['404'] );
}
function is_singular() {
	return ! empty( $GLOBALS['__wp']['flags']['singular'] );
}
function get_queried_object_id() {
	return isset( $GLOBALS['__wp']['flags']['queried'] ) ? $GLOBALS['__wp']['flags']['queried'] : 0;
}
function is_feed() {
	return false;
}
function is_embed() {
	return false;
}
function is_preview() {
	return false;
}
function is_customize_preview() {
	return false;
}
function plugin_basename( $file ) {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}
function status_header( $code ) {
	$GLOBALS['__wp']['status'] = $code;
}
function wp_get_theme() {
	return new class() {
		public function get( $k ) {
			return 'Name' === $k ? 'Harness Theme' : '1.2';
		}
	};
}
function get_plugins() {
	return array(
		'akismet/akismet.php' => array(
			'Name'    => 'Akismet',
			'Version' => '5.0',
		),
		'dsaxis-seo-connector/dsaxis-seo-connector.php' => array(
			'Name'    => 'DS AXIS SEO Connector',
			'Version' => '1.0.0',
		),
	);
}
function is_plugin_active( $file ) {
	return in_array( $file, (array) get_option( 'active_plugins', array() ), true );
}
function get_sitemap_url( $name ) {
	return home_url( '/wp-sitemap.xml' );
}

class HarnessRedirect extends Exception {
	public $location;
	public $status;
	public function __construct( $location, $status ) {
		parent::__construct( 'redirect' );
		$this->location = $location;
		$this->status   = $status;
	}
}
function wp_redirect( $location, $status = 302, $by = 'WordPress' ) {
	throw new HarnessRedirect( $location, $status );
}
function wp_safe_redirect( $location, $status = 302 ) {
	throw new HarnessRedirect( $location, $status );
}
function wp_die( $message = '' ) {
	throw new Exception( 'wp_die: ' . $message );
}
function check_admin_referer( $action ) {
	return 1;
}
function wp_nonce_field( $action ) {
	echo '<input type="hidden" name="_wpnonce" value="nonce-' . esc_attr( $action ) . '" />';
}
function add_options_page( $page_title, $menu_title, $cap, $slug, $cb ) {
	$GLOBALS['__wp']['menu'][ $slug ] = $menu_title;
}

/* ---------- errors, REST ---------- */

class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_message() {
		return $this->message;
	}
	public function get_error_code() {
		return $this->code;
	}
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

class WP_REST_Request {
	private $method;
	private $route;
	private $headers = array();
	private $body    = '';
	private $url     = array();
	public function __construct( $method = '', $route = '' ) {
		$this->method = $method;
		$this->route  = $route;
	}
	public static function canonical( $key ) {
		return str_replace( '-', '_', strtolower( $key ) );
	}
	public function get_route() {
		return $this->route;
	}
	public function get_method() {
		return $this->method;
	}
	public function set_header( $key, $value ) {
		$this->headers[ self::canonical( $key ) ] = array( $value );
	}
	public function get_header( $key ) {
		$key = self::canonical( $key );

		return isset( $this->headers[ $key ] ) ? implode( ',', $this->headers[ $key ] ) : null;
	}
	public function set_body( $body ) {
		$this->body = $body;
	}
	public function get_body() {
		return $this->body;
	}
	public function set_url_params( $params ) {
		$this->url = $params;
	}
	public function get_url_params() {
		return $this->url;
	}
	/** As WordPress: a JSON body's keys come before the URL's. */
	public function get_param( $key ) {
		$json = json_decode( $this->body, true );
		if ( is_array( $json ) && array_key_exists( $key, $json ) ) {
			return $json[ $key ];
		}

		return isset( $this->url[ $key ] ) ? $this->url[ $key ] : null;
	}
}

class WP_REST_Response {
	public $data;
	public $status;
	public $headers = array();
	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function header( $key, $value ) {
		$this->headers[ $key ] = $value;
	}
	public function get_headers() {
		return $this->headers;
	}
	public function get_status() {
		return $this->status;
	}
	public function get_data() {
		return $this->data;
	}
}

/* ---------- posts ---------- */

class WP_Post {
	public $ID;
	public $post_type         = 'post';
	public $post_status       = 'publish';
	public $post_title        = '';
	public $post_content      = '';
	public $post_excerpt      = '';
	public $post_name         = '';
	public $post_author       = 0;
	public $post_parent       = 0;
	public $post_modified     = '';
	public $post_modified_gmt = '';
	public $menu_order        = 0;
}

function harness_add_post( array $fields ) {
	$post = new WP_Post();
	$id   = isset( $fields['ID'] ) ? $fields['ID'] : ++$GLOBALS['__wp']['next_id'];
	foreach ( $fields as $k => $v ) {
		$post->$k = $v;
	}
	$post->ID = $id;
	if ( '' === $post->post_modified_gmt ) {
		$post->post_modified_gmt = gmdate( 'Y-m-d H:i:s', time() - 3600 );
		$post->post_modified     = $post->post_modified_gmt;
	}
	if ( '' === $post->post_name && 'revision' !== $post->post_type ) {
		$post->post_name = sanitize_title( $post->post_title );
	}
	$GLOBALS['__wp']['posts'][ $id ] = $post;

	return $id;
}
function get_post( $id ) {
	if ( is_object( $id ) ) {
		$id = $id->ID;
	}

	return isset( $GLOBALS['__wp']['posts'][ (int) $id ] ) ? clone $GLOBALS['__wp']['posts'][ (int) $id ] : null;
}
function get_post_status( $id ) {
	$p = get_post( $id );

	return $p ? $p->post_status : false;
}
function get_post_field( $field, $id ) {
	$p = get_post( $id );

	return $p ? $p->$field : '';
}
function get_post_types( $args = array(), $output = 'names' ) {
	return array(
		'post'       => 'post',
		'page'       => 'page',
		'attachment' => 'attachment',
	);
}
function get_permalink( $post ) {
	$p = get_post( $post );
	if ( ! $p ) {
		return false;
	}

	return 'publish' === $p->post_status ? home_url( '/' . $p->post_name . '/' ) : home_url( '/?p=' . $p->ID );
}
function url_to_postid( $url ) {
	$path = trim( (string) parse_url( $url, PHP_URL_PATH ), '/' );
	foreach ( $GLOBALS['__wp']['posts'] as $p ) {
		if ( '' !== $path && $p->post_name === $path && 'revision' !== $p->post_type ) {
			return $p->ID;
		}
	}

	return 0;
}
function get_post_meta( $id, $key = '', $single = false ) {
	$all = isset( $GLOBALS['__wp']['meta'][ (int) $id ] ) ? $GLOBALS['__wp']['meta'][ (int) $id ] : array();
	if ( '' === $key ) {
		return $all;
	}
	if ( ! array_key_exists( $key, $all ) ) {
		return $single ? '' : array();
	}

	return $single ? $all[ $key ] : array( $all[ $key ] );
}
function update_post_meta( $id, $key, $value ) {
	$GLOBALS['__wp']['meta'][ (int) $id ][ $key ] = wp_unslash( $value );

	return true;
}
function add_post_meta( $id, $key, $value ) {
	return update_post_meta( $id, $key, $value );
}
function delete_post_meta( $id, $key ) {
	unset( $GLOBALS['__wp']['meta'][ (int) $id ][ $key ] );

	return true;
}
function get_post_thumbnail_id( $post ) {
	$p = get_post( $post );

	return $p ? (int) get_post_meta( $p->ID, '_thumbnail_id', true ) : 0;
}
function wp_get_attachment_url( $id ) {
	return home_url( '/wp-content/uploads/' . $id . '.jpg' );
}
function clean_post_cache( $id ) {
}
function wp_get_post_revisions( $id, $args = array() ) {
	$revs = array();
	foreach ( $GLOBALS['__wp']['posts'] as $p ) {
		if ( 'revision' === $p->post_type && (int) $p->post_parent === (int) $id ) {
			$revs[ $p->ID ] = $p;
		}
	}
	krsort( $revs );
	if ( ! empty( $args['numberposts'] ) ) {
		$revs = array_slice( $revs, 0, $args['numberposts'], true );
	}
	if ( isset( $args['fields'] ) && 'ids' === $args['fields'] ) {
		return array_keys( $revs );
	}

	return $revs;
}
function harness_unique_slug( $slug, $id ) {
	$try = $slug;
	$n   = 2;
	while ( true ) {
		$clash = false;
		foreach ( $GLOBALS['__wp']['posts'] as $p ) {
			if ( $p->ID !== $id && 'revision' !== $p->post_type && $p->post_name === $try ) {
				$clash = true;
			}
		}
		if ( ! $clash ) {
			return $try;
		}
		$try = $slug . '-' . $n++;
	}
}
function wp_update_post( $postarr, $wp_error = false ) {
	$postarr = wp_unslash( $postarr );
	$id      = (int) $postarr['ID'];
	if ( ! isset( $GLOBALS['__wp']['posts'][ $id ] ) ) {
		return $wp_error ? new WP_Error( 'invalid_post', 'Invalid post ID.' ) : 0;
	}
	$post    = $GLOBALS['__wp']['posts'][ $id ];
	$changed = false;
	foreach ( $postarr as $k => $v ) {
		if ( 'ID' === $k ) {
			continue;
		}
		if ( 'post_name' === $k ) {
			$v = harness_unique_slug( sanitize_title( $v ), $id );
		}
		if ( in_array( $k, array( 'post_title', 'post_content', 'post_excerpt' ), true ) && $post->$k !== $v ) {
			$changed = true;
		}
		$post->$k = $v;
	}
	$post->post_modified_gmt = gmdate( 'Y-m-d H:i:s' );
	$post->post_modified     = $post->post_modified_gmt;
	if ( $changed && 'attachment' !== $post->post_type ) {
		harness_add_post(
			array(
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_parent'  => $id,
				'post_title'   => $post->post_title,
				'post_content' => $post->post_content,
				'post_author'  => get_current_user_id(),
			)
		);
	}
	$GLOBALS['__wp']['last_save_user'] = get_current_user_id();

	return $id;
}
function wp_insert_post( $postarr, $wp_error = false ) {
	$postarr = wp_unslash( $postarr );
	$meta    = isset( $postarr['meta_input'] ) ? $postarr['meta_input'] : array();
	unset( $postarr['meta_input'] );
	if ( empty( $postarr['post_name'] ) ) {
		$postarr['post_name'] = sanitize_title( $postarr['post_title'] );
	}
	$postarr['post_name'] = harness_unique_slug( $postarr['post_name'], 0 );
	$id                   = harness_add_post( $postarr );
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, $k, $v );
	}

	return $id;
}
function wp_trash_post( $id ) {
	if ( ! isset( $GLOBALS['__wp']['posts'][ (int) $id ] ) ) {
		return false;
	}
	$GLOBALS['__wp']['posts'][ (int) $id ]->post_status = 'trash';

	return get_post( $id );
}

class WP_Query {
	public $posts         = array();
	public $found_posts   = 0;
	public $max_num_pages = 0;
	public function __construct( $args ) {
		$types    = (array) $args['post_type'];
		$statuses = (array) $args['post_status'];
		$after    = isset( $args['date_query'][0]['after'] ) ? strtotime( $args['date_query'][0]['after'] . ' UTC' ) : null;
		$list     = array();
		foreach ( $GLOBALS['__wp']['posts'] as $p ) {
			if ( in_array( $p->post_type, $types, true ) && in_array( $p->post_status, $statuses, true )
				&& ( null === $after || strtotime( $p->post_modified_gmt . ' UTC' ) > $after ) ) {
				$list[ $p->ID ] = $p;
			}
		}
		ksort( $list );
		$per                 = (int) $args['posts_per_page'];
		$page                = isset( $args['paged'] ) ? max( 1, (int) $args['paged'] ) : 1;
		$this->found_posts   = count( $list );
		$this->max_num_pages = (int) ceil( count( $list ) / $per );
		$slice               = array_slice( array_values( $list ), ( $page - 1 ) * $per, $per );
		$this->posts         = ( isset( $args['fields'] ) && 'ids' === $args['fields'] )
			? array_map(
				function ( $p ) {
					return $p->ID;
				},
				$slice
			)
			: array_map(
				function ( $p ) {
					return clone $p;
				},
				$slice
			);
	}
}

/* ---------- users ---------- */

class WP_User {
	public $ID;
	public $user_login;
	public $user_email;
	public $display_name;
	public $user_registered;
	public $roles = array();
	public $caps  = array();
}
function harness_add_user( array $f ) {
	$u = new WP_User();
	foreach ( $f as $k => $v ) {
		$u->$k = $v;
	}
	$GLOBALS['__wp']['users'][ $u->ID ] = $u;

	return $u;
}
function get_user_by( $field, $value ) {
	foreach ( $GLOBALS['__wp']['users'] as $u ) {
		if ( ( 'email' === $field && strtolower( $u->user_email ) === strtolower( $value ) ) || ( 'id' === $field && $u->ID === (int) $value ) ) {
			return $u;
		}
	}

	return false;
}
function get_userdata( $id ) {
	return get_user_by( 'id', $id );
}
function user_can( $user, $cap ) {
	$u = is_object( $user ) ? $user : get_userdata( $user );

	return $u && in_array( $cap, $u->caps, true );
}
function current_user_can( $cap ) {
	return user_can( get_current_user_id(), $cap );
}
function is_user_logged_in() {
	return get_current_user_id() > 0;
}
function is_super_admin( $id = 0 ) {
	return false;
}
function get_current_user_id() {
	return $GLOBALS['__wp']['current_user'];
}
function wp_set_current_user( $id ) {
	$GLOBALS['__wp']['current_user'] = (int) $id;
	$GLOBALS['__wp']['user_switches'][] = (int) $id;

	return get_userdata( $id );
}
function get_user_meta( $id, $key, $single = false ) {
	$v = isset( $GLOBALS['__wp']['usermeta'][ (int) $id ][ $key ] ) ? $GLOBALS['__wp']['usermeta'][ (int) $id ][ $key ] : '';

	return $single ? $v : array( $v );
}
function update_user_meta( $id, $key, $value ) {
	$GLOBALS['__wp']['usermeta'][ (int) $id ][ $key ] = $value;

	return true;
}
function get_password_reset_key( $user ) {
	$key                                          = 'Key' . substr( md5( $user->user_login . microtime() ), 0, 17 );
	$GLOBALS['__wp']['reset_keys'][ $user->ID ] = $key;

	return $key;
}

/* ---------- HTTP out ---------- */

function wp_remote_post( $url, $args ) {
	$GLOBALS['__wp']['http'][] = array(
		'url'  => $url,
		'args' => $args,
	);
	$handler = $GLOBALS['__wp']['http_handler'];

	return $handler ? $handler( $url, $args ) : new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' );
}
function wp_remote_retrieve_response_code( $res ) {
	return is_array( $res ) ? $res['response']['code'] : '';
}
function wp_remote_retrieve_body( $res ) {
	return is_array( $res ) ? $res['body'] : '';
}
function wp_remote_retrieve_header( $res, $name ) {
	if ( ! is_array( $res ) || empty( $res['headers'] ) ) {
		return '';
	}
	foreach ( $res['headers'] as $k => $v ) {
		if ( strtolower( $k ) === strtolower( $name ) ) {
			return $v;
		}
	}

	return '';
}

/* ---------- $wpdb without tables ---------- */

class Harness_WPDB {
	public $prefix  = 'wp_';
	public $options = 'wp_options';
	public $queries = array();
	public function prepare( $sql ) {
		$args = array_slice( func_get_args(), 1 );
		$sql  = str_replace( array( '%d', '%s' ), array( '%d', "'%s'" ), $sql );

		return vsprintf( $sql, array_map( 'addslashes', $args ) );
	}
	public function esc_like( $t ) {
		return addcslashes( $t, '_%\\' );
	}
	public function get_var( $sql ) {
		$this->queries[] = $sql;

		return null;
	}
	public function get_row( $sql, $out = OBJECT ) {
		$this->queries[] = $sql;

		return null;
	}
	public function get_results( $sql, $out = OBJECT ) {
		$this->queries[] = $sql;

		return array();
	}
	public function query( $sql ) {
		$this->queries[] = $sql;
		if ( preg_match( "/DELETE FROM wp_options WHERE option_name LIKE '(.*)'$/", $sql, $m ) ) {
			$prefix = stripslashes( str_replace( array( '\\_', '%' ), array( '_', '' ), $m[1] ) );
			foreach ( array_keys( $GLOBALS['__wp']['transients'] ) as $name ) {
				if ( 0 === strpos( '_transient_' . $name, $prefix ) ) {
					unset( $GLOBALS['__wp']['transients'][ $name ] );
				}
			}
		}

		return 0;
	}
	public function update( $table, $data, $where ) {
		return 0;
	}
	public function insert( $table, $data ) {
		return 0;
	}
}
$GLOBALS['wpdb'] = new Harness_WPDB();

/* ---------- LearnDash (stubs) ---------- */

define( 'LEARNDASH_VERSION', '4.20.1' );

/** user id => course id => access timestamp. */
$GLOBALS['__ld'] = array(
	'access'   => array(),
	'progress' => array(),
	'complete' => array(),
	'groups'   => array(),
	'steps'    => array(),
	'price'    => array(),
	'calls'    => array(),
);
function sfwd_lms_has_access( $post_id, $user_id = null ) {
	return isset( $GLOBALS['__ld']['access'][ $user_id ][ $post_id ] ) || 'open' === ( isset( $GLOBALS['__ld']['price'][ $post_id ] ) ? $GLOBALS['__ld']['price'][ $post_id ] : '' );
}
function ld_course_access_from( $course_id, $user_id ) {
	return isset( $GLOBALS['__ld']['access'][ $user_id ][ $course_id ] ) ? $GLOBALS['__ld']['access'][ $user_id ][ $course_id ] : false;
}
function ld_update_course_access( $user_id, $course_id, $remove = false ) {
	$GLOBALS['__ld']['calls'][] = array( $user_id, $course_id, $remove );
	if ( $remove ) {
		unset( $GLOBALS['__ld']['access'][ $user_id ][ $course_id ] );
	} else {
		$GLOBALS['__ld']['access'][ $user_id ][ $course_id ] = time();
	}

	return true;
}
function learndash_course_progress( $atts = array() ) {
	$p = isset( $GLOBALS['__ld']['progress'][ $atts['user_id'] ][ $atts['course_id'] ] ) ? $GLOBALS['__ld']['progress'][ $atts['user_id'] ][ $atts['course_id'] ] : 0;
	$t = learndash_get_course_steps_count( $atts['course_id'] );
	if ( empty( $atts['array'] ) ) {
		return 'html';
	}

	return array(
		'percentage' => $t ? (int) floor( 100 * $p / $t ) : 0,
		'completed'  => $p,
		'total'      => $t,
	);
}
function learndash_course_completed( $user_id, $course_id ) {
	return ! empty( $GLOBALS['__ld']['complete'][ $user_id ][ $course_id ] );
}
function learndash_user_get_course_completed_date( $user_id, $course_id ) {
	return ! empty( $GLOBALS['__ld']['complete'][ $user_id ][ $course_id ] ) ? $GLOBALS['__ld']['complete'][ $user_id ][ $course_id ] : 0;
}
function learndash_course_status( $course_id, $user_id = null, $return_slug = false ) {
	if ( learndash_course_completed( $user_id, $course_id ) ) {
		return $return_slug ? 'completed' : 'Completed';
	}
	if ( ! empty( $GLOBALS['__ld']['progress'][ $user_id ][ $course_id ] ) ) {
		return $return_slug ? 'in-progress' : 'In Progress';
	}

	return $return_slug ? 'not-started' : 'Not Started';
}
function learndash_get_course_steps_count( $course_id ) {
	return isset( $GLOBALS['__ld']['steps'][ $course_id ] ) ? $GLOBALS['__ld']['steps'][ $course_id ] : 0;
}
function learndash_get_users_group_ids( $user_id, $bypass = false ) {
	return isset( $GLOBALS['__ld']['groups'][ $user_id ] ) ? $GLOBALS['__ld']['groups'][ $user_id ] : array();
}
function learndash_user_get_enrolled_courses( $user_id, $args = array(), $bypass = false ) {
	return isset( $GLOBALS['__ld']['access'][ $user_id ] ) ? array_keys( $GLOBALS['__ld']['access'][ $user_id ] ) : array();
}
function learndash_get_setting( $post, $setting = null ) {
	$id = is_object( $post ) ? $post->ID : $post;

	return 'course_price_type' === $setting && isset( $GLOBALS['__ld']['price'][ $id ] ) ? $GLOBALS['__ld']['price'][ $id ] : '';
}

/* ---------- WP Fusion (stubs) ---------- */

class Harness_WPF_User {
	public $calls = array();
	public $tags  = array();
	public $ids   = array();
	public $crm   = array();
	public function get_tags( $user_id = false, $force_update = false ) {
		$this->calls[] = array( 'get_tags', $user_id, $force_update );
		if ( $force_update && isset( $this->crm[ $user_id ] ) ) {
			$this->tags[ $user_id ] = $this->crm[ $user_id ];
		}

		return isset( $this->tags[ $user_id ] ) ? $this->tags[ $user_id ] : false;
	}
	public function get_contact_id( $user_id = false, $force_update = false ) {
		return isset( $this->ids[ $user_id ] ) ? $this->ids[ $user_id ] : false;
	}
}
class Harness_WPF_Settings {
	public function get_available_tags_flat( $include_read_only = true, $include_read_only_labels = true ) {
		return array(
			'101' => 'Canine Course',
			'102' => 'Canine Course Enrolled',
		);
	}
}
class Harness_WPF_Access {
	public function get_post_access_meta( $post_id ) {
		$s = get_post_meta( $post_id, 'wpf-settings', true );

		return is_array( $s ) ? $s + array( 'lock_content' => false, 'allow_tags' => array() ) : array( 'lock_content' => false, 'allow_tags' => array() );
	}
}
$GLOBALS['__wpf'] = (object) array(
	'user'     => new Harness_WPF_User(),
	'settings' => new Harness_WPF_Settings(),
	'access'   => new Harness_WPF_Access(),
);
function wp_fusion() {
	return $GLOBALS['__wpf'];
}
function wpf_get_tag_label( $id ) {
	return false;
}
