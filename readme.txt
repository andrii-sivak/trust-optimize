=== TrustOptimize ===
Contributors: andreysivak
Tags: webp, avif, images, performance, optimization
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.1.2
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Converts WordPress image sizes to WebP and AVIF on your own server and serves them through picture elements.

== Description ==

TrustOptimize creates WebP and AVIF copies of every JPEG and PNG size that WordPress generates and serves them to browsers that support them. The originals are never modified or replaced.

= Features =

* **WebP and AVIF conversion** of every size WordPress generates for JPEG and PNG uploads. Which formats the server can write is detected automatically.
* **`<picture>` on top of WordPress' own `srcset`**: the `<source>` elements reuse the `srcset` and `sizes` that WordPress calculates, only the URLs and the `type` change, so crops and responsive sizes stay correct. A format is offered only when it has a finished variant for every size listed in the `srcset`; otherwise the original `<img>` is left untouched.
* **Background conversion** with Action Scheduler: uploads return immediately, one task per image, a failing image does not block the others.
* **Bulk conversion and removal** of the whole media library from the TrustOptimize admin page or WP-CLI, with progress, pause, resume and cancel.
* **Safe by design**: a converted file is written to a temporary file and renamed, a variant that is not smaller than its source is not kept, huge images and low disk space pause the work instead of failing the server. A file that another attachment still uses, and the original file of another attachment, is never deleted or overwritten.
* **Site Health tests** for background tasks, supported image formats and free disk space.
* **WP-CLI**: `wp trust-optimize` (inventory, sync, status, pause, resume, cancel, remove, sync-attachment, remove-attachment).
* **REST API** for the Media Library status column and bulk jobs.
* No external services: all processing happens on your server.

Variants are stored next to the original and named after it with the format appended: `photo.jpg` gets `photo.jpg.webp` and `photo.jpg.avif`.

= Requirements =

* PHP 8.0 or newer
* WordPress 7.0 or newer
* MySQL 5.7 or newer, or MariaDB 10.3 or newer
* GD or Imagick with WebP (and optionally AVIF) support

= Privacy Notice =

TrustOptimize processes images locally on your server and does not send any data to external services.

== Installation ==

1. Install the release archive (it contains its dependencies) or upload the `trust-optimize` folder to `/wp-content/plugins/`. When you work from a git checkout, run `composer install --no-dev` in the plugin folder.
2. Activate the plugin through the 'Plugins' menu.
3. Open the TrustOptimize page, check the formats and quality, and start a bulk conversion for the images that are already in your library.

== Frequently Asked Questions ==

= Does this plugin send my images to an external service? =

No. Everything happens on your server.

= Which images are converted? =

JPEG and PNG attachments and all their generated sizes. WebP and AVIF originals, GIF and other types are not converted. Originals are never changed or compressed.

= Which formats does my server support? =

TrustOptimize asks WordPress which formats its image editor (GD or Imagick) can write and stores the answer. If a conversion proves that a format does not work, the format is switched off for that environment and a notice is shown. See Tools > Site Health for the check.

= Why was an image not converted? =

Typical reasons, shown in the Media Library and by `wp trust-optimize status`: the converted file would not be smaller than the original (`not_smaller`), the image exceeds the pixel limit, the image dimensions cannot be established (`unknown_dimensions`), the source file is missing, the image editor refused the configured quality (`quality_failed`), or free disk space is below the threshold and the work is paused. The limits are the settings "Largest image to convert" and "Minimum free disk space".

= The conversion does not run, or runs slowly =

Conversion runs in Action Scheduler tasks that are started by WP-Cron, which needs site visits. On a production site run the queue from the system cron every minute:

`* * * * * cd /path/to/site && wp action-scheduler run --quiet`

If neither WP-Cron nor a system cron runs the queue, a worker that died leaves its task claimed and nothing else is converted. The Bulk optimization tab and the admin notices then show that the queue looks stuck (no task has finished for 15 minutes, or a task has been running for that long). Start the queue as above, then resume the paused job: a job that was resumed while the queue is stuck stays running and continues by itself once the queue runs again.

= An admin notice says the bulk job is paused =

When a bulk job is paused for any reason except your own Pause (it stopped responding, the plugin was deactivated, the disk is almost full, or the reason is unknown), a notice names the reason and the last error and has a Resume button. Fix the cause shown, then resume.

= An admin notice says an attachment is held by a conversion =

A conversion that was started from WP-CLI or REST, one that started before an update of the plugin, or a publication that could not finish its last write is never ended automatically: the age of its record does not prove that its process has ended. The notice names the attachment and since when it is held. Make sure that process has ended or stop it, then run:

`wp trust-optimize release <id>`

The command first shows the attempt and the command that confirms it; run that command to free the attachment. It never deletes or overwrites a file. A file at a variant path that may already be the new version is kept, is not served while its record is not done, and the next conversion reports it as `target_exists_foreign`, unless another attachment shares the file and has a finished record of it.

= How do I use it on a multisite network? =

Activate the plugin for the network. Every site has its own settings, its own database tables (`{prefix}trust_optimize_*`), its own queue and its own uploads folder (`uploads/sites/N`). A site creates its tables on its first request after activation.

The queue of a site is processed only in the context of that site. The system cron of a network must therefore visit every site, otherwise only the main site is processed:

`wp site list --field=url | xargs -I{} wp action-scheduler run --url={} --quiet`

= Does this plugin work with CDNs? =

Yes, when the CDN serves the uploads directory under the same path as your site, for example `https://cdn.example.com/wp-content/uploads/...`. Add the CDN host:

`add_filter( 'trust_optimize_cdn_hosts', fn( $hosts ) => array_merge( $hosts, array( 'cdn.example.com' ) ) );`

The CDN has to serve `.webp` and `.avif` files from the same origin. If it rewrites image URLs itself, switch the delivery off for it with the `trust_optimize_should_render` filter.

= WebP files are served as image/jpeg =

The converted files are named `photo.jpg.webp`. A server that does not know the `.webp` extension takes the type from `.jpg`. Visitors still see the images, but a CDN or a proxy can rely on the wrong header. Check one file:

`curl -I https://example.com/wp-content/uploads/2026/01/photo.jpg.webp`

If `Content-Type` is not `image/webp`, add this to `.htaccess` on Apache, outside the blocks that WordPress and other plugins manage:

`<IfModule mod_mime.c>
AddType image/webp .webp
AddType image/avif .avif
</IfModule>`

On other servers map the `.webp` and `.avif` extensions to these types in the server configuration, then purge the CDN cache.

= Does it change lazy loading? =

No. `loading`, `fetchpriority` and `decoding` stay as WordPress sets them, so the largest image of a page is not delayed. The setting "Force lazy loading" adds `loading="lazy"` to images that have no `loading` attribute and are not `fetchpriority="high"`. To change a single image use the standard `$attr` argument of `wp_get_attachment_image()`, or the `trust_optimize_img_attributes` filter.

= I changed the settings while a bulk conversion was running. =

Images processed after the change use the new settings; images processed before it keep their variants. Run the conversion again (the TrustOptimize page or `wp trust-optimize sync`) to bring the whole library in line with the current settings.

= What happens on uninstall? =

By default nothing is deleted. With the setting "Remove data on uninstall" the plugin deletes the generated variants, its tables and options (on a network: for every site that has the setting on).

If the removal of the files could not be finished in one request, the tables and options are kept, and the option `trust_optimize_pending_cleanup` records how many files remain. Install and activate the plugin again, run "Remove optimized files" on the Bulk optimization tab of the TrustOptimize page (or `wp trust-optimize remove --all --yes --wait`) and delete the plugin once more.

= Uninstall on a large multisite network =

Deleting the plugin from the network admin cleans up every site in one web request, with a limited amount of work per site. If the request is interrupted (for example by a time limit), the sites that were not reached keep all their data, and nothing is deleted half-way: a site's tables and options are dropped only after its generated files are gone. Delete the plugin again to continue.

On a large network run the removal from the command line, where a web request's time limit does not apply, and repeat the command if it was interrupted:

`wp plugin uninstall trust-optimize --deactivate`

Sites without the setting "Remove data on uninstall" are left untouched. If `trust_optimize_pending_cleanup` remains on a site afterwards, see "What happens on uninstall?" above.

= How do I record conversion diagnostics? =

On by default. Settings has a checkbox, "Keep diagnostic logs". The option is `trust_optimize_diagnostics`, separate from the other settings. A missing option and the stored string `1` are on. The stored string `0` is off, and that off stays after a plugin update. Turning it off stops new diagnostic measurements and new log lines. Files already written stay. Periodic cleanup on administrator visits still deletes files more than 60 days after their last write. The files are under `uploads/to-logs` (on a network, that site's uploads folder), with limits of 512 MiB per site and 8 MiB per file. Files rotate at the file limit; reaching the site limit deletes the oldest files sooner. The plugin adds `.htaccess`, `web.config` and `index.php` that deny access, and it never prints a URL of those files. A server that serves `uploads/` as static files and ignores those deny files can still expose the directory; that residual risk is accepted. Uninstall with "Remove data on uninstall" deletes `to-logs` only when that request also drops the site's options.

= Settings =

* Keep diagnostic logs (on by default, including when the option has not been saved yet).
* Serve optimized images (on by default): the `<picture>` delivery.
* Create WebP / Create AVIF, and the quality of each (1-100, defaults 85 and 80). A changed quality applies to images converted from then on.
* Force lazy loading (off by default).
* Largest image to convert, in megapixels (default 50): larger images are skipped without being decoded.
* Minimum free disk space in MB (0 = automatic: the larger of 1 GB and 5% of the volume).
* Remove data on uninstall (off by default).
* Reset to Defaults.

= WP-CLI =

* `wp trust-optimize inventory` – counts per type, state and variant status.
* `wp trust-optimize sync [--yes] [--wait] [--now] [--batch-size=<n>]` – convert the library.
* `wp trust-optimize status | pause | resume | cancel` – show and control the bulk job. Pause parks the attachments that are already queued until Resume; `resume` warns while the queue looks stuck.
* `wp trust-optimize release <id> [--attempt=<token|legacy> --since=<datetime> --lease=<datetime|none>]` – free an attachment held by a conversion that nothing else will end (see the FAQ). Without options it only shows the attempt.
* `wp trust-optimize remove --all --yes [--wait]` – delete all variants.
* `wp trust-optimize sync-attachment <id>` and `remove-attachment <id>` – one image.

= REST API =

All routes are under `/wp-json/trust-optimize/v1/`. The status route needs the capability `upload_files`, every other route `manage_options`.

* `GET /images/status?ids=1,2,3` – status of several attachments.
* `GET /status`, `POST /bulk/inventory`, `POST /bulk/start`, `GET /bulk/status`, `POST /bulk/{pause|resume|cancel}` – library status and bulk jobs.
* `POST /image/{id}/sync`, `POST /image/{id}/remove` – one attachment.

The bulk job object of the REST API and of `wp trust-optimize status` includes `pause_reason` (`user`, `deactivated`, `low_disk_space`, `stopped`, `unknown`; null unless the job is paused), `queue_signals` (a list of `stuck_claim` and `no_progress` while a job is active, empty otherwise; diagnostics only; `wp trust-optimize status` prints it as a comma-separated string) and no longer includes `profile_hash`.

Errors of the REST API: `trust_optimize_schema_pending` (503: the database update has not finished; syncs, bulk start and resume wait for it), `trust_optimize_attachment_busy` (409, from `POST /image/{id}/sync`: a conversion holds the attachment; the data carries `source` and `since`), `trust_optimize_disk_low` (409: resume refused on a full disk), `trust_optimize_resume_failed` and `trust_optimize_start_failed` (500: Action Scheduler did not accept the job's task; a failed start fails the job and frees the library).

= Hooks =

Filters:

* `trust_optimize_should_render` ( bool $render, string $context, int $attachment_id ) – turn the `<picture>` delivery off for an image.
* `trust_optimize_img_attributes` ( array $attrs, int $attachment_id, string $context ) – attributes set on the `<img>`; `null` or `false` removes an attribute.
* `trust_optimize_cdn_hosts` ( string[] $hosts ) – extra hosts that serve the uploads directory.
* `trust_optimize_webp_quality` and `trust_optimize_avif_quality` ( int $quality ) – quality of new variants. It is applied to the file even when another plugin filters `wp_editor_set_quality`.
* `trust_optimize_max_pixels` ( int $pixels ) – largest image that is converted.
* `trust_optimize_min_free_disk_bytes` ( int $bytes ) – free space below which conversion pauses.
* `trust_optimize_worker_time_budget` ( float $seconds ) – time one task works before it continues in a new task (default 20).
* `trust_optimize_bulk_batch_size` ( int ) – attachments queued per producer run (default 25).
* `trust_optimize_bulk_max_pending` ( int ) – pending tasks the bulk job keeps queued (default 200).
* `trust_optimize_bulk_time_budget` ( int $seconds ) – time of one producer run (default 20).
* `trust_optimize_bulk_stale_after_seconds` ( int ) – seconds without progress after which a running job is considered stale (default 900, at least 60). It also sets how long the automatic recovery waits before it ends a conversion attempt whose worker died: this value, but never less than 900 seconds. Raise it when single conversions take long: a higher value gives slow encodes time, and delays the recovery of an attempt that really died. An encode that outlasts the value can still be recovered while its PHP process lives. `wp trust-optimize release`, the held-attempt notice and the queue warnings keep their own 900 seconds. A job that was resumed while the queue is stuck is not stopped again for the same stoppage.
* `trust_optimize_uninstall_cleanup_batch_size` ( int ) – attachments cleaned per step on uninstall (default 100).
* `trust_optimize_uninstall_cleanup_max_records` ( int ) – attachments cleaned per site in one uninstall request (default 5000).
* `trust_optimize_uninstall_cleanup_max_seconds` ( float ) – time one uninstall request spends per site (default 20).

== Screenshots ==

1. Overview: how many images are optimized and how much smaller the AVIF and WebP files are.
2. Bulk optimization of the existing library with progress, pause and resume.
3. Settings: delivery, formats and quality, safety limits.
4. Optimization status of every image in the Media Library.
5. The page serves AVIF or WebP through picture elements; the original img and its srcset stay untouched.
6. Site Health checks for background tasks, image formats and disk space.

== Changelog ==

= 1.1.2 =
* Fixes new uploads on sites with duplicated media (WPML, Polylang): an uploaded or replaced image is now optimized for every language by itself, without a bulk conversion. A translation of the image created later is picked up too.
* Images uploaded before this update still need one bulk conversion.
* See CHANGELOG.md in the plugin for the complete list.

= 1.1.1 =
* Fixes duplicated media (WPML, Polylang), a regression in 1.1.0: attachments that share one source file now share its WebP and AVIF files. Before, only one of them was served through `<picture>`.
* Removing the variants of one of these attachments keeps the files the others still use.
* Saved bytes in the statistics count a shared file once.
* Existing sites: run a bulk conversion once and clear the page cache. Finished files are taken over without encoding them again.
* See CHANGELOG.md in the plugin for the complete list.

= 1.1.0 =
* Requires WordPress 7.0 or higher. Upgrades the database schema to 1.2.0, including removal of unused bulk job columns.
* Safer conversion ownership and file publication, dead worker recovery, and bulk Pause/Resume that parks queued attachments.
* Conversion diagnostics with retention limits and a setting to stop new logging; a saved off setting survives updates.
* Fixes upload intermediate sizes, configured encoder quality, UTC job timestamps and documented WP-CLI command names.
* Existing variants are not automatically reprocessed. To apply encoder quality, remove optimized files and convert again.
* Downgrading plugin files alone is unsupported after migration. Restore a consistent backup of both files and database.
* See CHANGELOG.md in the plugin for the complete list.

= 1.0.0 =
* First public release.
* WebP and AVIF conversion of every JPEG and PNG size WordPress generates, delivered through `<picture>` on top of the core `srcset`.
* Background conversion with Action Scheduler, bulk conversion and removal with pause and resume, WP-CLI, REST API, Site Health tests.
* Safe by design: originals and files of other attachments are never overwritten or deleted.
* See CHANGELOG.md in the plugin for the complete list.

== Upgrade Notice ==

= 1.1.2 =
New uploads are optimized for all languages by themselves on sites with duplicated media (WPML, Polylang). Run a bulk conversion once for older images and clear the page cache. No database changes.

= 1.1.1 =
Fixes missing WebP and AVIF images on sites with duplicated media (WPML, Polylang). Run a bulk conversion once after the update and clear the page cache. No database changes.

= 1.1.0 =
Requires WordPress 7.0+. Migrates the database to schema 1.2.0 and drops unused job columns. Back up files and database together; downgrade requires restoring both. Existing variants are not automatically reprocessed: remove optimized files and convert again to apply encoder quality.

= 1.0.0 =
First public release.

== Development ==

TrustOptimize is developed on GitHub. If you want to contribute, please visit:
https://github.com/andrii-sivak/trust-optimize
