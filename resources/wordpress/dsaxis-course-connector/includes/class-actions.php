<?php
/**
 * The Course Connector's actions (CONTRACT.md section 3): ping, user_lookup, courses,
 * password_link, enroll, unenroll, sync_tags. Each takes the call's JSON body and gives the
 * answer's data, or throws a Refusal.
 *
 * @package DSAxis\Course
 */

namespace DSAxis\Course;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Actions {

	public static function ping( array $body ) {
		return Env::info();
	}

	/** The user with the body's email, or null. */
	private static function user( array $body ) {
		$user = get_user_by( 'email', Util::email( $body ) );

		return ( $user && isset( $user->ID ) ) ? $user : null;
	}

	/**
	 * @throws Refusal 404 not_found when no user has the email.
	 */
	private static function need_user( array $body ) {
		$user = self::user( $body );
		if ( ! $user ) {
			throw new Refusal( 404, 'not_found', 'No user has that email address.' );
		}

		return $user;
	}

	/**
	 * @throws Refusal When the course id is missing or not a course.
	 */
	private static function need_course( array $body ) {
		$cid    = Util::need_id( $body, 'course_id' );
		$course = Ld::course( $cid );
		if ( ! $course ) {
			throw new Refusal( 404, 'not_found', 'No LearnDash course has the id ' . $cid . '.' );
		}

		return $course;
	}

	private static function user_data( $user ) {
		$last = (int) get_user_meta( $user->ID, '_dsaxis_last_login', true );
		if ( $last <= 0 ) {
			$ld   = get_user_meta( $user->ID, 'learndash-last-login', true ); // LearnDash's own, when it keeps one
			$last = is_numeric( $ld ) ? (int) $ld : 0;
		}
		$last = (int) apply_filters( 'dsaxis_course_last_login', $last, (int) $user->ID );

		return array(
			'id'         => (int) $user->ID,
			'login'      => (string) $user->user_login,
			'email'      => (string) $user->user_email,
			'name'       => (string) $user->display_name,
			'registered' => Util::iso_gmt( $user->user_registered ),
			'last_login' => Util::iso( $last ),
			'roles'      => array_values( array_map( 'strval', (array) $user->roles ) ),
		);
	}

	public static function user_lookup( array $body ) {
		$user = self::user( $body );
		if ( ! $user ) {
			return array( 'found' => false );
		}

		return array(
			'found'   => true,
			'user'    => self::user_data( $user ),
			'keap'    => Keap::info( $user->ID ),
			'courses' => Ld::for_user( $user->ID ),
			'groups'  => Ld::groups( $user->ID ),
		);
	}

	public static function courses( array $body ) {
		list( $page, $per )           = Util::paging( $body );
		list( $ids, $total, $pages ) = Ld::course_ids( $page, $per );
		$items                        = array();
		foreach ( $ids as $cid ) {
			$course = Ld::course( $cid );
			if ( ! $course ) {
				continue;
			}
			$items[] = array(
				'id'                    => (int) $course->ID,
				'title'                 => (string) $course->post_title,
				'url'                   => (string) get_permalink( $course ),
				'status'                => (string) $course->post_status,
				'price_type'            => Ld::price_type( $course->ID ),
				'steps_total'           => Ld::steps_total( $course->ID ),
				'tags_needed'           => Keap::tags_needed( $course->ID ),
				'tags_applied_on_enrol' => Keap::tags_on_enrol( $course->ID ),
			);
		}

		return array(
			'items' => $items,
			'total' => $total,
			'pages' => $pages,
		);
	}

	/**
	 * A password reset link for a learner (never for an account that can edit the site).
	 *
	 * @throws Refusal not_found / not_allowed.
	 */
	public static function password_link( array $body ) {
		$user = self::need_user( $body );
		if ( user_can( $user, 'edit_posts' ) || user_can( $user, 'manage_options' ) || ( is_multisite() && is_super_admin( $user->ID ) ) ) {
			throw new Refusal( 403, 'not_allowed', 'This account can edit the site, so DS AXIS does not make a password link for it: send the reset from WordPress itself.' );
		}
		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			throw new Refusal( 403, 'not_allowed', 'WordPress did not make a reset key: ' . $key->get_error_message() );
		}
		$url   = network_site_url( 'wp-login.php?action=rp&key=' . rawurlencode( (string) $key ) . '&login=' . rawurlencode( $user->user_login ), 'login' );
		$hours = (int) round( (int) apply_filters( 'password_reset_expiration', DAY_IN_SECONDS ) / HOUR_IN_SECONDS );
		Log::add( 'password_link', 'Password link made for ' . $user->user_email . ' (user ' . $user->ID . ')', Util::note( $body ) );

		return array(
			'url'           => $url,
			'expires_hours' => max( 1, $hours ),
		);
	}

	public static function enroll( array $body ) {
		$user   = self::need_user( $body );
		$course = self::need_course( $body );
		$note   = Util::note( $body );
		if ( ! Ld::active() ) {
			throw new Refusal( 403, 'not_allowed', 'LearnDash is not active on this site.' );
		}
		$what = $user->user_email . ' (user ' . $user->ID . ') in course ' . $course->ID . ' "' . Util::cut( $course->post_title, 80 ) . '"';
		if ( Ld::enrolled( $user->ID, $course->ID ) ) {
			Log::add( 'enroll', 'Enrolled already: ' . $what, $note );

			return array(
				'enrolled' => true,
				'already'  => true,
			);
		}
		Ld::update_access( $user->ID, $course->ID, false );
		$now = Ld::enrolled( $user->ID, $course->ID ) || Ld::has_access( $user->ID, $course->ID );
		Log::add( 'enroll', ( $now ? 'Enrolled ' : 'LearnDash did not enrol ' ) . $what, $note );
		if ( ! $now ) {
			throw new Refusal( 409, 'conflict', 'LearnDash did not give the access (another plugin may have stopped it).' );
		}

		return array(
			'enrolled' => true,
			'already'  => false,
		);
	}

	public static function unenroll( array $body ) {
		$user   = self::need_user( $body );
		$course = self::need_course( $body );
		$note   = Util::note( $body );
		if ( ! Ld::active() ) {
			throw new Refusal( 403, 'not_allowed', 'LearnDash is not active on this site.' );
		}
		$was = Ld::enrolled( $user->ID, $course->ID );
		Ld::update_access( $user->ID, $course->ID, true );
		$still = Ld::has_access( $user->ID, $course->ID );
		Log::add( 'unenroll', 'Unenrolled ' . $user->user_email . ' (user ' . $user->ID . ') from course ' . $course->ID . ' "' . Util::cut( $course->post_title, 80 ) . '"' . ( $still ? ' (still has access through a group, an open course or a tag)' : '' ), $note );

		return array(
			'removed'          => true,
			'was_enrolled'     => $was,
			'still_has_access' => $still,
		);
	}

	/** Loads the user's tags from Keap again (WP Fusion / Memberium), so access follows a tag DS AXIS just applied. */
	public static function sync_tags( array $body ) {
		$user = self::need_user( $body );
		$keap = Keap::info( $user->ID, true );
		if ( null !== $keap['tags'] ) {
			Log::add( 'sync_tags', 'Tags loaded from Keap again for ' . $user->user_email . ' (user ' . $user->ID . '): ' . count( $keap['tags'] ) . ' tags', Util::note( $body ) );
		}

		return array(
			'tags'       => $keap['tags'],
			'bridge'     => $keap['bridge'],
			'contact_id' => $keap['contact_id'],
			'courses'    => Ld::for_user( $user->ID ),
		);
	}
}
