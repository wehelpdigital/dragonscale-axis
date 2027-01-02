<?php
/**
 * DS AXIS's redirects, kept in the option dsaxis_redirects ({"next":3,"items":[{id, from, to,
 * code, hits, created, last_hit}]}), applied on template_redirect only when WordPress answers 404
 * for the address (a page that exists is never redirected away).
 *
 * @package DSAxis\Seo
 */

namespace DSAxis\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Redirects {

	const OPTION = 'dsaxis_redirects';
	const MAX    = 2000;

	private static function load() {
		$value = get_option( self::OPTION );
		if ( ! is_array( $value ) || ! isset( $value['items'] ) || ! is_array( $value['items'] ) ) {
			return array(
				'next'  => 1,
				'items' => array(),
			);
		}
		$value['next'] = max( 1, isset( $value['next'] ) ? (int) $value['next'] : 1 );

		return $value;
	}

	private static function store( array $value ) {
		$value['items'] = array_values( $value['items'] );
		update_option( self::OPTION, $value, false );
	}

	/** Every redirect, oldest first. */
	public static function all() {
		$value = self::load();

		return array_values( array_filter( $value['items'], 'is_array' ) );
	}

	public static function count() {
		return count( self::all() );
	}

	/**
	 * A path on this site: "/old/" (or a full address on this site's host, made a path); '' when it is not one.
	 *
	 * @param string $value     What DS AXIS sent.
	 * @param bool   $keep_query Whether a query string may stay (a target may have one; a source never).
	 */
	public static function path( $value, $keep_query = false ) {
		$value = trim( (string) $value );
		if ( '' === $value || strlen( $value ) > 1000 ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $value ) ) {
			$parts = wp_parse_url( $value );
			$home  = wp_parse_url( home_url() );
			if ( empty( $parts['host'] ) || empty( $home['host'] ) || strtolower( $parts['host'] ) !== strtolower( $home['host'] ) ) {
				return '';
			}
			$value = ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( $keep_query && isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		}
		if ( '/' !== $value[0] || 0 === strpos( $value, '//' ) || preg_match( '/[\x00-\x20\x7f<>"\'\\\\`]/', $value ) ) {
			return '';
		}
		$value = preg_replace( '/#.*$/', '', $value );
		if ( ! $keep_query ) {
			$value = preg_replace( '/\?.*$/', '', $value );
		}

		return '' === $value ? '' : $value;
	}

	/** How two paths are compared: decoded, without the last slash, case ignored. */
	private static function key( $path ) {
		$path = strtolower( rawurldecode( (string) $path ) );
		$path = rtrim( $path, '/' );

		return '' === $path ? '/' : $path;
	}

	/** A target: a path on this site or an http(s) address; '' when it is neither. */
	public static function target( $value ) {
		$value = trim( (string) $value );
		if ( '' !== $value && '/' === $value[0] && 0 !== strpos( $value, '//' ) ) {
			return self::path( $value, true );
		}
		$own = preg_match( '#^https?://#i', $value ) ? self::path( $value, true ) : '';
		if ( '' !== $own ) {
			return $own; // an address on this site: kept as its path (so a loop is seen)
		}
		if ( ! preg_match( '#^https?://[^\s/?\#]+#i', $value ) || strlen( $value ) > 2000 || preg_match( '/[\x00-\x20\x7f<>"\'\\\\`]/', $value ) ) {
			return '';
		}
		$clean = esc_url_raw( $value, array( 'http', 'https' ) );

		return is_string( $clean ) ? $clean : '';
	}

	public static function find( $path ) {
		$key = self::key( $path );
		foreach ( self::all() as $item ) {
			if ( isset( $item['from'] ) && self::key( $item['from'] ) === $key ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * Adds a redirect.
	 *
	 * @throws Refusal When it is not a redirect this plugin can keep.
	 */
	public static function add( $from, $to, $code ) {
		$from_path = self::path( $from );
		if ( '' === $from_path || '/' === $from_path ) {
			throw new Refusal( 400, 'bad_request', 'from must be a path on this site such as /old-page/ (not the home page).' );
		}
		$target = self::target( $to );
		if ( '' === $target ) {
			throw new Refusal( 400, 'bad_request', 'to must be a path on this site (/new-page/) or an http(s) address.' );
		}
		if ( '/' === $target[0] && self::key( self::path( $target ) ) === self::key( $from_path ) ) {
			throw new Refusal( 400, 'bad_request', 'from and to are the same address.' );
		}
		$code = (int) $code;
		if ( ! in_array( $code, array( 301, 302 ), true ) ) {
			throw new Refusal( 400, 'bad_request', 'code must be 301 or 302.' );
		}
		$existing = self::find( $from_path );
		if ( $existing ) {
			throw new Refusal( 409, 'conflict', 'A redirect from ' . $from_path . ' is there already (' . $existing['id'] . ' to ' . $existing['to'] . '): remove it first.' );
		}
		$value = self::load();
		if ( count( $value['items'] ) >= self::MAX ) {
			throw new Refusal( 409, 'conflict', 'This site has ' . self::MAX . ' DS AXIS redirects already: remove some first.' );
		}
		$id               = 'r' . $value['next'];
		$value['next']   += 1;
		$value['items'][] = array(
			'id'       => $id,
			'from'     => $from_path,
			'to'       => $target,
			'code'     => $code,
			'hits'     => 0,
			'created'  => time(),
			'last_hit' => 0,
		);
		self::store( $value );

		return $id;
	}

	/** A slug change: a 301 from the old address to the new one (an existing rule from the old address is pointed there). */
	public static function moved( $old_path, $new_path ) {
		$old_path = self::path( $old_path );
		$new_path = self::path( $new_path );
		if ( '' === $old_path || '' === $new_path || '/' === $old_path || self::key( $old_path ) === self::key( $new_path ) ) {
			return null;
		}
		$value = self::load();
		$found = null;
		foreach ( $value['items'] as $i => $item ) {
			if ( ! is_array( $item ) || ! isset( $item['from'] ) ) {
				continue;
			}
			if ( self::key( $item['from'] ) === self::key( $new_path ) ) {
				unset( $value['items'][ $i ] ); // the new address has a page now
			} elseif ( self::key( $item['from'] ) === self::key( $old_path ) ) {
				$value['items'][ $i ]['to']   = $new_path;
				$value['items'][ $i ]['code'] = 301;
				$found                        = $item['id'];
			}
		}
		if ( null === $found ) {
			if ( count( $value['items'] ) >= self::MAX ) {
				self::store( $value );

				return null;
			}
			$found            = 'r' . $value['next'];
			$value['next']   += 1;
			$value['items'][] = array(
				'id'       => $found,
				'from'     => $old_path,
				'to'       => $new_path,
				'code'     => 301,
				'hits'     => 0,
				'created'  => time(),
				'last_hit' => 0,
			);
		}
		self::store( $value );

		return $found;
	}

	public static function remove( $id ) {
		$value = self::load();
		foreach ( $value['items'] as $i => $item ) {
			if ( is_array( $item ) && isset( $item['id'] ) && $item['id'] === $id ) {
				$removed = $item;
				unset( $value['items'][ $i ] );
				self::store( $value );

				return $removed;
			}
		}

		return null;
	}

	/** As the contract lists them. */
	public static function listed( array $item ) {
		return array(
			'id'       => (string) $item['id'],
			'from'     => (string) $item['from'],
			'to'       => (string) $item['to'],
			'code'     => (int) $item['code'],
			'hits'     => isset( $item['hits'] ) ? (int) $item['hits'] : 0,
			'created'  => Util::iso( isset( $item['created'] ) ? $item['created'] : 0 ),
			'last_hit' => Util::iso( isset( $item['last_hit'] ) ? $item['last_hit'] : 0 ),
		);
	}

	/** template_redirect (priority 1): only a 404. */
	public static function apply() {
		if ( ! is_404() ) {
			return;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared with the saved paths
		$path = wp_parse_url( (string) $uri, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			return;
		}
		$item = self::find( $path );
		if ( ! $item ) {
			return;
		}
		$to = (string) $item['to'];
		if ( '/' === $to[0] ) {
			if ( self::key( self::path( $to ) ) === self::key( $path ) ) {
				return; // never to itself
			}
			$home = wp_parse_url( home_url() );
			$to   = ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $to;
		}
		self::hit( $item['id'] );
		if ( wp_redirect( $to, (int) $item['code'], 'DS AXIS' ) ) { // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- a target DS AXIS set, which may be another site
			exit;
		}
	}

	private static function hit( $id ) {
		$value = self::load();
		foreach ( $value['items'] as $i => $item ) {
			if ( is_array( $item ) && isset( $item['id'] ) && $item['id'] === $id ) {
				$value['items'][ $i ]['hits']     = ( isset( $item['hits'] ) ? (int) $item['hits'] : 0 ) + 1;
				$value['items'][ $i ]['last_hit'] = time();
				self::store( $value );

				return;
			}
		}
	}
}
