<?php
/**
 * This plugin's handler of the signed calls (CONTRACT.md section 2): checks the site key, the
 * signature (hash_equals), the clock (300 s) and the nonce (remembered 10 minutes), runs the
 * action and signs the answer: X-DSAXIS-Reply = hex(hmac_sha256(secret, nonce + "\n" + body)).
 *
 * @package DSAxis\Course
 */

namespace DSAxis\Course;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Api {

	/** How far DS AXIS's clock may be from this site's, in seconds. */
	const SKEW = 300;

	/** How long a nonce is remembered, in seconds. */
	const NONCE_TTL = 600;

	/** dsaxis_v1_handlers: adds this plugin's handler. */
	public static function add_handler( $handlers ) {
		$handlers   = is_array( $handlers ) ? $handlers : array();
		$handlers[] = array( __CLASS__, 'handle' );

		return $handlers;
	}

	/**
	 * Answers a call made with this plugin's site key; null when the key is not this plugin's.
	 *
	 * @param \WP_REST_Request $request The call.
	 * @param string           $site    Its X-DSAXIS-Site.
	 * @return array|null status, body, reply
	 */
	public static function handle( $request, $site ) {
		$conn = Connection::get();
		$site = is_string( $site ) ? trim( $site ) : '';
		if ( ! $conn || '' === $site || ! hash_equals( $conn['site'], $site ) ) {
			return null;
		}
		$secret = $conn['secret'];
		$params = $request->get_url_params(); // never get_param(): a JSON body's "action" would win
		$action = isset( $params['action'] ) ? (string) $params['action'] : '';
		$time   = trim( (string) $request->get_header( 'X-DSAXIS-Time' ) );
		$nonce  = strtolower( trim( (string) $request->get_header( 'X-DSAXIS-Nonce' ) ) );
		$sig    = strtolower( trim( (string) $request->get_header( 'X-DSAXIS-Signature' ) ) );
		$raw    = (string) $request->get_body();

		if ( ! preg_match( '/^[a-f0-9]{32}$/', $nonce ) ) {
			Connection::record_refused( 'bad_signature' );

			return self::error( 401, 'bad_signature', 'The call has no valid X-DSAXIS-Nonce.', '', '' );
		}
		$want = hash_hmac( 'sha256', $time . "\n" . $nonce . "\n" . $action . "\n" . $raw, $secret );
		if ( ! preg_match( '/^[0-9]{1,12}$/', $time ) || ! preg_match( '/^[a-f0-9]{64}$/', $sig ) || ! hash_equals( $want, $sig ) ) {
			Connection::record_refused( 'bad_signature' );

			return self::error( 401, 'bad_signature', 'The signature does not match this site\'s connection code.', $nonce, $secret );
		}
		$now = time();
		if ( abs( $now - (int) $time ) > self::SKEW ) {
			Connection::record_refused( 'clock' );

			return self::error( 401, 'clock', 'the site\'s clock says ' . Util::iso( $now ), $nonce, $secret );
		}
		$key = Plugin::PREFIX . '_n_' . $nonce;
		if ( false !== get_transient( $key ) ) {
			Connection::record_refused( 'replay' );

			return self::error( 401, 'replay', 'This nonce was used in the last 10 minutes.', $nonce, $secret );
		}
		set_transient( $key, (string) $now, self::NONCE_TTL );

		$actions = Plugin::actions();
		if ( ! isset( $actions[ $action ] ) ) {
			Connection::record_call( $action, 404 );

			return self::error( 404, 'unknown_action', 'The ' . Plugin::NAME . ' has no action "' . $action . '".', $nonce, $secret );
		}
		$trimmed = trim( $raw );
		$body    = '' === $trimmed ? array() : json_decode( $trimmed, true );
		if ( ! is_array( $body ) || ( '' !== $trimmed && '{' !== $trimmed[0] ) ) {
			Connection::record_call( $action, 400 );

			return self::error( 400, 'bad_request', 'The body must be a JSON object.', $nonce, $secret );
		}

		try {
			$data   = call_user_func( $actions[ $action ], $body );
			$answer = self::answer( 200, array( 'ok' => true, 'data' => (object) ( is_array( $data ) ? $data : array() ) ), $nonce, $secret );
		} catch ( Refusal $e ) {
			$answer = self::error( $e->status, $e->reason, $e->getMessage(), $nonce, $secret );
		} catch ( \Throwable $e ) {
			$answer = self::error( 500, 'failed', 'The plugin failed: ' . Util::cut( $e->getMessage(), 200 ), $nonce, $secret );
		}
		Connection::record_call( $action, $answer['status'] );

		return $answer;
	}

	private static function error( $status, $code, $message, $nonce, $secret ) {
		return self::answer(
			$status,
			array(
				'ok'    => false,
				'error' => array(
					'code'    => (string) $code,
					'message' => (string) $message,
				),
			),
			$nonce,
			$secret
		);
	}

	/** The body as JSON and its signature. */
	public static function answer( $status, array $payload, $nonce, $secret ) {
		$body = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $body ) || '' === $body ) {
			$status = 500;
			$body   = '{"ok":false,"error":{"code":"failed","message":"The plugin could not write its answer as JSON."}}';
		}

		return array(
			'status' => (int) $status,
			'body'   => $body,
			'reply'  => ( '' !== $nonce && '' !== $secret ) ? hash_hmac( 'sha256', $nonce . "\n" . $body, $secret ) : '',
		);
	}
}
