# Uploadcare for WordPress — Architecture

Version 4 is a ground-up rewrite. It replaces the jQuery widget v3 with the Uploadcare
File Uploader (web components, bundled locally), adds media library sync in both directions,
and serves every linked image from the Uploadcare CDN with on-the-fly optimization.

## Principles

1. **Never break the site.** Default storage mode keeps a local original. Deactivating the
   plugin leaves a normal, working media library. CDN-only mode has one-click "restore local copy".
2. **No vendor lock-in surprises.** Attachments stay normal WordPress attachments; we add meta.
   Content is never rewritten in the database — CDN URLs are produced at render time.
3. **Secure by default.** Every REST route has a capability check and nonce. Secret key is
   never sent to the browser. Signed uploads are one toggle away.
4. **Fast by default.** `format/auto` + `quality/smart` + `progressive` + `strip_meta` on every
   image, `srcset` generated from CDN resizes (no thumbnails on disk), native lazy loading.

## Layout

```
uploadcare.php                 bootstrap, constants
uninstall.php                  runs Uninstaller: settings/keys/logs/queue always, media links on opt-in
includes/
  class-plugin.php             autoloader + service container
  class-settings.php           single option `uploadcare_settings`, sanitizer, defaults
  class-api-client.php         REST API v0.7 + Upload API over wp_remote_*
  class-cdn-url.php            fluent builder/parser for CDN transformation URLs
  class-attachments.php        attachment <-> Uploadcare file mapping, create/link/unlink/restore
  class-delivery.php           front-end URL rewriting, srcset, image_downsize, content filter, lazy/LQIP
  class-uploader.php           enqueues File Uploader, config, media modal + block editor integration (PHP side)
  class-sync.php               background sync queue (WP-Cron + REST batches), WP -> Uploadcare, offload
  class-rest-controller.php    /uploadcare/v1/* routes
  class-webhooks.php           inbound webhook receiver (signature-verified) + registration
  class-video.php              adaptive streaming: HLS probe + cache, <uc-video> rendering, MP4 fallback
  class-blocks.php             core/image extension (server render), uploadcare/image block
  class-shortcodes.php         [uploadcare] image shortcode
  class-site-health.php        Site Health tests + debug info
  class-legacy-migration.php   v3 meta/option migration
  class-uninstaller.php        standalone cleanup used by uninstall.php (multisite-aware)
  class-cli.php                `wp uploadcare ...`
  class-log.php                debug log ring buffer
  admin/
    class-admin.php            menu, React settings app mount, notices, plugin links
    class-media-library.php    columns, filters, bulk/row actions, attachment fields, Browse Uploadcare page
src/                           JS/React sources built by @wordpress/scripts into build/
  admin/                       settings app
  media/                       media modal tab + Media Library button + attachment details panel
  editor/                      block editor: editor.MediaUpload override, core/image inspector panel
  block/                       uploadcare/image block
assets/vendor/uploader/        File Uploader IIFE bundle + CSS + locales (copied from node_modules by bin/copy-uploader.mjs)
```

## Data model

Post meta on attachments:

| Key | Meaning |
|---|---|
| `_uploadcare_uuid` | file UUID (source of truth) |
| `_uploadcare_cdn_url` | base CDN URL, no ops |
| `_uploadcare_ops` | per-attachment base operations (e.g. from the cloud image editor), applied before global ops |
| `_uploadcare_file_info` | compact normalized file info (size, mime, width, height, format…) |
| `_uploadcare_status` | synced / pending / error / unlinked |
| `_uploadcare_error` | last sync error |
| `_uploadcare_has_local` | '1' when a local original exists |
| `_uploadcare_delivery_disabled` | per-asset "deliver from WordPress" |
| `_uploadcare_source` | uploader / sync / import / legacy / webhook |

Legacy v3 keys (`uploadcare_uuid`, `uploadcare_url`, `uploadcare_url_modifiers`) are migrated on upgrade.

Sync queue: custom table `{prefix}uploadcare_queue` (attachment_id, status, attempts, error, timestamps).

## URL pipeline

`Delivery::build()` composes: `[attachment ops] + [size op: resize/scale_crop/smart_resize] + [global: format, quality, progressive, strip_meta, autorotate] + [custom ops]`
and appends the original filename when enabled. Hook points:

- `wp_get_attachment_url` → full-size CDN URL (bounded by `preview/{max}x{max}` so `strip_meta` etc. apply)
- `image_downsize` → per-size CDN URLs for registered sizes (hard-crop sizes use `scale_crop/.../smart` when smart crop is on)
- `wp_calculate_image_srcset` / `wp_calculate_image_srcset_meta` → width-based srcset from `delivery_srcset_widths`
- `wp_image_file_matches_image_meta` → true for CDN URLs
- `wp_content_img_tag` → rewrites hard-coded `<img>` in content (via `WP_HTML_Tag_Processor`), adds LQIP
- `wp_prepare_attachment_for_js` → CDN URLs in the media modal
- optional output buffer (`delivery_rewrite_full_page`) → maps any remaining local upload URL to its CDN counterpart

Verified against the live CDN (2026-10-24): `quality/smart` OK, `format/avif` 400 (use `format/auto`),
`strip_meta` requires a preceding core op, prefixed `https://<base36(sha256(pubkey))[:10]>.ucarecd.net` serves all projects.

## REST routes (`/wp-json/uploadcare/v1`)

| Route | Cap | Purpose |
|---|---|---|
| `GET/POST settings` | manage_options | read (masked) / write settings |
| `POST connection/test` | manage_options | validate keys, detect CDN host |
| `POST attachments` | upload_files | create attachment(s) from uploader output |
| `POST attachments/{id}/ops` | edit_post | save per-attachment ops (cloud editor result) |
| `POST attachments/{id}/sync|unlink|restore|offload|toggle-delivery` | edit_post | per-asset actions |
| `GET sync/status`, `POST sync/start|run|stop|retry` | manage_options | bulk sync |
| `GET files` | upload_files | browse project files (import UI) |
| `POST files/import` | upload_files | import UUIDs as attachments |
| `GET token` | upload_files | short-lived Upload API JWT for signed uploads (`Cache-Control: no-store`) |
| `POST webhook` | public + HMAC | inbound webhooks |
| `GET log`, `DELETE log` | manage_options | debug log |
