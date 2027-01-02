<?php
/**
 * What DS AXIS did on this site: the last 200 changes (time, action, what, DS AXIS's note),
 * newest first, shown on the settings page.
 *
 * @package DSAxis\Course
 */

namespace DSAxis\Course;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Log {

	const MAX = 200;

	public static function option() {
		return Plugin::PREFIX . '_log';
	}

	public static function add( $action, $what, $note = '' ) {
		$items = self::all();
		array_unshift(
			$items,
			array(
				't'      => time(),
				'action' => Util::cut( preg_replace( '/[^a-z_]/', '', (string) $action ), 40 ),
				'what'   => Util::cut( sanitize_text_field( (string) $what ), 300 ),
				'note'   => Util::cut( sanitize_text_field( (string) $note ), 500 ),
			)
		);
		update_option( self::option(), array_slice( $items, 0, self::MAX ), false );
	}

	/** Newest first. */
	public static function all() {
		$items = get_option( self::option() );

		return is_array( $items ) ? array_values( array_filter( $items, 'is_array' ) ) : array();
	}
}
