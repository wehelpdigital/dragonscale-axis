# DS AXIS ↔ WordPress: the plugins' contract (v1, 2027-01-02)

Two WordPress plugins connect a site to DS AXIS (Veterinary Dentistry > WordPress sites):

| Plugin | Folder | On which site | Used by |
|---|---|---|---|
| **DS AXIS SEO Connector** | `resources/wordpress/dsaxis-seo-connector` | the main website | SEO Manager (scan, traffic snippet, changes approved in the action plan, with undo) |
| **DS AXIS Course Connector** | `resources/wordpress/dsaxis-course-connector` | the course site (LearnDash, linked to Keap by WP Fusion or Memberium) | Email support (what a customer can open, password link, enrol after approval) |

Both are plain PHP plugins (WordPress 6.0+, PHP 7.4+), no Composer packages, no outside calls except
to the DS AXIS address in their connection code. Each is handed out as a .zip from DS AXIS
(`/vd-wordpress-plugin?plugin=seo|course`), built from its folder.

## 1. Connecting

1. In DS AXIS an admin adds the site (name, address, role `main` or `course`). DS AXIS makes a
   **site key** (`ws_` + 24 letters and digits) and a **secret** (48 letters and digits, kept
   encrypted) and shows a **connection code**: `base64url(json)` of
   `{"v":1,"axis":"https://dsaxis.example","site":"ws_...","secret":"...","role":"main"}`.
2. The admin installs the plugin and pastes the code on its settings page (Settings > DS AXIS).
   The plugin keeps `axis`, `site`, `secret`, `role` in one option (`dsaxis_connect`,
   autoload off). A code whose `role` is not the plugin's own role is refused with a clear
   message ("This code is for the course plugin").
3. On save the plugin says hello to DS AXIS (section 4). DS AXIS's "Check connection" button
   calls `ping` (section 3) and marks the site connected.

## 2. DS AXIS → plugin: a signed call

    POST {siteUrl}/wp-json/dsaxis/v1/{action}
    (falls back to POST {siteUrl}/?rest_route=/dsaxis/v1/{action} when /wp-json/ answers 404)

    Content-Type: application/json
    X-DSAXIS-Site: ws_...
    X-DSAXIS-Time: 1767585600                 (unix seconds)
    X-DSAXIS-Nonce: 32 hex characters, new for every call
    X-DSAXIS-Signature: hex(hmac_sha256(secret, time + "\n" + nonce + "\n" + action + "\n" + rawBody))

    body: a JSON object (at least "{}")

The plugin:

- answers `401` `{"ok":false,"error":{"code":"bad_signature","message":"..."}}` when the site key is
  not its own, the signature does not match (`hash_equals`), the time is more than 300 seconds
  away from its clock (`code` `clock`), or the nonce was used in the last 10 minutes (kept as a
  transient, `code` `replay`);
- answers `404` `{"ok":false,"error":{"code":"unknown_action"}}` for an action it does not know;
- otherwise answers `200` with `{"ok":true,"data":{...}}`, or `{"ok":false,"error":{"code","message"}}`
  with a 4xx for a request it refuses (`not_found`, `bad_request`, `not_allowed`, `conflict`);
- signs every answer it gives to a signed call: header
  `X-DSAXIS-Reply: hex(hmac_sha256(secret, nonce + "\n" + rawResponseBody))`. DS AXIS refuses an
  answer without a matching one.

REST route registration: `register_rest_route('dsaxis/v1', '/(?P<action>[a-z_]+)', methods POST,
permission_callback __return_true)`; the signature check is done in the callback (WordPress's own
cookie / nonce auth is not used). Answers are sent with `Cache-Control: no-store`.

Limits: lists at most 100 items a call (`page`, `per_page`); texts as WordPress keeps them (raw,
with blocks); dates ISO 8601 in UTC (`2027-01-05T02:00:00Z`).

## 3. Actions

### Both plugins

**`ping`** `{}` →
```json
{"plugin":"seo|course","version":"1.0.0","wp":"6.7.1","php":"8.2.12","name":"Site title",
 "home":"https://example.com","siteurl":"https://example.com","timezone":"America/New_York",
 "permalinks":"/%postname%/","https":true,"multisite":false,
 "seo_plugin":"yoast|rankmath|aioseo|seopress|none",
 "learndash":"4.20.1 or null","keap_bridge":"wpfusion|memberium|none",
 "time":"2027-01-05T02:00:00Z"}
```

### SEO Connector (role `main`)

**`content_list`** `{"types":["page","post"],"status":["publish"],"page":1,"per_page":100,"modified_after":"ISO or null"}` →
`{"items":[{"id":12,"type":"page","status":"publish","url":"https://…/about/","title":"About",
"seo_title":"… or null","seo_description":"… or null","modified":"ISO","words":512,
"images":4,"images_without_alt":1,"noindex":false}],"total":140,"pages":2}`
(`seo_title` / `seo_description` are the SEO plugin's own fields when one is active, else the plugin's
own post meta `_dsaxis_title` / `_dsaxis_description`, which it prints in `<head>` itself.)

**`content_get`** `{"id":12}` or `{"url":"https://…/about/"}` (url_to_postid; the front page too) →
`{"id","type","status","url","title","slug","content","excerpt","seo_title","seo_description",
"focus_keyword","noindex","canonical","featured_image":{"id","url","alt"} or null,
"images":[{"id","url","alt"}],"modified","author","revisions":3}`

**`content_update`** `{"id":12,"changes":{"title"?,"content"?,"excerpt"?,"seo_title"?,"seo_description"?,"slug"?},"expect_modified":"ISO or null","note":"What DS AXIS changed"}` →
`{"id":12,"before":{only the fields changed},"after":{the same fields as saved},"modified":"ISO","revision_id":345}`
- `expect_modified`, when given and the post changed since, answers `409` `conflict` (nothing saved).
- Content changes go through `wp_update_post` (WordPress keeps a revision: undo = update with `before`).
- A slug change adds a 301 from the old address (the plugin's redirects).

**`media_update`** `{"id":77,"alt":"…","title"?:"…"}` → `{"id":77,"before":{"alt":"…"},"after":{"alt":"…"}}`

**`create_post`** `{"type":"post|page","title","content","excerpt"?,"slug"?,"status":"draft|publish","seo_title"?,"seo_description"?}` →
`{"id":990,"url":"https://…/new-post/","status":"draft"}` (never overwrites: a slug in use gets WordPress's `-2`)

**`trash_post`** `{"id":990}` → `{"id":990,"status":"trash"}` (only a post this plugin created: meta `_dsaxis_created`; else `not_allowed`)

**`redirects`** `{}` → `{"items":[{"id":"r1","from":"/old/","to":"/new/","code":301,"hits":3,"created":"ISO"}]}`
**`redirect_add`** `{"from":"/old/","to":"/new/ or https://…","code":301|302}` → `{"id":"r2"}`
**`redirect_remove`** `{"id":"r2"}` → `{"removed":true}`
(kept in the option `dsaxis_redirects`; applied on `template_redirect` before the 404, only for a path that has no post)

**`site_health`** `{}` →
`{"blog_public":true,"robots_txt":"…","sitemap":"https://…/wp-sitemap.xml","theme":{"name","version"},
"plugins":[{"file","name","version","active":true,"update":"1.2.3 or null"}],"core_update":"6.7.2 or null",
"https":true,"permalinks":"/%postname%/","search_engines_discouraged":false,"snippet":true}`

**`settings_set`** `{"snippet":"<script …></script> or null"}` → `{"saved":true}`
(DS AXIS's visitor behaviour snippet: printed in `wp_footer` on public pages only, never for logged-in
editors; only a `<script>` tag whose `src` is on the DS AXIS address is accepted.)

### Course Connector (role `course`)

**`user_lookup`** `{"email":"ann@example.com"}` →
```json
{"found":true,
 "user":{"id":44,"login":"ann","email":"ann@example.com","name":"Ann Lee","registered":"ISO",
         "last_login":"ISO or null","roles":["subscriber"]},
 "keap":{"bridge":"wpfusion","contact_id":"12345 or null","tags":[{"id":"101","name":"Canine Course"}]},
 "courses":[{"id":501,"title":"Canine Dentistry Online Course","url":"https://…","access":true,
             "access_from":"ISO or null","status":"not_started|in_progress|completed",
             "steps_done":12,"steps_total":40,"percent":30,"completed_at":"ISO or null",
             "last_activity":"ISO or null","tags_needed":["101"]}],
 "groups":[{"id":900,"title":"Clinic team"}]}
```
`{"found":false}` when no user has that email. `last_login`: WP Fusion / Memberium's own, else the
plugin's user meta `_dsaxis_last_login` it keeps on `wp_login`. `tags_needed`: WP Fusion's
`wpf-settings` `allow_tags` on the course (Memberium: its access tags), else `[]`.

**`courses`** `{}` → `{"items":[{"id":501,"title","url","status","price_type":"open|free|paynow|subscribe|closed","steps_total":40,"tags_needed":["101"],"tags_applied_on_enrol":["102"]}]}`

**`password_link`** `{"email":"ann@example.com"}` → `{"url":"https://…/wp-login.php?action=rp&key=…&login=ann","expires_hours":24}`
(`get_password_reset_key`; `not_found` when there is no such user. DS AXIS only puts it in an email
to that same address, after a person approved the email.)

**`enroll`** `{"email","course_id","note"}` → `{"enrolled":true,"already":false}` (`ld_update_course_access($uid, $course, false)`)
**`unenroll`** `{"email","course_id","note"}` → `{"removed":true}` (`ld_update_course_access($uid, $course, true)`)

**`sync_tags`** `{"email"}` → `{"tags":[…],"courses":[ same as user_lookup ]}` (WP Fusion: `wp_fusion()->user->get_tags($uid, true)`
loads the tags from Keap again, so access follows a tag DS AXIS just applied in Keap; Memberium: its own sync
when it has one, else `{"tags":null}`)

Each of `enroll`, `unenroll`, `password_link` and `content_update` / `create_post` / `trash_post` /
`redirect_*` / `media_update` / `settings_set` is written to the plugin's own log (the option
`dsaxis_log`, the last 200: time, action, what, the DS AXIS note), shown on its settings page.

## 4. Plugin → DS AXIS (optional hello)

On saving the connection code (and once a day by WP-Cron) the plugin posts

    POST {axis}/api/vd-wp/v1/hello
    X-DSAXIS-Site / X-DSAXIS-Time / X-DSAXIS-Nonce as above,
    X-DSAXIS-Signature: hex(hmac_sha256(secret, time + "\n" + nonce + "\nhello\n" + rawBody))
    body: the same JSON as `ping`'s data

DS AXIS answers `{"ok":true,"data":{"snippet":"<script …> or null"}}` (the SEO plugin saves the snippet as
with `settings_set`). A failed hello is only shown on the plugin's page ("DS AXIS did not answer: …").

## 5. DS AXIS side

`App\Modules\VetDentistry\Services\WordPress\WpClient::for($site)->call($action, $body)` signs, sends, checks
the answer's signature and returns `data`, or throws `WpError` (`reason` = the error code, `getMessage()`, `status`). Sites:
`App\Modules\VetDentistry\Models\VdWpSite` (table `vd_wp_sites`). Tests fake the sites with `Http::fake`
and `WpClient::fakeReply()` (which signs a fake answer).
