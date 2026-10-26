=== Uploadcare ===
Contributors: uploadcare
Tags: image cdn, image optimization, file uploader, webp, avif
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 4.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The complete infrastructure behind every file on your WordPress site: upload, store, transform and deliver media from one plugin.

== Description ==

Uploadcare is the complete infrastructure behind every file on your WordPress site. Upload, store, transform and deliver media from one plugin, all wired up and ready to ship.

**Upload from anywhere.** The Uploadcare File Uploader lets you and your authors add files from a device, a link, the camera, Google Drive, Google Photos, Dropbox, OneDrive, Box and more. It handles files of any size with resumable multipart uploads, and includes a built-in image editor for cropping, rotation and filters.

**Faster images automatically.** Every image is delivered from the Uploadcare CDN in the best format the visitor's browser supports (AVIF, WebP, JPEG), compressed with smart quality, stripped of metadata and resized for each screen. WordPress no longer needs to generate and store thumbnails on disk.

**Adaptive video.** Videos in the Video block and [video] shortcode stream from the Uploadcare CDN in the quality that fits each viewer's screen and connection, using the Uploadcare video player. If a project doesn't have adaptive streaming turned on, videos keep playing the original file from the CDN.

**Smart cropping.** Hard-cropped sizes such as thumbnails keep faces and the main subject in frame instead of cutting the center.

**Works with your existing library.** Sync your existing media to Uploadcare in the background, import files already in your Uploadcare project, and keep both sides in step with signed webhooks.

**Safe by design.** Your posts are never rewritten in the database. CDN URLs are produced at render time, so turning delivery off switches back to local files instantly. By default a local copy of every file is kept, so your site keeps working even without the plugin. If you choose to free up disk space, local copies can be restored at any time.

= Features =

* Uploadcare File Uploader in the media modal, the Media Library screen and the block editor
* Uploadcare Image block with smart crop, AI face crop, filters, enhance, sharpen, blur, rounded corners and more
* Uploadcare image editor for images already in the Media Library: crop, rotate, tuning and filters. Edit from the Media Library to change an image everywhere, or from the Image block to change it in one post. Originals are never modified.
* Uploadcare transformations panel on the core Image block, with a live preview
* Automatic AVIF/WebP, smart quality, progressive JPEG and metadata stripping
* Responsive srcset generated from the CDN; no thumbnails stored on disk
* Native lazy loading, with an optional blurred placeholder (LQIP)
* Optional conversion of animated GIFs to video
* Adaptive video streaming (HLS) with the Uploadcare video player: quality picker, picture-in-picture, poster frames, automatic fallback to the original file
* Multipart upload for large files such as videos
* Optional whole-page rewriting for page builders and CSS backgrounds
* Background sync of the existing media library, driven by WP-Cron or the browser
* Import from your Uploadcare project into the Media Library
* Storage modes: Uploadcare plus local copy, or Uploadcare only, with one-click restore
* Per-file "serve from WordPress" switch, exclusion patterns and per-file CDN transformations
* Signed uploads with short-lived tokens, signed REST requests and signature-verified webhooks
* Optional signed delivery URLs with expiring tokens
* Tags on every upload, and search across your Uploadcare project when importing files
* Remove background from any image, saved as a new image
* Site Health checks, WP-CLI commands and a debug log
* Automatic migration from version 3 of this plugin

= Third-party service =

This plugin connects to [Uploadcare](https://uploadcare.com), a file handling and delivery service, to upload, store, transform and deliver your files. Data is sent to Uploadcare when you upload files, sync your media library, or when visitors load images served from the Uploadcare CDN.

* Upload API: upload.uploadcare.com
* REST API: api.uploadcare.com
* CDN: *.ucarecd.net, ucarecdn.com, or your custom domain
* Social sources: social.uploadcare.com (only when you use Google Drive, Dropbox and similar sources)

[Terms of Service](https://uploadcare.com/about/terms/) · [Privacy Policy](https://uploadcare.com/about/privacy-policy/)

== Installation ==

1. Install and activate the plugin.
2. Go to **Uploadcare → Settings** and paste your public and secret keys from the [Uploadcare dashboard](https://app.uploadcare.com/).
3. Click **Connect**. New uploads go through Uploadcare immediately.
4. Optional: open **Media sync** and click **Sync all media** to move your existing library to the CDN.

You can also define keys in wp-config.php:

`define( 'UPLOADCARE_PUBLIC_KEY', 'your_public_key' );`
`define( 'UPLOADCARE_SECRET_KEY', 'your_secret_key' );`

== Frequently Asked Questions ==

= What happens if I deactivate the plugin? =

With the default storage mode, every file also exists locally, so your site keeps working with normal WordPress URLs. If you use "Uploadcare only" mode, restore local copies first from **Media sync** or with `wp uploadcare restore`.

= What happens when I delete the plugin? =

Its settings, API keys, logs and sync queue are removed. Links between your media and Uploadcare files are kept, so reinstalling reconnects everything; you can opt in to removing them under Settings → Advanced. Files on Uploadcare are never deleted.

= Does it change my post content? =

No. URLs are rewritten when a page is rendered. Nothing is written to your posts.

= Does it work with page builders? =

Images inserted through WordPress functions are handled automatically. For builders that output image URLs in custom markup or CSS backgrounds, enable **Rewrite the whole page** under Image delivery.

= Can I use my own domain for the CDN? =

Yes. Set up a custom CNAME with Uploadcare and enter it under **Image delivery → Custom CDN domain**.

= Is there a command line interface? =

Yes: `wp uploadcare status`, `sync`, `import`, `offload`, `restore`, `unlink`, `url` and `migrate-legacy`.

== Screenshots ==

1. Upload from your device, a link, the camera or cloud storage with the Uploadcare File Uploader.
2. Image delivery settings: automatic AVIF/WebP, smart quality and responsive sizes.
3. Sync your existing media library to Uploadcare in the background.
4. Uploadcare transformations and the Edit button on the Image block.
5. Crop, rotate, tune and filter images with the Uploadcare image editor.

== Changelog ==

= 4.0.0 =
* Complete rewrite.
* New: Uploadcare File Uploader 1.35 (web components) bundled with the plugin; replaces the deprecated jQuery widget.
* New: CDN delivery with AVIF/WebP, smart quality, responsive srcset and smart cropping.
* New: Adaptive video streaming with the Uploadcare video player (uc-video 0.5.1, bundled).
* New: Multipart upload for files over 25 MB.
* New: Background media library sync, import, offload and restore.
* New: Uploadcare Image block and transformations panel for the Image block.
* New: Uploadcare image editor in the Media Library (site-wide edits) and the Image block toolbar (per-post edits).
* New: Signed uploads use short-lived JWT tokens; optional signed delivery URLs.
* New: Upload tags, project search in Browse files, and Remove background.
* Infected files are detected from virus scan results in file.info_updated webhooks.
* New: Webhooks, Site Health checks, WP-CLI commands.
* Migrates settings and attachments from version 3 automatically.

== Upgrade Notice ==

= 4.0.0 =
Complete rewrite with a new uploader and CDN delivery. Settings and existing Uploadcare attachments are migrated automatically.
