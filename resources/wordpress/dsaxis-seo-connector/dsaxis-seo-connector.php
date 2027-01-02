<?php
/**
 * Plugin Name:       DS AXIS SEO Connector
 * Description:       Connects this website to DS AXIS's SEO Manager: DS AXIS reads your pages and, after a person approves each change in DS AXIS, fixes SEO titles, descriptions, texts, image alt texts and redirects here.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            DS AXIS
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dsaxis-seo-connector
 *
 * @package DSAxis\Seo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'DSAXIS_SEO_VERSION' ) ) {
	return; // a second copy of this plugin
}
define( 'DSAXIS_SEO_VERSION', '1.0.0' );

require_once __DIR__ . '/includes/class-refusal.php';
require_once __DIR__ . '/includes/class-util.php';
require_once __DIR__ . '/includes/class-plugin.php';
require_once __DIR__ . '/includes/class-env.php';
require_once __DIR__ . '/includes/class-log.php';
require_once __DIR__ . '/includes/class-connection.php';
require_once __DIR__ . '/includes/class-router.php';
require_once __DIR__ . '/includes/class-api.php';
require_once __DIR__ . '/includes/class-seo-fields.php';
require_once __DIR__ . '/includes/class-redirects.php';
require_once __DIR__ . '/includes/class-snippet.php';
require_once __DIR__ . '/includes/class-front.php';
require_once __DIR__ . '/includes/class-actions.php';
require_once __DIR__ . '/includes/class-admin.php';

\DSAxis\Seo\Plugin::boot( __FILE__ );
