<?php
/**
 * The connection to DS AXIS (CONTRACT.md sections 1 and 4): the pasted code (axis, site key,
 * secret, role), the hello this plugin sends to DS AXIS, and what the settings page shows
 * (the last call from DS AXIS, the last refused one, the last hello).
 *
 * Kept in this plugin's own options (autoload off), so the two DS AXIS plugins never share one
 * on a site that runs both.
 *
 * @package DSAxis\Course
 */

namespace DSAxis\Course;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Connection {

	public static function option() {
		return Plugin::PREFIX . '_connect';
	}

	public static function state_option() {
		return Plugin::PREFIX . '_state';
	}

	public static function cron_hook() {
		return Plugin::PREFIX . '_daily_hello';
	}

	/** The saved connection (axis, site, secret, role, user, connected), or null. */
	public static function get() {
		$conn = get_option( self::option() );
		if ( ! is_array( $conn ) || empty( $conn['axis'] ) || empty( $conn['site'] ) || empty( $conn['secret'] )
			|| ! isset( $conn['role'] ) || Plugin::ROLE !== $conn['role'] ) {
			return null;
		}

		return array(
			'axis'      => (string) $conn['axis'],
			'site'      => (string) $conn['site'],
			'secret'    => (string) $conn['secret'],
			'role'      => (string) $conn['role'],
			'user'      => isset( $conn['user'] ) ? (int) $conn['user'] : 0,
			'connected' => isset( $conn['connected'] ) ? (int) $conn['connected'] : 0,
		);
	}

	/**
	 * Reads a connection code: base64url of {"v":1,"axis":"…","site":"ws_…","secret":"…","role":"main|course"}.
	 *
	 * @param string $code What the admin pasted.
	 * @return array|\WP_Error axis, site, secret, role
	 */
	public static function decode( $code ) {
		$code = preg_replace( '/\s+/', '', (string) $code );
		if ( '' === $code ) {
			return new \WP_Error( 'dsaxis_code', 'Paste the connection code from DS AXIS.' );
		}
		$bad = 'This is not a DS AXIS connection code. Copy it again from DS AXIS (Veterinary Dentistry > WordPress sites).';
		if ( strlen( $code ) > 4000 || ! preg_match( '/^[A-Za-z0-9_\-]+={0,2}$/', $code ) ) {
			return new \WP_Error( 'dsaxis_code', $bad );
		}
		$b64  = strtr( rtrim( $code, '=' ), '-_', '+/' );
		$b64 .= str_repeat( '=', ( 4 - strlen( $b64 ) % 4 ) % 4 );
		$json = base64_decode( $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the code is base64url JSON
		$data = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $data ) || ! isset( $data['v'], $data['axis'], $data['site'], $data['secret'], $data['role'] ) ) {
			return new \WP_Error( 'dsaxis_code', $bad );
		}
		if ( 1 !== (int) $data['v'] ) {
			return new \WP_Error( 'dsaxis_code', 'This connection code is for a newer version of the plugin: update the plugin (download it again from DS AXIS).' );
		}
		$role = is_string( $data['role'] ) ? $data['role'] : '';
		if ( ! in_array( $role, array( 'main', 'course' ), true ) ) {
			return new \WP_Error( 'dsaxis_code', $bad );
		}
		if ( Plugin::ROLE !== $role ) {
			return new \WP_Error( 'dsaxis_role', Plugin::wrong_role() );
		}
		$axis = is_string( $data['axis'] ) ? trim( $data['axis'] ) : '';
		if ( ! preg_match( '#^https?://[A-Za-z0-9.\-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~\-/]*)?$#', $axis ) ) {
			return new \WP_Error( 'dsaxis_code', 'The DS AXIS address in the code is not a web address.' );
		}
		$axis = untrailingslashit( esc_url_raw( $axis, array( 'http', 'https' ) ) );
		if ( '' === $axis ) {
			return new \WP_Error( 'dsaxis_code', 'The DS AXIS address in the code is not a web address.' );
		}
		$site   = is_string( $data['site'] ) ? $data['site'] : '';
		$secret = is_string( $data['secret'] ) ? $data['secret'] : '';
		if ( ! preg_match( '/^ws_[a-z0-9]{24}$/', $site ) || ! preg_match( '/^[A-Za-z0-9]{32,128}$/', $secret ) ) {
			return new \WP_Error( 'dsaxis_code', $bad );
		}

		return array(
			'axis'   => $axis,
			'site'   => $site,
			'secret' => $secret,
			'role'   => $role,
		);
	}

	/** Saves a decoded code; $user is the admin DS AXIS's changes are saved as. */
	public static function save( array $conn, $user ) {
		$conn['user']      = (int) $user;
		$conn['connected'] = time();
		update_option( self::option(), $conn, false );
		update_option( self::state_option(), array(), false ); // a new code: the old calls and hellos are not this one's
		if ( ! wp_next_scheduled( self::cron_hook() ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::cron_hook() );
		}
	}

	/** admin_init: the daily hello again after the plugin was switched off and on while connected. */
	public static function ensure_cron() {
		if ( self::get() && ! wp_next_scheduled( self::cron_hook() ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::cron_hook() );
		}
	}

	/** Disconnect: the code is forgotten (DS AXIS's calls are refused from now on). */
	public static function forget() {
		delete_option( self::option() );
		delete_option( self::state_option() );
		wp_clear_scheduled_hook( self::cron_hook() );
		Plugin::on_disconnect();
	}

	/**
	 * The admin DS AXIS acts as when it saves (so WordPress keeps their rights, e.g. for embeds),
	 * while they are still an administrator; else 0 (WordPress then filters the HTML as for a visitor).
	 */
	public static function acting_user() {
		$conn = self::get();
		$uid  = $conn ? (int) $conn['user'] : 0;
		if ( $uid > 0 && get_userdata( $uid ) && user_can( $uid, 'manage_options' ) ) {
			return $uid;
		}

		return 0;
	}

	/**
	 * Says hello to DS AXIS (CONTRACT.md section 4): POST {axis}/api/vd-wp/v1/hello, signed, with ping's data.
	 *
	 * @return array ok, message
	 */
	public static function hello() {
		$conn = self::get();
		if ( ! $conn ) {
			return array(
				'ok'      => false,
				'message' => 'Not connected.',
			);
		}
		$body  = wp_json_encode( Env::info(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$time  = (string) time();
		$nonce = self::nonce();
		$res   = wp_remote_post(
			$conn['axis'] . '/api/vd-wp/v1/hello',
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'       => 'application/json',
					'Accept'             => 'application/json',
					'X-DSAXIS-Site'      => $conn['site'],
					'X-DSAXIS-Time'      => $time,
					'X-DSAXIS-Nonce'     => $nonce,
					'X-DSAXIS-Signature' => hash_hmac( 'sha256', $time . "\n" . $nonce . "\nhello\n" . $body, $conn['secret'] ),
				),
				'body'        => $body,
				'data_format' => 'body',
			)
		);
		if ( is_wp_error( $res ) ) {
			return self::record_hello( false, 'DS AXIS did not answer: ' . $res->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $res );
		$raw    = (string) wp_remote_retrieve_body( $res );
		$json   = json_decode( $raw, true );
		// The contract does not ask DS AXIS to sign the hello's answer; when it does (X-DSAXIS-Reply,
		// as the plugin signs its own answers), a signature that does not match is refused.
		$reply = strtolower( trim( (string) wp_remote_retrieve_header( $res, 'x-dsaxis-reply' ) ) );
		if ( '' !== $reply && ! hash_equals( hash_hmac( 'sha256', $nonce . "\n" . $raw, $conn['secret'] ), $reply ) ) {
			return self::record_hello( false, 'DS AXIS did not answer: the answer\'s signature does not match this connection code.' );
		}
		if ( 200 === $status && is_array( $json ) && ! empty( $json['ok'] ) ) {
			$data = isset( $json['data'] ) && is_array( $json['data'] ) ? $json['data'] : array();
			$said = Plugin::on_hello( $data );

			return self::record_hello( true, 'DS AXIS answered: OK' . ( '' !== $said ? ' (' . $said . ')' : '' ) . '.' );
		}
		$why = is_array( $json ) && isset( $json['error']['message'] ) && is_string( $json['error']['message'] )
			? $json['error']['message']
			: ( is_array( $json ) && isset( $json['message'] ) && is_string( $json['message'] ) ? $json['message'] : 'HTTP ' . $status );
		if ( $status >= 300 && $status < 400 ) {
			$why = 'HTTP ' . $status . ', a redirect: is the DS AXIS address in the code right?';
		}

		return self::record_hello( false, 'DS AXIS did not answer: ' . Util::cut( sanitize_text_field( $why ), 200 ) );
	}

	private static function nonce() {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( \Exception $e ) {
			return md5( wp_generate_password( 32, true, true ) . microtime() );
		}
	}

	/* ---------- what the settings page shows ---------- */

	public static function state() {
		$state = get_option( self::state_option() );

		return is_array( $state ) ? $state : array();
	}

	private static function put_state( $key, array $value ) {
		$state         = self::state();
		$state[ $key ] = $value;
		update_option( self::state_option(), $state, false );
	}

	public static function record_call( $action, $status ) {
		self::put_state(
			'last_call',
			array(
				't'      => time(),
				'action' => Util::cut( preg_replace( '/[^a-z_]/', '', (string) $action ), 40 ),
				'status' => (int) $status,
			)
		);
	}

	/** A refused call (at most one write a minute, so refused calls cannot flood the database). */
	public static function record_refused( $code ) {
		$state = self::state();
		if ( isset( $state['last_refused']['t'] ) && (int) $state['last_refused']['t'] > time() - 60 ) {
			return;
		}
		self::put_state(
			'last_refused',
			array(
				't'    => time(),
				'code' => (string) $code,
			)
		);
	}

	private static function record_hello( $ok, $message ) {
		self::put_state(
			'last_hello',
			array(
				't'       => time(),
				'ok'      => (bool) $ok,
				'message' => (string) $message,
			)
		);

		return array(
			'ok'      => (bool) $ok,
			'message' => (string) $message,
		);
	}
}
