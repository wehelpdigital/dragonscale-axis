<?php
/**
 * A post's SEO fields in whichever SEO plugin is active:
 *
 *  - Yoast SEO: post meta _yoast_wpseo_title, _yoast_wpseo_metadesc, _yoast_wpseo_focuskw,
 *    _yoast_wpseo_meta-robots-noindex ('1' noindex, '2' index, '0'/none the post type's default,
 *    option wpseo_titles "noindex-{type}"), _yoast_wpseo_canonical. Yoast rebuilds its indexable
 *    from these meta (its post meta watcher).
 *  - Rank Math: rank_math_title, rank_math_description, rank_math_focus_keyword (comma list, the
 *    first is the main one), rank_math_robots (a list such as ["noindex","nofollow"]; empty: the
 *    option rank-math-options-titles pt_{type}_custom_robots / pt_{type}_robots / robots_global),
 *    rank_math_canonical_url.
 *  - All in One SEO 4: its table {prefix}aioseo_posts (title, description, keyphrases JSON with
 *    focus.keyphrase, robots_default, robots_noindex, canonical_url), through its model
 *    AIOSEO\Plugin\Common\Models\Post when it is loaded, else the table with $wpdb; its own
 *    copies in post meta _aioseo_title / _aioseo_description are kept the same.
 *  - SEOPress: _seopress_titles_title, _seopress_titles_desc, _seopress_analysis_target_kw (comma
 *    list), _seopress_robots_index ('yes' = noindex), _seopress_robots_canonical.
 *  - none: this plugin's own _dsaxis_title / _dsaxis_description, printed in <head> by Front.
 *
 * Values are raw, as the SEO plugin keeps them (Yoast's %%title%% variables included).
 *
 * @package DSAxis\Seo
 */

namespace DSAxis\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SeoFields {

	const AIOSEO_MODEL = 'AIOSEO\\Plugin\\Common\\Models\\Post';

	/** @return array title, description, focus_keyword, noindex, canonical */
	public static function get( $post_id, $post_type = '' ) {
		$id = (int) $post_id;
		switch ( Env::seo_plugin() ) {
			case 'yoast':
				$flag = (string) get_post_meta( $id, '_yoast_wpseo_meta-robots-noindex', true );
				if ( '1' === $flag ) {
					$noindex = true;
				} elseif ( '2' === $flag ) {
					$noindex = false;
				} else {
					$titles  = get_option( 'wpseo_titles' );
					$noindex = is_array( $titles ) && ! empty( $titles[ 'noindex-' . $post_type ] );
				}

				return array(
					'title'         => self::meta( $id, '_yoast_wpseo_title' ),
					'description'   => self::meta( $id, '_yoast_wpseo_metadesc' ),
					'focus_keyword' => self::meta( $id, '_yoast_wpseo_focuskw' ),
					'noindex'       => $noindex,
					'canonical'     => self::meta( $id, '_yoast_wpseo_canonical' ),
				);

			case 'rankmath':
				$robots = get_post_meta( $id, 'rank_math_robots', true );
				if ( ! is_array( $robots ) || ! $robots ) {
					$opts   = get_option( 'rank-math-options-titles' );
					$opts   = is_array( $opts ) ? $opts : array();
					$custom = isset( $opts[ 'pt_' . $post_type . '_custom_robots' ] ) ? $opts[ 'pt_' . $post_type . '_custom_robots' ] : 'off';
					$robots = ( $custom && 'off' !== $custom && isset( $opts[ 'pt_' . $post_type . '_robots' ] ) )
						? $opts[ 'pt_' . $post_type . '_robots' ]
						: ( isset( $opts['robots_global'] ) ? $opts['robots_global'] : array() );
				}

				return array(
					'title'         => self::meta( $id, 'rank_math_title' ),
					'description'   => self::meta( $id, 'rank_math_description' ),
					'focus_keyword' => self::first( self::meta( $id, 'rank_math_focus_keyword' ) ),
					'noindex'       => is_array( $robots ) && in_array( 'noindex', $robots, true ),
					'canonical'     => self::meta( $id, 'rank_math_canonical_url' ),
				);

			case 'aioseo':
				$row     = self::aioseo_row( $id );
				$phrases = isset( $row['keyphrases'] ) ? $row['keyphrases'] : null;
				if ( is_string( $phrases ) ) {
					$phrases = json_decode( $phrases, true );
				} elseif ( is_object( $phrases ) ) {
					$phrases = json_decode( wp_json_encode( $phrases ), true );
				}
				$focus = is_array( $phrases ) && isset( $phrases['focus']['keyphrase'] ) && is_string( $phrases['focus']['keyphrase'] ) ? $phrases['focus']['keyphrase'] : '';

				return array(
					'title'         => self::clean( isset( $row['title'] ) ? $row['title'] : null ),
					'description'   => self::clean( isset( $row['description'] ) ? $row['description'] : null ),
					'focus_keyword' => self::clean( $focus ),
					// robots_default on: the post type's default, which this plugin does not read (reported as false)
					'noindex'       => empty( $row['robots_default'] ) && ! empty( $row['robots_noindex'] ),
					'canonical'     => self::clean( isset( $row['canonical_url'] ) ? $row['canonical_url'] : null ),
				);

			case 'seopress':
				return array(
					'title'         => self::meta( $id, '_seopress_titles_title' ),
					'description'   => self::meta( $id, '_seopress_titles_desc' ),
					'focus_keyword' => self::first( self::meta( $id, '_seopress_analysis_target_kw' ) ),
					'noindex'       => 'yes' === (string) get_post_meta( $id, '_seopress_robots_index', true ),
					'canonical'     => self::meta( $id, '_seopress_robots_canonical' ),
				);

			default:
				return array(
					'title'         => self::meta( $id, '_dsaxis_title' ),
					'description'   => self::meta( $id, '_dsaxis_description' ),
					'focus_keyword' => null,
					'noindex'       => false,
					'canonical'     => null,
				);
		}
	}

	/**
	 * Saves the SEO title and / or description ('' or null takes it away: the SEO plugin's default).
	 *
	 * @param int   $post_id The post.
	 * @param array $fields  title and / or description.
	 */
	public static function set( $post_id, array $fields ) {
		$id   = (int) $post_id;
		$keys = array(
			'yoast'    => array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc' ),
			'rankmath' => array( 'rank_math_title', 'rank_math_description' ),
			'seopress' => array( '_seopress_titles_title', '_seopress_titles_desc' ),
			'none'     => array( '_dsaxis_title', '_dsaxis_description' ),
		);
		$plugin = Env::seo_plugin();
		if ( 'aioseo' === $plugin ) {
			self::aioseo_set( $id, $fields );

			return;
		}
		list( $title_key, $desc_key ) = $keys[ isset( $keys[ $plugin ] ) ? $plugin : 'none' ];
		if ( array_key_exists( 'title', $fields ) ) {
			self::put( $id, $title_key, $fields['title'] );
		}
		if ( array_key_exists( 'description', $fields ) ) {
			self::put( $id, $desc_key, $fields['description'] );
		}
	}

	/* ---------- helpers ---------- */

	private static function meta( $id, $key ) {
		return self::clean( get_post_meta( $id, $key, true ) );
	}

	private static function clean( $value ) {
		return ( is_string( $value ) || is_numeric( $value ) ) && '' !== trim( (string) $value ) ? (string) $value : null;
	}

	/** The first of a comma list ("dog teeth, cat teeth" -> "dog teeth"). */
	private static function first( $list ) {
		if ( null === $list ) {
			return null;
		}
		$parts = array_values( array_filter( array_map( 'trim', explode( ',', $list ) ), 'strlen' ) );

		return $parts ? $parts[0] : null;
	}

	private static function put( $id, $key, $value ) {
		$value = null === $value ? '' : (string) $value;
		if ( '' === trim( $value ) ) {
			delete_post_meta( $id, $key );
		} else {
			update_post_meta( $id, $key, wp_slash( $value ) );
		}
	}

	/** All in One SEO's row for the post (empty when it has none). */
	private static function aioseo_row( $id ) {
		$model = self::AIOSEO_MODEL;
		if ( class_exists( $model ) && method_exists( $model, 'getPost' ) ) {
			try {
				$post = call_user_func( array( $model, 'getPost' ), $id );
				if ( is_object( $post ) ) {
					return array(
						'title'          => isset( $post->title ) ? $post->title : null,
						'description'    => isset( $post->description ) ? $post->description : null,
						'keyphrases'     => isset( $post->keyphrases ) ? $post->keyphrases : null,
						'robots_default' => isset( $post->robots_default ) ? $post->robots_default : true,
						'robots_noindex' => isset( $post->robots_noindex ) ? $post->robots_noindex : false,
						'canonical_url'  => isset( $post->canonical_url ) ? $post->canonical_url : null,
					);
				}
			} catch ( \Throwable $e ) {
				// fall through to the table
			}
		}
		global $wpdb;
		$table = $wpdb->prefix . 'aioseo_posts';
		if ( ! Util::table_exists( $table ) ) {
			return array();
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT title, description, keyphrases, robots_default, robots_noindex, canonical_url FROM `{$table}` WHERE post_id = %d LIMIT 1", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is $wpdb->prefix + a fixed name

		return is_array( $row ) ? $row : array();
	}

	/**
	 * Saves the title / description in All in One SEO: its model loads the whole row, so saving it
	 * keeps every other column; without the model, only those columns of the table are written.
	 *
	 * @throws Refusal When All in One SEO's table is missing.
	 */
	private static function aioseo_set( $id, array $fields ) {
		$values = array();
		foreach ( array( 'title', 'description' ) as $key ) {
			if ( array_key_exists( $key, $fields ) ) {
				$v              = null === $fields[ $key ] ? '' : trim( (string) $fields[ $key ] );
				$values[ $key ] = '' === $v ? null : $v;
			}
		}
		if ( ! $values ) {
			return;
		}
		$saved = false;
		$model = self::AIOSEO_MODEL;
		if ( class_exists( $model ) && method_exists( $model, 'getPost' ) ) {
			try {
				$post = call_user_func( array( $model, 'getPost' ), $id );
				if ( is_object( $post ) && method_exists( $post, 'save' ) ) {
					$post->post_id = $id;
					foreach ( $values as $key => $v ) {
						$post->$key = $v;
					}
					$post->save();
					$saved = true;
				}
			} catch ( \Throwable $e ) {
				$saved = false;
			}
		}
		if ( ! $saved ) {
			global $wpdb;
			$table = $wpdb->prefix . 'aioseo_posts';
			if ( ! Util::table_exists( $table ) ) {
				throw new Refusal( 409, 'conflict', 'All in One SEO\'s table (' . $table . ') is missing: open All in One SEO once in WordPress.' );
			}
			$now    = current_time( 'mysql' );
			$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE post_id = %d LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table name
			if ( $exists ) {
				$wpdb->update( $table, $values + array( 'updated' => $now ), array( 'post_id' => $id ) ); // $wpdb->update prepares the values
			} else {
				$wpdb->insert(
					$table,
					$values + array(
						'post_id' => $id,
						'created' => $now,
						'updated' => $now,
					)
				);
			}
		}
		// All in One SEO keeps copies of both in post meta.
		$meta = array(
			'title'       => '_aioseo_title',
			'description' => '_aioseo_description',
		);
		foreach ( $values as $key => $v ) {
			self::put( $id, $meta[ $key ], $v );
		}
		if ( function_exists( 'aioseo' ) ) {
			try {
				$aioseo = aioseo();
				if ( isset( $aioseo->meta->metaData ) && is_object( $aioseo->meta->metaData ) && method_exists( $aioseo->meta->metaData, 'bustPostCache' ) ) {
					$aioseo->meta->metaData->bustPostCache( $id );
				}
			} catch ( \Throwable $e ) {
				// its cache empties by itself
			}
		}
		clean_post_cache( $id );
	}
}
