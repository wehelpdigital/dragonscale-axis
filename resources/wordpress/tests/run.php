<?php
/**
 * The DS AXIS plugins' checks, on the stub WordPress of bootstrap.php:
 *
 *     php resources/wordpress/tests/run.php
 *
 * Both plugins are loaded together (as on a site that runs both). Calls are signed with DS AXIS's
 * own WpClient::sign() (app/Modules/VetDentistry/Services/WordPress/WpClient.php, loaded as a plain
 * file: no Laravel, no database), and the answers checked with WpClient::replySignature().
 * Exit code 0 when every check passes.
 */

require __DIR__ . '/bootstrap.php';

$root   = dirname( __DIR__ );
$client = dirname( $root, 2 ) . '/app/Modules/VetDentistry/Services/WordPress/WpClient.php';
if ( is_file( $client ) ) {
	require_once $client; // its class only: the Laravel classes it uses are not loaded until called
}
$use_client = class_exists( 'App\\Modules\\VetDentistry\\Services\\WordPress\\WpClient', false );

require $root . '/dsaxis-seo-connector/dsaxis-seo-connector.php';
require $root . '/dsaxis-course-connector/dsaxis-course-connector.php';

/* ---------- a tiny test runner ---------- */

$GLOBALS['__t'] = array(
	'pass' => 0,
	'fail' => array(),
);
function check( $ok, $what, $detail = '' ) {
	if ( $ok ) {
		$GLOBALS['__t']['pass']++;
		echo "  ok   $what\n";
	} else {
		$GLOBALS['__t']['fail'][] = $what;
		echo "  FAIL $what" . ( '' !== $detail ? "\n       " . $detail : '' ) . "\n";
	}
}
function same( $want, $got, $what ) {
	check( $want === $got, $what, 'want ' . var_export( $want, true ) . ', got ' . var_export( $got, true ) );
}
function section( $name ) {
	echo "\n$name\n";
}

/** DS AXIS's signing (WpClient::sign), or the same formula when WpClient is not here. */
function ds_sign( $secret, $site, $action, $body, $time = null, $nonce = null ) {
	if ( $GLOBALS['use_client'] ) {
		return \App\Modules\VetDentistry\Services\WordPress\WpClient::sign( $secret, $site, $action, $body, $time, $nonce );
	}
	$time  = null === $time ? time() : $time;
	$nonce = null === $nonce ? bin2hex( random_bytes( 16 ) ) : $nonce;

	return array(
		'X-DSAXIS-Site'      => $site,
		'X-DSAXIS-Time'      => (string) $time,
		'X-DSAXIS-Nonce'     => $nonce,
		'X-DSAXIS-Signature' => hash_hmac( 'sha256', $time . "\n" . $nonce . "\n" . $action . "\n" . $body, $secret ),
	);
}
function ds_reply_sig( $secret, $nonce, $body ) {
	if ( $GLOBALS['use_client'] ) {
		return \App\Modules\VetDentistry\Services\WordPress\WpClient::replySignature( $secret, $nonce, $body );
	}

	return hash_hmac( 'sha256', $nonce . "\n" . $body, $secret );
}

/** A connection code as DS AXIS makes it (VdWpSite::connectionCode). */
function ds_code( $axis, $site, $secret, $role ) {
	$json = json_encode(
		array(
			'v'      => 1,
			'axis'   => $axis,
			'site'   => $site,
			'secret' => $secret,
			'role'   => $role,
		),
		JSON_UNESCAPED_SLASHES
	);

	return rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' );
}

/**
 * A call as DS AXIS makes it: through the REST route's callback, then rest_pre_serve_request.
 *
 * @param array $o time, nonce, signature, site, secret, raw (the body as sent), headers (to drop: false)
 */
function ds_call( $action, $body, array $o = array() ) {
	$raw     = isset( $o['raw'] ) ? $o['raw'] : json_encode( (object) $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	$site    = isset( $o['site'] ) ? $o['site'] : $GLOBALS['SEO_SITE'];
	$secret  = isset( $o['secret'] ) ? $o['secret'] : $GLOBALS['SEO_SECRET'];
	$headers = ds_sign( $secret, $site, isset( $o['sign_action'] ) ? $o['sign_action'] : $action, $raw, isset( $o['time'] ) ? $o['time'] : null, isset( $o['nonce'] ) ? $o['nonce'] : null );
	if ( isset( $o['signature'] ) ) {
		$headers['X-DSAXIS-Signature'] = $o['signature'];
	}
	$routes = $GLOBALS['__wp']['routes']['dsaxis/v1'];
	$route  = $routes['/(?P<action>[a-z_]+)'][0];
	if ( ! preg_match( '@^/(?P<action>[a-z_]+)$@', '/' . $action, $m ) ) {
		return array( 'status' => 404, 'json' => null, 'body' => '', 'headers' => array(), 'nonce' => $headers['X-DSAXIS-Nonce'] );
	}
	$req = new WP_REST_Request( 'POST', '/dsaxis/v1/' . $action );
	foreach ( $headers as $k => $v ) {
		$req->set_header( $k, $v );
	}
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( $raw );
	$req->set_url_params( array( 'action' => $m['action'] ) );
	$res = call_user_func( $route['callback'], $req );
	ob_start();
	$served = apply_filters( 'rest_pre_serve_request', false, $res, $req, null );
	$out    = ob_get_clean();

	return array(
		'status'  => $res->get_status(),
		'headers' => $res->get_headers(),
		'body'    => $out,
		'json'    => json_decode( $out, true ),
		'nonce'   => $headers['X-DSAXIS-Nonce'],
		'served'  => $served,
		'secret'  => $secret,
	);
}
function signed_ok( array $r ) {
	$sig = isset( $r['headers']['X-DSAXIS-Reply'] ) ? $r['headers']['X-DSAXIS-Reply'] : '';

	return '' !== $sig && hash_equals( ds_reply_sig( $r['secret'], $r['nonce'], $r['body'] ), $sig )
		&& hash_equals( hash_hmac( 'sha256', $r['nonce'] . "\n" . $r['body'], $r['secret'] ), $sig );
}
function err_code( array $r ) {
	return isset( $r['json']['error']['code'] ) ? $r['json']['error']['code'] : null;
}

/* ---------- the site ---------- */

$GLOBALS['SEO_SITE']      = 'ws_' . str_repeat( 'a1', 12 );
$GLOBALS['SEO_SECRET']    = str_repeat( 'S3cr3tM41n', 4 ) . 'abcdefgh'; // 48 letters and digits
$GLOBALS['COURSE_SITE']   = 'ws_' . str_repeat( 'c2', 12 );
$GLOBALS['COURSE_SECRET'] = str_repeat( 'C0ur5eS3cr', 4 ) . 'ijklmnop';
$AXIS                     = 'https://axis.test';

harness_add_user(
	array(
		'ID'              => 1,
		'user_login'      => 'admin',
		'user_email'      => 'admin@site.test',
		'display_name'    => 'Site Admin',
		'user_registered' => '2026-01-01 00:00:00',
		'roles'           => array( 'administrator' ),
		'caps'            => array( 'manage_options', 'edit_posts', 'unfiltered_html' ),
	)
);
harness_add_user(
	array(
		'ID'              => 44,
		'user_login'      => 'ann',
		'user_email'      => 'ann@example.com',
		'display_name'    => 'Ann Lee',
		'user_registered' => '2026-03-04 05:06:07',
		'roles'           => array( 'subscriber' ),
		'caps'            => array( 'read' ),
	)
);
harness_add_user(
	array(
		'ID'              => 45,
		'user_login'      => 'ed',
		'user_email'      => 'ed@example.com',
		'display_name'    => 'Ed Itor',
		'user_registered' => '2026-03-04 05:06:07',
		'roles'           => array( 'editor' ),
		'caps'            => array( 'read', 'edit_posts' ),
	)
);

echo 'DS AXIS plugins, stub WordPress, PHP ' . PHP_VERSION . ( $use_client ? ', signed with DS AXIS\'s WpClient::sign' : ', signed with the contract\'s formula (WpClient.php not found)' ) . "\n";

/* ===================================================================== */
section( 'Both plugins on one site' );
do_action( 'rest_api_init' );
same( 1, count( $GLOBALS['__wp']['routes']['dsaxis/v1']['/(?P<action>[a-z_]+)'] ), 'the route dsaxis/v1/(?P<action>[a-z_]+) is registered once' );
$r0 = $GLOBALS['__wp']['routes']['dsaxis/v1']['/(?P<action>[a-z_]+)'][0];
same( array( 'POST', '__return_true' ), array( $r0['methods'], $r0['permission_callback'] ), 'POST, permission_callback __return_true' );
same( 2, count( apply_filters( 'dsaxis_v1_handlers', array() ) ), 'both plugins add a handler' );
$r = ds_call( 'ping', array() );
same( 401, $r['status'], 'not connected yet: 401' );
same( 'bad_signature', err_code( $r ), 'not connected yet: bad_signature' );

/* ===================================================================== */
section( 'Connection codes' );
$seo_code    = ds_code( $AXIS, $GLOBALS['SEO_SITE'], $GLOBALS['SEO_SECRET'], 'main' );
$course_code = ds_code( $AXIS, $GLOBALS['COURSE_SITE'], $GLOBALS['COURSE_SECRET'], 'course' );
$c           = \DSAxis\Seo\Connection::decode( "  $seo_code\n" );
check( is_array( $c ) && $c['site'] === $GLOBALS['SEO_SITE'] && $c['axis'] === $AXIS && 'main' === $c['role'], 'the SEO plugin reads a main code (whitespace around it ignored)' );
$c = \DSAxis\Seo\Connection::decode( $course_code );
check( is_wp_error( $c ) && 'dsaxis_role' === $c->get_error_code() && false !== strpos( $c->get_error_message(), 'course plugin' ), 'the SEO plugin refuses a course code: "' . ( is_wp_error( $c ) ? $c->get_error_message() : '' ) . '"' );
$c = \DSAxis\Course\Connection::decode( $seo_code );
check( is_wp_error( $c ) && 'dsaxis_role' === $c->get_error_code() && false !== strpos( $c->get_error_message(), 'SEO plugin' ), 'the course plugin refuses a main code: "' . ( is_wp_error( $c ) ? $c->get_error_message() : '' ) . '"' );
check( is_wp_error( \DSAxis\Seo\Connection::decode( 'not-a-code' ) ), 'garbage is refused' );
check( is_wp_error( \DSAxis\Seo\Connection::decode( '' ) ), 'an empty code is refused' );
check( is_wp_error( \DSAxis\Seo\Connection::decode( ds_code( 'javascript:alert(1)', $GLOBALS['SEO_SITE'], $GLOBALS['SEO_SECRET'], 'main' ) ) ), 'a code whose DS AXIS address is not http(s) is refused' );
check( is_wp_error( \DSAxis\Seo\Connection::decode( ds_code( $AXIS, 'ws_short', $GLOBALS['SEO_SECRET'], 'main' ) ) ), 'a code with a bad site key is refused' );
check( is_array( \DSAxis\Seo\Connection::decode( $seo_code . '==' ) ), 'a padded code is read too' );

// Save both, as the settings page does (the SEO one as the admin, id 1).
$GLOBALS['__wp']['http_handler'] = function ( $url, $args ) {
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode(
			array(
				'ok'   => true,
				'data' => array( 'snippet' => '<script defer src="https://axis.test/seo-app/dsbh.js?v=3" data-k="dsbhabc123"></script>' ),
			)
		),
	);
};
\DSAxis\Seo\Connection::save( \DSAxis\Seo\Connection::decode( $seo_code ), 1 );
\DSAxis\Course\Connection::save( \DSAxis\Course\Connection::decode( $course_code ), 1 );
check( false === $GLOBALS['__wp']['autoload']['dsaxis_seo_connect'] && false === $GLOBALS['__wp']['autoload']['dsaxis_course_connect'], 'each plugin keeps its own connection option, autoload off' );
check( isset( $GLOBALS['__wp']['cron']['dsaxis_seo_daily_hello'], $GLOBALS['__wp']['cron']['dsaxis_course_daily_hello'] ), 'the daily hello is scheduled' );

/* ===================================================================== */
section( 'Hello (plugin -> DS AXIS)' );
$GLOBALS['__wp']['http'] = array();
$h                       = \DSAxis\Seo\Connection::hello();
$sent                    = $GLOBALS['__wp']['http'][0];
same( 'https://axis.test/api/vd-wp/v1/hello', $sent['url'], 'posts to {axis}/api/vd-wp/v1/hello' );
$hh = $sent['args']['headers'];
same( $hh['X-DSAXIS-Signature'], ds_sign( $GLOBALS['SEO_SECRET'], $GLOBALS['SEO_SITE'], 'hello', $sent['args']['body'], (int) $hh['X-DSAXIS-Time'], $hh['X-DSAXIS-Nonce'] )['X-DSAXIS-Signature'], 'signed as WpClient::sign(secret, site, "hello", body)' );
same( $GLOBALS['SEO_SITE'], $hh['X-DSAXIS-Site'], 'X-DSAXIS-Site is the site key' );
check( 1 === preg_match( '/^[a-f0-9]{32}$/', $hh['X-DSAXIS-Nonce'] ), 'a 32 hex nonce' );
same( 15, $sent['args']['timeout'], '15 s timeout' );
$hb = json_decode( $sent['args']['body'], true );
check( 'seo' === $hb['plugin'] && '1.0.0' === $hb['version'] && 'none' === $hb['seo_plugin'] && 'wpfusion' === $hb['keap_bridge'] && '4.20.1' === $hb['learndash'], 'the body is ping\'s data' );
check( $h['ok'] && false !== strpos( $h['message'], 'visitor snippet saved' ), 'DS AXIS\'s answer: OK, the snippet saved (' . $h['message'] . ')' );
$snip = \DSAxis\Seo\Snippet::get();
check( $snip && 'https://axis.test/seo-app/dsbh.js?v=3' === $snip['src'] && 'dsbhabc123' === $snip['attrs']['data-k'] && true === $snip['attrs']['defer'], 'the hello\'s snippet is kept parsed' );
$GLOBALS['__wp']['http_handler'] = null;
$h                               = \DSAxis\Course\Connection::hello();
check( ! $h['ok'] && 0 === strpos( $h['message'], 'DS AXIS did not answer: ' ), 'a failed hello is only reported: "' . $h['message'] . '"' );
$st = \DSAxis\Course\Connection::state();
check( isset( $st['last_hello'] ) && false === $st['last_hello']['ok'], 'the failed hello is on the settings page' );
$GLOBALS['__wp']['http_handler'] = function () {
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => '{"ok":true,"data":{"snippet":"<script src=\"https://evil.test/x.js\"></script>"}}',
	);
};
$h = \DSAxis\Seo\Connection::hello();
check( false !== strpos( $h['message'], 'refused' ) && 'https://axis.test/seo-app/dsbh.js?v=3' === \DSAxis\Seo\Snippet::get()['src'], 'a hello snippet from another host is refused, the old one kept' );
$GLOBALS['__wp']['http_handler'] = function ( $url, $args ) {
	$body = '{"ok":true,"data":{"snippet":"<script defer src=\"https://axis.test/seo-app/dsbh.js?v=5\" data-k=\"dsbhsigned\"></script>"}}';

	return array(
		'response' => array( 'code' => 200 ),
		'headers'  => array( 'X-DSAXIS-Reply' => hash_hmac( 'sha256', $args['headers']['X-DSAXIS-Nonce'] . "\n" . $body, $GLOBALS['SEO_SECRET'] ) ),
		'body'     => $body,
	);
};
$h = \DSAxis\Seo\Connection::hello();
check( $h['ok'] && 'dsbhsigned' === \DSAxis\Seo\Snippet::get()['attrs']['data-k'], 'a hello answer DS AXIS signed (X-DSAXIS-Reply) is accepted' );
$GLOBALS['__wp']['http_handler'] = function () {
	return array(
		'response' => array( 'code' => 200 ),
		'headers'  => array( 'X-DSAXIS-Reply' => str_repeat( '0', 64 ) ),
		'body'     => '{"ok":true,"data":{"snippet":null}}',
	);
};
$h = \DSAxis\Seo\Connection::hello();
check( ! $h['ok'] && null !== \DSAxis\Seo\Snippet::get(), 'a hello answer with a wrong X-DSAXIS-Reply is refused (nothing changed)' );
$GLOBALS['__wp']['http_handler'] = null;

/* ===================================================================== */
section( 'Signed calls: accepted' );
$r = ds_call( 'ping', array() );
same( 200, $r['status'], 'ping: 200' );
check( true === $r['served'], 'the body is sent by the plugin itself (rest_pre_serve_request)' );
check( true === $r['json']['ok'] && 'seo' === $r['json']['data']['plugin'], 'ping: ok, plugin seo' );
check( signed_ok( $r ), 'X-DSAXIS-Reply = hash_hmac(sha256, nonce . "\n" . body, secret) = WpClient::replySignature' );
same( 'no-store', $r['headers']['Cache-Control'], 'Cache-Control: no-store' );
$d = $r['json']['data'];
check( '6.7.1' === $d['wp'] && PHP_VERSION === $d['php'] && 'https://site.test' === $d['home'] && true === $d['https'] && false === $d['multisite'] && 1 === preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $d['time'] ), 'ping\'s fields (wp, php, home, https, multisite, time in ISO UTC)' );
$r = ds_call(
	'ping',
	array(),
	array(
		'site'   => $GLOBALS['COURSE_SITE'],
		'secret' => $GLOBALS['COURSE_SECRET'],
	)
);
check( 200 === $r['status'] && 'course' === $r['json']['data']['plugin'] && signed_ok( $r ), 'the course site key reaches the course plugin (same route), signed with its own secret' );
$r = ds_call( 'ping', array( 'action' => 'trash_post' ) );
check( 200 === $r['status'] && 'seo' === $r['json']['data']['plugin'], 'a JSON body\'s "action" does not change the action (URL params only)' );
$r = ds_call( 'ping', array(), array( 'raw' => '' ) );
same( 200, $r['status'], 'an empty body is read as {}' );

/* ===================================================================== */
section( 'Signed calls: refused' );
$r = ds_call( 'ping', array(), array( 'signature' => str_repeat( 'ab', 32 ) ) );
check( 401 === $r['status'] && 'bad_signature' === err_code( $r ) && signed_ok( $r ), 'a wrong signature: 401 bad_signature (signed)' );
$r = ds_call( 'ping', array(), array( 'secret' => str_repeat( 'x', 48 ) ) );
check( 401 === $r['status'] && 'bad_signature' === err_code( $r ), 'signed with another secret: 401 bad_signature' );
$r = ds_call( 'ping', array(), array( 'sign_action' => 'content_list' ) );
check( 401 === $r['status'] && 'bad_signature' === err_code( $r ), 'signed for another action: 401 bad_signature' );
$raw = '{"id":12}';
$hdr = ds_sign( $GLOBALS['SEO_SECRET'], $GLOBALS['SEO_SITE'], 'content_get', $raw );
$r   = ds_call(
	'content_get',
	array(),
	array(
		'raw'       => '{"id":13}',
		'signature' => $hdr['X-DSAXIS-Signature'],
		'time'      => (int) $hdr['X-DSAXIS-Time'],
		'nonce'     => $hdr['X-DSAXIS-Nonce'],
	)
);
check( 401 === $r['status'] && 'bad_signature' === err_code( $r ), 'a changed body: 401 bad_signature' );
$r = ds_call( 'ping', array(), array( 'time' => time() - 301 ) );
check( 401 === $r['status'] && 'clock' === err_code( $r ) && signed_ok( $r ) && false !== strpos( $r['json']['error']['message'], 'clock says' ), 'a call 301 s old: 401 clock (signed)' );
$r = ds_call( 'ping', array(), array( 'time' => time() + 400 ) );
check( 401 === $r['status'] && 'clock' === err_code( $r ), 'a call 400 s ahead: 401 clock' );
$r = ds_call( 'ping', array(), array( 'time' => time() - 290 ) );
same( 200, $r['status'], 'a call 290 s old: accepted' );
$nonce = bin2hex( random_bytes( 16 ) );
$r1    = ds_call( 'ping', array(), array( 'nonce' => $nonce ) );
$r2    = ds_call( 'ping', array(), array( 'nonce' => $nonce ) );
check( 200 === $r1['status'] && 401 === $r2['status'] && 'replay' === err_code( $r2 ) && signed_ok( $r2 ), 'the same nonce again: 401 replay (signed)' );
$t = $GLOBALS['__wp']['transients'][ 'dsaxis_seo_n_' . $nonce ];
check( $t[1] >= time() + 590 && $t[1] <= time() + 600, 'the nonce is remembered 10 minutes (transient)' );
$r = ds_call( 'ping', array(), array( 'site' => 'ws_' . str_repeat( 'z9', 12 ) ) );
check( 401 === $r['status'] && 'bad_signature' === err_code( $r ) && ! isset( $r['headers']['X-DSAXIS-Reply'] ), 'an unknown site key: 401 bad_signature, unsigned (no secret to sign with)' );
$r = ds_call( 'ping', array(), array( 'nonce' => 'short' ) );
check( 401 === $r['status'] && 'bad_signature' === err_code( $r ), 'a malformed nonce: 401 bad_signature' );
$r = ds_call( 'no_such_thing', array() );
check( 404 === $r['status'] && 'unknown_action' === err_code( $r ) && signed_ok( $r ), 'an unknown action: 404 unknown_action (signed)' );
$r = ds_call( 'user_lookup', array( 'email' => 'ann@example.com' ) );
check( 404 === $r['status'] && 'unknown_action' === err_code( $r ), 'a course action with the SEO site key: 404 unknown_action' );
$r = ds_call( 'content_get', array(), array( 'raw' => 'not json' ) );
check( 400 === $r['status'] && 'bad_request' === err_code( $r ) && signed_ok( $r ), 'a body that is not a JSON object: 400 bad_request' );
$r = ds_call( 'content_get', array(), array( 'raw' => '[1,2]' ) );
same( 400, $r['status'], 'a JSON list body: 400 bad_request' );
$st = \DSAxis\Seo\Connection::state();
check( isset( $st['last_call']['action'], $st['last_refused']['code'] ), 'the last call and the last refused call are kept for the settings page' );

/* ===================================================================== */
section( 'SEO: content' );
$GLOBALS['__wp']['current_user'] = 0;
$page = harness_add_post(
	array(
		'ID'           => 12,
		'post_type'    => 'page',
		'post_title'   => 'About',
		'post_name'    => 'about',
		'post_content' => '<!-- wp:paragraph --><p>We clean dog teeth. C:\\path stays.</p><!-- /wp:paragraph --><img src="/a.jpg" class="wp-image-77" alt="A dog"><img src="/b.jpg">',
		'post_author'  => 1,
	)
);
harness_add_post(
	array(
		'ID'         => 77,
		'post_type'  => 'attachment',
		'post_title' => 'dog',
		'post_status' => 'inherit',
	)
);
update_post_meta( 77, '_wp_attachment_image_alt', 'Old alt' );
harness_add_post(
	array(
		'ID'          => 13,
		'post_type'   => 'post',
		'post_title'  => 'Draft post',
		'post_status' => 'draft',
	)
);
$r = ds_call( 'content_list', array( 'types' => array( 'page', 'post' ), 'status' => array( 'publish' ), 'page' => 1, 'per_page' => 100, 'modified_after' => null ) );
check( 200 === $r['status'] && 1 === $r['json']['data']['total'] && 1 === $r['json']['data']['pages'], 'content_list: total and pages' );
$it = $r['json']['data']['items'][0];
check( 12 === $it['id'] && 'page' === $it['type'] && 'https://site.test/about/' === $it['url'] && 2 === $it['images'] && 1 === $it['images_without_alt'] && null === $it['seo_title'] && false === $it['noindex'] && $it['words'] >= 5, 'content_list: an item\'s fields (url, images, images_without_alt, seo_title null, words)' );
$r = ds_call( 'content_list', array( 'types' => array( 'product' ) ) );
same( 400, $r['status'], 'content_list: an unknown post type is refused' );
$r = ds_call( 'content_list', array( 'status' => array( 'trash' ) ) );
same( 400, $r['status'], 'content_list: a status outside the list is refused' );
$r = ds_call( 'content_list', array( 'modified_after' => gmdate( 'Y-m-d\TH:i:s\Z', time() ) ) );
same( 0, $r['json']['data']['total'], 'content_list: modified_after' );
$r = ds_call( 'content_get', array( 'id' => 12 ) );
$g = $r['json']['data'];
check( 200 === $r['status'] && 'about' === $g['slug'] && false !== strpos( $g['content'], 'C:\\path' ) && 'Site Admin' === $g['author'] && 77 === $g['images'][0]['id'] && 'A dog' === $g['images'][0]['alt'] && 'Old alt' === $g['images'][0]['library_alt'] && null === $g['images'][1]['alt'] && null === $g['featured_image'], 'content_get by id: slug, raw content, author, images' );
$r = ds_call( 'content_get', array( 'url' => 'https://site.test/about/' ) );
same( 12, $r['json']['data']['id'], 'content_get by url' );
$r = ds_call( 'content_get', array( 'id' => 999 ) );
check( 404 === $r['status'] && 'not_found' === err_code( $r ), 'content_get: 404 not_found' );
$r = ds_call( 'content_get', array( 'id' => -3 ) );
same( 400, $r['status'], 'content_get: a negative id is bad_request' );

$before_mod = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( get_post( 12 )->post_modified_gmt . ' UTC' ) );
$r          = ds_call(
	'content_update',
	array(
		'id'              => 12,
		'changes'         => array(
			'title'     => 'About us',
			'seo_title' => 'About our clinic',
		),
		'expect_modified' => $before_mod,
		'note'            => 'SEO batch 4: title',
	)
);
$u = $r['json']['data'];
check( 200 === $r['status'] && signed_ok( $r ), 'content_update: 200, signed' );
same( array( 'title' => 'About', 'seo_title' => null ), $u['before'], 'content_update: before has only the changed fields' );
same( array( 'title' => 'About us', 'seo_title' => 'About our clinic' ), $u['after'], 'content_update: after as saved' );
check( is_int( $u['revision_id'] ) && $u['revision_id'] > 0, 'content_update: the revision WordPress kept' );
same( 'About our clinic', get_post_meta( 12, '_dsaxis_title', true ), 'no SEO plugin: the SEO title is the plugin\'s own _dsaxis_title' );
same( 1, $GLOBALS['__wp']['last_save_user'], 'saved as the admin who pasted the code' );
same( 0, get_current_user_id(), 'the current user is put back after the save' );
$r = ds_call(
	'content_update',
	array(
		'id'              => 12,
		'changes'         => array( 'title' => 'Stale' ),
		'expect_modified' => $before_mod,
	)
);
check( 409 === $r['status'] && 'conflict' === err_code( $r ) && 'About us' === get_post( 12 )->post_title, 'content_update: expect_modified older than the post: 409 conflict, nothing saved' );
$r = ds_call(
	'content_update',
	array(
		'id'              => 12,
		'changes'         => array( 'content' => '<p>Back\\slash "quotes" kept</p>' ),
		'expect_modified' => $u['modified'],
	)
);
same( '<p>Back\\slash "quotes" kept</p>', get_post( 12 )->post_content, 'content_update: expect_modified equal: saved, backslashes kept (wp_slash)' );
$r = ds_call( 'content_update', array( 'id' => 12, 'changes' => array( 'post_author' => 5 ) ) );
check( 400 === $r['status'] && 'bad_request' === err_code( $r ), 'content_update: a field outside the contract is refused' );
$r = ds_call( 'content_update', array( 'id' => 12, 'changes' => array() ) );
same( 400, $r['status'], 'content_update: no changes is refused' );
$r = ds_call( 'content_update', array( 'id' => 12, 'changes' => array( 'slug' => 'about-clinic' ) ) );
$red = \DSAxis\Seo\Redirects::find( '/about/' );
check( 200 === $r['status'] && 'about-clinic' === get_post( 12 )->post_name && $red && '/about-clinic/' === $red['to'] && 301 === $red['code'], 'content_update: a slug change adds a 301 from the old address' );
update_post_meta( 12, '_edit_lock', time() . ':45' );
$r = ds_call( 'content_update', array( 'id' => 12, 'changes' => array( 'title' => 'While editing' ) ) );
check( 409 === $r['status'] && false !== strpos( $r['json']['error']['message'], 'Ed Itor' ), 'content_update: someone has the post open in WordPress: 409 conflict' );
delete_post_meta( 12, '_edit_lock' );

$r = ds_call( 'media_update', array( 'id' => 77, 'alt' => 'A dog at the dentist', 'title' => 'Dog' ) );
check( 200 === $r['status'] && array( 'alt' => 'Old alt', 'title' => 'dog' ) === $r['json']['data']['before'] && array( 'alt' => 'A dog at the dentist', 'title' => 'Dog' ) === $r['json']['data']['after'], 'media_update: before / after' );
$r = ds_call( 'media_update', array( 'id' => 12, 'alt' => 'x' ) );
same( 404, $r['status'], 'media_update: a page is not an image' );

$r   = ds_call( 'create_post', array( 'type' => 'post', 'title' => 'Dog teeth', 'content' => '<p>New</p>', 'status' => 'draft', 'slug' => 'about-clinic', 'seo_description' => 'All about dog teeth' ) );
$new = $r['json']['data']['id'];
check( 200 === $r['status'] && 'draft' === $r['json']['data']['status'] && get_post_meta( $new, '_dsaxis_created', true ), 'create_post: a draft, marked _dsaxis_created' );
same( 'about-clinic-2', get_post( $new )->post_name, 'create_post: a slug in use gets -2 (nothing overwritten)' );
same( 'All about dog teeth', get_post_meta( $new, '_dsaxis_description', true ), 'create_post: its SEO description' );
$r = ds_call( 'trash_post', array( 'id' => 12 ) );
check( 403 === $r['status'] && 'not_allowed' === err_code( $r ) && 'publish' === get_post_status( 12 ), 'trash_post: a post DS AXIS did not make: 403 not_allowed' );
$r = ds_call( 'trash_post', array( 'id' => $new ) );
check( 200 === $r['status'] && 'trash' === $r['json']['data']['status'] && 'trash' === get_post_status( $new ), 'trash_post: its own post goes to the trash' );

/* ===================================================================== */
section( 'SEO: redirects, site health, snippet' );
$r = ds_call( 'redirect_add', array( 'from' => '/old-page/', 'to' => '/new-page/', 'code' => 301 ) );
$rid = isset( $r['json']['data']['id'] ) ? $r['json']['data']['id'] : '';
check( 200 === $r['status'] && 1 === preg_match( '/^r\d+$/', $rid ), 'redirect_add: an id (' . $rid . ')' );
$r = ds_call( 'redirect_add', array( 'from' => '/old-page', 'to' => '/other/', 'code' => 301 ) );
same( 409, $r['status'], 'redirect_add: the same address again (slash ignored): 409 conflict' );
$r = ds_call( 'redirect_add', array( 'from' => 'https://other.test/x/', 'to' => '/y/', 'code' => 301 ) );
same( 400, $r['status'], 'redirect_add: a from on another host is refused' );
$r = ds_call( 'redirect_add', array( 'from' => '/loop/', 'to' => 'https://site.test/loop', 'code' => 301 ) );
same( 400, $r['status'], 'redirect_add: a redirect to itself is refused' );
$r = ds_call( 'redirect_add', array( 'from' => '/x/', 'to' => 'javascript:alert(1)', 'code' => 301 ) );
same( 400, $r['status'], 'redirect_add: a javascript: target is refused' );
$r = ds_call( 'redirect_add', array( 'from' => '/x/', 'to' => '/y/', 'code' => 307 ) );
same( 400, $r['status'], 'redirect_add: code 307 is refused' );
$r = ds_call( 'redirects', array() );
check( 200 === $r['status'] && 2 === count( $r['json']['data']['items'] ) && 1 === preg_match( '/Z$/', $r['json']['data']['items'][0]['created'] ), 'redirects: the list (the slug one and the added one)' );
$GLOBALS['__wp']['flags']['404'] = true;
$_SERVER['REQUEST_URI']          = '/old-page/?utm=x';
$to                              = null;
try {
	\DSAxis\Seo\Redirects::apply();
} catch ( HarnessRedirect $e ) {
	$to = array( $e->location, $e->status );
}
same( array( 'https://site.test/new-page/', 301 ), $to, 'a 404 on /old-page/ is redirected' );
$GLOBALS['__wp']['flags']['404'] = false;
$to                              = null;
try {
	\DSAxis\Seo\Redirects::apply();
} catch ( HarnessRedirect $e ) {
	$to = $e->location;
}
same( null, $to, 'an address that is not a 404 is never redirected' );
$r = ds_call( 'redirect_remove', array( 'id' => $rid ) );
check( 200 === $r['status'] && true === $r['json']['data']['removed'] && null === \DSAxis\Seo\Redirects::find( '/old-page/' ), 'redirect_remove' );
$r = ds_call( 'redirect_remove', array( 'id' => $rid ) );
same( 404, $r['status'], 'redirect_remove: again: 404' );

$r = ds_call( 'site_health', array() );
$s = $r['json']['data'];
check( 200 === $r['status'] && false === $s['blog_public'] && true === $s['search_engines_discouraged'] && 'Harness Theme' === $s['theme']['name'] && 2 === count( $s['plugins'] ) && false !== strpos( $s['robots_txt'], 'User-agent: *' ) && 'https://site.test/wp-sitemap.xml' === $s['sitemap'] && true === $s['snippet'], 'site_health: its fields' );

$r = ds_call( 'settings_set', array( 'snippet' => '<script src="https://evil.test/x.js"></script>' ) );
same( 400, $r['status'], 'settings_set: a script from another host is refused' );
$r = ds_call( 'settings_set', array( 'snippet' => '<script src="https://axis.test/a.js">alert(1)</script>' ) );
same( 400, $r['status'], 'settings_set: a script with code inside is refused' );
$r = ds_call( 'settings_set', array( 'snippet' => '<script src="https://axis.test/a.js" onload="alert(1)"></script>' ) );
same( 400, $r['status'], 'settings_set: an onload attribute is refused' );
$r = ds_call( 'settings_set', array( 'snippet' => '<img src=x onerror=alert(1)>' ) );
same( 400, $r['status'], 'settings_set: not a script tag is refused' );
$r = ds_call( 'settings_set', array( 'snippet' => '<script src="http://axis.test/a.js"></script>' ) );
same( 400, $r['status'], 'settings_set: http when DS AXIS is https is refused' );
$r = ds_call( 'settings_set', array( 'snippet' => '<script async src="https://axis.test/seo-app/dsbh.js?v=4&amp;x=1" data-k="dsbhNEW"></script>', 'note' => 'behaviour' ) );
check( 200 === $r['status'] && true === $r['json']['data']['saved'], 'settings_set: DS AXIS\'s script is saved' );
ob_start();
\DSAxis\Seo\Front::snippet();
$foot = ob_get_clean();
same( "<script src=\"https://axis.test/seo-app/dsbh.js?v=4&#038;x=1\" async data-k=\"dsbhNEW\"></script>\n", $foot, 'wp_footer: the tag written again, escaped' );
$GLOBALS['__wp']['current_user'] = 45;
ob_start();
\DSAxis\Seo\Front::snippet();
$foot = ob_get_clean();
same( '', $foot, 'wp_footer: nothing for someone who can edit posts' );
$GLOBALS['__wp']['current_user'] = 0;
$GLOBALS['__wp']['flags']['singular'] = true;
$GLOBALS['__wp']['flags']['queried']  = 12;
same( 'About our clinic', \DSAxis\Seo\Front::title( 'About us' ), 'no SEO plugin: <title> is the plugin\'s SEO title' );
update_post_meta( 12, '_dsaxis_description', 'Teeth & <gums>' );
ob_start();
\DSAxis\Seo\Front::description();
same( "<meta name=\"description\" content=\"Teeth &amp; &lt;gums&gt;\" />\n", ob_get_clean(), 'no SEO plugin: the meta description, escaped' );
$r = ds_call( 'settings_set', array( 'snippet' => null ) );
check( 200 === $r['status'] && null === \DSAxis\Seo\Snippet::get(), 'settings_set: null takes the snippet away' );

$log = \DSAxis\Seo\Log::all();
$acts = array_map(
	function ( $i ) {
		return $i['action'];
	},
	$log
);
check( in_array( 'content_update', $acts, true ) && in_array( 'create_post', $acts, true ) && in_array( 'trash_post', $acts, true ) && in_array( 'redirect_add', $acts, true ) && in_array( 'redirect_remove', $acts, true ) && in_array( 'media_update', $acts, true ) && in_array( 'settings_set', $acts, true ), 'the log has every change' );
check( 'settings_set' === $log[0]['action'], 'the log is newest first' );
$found_note = false;
foreach ( $log as $i ) {
	$found_note = $found_note || 'SEO batch 4: title' === $i['note'];
}
check( $found_note, 'the log keeps DS AXIS\'s note' );
for ( $i = 0; $i < 210; $i++ ) {
	\DSAxis\Seo\Log::add( 'redirect_add', 'x' . $i, '' );
}
same( 200, count( \DSAxis\Seo\Log::all() ), 'the log keeps the last 200' );

/* ===================================================================== */
section( 'SEO: with All in One SEO active' );
require __DIR__ . '/stubs-aioseo.php';
same( 'aioseo', \DSAxis\Seo\Env::seo_plugin(), 'All in One SEO is seen (aioseo())' );
$GLOBALS['__aioseo'][12] = array(
	'post_id'        => 12,
	'title'          => 'Old AIOSEO title',
	'description'    => null,
	'keyphrases'     => '{"focus":{"keyphrase":"dog dentist","score":70},"additional":[]}',
	'robots_default' => false,
	'robots_noindex' => true,
	'canonical_url'  => 'https://site.test/about-clinic/',
	'og_title'       => 'Keep me',
);
$r = ds_call( 'content_get', array( 'id' => 12 ) );
$g = $r['json']['data'];
check( 'Old AIOSEO title' === $g['seo_title'] && 'dog dentist' === $g['focus_keyword'] && true === $g['noindex'] && 'https://site.test/about-clinic/' === $g['canonical'], 'All in One SEO: title, focus keyphrase (keyphrases JSON), noindex, canonical read through its model' );
$r = ds_call( 'content_update', array( 'id' => 12, 'changes' => array( 'seo_title' => 'New AIOSEO title', 'seo_description' => 'AIOSEO desc' ) ) );
check( 200 === $r['status'] && array( 'seo_title' => 'Old AIOSEO title', 'seo_description' => null ) === $r['json']['data']['before'] && array( 'seo_title' => 'New AIOSEO title', 'seo_description' => 'AIOSEO desc' ) === $r['json']['data']['after'], 'All in One SEO: before / after' );
$row = $GLOBALS['__aioseo'][12];
check( 'New AIOSEO title' === $row['title'] && 'Keep me' === $row['og_title'] && false !== strpos( (string) $row['keyphrases'], 'dog dentist' ) && true === $row['robots_noindex'], 'All in One SEO: saved through its model, the other columns kept' );
check( 'New AIOSEO title' === get_post_meta( 12, '_aioseo_title', true ) && 'AIOSEO desc' === get_post_meta( 12, '_aioseo_description', true ), 'All in One SEO: its _aioseo_title / _aioseo_description copies kept the same' );

/* ===================================================================== */
section( 'SEO: with Yoast SEO active' );
define( 'WPSEO_VERSION', '24.0' );
$r = ds_call( 'content_update', array( 'id' => 12, 'changes' => array( 'seo_title' => 'Yoast title', 'seo_description' => 'Yoast desc' ) ) );
check( 200 === $r['status'] && 'Yoast title' === get_post_meta( 12, '_yoast_wpseo_title', true ) && 'Yoast desc' === get_post_meta( 12, '_yoast_wpseo_metadesc', true ), 'Yoast: _yoast_wpseo_title / _yoast_wpseo_metadesc written' );
same( array( 'seo_title' => null, 'seo_description' => null ), $r['json']['data']['before'], 'Yoast: before read from Yoast\'s fields (empty)' );
update_post_meta( 12, '_yoast_wpseo_meta-robots-noindex', '1' );
update_post_meta( 12, '_yoast_wpseo_focuskw', 'dog teeth' );
$r = ds_call( 'content_get', array( 'id' => 12 ) );
check( true === $r['json']['data']['noindex'] && 'dog teeth' === $r['json']['data']['focus_keyword'], 'Yoast: noindex and focus keyword read' );
same( 'About us', \DSAxis\Seo\Front::title( 'About us' ), 'Yoast active: the plugin prints no title of its own' );

/* ===================================================================== */
section( 'Course: user_lookup, courses' );
$co = array(
	'site'   => $GLOBALS['COURSE_SITE'],
	'secret' => $GLOBALS['COURSE_SECRET'],
);
harness_add_post( array( 'ID' => 501, 'post_type' => 'sfwd-courses', 'post_title' => 'Canine Dentistry Online Course', 'post_name' => 'canine' ) );
harness_add_post( array( 'ID' => 502, 'post_type' => 'sfwd-courses', 'post_title' => 'Feline Dentistry', 'post_name' => 'feline' ) );
harness_add_post( array( 'ID' => 900, 'post_type' => 'groups', 'post_title' => 'Clinic team' ) );
update_post_meta( 501, 'wpf-settings', array( 'lock_content' => true, 'allow_tags' => array( '101' ) ) );
update_post_meta( 501, 'wpf-settings-learndash', array( 'apply_tags_enrolled' => array( '102' ) ) );
$GLOBALS['__ld']['steps'][501]        = 40;
$GLOBALS['__ld']['steps'][502]        = 10;
$GLOBALS['__ld']['price'][501]        = 'closed';
$GLOBALS['__ld']['price'][502]        = 'paynow';
$GLOBALS['__ld']['access'][44][501]   = 1767585600;
$GLOBALS['__ld']['progress'][44][501] = 12;
$GLOBALS['__ld']['groups'][44]        = array( 900 );
$GLOBALS['__wpf']->user->tags[44]     = array( '101', 555 );
$GLOBALS['__wpf']->user->ids[44]      = 12345;
\DSAxis\Course\Plugin::login( 'ann', get_user_by( 'email', 'ann@example.com' ) );

$r = ds_call( 'user_lookup', array( 'email' => 'nobody@example.com' ), $co );
check( 200 === $r['status'] && array( 'found' => false ) === $r['json']['data'] && signed_ok( $r ), 'user_lookup: an unknown email: {"found":false}' );
$r = ds_call( 'user_lookup', array( 'email' => 'not an email' ), $co );
same( 400, $r['status'], 'user_lookup: not an email: 400' );
$r = ds_call( 'user_lookup', array( 'email' => 'ANN@example.com' ), $co );
$L = $r['json']['data'];
check( 200 === $r['status'] && true === $L['found'], 'user_lookup: found' );
same( array( 'id', 'login', 'email', 'name', 'registered', 'last_login', 'roles' ), array_keys( $L['user'] ), 'user_lookup: user has the contract\'s keys' );
check( 44 === $L['user']['id'] && 'ann' === $L['user']['login'] && 'Ann Lee' === $L['user']['name'] && '2026-03-04T05:06:07Z' === $L['user']['registered'] && 1 === preg_match( '/Z$/', (string) $L['user']['last_login'] ) && array( 'subscriber' ) === $L['user']['roles'], 'user_lookup: user values (registered in UTC, last_login from wp_login)' );
same(
	array(
		'bridge'     => 'wpfusion',
		'contact_id' => '12345',
		'tags'       => array(
			array( 'id' => '101', 'name' => 'Canine Course' ),
			array( 'id' => '555', 'name' => null ),
		),
	),
	$L['keap'],
	'user_lookup: keap (WP Fusion contact id as a string, tags with names)'
);
$c1 = $L['courses'][0];
same( array( 'id', 'title', 'url', 'access', 'access_from', 'status', 'steps_done', 'steps_total', 'percent', 'completed_at', 'last_activity', 'tags_needed' ), array_keys( $c1 ), 'user_lookup: a course has the contract\'s keys' );
check( 501 === $c1['id'] && true === $c1['access'] && '2026-01-05T04:00:00Z' === $c1['access_from'] && 'in_progress' === $c1['status'] && 12 === $c1['steps_done'] && 40 === $c1['steps_total'] && 30 === $c1['percent'] && null === $c1['completed_at'] && array( '101' ) === $c1['tags_needed'], 'user_lookup: the course\'s values (access, progress 12/40 = 30%, tags_needed from wpf-settings)' );
$c2 = $L['courses'][1];
check( 502 === $c2['id'] && false === $c2['access'] && 'not_started' === $c2['status'] && array() === $c2['tags_needed'], 'user_lookup: a course they cannot open is listed with access false' );
same( array( array( 'id' => 900, 'title' => 'Clinic team' ) ), $L['groups'], 'user_lookup: groups' );
$r = ds_call( 'courses', array(), $co );
$C = $r['json']['data']['items'];
check( 200 === $r['status'] && 2 === count( $C ) && 'closed' === $C[0]['price_type'] && 40 === $C[0]['steps_total'] && array( '101' ) === $C[0]['tags_needed'] && array( '102' ) === $C[0]['tags_applied_on_enrol'] && 'paynow' === $C[1]['price_type'], 'courses: price_type, steps_total, tags_needed, tags_applied_on_enrol' );

/* ===================================================================== */
section( 'Course: password_link, enroll, unenroll, sync_tags' );
$r = ds_call( 'password_link', array( 'email' => 'ann@example.com', 'note' => 'Ticket VD-000123' ), $co );
$key = isset( $GLOBALS['__wp']['reset_keys'][44] ) ? $GLOBALS['__wp']['reset_keys'][44] : '?';
check( 200 === $r['status'] && 'https://site.test/wp-login.php?action=rp&key=' . $key . '&login=ann' === $r['json']['data']['url'] && 24 === $r['json']['data']['expires_hours'] && signed_ok( $r ), 'password_link: wp-login.php?action=rp&key=…&login=ann, 24 hours' );
$r = ds_call( 'password_link', array( 'email' => 'nobody@example.com' ), $co );
check( 404 === $r['status'] && 'not_found' === err_code( $r ), 'password_link: no such user: 404 not_found' );
$r = ds_call( 'password_link', array( 'email' => 'admin@site.test' ), $co );
check( 403 === $r['status'] && 'not_allowed' === err_code( $r ) && ! isset( $GLOBALS['__wp']['reset_keys'][1] ), 'password_link: never for an account that can edit the site (403 not_allowed, no key made)' );
$r = ds_call( 'enroll', array( 'email' => 'ann@example.com', 'course_id' => 502, 'note' => 'Bought feline' ), $co );
check( 200 === $r['status'] && array( 'enrolled' => true, 'already' => false ) === $r['json']['data'] && isset( $GLOBALS['__ld']['access'][44][502] ) && array( 44, 502, false ) === end( $GLOBALS['__ld']['calls'] ), 'enroll: ld_update_course_access(uid, course, false)' );
$r = ds_call( 'enroll', array( 'email' => 'ann@example.com', 'course_id' => 502 ), $co );
same( array( 'enrolled' => true, 'already' => true ), $r['json']['data'], 'enroll: again: already' );
$r = ds_call( 'enroll', array( 'email' => 'ann@example.com', 'course_id' => 12 ), $co );
same( 404, $r['status'], 'enroll: a page is not a course: 404' );
$r = ds_call( 'enroll', array( 'email' => 'ann@example.com', 'course_id' => '502x' ), $co );
same( 400, $r['status'], 'enroll: a course_id that is not a number: 400' );
$r = ds_call( 'unenroll', array( 'email' => 'ann@example.com', 'course_id' => 502, 'note' => 'Refund' ), $co );
check( 200 === $r['status'] && true === $r['json']['data']['removed'] && ! isset( $GLOBALS['__ld']['access'][44][502] ) && array( 44, 502, true ) === end( $GLOBALS['__ld']['calls'] ), 'unenroll: ld_update_course_access(uid, course, true)' );
$GLOBALS['__wpf']->user->crm[44] = array( '101', '102' );
$GLOBALS['__wpf']->user->calls   = array();
$r                               = ds_call( 'sync_tags', array( 'email' => 'ann@example.com' ), $co );
check( 200 === $r['status'] && array( 'get_tags', 44, true ) === $GLOBALS['__wpf']->user->calls[0], 'sync_tags: wp_fusion()->user->get_tags($uid, true)' );
same( array( array( 'id' => '101', 'name' => 'Canine Course' ), array( 'id' => '102', 'name' => 'Canine Course Enrolled' ) ), $r['json']['data']['tags'], 'sync_tags: the tags from Keap' );
check( isset( $r['json']['data']['courses'][0]['id'] ), 'sync_tags: the courses again' );
$clog = array_map(
	function ( $i ) {
		return $i['action'];
	},
	\DSAxis\Course\Log::all()
);
check( in_array( 'password_link', $clog, true ) && in_array( 'enroll', $clog, true ) && in_array( 'unenroll', $clog, true ), 'the course log has password_link, enroll, unenroll' );
$pl = '';
foreach ( \DSAxis\Course\Log::all() as $i ) {
	if ( 'password_link' === $i['action'] ) {
		$pl = $i['what'] . ' ' . $i['note'];
	}
}
check( false === strpos( $pl, $key ) && false !== strpos( $pl, 'Ticket VD-000123' ), 'the log never keeps the reset key, keeps the note' );
$r = ds_call( 'content_list', array(), $co );
same( 404, $r['status'], 'an SEO action with the course site key: 404 unknown_action' );

/* ===================================================================== */
section( 'Settings pages' );
$GLOBALS['__wp']['current_user'] = 1;
\DSAxis\Seo\Log::add( 'content_update', '<script>alert(1)</script> title', '<b>note</b>' );
foreach ( array( '\\DSAxis\\Seo\\Admin', '\\DSAxis\\Course\\Admin' ) as $admin ) {
	$admin::menu();
	ob_start();
	$admin::page();
	$html = ob_get_clean();
	check( false !== strpos( $html, 'Connected to https://axis.test' ) && false !== strpos( $html, 'name="_wpnonce"' ) && false === strpos( $html, '<script>alert(1)' ), ltrim( $admin, '\\' ) . '::page(): connected, a nonce on its forms, the log escaped' );
}
same( array( 'dsaxis-seo' => 'DS AXIS SEO', 'dsaxis-course' => 'DS AXIS Courses' ), $GLOBALS['__wp']['menu'], 'both plugins: two Settings entries, told apart' );
$GLOBALS['__wp']['current_user'] = 0;

/* ===================================================================== */
section( 'Disconnect and uninstall' );
\DSAxis\Seo\Connection::forget();
$r = ds_call( 'ping', array() );
check( 401 === $r['status'] && ! isset( $GLOBALS['__wp']['cron']['dsaxis_seo_daily_hello'] ), 'disconnected: calls refused, no daily hello' );
$r = ds_call( 'ping', array(), $co );
same( 200, $r['status'], 'the course plugin is still connected' );
define( 'WP_UNINSTALL_PLUGIN', 'x' );
require $root . '/dsaxis-seo-connector/uninstall.php';
require $root . '/dsaxis-course-connector/uninstall.php';
$left = array_filter(
	array_keys( $GLOBALS['__wp']['options'] ),
	function ( $k ) {
		return 0 === strpos( $k, 'dsaxis' );
	}
);
same( array(), array_values( $left ), 'uninstall: no dsaxis options left' );
check( false !== strpos( implode( "\n", $GLOBALS['wpdb']->queries ), "LIKE '\\\\_transient\\\\_dsaxis\\\\_seo\\\\_%'" ), 'uninstall: transients deleted with an escaped LIKE' );

/* ===================================================================== */
echo "\n";
if ( $GLOBALS['__php_errors'] ) {
	echo "PHP warnings / notices:\n  " . implode( "\n  ", array_unique( $GLOBALS['__php_errors'] ) ) . "\n";
	$GLOBALS['__t']['fail'][] = 'PHP warnings';
}
$failed = count( $GLOBALS['__t']['fail'] );
echo $GLOBALS['__t']['pass'] . ' passed, ' . $failed . ' failed' . "\n";
exit( $failed ? 1 : 0 );
