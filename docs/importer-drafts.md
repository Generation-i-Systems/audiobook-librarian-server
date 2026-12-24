# Import drafts API (`imports.v1`)

The Kotlin desktop and terminal importers (`audiobook-librarian-importer`) use this API. The
full rebuild plan and contract live in that repository under `docs/IMPORTER_REBUILD_PLAN.md`.

## Enabling

1. Run migrations (additive only).
2. Set `IMPORT_DRAFTS_ENABLED=true`.
3. Admins can import automatically. Give anyone else the **Import Books** permission from the
   admin user page.

`GET /api/v1/imports/capabilities` tells a client whether drafts are enabled for the signed-in
user and which limits apply.

## Implemented routes

| Route | Purpose |
|---|---|
| `GET /imports/capabilities` | Feature flag, transfer modes and limits |
| `POST /imports/drafts` | Create a draft from a `SourceObservation` (requires `Idempotency-Key`) |
| `GET /imports/drafts` | Caller's drafts, newest first, `?state=` and `?cursor=` |
| `GET /imports/drafts/{draftId}` | One draft; `ETag` is the quoted revision, `If-None-Match` returns 304 |
| `POST /imports/discoveries` | Decide book boundaries from a bounded names-and-sizes listing; may request selected file tags |
| `POST /imports/drafts/{draftId}/recheck` | Reinterpret a review draft from its saved observation (`If-Match` and `Idempotency-Key`) |
| `POST /imports/drafts/{draftId}/cancel` | Cancel; optional `If-Match` guards against stale revisions |
| `GET /imports/drafts/{draftId}/events` | Event log for polling, `?after=<cursor>` (phase 2) |
| `PATCH /imports/drafts/{draftId}` | Save reviewed metadata edits; `If-Match` + `Idempotency-Key` required (phase 3) |
| `POST /imports/drafts/{draftId}/approve` | Validate and lock an `ImportPlan` (requires `Idempotency-Key`) (phase 3) |
| `POST /imports/drafts/{draftId}/uploads` | Open resumable upload sessions for approved files (phase 5) |
| `HEAD /imports/drafts/{draftId}/uploads/{fileId}` | Confirmed `Upload-Offset` / `Upload-Length` (phase 5) |
| `PATCH /imports/drafts/{draftId}/uploads/{fileId}` | Append one chunk at `Upload-Offset` (phase 5) |
| `POST /imports/drafts/{draftId}/verify` | Re-hash staged files and bind them to the plan revision (phase 5) |
| `POST /imports/drafts/{draftId}/evidence/{requestId}` | Answer an optional short-audio evidence request |

## Interpretation (phase 2)

Creating a draft queues `InterpretImportDraftJob` (needs a running queue worker; set
`IMPORT_DRAFT_INTERPRETATION_QUEUE` to use a dedicated queue). States move
`created` -> `interpreting` -> `awaiting_review`. A draft with no audio files goes to
`needs_attention` (`interpretation_error.code = no_audio_files`); an unexpected error goes to
`failed` (`interpretation_failed`). Each transition bumps the revision once and records a
`state_changed` event.

The interpreter reuses the `book:import` helpers so both paths agree:

| Evidence | Helper | Provenance `source_id` / `source` |
|---|---|---|
| Inline `metadata.json` | `parseMetadataJsonContent` | `metadata_json` / "metadata.json" |
| Raw tags of the first tagged audio file | `extractMetadataFromFileTags` | `embedded_tag` / "file tags" |
| Inline NFO text (role `nfo`) | `parseNfoContent` | `nfo` / "NFO" |
| Single root audio file name, else the display name | `parseFilenameForMetadata` | `filename` / "file name" or "folder name" |
| Existing `book:import` analysis (when enabled) | `processWithAI` | `existing_importer_ai` / "library analysis" |
| Optional client-supplied audio sample | `processAudioSample` | `audio_analysis` / "audio analysis" |
| Genre of an existing book in the same series | `lookupGenreFromExistingSeries` | `library_series` |
| Online lookup (opt-in, see below) | `BookEnrichmentService::enrichWithExternalData` | `external_enrichment` / provider name |

`metadata.json` is first. When existing importer AI is enabled, its result precedes other
observations, except that a title which merely echoes the folder gives way to a distinct direct
file title tag. Without AI, tags, NFO, file name and audio evidence fill missing fields in that
order. Online enrichment and author history follow; the result is normalized with
`postProcessAIResult`. A direct tagged title that won is preserved if the legacy colon clean-up
would shorten it incorrectly. The winning source leads each field's provenance list.

Draft responses include bounded `source_evidence`: the relative folder context and up to 20
relative file names with roles, sizes and raw tags. Clients can show this evidence beside the
editable recommendation; the server never returns a local absolute path.

`POST /imports/drafts/{draftId}/recheck` is available only before approval, in
`awaiting_review`. It clears the old recommendation, advances the revision, and queues the same
interpretation job against the saved observation. It does not ask the client to select or upload
the files again. The response may be `created` while a worker is still interpreting; follow the
draft until it returns to review. A stale `If-Match` returns a revision conflict.

Online enrichment runs only when `IMPORT_DRAFTS_ENRICHMENT_ENABLED=true` **and** the observation
requested `external_enrichment`. Failures add an `enrichment_unavailable` warning; they never fail
the draft.

### Recommendation shape

```json
{
  "metadata": {"title": "Dust Road", "authors": ["Jane Author"], "narrators": [], "series": null,
               "genres": ["Fantasy"], "tags": [], "language": null, "description": null,
               "cover_artifact_id": null},
  "field_provenance": {"title": [{"source": "file tags", "source_id": "embedded_tag", "value": "Dust Road", "confidence": 1.0}]},
  "duplicate_candidates": [{"book_id": 42, "title": "Dust Road", "match_reasons": ["title_author"], "confidence": 0.95,
    "authors": ["Jane Author"], "narrators": ["Sam Voice"], "directory": "Fantasy/Jane Author/Dust Road", "file_count": 12, "bytes": 154327680, "formats": ["mp3"]}],
  "target_candidates": [
    {"id": "recommended", "relative_directory": "Fantasy/Jane Author/Dust Road", "available": false, "duplicate_actions": ["create_new", "skip"]},
    {"id": "renamed", "relative_directory": "Fantasy/Jane Author/Dust Road_01", "available": true, "duplicate_actions": ["create_new", "skip"]},
    {"id": "existing_book", "relative_directory": "Fantasy/Jane Author/Dust Road", "available": true, "duplicate_actions": ["replace", "skip"]}
  ],
  "warnings": [{"id": "duplicate_found", "code": "duplicate_found", "message": "...", "requires_acknowledgment": false}],
  "required_decisions": [
    {"id": "duplicate_action", "type": "duplicate_action", "plan_field": "duplicate_action", "options": ["skip", "replace", "create_new"], "default": "skip", "related_book_id": 42},
    {"id": "target", "type": "target", "plan_field": "target.candidate_id", "options": ["renamed", "existing_book"], "default": "renamed"},
    {"id": "file_operation", "type": "file_operation", "plan_field": "file_operation", "options": ["copy", "move"], "default": "copy"}
  ],
  "identifiers": {"isbn": null}
}
```

Target directories are always relative to the library root. Duplicate options mirror
`book:import`: an existing copy with audio offers `skip`/`replace`/`create_new` (default
`skip`); an existing record without audio offers `merge`/`skip` (default `merge`); no duplicate
offers `create_new` (plus `skip` when only similar titles were found). Warnings with
`requires_acknowledgment: true` (currently the client's `source.warnings`) add an
`acknowledged_warning_ids` decision of type `acknowledgment`.

The `target` decision offers only candidates with `available: true`. Its `default` is the first
of those whose `duplicate_actions` include the `duplicate_action` decision's default. It is
**`null`** when no available candidate fits that default action, for example when the title or
author is missing (no candidates at all), or when the usual folder is occupied and no renamed
folder can be offered. The server never invents a destination; the client must ask the user
to choose one of `options` (possibly after choosing a different duplicate action) or to edit the
details.

### Refreshing destinations

Destination availability is computed from the library folders when the recommendation is
derived, and is not rechecked by `GET`. The server re-derives duplicates, destinations, policy
warnings and `required_decisions` from the draft's **stored** metadata (never changing the
metadata or its provenance) when:

- an approval finds the chosen destination unavailable (`target_unavailable`), and
- a `PATCH` changes nothing (a no-op edit is the way to ask for a recheck).

If the result differs from the stored recommendation, the revision is bumped once and one
`targets_refreshed` event is recorded with
`{"trigger": "approval" | "review_patch", "unavailable_candidate_ids": [...]}`. If nothing
differs, the revision stays the same and no event is recorded.

An `approved` draft is never rewritten this way, because its locked plan was built from the old
recommendation: a no-op `PATCH` whose recheck would change anything returns
`409 approved_plan_stale` (`details: {plan_revision, current_revision}`) and changes nothing.
Editing a detail for real invalidates the plan and reopens review, as described below.

### Events

`GET /imports/drafts/{draftId}/events?after=<cursor>` (or `Last-Event-ID`) returns events oldest
first with `next_cursor` and `has_more`. `next_cursor` is always present; pass it back unchanged.
Polling this or `GET /imports/drafts/{draftId}` is the supported way to follow progress.

## Review and approval (phase 3)

### Editing (`PATCH /imports/drafts/{draftId}`)

- Body is a JSON merge patch (`application/merge-patch+json` or `application/json`) with a
  `metadata` object. `series` merges key by key; other fields replace. `cover_artifact_id` may
  name one of the draft's artifacts.
- `If-Match` is required (`428 revision_required` without it, `409 draft_revision_conflict` with a
  stale value). `Idempotency-Key` is required.
- Invalid values (blank title, non-list authors, negative series number, series number without a
  name, unknown fields) are rejected with `422 validation_failed`; they are never rewritten.
  `local_ai_artifacts` returns `422 local_ai_artifacts_not_supported` for now.
- A no-op edit rechecks destinations (see [Refreshing destinations](#refreshing-destinations)):
  the draft is returned with the same revision unless the recheck changed the recommendation, in
  which case the revision is bumped once and a `targets_refreshed` event is recorded. On an
  `approved` draft a recheck that would change anything fails with `409 approved_plan_stale`.
  A real edit bumps the revision,
  prepends a `your edit` (`source_id: user_edit`) provenance entry to each changed field and
  re-derives duplicates, targets, warnings and `required_decisions` from the edited metadata. A
  `metadata_updated` event carries `{fields}`.
- Only `awaiting_review` and `approved` drafts are editable (`409 invalid_state_transition`
  otherwise). Editing an `approved` draft invalidates its plan (`invalidated_reason:
  metadata_edited_after_approval`, `plan_invalidated` event), clears `plan_revision` and returns
  the draft to `awaiting_review`; the client must approve again.

### Approving (`POST /imports/drafts/{draftId}/approve`)

The body is an `ImportsPlanApproval`: `contract_version`, `expected_revision`, `metadata`,
optional `cover_artifact_id`, `target.candidate_id`, `duplicate_action`, `file_operation`,
`transfer_mode` and `acknowledged_warning_ids`. Checks, in order:

| Code | Status | Meaning |
|---|---|---|
| `validation_failed` | 422 | Wrong shape, unknown keys, contract version, or missing title/author |
| `draft_revision_conflict` | 409 | `expected_revision` (or `If-Match`) is not the current revision |
| `invalid_state_transition` | 409 | Draft is not `awaiting_review` |
| `metadata_not_reviewed` | 422 | Title, authors, narrators, series or genres differ from the recommendation; save them via PATCH first so targets and duplicates are re-checked |
| `invalid_genre` | 422 | Genre is not in the library list; `details.suggestion` is the closest valid genre |
| `invalid_duplicate_action` | 422 | Action is not an option of the `duplicate_action` decision |
| `invalid_target` | 422 | Unknown candidate id |
| `target_incompatible` | 422 | The candidate does not allow that duplicate action |
| `target_unavailable` | 422 | The folder is occupied (rechecked live at approval), unless the action is `skip`. The destinations are refreshed first; `details: {candidate_id, current_revision, targets_refreshed}`. Reload the draft (`GET`) and approve again with `current_revision` |
| `invalid_transfer_mode` / `invalid_file_operation` | 422 | Not offered (`upload` allows `copy` or `move`) |
| `invalid_cover_artifact` | 422 | Cover id is not an artifact of this draft |
| `unknown_warning` / `warnings_not_acknowledged` | 422 | Acknowledgements must match warnings that require one |

On success the plan is stored exactly as sent (description, tags and language included, byte for
byte), with the resolved relative target directory, the duplicate book id, a manifest snapshot and
the recommendation snapshot. The draft becomes `approved`, `revision` and `plan_revision` both
become the plan revision, and `draft.plan` returns the locked plan. A retry with the same
`Idempotency-Key` replays the response; a second approval of an approved draft is rejected.

### Review menus: year, typed folder, series locations, online lookup

The terminal importer mirrors the old `book:import` edit menu, so a review needs a few more things
from the server. All are additive.

- **Year.** `metadata.year` is an integer 1000-9999 or `null`. It is read from the tags
  (`year`, `2020-09-01` gives 2020), shown in `field_provenance.year`, and edited with `PATCH` like any
  other detail. Other values are `422 validation_failed`.
- **A typed destination folder.** `PATCH` accepts `{"custom_directory": "Genre/Author/Title (Narrator)"}`
  next to (or instead of) `metadata`. A valid folder becomes the `custom` target candidate, listed
  first and made the default `target`; `null` clears it. The folder must be relative to the book root:
  an absolute path, a `..` or empty segment, a backslash, a control character, surrounding spaces or
  more than 500 characters is `422 validation_failed` and is never rewritten, so the folder stored in
  the approved plan is exactly the one that was typed. Its `available` flag says whether the folder
  already has files; an occupied one is not approvable (`target_unavailable`).
- **Telling copies apart.** Each duplicate candidate carries the library copy's `authors`, `narrators`, `directory`, and
  the audio it holds (`file_count`, `bytes`, `formats`). When a candidate has narrators and none of them reads this import,
  a `with_narrator` target (`Title (Narrator)`, as book:import names it) is listed first and becomes the default target.
  Every target candidate has `existing_depth`: how many of its leading folder names already exist.
- **Acting on a possible copy.** `PATCH` accepts `duplicate_book_id` (one of the `duplicate_candidates`, or `null`): the
  duplicate decision (skip/replace/create_new, or merge when the copy has no audio), `related_book_id` and the
  `existing_book` destination are then derived for that copy, so replace and merge apply to it. Candidates also carry
  the copy's `series`, `series_number`, `year` and `genres` so a person can borrow its details through an ordinary edit.
  `GET /imports/drafts/{draftId}/duplicates/{bookId}/files` lists a copy's audio by name and size (at most 500).
  A `with_year` destination (`Title (2015)`) is offered when the year is known, next to `with_narrator`.
- **Existing series locations.** When the book has a series that already lives in the library under
  another genre or author combination (the old "Use an existing series location instead?" question),
  each location is a target candidate `series_location_N` with `book_count`, never the default.
  Candidates are recomputed on every `PATCH`, so ids are numbered afresh: match by
  `relative_directory`, not id, across versions.
- **Online lookup on demand.** `POST /imports/drafts/{draftId}/enrichment` (no body, awaiting_review
  only, 10 requests a minute) runs the online lookup for the book as it now stands and returns
  `{"draft_revision": n, "fields": [{"field", "current", "enriched"}]}` for each of `title`, `authors`,
  `narrators`, `series`, `year`, `genres`, `description` where the looked-up value is not empty and
  differs. Nothing is stored; to take a value, `PATCH` it. `422` codes: `enrichment_not_available`
  (the library has it off), `enrichment_unavailable` (the lookup failed), `enrichment_no_match` (it
  found a different book).

Not provided (the terminal importer shows these menu entries but says so): renaming the existing
folder, choosing a cover from the person's own pictures (artifact upload does not exist yet), and
listing or playing the library's existing audio.

## Resumable uploads (phase 5)

After approval a client with `transfer_mode: upload` sends every manifest file with more than
zero bytes (all roles). Zero-byte files are staged by the server and never uploaded.

1. `POST /uploads` (`If-Match` = current draft revision, `Idempotency-Key`) with
   `{plan_revision, files: [{file_id, sha256, bytes}]}`. `plan_revision` must be the draft's live,
   non-invalidated plan (else `409 approved_plan_stale {plan_revision, current_revision}`); every
   file must be in the plan's manifest with the same `bytes`, and a manifest `sha256`, when known,
   must match (`422 unknown_file` / `upload_manifest_mismatch`). Returns `201`
   `{contract_version, chunk_size, uploads: [{file_id, upload_url, offset}]}` and a new `ETag`.
   `upload_url` is relative to `/api/v1/`. Calls are cumulative and report the confirmed offset, so
   calling it again (with a new key) after a restart is a safe resume. The first call moves the draft
   `approved` -> `transferring`.
2. `HEAD /uploads/{fileId}` returns `204` with `Upload-Offset`, `Upload-Length` and
   `Cache-Control: no-store` (`404 upload_not_found` without a session).
3. `PATCH /uploads/{fileId}` with `Content-Type: application/offset+octet-stream` (`415` otherwise)
   and `Upload-Offset` equal to the confirmed offset (`409 upload_offset_conflict {expected_offset}`
   otherwise, nothing written). Bodies over `max_upload_chunk_bytes` are `413 chunk_too_large`; past
   the file length `422 upload_length_exceeded`. Returns `204` with the new `Upload-Offset`. When the
   last byte arrives the staged file is hashed: a mismatch discards it, resets the offset to 0 and
   returns `422 upload_hash_mismatch {file_id, reason}`. When every file is uploaded the draft moves to
   `verifying`.
4. `POST /verify` (`If-Match`, `Idempotency-Key`, body ignored) re-hashes every staged file, checks
   the staged layout and records a `transfer_verified` event binding the files to the plan revision
   (`import_drafts.transfer_verified_plan_revision`). `transfer.state` becomes `verified`. The draft
   stays `verifying` unless imports are on (see "Adding a verified upload to the library" below), in
   which case it moves to `queued`. `422 upload_incomplete {file_ids}`,
   `422 transfer_verification_failed {file_ids}` (those files restart at 0),
   `422 staged_layout_invalid {file_ids}`.

Bytes are staged privately under `IMPORT_DRAFT_STAGING_ROOT` (default
`storage/app/import-staging/{draft id}/{file row id}.part`); the database offset is authoritative
and each append truncates the staged file to it first. Appends to one draft are serialized under a
row lock on the draft. The revision is bumped when the transfer state changes or a file completes or
is rejected, not for each chunk. Events: `transfer_progress {file_id, bytes_received, bytes_total}`
(each 5% step and on completion), `transfer_file_rejected {file_id, reason}`, `transfer_verified`,
`transfer_reset`.

Cancelling deletes the staged bytes. Editing the metadata of an approved, transferring or
verifying draft invalidates the plan, resets every file and deletes the staged bytes.
`imports:purge-staging` (hourly) deletes staged bytes of cancelled/failed/expired drafts older than
`IMPORT_DRAFT_STAGING_RETENTION_HOURS` (default 24); directories whose draft is not in the active
database are left alone. Session creation/verify and chunk appends have separate per-user rate
limits (30/min and 1200/min).

Make sure the web server and PHP accept request bodies of at least one chunk (16 MiB by default):
nginx `client_max_body_size`, PHP `post_max_size`.

## Adding a verified upload to the library (phase 6)

Opt-in: `IMPORT_DRAFTS_EXECUTE=true`, after `php artisan migrate` has added `import_drafts.import_result`
(additive, nullable JSON). Needs a running queue worker; `IMPORT_DRAFT_EXECUTION_QUEUE` picks a dedicated queue.
While it is off, `POST /verify` leaves the draft in `verifying` and nothing is imported, as before.

When it is on, a successful `POST /verify` moves the draft to `queued` and dispatches `ProcessImportDraftJob`
after the commit. Repeating `POST /verify` on a draft verified while imports were off queues it. The job moves
the draft to `importing`, then ends it with `import_result` and an `import_completed`, `import_needs_attention`
or `import_failed` event:

- `create_new`: the staged files are laid out under their manifest paths in `{staging}/{draft}/book`, a new
  Book is persisted from the plan's confirmed metadata with exactly the plan's `target.relative_directory`, and
  the files are moved into that folder with the library's own mover. The Book row and the move share one
  database transaction, so a failed move leaves no book record. State `completed`,
  `import_result {outcome: imported, book_id, directory_path}`; staged bytes are deleted.
- `skip`: staged bytes are deleted; state `completed`, `import_result {outcome: skipped}`.
- `merge` and `replace` are not run yet: state `needs_attention`, `reason duplicate_action_not_supported`.
- The approved folder taken since approval (`reason target_unavailable`), or a folder ending in two equal
  segments that the mover would fold (`reason target_path_unsupported`): state `needs_attention`, nothing moved.
  The server never picks another folder.
- Anything else that goes wrong: state `failed`, `reason import_failed` (details in the log).

Staged bytes of `needs_attention` drafts are kept; `imports:purge-staging` only removes those of cancelled,
failed and expired drafts. The job runs once (`tries = 1`): a worker killed mid-import leaves the draft in
`importing` for an operator to look at.

## Rules

- Paths are relative, POSIX, NFC-normalized and unique case-insensitively. Absolute, drive-letter,
  backslash, `.`/`..`/empty-segment and control-character paths are rejected with 422.
- Errors: `{ "contract_version": "imports.v1", "error": { "code", "message", "details", "retryable" } }`.
- Retrying a POST with the same `Idempotency-Key` and body replays the stored response
  (`Idempotent-Replayed: true`); a different body with the same key is `422 idempotency_key_reused`.
- Only the owner (or an admin) can read or cancel a draft; others get 404.

## Audio sample requests (evidence)

Opt-in: `IMPORT_DRAFTS_AUDIO_EVIDENCE_ENABLED=true` together with `IMPORT_DRAFTS_AI_ENABLED=true`, after
`php artisan migrate` has added `import_drafts.evidence_requests` (additive, nullable JSON). Capabilities then report
`imports.audio_evidence: true`.

When the title or the authors are not proven by a real source (an embedded tag, NFO, online lookup or an earlier
edit at confidence >= `audio_evidence.proven_confidence`; the folder name and the AI's own guess do not count) and the
client's observation listed the `audio_snippet` capability, interpretation does not finish. It stores the
recommendation it already has, keeps the draft `interpreting`, and adds one entry to `draft.evidence_requests`:

```json
{"id": "ev_k3...", "type": "audio_snippet", "status": "pending", "file_id": "f_01", "start_ms": 0,
 "duration_ms": 20000, "max_bytes": 2097152, "media_types": ["audio/mpeg", "audio/mp4", ...],
 "expires_at": "2026-10-03T00:25:00Z"}
```

plus an `evidence_requested` event (`data`: `request_id`, `type`, `file_id`, `expires_at`). The client answers with
`POST /imports/drafts/{id}/evidence/{requestId}`: `{"status":"unavailable"}` or
`{"status":"provided","media_type":"audio/mpeg","sha256":"<hex>","data_base64":"..."}` (an `evidence_answered`
event follows). A provided sample goes through `AIBookProcessor::processAudioSample`; whatever it hears fills only
fields the files left empty (provenance `audio_analysis`, confidence 0.7) and interpretation completes. An
unavailable answer, or no answer within `request_ttl_seconds` (a delayed job closes it), completes with the
recommendation already made plus an `audio_evidence_unavailable` / `audio_evidence_expired` warning. The sample is
deleted after use and is never kept with the draft.

## Book discovery (`POST /api/v1/imports/discoveries`)

The Kotlin clients never decide what is one book. They send the names and sizes of what the person chose and the
library applies the `book:import` rules (`ImportBookDiscovery`, no filesystem, nothing stored):

| Old rule | Where |
|---|---|
| `processSpecificPaths`: a chosen file is a single-file book (over 10 MB unless `force_include`); a chosen folder is a container only when more than one non-`extras/artwork/scans/covers/sample` sub-folder holds audio and it has no `CD/Disc N` folders, then each such sub-folder is a book; otherwise the folder is ONE book with all audio beneath it | `mode: paths` |
| `scanForAudiobooks`: every folder that directly holds audio is a candidate, `CD/Disc N` folders merge into their parent, a folder containing another candidate is a container, the scan root is never a book, books must exceed 10 MB | `mode: scan` |
| `detectMultiBookPattern` (`Series [2-4]`, `Series - [2-4]`, `Series (2-4)`) + `analyzeMultiBookFiles` | `multi_book_part` per number, or `multi_book_combined` when fewer than two numbers match |
| `detectFlatArchive` (names, common prefix, then up to three files' album/title tags) | the folder stays one book and `evidence_needed` lists the files whose `album`/`title` tags are wanted; resend them in `tags` |
| Merge into Parent Book / Reprocess as Multi-Book Archive | `overrides: [{path, action: single\|split}]` |

Parts carry only their own files plus `metadata.json` / `cover.*` beside the first file. Paths are relative,
forward-slashed and start with the chosen item's own name; absolute or escaping paths are a 422. Limits:
`import_drafts.discovery` (`IMPORT_DISCOVERY_MAX_ENTRIES`). Older servers lack `imports.book_discovery`.

The Kotlin apps send a base directory in `mode: scan` with only its audio files as `file` entries (the server derives every folder
from the paths, so no `dir` entries are needed) and one selection, the base directory's own name. A base directory too big for one
request (`discovery.max_entries`) is split by the client into several requests with the same selection, keeping whole subtrees
(including all `CD/Disc N` folders of a book) in one request, so the books found are identical to one big request; one folder with
more audio files than a request allows cannot be split and is refused client-side. The result for the real `/media/download`
(1,780 folders, 10,250 audio files) is 1,501 books.
