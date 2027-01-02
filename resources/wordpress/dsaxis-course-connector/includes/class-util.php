<?php
/**
 * Small helpers: dates as ISO 8601 in UTC, and the input checks every action uses.
 *
 * @package DSAxis\Course
 */

namespace DSAxis\Course;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Util {

	/** A Unix time as "2027-01-05T02:00:00Z", or null. */
	public static function iso( $ts ) {
		$ts = (int) $ts;

		return $ts > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $ts ) : null;
	}

	/** A GMT MySQL date ("2027-01-05 02:00:00") as ISO, or null. */
	public static function iso_gmt( $gmt ) {
		$gmt = (string) $gmt;
		if ( '' === $gmt || 0 === strpos( $gmt, '0000-00-00' ) ) {
			return null;
		}
		$ts = strtotime( $gmt . ' UTC' );

		return false === $ts ? null : self::iso( $ts );
	}

	/** When a post was last changed (GMT), as a Unix time (0 when WordPress has no date). */
	public static function modified_ts( $post ) {
		$gmt = isset( $post->post_modified_gmt ) ? (string) $post->post_modified_gmt : '';
		if ( '' !== $gmt && 0 !== strpos( $gmt, '0000-00-00' ) ) {
			$ts = strtotime( $gmt . ' UTC' );
			if ( false !== $ts ) {
				return $ts;
			}
		}
		$local = isset( $post->post_modified ) ? (string) $post->post_modified : '';
		if ( '' !== $local && 0 !== strpos( $local, '0000-00-00' ) ) {
			$ts = strtotime( get_gmt_from_date( $local ) . ' UTC' );
			if ( false !== $ts ) {
				return $ts;
			}
		}

		return 0;
	}

	/**
	 * An ISO 8601 date from the body as a Unix time, null when it is null or empty.
	 *
	 * @throws Refusal When it is not a date.
	 */
	public static function parse_iso( $value, $field ) {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$ok = is_string( $value ) && strlen( $value ) <= 40
			&& preg_match( '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+\-]\d{2}:?\d{2})?$/', $value );
		$ts = $ok ? strtotime( $value ) : false;
		if ( false === $ts ) {
			throw new Refusal( 400, 'bad_request', $field . ' is not an ISO 8601 date.' );
		}

		return (int) $ts;
	}

	/** A positive whole number (an int, or a string of digits), else 0. */
	public static function id( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		if ( is_string( $value ) && preg_match( '/^[1-9][0-9]{0,17}$/', $value ) ) {
			return (int) $value;
		}

		return 0;
	}

	/**
	 * @throws Refusal When the body has no positive id under $key.
	 */
	public static function need_id( array $body, $key = 'id' ) {
		$id = isset( $body[ $key ] ) ? self::id( $body[ $key ] ) : 0;
		if ( $id <= 0 ) {
			throw new Refusal( 400, 'bad_request', $key . ' must be a positive whole number.' );
		}

		return $id;
	}

	/**
	 * A text field from the body: null when missing or null.
	 *
	 * @throws Refusal When it is not text, too long, or missing while required.
	 */
	public static function text( array $body, $key, $max, $required = false ) {
		if ( ! array_key_exists( $key, $body ) || null === $body[ $key ] ) {
			if ( $required ) {
				throw new Refusal( 400, 'bad_request', $key . ' is missing.' );
			}

			return null;
		}
		if ( ! is_string( $body[ $key ] ) ) {
			throw new Refusal( 400, 'bad_request', $key . ' must be text.' );
		}
		if ( strlen( $body[ $key ] ) > $max ) {
			throw new Refusal( 400, 'bad_request', $key . ' is too long (at most ' . $max . ' bytes).' );
		}

		return $body[ $key ];
	}

	/** DS AXIS's note for the log (plain text, at most 500 characters). */
	public static function note( array $body ) {
		$note = isset( $body['note'] ) && is_string( $body['note'] ) ? sanitize_text_field( $body['note'] ) : '';

		return function_exists( 'mb_substr' ) ? mb_substr( $note, 0, 500 ) : substr( $note, 0, 500 );
	}

	/**
	 * @throws Refusal When the body's email is not an email address.
	 */
	public static function email( array $body, $key = 'email' ) {
		$raw = isset( $body[ $key ] ) && is_string( $body[ $key ] ) ? trim( $body[ $key ] ) : '';
		if ( '' === $raw || strlen( $raw ) > 254 || ! is_email( $raw ) ) {
			throw new Refusal( 400, 'bad_request', $key . ' is not an email address.' );
		}

		return sanitize_email( $raw );
	}

	/** page (from 1) and per_page (1 to 100, default 100). */
	public static function paging( array $body ) {
		$page = isset( $body['page'] ) ? self::id( $body['page'] ) : 1;
		$per  = isset( $body['per_page'] ) ? self::id( $body['per_page'] ) : 100;
		$page = max( 1, min( $page, 100000 ) );
		$per  = $per < 1 ? 100 : min( $per, 100 );

		return array( $page, $per );
	}

	/** Acts as $user_id for what follows (so WordPress saves as that admin); gives the user to go back to. */
	public static function act_as( $user_id ) {
		$prev    = (int) get_current_user_id();
		$user_id = (int) $user_id;
		if ( $user_id > 0 && $user_id !== $prev ) {
			wp_set_current_user( $user_id );
		}

		return $prev;
	}

	public static function restore_user( $prev ) {
		if ( (int) get_current_user_id() !== (int) $prev ) {
			wp_set_current_user( (int) $prev );
		}
	}

	/** Whether a database table exists (the name comes from $wpdb->prefix or the other plugin, never from the call). */
	public static function table_exists( $table ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $table ) ) {
			return false;
		}

		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === (string) $table;
	}

	/** Cuts a text to $max characters for a log line or a message. */
	public static function cut( $text, $max ) {
		$text = (string) $text;

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}
}
