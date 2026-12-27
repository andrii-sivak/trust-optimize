---
title: 'Queue the duplicates of an uploaded image (#62)'
type: 'bugfix'
created: '2026-12-27'
status: 'in-review'
baseline_commit: '4fe827fc7f94d17cf4de84f2123d50df74bbf6b1'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/planning-artifacts/architecture/architecture-trust-optimize-2026-11-16/ARCHITECTURE-SPINE.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** WPML and Polylang keep one attachment per language for one file. An upload queues only the uploaded attachment, so the other languages are served without `<picture>` until a bulk sync.

**Approach:** Queue every attachment that has the same file, right after the uploaded one. They take over its finished variants (#58), so nothing is encoded twice in the normal case. Catch duplicates created later when they get their file and metadata.

## Boundaries & Constraints

**Always:**
- Duplicates are image attachments with exactly the same `_wp_attached_file`, compared by bytes. Any number of them.
- **Upload or replaced source** (`wp_generate_attachment_metadata`, priority 20): plan and queue the attachment itself with the supplied metadata, as now. Then plan and queue each duplicate from its own saved metadata, in ID order.
- **Late duplicate** (`added_post_meta` for `_wp_attached_file` or `_wp_attachment_metadata`): once the attachment has both, plan and queue it if another attachment has a variant row, in any status, whose source is this file. The order of the two keys must not matter.
- Use the existing planning, compare-and-set and scheduling (`plan_and_enqueue()`), so pause, attempts and deduplication behave as for any upload.
- A site without duplicates gets one extra query per generated image metadata, and none for files the plugin does not convert.

**Never:**
- Queue other attachments from a conversion result, a sync, a bulk job or the Maintenance task.
- Call WPML or Polylang APIs, add a public hook, setting, option, column or WP-CLI/REST change, or bump the version.
- Change how a variant is accepted, encoded, deleted or served.

## I/O & Edge-Case Matrix

| Scenario | Input / State | Expected |
|---|---|---|
| Five languages | A uploaded; B–E have the same file and metadata | five tasks, A first; after the queue all are `optimized` with the same files; each file encoded once |
| No duplicates | A uploaded | one task |
| Similar name | B has `Photo.jpg`, A has `photo.jpg` | B is not touched |
| Not an attachment | another post type has the meta value | not touched, no state row |
| Not convertible | PDF or SVG | no duplicate lookup |
| Duplicate without metadata yet | B has the file only | nothing breaks; B is queued when its metadata arrives |
| Late duplicate, either key order | A `optimized`, B created now | B queued at once; takes over the files without encoding |
| Late duplicate while A is still queued | A has `pending` rows | B queued |
| Late duplicate of an unknown file | no variant rows for the file | not queued |
| New upload itself | the keys of A are added, no rows for the file | no early task; exactly one task after the filter |
| Source replaced in place | A and B `done`, new file size, filter runs for A | both queued; both end with the new file's data |
| Failing variant | every encode fails for A and B | after the queue ran, no task is pending |
| Removed on purpose | A and B `done`, variants of B removed | B is not queued again by later queue or Maintenance runs |
| Filter runs twice | same metadata again | no second task, nothing encoded again |

</frozen-after-approval>

## Code Map

- `includes/queue/ConversionQueue.php` -- `register()` l.95, `handle_new_metadata()` l.107, `plan_and_enqueue()` l.120. Both triggers belong here. `added_post_meta` passes `$meta_id, $object_id, $meta_key, $meta_value` and fires for every post meta: compare the key first and return.
- `includes/storage/AttachmentRepository.php` -- add the lookup of attachments by file. Join `posts` for `post_type = 'attachment'`; compare the value again in PHP, because the column ignores case and accents. Pattern for the query: `FileOwnership::is_attachment_file()`.
- `includes/storage/VariantRepository.php` -- `find_by_source_path()` l.305 is exact and indexed; reuse it for the late duplicate.
- `includes/planning/VariantPlanner.php` -- `is_convertible_mime()` is the check for "does not convert". Do not change planning.
- Facts:
  - WPML copies the metadata to duplicates inside the same filter at priority 10, but only while a duplicate has no `file` in its metadata. Uploads whose sizes are created in the browser run the filter twice, so there the duplicates keep the first metadata, without sizes (see Design Notes). Core clears the meta cache before `added_post_meta`.
  - WPML and Polylang add `_wp_attachment_metadata` before `_wp_attached_file` on a late duplicate; core uploads do it the other way round.
  - `update_post_meta()` on a missing key fires `added_post_meta`, not `updated_post_meta`.
  - Tasks have the same priority, so Action Scheduler runs them in creation order. With several runners a file may be encoded twice; the result stays correct (#58).
  - Cleanup deletes the state row of an attachment, so "no row" also means "removed on purpose".
- Wiring: if `ConversionQueue` needs `VariantRepository`, pass it in the constructor from `includes/core/Plugin.php` l.154 and update every `new ConversionQueue(` in tests.

## Tasks & Acceptance

**Execution:**
- [x] `includes/storage/AttachmentRepository.php` -- lookup of attachments with the same file; tests in the matching repository test
- [x] `includes/queue/ConversionQueue.php`, `includes/core/Plugin.php` -- both triggers
- [x] `tests/Integration/DuplicatedMediaQueueTest.php` -- one test per matrix row, through the real filter and meta functions and the real queue runner. Simulate WPML with a filter at priority 10 that adds the duplicates' metadata
- [x] `CHANGELOG.md` -- one entry under `[Unreleased]` / Fixed

**Acceptance Criteria:**
- Given any row of the matrix, then a test covers it and fails when the rule behind it is removed.
- Given the existing upload, regeneration, pause and shared-variant tests, when the change is applied, then they pass without weaker assertions.

## Implementation Notes

- Commits: `3c56827` (public MIME check), `7f094de` (both triggers), then tests and the known limit after the review.
- Checked on a local copy of a WPML 4.6.3 site (WordPress 7.2, two languages): an upload queued both attachments, both got the same 10 WebP files and `<picture>`; a duplicate created later through WPML was queued at once and took over the files (same inode and time). AVIF was not covered: the local encoder fails.

## Spec Change Log

## Review Triage Log

| Finding | Decision |
|---|---|
| Browser-side uploads (block editor, WordPress 7.1+): WPML 4.6.3 leaves the duplicates without sizes | Confirmed on the site copy through REST. The cause is the duplicate's saved metadata, not the queue. Recorded as a limit and deferred; a fix changes planning and needs the owner |
| WPML may leave an empty metadata value, so a later write fires `updated_post_meta` | Accepted: the upload filter queues that duplicate; no path found where it does not |
| Two rules of the late trigger had no failing test | Fixed; both tests fail without their rule |
| The WPML stand-in overwrote metadata that WPML keeps | Fixed |
| A failed SELECT on a network site without tables | Accepted: nothing is queued and the save continues |
| Regenerating F files in L languages plans F·L² times | Accepted: tasks do not multiply, and planning is small next to regeneration |

## Design Notes

Accepted limits:
- A file that kills workers now uses up the attempts of every duplicate, as a bulk sync already does.
- Duplicates that already exist without variants are not found by this change; one bulk sync covers them.
- With WPML 4.6.3 and sizes created in the browser, a duplicate's metadata has no `sizes`. Its full-size file gets variants; an `<img>` of another size with the duplicate's ID stays plain. A bulk sync reads the same metadata and does not help.
