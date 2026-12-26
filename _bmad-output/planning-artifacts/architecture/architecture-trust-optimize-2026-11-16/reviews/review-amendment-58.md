# Review: #58 amendment (shared variant files), AD-13 / AD-14

2026-12-26, independent review of the uncommitted diff. Read-only: no tests run.

**Verdict:** not safe or unambiguous yet. The owner's choices hold up, but the wording allows a `done` row without a file, contradicts AD-3 and AD-13 itself, and promises a repair that does not happen.

Paths are relative to the plugin root. IC = `includes/features/optimization/ImageConverter.php`, CS = `includes/service/ImageCleanupService.php`, VP = `includes/planning/VariantPlanner.php`, VR = `includes/storage/VariantRepository.php`.

## 1. Critical: "Order against deletion" still allows a `done` row without a file

Scenario (A has a `done` row; B's row failed earlier, so it has no path, which is the common case in the diagnosis):

1. Deleter of A asks for other owners, finds none (B has no `relative_path` yet).
2. B reserves the path.
3. B finds A's `done` row (still there: CS deletes the row after the unlink, CS:231-233).
4. B writes `done`, then checks the file: it exists.
5. A unlinks.

Both implementations obey the rule to the letter. B stays `done`; it is not stale, so planning never resets it (VP:287-292), and `<picture>` offers a 404 URL, which the browser does not fall back from. The window is not tiny: `wp_delete_file()` runs third-party filters (WPML hooks it). The rule also does not say what the acceptor does when its check fails. "No path lock" lists only a foreign row or an older hash, so this outcome is not an accepted risk.

**Fix:** replace the bullet with a handshake, and drop the after-check:

> **Order against deletion.** A deletion first takes its own row out of `done` (`failed` / `delete_failed`, path and hash kept), then asks for other owners, then unlinks, then removes the row. An acceptance first reserves the path, then looks for the `done` row. So either the deletion sees the acceptor's path, or the acceptor finds no `done` row.

This uses a status cleanup may already write (AD-3). The same order applies to the discard in the `not_smaller` branch (IC:278, IC:369-372).

## 2. High: the amendment contradicts AD-3 / AD-10 and its own "rename" bullet

- **Replace** makes a worker write `file_hash` on rows of *other* attachments. AD-3 allows a worker only token-guarded transitions of its own `done`/`failed` rows, and AD-10 makes every write conditional on holding the attempt. The token guard is per attachment (VR:193-199), so it cannot cover another attachment's row. An implementer who reuses `transition()` also bumps `updated_at` (VR:187), which counts as attempt evidence for the other job (AD-8).
- The unchanged bullet "It never replaces a file that another attempt published" forbids **Replace**, which does exactly that. It also forbids the two-worker race that "No path lock" accepts: A and B both pass the check (`includes/files/AtomicImageWriter.php:112`) while the target is absent, and the second rename overwrites the first. The lease is per attachment, not per path (`includes/storage/AttachmentRepository.php:744-757`).

**Fix:**
- Rename bullet: "Without a current `done` row for it (Accept), a confirmed file may be replaced by a publication that holds its attempt (AD-10). Two publications of one path are not serialized (No path lock)."
- AD-3: add the exception "the shared-file hash refresh: a CAS on `relative_path` and the previous `file_hash`, made while the publishing attempt holds its lease. It changes no status and no `updated_at`, is not attempt evidence, and invalidates the variant cache of each changed attachment" (the cache is per attachment, VR:529-552).

## 3. High: "The next sync repairs both" is false for an older hash, and the file can be orphaned

Planning resets a `done` row only for another quality, format state, source path or source size (VP:281-292), never for a hash mismatch.

Scenario: A and B race on an absent target with different encoders (web Imagick vs CLI GD, AD-12). A renames, hashes and writes `done` with H1. B, which passed the check earlier, renames (H2) and writes `done`. A's row keeps H1 for good. Delete B: A is another owner, so the file stays and B's row goes (CS:301-306). Delete A: its hash does not match (CS:316-321), no other row is left, and the file is orphaned. If B dies before its `done` write instead, no row confirms the file at all.

**Fix:** add to **Deletion**: "A deletion that confirmed the file but leaves it to other rows first copies the confirmed hash to those rows" (same CAS exception as in finding 2). Reword No path lock: "The next sync repairs a `target_exists_foreign` row. An older hash is repaired only by that hand-over. A worker death between rename and `done` write can still leave an unconfirmed file." Check ownership with any row's hash at deletion time, not only the deleted row's (CS:309-321 does the latter).

The same hand-over fixes a second case, which **also happens without the amendment**: a row with a path and a NULL hash (10 such rows in the diagnosis) counts as an owner (VR:338-341), so the winner's deletion skips the file, and the NULL-hash row's deletion skips it as `unconfirmed` (CS:309-314). The amendment should also say which rows count as "other owners" for **Deletion**: every row with that `relative_path`, hash or not. An implementer who reads "owner" as "confirms ownership" would not see an acceptor's reservation.

## 4. High: Replace depends on "outdated parameters", which the rows do not reliably hold

A planner reset keeps `quality`, `file_hash` and `relative_path` but overwrites `source_file_size` with the **new** source size (VP:123-136; `reset[]` holds the desired entry). After a source is replaced in place with the same quality settings, both pending rows show current parameters although the file is old. No `done` row matches, so nothing is accepted, and by the letter the file is not "confirmed only by rows with outdated parameters", so it may not be replaced either. One implementer replaces it, another fails it or leaves it.

"Parameters" is also undefined. **Fix:** drop the condition: "**Replace.** When ownership is confirmed and no row can be accepted, the file may be replaced through a normal publication."

## 5. Medium: refreshing only `file_hash` leaves `done` rows that describe another file

A and B are `done` at quality 80. The setting goes to 60; A republishes and refreshes B's hash. B still says 80, with the old `file_size`. The setting goes back to 80 before B is replanned (a bulk in progress). B is not stale and keeps the quality-60 bytes for good. A is stale, finds B's `done` row with a matching hash, the current source size and quality 80, and accepts the quality-60 file as 80.

It also makes "bytes saved are per file" ambiguous: two rows of one file record different `file_size`, and the current sum is per row (VR:488-497).

**Fix:** "That publication copies the published file's data (`file_hash`, `file_size`, `width`, `height`, `quality`, `source_file_size`, `reason`) to the other `done` rows that recorded the replaced file." No schema change. Rows that are not `done` get only the hash. For statistics add: "each `relative_path` among `done` rows is counted once".

## 6. Low: accept at publication and delivery choice are loosely worded

- "Again when publishing ... nothing is encoded or written": by then the temporary file is encoded. Say: "the temporary file is deleted and nothing is published", and that the acceptance is a token-guarded transition like any `done` write. Also say what an acceptor's `not_smaller` result does when a `done` row appears meanwhile (suggestion: keep `not_smaller`).
- AD-14 "one with a servable row for that path is preferred": rendering then takes **all** `srcset` candidates from that one attachment and drops a format on any gap (`includes/frontend/PictureRenderer.php:84-99`). Two implementations can pick different attachments among several with a row for the `src` path (3+ duplicates, partly converted), with different markup, cached for 300 s. **Fix:** "prefer the attachment with the most servable rows, then the lowest ID".

## Pre-existing, unchanged by the amendment (record, do not block)

- A death between rename and `done` write leaves new bytes with an old or NULL hash (IC:296-317): the file is then foreign to every later attempt. With sharing it hits all duplicates.
- Two attachments of one file cleaned up at the same moment can each see the other as owner, both skip, both drop their rows (CS:301, CS:232): orphan. The handshake in finding 1 does not change this.

## Cases checked with no further finding

- Re-encoding loop: none found. Accept and Replace both end in `done` or `failed`; failed rows are retried only by a new plan.
- Foreign file deletion: none found. Any-row confirmation still needs a byte-identical recorded hash; keep the attachment-original guard (CS:293).
- `not_smaller` on one of a pair: the other's row keeps the file (IC:278, IC:369-372); it is covered by the ordering fix in finding 1.

## Reality check of claims

| Claim | Result |
| --- | --- |
| Since 0eb7e35 the writer trusts only the converting row | True: IC:154, IC:214, `AtomicImageWriter.php:112`. v1.0.0 accepted any row (`owns()`, its line 65). |
| Cleanup already lets the last owner delete | True: CS:300-306. But it asks **before** hashing (CS:316), so "last step before the unlink" needs a reorder, and it compares only the deleted row's hash. |
| Recognition by source path, no plugin API | Possible: `find_by_source_path()`, VR:298-307. |
| WPML writes duplicate metadata without `wp_generate_attachment_metadata` | True for WPML: `class-wpml-media-attachments-duplication.php:189` (`update_post_meta`) in the local site copy. |
| Same for Polylang | Not verified: Polylang is not installed, and the diagnosis did not run it. Say "WPML (and possibly Polylang)" or verify. |
| "The next sync repairs both" | False for an older hash (finding 3). |
