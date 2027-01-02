<?php
/**
 * What the Keap bridge (WP Fusion or Memberium) knows: a user's Keap contact id and tags, and the
 * tags a course needs or applies. Every call is made only when the function or method exists;
 * without a bridge the answers are nulls and empty lists ("bridge": "none").
 *
 * WP Fusion (documented):
 *  wp_fusion()->user->get_contact_id( $user_id )              contact id or false
 *  wp_fusion()->user->get_tags( $user_id [, true] )           tag ids; true loads them from Keap again
 *  wp_fusion()->settings->get_available_tags_flat()           id => name
 *  wpf_get_tag_label( $id )                                   a tag's name
 *  post meta "wpf-settings" (lock_content, allow_tags)        a course restricted to tags
 * WP Fusion's LearnDash settings (from WP Fusion's LearnDash integration, not in its public docs):
 *  post meta "wpf-settings-learndash" (tag_link: the linked tag that enrols; apply_tags_enrolled)
 * Memberium (its PHP functions are not in public docs; used only when they exist):
 *  memb_getContactIdByUserId( $user_id ), memb_getContactField( 'Groups', false, $contact_id ),
 *  memb_syncContact( $contact_id, true ), post meta _is4wp_access_tags.
 * The filters dsaxis_course_memberium_tags and dsaxis_course_tags_needed let a site correct them.
 *
 * @package DSAxis\Course
 */

namespace DSAxis\Course;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Keap {

	/** @var array|null WP Fusion's tag id => name. */
	private static $labels = null;

	public static function bridge() {
		return Env::keap_bridge();
	}

	private static function call( $callable, array $args, $default ) {
		if ( ! is_callable( $callable ) ) {
			return $default;
		}
		try {
			$value = call_user_func_array( $callable, $args );
		} catch ( \Throwable $e ) {
			return $default;
		}

		return null === $value ? $default : $value;
	}

	/** WP Fusion's user object, or null. */
	private static function wpf_user() {
		if ( ! function_exists( 'wp_fusion' ) ) {
			return null;
		}
		$wpf = wp_fusion();

		return ( is_object( $wpf ) && isset( $wpf->user ) && is_object( $wpf->user ) ) ? $wpf->user : null;
	}

	/**
	 * The user's Keap contact and tags.
	 *
	 * @param int  $uid    The user.
	 * @param bool $reload Load the tags from Keap again (sync_tags).
	 * @return array bridge, contact_id (string|null), tags (list of id + name, or null when they cannot be read)
	 */
	public static function info( $uid, $reload = false ) {
		$uid    = (int) $uid;
		$bridge = self::bridge();
		$out    = array(
			'bridge'     => $bridge,
			'contact_id' => null,
			'tags'       => $reload ? null : array(),
		);
		if ( 'wpfusion' === $bridge ) {
			$user = self::wpf_user();
			if ( $user ) {
				$contact           = self::call( array( $user, 'get_contact_id' ), array( $uid ), false );
				$out['contact_id'] = ( is_scalar( $contact ) && '' !== (string) $contact && false !== $contact ) ? (string) $contact : null;
				$tags              = self::call( array( $user, 'get_tags' ), $reload ? array( $uid, true ) : array( $uid ), array() );
				$out['tags']       = self::named( is_array( $tags ) ? $tags : array() );
				if ( $reload && null === $out['contact_id'] ) {
					// get_tags( …, true ) looks the contact up again
					$contact           = self::call( array( $user, 'get_contact_id' ), array( $uid ), false );
					$out['contact_id'] = ( is_scalar( $contact ) && '' !== (string) $contact && false !== $contact ) ? (string) $contact : null;
				}
			}
		} elseif ( 'memberium' === $bridge ) {
			$contact           = self::call( 'memb_getContactIdByUserId', array( $uid ), 0 );
			$out['contact_id'] = ( is_scalar( $contact ) && (int) $contact > 0 ) ? (string) (int) $contact : null;
			if ( null !== $out['contact_id'] ) {
				if ( $reload ) {
					if ( function_exists( 'memb_syncContact' ) ) {
						self::call( 'memb_syncContact', array( (int) $out['contact_id'], true ), null );
						$tags        = self::memberium_tags( $uid, (int) $out['contact_id'] );
						$out['tags'] = null === $tags ? null : self::named( $tags );
					}
				} else {
					$tags        = self::memberium_tags( $uid, (int) $out['contact_id'] );
					$out['tags'] = null === $tags ? array() : self::named( $tags );
				}
			}
		}

		return $out;
	}

	/** Memberium's tag ids of a contact (Keap's "Groups" field), or null when they cannot be read. */
	private static function memberium_tags( $uid, $contact ) {
		$tags = apply_filters( 'dsaxis_course_memberium_tags', null, $uid, $contact );
		if ( null === $tags && function_exists( 'memb_getContactField' ) ) {
			$tags = self::call( 'memb_getContactField', array( 'Groups', false, $contact ), null );
		}
		if ( null === $tags || false === $tags ) {
			return null;
		}

		return is_array( $tags ) ? $tags : explode( ',', (string) $tags );
	}

	/** Tag ids as [{"id":"101","name":"Canine Course"}] (name null when the bridge does not say). */
	private static function named( array $ids ) {
		$out = array();
		foreach ( self::ids( $ids ) as $id ) {
			$out[] = array(
				'id'   => $id,
				'name' => self::label( $id ),
			);
		}

		return $out;
	}

	private static function label( $id ) {
		if ( 'wpfusion' !== self::bridge() ) {
			return null;
		}
		if ( null === self::$labels ) {
			self::$labels = array();
			$wpf          = function_exists( 'wp_fusion' ) ? wp_fusion() : null;
			if ( is_object( $wpf ) && isset( $wpf->settings ) && is_object( $wpf->settings ) ) {
				$flat         = self::call( array( $wpf->settings, 'get_available_tags_flat' ), array( true, false ), array() );
				self::$labels = is_array( $flat ) ? $flat : array();
			}
		}
		if ( isset( self::$labels[ $id ] ) && is_scalar( self::$labels[ $id ] ) ) {
			return (string) self::$labels[ $id ];
		}
		$label = self::call( 'wpf_get_tag_label', array( $id ), false );

		return ( is_string( $label ) && '' !== $label ) ? $label : null;
	}

	/** A list of tag ids as unique strings. */
	private static function ids( $list ) {
		$out = array();
		foreach ( (array) $list as $id ) {
			if ( ! is_scalar( $id ) ) {
				continue;
			}
			$id = trim( (string) $id );
			if ( '' !== $id && strlen( $id ) <= 64 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}

		return $out;
	}

	private static function meta( $cid, $key ) {
		$value = get_post_meta( (int) $cid, $key, true );

		return is_array( $value ) ? $value : array();
	}

	/** The tags that give access to the course: WP Fusion's required tags (when the course is locked) and its linked tag. */
	public static function tags_needed( $cid ) {
		$bridge = self::bridge();
		$need   = array();
		if ( 'wpfusion' === $bridge ) {
			$access = self::meta( $cid, 'wpf-settings' );
			$wpf    = function_exists( 'wp_fusion' ) ? wp_fusion() : null;
			if ( is_object( $wpf ) && isset( $wpf->access ) && is_object( $wpf->access ) && method_exists( $wpf->access, 'get_post_access_meta' ) ) {
				$parsed = self::call( array( $wpf->access, 'get_post_access_meta' ), array( (int) $cid ), array() );
				$access = is_array( $parsed ) ? $parsed : $access;
			}
			if ( ! empty( $access['lock_content'] ) && ! empty( $access['allow_tags'] ) ) {
				$need = array_merge( $need, (array) $access['allow_tags'] );
			}
			foreach ( array( self::meta( $cid, 'wpf-settings-learndash' ), self::meta( $cid, 'wpf-settings' ) ) as $ld ) {
				if ( ! empty( $ld['tag_link'] ) ) {
					$need = array_merge( $need, (array) $ld['tag_link'] );
				}
			}
		} elseif ( 'memberium' === $bridge ) {
			$raw = get_post_meta( (int) $cid, '_is4wp_access_tags', true );
			if ( is_string( $raw ) && '' !== $raw ) {
				$need = explode( ',', $raw );
			} elseif ( is_array( $raw ) ) {
				$need = $raw;
			}
		}

		return self::ids( apply_filters( 'dsaxis_course_tags_needed', self::ids( $need ), (int) $cid, $bridge ) );
	}

	/** The tags WP Fusion applies when someone is enrolled (apply_tags_enrolled, and the linked tag). */
	public static function tags_on_enrol( $cid ) {
		if ( 'wpfusion' !== self::bridge() ) {
			return array();
		}
		$tags = array();
		foreach ( array( self::meta( $cid, 'wpf-settings-learndash' ), self::meta( $cid, 'wpf-settings' ) ) as $ld ) {
			foreach ( array( 'apply_tags_enrolled', 'tag_link' ) as $key ) {
				if ( ! empty( $ld[ $key ] ) ) {
					$tags = array_merge( $tags, (array) $ld[ $key ] );
				}
			}
		}

		return self::ids( $tags );
	}
}
