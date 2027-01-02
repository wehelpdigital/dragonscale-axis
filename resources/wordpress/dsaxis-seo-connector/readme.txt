=== DS AXIS SEO Connector ===
Contributors: dsaxis
Tags: seo, redirects, ds axis
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects this website to DS AXIS's SEO Manager.

== Description ==

DS AXIS reads this website's pages and posts (texts, SEO titles and descriptions, images, redirects, plugins and updates) and, only after a person approves each change in DS AXIS, changes them here:

* SEO titles and descriptions, in the SEO plugin you use (Yoast SEO, Rank Math, All in One SEO or SEOPress). With none of them, this plugin keeps and prints them itself.
* Texts, excerpts, titles and addresses (slugs) of pages and posts. WordPress keeps a revision of every change, and a changed address gets a 301 redirect from the old one.
* Alt texts of images in the media library.
* New posts and pages (as drafts unless DS AXIS says publish). DS AXIS can move only the posts it made to the trash, never delete one.
* Redirects, used only for addresses that have no page (a 404).
* DS AXIS's visitor behaviour snippet, printed on public pages for visitors (never for people who can edit posts). Only a script from the DS AXIS address is accepted.

Everything DS AXIS changes is listed on Settings > DS AXIS (the last 200 changes).

= How DS AXIS calls this site =

Every call is signed with the secret in the connection code (HMAC-SHA256, at most 5 minutes old, never the same call twice) and every answer is signed back. The plugin adds the REST route `POST /wp-json/dsaxis/v1/{action}`; it does not use WordPress's logins or cookies. The only call this plugin makes is a daily "hello" to the DS AXIS address in the connection code.

If a security plugin blocks the REST API for visitors, allow `/wp-json/dsaxis/v1/` (or `?rest_route=/dsaxis/v1/`).

== Installation ==

1. In DS AXIS: Veterinary Dentistry > WordPress sites, add this website (role: main website) and download this plugin.
2. In WordPress: Plugins > Add New > Upload Plugin, choose the .zip, activate it.
3. Settings > DS AXIS: paste the connection code from DS AXIS and press Save and connect.
4. In DS AXIS, press Check connection.

The changes are saved as the administrator who pasted the code (while they are still an administrator).

== Frequently Asked Questions ==

= How do I stop DS AXIS? =

Settings > DS AXIS > Disconnect. DS AXIS's calls are refused from then on. Its redirects stay (they are your site's addresses); the visitor snippet is taken away.

= What goes when I delete the plugin? =

Its settings, log, redirects and snippet. Your posts, their revisions and the SEO titles and descriptions stay.

== Changelog ==

= 1.0.0 =
* First version.
