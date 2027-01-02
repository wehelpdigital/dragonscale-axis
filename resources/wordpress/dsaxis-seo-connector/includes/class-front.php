<?php
/**
 * What visitors get: DS AXIS's redirects on a 404, this plugin's own SEO title and description
 * when no SEO plugin is active, and DS AXIS's visitor snippet in the footer of public pages
 * (never for someone who can edit posts).
 *
 * @package DSAxis\Seo
 */

namespace DSAxis\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Front {

	public static function init() {
		add_action( 'template_redirect', array( __NAMESPACE__ . '\\Redirects', 'apply' ), 1 );
		add_filter( 'pre_get_document_title', array( __CLASS__, 'title' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'description' ), 1 );
		add_action( 'wp_footer', array( __CLASS__, 'snippet' ), 20 );
	}

	/** This plugin's own SEO field of the page shown, when no SEO plugin is active. */
	private static function own( $key ) {
		if ( 'none' !== Env::seo_plugin() || ! is_singular() ) {
			return '';
		}
		$value = get_post_meta( (int) get_queried_object_id(), $key, true );

		return is_string( $value ) ? trim( $value ) : '';
	}

	/** pre_get_document_title: WordPress prints this as it is, so it is escaped here. */
	public static function title( $title ) {
		$own = self::own( '_dsaxis_title' );

		return '' !== $own ? esc_html( $own ) : $title;
	}

	public static function description() {
		$own = self::own( '_dsaxis_description' );
		if ( '' !== $own ) {
			echo '<meta name="description" content="' . esc_attr( $own ) . '" />' . "\n";
		}
	}

	public static function snippet() {
		if ( is_admin() || is_feed() || is_embed() || is_preview() || is_customize_preview() ) {
			return;
		}
		if ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
			return;
		}
		$snippet = Snippet::get();
		if ( $snippet ) {
			echo Snippet::tag( $snippet ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in Snippet::tag()
		}
	}
}
