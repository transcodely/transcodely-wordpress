# Transcodely Video for WordPress

Embed [Transcodely](https://transcodely.com)-hosted videos with a block or a shortcode. Private videos play only for the logged-in visitors you allow, and Tutor LMS or LifterLMS lessons are marked complete once the video has been played.

- Block `transcodely/video` and shortcode `[transcodely id="vid_…"]`, rendered by the same server code.
- Access rules per embed: everyone, logged-in users, a capability, enrolled students, WooCommerce buyers, MemberPress members.
- Playback tokens signed on your server; the API key and signing secret never reach the browser.
- Uploads go from the browser straight to Transcodely storage, not through your host.
- Users > Video progress: percent played and completion per viewer, course summary, CSV export.
- Tools > Replace Vimeo embeds: swap Vimeo embeds using a mapping file of Vimeo ids and Transcodely video ids (a two-column CSV you can write by hand), with dry run and undo.

Requires WordPress 6.4+ and PHP 7.4+. No runtime dependencies. You need a Transcodely account and an API key.

## Status: beta

Version 0.1.2 has not been used on a production site.

- **Exercised** (2026-11-30, WordPress 7.1.5 on PHP 8.3 and WordPress 6.4 on PHP 7.4, driven with WP-CLI and plain HTTP requests, no browser): installing the release zip, activation, every admin page, saving settings, Test connection, block and shortcode output, token signing, the REST routes, the Video progress page, the Vimeo tool (dry run, apply, undo), deactivation and uninstall. `debug.log` stayed empty. API calls in that run went to a local stand-in that answers in the shapes of the Transcodely API definitions, not to the live API.
- **Exercised** (2026-12-15, WordPress 7.2 on PHP 8.3 and PHP 7.4, WordPress 6.4.7 on PHP 7.4, WP-CLI and plain HTTP requests, no browser): activation, every admin page, settings save and nonce refusal, Test connection and the picker, upload and completion routes against the live API with an invalid key only (each answers with a plain error; no working key was used and nothing was played), REST permission checks, block and shortcode output, token signing on Tutor LMS 4.2.4 and LifterLMS 11.1.5 lessons, the Vimeo tool (preview, apply, undo), uninstall. Plugin Check 2.2.0: no errors or warnings. `debug.log` had nothing from this plugin.
- **Automated tests**: unit tests on PHP 7.4 and 8.3, WordPress integration tests with the real Tutor LMS 4.2.3, LifterLMS 11.1.1 and WooCommerce 11.3.1 plugins, and browser tests (wp-env + Playwright, Chromium) of the block editor panel, the video picker, the upload button and the completion script on a LifterLMS lesson. The browser tests answer the Transcodely API, the player and storage with local stand-ins.
- **Not exercised yet**: the live Transcodely API with a working key (it has only been called with an invalid key), and playback in the hosted player with a token from this plugin.
- **LearnDash and MemberPress** are commercial plugins. Their integrations are written from documentation and tested only against stand-ins, never against the real plugins.

Please report problems in this repository's issues.

## Install

The plugin is not in the wordpress.org directory. Install it from a zip:

1. Download `transcodely-video-<version>.zip` from this repository's [Releases](../../releases) page, or build it yourself with `bin/build-zip.sh` (needs only `bash` and `zip`).
2. In WordPress, go to **Plugins > Add New > Upload Plugin**, choose the zip, install and activate.
3. In the Transcodely dashboard, create an API key for this site only. API keys have full access to their app, so a key of its own can be revoked on its own.
4. Go to **Settings > Transcodely**, paste the key, save, and press **Test connection**.
5. For private videos, create a playback signing key in the dashboard (on your app's page, under "Playback signing keys") and paste its id (`psk_…`) and secret (`pss_…`) on the same page. If your app limits allowed embed domains, add this site's host.
6. Add a **Transcodely video** block, or write `[transcodely id="vid_…"]`.

Updates are manual for now: upload a newer zip the same way.

## Use

```
[transcodely id="vid_…" access="auto|everyone|logged_in|capability|enrolled|purchased|member"
            capability="edit_posts" products="123,456" memberships="12,34"
            title="…" complete_at="0.9"]
```

`access="auto"` (the default) means enrolled students on a lesson of a supported course plugin, and everyone elsewhere. The block has the same options.

Everything else is in [docs/reference.md](docs/reference.md): settings, each access rule, course plugins, selling access, the progress page, the Vimeo tool, the security model, limits, and hooks.

## What leaves your site

Your server sends nothing to Transcodely until an administrator saves an API key; after that the plugin talks to the Transcodely API from your server. Visitors' browsers load the Transcodely player on pages that contain a Transcodely video, which works for public videos even without a key. `readme.txt` lists exactly what is sent ("External services").

## Development

All tooling runs in Docker; PHP is not needed on the host.

```bash
bin/test-unit.sh                  # PHPUnit, pure PHP, on PHP 7.4 and 8.3
bin/test-integration.sh none      # WordPress test library + MariaDB (see docs/reference.md for the other modes)
bin/phpcs.sh                      # WordPress Coding Standards + PHPCompatibilityWP
node --test tests/js/*.test.js    # player bridge and upload helper in a fake browser
bin/build-zip.sh                  # build/transcodely-video-<version>.zip, runtime files only
bin/plugin-check.sh               # WordPress Plugin Check on the built zip
```

Browser tests (Node 22.13+ and Docker; CI runs them on pushes to `main` and on pull requests):

```bash
npm ci
npx playwright install chromium
npx wp-env start                                 # WordPress + this plugin + LifterLMS
npx wp-env run cli wp transcodely-e2e setup      # local API stand-in, a student and a lesson
npx playwright test -c tests/e2e/playwright.config.js
```

The stand-in lives in `tests/e2e/mu-plugin/` and is mapped into wp-env only; nothing in `tests/` is shipped.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE). The plugin bundles no third-party code.
