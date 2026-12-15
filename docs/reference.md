# Transcodely Video for WordPress: reference

Settings, embed options, integrations, security model, limits and hooks in detail. For installing, see the [README](../README.md).

## Settings

| Setting | Default | Notes |
|---|---|---|
| API key | none | `ak_…`. Stored with autoload off. Never shown again: the page says "Saved (ends in …1234)". Leaving the field empty keeps the saved key. |
| API address | `https://api.transcodely.com` | |
| Player address | `https://play.transcodely.com` | |
| Signing key id and secret | none | Without them, no tokens are minted, and private videos do not play. |
| Token lifetime | 14400 s (4 h) | 60 to 86400 s. Playback stops when the token expires, so allow for the lesson plus pauses. |
| Overlay | off, template `{user_email}` | Placeholders `{user_email}`, `{user_login}`, `{site}`. Capped at 80 characters. |

## Embeds

`[transcodely id="vid_…" access="auto|everyone|logged_in|capability|enrolled|purchased|member" capability="edit_posts" products="123,456" memberships="12,34" title="…" complete_at="0.9"]`

The `transcodely/video` block has the same options (`videoId`, `access`, `capability`, `products`, `memberships`, `completeAt`, `title`) and is rendered by the same server code, so the block and the shortcode give identical output. For `purchased` the block has a product picker (it searches WooCommerce products for users who can `edit_posts`); for `member` it has a membership id field.

| `access` | Who sees the player |
|---|---|
| `auto` (default) | Same as `enrolled` on a lesson an LMS integration claims; `everyone` elsewhere. |
| `everyone` | Everyone. Logged-in viewers still get a token, for progress tracking and private videos. |
| `logged_in` | Any logged-in user. |
| `capability` | Logged-in users with the given capability. |
| `enrolled` | Students the LMS says are enrolled in the course. Editors of the post can preview it. With no LMS, nobody else can see it. |
| `purchased` | Logged-in customers who bought one of the `products` in WooCommerce (see "Selling access"). Editors of the post can preview it. Without WooCommerce, or with no products listed, nobody else can see it. |
| `member` | Logged-in users with an active MemberPress membership from `memberships`. Editors of the post can preview it. Without MemberPress, or with no memberships listed, nobody else can see it. **Untested against the real plugin.** |

`auto` never turns into `purchased` or `member`: which product unlocks a video cannot be guessed, so those rules are always chosen by hand.

Logged-out visitors who are not allowed see "Please log in to watch this video" with a login link. Logged-in visitors who are not allowed see "You do not have access to this lesson"; for `purchased` it is "This video is for customers who bought it." with a link to the first listed product, and for `member` "This video is for members." (filter `transcodely_denied_message`). In every case there is no iframe and no token.

If `complete_at` is set, the token carries it as the `cmp` claim, so Transcodely's own progress record and `video.viewer.completed` webhook use the same threshold as the lesson completion check here.

## Uploading

**Media > Transcodely**, and the "Upload to Transcodely" button in the block, send the file from the browser straight to Transcodely storage through a presigned URL. WordPress only asks the API for that URL and then reports the upload as complete, so the file never reaches your host. The maximum file size is 5 GB.

Retries are safe. The browser gives each upload a random key and sends the same key on every try of that upload (same file, title and visibility) until it succeeds; network failures, unreadable (non-JSON) answers and Transcodely 502/503/504 answers are retried twice; other failures are not. The site turns that key into an `Idempotency-Key` bound to the WordPress user (HMAC with the site salt) and keeps the create answer for that user until shortly before its upload address expires, so a try whose answer was lost gets the same video back. If Transcodely created the video but the site never received the answer and Transcodely does not send it again (it answers `already_exists` with `idempotent-replay: 1`), the site answers `transcodely_upload_replay_lost` and the browser starts over once with a new key; the first, empty video then stays in the app.

## Course plugins (lesson completion)

When a logged-in student's player reports `completed`, the browser asks the site to mark the lesson done. The site never trusts that report on its own. It checks four things, and only then calls the course plugin. The student must be logged in. The post must really embed that video, either directly or in a published synced pattern one level deep. The student must pass the embed's own access rule and be enrolled. Finally, Transcodely's `GetViewerProgress` must report the video `completed` for this student's viewer id, with `percent_played` at least the embed's own `complete_at` (default 0.9). Password-protected posts are refused. Repeating a report changes nothing.

Each integration loads only when its plugin is active. It is detected by the plugin's version constant and functions, never by post type: Tutor LMS and LifterLMS both use the `lesson` post type.

| Plugin | Tested version | Functions used | Verified against |
|---|---|---|---|
| Tutor LMS | 4.2.3 (real plugin, integration tests) | `tutor_utils()->get_course_id_by_lesson()`, `tutor_utils()->is_enrolled()`, `tutor_utils()->is_completed_lesson()`, `Tutor\Models\LessonModel::mark_lesson_complete( $lesson_id, $user_id )` | Plugin source, https://downloads.wordpress.org/plugin/tutor.4.2.3.zip (2026-11-28) |
| LifterLMS | 11.1.1 (real plugin, integration tests) | `llms_get_post()->get( 'parent_course' )`, `llms_is_user_enrolled()`, `llms_can_user_complete_lesson()` (if present), `llms_is_complete()`, `llms_mark_complete( $user_id, $lesson_id, 'lesson', 'transcodely_video_completed' )` | Plugin source, https://downloads.wordpress.org/plugin/lifterlms.11.1.1.zip (2026-11-28) |
| LearnDash | **untested against the real plugin** (stub only) | `learndash_get_course_id()`, `sfwd_lms_has_access()`, `learndash_is_lesson_complete()` / `learndash_is_topic_complete()`, `learndash_process_mark_complete( $user_id, $post_id, false, $course_id )`; post types `sfwd-lessons`, `sfwd-topic` (not confirmed from docs) | Official docs, https://developers.learndash.com/function/learndash_process_mark_complete/ and neighbouring pages (2026-11-28) |

Notes:
- Tutor: the plugin does not fire `tutor_lesson_completed_after`, because Tutor's own listener on that action redirects and exits.
- LifterLMS: a completion confirmed with Transcodely replaces LifterLMS's "minimum time on lesson" check. To keep students from also using the Mark Complete button, hide it with LifterLMS's `llms_show_mark_complete_button` filter.
- Tutor: lessons in courses that need no enrollment are refused, because the student has no enrollment.

## Video progress (Users > Video progress)

For administrators (capability `manage_options`, filter `transcodely_progress_capability`). It reads Transcodely with the site's API key, on the server:

- **Viewers of one video**: every viewer's percent played, time played, completion and last activity, newest first, with "completed" and "updated after" filters. The page shows the newest 300 viewers and says so when there are more; Export CSV has all of them. An "Updated after" that is not a date is refused with a message, never ignored.
- **Course summary**: a course is a tag on your Transcodely videos (or a list of video ids): viewers, completions and the average percent played per video, and how many viewers completed every video.
- **Export CSV**: Transcodely builds the file in the background (at most 5 exports per app per hour; the file lists viewer ids, not names, and is deleted 7 days after it is built). "Check status" shows where it is; "Download CSV" asks Transcodely for a fresh one-hour link at that moment and sends the browser to it. The link is never stored, logged or shown in the page.

**Names stay on this site.** Transcodely only knows viewer ids (`wp_` plus 32 hex characters, a one-way hash). The page turns them back into names locally: whenever the plugin signs a playback token for a user, it saves that user's viewer id as a user option on this site, and the page looks ids up there (one query per page of records, each match re-derived with the current salt). Only tokens signed by this version of the plugin or later are indexed. A viewer whose records come from earlier tokens, or from before the site salt was regenerated (deleting and reinstalling the plugin does that), shows as a raw id until their next page view with a token, after which they appear by name. Ids from another site using the same Transcodely app are always shown as they are. The page shows display names only, never login names or email addresses, and nothing about the user is sent to Transcodely.

**What the numbers mean.** Percent played is the share of the video that was played in the Transcodely player. Transcodely limits how fast progress can grow (at most 2.5 times the real time since the viewer's last report, per video), which stops skipping to the end and fast scripted reports. That limits how fast progress can grow, not whether anyone was looking at the screen.

If the Transcodely API answers that progress reports are not available, the page says so.

## Selling access (WooCommerce, MemberPress)

The plugin does not process payments, keep buyer lists or decide who paid. Your shop does; the plugin asks it on every page view and signs a token only when the answer is yes. If the shop plugin fails while answering, the answer is no. Note that anyone who can publish posts can put any video of the app behind any rule, including `everyone` (see "Publishing rights are video rights" under Limits).

**WooCommerce (`access="purchased"`).** Tested against WooCommerce 11.3.1 (real plugin from downloads.wordpress.org, integration tests).

- What counts: an order of this WordPress user (the order's customer) whose status is one of WooCommerce's paid statuses (`wc_get_is_paid_statuses()`: `processing` and `completed`; filter `woocommerce_order_is_paid_statuses`), with a line item for one of the listed products or variations. A parent (variable) product id unlocks every one of its variations; a variation id unlocks only that variation.
- Tested with both WooCommerce order stores: HPOS order tables and the older posts storage (`bin/test-integration.sh woocommerce` and `woocommerce-legacy`).
- **Full refund:** WooCommerce sets the order to `refunded`, so no new token from the next page load. The token already issued runs until it expires (Token lifetime setting, 4 h by default). For a faster cut-off, shorten the lifetime.
- **Partial refund of an amount** (no items): the order stays `processing` / `completed`, so access stays.
- **Refunding the video's line item** (its whole quantity), in an order that stays `completed`: that product no longer counts. Other products in the order still do.
- **Cancelled, failed, pending, on hold, or a status moved back** from completed: does not count, from the next page load.
- **Guest orders do not count**, even with the same email address, because a guest's billing email is not verified. They count once they are linked to the customer's account: WooCommerce 11.3.1 links a customer's matching guest orders after the customer verifies their email address, or the shop owner can assign the order (Edit order > Customer). You can also turn off guest checkout for these products.
- Why not WooCommerce's `wc_customer_bought_product()`: it has the same rules (paid statuses, customer or billing email, product or variation), but its result is cached in the object cache and, when asked by user id, the cache is only refreshed when the customer's order count changes. On sites with a persistent object cache (Redis, Memcached) a refund or a late payment would not be seen for up to a month. The plugin asks WooCommerce's order API (`wc_get_orders`) on every page view instead, and remembers the answer only for the rest of that request. This costs one order query per page view for a logged-in visitor on a page with a `purchased` embed.
- Source: `wc_customer_bought_product( $customer_email, $user_id, $product_id )`, https://woocommerce.github.io/code-reference/files/woocommerce-includes-wc-user-functions.html, and the 11.3.1 source (`includes/wc-user-functions.php`, `includes/wc-order-functions.php`), read 2026-11-28.

**MemberPress (`access="member"`).** **Untested against the real plugin.** MemberPress is commercial; the integration is written from MemberPress's documentation and tested against a stand-in (`tests/integration/stubs/memberpress.php`).

- What counts: `( new MeprUser( $user_id ) )->is_already_subscribed_to( $membership_id )` for any listed membership id, which MemberPress's documentation says "only checks active subscriptions" (https://memberpress.com/docs/action-hooks-in-memberpress/, read 2026-11-28). Membership ids are the ids MemberPress's own `[mepr_active memberships="…"]` shortcode takes (https://memberpress.com/docs/available-shortcodes/).
- Not confirmed from the documentation: how one-time or lifetime memberships, paused subscriptions and grace periods answer. Check on your site before relying on it.

**WooCommerce Subscriptions and WooCommerce Memberships.** No adapter. A subscription product is a WooCommerce product, so `purchased` lets in anyone with a paid order for it, even after the subscription ended. To require an active subscription or membership, grant a capability of your own with WordPress's `user_has_cap` filter and use `access="capability"`. Both snippets are untested here:

```php
// [transcodely id="vid_…" access="capability" capability="watch_course_123"]
add_filter( 'user_has_cap', function ( $allcaps, $caps, $args, $user ) {
	// WooCommerce Subscriptions: an active subscription to product 123.
	// wcs_user_has_subscription( $user_id, $product_id, $status ): its parameters are those of the
	// `wcs_user_has_subscription` filter in https://woocommerce.com/document/subscriptions/develop/filter-reference/
	// (read 2026-11-28); the function itself is not on that page (UNVERIFIED).
	if ( in_array( 'watch_course_123', $caps, true ) && function_exists( 'wcs_user_has_subscription' ) ) {
		$allcaps['watch_course_123'] = wcs_user_has_subscription( $user->ID, 123, 'active' );
	}
	// WooCommerce Memberships: an active member of the plan "gold".
	// wc_memberships_is_user_active_member( $user_id, $plan ), https://woocommerce.com/document/woocommerce-memberships-function-reference/ (read 2026-11-28).
	if ( in_array( 'watch_gold', $caps, true ) && function_exists( 'wc_memberships_is_user_active_member' ) ) {
		$allcaps['watch_gold'] = wc_memberships_is_user_active_member( $user->ID, 'gold' );
	}
	return $allcaps;
}, 10, 4 );
```

## Replace Vimeo embeds

**Tools > Replace Vimeo embeds** takes a mapping file that pairs each Vimeo video with its Transcodely video. The simplest is a CSV you write by hand: a header row `source_id,video_id`, then one row per video with the Vimeo id and the Transcodely id (`vid_…`). A JSON list of objects with the same keys works too. Instead of `source_id` a row may give `source_url` (the Vimeo URL) or `external_id` (`vimeo:<id>`); the names `vimeo_id`, `vimeo_url` and `transcodely_video_id` are accepted as well, and other columns are ignored. It recognises `core/embed` Vimeo blocks, legacy `core-embed/vimeo` blocks, bare Vimeo URLs on their own line, `[embed]` and `[vimeo]` shortcodes, and `player.vimeo.com` iframes. A first pass is always a dry run: it lists the posts that would change and the number of embeds in each, and changes nothing. You then confirm. Before each change the original content is saved as a revision. **Undo** puts every post back as it was before the run, except posts edited since then, which are listed and left alone. Vimeo embeds that are not in the mapping are counted and left untouched. A post too large or malformed to scan safely is reported and never written.

## Least privilege

Transcodely API keys have **no scopes today**. A key has full access to the app it belongs to: it can read, upload and delete videos. The plugin only reads videos and viewer progress, creates and completes uploads, and creates progress exports, but that limit is not enforced on the key. So:

- Create a **dedicated key for each site**. Then you can revoke one site's key without touching anything else.
- Consider a **separate Transcodely app** for the site, so the key cannot reach videos that are not the site's.
- The key stays on the server. It is never printed into pages, scripts or REST responses (the test suite checks this).

## Security model

- Tokens are signed on the server at render time (HS256, `ptk_…`). They are signed only for a logged-in user who passes the embed's access rule. Anonymous visitors never get one.
- The viewer id sent to Transcodely is `wp_` plus 32 hex characters of HMAC-SHA256 of the WordPress user id, keyed with a random site salt stored in `transcodely_viewer_salt`. The email address is never used for it. Rotating WordPress auth salts does not change it. Deleting the plugin, which removes the salt, does.
- Every admin action checks a capability and a nonce: `manage_options` for the settings and the Vimeo tool, and for Users > Video progress `manage_options` unless the `transcodely_progress_capability` filter changes it. REST routes check `edit_posts` (picker), `upload_files` (uploads) and login (completion). Cookie-authenticated REST calls need the `X-WP-Nonce` header.
- Outbound HTTP goes only through `wp_remote_request`, to the configured API address, with a timeout and no redirects. No request is sent until an API key is saved.

## Limits

- **Tokens only where the embed really lives.** A token is minted only for an embed in a published post that contains that exact embed (same video id and access rule), outside previews and REST requests. Users who can `edit_others_posts` (editors, admins) are the exception. So a contributor cannot get a token for a private video by previewing a draft or calling the block renderer. In previews they see the player without a token: public and unlisted videos play, private ones do not.
- **Embeds outside post content get no token.** Embeds inside a published synced pattern used by the post count. Embeds rendered from anywhere else (LMS meta fields, widgets, theme templates) get no token for anyone but editors and admins, so private videos do not play there.
- **Publishing rights are video rights.** Anyone who can publish posts can embed any video of the app, private ones included, for every viewer the embed's access rule allows. The API key reaches the whole app library. Give publish rights only to people you would trust with all of it.
- **The API address is bound to the key.** If you change the API address and do not paste a key in the same save, the saved key is removed so it is never sent to the new host. Plain `http://` is accepted only for `localhost` and `127.0.0.1`.
- **Completion means "played according to the player".** Progress is recorded per video and viewer, not per post. Embedding the same video in two lessons shares one progress record. A logged-in student with a valid token can forge progress for their own viewer id. The server-side check stops one student from completing a lesson for someone else, and stops completions that the player never recorded. It is not proof that a person was looking at the screen.
- **Allowed embed domains.** If the Transcodely app limits allowed embed domains, add this site's host (and `www.` if used); otherwise browsers refuse to show the player here.
- **Player script.** On course lessons, logged-in students' pages load `https://play.transcodely.com/player.v1.js`, the versioned and immutable v1 URL.
- **Page caching.** A page with a token belongs to one viewer. On singular pages with an embed, logged-in users get no-cache response headers. When a token is minted, the plugin defines `DONOTCACHEPAGE` and fires `litespeed_control_set_nocache`. You can turn that off with the filter `transcodely_send_nocache_signals`. Caches that serve logged-in users anyway, such as some CDN full-page caches, must exclude lesson pages.
- **Not DRM.** Someone with a valid token can share it until it expires, and a screen recorder can capture the video. The overlay is a visible deterrent that a determined person can remove.
- **No per-token revocation.** To invalidate tokens before they expire, rotate the signing key in the dashboard with no overlap.
- **Picker search.** The API has no title search. The picker reads up to 300 of the newest videos (cached for 60 seconds) and filters them. For older videos, paste the id.
- **No title lookups at render time.** The page shows the title stored in the block or shortcode, so rendering makes no API calls.
- **LearnDash** is commercial. Its integration is tested against a stub of its documented functions only, and is untested against the real plugin.
- **MemberPress** is commercial. The `member` rule is tested against a stub of its documented API only, and is untested against the real plugin.
- **Refunds and tokens.** A refund or an ended membership stops new tokens from the next page load. A token already issued cannot be revoked on its own and plays until it expires; shorten the token lifetime for a faster cut-off, or rotate the signing key to cut every token at once.

## Hooks

- `transcodely_access_decision` (`$decision, $rule, $user_id, $post_id, $ids`): override an access decision. `$ids` are the product ids (`purchased`) or membership ids (`member`), empty for other rules.
- `transcodely_denied_message` (`$text, $rule, $post_id`): the plain text shown to a logged-in visitor who may not watch.
- `transcodely_lms_adapter` (`$adapter, $post_id`): supply an adapter for another course plugin. The adapter is an object with `user_has_access( int $user_id, int $post_id ): bool`.
- `transcodely_max_resolution` (`null, $video_id, $user_id`): cap the rendition, one of `480p`, `720p`, `1080p`, `1440p` or `2160p`.
- `transcodely_send_nocache_signals` (`true`): see Limits.

## Development

All tooling runs in Docker. You do not need PHP on the host.

```bash
bin/test-unit.sh                       # PHPUnit, pure PHP, on php:7.4-cli and php:8.3-cli
bin/test-integration.sh none           # WordPress 7.1.3 test library + MariaDB 11.4
bin/test-integration.sh tutor          # ... with Tutor LMS 4.2.3 installed
bin/test-integration.sh lifterlms      # ... with LifterLMS 11.1.1 installed
bin/test-integration.sh learndash-stub # ... with the LearnDash stub
bin/test-integration.sh woocommerce    # ... with WooCommerce 11.3.1 installed (unpacked once into a Docker volume), HPOS order tables
bin/test-integration.sh woocommerce-legacy # ... the same with posts-table order storage, sync off
bin/test-integration.sh memberpress-stub # ... with the MemberPress stub
TRANSCODELY_IT_PHP=7.4 bin/test-integration.sh <mode> # the same on PHP 7.4 (local php:7.4-cli + mysqli image)
bin/phpcs.sh                           # WordPress Coding Standards + PHPCompatibilityWP (7.4+)
bin/build-zip.sh                       # build/transcodely-video-<version>.zip, runtime files only
bin/plugin-check.sh                    # wordpress.org Plugin Check on the built zip (fails on any ERROR)
node --test tests/js/*.test.js         # player bridge in a fake browser
```

`composer.json` holds development dependencies only. `vendor/` is never shipped.

Everything that depends on the player contract, meaning the token format, player URLs and query parameters, the player script and the viewer-progress call, lives in `includes/contract/` and `assets/js/player-bridge.js`. A contract change touches only those files.
