# Audiobook Librarian Project Blueprint

## Overview

Audiobook Librarian is a Laravel-based web app for managing audiobooks, supporting admin CRUD, user management, and Google Books autofill. Its SQL-backed application services use Laravel's configured database connection; SQLite, PostgreSQL, and MySQL are installation choices. The backend also provides a REST API that supports integration with an Android app client. Automated tests run exclusively against SQLite in-memory via a bootstrap database safety check; any misconfiguration aborts immediately to protect live data.

The API now supports host-based library profile resolution in a single runtime: incoming host name selects an active library profile (for example `main` vs `librivox`) and switches database connection plus book storage roots at request time while preserving the same API routes and response contract.

The scheduled `books:validate-directories` command checks that the configured book storage root exists before it updates `directory_exists`. When storage is unavailable, it exits with failure and leaves book availability unchanged; a missing mount must not make the catalog disappear from API listings.

Unavailable catalog records are audited against available replacements by book ID, metadata, and real directory presence before cleanup. A verified database backup and user-activity check precede recoverable trash moves; near matches with different editions or narrators remain for review.

The book list keeps its list-view action buttons on one line, renders a row spanning the Title through Length columns (`colspan="6"`) listing visible tags for each book, and displays a Needs Review badge in each view for records flagged for review, including those marked by library repair scans.

Admin book saves and `book --update-length` refresh length and audio file count when the audio file list, sizes, or modification times change. A missing fingerprint triggers an initial scan; unavailable or unreadable audio never replaces the stored length. `--dry-run` previews the refresh.

## Reading Progress & Statistics Requirements

See `docs/requirements/reading-progress-and-stats.md`.

## 1. Tech Stack

- Livewire 4.4.8 addresses the authorization bypass advisory affecting 4.3.0 through 4.4.7.

- **Backend:** Laravel (PHP) — provides both web and REST API endpoints
- **Frontend:** Blade, Bootstrap 5, jQuery, jQuery UI (Autocomplete)
- **JavaScript checks:** Jest 30 with the matching jsdom environment covers browser logic; Vite builds the production assets. `npm audit` checks the locked dependency tree.
- **Frontend security:** The dependency lockfile uses patched Vite 6.4.5 and follow-redirects 1.16.1; the shell-quote override pins 1.12.0 to avoid command-injection advisories affecting concurrently.
- **Styles:** Application Sass uses the module system and configures Bootstrap's theme variables at load time. Bootstrap 5 still ships legacy Sass internals, which Vite treats as quiet third-party dependencies while continuing to report application-level deprecations.
- **Database:** Laravel SQL connection (SQLite, PostgreSQL, or MySQL); cache and queues are configured separately
- **Other:** Google Books API integration
- **API Clients:** Android app (in development/production)

## 2. Core Features

- Book import metadata lookup progress & pipelined background preloading: the import process reports progressive visual progress during metadata lookups across five stages weighted by historical execution times (10% file scan/tags, 55% AI metadata analysis, 80% external enrichment, 90% duplicates/series, 100% finalizing). During file copying of one book, background data lookup is pipelined for the next book via `LookupBookMetadata` (`book:lookup`). Background work does not render redundant progress, enabling the next book's progress bar to resume at a point above 0% (e.g. 55% or 80%) or immediately transition to the review UI when completely preloaded.

- Import metadata editing highlights the next menu option after an edit; Left and Right jump to the first and last options.

- Book editing accepts series numbers as text, preserving non-numeric series labels.

- The Admin navigation menu groups skins, themes, and badges for signed-in users, plus user management, database admin, and queue for administrators.

- The system tags page browses a paginated book list by tag, title/author and genre. Users with manage-tags permission can add or remove one system tag from selected books on the current page.

- Book search uses one shared `/books` template for browsing and management; legacy `/admin/books` bookmarks redirect there. The `manage-books` permission layers management actions, missing-directory visibility, full catalog inclusion, every legacy sort option, result counts, and a duration-bearing list view onto the browsing views; full administrators additionally retain the AI Library Assistant. Search (web book list, `GET /books`, `GET /books/search`, and `GET /api/v1/books/search`) supports inline name tokens (`genre:Fantasy`, `author:"Name"`, `series:Name`, `tag:Name`) alongside the existing id tokens (`genreId:N`, `authorId:N`, `seriesId:N`, `bookId:N`), including combined positive genre and negative tag filters such as `genreId:1 tag:-spicy`. An opt-in `semantic=true` toggle ranks results by AI semantic similarity via the recommendation engine's embedding pipeline instead of exact/partial text match (falls back to normal search when no embedding provider is configured).
- All guards (`web`, `api`, `api_test`) authenticate as the Eloquent `App\Models\User` model: `DocumentUserProvider` retrieves/validates users through Eloquent directly instead of wrapping them in the legacy `DocumentstoreUser` value object. Previously `Auth::user()` returned `DocumentstoreUser` on session requests but `User` on bearer-token requests, so any code touching Eloquent relations (e.g. `UserLibraryController`'s queue/history pages) or non-whitelisted attributes crashed or silently read nulls in production while `actingAs()`-based tests passed. `tests/Feature/UserLibrarySessionAuthTest.php` locks the real session-login path in. `DocumentstoreUser` survives only as a lightweight DTO (console `ApiServiceClient`, legacy test fixtures).
- Book CRUD (admin). Book detail views call tag/group services with the session-authenticated Eloquent `User` model directly, as required for persisted user relationships.
- Book metadata corrections submitted through the API remain pending until an admin reviews them; submissions notify every admin and super-admin by email. The admin contribution API allowlists editable metadata fields and only approves/applies a proposal when its submitted original values still match the book, preventing a reviewer from overwriting newer metadata.
- Author listings count every linked, non-deleted book, including books awaiting review or with a temporarily unavailable directory. The server refuses to delete an author while any non-deleted book remains linked, so an inaccurate browser count cannot cause data to disappear from the author list.
- Author edit pages use that same complete active-link definition: a linked book remains visible even when it needs review or its directory is unavailable, so the edit UI agrees with deletion protection.
- Composite author repair uses a transactional normalizer: each retained named author receives every active book link before the source composite is soft-deleted. Explicit editor, translator, contributor, and foreword credits are omitted rather than becoming author records; known group/organization values remain untouched for manual review.
- Legacy `/admin/books` redirects preserve every query parameter. Redirects for the top-level blended management surfaces (`authors`, `genres`, `series`, `tags`, and `badges`) also accept legacy write methods and issue a `307`, preserving the request method and submitted fields at the new path.
- `/books` is driven by its query string: the filter form is a plain GET form, and results, pagination links and per-page links are rendered by the server (`BookController::index()`). Do not reintroduce client-side searching or paging that leaves the URL behind — a reload, the back button and the after-edit return URL (`last_admin_list_url` / the edit form's referer) all depend on the URL describing the list. `/api/books/json` (`jsonIndex`) remains as a JSON endpoint but the page no longer uses it.
- Users & access control is role/permission driven: roles are database-backed groups of permissions (`roles` + `role_permission`, seeded from the canonical `App\Models\Role` map) keyed by the `users.role` string; `User::hasPermission()` resolves the role bundle plus direct per-user grants (`permission_user`). The ordinary roles (`user`, `library-user`, `hybrid-user`) imply the standard library-management bundle (books/authors/genres/series/tags/badges); admin roles imply everything (string-based admin bypass retained as a safety net for permission keys added after seeding); `unverified` and the pure-listener `librivox-user` imply nothing. Enforcement stays in `permission:` middleware + dynamically defined Gates. New admin-created accounts and approvals default to `library-user`; admin assignment controls exclude legacy `user`, while existing `user` accounts retain their role until explicitly changed. The admin user edit page marks role-derived permissions. `GET /api/v1/user` and `GET /api/v1/me` expose `role` and the effective `permissions` list.
- Import drafts (`imports.v1`, phase 1 of the importer rebuild in the `audiobook-librarian-importer` repo): the Kotlin desktop and terminal importers send a small `SourceObservation` (relative paths, sizes, fingerprints, raw tags; never absolute paths or audio) to `POST /api/v1/imports/drafts`. `App\Services\Imports\ImportDraftService` owns lifecycle, ownership (owner or admin), revisions (`ETag`/`If-Match`, `409 draft_revision_conflict`) and the append-only `import_events` log; `SourceObservationValidator` + `ImportRelativePathNormalizer` reject absolute, traversal, backslash, control-character and case-insensitive-duplicate paths; `RequireImportIdempotency` stores successful POST responses per user/route/key for 24h. Errors use the contract envelope `{contract_version, error{code,message,details,retryable}}` via `ImportApiException::render()`. Gated by `config/import_drafts.php` (`IMPORT_DRAFTS_ENABLED`, default off) and the `import-books` permission. Phase 2: `InterpretImportDraftJob` -> `ImportInterpretationService` (locked transitions, one revision + one event each) -> `ImportObservationInterpreter` (adapts raw tags/NFO/name into the legacy `BookImportService` helpers, provenance per field, optional `ImportMetadataEnricher`) and `ImportRecommendationPolicy` (duplicates via `findExistingBook`/`findSimilarBooks`, relative targets via `generateDirectoryPath`/`directoryPathHasRealConflict`, `required_decisions`). The job carries the active library profile and re-applies it via `ResolveLibraryProfileFromHost::activateProfile()`. Phase 3: `ImportDraftReviewService` (PATCH, If-Match required, `ImportMetadataValidator` rejects rather than rewrites, `user_edit` provenance, re-derive via the policy, plan invalidation when editing an approved draft) and `ImportPlanService` (approval validation against the current recommendation, live target recheck, immutable `import_plans` row stored exactly as approved). An unavailable target at approval, or a no-op PATCH, runs `ImportDraftReviewService::refreshTargets()`: policy parts are re-derived from the stored metadata, and a change bumps the revision once with a `targets_refreshed` event (an approved draft fails with `approved_plan_stale` instead). The approval commits that refresh before returning `target_unavailable`. Phase 5: `ImportTransferService` (upload sessions, HEAD/PATCH chunk appends under a draft-then-file row lock, completion hashing, `verify` with a `transfer_verified` audit event bound to `plan_revision`, `resetTransfer()` used by plan invalidation) and `ImportStagingStore` (private staging under `import_drafts.staging_root`, paths derived only from the draft public id and file row id, truncate-to-confirmed-offset appends); `imports:purge-staging` removes staged bytes of cancelled/failed/expired drafts. Phase 6 (hand-off): with `IMPORT_DRAFTS_EXECUTION_ENABLED` (default off) `verify` calls `ImportExecutionService::queue()`; `ProcessImportDraftJob` (one try, profile-aware, guarded by a per-draft cache lock) re-checks the staged files, lays them out, and runs `persistConfirmedBook()` + `moveFilesToLibrary()` with the approved folder. Only `create_new` adds a book; everything it cannot do exactly as approved ends in `needs_attention`.
- Book form: multiple authors/series (autocomplete), Google Books autofill, genre selection, file uploads, and session-authenticated audio preview from persisted book directories
- Import asks the AI for freeform content tags per book (including a `spicy` tag when there is clear evidence of explicit sexual content), shows them on the review summary, allows editing during interactive review, and stores confirmed tags as system-scope book tags. Author/narrator name lists are split on `&`, `/`, and "and" as well as commas, both from the AI response and from ID3 tags.
- Multi-book split imports give each split-out book its own AI lookup and its own file-tag/filename parsing for author/narrator, rather than inheriting a single whole-folder AI guess that may have been sampled from a different book's files.
- Audible enrichment search retries a ladder of query variants (drop series number, drop series name, add author) when the exact-title search finds nothing.
- Library Repair detects path-genre mismatches (the first storage directory is absent from the book's genre assignments) and title-directory mismatches, records repair issues, adds dedicated Needs Review tags, and can filter repair issues by any Needs Review tag. The nightly scan reevaluates every repair type and resolves an issue after it is corrected outside the repair page.
- `book:import --repair-title-mismatch-date=2025-08-06` reopens the affected import batch through the normal AI, audio-tag, directory, enrichment, and interactive confirmation flow while preserving each existing record ID and its physical audio directory. It requires an expected-count guard before any record is reviewed.
- Completing or safely skipping a title-mismatch repair clears only that repair reason, resolves its Library Repair issue, and reports the remaining batch count. Import genre lists preserve every valid selection, use `Other` only as the no-specific-genre fallback, and are editable as a complete comma-separated list.
- The title-mismatch repair uses the normal import progress UI, initialized with the selected repair batch and advanced after every reviewed record.
- `book:import` prefetches lookup data: `ImportLookupRunner` (shared with `book:lookup`) is run by the background `book:prefetch-lookups` worker for the whole batch and stored via `ImportLookupCacheService` in the `import_lookup_cache` table (status pending/running/foreground/complete, progress, owner PID, source fingerprint). The import claims or waits per book so work is never duplicated; `--no-prefetch` disables it and `--prefetch-generate|show|clear` manage entries per path.
- The `bin/import-bk` wrapper recognizes repair options with separate values, so repair mode reaches `book:import` rather than falling through to normal path scanning.
- Repair expected counts are an upper-bound safety guard: a resumed batch may contain fewer records because earlier confirmed repairs remove their target marker, while empty or larger batches are rejected.
- For repair proposals with no tag or AI author, the existing library directory's author segment is used as reviewable fallback context before external enrichment.
- Repair AI context supplies the full library path, and prompt sanitization retains author/series/title context while stripping unrelated leading filesystem segments.
- Repair files move only after the user confirms a directory different from the original; unchanged paths are in-place metadata updates, and move failure restores the old database path for retry.
- Cover updates in import review aggregate enrichment, embedded-tag, and all directory-image sources for a user-selected preview; an explicit selection may replace the current cover.
- Import confirmation treats a source directory already located at the selected library path as metadata-only, including when the book root is a symlink to the source's physical path. Distinct source/destination collisions still require review.
- Book form metadata search/autofill supports Audible, Google Books, AudiobookBay, and Hardcover.
  Metadata autofill must preserve any existing selected genre, including genres inferred from the directory path, and may only apply provider genres that match configured genre options when no genre is selected.
- Authors/series autocomplete via jQuery UI, server-side filtering
- Google Books API integration for autofill
- Admin/user management
- The admin database page embeds Adminer behind the existing authenticated admin route. Its Laravel-configured Adminer subclass supplies connection defaults and delegates the bundled Gemini SQL-helper UI hooks.
- Account deletion with email verification, immediate access revocation, a 30-day cancellation period, and scheduled permanent erasure. Reachable two ways: in-app (bearer-token API, `AuthController::deleteAccount()`, its own OTP re-verification) and via the web without the app installed (`ProfileController::destroy()`, session-authenticated via the existing email-OTP login at `/login`) — the latter exists specifically to satisfy app-store account-deletion requirements (Amazon/Google Play) for users who no longer have the app.
- Mobile clients connect to self-hosted servers only through publicly trusted HTTPS endpoints; Docker HTTP listeners remain loopback-only behind a TLS reverse proxy. Storage, import, backup, and Librivox paths are environment-configurable and default to portable application-storage locations.
- Cluster sync (design in `docs/CLUSTER_SYNC.md`, phases 1-6 built, phase 7 in progress): servers keep their own databases and exchange change packets. Records are identified across servers by `sync_uuid` (`HasSyncUuid`, `SyncedTables`, `cluster:backfill-uuids`) and merged per field by `HybridLogicalClock`; `ClusterClock` persists this server's id and clock in `cluster_state`, `cluster_peers` holds peers and `sync_changes` is the outbox filled by `SyncCaptureObserver`/`ChangeRecorder` (entities and synced fields defined in `SyncSchema`, per-field clocks in `sync_field_clocks`, `cluster:rescan`) and merged in by `ChangeApplier` (per-field last-writer-wins); peers fetch changes from the `cluster.peer`-guarded `ClusterController` (`PeerSignature` HMAC, `ChangeFeed`) and `cluster:pull` (`PeerClient`, `PeerPuller`) applies them; peers are managed with `cluster:peer`; accounts sync too and are paired by `cluster:link-users` (`UserLinker`); user-owned rows (positions, progress, bookmarks, statuses, favorite authors, events, list items/members/invites) sync under identities derived from their keys (`RecordIdentity`, `KeyedRecordMerger`), while reading lists and listening goals carry a `sync_uuid` and sync hard deletes as a `_deleted` clock; changes are also pushed (`PushClusterChanges` job, `PeerPusher`, `cluster:push`, `POST /cluster/apply`, per-peer push cursor and backoff); peers in archives mode also exchange book files (`BookArchive` manifest, `ClusterArchiveController`, `ArchiveFetcher`, `FetchBookArchive`, `cluster:archive`); concurrent edits of one field are logged by `ConflictLog` into `sync_conflicts` (`cluster:conflicts`).
- Proxmox deployment: `deploy/proxmox/librarian-ct.sh` creates a Debian 13 LXC (Caddy + php-fpm + local Redis + queue worker) that clones the repo over a deploy key; `librarian-update` (also `update` in the container) builds releases from a branch, tag or release tag into `/opt/librarian/releases`, shares `storage/` and `.env`, runs forward-only migrations after a dump, and rolls back the build on a failed health check. Until application-level clustering exists the container shares the primary's database and NFS books. See `docs/PROXMOX.md`.
- Production installs require the Laravel scheduler plus a queue worker. Docker runs both under supervisor; native installs must configure `schedule:work` or a one-minute `schedule:run` cron and a managed `queue:work` service. `docs/INSTALLATION.md` documents required and optional scheduled jobs, including low-load chunk-hash precomputation.
- The login page includes a locally bundled QR code generator for the mobile server-connection link, avoiding a runtime dependency on a third-party CDN.
- The Skin Store is a separate `www.ablibrarian.com` service, not a capability of a selected self-hosted library backend. New clients browse, preview, and download free skins from www directly; the web navigation links directly to the canonical www gallery, while this server keeps its skin/theme proxy only for legacy-client compatibility and never owns Store payments or entitlements.
- Download manifests can optionally include per-chunk SHA-256 hashes for local files; those hashes are cached in `book_file_chunk_hashes` after first generation and can be precomputed with `books:cache-file-chunk-hashes` during low system load. The precompute command reports book id, author, title, and elapsed processing time for each processed book. Normal bounded runs use a DB-only missing-cache filter; `--refresh` opts into filesystem size/mtime checks for stale or partially missing hashes. Explicit book selection accepts repeated `--book` values and inclusive ranges such as `--book=100-150`.
- Optional speech-to-text for the apps' text sync: `ClipTranscriptionService` transcribes up to 30 s of a book file (cut by `AudioClipExtractor` with ffmpeg, after the client's size/first-chunk-hash check) or of an uploaded WAV/FLAC clip through `WhisperTranscriptionService`, an OpenAI-compatible Whisper sidecar run by the `transcription` docker-compose profile. Nothing is stored, logs hold ids/timing/status only, and `/health/capabilities` advertises `TRANSCRIPTION`/`TRANSCRIPTION_SERVER_FILES` only while they work.
- `librarian.json` includes chapter metadata when available. Chapters are persisted in the `chapters` table with start offsets so JSON can be regenerated from the database; JSON-only chapters are imported into the database when discovered. Embedded audio chapter detection is an explicit `books:detect-chapters` command so UI-triggered JSON regeneration does not run slow `ffprobe` work. Explicit book selection accepts repeated `--book` values and inclusive ranges such as `--book=100-150`.
- `books:rescan-files` is the forced refresh after a book's audio files change on disk. Per book, in order: zero-run integrity scan (`ZeroRunScanner`; a suspect book is skipped entirely), `directory_exists`/`directory_last_checked`, duration and audio file count (`BookAudioDurationRefresh` with its fingerprint cache bypassed), chapters (embedded; else one per file with source `files` for multi-file sets; stale rows cleared and the stale `chapters` list removed from `librarian.json` so `updateLibraryJson()` cannot re-import them), `file_tags`, cover, `librarian.json`. Covers (`BookCoverReview`): a missing cover is filled from an image in the folder or the embedded picture; an existing cover is never changed automatically - a different embedded picture is staged in `storage/app/private/cover-conflicts/` with a JSON ledger (pending and dismissed hashes) and resolved with `--review-covers` (keep, use new, later; `use new` writes `cover_<hash>.<ext>` and leaves the old file). Selection: ids, `--book` ranges, `--directory`, `--all`; every step has a `--skip-*` switch and `--dry-run` saves nothing.
## 3. Data Structures

### Book Data Model

### Series Field (Canonical Format)

- The `series` field is always an array of objects, each with `seriesName` (string) and `number` (string or int):
    ```json
    "series": [
      { "seriesName": "Buryoku", "number": "9" }
    ]
    ```
- All code (backend, frontend, API) expects and produces this format only.
- Persisted `book_series.series_number` values remove ordinal zero-padding on every application save path (`"003"` becomes `"3"`), while valid values below one (such as `"0.5"`) and non-numeric text remain unchanged.
- A book that contains several books of a series (box set, omnibus) has one series entry whose `number` lists them in canonical form: `"1-3"` (run), `"1,4"` (list) or `"1-3,5"` (both); the directory name carries the same list (`01-03 Title`). See `App\Support\SeriesNumbers`.
- Legacy formats (string, key-value, separate objects) are not supported.
- Migration: update any old data to this format.

### Book Record (MySQL, via Eloquent)

```json
{
  "title": "The Way of Kings",
  "authors": ["Brandon Sanderson", "Co-Author Name"],
  "series": [
    { "seriesName": "Stormlight Archive", "number": 1 },
    { "seriesName": "Cosmere", "number": 15 }
  ],
  "description": "Epic fantasy novel...",
  "coverImage": "covers/way-of-kings.jpg",
  "directoryPath": "audiobooks/way-of-kings",
  "genre": ["Fantasy", "Epic"],
  "createdAt": "2025-05-20T14:00:00Z",
  "updatedAt": "2025-05-20T14:00:00Z"
}
```

Authors, series, and genres are normalized MySQL tables joined through `author_book`, `book_series`,
and `book_genre` pivot tables (see [API Documentation](docs/API.md) and
[librarian.json Format Reference](docs/librarian-json-format.md)); this is the API-facing shape.

- **Authors:** Array of strings, each an author name.
- **Series:** Array of `{ seriesName, number }` objects (see Series Field above).
- **Genre:** Array of strings.
- **Cover image:** Path or URL to image.
- **Directory path:** Path to audiobook files.
- **Timestamps:** ISO8601 strings.
- **Other:** Additional metadata as needed (e.g., Google Books ID, language, tags, etc.)

## 4. Key Backend Components

- `Admin\BookController`: CRUD, autocomplete endpoints, REST API endpoints
- `Admin\BookFilesystemController`: admin filesystem AJAX endpoints (rename/move directory path helpers, directory browser helpers)
- `BookFilesystemService`: filesystem operations for book directories (rename/list/browse) with document store updates
- `LibraryRepairService`: nightly scanner that detects missing/orphan/duplicate/nested/numbered-suffix directories, auto-fixes safe cases, and records issues with minimal metadata
- `BookImportService`: preserves detected series numbering from enrichment and directory names, including validated trailing-number names such as `Magic Eater 5`. Implements chunked stream-based file copying (`copyFile`) using 2MB chunked `fread`/`fwrite` with dynamic progress reporting callbacks and visual progress bars (`[████...░░░░]`) in `BookImportService` and `ImportUIService`, rendering overall book progress at the top progress section and in-place updating nicely colored lines in the activity log for individual file copy and data gathering progress without flooding the buffer. Accompanied by non-restartable signal handling (`pcntl_signal` with `restart_syscalls=false`) in `ImportBooksFromDownloads` so Ctrl-C cleanly interrupts long operations, and asynchronous background database backup (`startDatabaseBackupInBackground`) which runs concurrently with file scanning and AI review, with `ensureDatabaseBackupComplete` ensuring the backup finishes before the first database insert or update.
- `LibraryRepairScanCommand` (`library:repair-scan`): CLI entry point for manual or scheduled scans (JSON mode, selective issue filters, optional auto-fixes)
- `AppRefreshCommand` (`app:refresh`): Clear caches, run migrations, restart queue workers, reset OPcache, reload PHP-FPM, and build frontend assets when changes are detected.
- `ClientAppInstallOptions` (`app/Support`): builds the welcome email's per-platform install steps from config — store link, or the Google Play test track / TestFlight beta when a platform has no store release (`ABLIBRARIAN_APP_BETA` auto/always/never), plus optional desktop downloads. `WelcomeMail` also carries the server address for connecting by hand.
- `EmailOtpController`: passwordless email OTP/magic-link login — request/verify (API and web-session), magic-link landing page with `apiUrl`-aware deep links (`AppConnectLinks::magicPlayerDeepLink`/`magicLibraryDeepLink`/`androidMagicIntentLink`) so self-hosted installs route back to the issuing server; gated end-to-end by `MailConfiguration::isMailConfigured()`. `Admin\UserController`/`Api\AdminUserController` expose "send login email" and "generate login QR" for existing users from the admin UI. The login-QR URL embeds the account's username and the plaintext 6-digit code as query parameters (`.../auth/magic/<token>?username=<u>&otp=<code>`) alongside the one-time magic token, and the JSON response also returns `server_name`/`api_url`/`username`/`email`/`code`/`token`, so the same QR serves both a regular camera scanner (browser → magic landing → app deep link) and the Librarian app's connect-screen scanner (token redeemed directly via `POST /auth/otp/verify`).
- `Admin\LibraryRepairController` + `/admin/library-repair`: paginated UI for reviewing Library Repair Issues, defaulting to pending issues with a “Show resolved” toggle, inline book edit shortcuts, AudiobookBay search links, per-issue rescans, and missing-directory import helpers
- `App\Services\Embeddings\EmbeddingPipeline` + `EmbedBookJob`: embeds each book's metadata (+ AI-generated cover caption) into a local vector store (`neuron-ai`, `file` driver); `book_embeddings` table tracks staleness, `books:backfill-embeddings` catches up existing books.
- Community sharing (`Api\RecommendationController`, `Api\CommunityController`, `Api\NotificationController`, `App\Services\Community\CommunityAudience`, `CommunityNotifier`, `App\Support\CommunityStatus`, `config/community.php`): each server is a closed community with no cross-server links. `CommunityAudience` is the single reach policy (active roles only, blocks in either direction via `BlockedEntity::TYPE_USER`, `users.community_family_only` limiting a person to their own `accountRootId()`; members address their own groups, admins any group or everyone). Recommendations fan out to one `user_recommendations` row per recipient with a shared `batch_id` and per-recipient seen/dismissed/reaction/reply state. `CommunityNotifier` writes `user_notifications` rows honoring per-type `notification_preferences` (show, badge, off); clients fetch them with an id cursor during sync (the `/sync/events` response carries the cursor), so there is no remote push and no dependency on any central service. `EnsureCommunityAvailable` (`community` middleware) refuses every community route on demo installs (`community_demo_only`) or when `COMMUNITY_ENABLED=false`.
- Shared book lists (`Api\UserListController`, `Api\UserListSharingController`, `Concerns\AuthorizesListAccess`, `Services\Lists\UserListPresenter`, models `UserList`, `UserListItem`, `UserListMember`, `UserListInvite`): a list belongs to its owner (`user_lists.user_id`) and carries a comment (`description`) and the owner's `sort_mode`; items carry `position`, `added_by` and an open `note`. `user_list_members` holds a pending or accepted membership with an `editor` or `viewer` role (owner is implicit); `user_list_invites` holds 7-day, reusable, revocable short codes that QR codes also carry. Access: view = owner or accepted member, edit = owner or accepted editor, manage = owner only, checked by `AuthorizesListAccess` (not Gate, so admins do not see other users' lists). Sharing routes live in the `community` middleware group; reach and blocks reuse `CommunityAudience`, and a share to someone who blocked the owner is silently not recorded. Notifications use the `list_share` type through `CommunityNotifier`. `UserList::resolveRouteBinding` prefers the caller's own or joined list when ids collide.
- `App\Services\Recommendations\RecommendationEngine` + `RecommendationStrategyInterface` (`app/Services/Recommendations/Strategies/*`): Netflix-style "discovery shelves" for Browse. Precomputed per-user into `recommendation_shelves`/`recommendation_shelf_books`, served by `Api\DiscoveryController` (`GET /discovery/shelves`, `GET /discovery/shelves/{shelfKey}/books`); `DELETE /discovery/shelves/{shelfKey}` dismisses one shelf for the current user, including after recomputation. Series-book API responses include Needs Review books and their genres. Recomputed via `RecomputeRecommendationsJob` on `BookStatusUpdated` and by the daily `books:refresh-recommendations` command. `Api\DiscoveryController::surprise()` (`GET /discovery/surprise`) is a separate, live-computed single-book pick, not a cached shelf.
- `Api\BookSeriesGenreController::booksByGenre()`/`seriesByGenre()` (`GET /genres/{genre}/books`, `GET /genres/{genre}/series`): sortable genre detail sub-lists alongside the existing `authorsByGenre()` (now also `sort=random`-capable). `Api\BookAuthorController` now populates `image_url` (an author's book cover) and `sample_book_titles` instead of always-null placeholders.
- `App\Services\UserTagFilterService` + `UserTagFilter` model: require/ban tag content filter with two scopes — `scope=user` (`owner_key` `"user:{userId}"`), a personal filter the owner adds/removes at will via `Api\UserTagFilterController` (`/users/me/tag-filters`, web or client); `scope=system` (`owner_key` `"account:{accountRootId}"`), an account-wide filter applying to every member of the account (a `User.parent_user_id` hierarchy — a user with no parent is the root of their own account), settable only by a full admin (`Api\AdminUserTagFilterController`, `/admin/users/{id}/tag-filters`, or the admin user-edit Required Tags / Ignored Tags fields), the account's parent user, or a member the parent flagged `User.is_filter_manager` (`Api\AccountTagFilterController`, `/users/{id}/tag-filters/system`) — see `User::canManageSystemFiltersFor()`. Applied inside `SqlDatabaseService::listBooks()` unconditionally (both scopes AND together), so every listing/search/discovery surface respects it automatically.
- **Web Routes:**
    - `/admin/books` (CRUD)
- `/admin/library-repair` (issue triage dashboard)
    - `/admin/books/create`, `/admin/books/{book}/edit`
    - `/admin/books/autocomplete/authors` (AJAX autocomplete)
    - `/admin/books/autocomplete/series` (AJAX autocomplete)
    - `/admin/books/import-from-title` (Google Books autofill)
- **REST API Routes:**
    - `GET /api/v1/books` — List books
    - `GET /api/v1/books/{id}` — Get book detail
    - `POST /api/v1/auth/google` — Google Sign-In
    - `POST /api/v1/auth/facebook` — Facebook Sign-In
    - `POST /api/v1/auth/apple` — Apple Sign-In
    - `GET /api/v1/authors` — List authors
    - `GET /api/v1/series/{seriesId}` — Series detail
    - (additional endpoints for Android app support; see [API Documentation](docs/API.md) and `docs/openapi.json` for the full, authoritative list)

## 5. Frontend Integration

- **Blade:** Book form uses `.author-autocomplete`/`.series-autocomplete`, `window.BOOK_FORM_ROUTES`
- **JS:** `public/js/admin/books/form.js` handles dynamic rows, autocomplete, Google Books autofill

### External Integration Tests

- Standalone external integration tests for metadata lookup live under `tests/External/MetadataLookup`
- Run via `composer test:external-metadata`

## 6. Design Decisions

- Server-side filtering for autocomplete
- Laravel's configured SQL connection (via Eloquent) as source of truth
- All dynamic logic in external JS
- Modern UX with jQuery UI

## 7. Refactors & Cleanups

- All JS moved to external files
- jQuery/jQuery UI loaded globally
- Removed redundant controllers
- Linting/code style improvements ongoing
- DocumentStore integration in tests uses a dedicated MockDocumentStoreService so feature/unit tests run without the live database

## 8. Known Issues & TODOs

- Some PHPCS lint errors remain
- Add more robust AJAX error handling
- More modularization/testing possible

## 9. How to Extend

- **Add autocomplete:** endpoint in BookController/SqlDatabaseService, route, field, JS
- **Add book metadata:** update Eloquent model/migration, form, validation, display

## 10. Contributors & Structure

- **Controllers:** `app/Http/Controllers/Admin/BookController.php`
- **Services:** `app/Services/SqlDatabaseService.php` (primary `DocumentStoreServiceInterface` implementation)
- **Views:** `resources/views/admin/books/form.blade.php`, `layouts/app.blade.php`
- **JS:** `public/js/admin/books/form.js`

---

## Appendix: Screenshots

### Create Book Form

![Create Book Form](public/screenshots/Screenshot-Book%20Form.png)

### Book List View

![Book List View](public/screenshots/Screenshot-Book%20List.png)

### Import Author View

![Import Author View](public/screenshots/Screenshot-Import%20Author%20View.png)

### Login Screen

![Login Screen](public/screenshots/Screenshot-Login.png)

---

This blueprint summarizes the architecture, features, and design up to this point. Use for onboarding, planning, or future extension.

- Books page display state (view type, per page, sort) is stored per user in `users.book_list_preferences` (JSON) via `App\Services\BookListPreferenceService`, written through `POST /books/set-preference`; session is the fallback for guests.
- `user_book_status` permits external books with a nullable `book_id`; uniqueness of non-null library-book pairs is enforced by `user_book_status_user_book_unique` on PostgreSQL/MySQL. The main document store uses Laravel's configured SQL connection; SQLite, PostgreSQL, and MySQL are exercised by installation smoke checks.
- `GET /statistics/trends` uses daily buckets for week/month views and portable in-process monthly buckets for the year view.
- Automatic `backup:database` scheduling is registered only for SQLite, MySQL/MariaDB, and PostgreSQL; installations on other SQL drivers need a database-native backup scheduler.
- Completed SQL backups in `DATABASE_BACKUP_PATH`, including named operation snapshots, retain the newest copy from the last 24 hours, one per ISO week for the preceding month, and one per calendar month thereafter. `scripts/prune-db-backups.php` applies the same selection by default and previews it with `-n` or `--dry-run`; incomplete `.part` files are excluded.
- `/books` renders saved display preferences on the first response. The grid/compact/list toggle only switches between the three server-rendered views (and saves the choice); `?per_page=` both sizes the page and is remembered. Failed preference saves are visible inline so a settings problem is not mistaken for a successful save.

Localization: `config/locales.php` (supported locales), `App\Http\Middleware\SetLocale` (user > session > Accept-Language > default), `LocaleController` (`POST /locale`), nullable `users.locale`, `App\Support\JsTranslations` + `resources/js/i18n.js` for JavaScript strings, `lang/` for translation files. Only English is enabled; see `docs/LOCALIZATION.md`.
