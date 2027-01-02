=== DS AXIS Course Connector ===
Contributors: dsaxis
Tags: learndash, keap, wp fusion, memberium, ds axis
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects this LearnDash course site to DS AXIS's Email support.

== Description ==

When a customer writes to support, DS AXIS asks this site about them by their email address:

* their account (login, name, when they registered, when they last logged in, roles),
* every course with whether they can open it, since when, their progress (steps done, percent, completed), and the Keap tags the course needs,
* their LearnDash groups,
* their Keap contact id and tags, through WP Fusion or Memberium.

Only after a person approves it in DS AXIS, DS AXIS can:

* make a password reset link for the customer (never for an account that can edit the site), which DS AXIS puts only in an email to that same address,
* enrol them in a course or unenrol them (LearnDash),
* load their tags from Keap again (WP Fusion), so their access follows a tag DS AXIS just applied in Keap.

Everything DS AXIS did is listed on Settings > DS AXIS (the last 200 actions). The plugin also keeps each user's last login time.

= How DS AXIS calls this site =

Every call is signed with the secret in the connection code (HMAC-SHA256, at most 5 minutes old, never the same call twice) and every answer is signed back. The plugin adds the REST route `POST /wp-json/dsaxis/v1/{action}`; it does not use WordPress's logins or cookies. The only call this plugin makes is a daily "hello" to the DS AXIS address in the connection code (WP Fusion or Memberium may call Keap themselves when DS AXIS asks to load the tags again).

If a security plugin blocks the REST API for visitors, allow `/wp-json/dsaxis/v1/` (or `?rest_route=/dsaxis/v1/`).

Without LearnDash, WP Fusion or Memberium the answers are empty (no courses, no tags); nothing breaks.

== Installation ==

1. In DS AXIS: Veterinary Dentistry > WordPress sites, add this site (role: course site) and download this plugin.
2. In WordPress: Plugins > Add New > Upload Plugin, choose the .zip, activate it.
3. Settings > DS AXIS: paste the connection code from DS AXIS and press Save and connect.
4. In DS AXIS, press Check connection.

== Frequently Asked Questions ==

= How do I stop DS AXIS? =

Settings > DS AXIS > Disconnect. DS AXIS's calls are refused from then on.

= What goes when I delete the plugin? =

Its settings and log. Users, enrolments and progress stay.

== Changelog ==

= 1.0.0 =
* First version.
