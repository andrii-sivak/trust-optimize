---
title: 'Let duplicated media share one variant file (#58)'
type: 'bugfix'
created: '2026-12-26'
status: 'done'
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
- [x] `includes/storage/VariantRepository.php` -- lookup by path, file-data copy, saved bytes per file; tests in `VariantRepositoryTest`, `StatisticsTest`
- [x] `includes/files/FileOwnership.php` -- donor and confirmed-hash lookup; tests in `FileOwnershipTest`
- [x] `includes/service/ImageCleanupService.php` -- order and hand-over; tests in `ImageCleanupServiceTest`. Commit before the converter, so no commit has acceptance without safe deletion
- [x] `includes/features/optimization/ImageConverter.php`, `includes/core/Plugin.php` -- accept, replace, discard; tests in `ImageConverterTest`, and the encode-time cases in `AttemptSafetyTest` through `Interrupted_Writer::$between`
- [x] `includes/frontend/SourceResolver.php` -- tie-break; tests in `ImageDeliveryTest`
- [x] `CHANGELOG.md` -- `[Unreleased]` / Fixed, in the commit of each behavior change; say that a normal bulk sync repairs existing sites

**Acceptance Criteria:**
- Given two attachments with one source, when both are synced in either order, then both are `optimized`, each file was encoded once, and both render `<picture>`.
- Given the existing publication, death, release and cleanup tests, when the change is applied, then they pass without weaker assertions.
- Given any row of the matrix, then a test covers it.

## Implementation Notes

- Commits: `c52f87b` (cleanup), `cacbbaa` (converter), `0f8e344` (delivery by URL), `a058319` (statistics), then the review fixes `c580861` and `38744e3`.
- A database error in the owner lookup or in the hash copy keeps the file and the row as `delete_failed`. The spec named only the first write.
- Paths are compared exactly in PHP, because the path columns ignore case and accents.
- Checks on `38744e3`: phpcs on 52 tracked files; unit 8.0 and 8.5 (81 tests, 171 assertions each); integration 8.0 / WordPress 7.0 (561 tests, 2469 assertions, 11 skipped); integration 8.5 / latest (561 tests, 2478 assertions, 10 skipped); multisite group (10 tests, 72 assertions). The first integration runs failed 3 `SiteHealthTest` tests because of the known leaked action in the test database; they passed after it was deleted.
- Eight deliberate breakages (exact paths, own hash, database error, order of deletion, hash on discard, log reason, copy before the own write, grouping) each failed at least one test.
- Not run: the check on the local site copy.

## Spec Change Log

## Review Triage Log

| Reviewer | Finding | Verdict | Route | Evidence |
|---|---|---|---|---|
| Blind, Edge x4 (writer/cleanup, saved bytes, resolver, removed exact match) | `find_by_path()`, `find_by_source_path()`, `GROUP BY relative_path` ignore case and accents | high | patch | Path columns are `utf8mb4_unicode_520_ci`; the removed code compared in PHP. `Photo.jpg.webp` and `photo.jpg.webp` get each other's hash, block deletion and are summed as one file. |
| Edge x2 (trigger, claim) | `confirmed_hash()` skips the own row's current hash | medium | patch | A cleanup hands its hash to the row that reserved the path; the running attempt ignores it, fails `target_exists_foreign` and releases the path. The file is then confirmed by no row. |
| Edge | `not_smaller` clears a hash handed over during the encode | medium | patch | `confirmed_hash()` runs after the transition that sets `file_hash` to NULL, so the old file stays without an owner. |
| Blind, Edge | A failed hash hand-over is ignored | medium | patch | `copy_file_data()` returns nothing, and `remove()` then deletes the row that held the hash. |
| Blind, Verification | Owner lookup treats a database error as no owners | medium | patch | `wpdb::get_results()` gives an empty array on an error, so a file that a neighbour serves is deleted. The old lookup had the same weakness; the new one decides about the unlink. |
| Edge | Unreadable file matches an empty stored hash | low | patch | `hash_file()` false becomes `''`, which equals a stored `''`. One-line correction. |
| Blind | Second status write in `remove()` is redundant | low | patch | `delete_failed` is the only failure `remove_file()` returns, and the row already has it when it left `done`. |
| Blind, Verification | Operator texts about an unfinished publication | low | patch | A `done` neighbour now describes the new file, so the next conversion may accept it. Wording only. |
| Verification | Hash hand-over on the converter's discard is not observed | medium | patch | Passing null instead of the hash keeps all tests green. |
| Verification | Neighbours updated before the own `done` write is not observed | medium | patch | Moving the copy below the own write keeps all tests green. |
| Verification | Reserve first, then look for a donor is not observed | medium | patch | The race test writes the reservation itself. |
| Blind, Verification | `shared_file` in the diagnostics log has no test | medium | patch | Deleting the assignment keeps all tests green. The discarded file's `output_bytes` in the late case is logged for `not_smaller` too and stays. |
| Blind, Edge | Copy by id without compare-and-set | low | rejected | Needs another publication within the few statements between hashing and the UPDATE. The approved scope has no path lock and accepts an older hash; a check on the values read does not close the window. |
| Edge x2 | Two attachments publish one path at the same moment | low | rejected | Accepted in the frozen block: no path lock. |
| Edge | Donor republished between lookup and acceptance | low | rejected | Same window. The row keeps the old quality, so the next sync plans it again. |
| Edge | Two owners deleted at the same moment | low | rejected | Existed before; listed under accepted limits. |
| Edge | Death after the rename while neighbours are not `done` | medium | defer | Existed before for a single attachment, and is documented in `readme.txt`. The approved rule copies data to `done` rows only. |
| Edge | Replaced source with the same byte size | low | rejected | Existing staleness rule: planning compares the source size and would not plan such a row either. |
| Blind | Replaced source, own result `not_smaller`, neighbour still `done` | medium | defer | The neighbour serves its old variant until its own sync, because nothing plans the duplicates of a changed attachment. Belongs to queueing duplicates. |
| Blind, Edge | Tie-break ignores missing sizes and formats | low | rejected | The owner approved the lowest ID with a servable row. Rows of duplicates are equal after a sync. |
| Blind | Resolver cache can name a deleted attachment for 300 s | low | rejected | Existing cache time; the original image is shown meanwhile. |
| Blind | The same file is hashed several times | low | rejected | True, but variant files are small next to one encode, and each check must see the current file. |
| Blind | `accept()` reports a database error as `row_gone` | low | rejected | The frozen matrix asks for `row_gone` when the own write did not land. |
| Blind | Spec checkboxes and notes not filled | false | rejected | Bookkeeping of this workflow, done at the end of the review. |
| Re-review of `c580861`, `38744e3` | A hash handed over during an attempt is lost when the attempt then fails | medium | patch | `fail()` gave up the reserved path although the row now held the only hash, so every later sync ended `target_exists_foreign`. Reproduced by a test. |
| Re-review | `is_attachment_file()` reads a database error as "not an original" | low | patch | Older than this change, but it guards the same unlink and the loss would be an original. A failed lookup now keeps the file. |
| Re-review | A lost connection leaves `last_error` empty, so `find_by_path()` reports no rows | low | patch | `wpdb::query()` returns false before it sets `last_error`. The result of `query()` is checked instead. |
| Re-review | The converter's discard keeps the file on a database error, but no row remembers it | low | defer | Safe for the file, leaves an orphan. |

## Design Notes

Accepted limits:
- Two workers that publish one path at the same moment can leave an older hash on a row. Planning does not notice it. The file stays on disk (#11), and a later re-encode can end `target_exists_foreign`.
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
