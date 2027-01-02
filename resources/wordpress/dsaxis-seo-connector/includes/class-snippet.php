<?php
/**
 * DS AXIS's visitor behaviour snippet (settings_set, and the hello's answer): only one
 * <script src="…"></script> tag, nothing inside it, its src on the DS AXIS address, and only the
 * attributes src, async, defer, id, crossorigin and data-*. It is kept parsed (never as the raw
 * text) and written out again escaped.
 *
 * @package DSAxis\Seo
 */

namespace DSAxis\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Snippet {

	const OPTION = 'dsaxis_seo_snippet';

	/**
	 * @param string $html The tag DS AXIS sent.
	 * @param string $axis The DS AXIS address of the connection code.
	 * @return array|\WP_Error src, attrs
	 */
	public static function parse( $html, $axis ) {
		$html = trim( (string) $html );
		if ( strlen( $html ) > 2000 ) {
			return new \WP_Error( 'dsaxis_snippet', 'The snippet is too long.' );
		}
		if ( ! preg_match( '#^<script\b([^<>]*)>\s*</script\s*>$#i', $html, $m ) ) {
			return new \WP_Error( 'dsaxis_snippet', 'Only one <script src="…"></script> tag with nothing inside it is accepted.' );
		}
		$rest = preg_replace_callback(
			'/\s+([a-zA-Z][a-zA-Z0-9_:\-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/',
			function () {
				return '';
			},
			$m[1]
		);
		if ( '' !== trim( (string) $rest ) ) {
			return new \WP_Error( 'dsaxis_snippet', 'The script tag could not be read.' );
		}
		preg_match_all( '/\s+([a-zA-Z][a-zA-Z0-9_:\-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/', $m[1], $all, PREG_SET_ORDER );
		$src   = '';
		$attrs = array();
		foreach ( $all as $a ) {
			$name  = strtolower( $a[1] );
			$value = '';
			foreach ( array( 2, 3, 4 ) as $i ) {
				if ( isset( $a[ $i ] ) && '' !== $a[ $i ] ) {
					$value = $a[ $i ];
				}
			}
			$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( 'src' === $name ) {
				$src = trim( $value );
			} elseif ( in_array( $name, array( 'async', 'defer' ), true ) ) {
				$attrs[ $name ] = true;
			} elseif ( 'crossorigin' === $name && in_array( $value, array( '', 'anonymous' ), true ) ) {
				$attrs[ $name ] = 'anonymous';
			} elseif ( ( 'id' === $name || preg_match( '/^data-[a-z0-9\-]{1,40}$/', $name ) ) && preg_match( '/^[A-Za-z0-9_.:\/@\-]{0,200}$/', $value ) ) {
				$attrs[ $name ] = $value;
			} else {
				return new \WP_Error( 'dsaxis_snippet', 'The script tag has an attribute that is not accepted: ' . $name . '.' );
			}
		}
		if ( '' === $src ) {
			return new \WP_Error( 'dsaxis_snippet', 'The script tag has no src.' );
		}
		$want = wp_parse_url( (string) $axis );
		$got  = wp_parse_url( $src );
		$port = function ( $parts ) {
			return isset( $parts['port'] ) ? (int) $parts['port'] : ( ( isset( $parts['scheme'] ) && 'http' === strtolower( $parts['scheme'] ) ) ? 80 : 443 );
		};
		if ( ! is_array( $want ) || ! is_array( $got ) || empty( $want['host'] ) || empty( $got['host'] ) || empty( $got['scheme'] )
			|| strtolower( $got['host'] ) !== strtolower( $want['host'] ) || $port( $got ) !== $port( $want )
			|| ! in_array( strtolower( $got['scheme'] ), array( 'http', 'https' ), true )
			|| ( 'https' === strtolower( (string) $want['scheme'] ) && 'https' !== strtolower( $got['scheme'] ) ) ) {
			return new \WP_Error( 'dsaxis_snippet', 'The script must come from the DS AXIS address (' . $axis . ').' );
		}
		$clean = esc_url_raw( $src, array( 'http', 'https' ) );
		if ( '' === $clean ) {
			return new \WP_Error( 'dsaxis_snippet', 'The script address is not a web address.' );
		}

		return array(
			'src'   => $clean,
			'attrs' => $attrs,
		);
	}

	public static function save( array $snippet ) {
		update_option( self::OPTION, $snippet, false );
	}

	public static function clear() {
		delete_option( self::OPTION );
	}

	/** The saved snippet (src, attrs), or null. */
	public static function get() {
		$s = get_option( self::OPTION );

		return is_array( $s ) && ! empty( $s['src'] ) && is_string( $s['src'] ) ? array(
			'src'   => $s['src'],
			'attrs' => isset( $s['attrs'] ) && is_array( $s['attrs'] ) ? $s['attrs'] : array(),
		) : null;
	}

	/** The tag, written out again with every value escaped. */
	public static function tag( array $snippet ) {
		$html = '<script src="' . esc_url( $snippet['src'] ) . '"';
		foreach ( $snippet['attrs'] as $name => $value ) {
			$name = strtolower( (string) $name );
			if ( ! preg_match( '/^(async|defer|id|crossorigin|data-[a-z0-9\-]{1,40})$/', $name ) ) {
				continue;
			}
			$html .= true === $value ? ' ' . $name : ' ' . $name . '="' . esc_attr( (string) $value ) . '"';
		}

		return $html . '></script>';
	}

	/** The hello's answer: {"snippet": "<script …>" or null}; a missing key changes nothing. */
	public static function from_hello( array $data, $axis ) {
		if ( ! array_key_exists( 'snippet', $data ) ) {
			return '';
		}
		if ( null === $data['snippet'] || '' === $data['snippet'] ) {
			$had = null !== self::get();
			self::clear();

			return $had ? 'visitor snippet taken away' : '';
		}
		$parsed = is_string( $data['snippet'] ) ? self::parse( $data['snippet'], $axis ) : new \WP_Error( 'dsaxis_snippet', 'not text' );
		if ( is_wp_error( $parsed ) ) {
			return 'its visitor snippet was refused: ' . $parsed->get_error_message();
		}
		self::save( $parsed );

		return 'visitor snippet saved';
	}
}
