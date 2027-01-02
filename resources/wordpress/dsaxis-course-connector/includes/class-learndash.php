<?php
/**
 * What LearnDash knows about a course and a learner. Every LearnDash function is called only when
 * it exists (and a failing one gives the empty answer), so without LearnDash the answers are
 * empty lists and nulls:
 *
 *  sfwd_lms_has_access( $course_id, $user_id )                  can the user open the course
 *  ld_course_access_from( $course_id, $user_id )                when their access started (timestamp)
 *  learndash_course_progress( array( user_id, course_id, array => true ) )  completed / total / percentage
 *  learndash_course_completed( $user_id, $course_id )           bool
 *  learndash_user_get_course_completed_date( $user_id, $course_id )  timestamp, 0 when not completed
 *  learndash_course_status( $course_id, $user_id, true )        the status slug
 *  learndash_get_course_steps_count( $course_id )               int
 *  learndash_get_users_group_ids( $user_id, true )              the user's groups
 *  learndash_user_get_enrolled_courses( $user_id, array(), true )  the courses they are enrolled in
 *  learndash_get_setting( $course_id, 'course_price_type' )     open | free | paynow | subscribe | closed
 *  ld_update_course_access( $user_id, $course_id, $remove )     enrol / unenrol
 *
 * The last activity is read from LearnDash's user activity table (activity_updated).
 *
 * @package DSAxis\Course
 */

namespace DSAxis\Course;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Ld {

	const COURSE = 'sfwd-courses';

	public static function active() {
		return defined( 'LEARNDASH_VERSION' ) || function_exists( 'sfwd_lms_has_access' );
	}

	/** Calls a LearnDash function when it exists; $default when it does not, fails or gives null. */
	private static function call( $fn, array $args, $default ) {
		if ( ! function_exists( $fn ) ) {
			return $default;
		}
		try {
			$value = call_user_func_array( $fn, $args );
		} catch ( \Throwable $e ) {
			return $default;
		}

		return null === $value ? $default : $value;
	}

	/** A course learners can open (published or private), or null. */
	public static function course( $id ) {
		$post = get_post( (int) $id );

		return ( $post && self::COURSE === $post->post_type && in_array( $post->post_status, array( 'publish', 'private' ), true ) ) ? $post : null;
	}

	/** @return array ids, total, pages */
	public static function course_ids( $page = 1, $per = 100 ) {
		$query = new \WP_Query(
			array(
				'post_type'        => self::COURSE,
				'post_status'      => array( 'publish', 'private' ),
				'posts_per_page'   => (int) $per,
				'paged'            => (int) $page,
				'orderby'          => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
				'fields'           => 'ids',
				'suppress_filters' => true,
				'no_found_rows'    => false,
			)
		);

		return array( array_map( 'intval', (array) $query->posts ), (int) $query->found_posts, (int) $query->max_num_pages );
	}

	/** Every course (the first 100, and any other one the user is enrolled in) as the user sees it; their courses first. */
	public static function for_user( $uid ) {
		$uid = (int) $uid;
		list( $ids ) = self::course_ids( 1, 100 );
		$enrolled = self::call( 'learndash_user_get_enrolled_courses', array( $uid, array(), true ), array() );
		foreach ( (array) $enrolled as $cid ) {
			$cid = (int) $cid;
			if ( $cid > 0 && ! in_array( $cid, $ids, true ) ) {
				$ids[] = $cid;
			}
		}
		$activity = self::last_activity( $uid );
		$mine     = array();
		$others   = array();
		foreach ( $ids as $cid ) {
			$course = self::course( $cid );
			if ( ! $course ) {
				continue;
			}
			$row = self::row( $course, $uid, isset( $activity[ $cid ] ) ? $activity[ $cid ] : 0 );
			if ( $row['access'] || $row['steps_done'] > 0 || null !== $row['completed_at'] ) {
				$mine[] = $row;
			} else {
				$others[] = $row;
			}
		}

		// At most 100 (the contract's limit), never leaving out one the user has.
		return array_merge( $mine, array_slice( $others, 0, max( 0, 100 - count( $mine ) ) ) );
	}

	/** One course as the user sees it (CONTRACT.md user_lookup "courses"). */
	public static function row( $course, $uid, $last_activity = 0 ) {
		$cid      = (int) $course->ID;
		$access   = (bool) self::call( 'sfwd_lms_has_access', array( $cid, $uid ), false );
		$from     = self::call( 'ld_course_access_from', array( $cid, $uid ), 0 );
		$progress = self::call(
			'learndash_course_progress',
			array(
				array(
					'user_id'   => $uid,
					'course_id' => $cid,
					'array'     => true,
				),
			),
			null
		);
		$done     = is_array( $progress ) && isset( $progress['completed'] ) ? (int) $progress['completed'] : 0;
		$total    = is_array( $progress ) && isset( $progress['total'] ) && (int) $progress['total'] > 0 ? (int) $progress['total'] : self::steps_total( $cid );
		$percent  = is_array( $progress ) && isset( $progress['percentage'] ) && is_numeric( $progress['percentage'] )
			? (int) round( (float) $progress['percentage'] )
			: ( $total > 0 ? (int) floor( 100 * $done / $total ) : 0 );
		$finished = (int) self::call( 'learndash_user_get_course_completed_date', array( $uid, $cid ), 0 );
		$complete = (bool) self::call( 'learndash_course_completed', array( $uid, $cid ), false ) || $finished > 0;
		$slug     = self::call( 'learndash_course_status', array( $cid, $uid, true ), '' );

		return array(
			'id'            => $cid,
			'title'         => (string) $course->post_title,
			'url'           => (string) get_permalink( $course ),
			'access'        => $access,
			'access_from'   => is_numeric( $from ) ? Util::iso( (int) $from ) : null,
			'status'        => self::status( is_string( $slug ) ? $slug : '', $complete, $done ),
			'steps_done'    => $done,
			'steps_total'   => $total,
			'percent'       => max( 0, min( 100, $percent ) ),
			'completed_at'  => Util::iso( $finished ),
			'last_activity' => Util::iso( (int) $last_activity ),
			'tags_needed'   => Keap::tags_needed( $cid ),
		);
	}

	private static function status( $slug, $complete, $done ) {
		$slug = strtolower( str_replace( array( '-', ' ' ), '_', (string) $slug ) );
		if ( $complete || 'completed' === $slug ) {
			return 'completed';
		}
		if ( 'in_progress' === $slug || $done > 0 ) {
			return 'in_progress';
		}

		return 'not_started';
	}

	public static function steps_total( $cid ) {
		return (int) self::call( 'learndash_get_course_steps_count', array( (int) $cid ), 0 );
	}

	/** open | free | paynow | subscribe | closed, or null. */
	public static function price_type( $cid ) {
		$type = self::call( 'learndash_get_setting', array( (int) $cid, 'course_price_type' ), '' );
		if ( ( ! is_string( $type ) || '' === $type ) && function_exists( 'learndash_get_course_price' ) ) {
			$price = self::call( 'learndash_get_course_price', array( (int) $cid, 0 ), array() );
			$type  = is_array( $price ) && isset( $price['type'] ) ? $price['type'] : '';
		}
		$type = is_string( $type ) ? strtolower( $type ) : '';

		return in_array( $type, array( 'open', 'free', 'paynow', 'subscribe', 'closed' ), true ) ? $type : null;
	}

	/** The user's LearnDash groups. */
	public static function groups( $uid ) {
		$ids = self::call( 'learndash_get_users_group_ids', array( (int) $uid, true ), array() );
		$out = array();
		foreach ( (array) $ids as $gid ) {
			$gid = (int) $gid;
			if ( $gid > 0 ) {
				$out[] = array(
					'id'    => $gid,
					'title' => (string) get_post_field( 'post_title', $gid ),
				);
			}
		}

		return $out;
	}

	/** Whether the user is enrolled in the course themselves (not only through a group or an open course). */
	public static function enrolled( $uid, $cid ) {
		if ( function_exists( 'ld_course_access_from' ) ) {
			return (bool) self::call( 'ld_course_access_from', array( (int) $cid, (int) $uid ), 0 );
		}

		return self::has_access( $uid, $cid );
	}

	public static function has_access( $uid, $cid ) {
		return (bool) self::call( 'sfwd_lms_has_access', array( (int) $cid, (int) $uid ), false );
	}

	/**
	 * @throws Refusal When LearnDash cannot enrol.
	 */
	public static function update_access( $uid, $cid, $remove ) {
		if ( ! function_exists( 'ld_update_course_access' ) ) {
			throw new Refusal( 403, 'not_allowed', 'LearnDash is not active on this site.' );
		}
		ld_update_course_access( (int) $uid, (int) $cid, (bool) $remove );
	}

	/** course id => the user's last LearnDash activity in it (timestamp), from LearnDash's user activity table. */
	private static function last_activity( $uid ) {
		global $wpdb;
		$table = '';
		if ( class_exists( 'LDLMS_DB' ) && method_exists( 'LDLMS_DB', 'get_table_name' ) ) {
			try {
				$table = (string) call_user_func( array( 'LDLMS_DB', 'get_table_name' ), 'user_activity' );
			} catch ( \Throwable $e ) {
				$table = '';
			}
		}
		if ( '' === $table && is_object( $wpdb ) ) {
			$table = $wpdb->prefix . 'learndash_user_activity';
		}
		if ( ! self::active() || ! Util::table_exists( $table ) ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT course_id, MAX(activity_updated) AS t FROM `{$table}` WHERE user_id = %d GROUP BY course_id", (int) $uid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- LearnDash's table name, checked by table_exists()
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['course_id'] ] = (int) $row['t'];
		}

		return $out;
	}
}
