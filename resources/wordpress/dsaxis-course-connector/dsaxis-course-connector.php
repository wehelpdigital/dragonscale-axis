<?php
/**
 * Plugin Name:       DS AXIS Course Connector
 * Description:       Connects this LearnDash course site to DS AXIS's Email support: DS AXIS looks up a customer's courses, progress and Keap tags (WP Fusion or Memberium) and, after a person approves it in DS AXIS, makes a password link or enrols them.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            DS AXIS
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dsaxis-course-connector
 *
 * @package DSAxis\Course
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'DSAXIS_COURSE_VERSION' ) ) {
	return; // a second copy of this plugin
}
define( 'DSAXIS_COURSE_VERSION', '1.0.0' );

require_once __DIR__ . '/includes/class-refusal.php';
require_once __DIR__ . '/includes/class-util.php';
require_once __DIR__ . '/includes/class-plugin.php';
require_once __DIR__ . '/includes/class-env.php';
require_once __DIR__ . '/includes/class-log.php';
require_once __DIR__ . '/includes/class-connection.php';
require_once __DIR__ . '/includes/class-router.php';
require_once __DIR__ . '/includes/class-api.php';
require_once __DIR__ . '/includes/class-keap.php';
require_once __DIR__ . '/includes/class-learndash.php';
require_once __DIR__ . '/includes/class-actions.php';
require_once __DIR__ . '/includes/class-admin.php';

\DSAxis\Course\Plugin::boot( __FILE__ );
