<?php
/**
 * What this site is (ping's data, CONTRACT.md section 3, also the hello's body): WordPress, PHP,
 * the addresses, the SEO plugin in use, LearnDash and the Keap bridge (WP Fusion or Memberium).
 *
 * @package DSAxis\Course
 */

namespace DSAxis\Course;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Env {

	public static function info() {
		return array(
			'plugin'      => Plugin::KIND,
			'version'     => Plugin::VERSION,
			'wp'          => (string) get_bloginfo( 'version' ),
			'php'         => PHP_VERSION,
			'name'        => (string) get_bloginfo( 'name' ),
			'home'        => (string) home_url(),
			'siteurl'     => (string) site_url(),
			'timezone'    => (string) wp_timezone_string(),
			'permalinks'  => (string) get_option( 'permalink_structure' ),
			'https'       => self::https(),
			'multisite'   => (bool) is_multisite(),
			'seo_plugin'  => self::seo_plugin(),
			'learndash'   => defined( 'LEARNDASH_VERSION' ) ? (string) constant( 'LEARNDASH_VERSION' ) : null,
			'keap_bridge' => self::keap_bridge(),
			'time'        => Util::iso( time() ),
		);
	}

	public static function https() {
		return 'https' === strtolower( (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) );
	}

	/** yoast | rankmath | aioseo | seopress | none (the first active one, in that order). */
	public static function seo_plugin() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			$found = 'yoast';
		} elseif ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath', false ) ) {
			$found = 'rankmath';
		} elseif ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) ) {
			$found = 'aioseo';
		} elseif ( defined( 'SEOPRESS_VERSION' ) ) {
			$found = 'seopress';
		} else {
			$found = 'none';
		}

		return $found;
	}

	/** wpfusion | memberium | none. */
	public static function keap_bridge() {
		if ( function_exists( 'wp_fusion' ) && is_object( wp_fusion() ) ) {
			return 'wpfusion';
		}
		if ( defined( 'MEMBERIUM_VERSION' ) || function_exists( 'memb_getContactIdByUserId' ) || function_exists( 'memb_hasAnyTags' ) ) {
			return 'memberium';
		}

		return 'none';
	}
}
