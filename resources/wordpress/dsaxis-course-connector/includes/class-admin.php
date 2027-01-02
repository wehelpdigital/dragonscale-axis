<?php
/**
 * Settings > DS AXIS: paste the connection code, see the connection, say hello again,
 * disconnect, and read what DS AXIS did here (the last 200 changes).
 *
 * @package DSAxis\Course
 */

namespace DSAxis\Course;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __NAMESPACE__ . '\\Connection', 'ensure_cron' ) );
		add_action( 'admin_post_' . Plugin::PREFIX . '_connect', array( __CLASS__, 'connect' ) );
		add_action( 'admin_post_' . Plugin::PREFIX . '_hello', array( __CLASS__, 'hello' ) );
		add_action( 'admin_post_' . Plugin::PREFIX . '_disconnect', array( __CLASS__, 'disconnect' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( Plugin::file() ), array( __CLASS__, 'links' ) );
	}

	public static function menu() {
		// Both DS AXIS plugins on one site: two entries, told apart.
		$title = defined( Plugin::OTHER_CONSTANT ) ? Plugin::SHORT : 'DS AXIS';
		add_options_page( Plugin::NAME, $title, 'manage_options', Plugin::PAGE, array( __CLASS__, 'page' ) );
	}

	public static function links( $links ) {
		$links   = is_array( $links ) ? $links : array();
		$links[] = '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'dsaxis-course-connector' ) . '</a>';

		return $links;
	}

	public static function url() {
		return admin_url( 'options-general.php?page=' . Plugin::PAGE );
	}

	/* ---------- the forms ---------- */

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change this.', 'dsaxis-course-connector' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Plugin::PREFIX . '_' . $action );
	}

	public static function connect() {
		self::guard( 'connect' );
		$code = isset( $_POST['dsaxis_code'] ) ? sanitize_textarea_field( wp_unslash( $_POST['dsaxis_code'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- checked in decode()
		$conn = Connection::decode( $code );
		if ( is_wp_error( $conn ) ) {
			self::notice( 'error', $conn->get_error_message() );
			self::back();
		}
		Connection::save( $conn, get_current_user_id() );
		$hello = Connection::hello();
		if ( $hello['ok'] ) {
			self::notice( 'success', 'Connected. ' . $hello['message'] . ' Now press "Check connection" on this site in DS AXIS.' );
		} else {
			self::notice( 'warning', 'The code is saved, so DS AXIS can call this site. ' . $hello['message'] . ' Press "Check connection" on this site in DS AXIS.' );
		}
		self::back();
	}

	public static function hello() {
		self::guard( 'hello' );
		$hello = Connection::hello();
		self::notice( $hello['ok'] ? 'success' : 'warning', $hello['message'] );
		self::back();
	}

	public static function disconnect() {
		self::guard( 'disconnect' );
		Connection::forget();
		self::notice( 'success', 'Disconnected. DS AXIS\'s calls are refused until a new connection code is pasted.' );
		self::back();
	}

	private static function notice( $type, $message ) {
		set_transient(
			Plugin::PREFIX . '_notice_' . get_current_user_id(),
			array(
				'type'    => (string) $type,
				'message' => (string) $message,
			),
			120
		);
	}

	private static function take_notice() {
		$key    = Plugin::PREFIX . '_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( false !== $notice ) {
			delete_transient( $key );
		}

		return is_array( $notice ) && isset( $notice['type'], $notice['message'] ) ? $notice : null;
	}

	private static function back() {
		wp_safe_redirect( self::url() );
		exit;
	}

	/* ---------- the page ---------- */

	private static function when( $ts ) {
		$ts = (int) $ts;
		if ( $ts <= 0 ) {
			return 'never';
		}
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		return wp_date( $format, $ts ) . ' (' . human_time_diff( $ts, time() ) . ' ago)';
	}

	private static function row( $label, $value ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
	}

	private static function button_form( $action, $label, $class ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
		echo '<input type="hidden" name="action" value="' . esc_attr( Plugin::PREFIX . '_' . $action ) . '" />';
		wp_nonce_field( Plugin::PREFIX . '_' . $action );
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$conn   = Connection::get();
		$state  = Connection::state();
		$notice = self::take_notice();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html( Plugin::NAME ) . '</h1>';
		if ( $notice ) {
			$type = in_array( $notice['type'], array( 'success', 'warning', 'error', 'info' ), true ) ? $notice['type'] : 'info';
			echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $notice['message'] ) . '</p></div>';
		}
		echo '<p>' . esc_html( Plugin::intro() ) . '</p>';

		echo '<h2>' . esc_html__( 'Connection', 'dsaxis-course-connector' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::row( 'Status', $conn ? 'Connected to ' . $conn['axis'] . ' (site key ' . $conn['site'] . ')' : 'Not connected. Paste the connection code from DS AXIS below.' );
		if ( $conn ) {
			$as = $conn['user'] ? get_userdata( $conn['user'] ) : null;
			self::row( 'Changes saved as', $as ? $as->display_name . ' (the admin who pasted the code)' : 'nobody (WordPress filters the HTML DS AXIS sends)' );
		}
		$call = isset( $state['last_call'] ) && is_array( $state['last_call'] ) ? $state['last_call'] : null;
		self::row( 'Last call from DS AXIS', $call ? ( isset( $call['action'] ) ? $call['action'] : '?' ) . ', ' . self::when( isset( $call['t'] ) ? $call['t'] : 0 ) . ', answered ' . ( isset( $call['status'] ) ? (int) $call['status'] : 0 ) : 'none yet' );
		if ( isset( $state['last_refused'] ) && is_array( $state['last_refused'] ) ) {
			$why = array(
				'bad_signature' => 'the signature did not match (an old connection code?)',
				'clock'         => 'the clocks are more than 5 minutes apart',
				'replay'        => 'a call seen before',
			);
			$code = isset( $state['last_refused']['code'] ) ? (string) $state['last_refused']['code'] : '';
			self::row( 'Last refused call', self::when( isset( $state['last_refused']['t'] ) ? $state['last_refused']['t'] : 0 ) . ': ' . ( isset( $why[ $code ] ) ? $why[ $code ] : $code ) );
		}
		$hello = isset( $state['last_hello'] ) && is_array( $state['last_hello'] ) ? $state['last_hello'] : null;
		self::row( 'Last hello to DS AXIS', $hello ? self::when( isset( $hello['t'] ) ? $hello['t'] : 0 ) . ': ' . ( isset( $hello['message'] ) ? $hello['message'] : '' ) : 'none yet' );
		foreach ( Plugin::status_rows() as $extra ) {
			self::row( $extra[0], $extra[1] );
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html( $conn ? 'Paste a new connection code' : 'Paste the connection code' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( Plugin::PREFIX . '_connect' ) . '" />';
		wp_nonce_field( Plugin::PREFIX . '_connect' );
		echo '<p><label for="dsaxis_code">' . esc_html( Plugin::where_code() ) . '</label></p>';
		echo '<p><textarea id="dsaxis_code" name="dsaxis_code" rows="4" class="large-text code" autocomplete="off" spellcheck="false"></textarea></p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save and connect', 'dsaxis-course-connector' ) . '</button></p>';
		echo '</form>';

		if ( $conn ) {
			echo '<p>';
			self::button_form( 'hello', 'Say hello to DS AXIS now', 'button' );
			self::button_form( 'disconnect', 'Disconnect', 'button button-link-delete' );
			echo '</p>';
		}

		$log = Log::all();
		echo '<h2>' . esc_html__( 'What DS AXIS did here', 'dsaxis-course-connector' ) . '</h2>';
		if ( ! $log ) {
			echo '<p>' . esc_html__( 'Nothing yet.', 'dsaxis-course-connector' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>When</th><th>Action</th><th>What</th><th>DS AXIS\'s note</th></tr></thead><tbody>';
			foreach ( $log as $item ) {
				echo '<tr>';
				echo '<td>' . esc_html( self::when( isset( $item['t'] ) ? $item['t'] : 0 ) ) . '</td>';
				echo '<td><code>' . esc_html( isset( $item['action'] ) ? $item['action'] : '' ) . '</code></td>';
				echo '<td>' . esc_html( isset( $item['what'] ) ? $item['what'] : '' ) . '</td>';
				echo '<td>' . esc_html( isset( $item['note'] ) ? $item['note'] : '' ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}
}
