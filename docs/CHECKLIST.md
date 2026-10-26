# Uploadcare for WordPress v4 — release checklist

Tick items off as they land. Items marked **(blocker)** must be done before submitting to WordPress.org.

## Quality and automation

- [x] **(blocker)** PHP unit tests (URL builder, ops sanitizer, webhook signature, dimension maths) — 38 tests
- [x] **(blocker)** PHP integration tests on the WordPress test suite (file-type validation, REST permissions, delivery URLs/srcset, webhooks, sync, video, v3 migration) — 73 tests, passing on WordPress 6.4.5 and 7.1.3
- [x] JavaScript unit tests (transformation → operation string) — 7 tests (caught a border-radius bug)
- [x] **(blocker)** GitHub Actions CI: lint (PHPCS, PHPStan), PHP tests on PHP 7.4–8.4, integration tests on the oldest supported and latest WordPress, JS tests, build, Plugin Check — `.github/workflows/ci.yml`, validated with actionlint; first run happens on push
- [ ] Browser end-to-end tests (Playwright) for the uploader, media modal tab and settings app

## WordPress.org Plugin Check (2.1.0, run on the release zip)

- [x] **(blocker)** `wp_admin_notice()` needs WordPress 6.4 but the plugin declares 6.2 → raise "Requires at least" to 6.4 (block.json apiVersion 3 already needs 6.3) — done
- [x] Remove `load_plugin_textdomain()` (WordPress.org loads translations automatically) — done
- [x] Fix the 9 "unescaped DB parameter" warnings — queries now use `{$wpdb->prefix}uploadcare_queue`; 1 remains for the MIME filter built from `prepare()` fragments
- [x] Review the 6 "direct database call" warnings (queue table and CLI lookups; caching would be wrong for a work queue) — reviewed, kept: 6 warnings remain by design
- [x] Re-run with `--include-experimental` and runtime checks after each change; target zero errors — 0 errors, 7 warnings (2026-10-25)

## Verify against real projects

- [x] Real upgrade from v3.1.0 — `.dev/upgrade-test.sh` installs v3.1.0 from WordPress.org, creates media and posts through v3's own code, upgrades in place and compares every image: PASS (2026-10-25)
- [x] Webhooks end to end over public HTTPS — wordpress.uc-demo.site (LiteSpeed, security and cache plugins): signed `file.deleted` accepted within a second, forged requests rejected (2026-10-25). Found and fixed: saving settings erased the webhook secret
- [x] Signed uploads in the browser — `from_url` upload carried `signature` and `expire` and succeeded (2026-10-25)
- [ ] Signed uploads with the JWT (Bearer) token on a project with Signed Uploads on: media modal, block editor, URL source and a file over 25 MiB
- [x] Re-test on wordpress.uc-demo.site after installing the fixes: video import and adaptive playback, block editor image sizes, uploader previews and image editor on the legacy CDN host (2026-10-25)
- [ ] Signed delivery on a project with a signing secret: images and the MP4 fallback load from `*.s.ucarecd.net`
- [ ] Browse files search and upload tags against a real project (`/files/search/` needs the secret key)
- [ ] Remove background on a plan with the add-on
- [ ] Fresh install on a project created after 4 Sep 2025: URLs use the `*.ucarecd.net` subdomain from the first upload
- [ ] Custom CDN domain (CNAME)
- [ ] GIF-to-video on a plan that supports it
- [ ] Multisite (network-activated and per-site)
- [x] Oldest supported WordPress through latest — integration suite passes on 6.4.5 and 7.1.3; 6.5–7.0 not run
- [ ] PHP 7.4 runtime (PHPCompatibility sniffs pass; CI runs the suites on PHP 7.4 once pushed)

### Found on wordpress.uc-demo.site (all fixed, with tests)

- Saving settings erased the webhook signing secret, so every webhook failed
- Adding a video through the uploader crashed the REST request (`wp_read_video_metadata()` undefined)
- Uploader previews and the image editor used the project subdomain, which legacy projects 404 on
- Full-size images were capped to a square box, so tall images shrank and reported the wrong width and height; sizes over the CDN's 5000px limit could produce broken URLs
- Images uploaded straight to Uploadcare only offered "Full Size" in the block editor
- The Browse files screen said "1 files imported"
- Installing a plugin zip through Plugins → Upload Plugin synced the temporary zip to Uploadcare, and the sync wrote status rows after WordPress deleted it, so Media sync showed 110%. Fixed; leftover rows are cleaned up once on load
- Found while building the image editor: AVIF/WebP delivery returned 400 for sizes over 3000px (the CDN allows 5000px only for explicit JPEG), so tall full-size images and large srcset candidates failed in modern browsers

## First-run experience

- [x] Onboarding screen for new installs: connect, choose defaults, first upload, next steps — four-step setup; re-open from Settings → Advanced

## WordPress.org listing

- [x] Banner (772×250 and 1544×500), icon (128, 256 and SVG) and 5 screenshots in `.wordpress-org/`, ready to copy into SVN `/assets`
- [x] Screenshots matching the readme captions
- [x] New listing copy (short description kept under the 150-character limit)
- [ ] Confirm the release ships as an update to the existing `uploadcare` slug
- [ ] Final readme review (Tested up to, Stable tag, changelog)

## Clean up test data

- [ ] Uploadcare sample-project: decide whether to delete the two `uploadcare.zip` copies synced by earlier builds (54e8fa43…, b725bacf…)
- [ ] Demo site: delete the "Uploadcare test (draft)" post, the half-created "Big_Buck_Bunny_720_10s_2MB" attachment (ID 22), the imported copy (ID 28) and the three picsum test images; turn the debug log back off
- [ ] Local site: delete the "UC video test" post ("UC render test" only exists on the Docker site)
- [ ] Uploadcare sample-project: delete the 30 MB synthetic test video (deleting "UC multipart test video" in the Media Library removes it from Uploadcare)
- [ ] Remove the dev-only `wp-content/mu-plugins/local-macos-dns-fix.php` from the Local site once Local fixes the macOS crash
- [ ] Stop the Docker test site: `npm run env:stop`

## Nice to have

- [x] Remove background (remove_bg add-on) in the Media Library
- [ ] Virus scan on upload and automatic alt text add-ons
- [x] Signed delivery URLs (optional setting)
- [x] JWT signed uploads
- [ ] AI Image Editor: left out on purpose until it leaves beta
- [ ] Server-side video posters
- [ ] WooCommerce product gallery and Elementor background integrations
- [ ] Usage panel (storage and bandwidth from the project)
