=== Transcodely Video ===
Contributors: transcodely
Tags: video hosting, video player, online courses, lms, private video
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Video hosting for online courses: an adaptive HLS player, private lessons for enrolled students, and lesson completion when the video is played.

== Description ==

Transcodely Video brings video hosting to WordPress for people who teach and sell with video. Upload your video lessons to [Transcodely](https://transcodely.com) without leaving WordPress, embed them with a block or a shortcode, and they play in an adaptive streaming (HLS) player that picks the quality each viewer's connection can carry. Private lessons play only for the students you allow, and Tutor LMS or LifterLMS lessons are marked complete once the video has been played.

Moving your course videos off Vimeo? Once the videos are in your Transcodely account, the plugin swaps the Vimeo embeds already in your posts and lessons for them, with a preview first and an undo.

The plugin is free. It connects your site to your Transcodely account, a video hosting and encoding service with its own usage-based [pricing](https://transcodely.com/pricing), and needs a Transcodely account and an API key.

* **Block and shortcode.** Add the "Transcodely video" block, pick a video from your account (search by title among your 300 newest videos, with thumbnails and durations), or use `[transcodely id="vid_…"]` anywhere shortcodes work.
* **Private lessons.** Each embed has an access rule: everyone, logged-in users, users with a capability, or students enrolled in the course. For permitted logged-in visitors the plugin signs a short-lived playback token on your server, so private videos play only for them. To keep the player off other sites, list your domain under allowed embed domains in the Transcodely dashboard. Anonymous visitors never get a token.
* **Selling access.** Gate a video on a WooCommerce purchase (`access="purchased"`, with a product picker in the block) or an active MemberPress membership (`access="member"`). Only logged-in customers who bought one of the listed products, with an order that is processing or completed and not refunded, get a playback token. Guest orders count only once they are linked to the customer's account (after the customer verifies their email, or by the shop owner). The MemberPress integration is untested against the real plugin: it is built from MemberPress's documentation and tested against a stand-in. We do not process payments; your shop does. A token cannot be revoked one at a time: after a refund no new token is issued, and the current one runs out within its lifetime.
* **Viewer overlay.** Optionally show a line of text over the video, such as the viewer's email address, as a visible deterrent against sharing. It is not DRM.
* **Course progress.** With Tutor LMS or LifterLMS, a lesson is marked complete when the student has played the video in the player. The plugin confirms the completion with Transcodely on the server before recording it, so one student cannot complete a lesson for another and a browser report alone is not enough. It records what the player played; it is not proof that a person was looking at the screen. A LearnDash integration is included but is untested against the real plugin: it is built from LearnDash's documentation and tested against a stand-in.
* **Video progress.** Users > Video progress lists every viewer of a video with the percent played and completion, sums up a course (a tag on your Transcodely videos), and exports a CSV. Names are matched on your site only: Transcodely holds one-way viewer ids, never names or email addresses. A viewer is matched once they have opened a page with a video since this version was installed; until then their id is shown as it is.
* **Uploads that skip your host.** "Upload to Transcodely" sends the file, up to 5 GB, from your browser straight to Transcodely storage. Large files never pass through, or fill up, your WordPress hosting.
* **Replace Vimeo embeds.** Under Tools > Replace Vimeo embeds, upload a mapping file that pairs each Vimeo video with its Transcodely video: a CSV you can write by hand, with a header row `source_id,video_id` and one row per video (the Vimeo id, then the Transcodely id, `vid_…`). A JSON list of objects with the same two keys works too. Preview the posts that would change, apply, and undo. Originals are kept as post revisions. Vimeo block embeds, Vimeo links on their own line, `[embed]` and `[vimeo]` shortcodes and Vimeo player iframes are recognised.

Shortcode attributes:

* `id` (required): the video id, `vid_…`.
* `access`: `auto` (default: enrolled students on course lessons, everyone elsewhere), `everyone`, `logged_in`, `capability`, `enrolled`, `purchased` (WooCommerce), `member` (MemberPress).
* `capability`: the capability for `access="capability"`, for example `edit_posts`.
* `products`: WooCommerce product or variation ids for `access="purchased"`, for example `products="123,456"`. Buying any one is enough. A parent (variable) product id unlocks every one of its variations; a variation id unlocks only that variation.
* `memberships`: MemberPress membership ids for `access="member"`, for example `memberships="12,34"`. Any one active membership is enough.
* `title`: the iframe title for screen readers.
* `complete_at`: share of the video that must be played to count as complete, 0.1 to 1 (default 0.9).

== Installation ==

1. In WordPress, go to Plugins > Add New, search for "Transcodely", install Transcodely Video and activate it. (Or download `transcodely-video-<version>.zip` from the releases page of https://github.com/transcodely/transcodely-wordpress and upload it under Plugins > Add New > Upload Plugin.)
2. In the Transcodely dashboard, create an API key for this site. API keys have full access to their app, so make one only for this site; then you can revoke it on its own.
3. Go to Settings > Transcodely, paste the API key, and save. Press "Test connection".
4. For private videos: create a playback signing key in the Transcodely dashboard (on your app's page, under "Playback signing keys") and paste its id and secret into Settings > Transcodely. If you limit allowed embed domains in the dashboard, add this site's domain.
5. Add a "Transcodely video" block to a post or lesson, or use the shortcode.

== Frequently Asked Questions ==

= Is this ready for production? =

Version 0.1.2 is a beta. It has been installed, activated and exercised in test WordPress sites (7.2 on PHP 8.3 and PHP 7.4, 7.1.5 on PHP 8.3, 6.4 on PHP 7.4). Its working API calls went to a local stand-in for the Transcodely API; the live API has only been called with an invalid key, to check that errors are shown plainly. Automated browser tests drive the block's settings panel, the video picker, the upload button and the lesson completion script, also against that stand-in. It has not yet been run with a working key against the live Transcodely API, and playback in the hosted player with a token from this plugin has not been tested. The LearnDash and MemberPress integrations are untested against the real plugins.

= Does the plugin contact Transcodely before I enter a key? =

Your server sends nothing to Transcodely until an administrator saves an API key. Visitors' browsers contact the Transcodely player only on pages where someone has added a Transcodely video, which works for public videos without a key. See "External services" below.

= Can visitors see my API key or signing secret? =

No. Both are stored in your WordPress database and used only on your server. They are never printed into pages, scripts or REST responses; the settings page shows only the last four characters.

= Do private videos work with page caching? =

A page that carries a playback token belongs to one viewer. Caching plugins normally skip pages for logged-in users, which is where tokens appear. The plugin also sets `DONOTCACHEPAGE` and LiteSpeed's no-cache hook on such pages. If your cache serves logged-in users, exclude your lesson pages.

= Is the overlay DRM? =

No. It is a visible deterrent that a determined person can remove. A viewer with a valid token can still record their screen.

= What happens to my videos if I delete the plugin? =

They stay in your Transcodely account. Uninstalling removes only the plugin's settings from WordPress.

== External services ==

This plugin is an interface to the Transcodely video service, operated by Transcodely. Your web server calls the Transcodely API only after an administrator has saved an API key. Visitors' browsers load the Transcodely player only on pages that contain a Transcodely video.

**Transcodely API, `https://api.transcodely.com`** (or the API address set on Settings > Transcodely), called from your web server:

* When an administrator presses "Test connection": the API key and a request for one video record.
* When an editor opens the video picker in the block editor: the API key and requests for the app's video list (ids, titles, thumbnail addresses, durations come back). The editor's browser then loads those thumbnails from the addresses Transcodely gave.
* When a user uploads a video: the API key, the file name, content type, size, title and visibility, and a random request key so that a retried request does not create a second video. Transcodely answers with an upload address; the browser then sends the file itself directly to that Transcodely storage address, not through your server. After the upload the plugin tells the API the upload is complete.
* When a student finishes a lesson video on a course lesson (Tutor LMS, LifterLMS or LearnDash): the API key, the video id and the student's viewer id, to confirm the completion.
* When an administrator uses Users > Video progress: the API key, the video id, tag or list of video ids they entered, optional filters (completed, updated after) and export ids. Transcodely answers with viewer ids and progress figures; names are matched on your site and never sent. Downloading a CSV export sends the administrator's browser to a short-lived Transcodely storage address for that file.

**Transcodely player, `https://play.transcodely.com`** (or the player address set on Settings > Transcodely), loaded by your visitors' browsers:

* Every page with an embed loads the player page for that video in an iframe. The browser sends the video id and, for permitted logged-in visitors, a playback token. The token contains the video id, an expiry time, an opaque viewer id (a salted hash of the WordPress user id, never the email address or name), the embed's completion threshold if you set one, and, only if you turn on the overlay, the overlay text you configured (by default the visitor's email address).
* On course lessons, for logged-in students, the page also loads the player script `player.v1.js` from this host so the plugin can learn when the lesson video has been played. The player reports playback progress for the viewer id to Transcodely.
* The player page is served by Transcodely and loads its own resources; Transcodely's privacy policy describes them and the playback data it records.

Transcodely terms of service: https://transcodely.com/terms
Transcodely privacy policy: https://transcodely.com/privacy

== Screenshots ==

1. The Transcodely video block in the editor: pick a video from your account and choose who may play it.
2. A private lesson playing for an enrolled student.
3. Settings > Transcodely: API key, playback signing key and viewer overlay.
4. Users > Video progress: percent played and completion for each viewer, with CSV export.
5. Tools > Replace Vimeo embeds: the preview before any post changes.
6. Media > Transcodely: uploading a video from WordPress straight to Transcodely.

== Changelog ==

= 0.1.2 =
* Text domain is now `transcodely-video`, matching the wordpress.org slug; the zip installs into a `transcodely-video` folder.
* Upgrading from a 0.1.0 or 0.1.1 zip (folder `transcodely`): deactivate the old copy, upload and activate 0.1.2, then remove the old `transcodely` folder with your host's file manager or FTP. Do not use Delete on the old copy in Plugins: it runs the uninstaller, which removes the settings both copies share.
* With two copies active, an admin notice says so; deactivate the old one. Until then the old copy, which loads second, logs four "Constant already defined" PHP warnings per request; 0.1.2 cannot silence them. Deleting a 0.1.2 or later copy while another copy is installed keeps the shared settings; this cannot protect against Delete on a 0.1.0 or 0.1.1 copy, whose own uninstaller runs.
* CSV export downloads redirect with `wp_safe_redirect()`, allowing only the download link's https host.
* Tools > Replace Vimeo embeds describes the hand-written `source_id,video_id` mapping file.
* Readme: tested up to WordPress 7.2, corrected what is sent before an API key is saved, and listed every external request.

= 0.1.1 =
* Uploads: every try of one upload sends the same idempotency key, and the browser retries network and server failures with it, so an answer lost on the way back no longer leaves a second, empty video in your Transcodely account. If Transcodely created the video but WordPress never received its answer, and Transcodely does not send that answer again, the upload starts over and the first, empty video stays in your account.
* Tests: browser tests (wp-env and Playwright) for the block's settings panel, the video picker, the upload button and the lesson completion script; CI also runs the JS tests, Plugin Check and the WooCommerce and MemberPress integration tests.

= 0.1.0 =
* First release (beta): block and shortcode, access rules, server-signed playback tokens with optional overlay, video picker, browser-direct uploads, Tutor LMS / LifterLMS lesson completion (LearnDash untested), Vimeo embed replacement.
* Access rules for selling: `purchased` (WooCommerce) and `member` (MemberPress, untested against the real plugin).
* Users > Video progress: viewers of a video, course summary by tag, CSV export.
