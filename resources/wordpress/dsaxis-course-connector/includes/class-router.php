<?php
/**
 * The REST route POST /wp-json/dsaxis/v1/{action} (CONTRACT.md section 2), shared by the two DS AXIS
 * plugins: whichever loads first registers it once, and each plugin adds its own handler to the
 * "dsaxis_v1_handlers" filter. A handler answers only for its own site key (X-DSAXIS-Site), so the
 * SEO Connector and the Course Connector can both run on one site.
 *
 * The answer's body is sent exactly as it was signed (rest_pre_serve_request), so nothing that
 * changes WordPress's JSON (pretty printing, _fields, other plugins' filters) can break the
 * X-DSAXIS-Reply signature.
 *
 * @package DSAxis\Course
 */

namespace DSAxis\Course;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Router {

	/** @var array|null The answer waiting to be sent: status, body, reply. */
	private static $pending = null;

	/** rest_api_init. */
	public static function register() {
		if ( did_action( 'dsaxis_v1_route' ) ) {
			return; // the other DS AXIS plugin registered the route already
		}
		do_action( 'dsaxis_v1_route' );
		register_rest_route(
			'dsaxis/v1',
			'/(?P<action>[a-z_]+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route' ),
				'permission_callback' => '__return_true', // the signature is checked in the callback
			)
		);
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve' ), 5, 4 );
	}

	/**
	 * The route's callback: the first handler that owns the site key answers.
	 *
	 * @param \WP_REST_Request $request The call.
	 * @return \WP_REST_Response
	 */
	public static function route( $request ) {
		$site     = (string) $request->get_header( 'X-DSAXIS-Site' );
		$handlers = apply_filters( 'dsaxis_v1_handlers', array() );
		foreach ( (array) $handlers as $handler ) {
			if ( ! is_callable( $handler ) ) {
				continue;
			}
			$answer = call_user_func( $handler, $request, $site );
			if ( is_array( $answer ) && isset( $answer['status'], $answer['body'] ) ) {
				return self::respond( $answer );
			}
		}
		// No plugin here is connected with that site key: nothing to sign with.
		$body = '{"ok":false,"error":{"code":"bad_signature","message":"This site key is not connected on this site (paste the newest connection code in the plugin, Settings > DS AXIS)."}}';

		return self::respond(
			array(
				'status' => 401,
				'body'   => $body,
				'reply'  => '',
			)
		);
	}

	private static function respond( array $answer ) {
		$data     = json_decode( (string) $answer['body'], true );
		$response = new \WP_REST_Response( $data, (int) $answer['status'] );
		foreach ( self::headers( $answer ) as $name => $value ) {
			$response->header( $name, $value );
		}
		self::$pending = $answer;

		return $response;
	}

	/** The headers of an answer. */
	public static function headers( array $answer ) {
		$headers = array(
			'Content-Type'           => 'application/json; charset=UTF-8',
			'Cache-Control'          => 'no-store',
			'X-Content-Type-Options' => 'nosniff',
		);
		if ( ! empty( $answer['reply'] ) ) {
			$headers['X-DSAXIS-Reply'] = (string) $answer['reply'];
		}

		return $headers;
	}

	/**
	 * rest_pre_serve_request: sends the signed body as it is.
	 *
	 * @param bool                  $served  Whether it was sent already.
	 * @param \WP_HTTP_Response     $result  The response.
	 * @param \WP_REST_Request      $request The call.
	 * @param \WP_REST_Server|mixed $server  The server.
	 * @return bool
	 */
	public static function serve( $served, $result, $request, $server ) {
		if ( $served || null === self::$pending || ! is_object( $request ) || ! method_exists( $request, 'get_route' )
			|| 0 !== strpos( (string) $request->get_route(), '/dsaxis/v1/' ) ) {
			return $served;
		}
		$answer        = self::$pending;
		self::$pending = null;
		if ( ! headers_sent() ) {
			status_header( (int) $answer['status'] );
			foreach ( self::headers( $answer ) as $name => $value ) {
				header( $name . ': ' . $value );
			}
		}
		echo $answer['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON, exactly the bytes X-DSAXIS-Reply signs

		return true;
	}

	/** Tests: the answer waiting to be sent. */
	public static function pending() {
		return self::$pending;
	}
}
