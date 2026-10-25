# Uploadcare for WordPress (v4)

A ground-up rewrite of the Uploadcare WordPress plugin. It bundles the current Uploadcare File Uploader (1.35, web components), adds two-way media library sync, and serves images from the Uploadcare CDN with automatic AVIF/WebP, smart quality, responsive srcset and smart cropping.

See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for the design, data model, URL pipeline and REST routes. The WordPress.org listing text is in [readme.txt](readme.txt).

## Requirements

* WordPress 6.4+ (tested on 7.1.3), PHP 7.4+
* Node 22+ and Composer for development

## Development

```bash
npm install
composer install
npm run vendor:uploader   # copies the File Uploader bundle + locales into assets/vendor/uploader
npm run build             # builds build/ (settings app, media modal, editor, block, browse)
```

Local WordPress on http://localhost:8888 (admin / password):

```bash
npm run env:start
.dev/wp.sh core install --url=http://localhost:8888 --title=Dev --admin_user=admin --admin_password=password --admin_email=admin@example.com --skip-email
.dev/wp.sh plugin activate uploadcare
```

Quality checks:

```bash
composer lint      # WordPress Coding Standards
composer analyse   # PHPStan level 5
```

Release zip (excludes dev files listed in `.distignore`):

```bash
npm run zip
```

## Feature map vs. the Cloudinary plugin

| Area | This plugin |
|---|---|
| Uploader | Uploadcare File Uploader in media modal, Media Library, block editor; 9 sources; cloud image editor; signed uploads |
| Delivery | `format/auto` (AVIF/WebP), `quality/smart`, progressive, `strip_meta`; CDN-generated srcset; smart crop for hard-cropped sizes; LQIP; GIF→video; whole-page rewrite for builders; exclusions; custom CNAME |
| Video | Adaptive HLS via `{cdn}/{uuid}/adaptive_video/` with the bundled `uc-video` player for the Video block and `[video]`; per-video stream check (cached, rechecked every 6 h); MP4 fallback server-side and at playback; poster frame offset; Video block panel |
| Editor | `uploadcare/image` block; transformations panel on `core/image` with live preview; `[uploadcare]` shortcode |
| Sync | Background queue (WP-Cron + browser-driven), import from project, offload/restore, auto-sync of WP uploads, remote delete, webhooks (deleted/infected/info_updated) |
| Safety | No content rewriting in the DB; local copy by default; uninstall never strips data from cloud-only files; per-file "serve from WordPress" |
| Ops | Site Health tests + debug info, WP-CLI (`status`, `sync`, `import`, `offload`, `restore`, `unlink`, `url`, `migrate-legacy`), debug log |
| Migration | v3 options and `uploadcare_uuid`/`uploadcare_url`/`uploadcare_url_modifiers` meta migrated automatically; v3 attachments keep working during migration |

## Developer hooks

Filters: `uploadcare_settings`, `uploadcare_uploader_config`, `uploadcare_should_deliver`, `uploadcare_cdn_url_builder`, `uploadcare_crop_gravity`, `uploadcare_srcset_widths`, `uploadcare_can_sync_attachment`, `uploadcare_delete_remote_on_delete`, `uploadcare_local_copy_max_bytes`, `uploadcare_api_request_args`, `uploadcare_autofill_alt_from_labels`.

Actions: `uploadcare_loaded`, `uploadcare_attachment_created`, `uploadcare_attachment_linked`, `uploadcare_attachment_unlinked`, `uploadcare_settings_saved`, `uploadcare_webhook`.

PHP helpers: `uploadcare()->get( 'delivery' )->url_for( $id, 'large' )` and the fluent builder `\Uploadcare\WP\CDN_URL::for( $uuid )->scale_crop( 400, 400, 'smart' )->format( 'auto' )->url()`.
