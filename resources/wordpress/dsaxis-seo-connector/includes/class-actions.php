<?php
/**
 * The SEO Connector's actions (CONTRACT.md section 3): ping, content_list, content_get,
 * content_update, media_update, create_post, trash_post, redirects, redirect_add,
 * redirect_remove, site_health, settings_set. Each takes the call's JSON body and gives the
 * answer's data, or throws a Refusal.
 *
 * @package DSAxis\Seo
 */

namespace DSAxis\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Actions {

	/** The fields content_update changes. */
	const CHANGES = array( 'title', 'content', 'excerpt', 'seo_title', 'seo_description', 'slug' );

	/** The statuses content_list lists. */
	const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	public static function ping( array $body ) {
		return Env::info();
	}

	/* ---------- content ---------- */

	/** The public post types (pages, posts, products…), not attachments. */
	public static function types() {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );

		return array_values( array_map( 'strval', $types ) );
	}

	public static function content_list( array $body ) {
		$known = self::types();
		$types = array_key_exists( 'types', $body ) && null !== $body['types'] ? $body['types'] : array( 'page', 'post' );
		if ( ! is_array( $types ) || ! $types || count( $types ) > 20 ) {
			throw new Refusal( 400, 'bad_request', 'types must be a list of post types.' );
		}
		foreach ( $types as $type ) {
			if ( ! is_string( $type ) || ! in_array( $type, $known, true ) ) {
				throw new Refusal( 400, 'bad_request', 'Unknown post type ' . ( is_string( $type ) ? '"' . Util::cut( $type, 40 ) . '"' : '' ) . ' (this site has: ' . implode( ', ', $known ) . ').' );
			}
		}
		$statuses = array_key_exists( 'status', $body ) && null !== $body['status'] ? $body['status'] : array( 'publish' );
		if ( ! is_array( $statuses ) || ! $statuses ) {
			throw new Refusal( 400, 'bad_request', 'status must be a list of statuses.' );
		}
		foreach ( $statuses as $status ) {
			if ( ! is_string( $status ) || ! in_array( $status, self::STATUSES, true ) ) {
				throw new Refusal( 400, 'bad_request', 'status may be: ' . implode( ', ', self::STATUSES ) . '.' );
			}
		}
		list( $page, $per ) = Util::paging( $body );
		$after              = Util::parse_iso( isset( $body['modified_after'] ) ? $body['modified_after'] : null, 'modified_after' );

		$args = array(
			'post_type'              => array_values( array_unique( $types ) ),
			'post_status'            => array_values( array_unique( $statuses ) ),
			'posts_per_page'         => $per,
			'paged'                  => $page,
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'ignore_sticky_posts'    => true,
			'suppress_filters'       => true,
			'no_found_rows'          => false,
			'update_post_term_cache' => false,
		);
		if ( null !== $after ) {
			$args['date_query'] = array(
				array(
					'column'    => 'post_modified_gmt',
					'after'     => gmdate( 'Y-m-d H:i:s', $after ),
					'inclusive' => false,
				),
			);
		}
		$query = new \WP_Query( $args );
		$items = array();
		foreach ( $query->posts as $post ) {
			$items[] = self::summary( $post );
		}

		return array(
			'items'    => $items,
			'total'    => (int) $query->found_posts,
			'pages'    => (int) $query->max_num_pages,
			'page'     => $page,
			'per_page' => $per,
		);
	}

	private static function summary( $post ) {
		$seo     = SeoFields::get( $post->ID, $post->post_type );
		$images  = self::images_in( $post->post_content );
		$missing = 0;
		foreach ( $images as $img ) {
			if ( null === $img['alt'] || '' === trim( $img['alt'] ) ) {
				$missing++;
			}
		}

		return array(
			'id'                 => (int) $post->ID,
			'type'               => (string) $post->post_type,
			'status'             => (string) $post->post_status,
			'url'                => (string) get_permalink( $post ),
			'title'              => (string) $post->post_title,
			'seo_title'          => $seo['title'],
			'seo_description'    => $seo['description'],
			'modified'           => Util::iso( Util::modified_ts( $post ) ),
			'words'              => self::words( $post->post_content ),
			'images'             => count( $images ),
			'images_without_alt' => $missing,
			'noindex'            => (bool) $seo['noindex'],
		);
	}

	public static function content_get( array $body ) {
		$post   = self::find_post( $body );
		$seo    = SeoFields::get( $post->ID, $post->post_type );
		$thumb  = (int) get_post_thumbnail_id( $post );
		$images = array();
		foreach ( self::images_in( $post->post_content ) as $img ) {
			if ( $img['id'] ) {
				$img['library_alt'] = self::library_alt( $img['id'] ); // the media library's alt, not the one in this text
			}
			$images[] = $img;
		}
		$author = get_userdata( (int) $post->post_author );
		$revs   = wp_get_post_revisions( $post->ID, array( 'fields' => 'ids' ) );

		return array(
			'id'              => (int) $post->ID,
			'type'            => (string) $post->post_type,
			'status'          => (string) $post->post_status,
			'url'             => (string) get_permalink( $post ),
			'title'           => (string) $post->post_title,
			'slug'            => (string) $post->post_name,
			'content'         => (string) $post->post_content,
			'excerpt'         => (string) $post->post_excerpt,
			'seo_title'       => $seo['title'],
			'seo_description' => $seo['description'],
			'focus_keyword'   => $seo['focus_keyword'],
			'noindex'         => (bool) $seo['noindex'],
			'canonical'       => $seo['canonical'],
			'featured_image'  => $thumb > 0 ? array(
				'id'  => $thumb,
				'url' => (string) wp_get_attachment_url( $thumb ),
				'alt' => self::library_alt( $thumb ),
			) : null,
			'images'          => $images,
			'modified'        => Util::iso( Util::modified_ts( $post ) ),
			'author'          => $author ? (string) $author->display_name : null,
			'revisions'       => is_array( $revs ) ? count( $revs ) : 0,
		);
	}

	/**
	 * @throws Refusal 409 conflict when the post changed since expect_modified, or someone is editing it.
	 */
	public static function content_update( array $body ) {
		$id      = Util::need_id( $body );
		$changes = isset( $body['changes'] ) ? $body['changes'] : null;
		if ( ! is_array( $changes ) || ! $changes ) {
			throw new Refusal( 400, 'bad_request', 'changes is empty.' );
		}
		foreach ( array_keys( $changes ) as $key ) {
			if ( ! in_array( $key, self::CHANGES, true ) ) {
				throw new Refusal( 400, 'bad_request', 'changes has a field this plugin does not change: ' . Util::cut( (string) $key, 40 ) . ' (it changes ' . implode( ', ', self::CHANGES ) . ').' );
			}
		}
		$note   = Util::note( $body );
		$expect = Util::parse_iso( isset( $body['expect_modified'] ) ? $body['expect_modified'] : null, 'expect_modified' );

		$post = get_post( $id );
		if ( ! $post || ! in_array( $post->post_type, self::types(), true ) ) {
			throw new Refusal( 404, 'not_found', 'No post or page has the id ' . $id . '.' );
		}
		if ( 'trash' === $post->post_status ) {
			throw new Refusal( 403, 'not_allowed', 'The post is in the trash.' );
		}

		// Check every value before anything is saved.
		$core = array();
		$seo  = array();
		foreach ( $changes as $key => $value ) {
			if ( 'seo_title' === $key || 'seo_description' === $key ) {
				if ( null !== $value && ! is_string( $value ) ) {
					throw new Refusal( 400, 'bad_request', $key . ' must be text or null.' );
				}
				$value = null === $value ? '' : trim( sanitize_text_field( $value ) );
				if ( strlen( $value ) > ( 'seo_title' === $key ? 600 : 2000 ) ) {
					throw new Refusal( 400, 'bad_request', $key . ' is too long.' );
				}
				$seo[ 'seo_title' === $key ? 'title' : 'description' ] = $value;
				continue;
			}
			if ( ! is_string( $value ) ) {
				throw new Refusal( 400, 'bad_request', $key . ' must be text.' );
			}
			if ( 'title' === $key ) {
				if ( '' === trim( $value ) || strlen( $value ) > 1000 ) {
					throw new Refusal( 400, 'bad_request', 'title must be 1 to 1000 bytes.' );
				}
				$core['post_title'] = $value;
			} elseif ( 'content' === $key ) {
				if ( strlen( $value ) > 5242880 ) {
					throw new Refusal( 400, 'bad_request', 'content is larger than 5 MB.' );
				}
				$core['post_content'] = $value;
			} elseif ( 'excerpt' === $key ) {
				if ( strlen( $value ) > 20000 ) {
					throw new Refusal( 400, 'bad_request', 'excerpt is too long.' );
				}
				$core['post_excerpt'] = $value;
			} else {
				$slug = sanitize_title( $value );
				if ( '' === $slug || strlen( $slug ) > 200 ) {
					throw new Refusal( 400, 'bad_request', 'slug is not a slug.' );
				}
				$core['post_name'] = $slug;
			}
		}

		if ( null !== $expect && Util::modified_ts( $post ) !== $expect ) {
			throw new Refusal( 409, 'conflict', 'The post changed since DS AXIS read it (it was modified ' . Util::iso( Util::modified_ts( $post ) ) . '). Nothing was saved.' );
		}
		$editor = self::editing_now( $post->ID );
		if ( null !== $editor ) {
			throw new Refusal( 409, 'conflict', $editor . ' is editing this post in WordPress right now. Nothing was saved.' );
		}

		$fields   = array_keys( $changes );
		$before   = self::fields( $post, $fields );
		$old_path = ( isset( $core['post_name'] ) && 'publish' === $post->post_status ) ? self::path_of( $post->ID ) : '';
		$last_rev = self::latest_revision( $post->ID );

		$prev = Util::act_as( Connection::acting_user() );
		try {
			if ( $core ) {
				$core['ID'] = $post->ID;
				$saved      = wp_update_post( wp_slash( $core ), true );
				if ( is_wp_error( $saved ) ) {
					throw new Refusal( 400, 'bad_request', 'WordPress did not save it: ' . $saved->get_error_message() );
				}
				if ( ! $saved ) {
					throw new Refusal( 409, 'conflict', 'WordPress did not save it.' );
				}
			}
			if ( $seo ) {
				SeoFields::set( $post->ID, $seo );
			}
		} finally {
			Util::restore_user( $prev );
		}
		clean_post_cache( $post->ID );
		$fresh = get_post( $post->ID );
		$after = self::fields( $fresh, $fields );

		$redirect = null;
		if ( '' !== $old_path ) {
			$new_path = self::path_of( $post->ID );
			if ( '' !== $new_path && $new_path !== $old_path ) {
				$redirect = Redirects::moved( $old_path, $new_path );
			}
		}
		$rev = self::latest_revision( $post->ID );
		Log::add( 'content_update', ucfirst( $fresh->post_type ) . ' ' . $fresh->ID . ' "' . Util::cut( $fresh->post_title, 80 ) . '": ' . implode( ', ', $fields ) . ( $redirect ? ' (redirect ' . $redirect . ' from the old address)' : '' ), $note );

		return array(
			'id'          => (int) $post->ID,
			'before'      => $before,
			'after'       => $after,
			'modified'    => Util::iso( Util::modified_ts( $fresh ) ),
			'revision_id' => ( $rev > 0 && $rev !== $last_rev ) ? $rev : null,
			'redirect_id' => $redirect,
		);
	}

	/** The asked fields of a post as they are saved. */
	private static function fields( $post, array $keys ) {
		$seo = null;
		$out = array();
		foreach ( $keys as $key ) {
			if ( 'seo_title' === $key || 'seo_description' === $key ) {
				if ( null === $seo ) {
					$seo = SeoFields::get( $post->ID, $post->post_type );
				}
				$out[ $key ] = 'seo_title' === $key ? $seo['title'] : $seo['description'];
			} elseif ( 'title' === $key ) {
				$out[ $key ] = (string) $post->post_title;
			} elseif ( 'content' === $key ) {
				$out[ $key ] = (string) $post->post_content;
			} elseif ( 'excerpt' === $key ) {
				$out[ $key ] = (string) $post->post_excerpt;
			} elseif ( 'slug' === $key ) {
				$out[ $key ] = (string) $post->post_name;
			}
		}

		return $out;
	}

	/** Who holds WordPress's edit lock on the post (the editor open in the last 150 s), or null. */
	private static function editing_now( $id ) {
		$lock = get_post_meta( $id, '_edit_lock', true );
		if ( ! is_string( $lock ) || '' === $lock ) {
			return null;
		}
		$parts  = explode( ':', $lock );
		$time   = (int) $parts[0];
		$user   = isset( $parts[1] ) ? (int) $parts[1] : (int) get_post_meta( $id, '_edit_last', true );
		$window = (int) apply_filters( 'wp_check_post_lock_window', 150 );
		if ( $user <= 0 || $time <= time() - $window ) {
			return null;
		}
		$who = get_userdata( $user );

		return $who ? (string) $who->display_name : 'Someone';
	}

	private static function path_of( $id ) {
		$path = wp_parse_url( (string) get_permalink( $id ), PHP_URL_PATH );

		return is_string( $path ) ? $path : '';
	}

	private static function latest_revision( $id ) {
		$revs = wp_get_post_revisions(
			$id,
			array(
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		if ( ! is_array( $revs ) || ! $revs ) {
			return 0;
		}
		$first = reset( $revs );

		return is_object( $first ) ? (int) $first->ID : (int) $first;
	}

	/**
	 * @throws Refusal When neither an id nor a url of a post on this site is given.
	 */
	private static function find_post( array $body ) {
		if ( isset( $body['id'] ) ) {
			$id = Util::need_id( $body );
		} elseif ( isset( $body['url'] ) && is_string( $body['url'] ) ) {
			$url = esc_url_raw( trim( $body['url'] ), array( 'http', 'https' ) );
			if ( '' === $url ) {
				throw new Refusal( 400, 'bad_request', 'url is not a web address.' );
			}
			$id = (int) url_to_postid( $url );
			if ( ! $id && self::is_home_url( $url ) && 'page' === get_option( 'show_on_front' ) ) {
				$id = (int) get_option( 'page_on_front' );
			}
			if ( ! $id ) {
				throw new Refusal( 404, 'not_found', 'No post or page has that address.' );
			}
		} else {
			throw new Refusal( 400, 'bad_request', 'Give id or url.' );
		}
		$post = get_post( $id );
		if ( ! $post || ! in_array( $post->post_type, self::types(), true ) ) {
			throw new Refusal( 404, 'not_found', 'No post or page has the id ' . $id . '.' );
		}

		return $post;
	}

	private static function is_home_url( $url ) {
		$a = wp_parse_url( $url );
		$h = wp_parse_url( home_url( '/' ) );
		if ( empty( $a['host'] ) || empty( $h['host'] ) || strtolower( $a['host'] ) !== strtolower( $h['host'] ) ) {
			return false;
		}

		return trailingslashit( isset( $a['path'] ) ? $a['path'] : '/' ) === trailingslashit( isset( $h['path'] ) ? $h['path'] : '/' );
	}

	/** Words of a text without its HTML. */
	private static function words( $html ) {
		$text = wp_strip_all_tags( strip_shortcodes( (string) $html ) );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$list = preg_split( '/[\s\x{00A0}]+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );

		return is_array( $list ) ? count( $list ) : 0;
	}

	/** The <img> tags of a text: id (from wp-image-N), url, alt (null when there is none). */
	private static function images_in( $html ) {
		$out = array();
		if ( ! preg_match_all( '/<img\b[^>]*>/i', (string) $html, $m ) ) {
			return $out;
		}
		foreach ( array_slice( $m[0], 0, 300 ) as $tag ) {
			$out[] = array(
				'id'  => preg_match( '/\bwp-image-(\d+)\b/', $tag, $mm ) ? (int) $mm[1] : null,
				'url' => self::attr( $tag, 'src' ),
				'alt' => self::attr( $tag, 'alt' ),
			);
		}

		return $out;
	}

	private static function attr( $tag, $name ) {
		if ( ! preg_match( '/\s' . $name . '\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m ) ) {
			return null;
		}
		$value = '';
		foreach ( array( 2, 3, 4 ) as $i ) {
			if ( isset( $m[ $i ] ) && '' !== $m[ $i ] ) {
				$value = $m[ $i ];
			}
		}

		return html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
	}

	/** The media library's alt text of an image ('' when it has none). */
	private static function library_alt( $id ) {
		$alt = get_post_meta( (int) $id, '_wp_attachment_image_alt', true );

		return is_string( $alt ) ? $alt : '';
	}

	/* ---------- media ---------- */

	public static function media_update( array $body ) {
		$id   = Util::need_id( $body );
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			throw new Refusal( 404, 'not_found', 'No image in the media library has the id ' . $id . '.' );
		}
		if ( ! array_key_exists( 'alt', $body ) || ( null !== $body['alt'] && ! is_string( $body['alt'] ) ) ) {
			throw new Refusal( 400, 'bad_request', 'alt must be text.' );
		}
		$alt = null === $body['alt'] ? '' : trim( sanitize_text_field( $body['alt'] ) );
		if ( strlen( $alt ) > 1000 ) {
			throw new Refusal( 400, 'bad_request', 'alt is too long.' );
		}
		$title = Util::text( $body, 'title', 1000 );
		if ( null !== $title ) {
			$title = trim( sanitize_text_field( $title ) );
			if ( '' === $title ) {
				throw new Refusal( 400, 'bad_request', 'title must not be empty.' );
			}
		}
		$note   = Util::note( $body );
		$before = array( 'alt' => self::library_alt( $id ) );
		if ( null !== $title ) {
			$before['title'] = (string) $post->post_title;
		}

		$prev = Util::act_as( Connection::acting_user() );
		try {
			if ( '' === $alt ) {
				delete_post_meta( $id, '_wp_attachment_image_alt' );
			} else {
				update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $alt ) );
			}
			if ( null !== $title ) {
				$saved = wp_update_post(
					wp_slash(
						array(
							'ID'         => $id,
							'post_title' => $title,
						)
					),
					true
				);
				if ( is_wp_error( $saved ) ) {
					throw new Refusal( 400, 'bad_request', 'WordPress did not save the title: ' . $saved->get_error_message() );
				}
			}
		} finally {
			Util::restore_user( $prev );
		}
		clean_post_cache( $id );
		$after = array( 'alt' => self::library_alt( $id ) );
		if ( null !== $title ) {
			$fresh          = get_post( $id );
			$after['title'] = $fresh ? (string) $fresh->post_title : $title;
		}
		Log::add( 'media_update', 'Image ' . $id . ': alt' . ( null !== $title ? ' and title' : '' ), $note );

		return array(
			'id'     => $id,
			'before' => $before,
			'after'  => $after,
		);
	}

	/* ---------- new posts ---------- */

	public static function create_post( array $body ) {
		$type = isset( $body['type'] ) ? $body['type'] : 'post';
		if ( ! in_array( $type, array( 'post', 'page' ), true ) ) {
			throw new Refusal( 400, 'bad_request', 'type must be post or page.' );
		}
		$title = Util::text( $body, 'title', 1000, true );
		if ( '' === trim( $title ) ) {
			throw new Refusal( 400, 'bad_request', 'title is empty.' );
		}
		$content = Util::text( $body, 'content', 5242880 );
		$excerpt = Util::text( $body, 'excerpt', 20000 );
		$status  = isset( $body['status'] ) ? $body['status'] : 'draft';
		if ( ! in_array( $status, array( 'draft', 'publish' ), true ) ) {
			throw new Refusal( 400, 'bad_request', 'status must be draft or publish.' );
		}
		$slug = Util::text( $body, 'slug', 400 );
		if ( null !== $slug ) {
			$slug = sanitize_title( $slug );
			if ( '' === $slug ) {
				throw new Refusal( 400, 'bad_request', 'slug is not a slug.' );
			}
		}
		$seo = array();
		foreach ( array(
			'seo_title'       => 'title',
			'seo_description' => 'description',
		) as $key => $field ) {
			$value = Util::text( $body, $key, 2000 );
			if ( null !== $value && '' !== trim( $value ) ) {
				$seo[ $field ] = trim( sanitize_text_field( $value ) );
			}
		}
		$note = Util::note( $body );

		$author = Connection::acting_user();
		$prev   = Util::act_as( $author );
		try {
			$post = array(
				'post_type'    => $type,
				'post_title'   => $title,
				'post_content' => null === $content ? '' : $content,
				'post_excerpt' => null === $excerpt ? '' : $excerpt,
				'post_status'  => $status,
				'post_author'  => $author,
				'meta_input'   => array( '_dsaxis_created' => time() ),
			);
			if ( null !== $slug ) {
				$post['post_name'] = $slug; // WordPress makes it unique (…-2): nothing is overwritten
			}
			$id = wp_insert_post( wp_slash( $post ), true );
			if ( is_wp_error( $id ) ) {
				throw new Refusal( 400, 'bad_request', 'WordPress did not make it: ' . $id->get_error_message() );
			}
			$id = (int) $id;
			if ( $id <= 0 ) {
				throw new Refusal( 409, 'conflict', 'WordPress did not make it.' );
			}
			if ( ! get_post_meta( $id, '_dsaxis_created', true ) ) {
				update_post_meta( $id, '_dsaxis_created', time() );
			}
			if ( $seo ) {
				SeoFields::set( $id, $seo );
			}
		} finally {
			Util::restore_user( $prev );
		}
		Log::add( 'create_post', ucfirst( $type ) . ' ' . $id . ' "' . Util::cut( $title, 80 ) . '" (' . $status . ')', $note );

		return array(
			'id'     => $id,
			'url'    => (string) get_permalink( $id ),
			'status' => (string) get_post_status( $id ),
		);
	}

	public static function trash_post( array $body ) {
		$id   = Util::need_id( $body );
		$note = Util::note( $body );
		$post = get_post( $id );
		if ( ! $post ) {
			throw new Refusal( 404, 'not_found', 'No post has the id ' . $id . '.' );
		}
		if ( ! get_post_meta( $id, '_dsaxis_created', true ) ) {
			throw new Refusal( 403, 'not_allowed', 'DS AXIS did not make this post, so it does not move it to the trash.' );
		}
		if ( 'trash' !== $post->post_status ) {
			if ( defined( 'EMPTY_TRASH_DAYS' ) && ! EMPTY_TRASH_DAYS ) {
				throw new Refusal( 403, 'not_allowed', 'This site has no trash (EMPTY_TRASH_DAYS is 0): DS AXIS never deletes a post for good.' );
			}
			$prev = Util::act_as( Connection::acting_user() );
			try {
				$done = wp_trash_post( $id );
			} finally {
				Util::restore_user( $prev );
			}
			if ( ! $done ) {
				throw new Refusal( 409, 'conflict', 'WordPress did not move it to the trash.' );
			}
			Log::add( 'trash_post', ucfirst( $post->post_type ) . ' ' . $id . ' "' . Util::cut( $post->post_title, 80 ) . '" moved to the trash', $note );
		}

		return array(
			'id'     => $id,
			'status' => (string) get_post_status( $id ),
		);
	}

	/* ---------- redirects ---------- */

	public static function redirects( array $body ) {
		list( $page, $per ) = Util::paging( $body );
		$all                = Redirects::all();
		$items              = array();
		foreach ( array_slice( $all, ( $page - 1 ) * $per, $per ) as $item ) {
			$items[] = Redirects::listed( $item );
		}

		return array(
			'items' => $items,
			'total' => count( $all ),
			'pages' => (int) ceil( count( $all ) / $per ),
		);
	}

	public static function redirect_add( array $body ) {
		$from = Util::text( $body, 'from', 1000, true );
		$to   = Util::text( $body, 'to', 2000, true );
		$code = isset( $body['code'] ) ? $body['code'] : 301;
		$code = is_int( $code ) || ( is_string( $code ) && preg_match( '/^[0-9]{3}$/', $code ) ) ? (int) $code : 0;
		$id   = Redirects::add( $from, $to, $code );
		$item = Redirects::find( Redirects::path( $from ) );
		Log::add( 'redirect_add', 'Redirect ' . $id . ': ' . ( $item ? $item['from'] . ' to ' . $item['to'] . ' (' . $item['code'] . ')' : $from ), Util::note( $body ) );

		return array( 'id' => $id );
	}

	public static function redirect_remove( array $body ) {
		$id = isset( $body['id'] ) && is_string( $body['id'] ) ? $body['id'] : '';
		if ( ! preg_match( '/^r[0-9]{1,9}$/', $id ) ) {
			throw new Refusal( 400, 'bad_request', 'id must be a redirect id such as r2.' );
		}
		$removed = Redirects::remove( $id );
		if ( ! $removed ) {
			throw new Refusal( 404, 'not_found', 'No redirect has the id ' . $id . '.' );
		}
		Log::add( 'redirect_remove', 'Redirect ' . $id . ' removed (' . $removed['from'] . ' to ' . $removed['to'] . ')', Util::note( $body ) );

		return array( 'removed' => true );
	}

	/* ---------- the site ---------- */

	public static function site_health( array $body ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$updates = get_site_transient( 'update_plugins' );
		$plugins = array();
		foreach ( (array) get_plugins() as $file => $data ) {
			$plugins[] = array(
				'file'    => (string) $file,
				'name'    => isset( $data['Name'] ) ? (string) $data['Name'] : (string) $file,
				'version' => isset( $data['Version'] ) ? (string) $data['Version'] : '',
				'active'  => (bool) is_plugin_active( $file ),
				'update'  => ( is_object( $updates ) && isset( $updates->response[ $file ] ) && is_object( $updates->response[ $file ] ) && ! empty( $updates->response[ $file ]->new_version ) )
					? (string) $updates->response[ $file ]->new_version : null,
			);
			if ( count( $plugins ) >= 300 ) {
				break;
			}
		}
		$core_update = null;
		$core        = get_site_transient( 'update_core' );
		if ( is_object( $core ) && ! empty( $core->updates ) && is_array( $core->updates ) ) {
			foreach ( $core->updates as $offer ) {
				if ( is_object( $offer ) && isset( $offer->response ) && 'upgrade' === $offer->response && ! empty( $offer->current ) ) {
					$core_update = (string) $offer->current;
					break;
				}
			}
		}
		$theme  = wp_get_theme();
		$public = (bool) get_option( 'blog_public' );

		return array(
			'blog_public'                => $public,
			'robots_txt'                 => self::robots_txt(),
			'sitemap'                    => self::sitemap(),
			'theme'                      => array(
				'name'    => (string) $theme->get( 'Name' ),
				'version' => (string) $theme->get( 'Version' ),
			),
			'plugins'                    => $plugins,
			'core_update'                => $core_update,
			'https'                      => Env::https(),
			'permalinks'                 => (string) get_option( 'permalink_structure' ),
			'search_engines_discouraged' => ! $public,
			'snippet'                    => null !== Snippet::get(),
			'seo_plugin'                 => Env::seo_plugin(),
		);
	}

	/** The robots.txt visitors get: the file when there is one, else what WordPress writes (without sending it). */
	private static function robots_txt() {
		$file = ABSPATH . 'robots.txt';
		if ( is_readable( $file ) ) {
			$text = file_get_contents( $file, false, null, 0, 20000 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file

			return is_string( $text ) ? $text : '';
		}
		ob_start();
		do_action( 'do_robotstxt' );
		$before = (string) ob_get_clean();
		$site   = wp_parse_url( site_url() );
		$path   = ! empty( $site['path'] ) ? $site['path'] : '';
		$output = "User-agent: *\nDisallow: $path/wp-admin/\nAllow: $path/wp-admin/admin-ajax.php\n";

		return Util::cut( $before . (string) apply_filters( 'robots_txt', $output, get_option( 'blog_public' ) ), 20000 );
	}

	private static function sitemap() {
		switch ( Env::seo_plugin() ) {
			case 'yoast':
			case 'rankmath':
				return home_url( '/sitemap_index.xml' );
			case 'aioseo':
				return home_url( '/sitemap.xml' );
			case 'seopress':
				return home_url( '/sitemaps.xml' );
		}
		if ( function_exists( 'get_sitemap_url' ) ) {
			$url = get_sitemap_url( 'index' );
			if ( $url ) {
				return (string) $url;
			}
		}

		return null;
	}

	public static function settings_set( array $body ) {
		if ( ! array_key_exists( 'snippet', $body ) ) {
			throw new Refusal( 400, 'bad_request', 'snippet is missing (null takes it away).' );
		}
		$note = Util::note( $body );
		if ( null === $body['snippet'] || '' === $body['snippet'] ) {
			Snippet::clear();
			Log::add( 'settings_set', 'Visitor snippet taken away', $note );

			return array( 'saved' => true );
		}
		if ( ! is_string( $body['snippet'] ) ) {
			throw new Refusal( 400, 'bad_request', 'snippet must be a script tag or null.' );
		}
		$conn   = Connection::get();
		$parsed = Snippet::parse( $body['snippet'], $conn ? $conn['axis'] : '' );
		if ( is_wp_error( $parsed ) ) {
			throw new Refusal( 400, 'bad_request', $parsed->get_error_message() );
		}
		Snippet::save( $parsed );
		Log::add( 'settings_set', 'Visitor snippet saved (' . $parsed['src'] . ')', $note );

		return array( 'saved' => true );
	}
}
