---
title: 'Let duplicated media share one variant file (#58)'
type: 'bugfix'
created: '2026-12-26'
status: 'in-progress'
baseline_commit: '9b216e057f966f73d5fef437cda4520269fac321'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/planning-artifacts/architecture/architecture-trust-optimize-2026-11-16/ARCHITECTURE-SPINE.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** WPML and Polylang duplicates are separate attachments with the same source file, so their variants have the same path. Since 1.1.0 the converter trusts only the hash in the converting attachment's own row. The second attachment ends `failed` / `target_exists_foreign`, and its images are served without `<picture>`.

**Approach:** A file is ours when any variant row recorded its hash (AD-13). A worker that finds a current shared file takes over its data without encoding. Writer, cleanup, delivery by URL and saved bytes follow the same rule. No schema change.

## Boundaries & Constraints

**Always:**
- **Accept.** The donor is a `done` row of another attachment with the same `relative_path`, `source_relative_path` and format, `file_hash` equal to the file's hash, `source_file_size` equal to the current source size, and `quality` equal to the requested one. The target must not be the original of an attachment. The own row goes `processing` → `done` through the token-guarded transition with the donor's `relative_path`, `width`, `height`, `quality`, `file_size`, `source_file_size`, `file_hash` and `reason`.
- Look for a donor twice, each time after the own row reserved the path and with a fresh query: before the editor is opened, and under the lease right before publishing. The second time, delete the temporary file and release the lease.
- **Replace.** Without a donor, the target may be replaced when its hash equals the own row's hash or that of any other row with the path. Resolve this again right before publishing. After the rename and before the own `done` write, copy the new file's data (the columns above except `relative_path`) to the other `done` rows of the path.
- **Delete.** When rows are being removed, a `done` row first becomes `failed` / `delete_failed`; only then are other owners looked up. If other rows have the path and the own hash matches the file, copy that hash to them and keep the file (`shared_file`). A database error on that first write keeps the file and the row, and is reported as `delete_failed`.
- The converter's own discard (`not_smaller`, `row_gone`) hands the hash over in the same way when it leaves the file to other rows.
- Copies to other rows change neither `status` nor `updated_at`, and drop the variant cache of each attachment they touch.
- **Delivery by URL.** Use the lowest attachment ID with a servable row for the path; if there is none, the lowest ID.
- **Statistics.** Saved bytes count each `relative_path` once per format. All other numbers stay per attachment or per row.

**Never:**
- Accept, replace or delete a file that no row's hash confirms. It stays `failed` / `target_exists_foreign`.
- Call WPML or Polylang APIs, add a path lock, a column, a hook, a setting or a migration.
- Queue duplicates on upload, reuse a neighbour's `not_smaller`, or bump the version. These are separate changes.

## I/O & Edge-Case Matrix

A and B are attachments with one source. H1 and H2 are file hashes.

| Scenario | Input / State | Expected | Error handling |
|---|---|---|---|
| Accept | A `done` H1, file H1, B `pending` | B `done` with A's data; no editor opened; file unchanged | own write did not land: `row_gone`, file untouched |
| Previously failed | B `failed` / `target_exists_foreign`, then sync B | B `done`, as above | — |
| Foreign file | file H2, no row has H2 | B `failed` / `target_exists_foreign`; bytes unchanged | — |
| Reserved only | A `processing`, path set, no hash; file exists | as "Foreign file" | — |
| Quality changed | A and B `done` at 80, setting 60, sync A, then B | A encodes and replaces; B's row describes the new file at once; sync B encodes nothing | — |
| Source replaced in place | both rows H1, new source size, sync A, then B | A replaces the file and B's row describes it; sync B encodes nothing | — |
| Neighbour publishes during encode | target appears with A `done` before B publishes | B `done` with A's data; no temporary file left; lease released | — |
| Not smaller | A and B H1; A re-encodes and is not smaller | A `skipped`; file and B unchanged | — |
| Delete A, then B | both `done` H1 | first: file kept, `shared_file`, B still served; second: file deleted | — |
| Neighbour without a hash | A `done` H1, B has the path and a NULL hash; delete A, then B | B gets H1; then the file is deleted | — |
| Delete A while B accepts | B looks for a donor after A left `done` | no donor; file kept, because B reserved the path | — |
| Image without an ID | A has no servable row, B has | `<picture>` from B | — |
| Saved bytes | A and B `done`, 1000 → 400 | 600, not 1200 | — |

</frozen-after-approval>

## Code Map

- `includes/features/optimization/ImageConverter.php` -- `convert_variant()`: reservation l.150-156, source size l.166, editor l.178, foreign check l.214, `not_smaller` l.250-281, `publish()` l.296, `done` write l.302. `discard_unowned_file()` l.369. Put the first donor check after the source size is known and before `record_start()`. Keep the order of the other failures.
- `includes/files/AtomicImageWriter.php` -- `owns_target()`, `publish()`. Do not change: pass the confirmed hash as `$expected_hash`.
- `includes/files/FileOwnership.php` -- the place for donor lookup and hash confirmation, next to `is_attachment_file()`. Wired in `includes/core/Plugin.php` l.142-144.
- `includes/storage/VariantRepository.php` -- add an uncached lookup of rows by `relative_path` (index `relative_path(191)`) and one method that copies whitelisted file columns to other rows. `transition()` l.176 and `upsert()` set `updated_at`, so do not reuse them for copies. `sum_saved_bytes()` l.488: `MAX( … ) … GROUP BY relative_path` in a derived table.
- `includes/service/ImageCleanupService.php` -- `remove()` l.200, `remove_file()` l.261. With `$delete_rows` false (`cleanup_replaced_files()`) no row leaves `done`: the planner has already reset it.
- `includes/frontend/SourceResolver.php` l.68 -- read-only; keep the 300 s cache.
- `includes/diagnostics/ConversionDiagnostics.php` l.647 -- `record_result()` works without a start line. Set the session's `result_reason` to `shared_file` for an acceptance. This is only in the log; the row keeps the donor's `reason`.
- `includes/planning/VariantPlanner.php` l.287 -- `failed` rows are planned again by a sync, so existing sites heal without a migration. Do not change.
- Facts: one attachment never plans one path twice (`desired_variants()` l.184). On a 22,548-row copy the grouped sum took 28 ms per format (22 ms for both without grouping), and `Statistics` caches it.

## Tasks & Acceptance

**Execution:**
- [ ] `includes/storage/VariantRepository.php` -- lookup by path, file-data copy, saved bytes per file; tests in `VariantRepositoryTest`, `StatisticsTest`
- [ ] `includes/files/FileOwnership.php` -- donor and confirmed-hash lookup; tests in `FileOwnershipTest`
- [ ] `includes/service/ImageCleanupService.php` -- order and hand-over; tests in `ImageCleanupServiceTest`. Commit before the converter, so no commit has acceptance without safe deletion
- [ ] `includes/features/optimization/ImageConverter.php`, `includes/core/Plugin.php` -- accept, replace, discard; tests in `ImageConverterTest`, and the encode-time cases in `AttemptSafetyTest` through `Interrupted_Writer::$between`
- [ ] `includes/frontend/SourceResolver.php` -- tie-break; tests in `ImageDeliveryTest`
- [ ] `CHANGELOG.md` -- `[Unreleased]` / Fixed, in the commit of each behavior change; say that a normal bulk sync repairs existing sites

**Acceptance Criteria:**
- Given two attachments with one source, when both are synced in either order, then both are `optimized`, each file was encoded once, and both render `<picture>`.
- Given the existing publication, death, release and cleanup tests, when the change is applied, then they pass without weaker assertions.
- Given any row of the matrix, then a test covers it.

## Implementation Notes

## Spec Change Log

## Review Triage Log

## Design Notes

Accepted limits:
- Two workers that publish one path at the same moment can leave an older hash on a row. Planning does not notice it. At worst a file stays on disk (#11).
- Two attachments deleted at the same moment can each see the other as owner and leave the file. This happens today too.
- A worker that dies after the rename leaves its own row unfinished, but the copied hashes on `done` neighbours let the next attempt accept the file.

## Verification

**Commands:**
- `tools/bin/composer phpcs` -- expected: no errors
- `tools/bin/test unit 8.0`, `tools/bin/test unit 8.5` -- expected: pass
- `tools/bin/test integration 8.0 7.0`, `tools/bin/test integration 8.5 latest` -- expected: pass; one run at a time
- `WP_MULTISITE=1 tools/bin/test integration 8.0 7.0 "--group ms-required"` -- expected: pass

**Manual checks (after implementation, with the owner's agreement):**
- On the local site copy, after a database dump and a bulk sync: about 224 `<picture>` elements on both portfolio pages (106 and 11 before).
