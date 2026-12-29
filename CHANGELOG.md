## [Unreleased]

### Added

- Importer drafts: with `IMPORT_DRAFTS_EXECUTION_ENABLED=true` (off by default) a verified upload is queued and added to the library (`ProcessImportDraftJob`). Only new books are added; `replace`, `merge` and anything that cannot be done exactly as approved stop at `needs_attention`. See `docs/importer-drafts.md`.
- `GET /statistics/year-in-review/recommendations?year=`: up to five audiobooks to start the new year. The server AI is asked for 20 suggestions from what the user listened to (series size, genres, authors, narrators, length) and only the ones that exist as audiobooks in the library and are unlistened are returned, so the library never goes to the AI; open slots are filled from the user's discovery shelves. At most one book per series is returned, and one per author where enough candidates exist. Cached for 12 hours per user and year.
- Release workflow: work integrates on `develop`; merging to `main` with passing CI tags the next `vMAJOR.MINOR.PATCH` from the conventional commits (`deploy/release/next-version.sh`) and publishes a GitHub Release. The Proxmox container can follow releases automatically (`update --release --auto-update`): a systemd timer runs `update --auto` every 10 minutes and does not retry a release that already failed. See `docs/RELEASING.md`.
- Shared book lists: a user's lists can now be shared with other users of the server. New `description` (list comment) and `sort_mode` (`added`, `title`, `author`, `manual`) on lists, and per book an open `note`, who added it (`added_by`) and a manual `position` (`POST /lists/{list}/reorder`, `PATCH /lists/{list}/items/{bookId}`). Sharing: `POST /lists/{list}/shares` sends a pending share and a `list_share` notification, `POST /lists/{list}/invites` mints a 7-day short code (reusable, revocable, also carried by QR codes) redeemed with `GET|POST /lists/join/{code}`; every route ends in `POST /lists/{list}/accept` or `/decline` (optionally blocking the sender). Members are editors by default and the owner can make one view-only (`PATCH /lists/{list}/members/{userId}`); members can leave. `GET /lists` now also returns shared lists (with `role`, `owner`) and `pending_shares`. Additive migrations; existing lists behave as before until shared. Sharing routes follow the community availability rules.
- Cluster sync foundation (`docs/CLUSTER_SYNC.md`): a nullable, unique `sync_uuid` on books, authors, narrators, series, genres, publishers and users, assigned on create and filled for existing rows by `php artisan cluster:backfill-uuids` (chunked, `--dry-run`, safe to repeat), plus a hybrid logical clock for per-field last-writer-wins merging. Run the backfill once after migrating. Records now expose `sync_uuid`.
- Cluster sync identity and peers: `cluster_state` (this server's id and persisted hybrid clock), `cluster_peers` (name, URL, encrypted shared secret, mode, pull cursor) and the `sync_changes` outbox tables, with `ClusterClock` issuing monotonic clock stamps and absorbing remote ones. Additive migration; nothing is captured or sent yet.
- Cluster change capture (off unless `CLUSTER_ENABLED=true`): creating, updating or soft-deleting a book, author, narrator, series, genre or publisher writes a packet with a per-field clock to the `sync_changes` outbox; a book's authors, narrators, genres, series and publisher travel as sync UUIDs, recorded after the records they point to. Changes applied from a peer are never re-captured. `php artisan cluster:rescan [--table=] [--chunk=] [--dry-run]` records everything not yet seen, including pivot changes that raise no model event.
- Cluster change applier: `ChangeApplier` merges a received packet into the local database field by field (a field changes only when the packet's clock is newer than the stored one), creates unknown records under their sync UUID, applies soft deletes and restores as `deleted_at` changes, rebuilds a book's author/narrator/genre/series/publisher links from UUIDs, advances the local clock past the sender's, and never re-captures what it applies. Re-applying a packet is a no-op. No network transport yet.
- Cluster peer endpoints: `GET /api/v1/cluster/identity` and `GET /api/v1/cluster/changes?cursor=&limit=` (cursor-paged change packets, `next_cursor`, `has_more`), authenticated by an HMAC-SHA256 signature over method, path with query, timestamp and body hash made with a registered peer's shared secret (five-minute window). They return 404 unless `CLUSTER_ENABLED=true` and require HTTPS outside local unless `CLUSTER_ALLOW_INSECURE=true`. Documented in `docs/openapi.json`.
- Cluster pull and peer management: `php artisan cluster:peer add|list|enable|disable|remove` (shared secret generated and shown once, stored encrypted, never listed) and `php artisan cluster:pull [peer] [--limit=] [--dry-run]`, which fetches a peer's signed change feed page by page, applies each page in one transaction and moves the stored cursor only after it applied (a failure keeps the cursor and records `last_error`). With `CLUSTER_ENABLED=true` the scheduler pulls every minute and re-checks relation sets hourly.
- Cluster account sync: user accounts (profile, role, preferences, password hash, social ids, parent account) now sync like library records, and the hash is stored exactly as received. `php artisan cluster:link-users <peer> [--dry-run]` pairs local accounts with a peer's by email so both share one sync UUID; run it before the first pull. New signed `GET /api/v1/cluster/users` feeds it.
- Cluster user-data sync: listening positions, progress, bookmarks, book statuses, favorite authors and listening events now sync. They have no sync UUID; each is identified by a UUID derived from its key (user, book, device or string id, with users and books as sync UUIDs), is written with the query builder on the receiving side (no model events), and a hard delete travels as a `_deleted` clock that a newer write overrides. `cluster:rescan` covers these tables too. Deletes done with query-builder `delete()` (for example positions) are not seen.
- Cluster list and goal sync: reading lists (with their books, shared members and invite codes) and listening goals now sync. Lists and goals get a `sync_uuid` (additive migration; run `php artisan cluster:backfill-uuids` once after migrating); items, members and invites are identified by their list plus book, user or code. Deleting a list or goal travels as a `_deleted` clock, also for records with a sync UUID, and a delete that arrives first still blocks older writes. A goal's link to a playlist is not synced (playlists are not synced yet).
- Cluster push: with `CLUSTER_ENABLED=true`, a captured change queues one delayed push (`CLUSTER_PUSH_ON_CHANGE`, default on; `CLUSTER_PUSH_DELAY_SECONDS`, default 5, so a burst of changes is sent together) that POSTs signed batches to each peer's new `POST /api/v1/cluster/apply`. Each peer has its own push cursor that only moves after the peer accepted a page; failures back off from 30 s up to an hour and are shown by `php artisan cluster:peer list`. `php artisan cluster:push [peer] [--limit=] [--force] [--dry-run]` sends on demand and the scheduler runs it every minute as the safety net (a queue worker is needed for the instant push; pulling still works without one). Run `php artisan migrate` (new peer push columns).
- Cluster archive transfer (peers registered with `--mode=archives`): a book's files can move between servers. A peer serves a signed per-book manifest (every file with size and SHA-256) and each file with Range support; `php artisan cluster:archive fetch [peer] [--book=] [--max-books=] [--dry-run]` downloads into the book's own directory (files already there with the same size are kept, partial `.part` files resume, every file is verified against its checksum before it is moved into place, and a download is refused if it would leave less than `CLUSTER_ARCHIVE_MIN_FREE_GB`, default 20, free). `cluster:archive missing` lists books with no files here, and `cluster:archive send <peer> --book=` asks the peer to download a book from this server. With `CLUSTER_AUTO_FETCH_ARCHIVES=true` the scheduler fetches up to `CLUSTER_AUTO_FETCH_MAX_BOOKS` (default 5) missing books per hour; a queue worker is needed for peer-requested downloads. In `metadata` mode the endpoints answer 403 because the files are assumed to be kept in sync externally.
- Cluster conflict log: when two servers change the same field independently, last-writer-wins still keeps the newest value, but the losing write is now saved in the new `sync_conflicts` table (run `php artisan migrate`) with both values and clocks, so it can be recovered. Replays and older writes from the same server are not conflicts. `php artisan cluster:conflicts [--entity=] [--limit=]` lists them and `--prune=DAYS [--dry-run]` deletes old ones (the scheduler prunes at 90 days daily).
- Cluster rescan now notices rows that were deleted without a model event (query-builder deletes, database cascades) for the entities that sync hard deletes (lists, list items, members, invites, goals, book progress, statuses, favorite authors) and records them as deletions, using the keys of the row's last change. The hourly scheduled rescan therefore carries these deletes to peers. Listening positions are still not covered.
- Cluster record linking: `php artisan cluster:link-records <peer> [--entity=] [--force] [--dry-run]` pairs books, authors, narrators, series, genres and publishers that were imported independently on two servers (same book directory path, or same name ignoring case) so they share one sync UUID instead of arriving as duplicates. Ambiguous keys are skipped, not guessed. Run it before the first rescan (it refuses once changes were captured unless `--force`). Uses the new signed `GET /api/v1/cluster/identities`.
- Cluster: a change that arrives before the record it updates or points to (for example a list item before its list, or an update from one server before another server's create) is no longer dropped. It is held in the new `sync_pending_changes` table (run `php artisan migrate`) and retried after every pull and every pushed batch, so the final state no longer depends on delivery order. `php artisan cluster:pending [--retry] [--prune=DAYS] [--dry-run]` shows, retries or prunes held packets (the scheduler prunes at 30 days daily). Tests now apply the same packets in 25 random orders, with duplicates and split between two servers, and require identical results.
- Proxmox container install (`deploy/proxmox/librarian-ct.sh`, docs in `docs/PROXMOX.md`): creates a Debian 13 container with Caddy, php-fpm and Redis that shares the primary server's database and NFS-backed books, and installs `update` in it. `update` follows a branch, a tag or the newest release tag, runs forward-only migrations after a database dump, and swaps back to the previous build if the new one is not healthy.

### Changed

- A book listened to at least 95% of the way, or to within 5 minutes of the end, now counts as finished in every stat, Year in Review, listening goals, recommendations, completion badges (signed-in users; device-only users still use the completed flags), the admin user activity page and the reading history page (which previously listed only books with a `completed` status). It is dated by when it got there; marking it unfinished later cancels it. `book_positions` gains `furthest_position_ms`/`furthest_position_at_ms` (additive migration) so a finished book rewound to the start still counts; fill existing rows once with `php artisan stats:backfill-furthest-positions [--user=] [--dry-run] [-v]` (safe to repeat, only ever raises the stored value).

### Fixed

- Year in Review and the statistics overview counted far fewer finished books than the player's stats page (19 instead of ~100 for one user). A finished book is rewound to the start, so its stored position (0) failed the "near the end" check and the finish was dropped. Finishes are now judged by the `BOOK_FINISH` event's own position and dated by it; books marked complete (`BOOK_MARK_COMPLETE`) count too, unless later unmarked.
- `docs/librarian-json-format.md` now matches what `prepareBookDataForJson()` writes, and says how it differs from the player apps' own librarian.json (`id` is the server book id; chapter times are seconds relative to their file).
- `--prefetch-status`/`--prefetch-show` crashed with "Array to string conversion" when a cached result stored `author` as a list; authors are now flattened for display.
- Import crashed with `UnexpectedValueException ... Permission denied` when a book folder contained an unreadable subdirectory; the scan now skips it.
- Import prefetch stopped after ~80 books: the worker's stdout pipe (a few KB of `cached: <path>` lines) was never read by the importer, so the worker blocked in `write()` once it filled. The worker now runs with its output disabled.
- Import: reading file tags from a large `.m4b` took 7-12 s (about a minute on a slow mount) and was repeated several times per book. getID3's QuickTime module sizes its atom buffer at 25% of PHP's `memory_limit`, so with a large limit it read the entire `mdat` (all the audio) into memory. It is now capped (`App\Support\BoundedGetId3`, used by tag, duration and cover reads in the import path): a 1.2 GB file reads 30 MB in 0.2 s with identical tags, cover, duration and chapters. Tag metadata is also read once per book per process, and the prefetch worker stores its tags (new nullable `import_lookup_cache.context` column) so a prefetched book is not read again before review.
- `import-bk`/`ibk --prefetch-status|--prefetch-show|--prefetch-clear` without a path used the current directory as a filter and showed nothing; they now cover the whole cache.
- Test `BookImportServiceCopyFileTest` asserted plain text against the now ANSI-coloured copy progress line; it strips the colour codes first.
- Import: a book whose lookup ran in the background (pipelined while the previous book copied) got no external enrichment and lost its embedded cover. Main cause: single-file books (a bare `.m4b` path) were looked up as directories with an empty file list. Also: `book:lookup` never ran enrichment although the importer skips it for preloaded results, and the raw cover bytes could not be JSON-encoded, so the hand-off failed. The background lookup now enriches (validated, like the foreground) and binary values travel base64-wrapped.
- Import hang after choosing "Delete source" on a duplicate: `SourceTrashService` fell back to PHP native `copy()` when moving the source to the trash across filesystems, which hangs on NFS server-side copy for large files. It now uses chunked stream copies.
- Import still hung on "Delete source" for a large file when the trash sat on a different NFS mount: PHP's `rename()` falls back to its own `copy_file_range` copy on `EXDEV`. `SourceTrashService` now renames only within one device and stream-copies otherwise.
- The same cross-mount `rename()`/`File::move()`/`copy()` hang could hit other moves of large files: admin import-file moves from the download folder into the library, collection import, trashing book files (library repair, book deletion, `book:info`), `MoveBookDirectory`, series file merges and directory splits. They now use `App\Support\CrossDeviceFile` (rename within one device, chunked copy otherwise).

### Security

- Symfony 7.4.23 (console, filesystem, finder, http-foundation, http-kernel, routing, translation, yaml) and contracts 3.8 for the 2026-11-04 advisories: CVE-2026-118514 (HEAD requests bypassing method rules), CVE-2026-118516 (host placeholders bypassing path rules), trusted-proxy and forwarded-header host issues, a filesystem path escape and slow YAML parsing.

### Added

- Admin Add User screen: set required/ignored tag filters (stored as account system filters) while creating a user, and add admin-only notes. The notes (new nullable `users.admin_notes` column, hidden from API serialization) are also editable on the Edit User screen.
- `GET /api/v1/statistics/year-in-review?year=YYYY`: the "year in review" (Wrapped) summary of a user's listening for one year: total hours, active days, longest streak, top books/authors/genres, busiest month (by time and by different books), busiest day, peak hour and books finished. Clients fall back to computing it from local data when the server does not have the endpoint.
- `php artisan ebooks:import --copy`: copies matched ebooks into the audiobook folder and leaves the originals in the source directory (reported as `COPIED`).
- `php artisan ebooks:import --loose`: also scans subfolders and understands free-form ebook names (`Author - [Series 01] - Title`, `3. Title - Author`, `Title by Author`); each side of ` - ` is tried as the author and only a side that matches a library author with a single confident folder is moved, with the original filename kept. Everything else is left in place.
- `php artisan books:rescan-files`: forces a fresh read of a book's audio files (select with book ids, `--book` ranges, `--directory` or `--all`). In one pass it flags incomplete downloads (files with long zero-filled runs; every change is skipped for such books), records `directory_exists`/`directory_last_checked`, warns about folders without audio, re-reads duration and audio file count (bypassing the fingerprint cache, warning when the length moves by more than 3%), re-detects chapters (embedded, else one chapter per file for plain multi-file sets; stale rows pointing at missing files are cleared, hand-made chapters whose files exist are kept), refreshes `file_tags`, fills a missing cover, and rewrites `librarian.json`. An existing cover is never replaced automatically: when the audio carries a different embedded cover it is staged under `cover-conflicts/` on the local disk and `--review-covers` (or `--list-covers`) shows both images (path, size, dimensions; `--open` opens them) and asks keep / use new / decide later. Everything is on by default; `--skip-verify`, `--skip-directory-status`, `--skip-duration`, `--skip-chapters`, `--skip-tags`, `--skip-covers` and `--dry-run` narrow it down.
- Import: two optional directories, both empty (off) by default. `IMPORT_ABB_JSON_PATH` (+ `IMPORT_ABB_JSON_PATTERN`, default `*.abb-import.json`) is scanned at the start of `book:import` and by `php artisan abb:register-json`: each file is registered as a pending download so the downloaded folder gets its captured metadata. `IMPORT_EBOOKS_PATH` (+ optional `IMPORT_EBOOKS_FILENAME_PREFIX`) is scanned at the end of `book:import` and by `php artisan ebooks:import`: files named `<prefix>Title_-_Author.<ext>` are moved into the matching `genre/author/[series]/title` folder. Only confident matches move; everything else is left in place (`--dry-run` previews).

- Import: box sets / omnibuses that contain several books of a series. The one series row keeps every number it holds in `book_series.series_number` as `1-3`, `1,4` or `1-3,5` (`App\Support\SeriesNumbers`; single numbers are unchanged), and the directory name lists them: `Series/01-03 Title`. The numbers are detected before review from the folder/file name or title (`Books 1-3`, `Books 1 & 2`, `Vol. 2-4`, `#1-3`, `[1-3]`, `(1-3)`; a keyword or brackets are required so years and ordinary numbers are not read as books) and can be edited in the review screen, where any list or range typed is put in canonical form. Previously only the first number of a combined entry was stored and the path carried no number. The admin "build path from fields" endpoints pad box-set numbers the same way, and the import header shows `#1-3`.

- Import lookup prefetch (`book:import`, on by default, always optional with `--no-prefetch`): a background worker (`book:prefetch-lookups`) generates the initial lookup data (tags, AI, enrichment, series/duplicate checks) for every book in the batch, in order, while you review the current one. Results live in the new `import_lookup_cache` table (run `php artisan migrate`), keyed on the source path with a content fingerprint, so a cancelled import can be restarted without losing work and changed files are never served stale. No work is done twice: the batch is queued first, the import claims a pending book (including the first) so the worker skips it, and if the worker is already running the book the import waits and shows the worker's stored progress as the usual "Gathering data" bar. A cache failure just means a normal inline lookup. The entry is cleared when its book is imported; on exit, abandoned rows and entries whose files no longer exist are removed. `--prefetch-status` lists the queue in order, one line per book (state/progress, title, author, confidence) plus a summary count. `--prefetch-generate`, `--prefetch-show` and `--prefetch-clear` (with file/folder paths, or none for all entries when showing/clearing) manage the cache instead of importing.

- Book import visual lookup progress and background pipelined preloading: shows an incremental progress bar with historically-weighted stage percentages (10% file scan/tags, 55% AI metadata analysis, 80% external enrichment, 90% duplicates/series, 100% finalizing) during book info lookup instead of appearing frozen. While files for one book are being copied to the library, background data lookup is pipelined for the next book via `LookupBookMetadata` (`book:lookup`). Work completed in the background does not show redundant progress, allowing the next book's progress bar to start above 0% (e.g. 55% or 80%) or transition immediately to review when 100% complete. In addition, the top UI bar is preserved strictly for overall book progress while individual file copies and data gathering progress stream as in-place updating nicely colored lines in the activity log.

- Book length: admin saves detect changed audio files and refresh duration and file count; `book --update-length` offers the same check, with `--dry-run` for a preview.

- Welcome email: install steps for the apps on this server. Each platform gets its store button, or, when that store has no production release (its `ABLIBRARIAN_*_STORE_URL` is empty), the beta: the Google Play test track (`ABLIBRARIAN_ANDROID_BETA_URL`, with the "Become a tester" steps) and TestFlight (`ABLIBRARIAN_IOS_BETA_URL` public link, or steps to ask the admin for an invite). `ABLIBRARIAN_APP_BETA=always` offers the beta next to the store release too, `never` turns it off. `ABLIBRARIAN_DESKTOP_DOWNLOAD_URL` adds desktop downloads. The email also shows the server address to enter in the app by hand. Before, an empty store URL produced a broken button.

- Book list: in the `/books` list view, each book entry includes a row spanning Title through Length columns (`colspan="6"`) that lists visible tags (system, group, and personal), linking each tag to filter the catalog. Cover and action buttons vertically span both rows (`rowspan="2"`).

- Read books nearly listened to: a book marked read whose last listening progress is over 90% is marked finished instead, with its progress set to 100% (status `completed`, a BOOK_FINISH event so other devices see it, legacy progress rows completed). This happens when the book is marked read and when progress for a marked-read book arrives through `/sync/events`, `/sync/positions` or `/sync/progress`. `POST /api/v1/status/{book}/read` returns `finished: true` when it did this. `php artisan books:promote-read-to-finished [--user=ID] [--dry-run] [-v]` fixes books already in that state.

- File delivery: `FILE_DELIVERY=x-accel-redirect` (nginx, or Caddy with `handle_response`) or `x-sendfile` (Apache mod_xsendfile, lighttpd) lets the web server send book files from `GET /api/v1/books/{book}/download/{file}` after the API's checks, Range requests included, instead of a PHP worker streaming them. Default `php` keeps the current behavior. The Docker image's nginx has the internal `/_protected_books/` location ready. See `docs/FILE_DELIVERY.md`.

- Direct downloads on the LAN: `LOCAL_URL` and `LOCAL_TLS_CERT` advertise a second HTTPS listener (port 8443) to signed-in apps through `GET /api/v1/local-transfer`, with the certificate's public-key pin, so phones on the same network download book files from the server instead of through `APP_URL`. The README's Setup section now walks through the certificate, the Caddy listener and the `.env` lines for native installs; the certificate must name the LAN IP so Caddy picks it when another site serves that IP on another port. See `docs/LOCAL_TRANSFER.md`.

- Database backups: added `scripts/prune-db-backups.php`, which prunes by default and supports `-n`/`--dry-run`, help, and increasing verbosity. Completed backups, including named operation snapshots, now keep one recent daily copy, one per week for the preceding month, and one per older month; incomplete partial files remain untouched.

- Navigation: group skins, themes, badges, user management, database admin, and the admin queue under an Admin menu.

- Book list: show a Needs Review badge on flagged books in grid, compact, and list views.

- System tags: browse books by tag, search titles and authors, filter by genre, and add or remove a tag from selected books on each page.

- Book edit page: an "Edit history" timeline (newest first, ending with the first import) built from the audit trail, showing who changed what, from where (edit form, folder move, autofill, import/command line) and the before/after values; automatic directory checks are summarised in one line. An "Other data" section shows every stored field the form does not (ISBN, ASIN, language, duration, AI fields, file tags, Audible/Google/Hardcover/LibriVox info, ...). Both are read-only and collapsed by default. Author, narrator, series and genre changes are not audited, so they are not in the timeline.
- Transcription (text sync): optional Whisper speech-to-text. `POST /api/v1/books/{book}/files/{file}/transcriptions` cuts a range (up to `TRANSCRIPTION_MAX_CLIP_SECONDS`, default 30 s) of a book file with ffmpeg after checking the client's `expectedSize`/`expectedChunkHash`; `POST /api/v1/transcriptions` takes an uploaded 16 kHz mono WAV or FLAC clip. Both return word times relative to the clip, share one per-user rate limit, and store nothing. `/health/capabilities` lists `TRANSCRIPTION` while the sidecar is healthy and `TRANSCRIPTION_SERVER_FILES` when ffmpeg is also available. The sidecar runs under `docker compose --profile transcription` (`TRANSCRIPTION_WHISPER_URL`, `TRANSCRIPTION_MODEL`, default `base.en`); see `docs/TRANSCRIPTION.md`.
- Spanish (`es`) added as the first language: ~950 strings in `lang/es.json`, framework files in `lang/es/`, navbar language selector, and nearly every Blade view, controller flash message and view-script `confirm()`/`alert()` now goes through `__()`. English output is unchanged. Excluded for now: API docs pages, emails, Privacy/Terms, `resources/js`, API messages.
- Fixed `admin/directory-validation.blade.php`, whose missing-books table was truncated (unterminated `@foreach`), making the page fail to compile; added `AllViewsCompileTest` to catch such views.
- First translatable views: layout navbar, app-connect QR component/modal, login (including its OTP script via `window.__`), magic-link, password reset pages and the storage-unavailable page now use `__()`; English output is unchanged.
- Localization plumbing (no new language enabled yet): `config/locales.php` lists supported locales; `SetLocale` middleware picks the language from the user's saved `users.locale`, the session, `Accept-Language`, then the default; `POST /locale` switches it; `PUT /user` accepts and returns `locale` (null clears it); framework lang files are published to `lang/`; `JsTranslations` and `resources/js/i18n.js` (`t()`/`window.__`) expose `lang/<locale>.json` to JavaScript. Additive migration adds nullable `users.locale` (run `php artisan migrate`). See `docs/LOCALIZATION.md`.
- Tag filters: `DEFAULT_TAG_FILTERS` (e.g. `-spicy`) gives every newly created user those personal filters (`-` bans a tag, otherwise required). Users can still remove them; existing users are unchanged.
- Audits: `audits:archive` moves audit rows older than 30 days (`--days`, `AUDIT_ARCHIVE_AFTER_DAYS`) out of the database. It exports batches to gzip NDJSON files with a `.sha256` in `AUDIT_ARCHIVE_PATH`, re-reads each file to verify it, and only then deletes exactly those rows; it asks for confirmation (`--force` to skip), refuses without a database backup from the last 24 hours, and supports `--dry-run`. `audits:restore <file>` loads an archive back. Optional weekly schedule via `AUDIT_ARCHIVE_SCHEDULED=true`. The `audits` table was about half of every database backup.
- Discovery: a little randomness. On each recompute every book is nudged up to `recommendations.jitter` places (default 5, `RECOMMENDATIONS_JITTER`, 0 disables) on its shelf, so the same recommendations are not always shown in the same order and books near the preview cut-off rotate in. "Continue Your Series" shuffles which in-progress series come first (and which make the cut of 20), still offering each series' next book.
- Discovery: `POST /api/v1/discovery/refresh` lets a user request a recompute of their shelves. It runs synchronously (about 2s on a large library) and responds once the new shelves are stored; throttled to 6 per minute.
- Import drafts: the terminal importer's review menus. `metadata.year` (read from tags, editable); a typed destination folder via `PATCH` `custom_directory` (offered as the `custom` destination, validated and stored exactly as typed); existing series locations as `series_location_N` destinations with `book_count`; and `POST /imports/drafts/{id}/enrichment`, an on-demand online lookup compared field by field with the current details, as the old importer's "Request enrichment". `docs/openapi.json` and `docs/importer-drafts.md` describe them.
- Import drafts: `POST /api/v1/imports/discoveries` decides what counts as a book from a client-supplied names-and-sizes listing, with the same rules `book:import` uses on a real filesystem (`processSpecificPaths`, `scanForAudiobooks`, container and multi-disc folders, `Series [2-4]` multi-book archives, flat archives confirmed by album/title tags). Stateless, bounded by `import_drafts.discovery`, advertised as `imports.book_discovery`. `BookImportService::filesShareCommonPrefix` is now public (no behaviour change).
- Import drafts: the server can ask the client for a short audio sample (`evidence_requests`, `POST /imports/drafts/{id}/evidence/{requestId}`) when tags, NFO and lookups leave the title or authors unproven, then analyses it with the existing audio-analysis AI path (provenance `audio_analysis`). Opt-in via `IMPORT_DRAFTS_AUDIO_EVIDENCE_ENABLED`; needs `php artisan migrate` (additive `import_drafts.evidence_requests` column). Unanswered requests expire and the draft finishes without audio.
- Import drafts: draft responses now include bounded source file and tag evidence for review. `POST /imports/drafts/{id}/recheck` lets an unapproved draft run the current server importer rules again from its saved observation without choosing the folder again.

### Fixed

- Import: resolved stalling during cross-filesystem moves and un-interruptible Ctrl-C. `BookImportService` now copies cross-filesystem files using chunked user-space streams (`copyFile()`) with progress updates instead of PHP's native `File::copy()` / `copy()`. On Linux NFSv4.2 mounts, native `copy()` invokes `copy_file_range(2)` which can hang in kernel asynchronous Server-Side Copy (`handle_async_copy`). In addition, a visual progress bar (`[████...░░░░]`) now tracks file transfer progress in real time at the top progress section and in the activity log without buffer flooding, with carriage return updates in plain mode. In addition, `pcntl_signal` in `ImportBooksFromDownloads` sets `restart_syscalls = false` for SIGINT and SIGTERM so Ctrl-C promptly interrupts blocking syscalls instead of glibc auto-resuming them with `SA_RESTART`. `areOnSameFileSystem` now walks ancestor directories so non-existent target paths correctly identify device boundaries. Database backups run asynchronously in the background (`startDatabaseBackupInBackground()`) while scanning directories, analyzing audio, and reviewing metadata, and `ensureDatabaseBackupComplete()` guarantees the background backup finishes before the first database insert or update.

- Profile page: no longer runs out of memory (500 error) for users with a long listening history. Activity progress used to load every listening event (42k for one user) just to keep the latest one or two per book; it now asks the database only for those. Output is unchanged.

- Dependencies: npm `overrides` pin `glob` 14.0.3 and `minimatch` 11.0.3 (GHSA-3g3m-2fjr-6pw4, GHSA-g3hv-75wg-m249; Jest's coverage tooling only), so `npm audit --audit-level=moderate` passes again. `deepmerge` (GHSA-gcqx-w48m-w2h4, low, no patched release) remains via Jest. PHPStan 2.3 issues fixed without suppression: `processDirPath()` documents every key it returns, and two always-true checks in the badges and browse endpoints are gone (no behaviour change; new test covers browsing series by tag).
- Import: GraphicAudio books are no longer filed under a `Graphic Audio` author folder; they stay under their real author, with the `(GraphicAudio)` series/title marker telling them apart. A "Full Cast" narrator alone no longer marks a book as GraphicAudio. Audible enrichment now checks up to 5 results and skips GraphicAudio "[Dramatized Adaptation]" editions unless the book's own title says it is one, so a standard edition no longer gets the dramatized edition's publisher, cast and cover. Existing `Graphic Audio` folders in the library are not moved.
- Import review: advance the edit-menu selection after editing, and use Left/Right to jump to the first/last option.

- Book edit: allow series numbers stored as text to remain visible and editable.

- Security: update Livewire to 4.4.8 to address the authorization bypass advisory.

- Book list: keep download, edit, and delete actions on one line.

- Import: choosing an option in "Use an existing series location instead?" (and any other menu whose keys start at `0`) was ignored and kept the computed location. Laravel Prompts returns the label instead of the key for such menus; `PromptSelection::keyFor()` now maps it back in the hybrid and prompts UIs.
- Import: an ISBN match no longer reuses (and overwrites) an existing book whose title differs. ISBNs are not unique and can be wrong on a stored book, and source files can't be edited to fix them; the mismatch is logged to the import log instead.
- Import: books split from one folder (e.g. `Young Bond` 1-4) were all saved onto one record. The parent folder's AI result, including one file's ISBN, was copied to every book, so each book matched the first by ISBN and overwrote it. When a split book gets its own AI call, the parent result is no longer used at all; without one, the parent's ISBN, ASIN, description and year are dropped.
- Import: "fix previous import" changed the stored folder path (e.g. after adding a series number) without moving the folder. It now moves the folder first and saves nothing if the move fails.
- Import: when the AI call fails (e.g. a 403 from an empty `GEMINI_API_KEY`), `book:import` now reads author, series and title from the first audio filename (`parseFilenameForMetadata`) instead of offering only the folder name, and logs "AI call failed" instead of "AI processing successful". Tag values still win over the filename. The filename parser also handles `Author - Series 06 - Title` (bare series number) and splits co-authors (`A B, C D`, `A B & C D`) while keeping `Last, First` whole.

- Books list: removed the Autofill button from the grid, compact and list views (the autofill route itself is unchanged).
- Books page search: author and series suggestions showed blank lines (the page passed raw author records to jQuery UI, and the series endpoint's `?query=` format plucked a non-existent `seriesName` field). Suggestions now show names; choosing one with Enter runs the search, and Enter on the Genre/Sort dropdowns or the Smart search checkbox submits too. The search form script moved out of the Blade view into `resources/js/books/search-form.js`.
- Admin Messages page: a message now shows as New only until a client has fetched it, then Delivered, then Read once acknowledged (before, New just meant unacknowledged). Additive migration adds nullable `messages.delivered_at`, filled from `acknowledged_at` for messages already read (run `php artisan migrate`). `GET /messages` and the received box of `GET /messages/history` set it on first delivery; both now return `deliveredAt`. `docs/openapi.json` `MessageItem` now lists the camelCase fields the endpoint really returns.
- Security: updated Vite to 6.4.5, follow-redirects to 1.16.1, and the shell-quote override to 1.12.0, resolving the high and critical npm advisories that failed the CI security job.
- Admin Messages page: it listed every user's messages without saying who they were for, so one badge earned by several users looked like the same badge earned repeatedly. It now shows the current user's messages by default, with a Recipient selector (any user, or All users) and a To column.
- Admin AI query: follow-up questions on a results page no longer fail with a 500 `TypeError`. Form IDs (`context_query_id`, `context_limit`, `query_id`, `limit`) are now cast to integers before they reach `AIQueryService`.
- Import: books already in the library can be accepted as in-place imports when the configured book root is a symlink to the source path; review no longer shows a false directory conflict.
- Import: books split out of a flat folder no longer get another book's cover or OpenAudible data. Each book uses its own embedded cover (and OpenAudible record for publisher, description, ASIN, genre, chapters, narrator, series). Data priority is now OpenAudible, then the book's own tags, then AI; AI only confirms or fills gaps and never replaces OpenAudible or tag narrator, series or author data (single-book and split imports).
- Import: narrator was left empty for books split out of a flat folder (e.g. OpenAudible's `books/`). Each book now takes its narrator from its own OpenAudible record, and tag extraction falls back to the `composer` tag (where Audible m4b files keep the narrator) when there is no narrator/writer tag or "Narrated by" comment.
- Import: the progress bar counted a folder that splits into many books as one (`1/1` for a 36-book folder). A split now adds its books to the total and advances per book.
- Import: a flat folder of many books (e.g. OpenAudible's `books/`) is no longer given the folder name as its series. Each book now takes its series and number from its own OpenAudible record, or from a `(Series, Book N)` suffix in its title tag; if neither exists it has no series. AI results naming a generic container folder (`books`, `downloads`, ...) as the series are discarded.
- Books page: searching, filtering, sorting and paging now go through the URL (plain GET form, server-rendered pagination and per-page links) instead of AJAX that left the address bar at `/books`. After editing a book you return to the same search and page; reload and the back button keep it too. Server-rendered rows now show every author, genre and series and the duration (authors/genres had shown "Unknown" because `listBooks()` returns them as `author`/`genre`).
- Tests: parallel runs intermittently failed with `Auth::routes()` asking for `laravel/ui`. Every test process deleted the shared `bootstrap/cache/packages.php` and `services.php` at startup (`bootstrap/database-safety-check.php`), so a worker booting at the same moment loaded no package providers. The safety check now only removes the cached config/routes/events files, which is all it needs to keep tests off MySQL. `AppRefreshCommandTest` also runs `app:refresh` against its own bootstrap cache files instead of the shared ones.
- Books page: series name and book number ("Series (Book N)") show again in the grid, compact and list views. The page (both the first server render and the `/api/books/json` reload it switches to) read `seriesName`/`number` while the book list returns `name`/`series_number`, so series info was silently dropped. The list view has its own Series (linked to the series filter) and `#` columns again, like the old admin table.
- Library data: moved 106 unavailable records that matched available replacements to recoverable trash after a verified database backup and a book-linked activity audit. No audio files were moved; the reviewed ID mapping is in `docs/data-repairs/2026-10-09-unavailable-duplicates.csv`.
- Admin user creation and pending-account approval now default to `library-user`. The legacy `user` role is no longer offered or accepted for new assignments; existing accounts retain it until explicitly changed.
- Security: upgraded Jest and its jsdom environment to 30.5.2, removing the vulnerable `braces` dependency path reported by `npm audit`. Updated the book-form tests for jsdom's read-only location object.
- Import book discovery: documented and tested that `mode: scan` works from an audio-files-only listing (what the Kotlin apps send for a base directory) and from several requests that each hold whole subtrees, giving the same books as `scanForAudiobooks`. No server code changed.
- Discovery: a book now appears on at most one recommendation shelf. `RecommendationEngine::recompute` lets earlier shelves claim books first, drops shelves left empty, and renumbers `sort_order` and ranks; dismissed shelves no longer claim books. Takes effect on the next recompute.
- Import drafts: the AI processor built by the container now follows `GEMINI_PAID_TIER` like `book:import` does. It was always built on the free tier, so after 15 requests in a minute interpretation slept 60 seconds, which made batch imports take about twice as long.
- Import drafts: the tag title is no longer overridden by an album tag that belongs to another book. When the `title` tag matches the folder or file name better than the album-derived title, it wins, so enrichment and AI are fed the right title.
- Import drafts: when existing importer analysis merely echoes a folder name as the title, a distinct embedded title tag can win instead; a winning colon title is preserved through legacy cleanup.
- `books:validate-directories` now exits with failure, logging the storage root, when the book storage root is missing instead of marking every book's directory as gone, so an unmounted drive no longer empties the catalog in API listings.
- API: `POST /follow/{type}/{id}` and `DELETE /unfollow/{type}/{id}` now work. They validated body fields instead of the URL (so a path-only call always got 422), and the `follows` table they write to had no migration since the document-store clean-up (so a call with a body got 500). The target is now read from the path, the meaningless self-follow check is gone, and a new additive migration creates `follows` (run `php artisan migrate`). `openapi.json` no longer documents a request body for them.
- Directory validation now fails before changing book availability when the configured storage root is missing. After the 03:00 validation ran during a missing mount, a verified database backup was taken and availability was restored only for books whose directories currently exist.
- Book storage unavailable (`BOOK_STORAGE_PATH` unmounted or missing): export and cover upload now return a clean `503` (JSON for API/JSON requests, the standard 503 page otherwise) with a message that no longer exposes the configured path (browsers get a friendly "Book storage is unavailable" page, not a framework error page), instead of an unhandled `RuntimeException` 500. The book edit forms still open, without cover candidates. The path is logged server-side.
- Metadata contributions: `POST /books/{book}/contributions` now accepts only the editable fields (`title`, `description`, `author`, `narrator`, `genre`, `series`, `seriesNumber`), each with only `original`/`new`, and rejects anything else with 422. Approving a contribution locks the contribution and book rows, so a contribution cannot be applied twice, and refuses with `409` plus `stale_fields` when the book changed after submission, instead of overwriting the newer edit.
- Security: updated laravel/framework to 13.34.0 (debug-page XSS), league/flysystem to 3.36.0 with flysystem-local 3.35.3 (path normaliser bypass) and phpseclib to 3.0.57 (X25519 timing leak), which `composer audit` flagged on 2026-09-29.
- Security: updated brace-expansion to 5.0.12 (three denial-of-service advisories), which `npm audit` flagged on 2026-09-29.
- CI: the PHP 8.3 test job and the Windows portability check install dependencies without the dev-only `ext-xdebug` and Unix-only `ext-pcntl`/`ext-posix` requirements, and the container first-install check waits for the app to finish migrating before inspecting it.

### Added

- API: message history and direct messages for the apps. `GET /messages/history?box=received|sent` lists every message (read or not, newest first, paged) with subject, body, sender, recipient and read time; `POST /messages` takes an optional `recipient_id` (plus `subject`) to message anyone the sender may reach under the community rules, rate limited and refused when community features are unavailable, while a call without it still goes to the first admin. `/sync/events` now reports `messages: {cursor, unread}` so clients poll history only when something changed, and `GET /recommendations/inbox?status=all` includes acknowledged and dismissed recommendations. `/health/capabilities` now lists `MESSAGING` (history, read state and the sync summary) and, while community features are available, `DIRECT_MESSAGING`, so apps only poll servers that support it and another server type can advertise the same tokens. Apps previously could not decode `GET /messages` at all. Push token registration is no longer used by the apps.
- API: `PUT /user` lets the mobile client edit its own profile (name, username, email; any one is enough, other fields are ignored, duplicates return 422). Previously only `GET /user` existed, so the profile edit screen could not save.
- API: every authentication response (`/login`, `/auth/*`, OTP verify, refresh) now returns the user `id` as an integer, matching `GET /user`, the spec and the app's model. It was a string on login, which only worked because the app's JSON decoder was lenient.
- OpenAPI (`docs/openapi.json`) audited against the routes and controller validation and corrected: the spec is now valid OpenAPI 3.0 (four dangling `$ref`s covering 101 responses, an invalid `propertyNames` keyword, misplaced register examples and duplicate tags fixed); 48 authenticated operations now declare `BearerAuth`; every operation has a unique `operationId`; request bodies for 34 operations were rewritten from the real validation rules (bookmarks, sync positions/bookmarks/events, devices, playlists, goals, statistics, external reads, tags, book requests, match search/reassign, account deletion and others); missing query, `tag`/`tags`, pagination and `X-Device-ID`/`X-Device-Name`/`If-None-Match`/`Last-Event-ID`/`Range` header parameters were added; `follow` and `playlists/{playlist}/books` document their real `201`; 249 missing `401`/`404`/`422`/`400`/`403`/`409`/`429` responses were added; the bare field-error `400` shape used by the auth endpoints is documented as `FieldValidationErrors`; stale response examples were fixed. New `OpenApiIntegrityTest` and `OpenApiClientContractTest` keep the spec honest, the latter validating real client-facing responses against the documented schemas.
- Import drafts, phase 5 (`imports.v1` resumable remote transfer): `POST /imports/drafts/{draftId}/uploads` opens tus-compatible upload sessions for an approved plan's files (live plan revision, manifest bytes/sha256 checks, `201 UploadSessionsResponse`), `HEAD`/`PATCH /imports/drafts/{draftId}/uploads/{fileId}` report and append chunks with offset conflict (`409 upload_offset_conflict`), size (`413 chunk_too_large`, `422 upload_length_exceeded`), content-type (`415`) and completion hash (`422 upload_hash_mismatch`, bytes discarded) checks, and `POST /imports/drafts/{draftId}/verify` re-hashes the staged files, validates the layout and records a `transfer_verified` audit event bound to the plan revision. Bytes are staged privately under `storage/app/import-staging`. Cancelling a draft, or editing it after approval (now also allowed while transferring/verifying), deletes its staged bytes and resets the transfer. New hourly `imports:purge-staging` command, separate upload rate limiters and an additive migration (`import_draft_files.expected_sha256/uploaded_at/verified_at`, `import_drafts.transfer_verified_plan_revision/transfer_verified_at`). Nothing is queued or imported yet.
- Import drafts: when approval finds the chosen destination unavailable, `422 target_unavailable` now refreshes the draft's destinations and required decisions first (from its stored metadata, which is never changed), bumps the revision once, records a `targets_refreshed` event (`{trigger, unavailable_candidate_ids}`), and returns `details.current_revision` and `details.targets_refreshed` so the client can reload and choose again. Previously a `GET` or no-op `PATCH` could never refresh the destinations. A no-op `PATCH` now rechecks destinations the same way (same revision when nothing changed); on an approved draft a recheck that would change anything fails with `409 approved_plan_stale` instead of touching the locked plan. Documented when the `target` decision's `default` is `null`.
- Import drafts, phase 3 (`imports.v1` review and approval): `PATCH /imports/drafts/{draftId}` saves reviewed metadata edits as a JSON merge patch (`If-Match` and `Idempotency-Key` required; `428 revision_required`, `409 draft_revision_conflict`), rejects invalid values instead of rewriting them, records `user_edit` provenance and re-derives duplicates, targets and required decisions. Editing an approved draft invalidates its plan and returns it to review. `POST /imports/drafts/{draftId}/approve` validates the approval (revision, state, reviewed metadata, library genres with a suggestion, duplicate action, target availability rechecked live, file operation, cover artifact, warning acknowledgements) and locks an `ImportPlan` exactly as approved. No files are moved yet.

- Import drafts, phase 2 (`imports.v1` interpretation): creating a draft now queues `InterpretImportDraftJob`, which moves it `created` -> `interpreting` -> `awaiting_review` (or `needs_attention` with `no_audio_files`, or `failed` with `interpretation_failed`). `ImportObservationInterpreter` feeds the observed raw tags, inline NFO text and file/folder name through the existing `book:import` helpers (`extractMetadataFromFileTags`, `parseNfoContent`, `parseFilenameForMetadata`, `postProcessAIResult`, `findExistingBook`, `generateDirectoryPath`, `directoryPathHasRealConflict`) and stores a `recommendation` with metadata, per-field provenance, duplicate candidates, book-root-relative destination candidates, warnings and `required_decisions`. Optional online enrichment is off unless `IMPORT_DRAFTS_ENRICHMENT_ENABLED=true` and the client requested it; it never fails a draft. New `GET /imports/drafts/{draftId}/events?after=<cursor>` returns the draft's event log for polling. The job re-applies the library profile (database and book root) that was active when the draft was created. Draft routes are exempt from the global string trimming, so checksummed NFO text with a trailing newline is no longer rejected.

- `GET /api/v1/health/capabilities` now also returns `serverName` (the configured `APP_NAME`), so the desktop importer can show the library's name. The field is additive; existing fields are unchanged.

- Community sharing, phase 1: each server is a closed community for its own users. `POST /recommendations/{book}` (and the `/books/{book}/recommend` alias) now accepts `recipient_ids`, `group_ids` (groups the sender belongs to; any group for admins) and `everyone` (admins only) alongside the legacy `recipient_id`, fans out to one `user_recommendations` row per recipient with a shared `batch_id`, skips recipients who already have an open recommendation for the book, and is rate limited per sender (`community.recommendation_sends_per_hour`). New `GET /recommendations/sent`, `PATCH /recommendations/{id}` (seen, dismissed, reaction, reply), `GET /community/people`, `GET/PUT /community/settings`, `PUT /community/members/{id}/family-only`, and sync-delivered notifications (`GET /notifications?since=`, `POST /notifications/read`, `GET/PUT /notifications/preferences`); `POST /sync/events` now returns a `notifications` cursor/unread summary. Nothing is pushed: clients show local notifications from sync. Reach is decided in one place (`CommunityAudience`): blocks in either direction (new `USER` block type), family-only restrictions set by a parent or admin, and disabled or unverified accounts all exclude a person. `/health/capabilities` and `/api/v1` advertise `community: {enabled, mode}`; on demo installs (`DEMO_MODE`) every community endpoint is refused with `community_demo_only`. Additive migration `2026_09_29_000001_add_community_sharing_tables`.
- Import drafts API, phase 1 of the importer rebuild (`imports.v1`, see `docs/importer-drafts.md`): new additive tables (`import_drafts`, `import_draft_files`, `import_artifacts`, `import_plans`, `import_events`, `import_idempotency_keys`), a new `import-books` permission (admins have it implicitly; grant it per user for anyone else), and the routes `GET /imports/capabilities`, `GET|POST /imports/drafts`, `GET /imports/drafts/{draftId}` and `POST /imports/drafts/{draftId}/cancel`. A draft records the file facts the desktop/terminal importer observed locally (relative paths, sizes, fingerprints, raw tags) without any audio upload. POST actions require an `Idempotency-Key` and replay the stored response on retry; revisions are exposed as `ETag`/`If-Match`. The feature is off until `IMPORT_DRAFTS_ENABLED=true`. Existing import routes and `book:import` are unchanged.

- Tag filters now distinguish personal filters from account-wide "system" filters. `user_tag_filters` gained `scope` (`user`|`system`) and `owner_key` (`"user:{userId}"` or `"account:{accountRootId}"`), replacing the old single-user `locked_by_admin` flag. A new lightweight parent/child account model (`users.parent_user_id`, `users.is_filter_manager`) lets a system filter apply to every member of an account. System filters can still be set by a full admin (`Api\AdminUserTagFilterController`, `/admin/users/{id}/tag-filters`), and now also by the account's parent user or a member the parent designated as a filter manager, via a new `Api\AccountTagFilterController` (`GET/POST /users/{id}/tag-filters/system`, `DELETE /users/{id}/tag-filters/system/{filterId}`). Personal filters (`/users/me/tag-filters`) are unchanged for the user themselves.

- Fixed `/books` initial rendering to honor the saved page size and Recent Books view/collapse state, and show an inline error when a display preference cannot be saved.

- Began SQL-driver portability work: the primary document-store service now follows Laravel's configured SQL connection, obsolete document-store driver configuration is removed, SQLite-safe book and duplicate queries replace MySQL functions, and database backups use a consistent SQLite snapshot or a driver-specific SQL dump. The sample native configuration now defaults to SQLite, and Docker persists its generated application key and includes FFmpeg.
- Optional Pulse migrations no longer block installation with another Laravel SQL driver. The admin AI query examples now follow the configured SQL dialect, and portability checks cover SQLite, PostgreSQL, MySQL, and cross-platform PHP setup.
- The built-in Adminer page now takes its connection defaults from Laravel's active SQL connection instead of the hardcoded MySQL connection.
- Replaced MySQL-only index introspection in historical migrations with Laravel schema checks. The external-book status migration now uses a unique user/book constraint so `book_id` can be nullable on PostgreSQL and MySQL. The Docker image includes the MariaDB connector plugin needed to dump MySQL 8 databases using `caching_sha2_password`.
- Listening trends now group year views by month in PHP, avoiding MySQL date functions and returning a stable first-of-month date on every SQL driver.
- Scheduled built-in backups now run only for SQL drivers supported by the backup writer; other drivers can use their native backup scheduler.
- The optional Linux cron helper now detects this checkout's schedule entry specifically and shows the configured backup location instead of an old MySQL server path.

- The Books page's Recent Books section now remembers its view type (grid/compact/list) and whether it is collapsed, per user, across reloads and logins.
- Fixed Books page preferences never being read back: the authenticated user is built from a column whitelist that omitted `book_list_preferences`, so `BookListPreferenceService::get()` now reads the column directly.
- Fixed Books page preferences overwriting each other: saving one (e.g. per-page) rebuilt the JSON from a stale user instance and dropped the others (view type, sort). `BookListPreferenceService::set()` now re-reads the row under a lock before merging.
- The Books page now remembers each user's view type (grid/compact/list), items per page, and sort order across sessions and devices (new nullable `users.book_list_preferences` JSON column, `BookListPreferenceService`). Fixed the preference endpoint, which previously never saved anything because the page posted `key` while the server read `type`.
- Submitting a book metadata contribution now emails every admin and super-admin with the proposed changes and the existing approval/rejection API paths.
- Book metadata contributions now reject unsupported fields and refuse approval when the book changed after the proposal was submitted, preventing stale editorial review from overwriting newer metadata.
- Added a transactional composite-author normalizer for approved data repair. It preserves active book links for each retained person, soft-deletes the composite source only after verifying those links, and omits editor, translator, contributor, and foreword credits rather than creating author records for them.
- Fixed the shared Books page replacing a valid initial author/series result with zero books after its AJAX refresh when a filter name contains an ampersand. Filter parameters now use JavaScript-safe serialization rather than HTML-escaped Blade interpolation.
- Legacy `/admin` compatibility redirects now preserve GET query parameters; legacy write requests to the blended author, genre, series, tag, and badge routes use a method-preserving `307` redirect so submitted form data reaches the top-level route.
- Author listings now count all linked non-deleted books rather than excluding books that need review or whose directory is temporarily unavailable. Author deletion is also rejected server-side whenever any non-deleted book remains linked, preventing an inaccurate list count from enabling accidental deletion.
- Author edit pages now also show linked books that need review or have a missing directory, matching the deletion safeguard instead of misleadingly displaying zero books.
- Roles are now groups of permissions (user rebuild phase 3): new `roles` and `role_permission` tables (purely additive migrations) bundle permissions per `users.role` key, and `User::hasPermission()` resolves the user's role bundle in addition to direct per-user grants. The ordinary user roles (`user`, `library-user`, `hybrid-user`) imply the standard library-management permissions (books, authors, genres, series, tags, badges) so a normal account can use the management surfaces out of the box with no per-user checkbox configuration; admin roles imply everything (the admin bypass remains as a safety net for permission keys added after seeding); the lifecycle `unverified` role and the pure-listener `librivox-user` role imply nothing. The canonical role keys, labels, and bundles live on the `Role` model and are seeded by migration; admin/web role forms and API role validation are driven from that single source, the admin user edit page annotates which permissions come "from role", and `GET /api/v1/user` / `GET /api/v1/me` now also return `role` plus the effective `permissions` array. The management branch of the unified book list now also passes the requesting user's id, so per-user tag ban/require and block rules keep applying to the management view layer now that ordinary roles hold `manage-books`.
- Book detail pages now resolve the session's `DocumentstoreUser` wrapper to its persisted `User` model before loading scoped book tags, preventing authenticated book views from failing with a type error.
- The shared book list's AJAX renderer now includes each book's duration in the Length column, matching the initial server-rendered list.
- The shared `/books` template now also preserves the management-list capabilities formerly isolated at `/admin/books`: full administrators retain the AI Library Assistant, `manage-books` holders can select every legacy sort order, see paginated result counts, and the AJAX list applies the selected management sort rather than reverting it after page load. Old `/admin/books` bookmarks continue to redirect to this shared surface.
- Admin user editing now includes comma-separated Required Tags and Ignored Tags. These locked filters are applied to every book listing for that user, while preserving filters the user set for themselves.
- Web-based, session-authenticated account deletion (`DELETE /profile`, `ProfileController::destroy()`). Fulfils the app-store requirement (Amazon/Google Play) that account deletion be reachable from a web page without needing the app installed: users log in via the existing email-OTP web flow (`/login`), then delete from their Profile page. Reuses `AccountDeletionService`'s existing 30-day scheduled-deletion/cancellation-email flow — same behavior as the app's in-app deletion, just session-authenticated instead of bearer-token-authenticated.
- Book search (web book list, `GET /books`, `GET /books/search`) now supports inline name-based search tokens (`genre:Fantasy`, `author:"Brandon Sanderson"`, `series:Name`, `tag:Name`) alongside the existing id-based tokens (`genreId:N`, `authorId:N`, `seriesId:N`, `bookId:N`); an opt-in `semantic=true` "smart search" that ranks results by AI semantic similarity to the query text instead of exact/partial text match, reusing the existing recommendation-engine embedding pipeline (falls back to normal search when no embedding provider is configured); and tag filtering on the web book list's AJAX endpoint (`/api/books/json`), which previously had no tag support at all and, as a related fix, now also enforces per-user tag ban/require rules there (previously silently skipped on that endpoint only).
- Import now asks the AI to suggest freeform content tags for each book, including a `spicy` tag when there is clear evidence of explicit sexual content, shows the tags on the review summary, allows editing them (comma-separated) during interactive review, and stores confirmed tags as system-scope book tags.
- The "Current Book Details" panel in the hybrid/ncurses UI now shows Tags, and author/narrator names are now split on `&`, `/`, and the word "and" (previously only commas), both when parsed from the AI response and when read directly from ID3 `artist`/`narrator`/`writer` tags.
- Multi-book split imports no longer attribute one split-out book's author/narrator to another: each split book now gets its own AI lookup and its own file-tag/filename parsing instead of inheriting the single whole-folder AI guess, which could be sampled from a different book's files entirely.
- Audible search now retries with a ladder of query variants (dropping an embedded series number, then the series name, then trying author+title) when the first exact-title search finds nothing, since Audible's search does not reliably match a title with an embedded series number even when the book exists.
- Fixed a pre-existing architecture-boundary violation: `ManageSeriesController::rename()` queried the database directly instead of going through the document-store service; the lookup moved into `TaxonomyService::findBookIdsBySeriesNames()`.
- Selecting "Add narrator to directory name" during interactive review now refreshes the "Current Book Details" panel immediately, matching every other edit in that menu.
- Added `book:import --repair-title-mismatch-date=2025-08-06` for the 2025-08-06 import incident. It rebuilds proposals through the normal AI, audio-tag, directory, enrichment, and interactive confirmation flow, then updates the existing record ID without moving or deleting its audio files. The first M4B is preferred over MP3 for tag extraction, and an expected-count guard prevents the wrong batch from being processed.
- Confirmed and already-correct title-mismatch repairs now clear their targeted Needs Review marker, resolve the corresponding Library Repair issue, and report the remaining repair count. Import enrichment preserves every valid selected genre, omits `Other` whenever a specific genre exists, and lets the review menu edit the complete comma-separated genre list.
- Title-mismatch repair runs now initialize and advance the shared import progress indicator with the repair batch total.
- `bin/import-bk` now forwards the repair date and expected-count values as command options instead of misclassifying separate option values as paths to import.
- A title-mismatch repair can resume with fewer records than its original expected count after earlier repairs have cleared their markers; it still refuses an empty or unexpectedly larger batch.
- Repair proposals now use the existing library path as a missing-author fallback (`genre/author/series/title`) before enrichment and confirmation, so tagless audio files do not discard an evident directory author.
- Repair mode now feeds the full library directory hierarchy into the AI prompt; AI path display retains the final author/series/title segments instead of reducing an absolute path to series/title.
- A repair that confirms a different directory now moves the audiobook files into that directory; unchanged source and destination remain metadata-only. A failed move restores the record's former directory path and leaves the repair unresolved.
- The review cover action now presents enrichment URLs, embedded audio-tag art, and every image in the audiobook directory for preview and selection, and an explicit selection replaces the existing cover.
- Import confirmation now recognizes when an absolute source path already resolves to the selected library directory, treating it as metadata-only instead of rejecting its own audio files as a destination conflict.

- Library Repair now detects books whose first storage-path folder is not assigned as a database genre and whose title does not match the final directory name, flags them with dedicated Needs Review tags, and supports filtering repair issues by any existing Needs Review tag. The nightly repair scan now reevaluates every repair type and resolves issues corrected outside the repair page without applying non-interactive fixes.

- Require & Ban Tag Filtering (`tag` / `-tag`) supported across all book search and listing API endpoints (`GET /books`, `GET /genres/{genre}/books`, `GET /authors/{author}/books`, `GET /series/{series}/books`).
- Autofill book metadata modal on the edit book page now replaces description unconditionally with updated provider metadata and supports selecting an entry by clicking anywhere on the result row.
- Path-to-fields parsing now normalizes series numbers to strip leading zeros (e.g. `"01"` -> `"1"`).

- Admin book edit pages now expose separate System Tags and My Tags controls, using the existing authorization-enforced tag update endpoint.
- Admin book-edit tag controls now provide scope-safe existing-tag suggestions and editable chip-style tags.
- Book recommendation embedding pipeline (foundation for AI-powered "discovery shelves"): `EmbedBookJob` embeds each book's title/authors/series/genres/system tags/description plus an AI-generated cover-art caption into a local vector store (`neuron-ai`'s zero-infra `file` driver), tracked via a new `book_embeddings` table so unchanged books/covers are skipped on re-run. Automatically re-embeds on book create/update, author/genre/series changes, and system-tag edits; `php artisan books:backfill-embeddings [--force]` catches up existing books. Adds `AIProviderInterface::describeImage()` (implemented for Claude/Gemini/OpenAI) and a small `AIProviderFactory` shared with the existing AI assistant's provider-selection logic.
- Netflix-style "discovery shelves" recommendation engine: `GET /discovery/shelves` and `GET /discovery/shelves/{shelfKey}/books` serve precomputed, per-user shelves (never computed live — the vector store is O(n) per lookup). Six pluggable `RecommendationStrategyInterface` implementations ship today — per-recent-book similarity, a recency-weighted "New for You", genre affinity, continue-a-series, author affinity, and quick/epic-length shelves — orchestrated by `RecommendationEngine`, which tolerates one strategy failing without losing the others' shelves. Recomputed automatically on any reading-status change (`BookStatusUpdated` → `RefreshRecommendationsListener`) and by a new daily `books:refresh-recommendations` sweep. Adding a future shelf idea is additive: a new strategy class registered in `config/recommendations.php`, no schema or client change.
- `GET /discovery/surprise` — a "surprise me" single-book pick, live-computed (unlike the shelves above). Prefers an unread book that starts a series (or isn't in one) in a genre the user has already completed a book in, falling back to any first-in-series book, then any unread book at all.
- Genre detail sub-lists: `GET /genres/{genre}/books` (sortable `recent`/`alpha`/`random`) and `GET /genres/{genre}/series` (sortable `alpha`/`recent`/`length`, i.e. book count in that genre) join the existing `GET /genres/{genre}/authors`, which also gained a `sort=random` option. `MySqlService::listBooks()` gained a `random` sort case.
- `GET /authors` and `GET /authors/{authorId}` now return a real `image_url` (one of the author's book covers) instead of always `null`, plus a new `sample_book_titles` (up to 3 random titles by that author).
- Per-user content filter: `GET/POST/DELETE /users/me/tag-filters` lets a user require or ban a tag (system/group/own-scope tags all count) across every book listing/search/discovery-shelf surface. `GET/POST/DELETE /admin/users/{id}/tag-filters` lets an admin set a locked rule on another user's account that the user themselves cannot change or remove. Applied unconditionally inside `MySqlService::listBooks()` (not gated by an explicit `?tag=` param), so it covers every listing surface for free.

- Import edit menu: a "Swap Title ↔ Series" action lets the user quickly correct a book whose Title and Series were extracted backwards.
- Import AI processing now learns each directory's folder-name-to-fields parsing pattern from user corrections: any edit made in the edit menu (Title, Author, Narrator, Series, Series Number, Year, Genre — including a Title/Series swap) on a previously imported sibling book in the same (non-generic) parent directory is recorded as a "folder name → correct fields" example and fed into the AI prompt as extra context, so uncommon/non-standard naming conventions that don't fit the built-in path-parsing rules can be learned per directory instead of the AI repeating the same mistake on every book in it. Hints are de-duplicated and capped per directory to keep prompts bounded.

- Ported the `app:refresh` command from the school-bus-dashboard codebase. This command clears application caches, repairs directory permissions in writable storage/cache locations, runs pending database migrations, restarts queue workers, resets the PHP OPcache, reloads the PHP-FPM service, and optionally builds frontend assets when changes are detected.
- Cached manifest chunk hashes for local book files, plus `books:cache-file-chunk-hashes` to pre-generate them by explicit book ids, newest books, all books, or a bounded batch with a system-load threshold for frequent cron runs.
- `books:cache-file-chunk-hashes` now prints each processed book's id, author, and title alongside generated/cached/missing/skipped counts.
- `books:cache-file-chunk-hashes` now uses a DB-only missing-cache filter in normal mode, so `--newest` and `--limit` do not stat files for books that already have chunk-hash rows. Use `--refresh` to scan current file sizes and mtimes for stale or partially missing hashes.
- `books:cache-file-chunk-hashes` now prints elapsed processing time for each listed book and streams candidate books without eager-loading authors before the first processed item.
- `books:cache-file-chunk-hashes` now keeps per-book output concise, showing cached/missing/skipped counts only when those values are nonzero.
- Added `books:detect-chapters` to detect embedded audio chapters with `ffprobe`, store them in the `chapters` table, and write them into `librarian.json`; normal JSON regeneration reads chapters from the database, imports JSON-only chapters into the database when needed, and does not run detection.
- `books:cache-file-chunk-hashes` and `books:detect-chapters` now accept inclusive book-id ranges via `--book=100-150`.
- Installation documentation now covers required scheduler/queue-worker setup, the cron-style maintenance jobs run by the server, and optional low-load chunk-hash precompute cron examples for self-hosted installs.
- Verified, cancellable account deletion: a six-digit email confirmation schedules deletion, revokes access immediately, offers a 30-day cancellation link, and a daily command permanently erases expired accounts.
- Docker deployment support: `Dockerfile` (nginx + php-fpm + queue worker + scheduler in one image, via supervisor) and `docker-compose.yml` for a zero-config demo/deploy stack backed by SQLite, with optional `docker-compose.mysql.yml` / `docker-compose.pgsql.yml` overlays to swap in MySQL or PostgreSQL. Purely additive — the existing non-Docker install path is unchanged. See `docker/README.md`
- `PUT /devices/{deviceId}/push-token` endpoint so mobile clients can register their FCM/ADM push notification token against a device. Registration only — no send-side (Firebase Admin SDK / ADM) integration yet.
- Web login page can now verify a typed 6-digit sign-in code inline (`POST /auth/otp/verify`, web session), alongside the existing "click the emailed magic link" flow.
- Magic-link login now embeds this server's own API URL in the deep links it offers (`ablibrarian://auth/magic?...&apiUrl=...`, plus a library-app scheme and an Android intent fallback), so a self-hosted install's client can identify which server issued the sign-in link instead of assuming a default server.
- `GET /health/capabilities` now only advertises `email_otp` in `authMethods` when the server actually has a mail transport configured, instead of unconditionally.
- Admin user management: "Send login email" and "Show QR code" actions on the edit-user page (`POST /admin/users/{id}/send-otp`, `POST /admin/users/{id}/login-qr` and their `/api/v1/admin/users/{id}/...` equivalents) let an admin re-issue passwordless sign-in for an existing user without knowing their password. The add-user form gained a "send a sign-in email instead of setting a password" checkbox.

### Changed

- The admin "Show QR code" login QR (`POST /api/v1/admin/users/{id}/login-qr`, web-admin `generateLoginQr`) now encodes the account's username and the plaintext 6-digit one-time code as query parameters on the magic-link URL (`.../auth/magic/<token>?username=<u>&otp=<code>`) and returns `server_name`/`api_url`/`username`/`email`/`code`/`token` alongside the URL. A regular camera scanner still reaches the magic landing page and deep-links into the app, and the Librarian app's connect screen can now parse the same QR and redeem the token via `POST /api/v1/auth/otp/verify` with no password or email step. The web modal also displays the server, username, code and expiry under the QR.
- **`Auth::user()` is now always the Eloquent `App\Models\User` model.** `DocumentUserProvider` (the `documentstore` auth provider behind the `web`, `api`, and `api_test` guards) hydrates and returns `App\Models\User` instead of the lightweight `App\Auth\DocumentstoreUser` value object, and credential validation uses Eloquent + `Hash::check` directly. Previously the session guard returned `DocumentstoreUser` while bearer-token and `actingAs()` tests returned the Eloquent model, so any code path touching Eloquent relations (e.g. `UserLibraryController`'s queue/wishlist/history/goals pages calling `bookStatuses()`/`queuedBooks()`) or non-whitelisted attributes (e.g. `username`, `photo_url`) crashed with "Call to undefined method" or silently read nulls in production while every test passed — a bug class that would have multiplied with the permissions migration (`CheckPermission` middleware, `hasPermission()`, and per-page service calls like `BookTagService::myTagsOverview(User)`). `DocumentstoreUser` itself remains only as a standalone DTO (console `ApiServiceClient`, legacy fixtures). New regression tests authenticate through the real `POST /login` session flow (`tests/Feature/UserLibrarySessionAuthTest`) and lock the provider contract (`tests/Unit/Auth/DocumentUserProviderTest`).
- Frontend Sass now loads Bootstrap through the Sass module system with the application's theme values configured explicitly. The declared Bootstrap minimum is aligned with the installed 5.3.8 release, and Vite suppresses only third-party Bootstrap deprecation diagnostics.

- New clients now treat `www.ablibrarian.com` as the backend-independent Skin Store. The existing self-hosted skin/theme proxy remains a legacy compatibility path only; Store commerce and entitlements are intentionally outside this server.
- Server storage, import, backup, and Librivox defaults no longer depend on `/media`; all are portable environment-configurable paths. Added Caddy HTTPS Compose profile, native Linux/macOS/Windows installation guidance, and cross-platform configuration CI coverage.

- **Skin and color-theme management has moved to `audiobook-librarian-www`**, which is now the real source of truth for this data. This repo's `/api/v1/skins/*` and `/api/v1/themes/*` endpoints keep working unchanged for existing clients, but now proxy to www (public reads forwarded anonymously; writes forwarded with a signed, transitional identity-trust header — see `docs/GALLERY_MIGRATION.md`). The skin/theme Blade UI (gallery pages, designer, admin panels, built-in skin browsing) has been removed from this repo entirely; the old routes now redirect to the equivalent page on www. Existing skins/themes/ratings/customizations and their owning users were migrated into www via a new one-time `gallery:migrate-to-www` command.

### Fixed

- `POST /api/v1/pending-downloads` returned a 500 (caught only by the log) whenever the AudiobookBay bridge extension re-registered an already-known magnet, violating the `magnet_infohash` unique index — and the extension retried forever. Registration is now idempotent: a known infohash refreshes/requeues the existing record (unless already consumed, which is returned untouched), and concurrent duplicate inserts resolve to the winner.
- The shared `/books` index logged "Error fetching recent books — Unknown column 'total_size'" on every uncached load in production and rendered an empty "recently added" strip: `MySqlService::getRecentBooks()` selected `total_size`, which is a `Book` accessor derived from chapter sizes, not a database column. SQLite never surfaced this (it silently treats the unknown quoted identifier as a string literal), so the new regression test asserts on the emitted SQL, not the result set.
- `GET /my-library/history` (and the rest of the "My Library" pages) returned a 500 "Call to undefined method App\Auth\DocumentstoreUser::bookStatuses()" for real session-authenticated users; fixed at the root by the guard change above. Additionally, `my-library.recommendations` — linked from the user dropdown menu — pointed at a `UserLibraryController::recommendations()` method that never existed, so the Recommendations inbox page always 500'd; it now lists books other users have recommended to the viewer.
- The admin book-edit audio player now uses a session-authenticated, range-capable playback route for the selected book instead of the cover-image proxy, so browser metadata and playback load correctly.
- Documented discovery-shelf dismissal and aligned series-book API coverage with the current
  contract: Needs Review books and their genres remain available to API clients.
- `removeSeriesFromTitle()` no longer strips the series name when doing so would leave only a generic, meaningless label like "The Complete Series", "Boxed Set", or "Trilogy" — the series name is kept in the title in that case.
- `book:import --author`/`--narrator`/`--series`/`--tags` were silently ignored on the main (non-split) import path — `BookImportService::processAudiobook()` only ever force-applied `--genre` from config, so e.g. `--tags=spicy` still showed "Tags: N/A" on the confirmation screen. `processSingleBook()` (used for multi-book splits) already applied all five correctly; `processAudiobook()` now does too.
- The admin book list and `GET /api/v1/books/search` now honor inline `genre:` and `genreId:`
  tokens when combined with a negative tag token such as `genreId:1 tag:-spicy`.
- Skin and Theme navigation links now go directly to their canonical www gallery pages instead of first loading a local redirect route.
- The embedded Adminer database console now instantiates the configured Adminer subclass and delegates its Gemini SQL helper hooks, instead of attempting to instantiate Adminer's abstract plugin base class.
- Stabilized API tests by giving completed-position fixtures an explicit matching duration and accepting whole-number JSON percentages as numeric. Documented the existing `GET /tags/all` endpoint in OpenAPI so the route-coverage gate passes.
- Saving tags from an admin book-edit page no longer reloads the page and discards unsaved cover or metadata edits.
- Tag text entered immediately before Save Tags is now included on the first click, and Save Changes persists tag edits even when its separate tag button was not used.
- Saving a book after tag edits no longer allows the held initial submit to reach directory-conflict handlers and trigger a competing duplicate update.
- Admin book-detail pages now render tag controls using the matching Eloquent user rather than calling the unavailable `groups()` relationship on the authenticated `DocumentstoreUser` wrapper.
- The web book-edit cover URL input had no form name and relied entirely on JavaScript copying it into a hidden field. If that handler did not run, the update silently submitted no cover URL and never attempted a download. The visible field now submits directly and displays any download error.
- `BookSeriesGenreController::authorsByGenre()`/`authorsByGenreSimple()` (`GET /genres/{genre}/authors`) always returned zero authors for any genre: both filtered `documentStoreService->listBooks()`'s return value directly, but that method returns a paginated wrapper (`['data' => ..., 'total' => ...]`), not a flat book list, and defaults to only its first 24 books regardless. Found while adding genre-scoped books/series endpoints and a random sort option to this same controller. Both now query authors directly via `Author::whereHas('books.genres', ...)`.
- `UserAccountService::createUser()` silently dropped `must_change_password` (not in `User::$fillable` and not passed to `User::create()`), so every code path that tried to force a newly created account to set its own password on first login (admin-created users, OTP-created pending accounts) had that flag quietly discarded and defaulting to `false`. Found while adding an admin "send sign-in email instead of setting a password" option, which depends on this flag. Now fillable and passed through.
- Book edit metadata autofill now preserves an existing selected genre, including directory-derived genres, and no longer adds blank genre rows from provider categories that are not configured genre options.
- Book edit metadata autofill genre handling now lives in a focused tested module, keeping the normal Jest coverage gate meaningful while covering the regression directly.
- Added npm overrides for `brace-expansion` 5.0.8 and `postcss` 8.5.23 to clear the current high-severity npm audit advisories in Jest/Vite transitive dependencies.
- Updated `guzzlehttp/guzzle` (7.14.1 → 7.15.1) and dev-only `js-yaml`/`shell-quote` npm overrides to clear newly published security advisories.
- The login-page mobile connection QR code is now generated from the locally bundled application assets instead of an external CDN, so it remains available when third-party scripts are blocked or unreachable.
- Import now preserves series numbers from Audible, Google Books, and Hardcover enrichment, and recognizes a trailing series number in a matching download directory (for example, `Magic Eater 5`).
- `/health/capabilities` was missing from `docs/openapi.json` since it was added in a prior change — added its documentation.
- Listening streak, listening-time, and most `BadgeService` criteria (session count, genre/author/narrator variety, weekend listening, seasonal/time-of-day, playback-speed variety, goal progress) were computed from `listening_statistics`, a table no current client writes to (clients sync via `EventSyncManager` → `listening_events`) — these were silently reading empty/stale data for every user. Added `ListeningActivityService`, which derives session-shaped activity from `listening_events` using each event's own client-reported timestamp and timezone, and migrated `StatisticsController::getOverview()`'s streak calculation and all of `BadgeService`'s listening-based criteria onto it.
- `StatisticsController::getOverview()`'s remaining fields — `total_listening_time_ms`, `books_started`, `average_session_duration_ms`, `favorite_genres`, `daily_stats`, and `listening_minutes` — still read the dead `listening_statistics` table even after the streak/badge migration above, so `GET /statistics/overview` kept returning zeros/empty arrays for everything except `books_finished` and the two streak fields. Migrated the rest onto `ListeningActivityService` as well.
- `ListeningActivityService::getLongestStreak()` compared Carbon 3's `diffInDays()` result against the literal int `1` to detect consecutive days, but that method now returns a signed float (`$a->diffInDays($b)` is `$b - $a`), which came back negative for ascending-sorted date pairs — so no pair was ever recognized as consecutive and `longest_streak` was pinned at 1 regardless of real activity, even while `current_streak` (which uses a different, correctly-signed check) reported the true value. Fixed by comparing the absolute day count. Also hardened an adjacent `diffInDays()` call in `BadgeService::getQuickFinishCount()` the same way, since it depends on the same sign convention.
- Current-streak calculation required activity on the literal current calendar day or returned 0 immediately — a real multi-day streak reported as 0 whenever checked before that day's first listening session. Now allows a one-day grace period (a streak ending yesterday still counts as current).
- `books_finished` (statistics overview) and `books_completed` (badge criteria, including the "First Finish" badge) only counted completions from the legacy `book_progress`/`user_book_status` tables. The modern event-sourced finish path (`BOOK_FINISH` → `PositionMaterializer`) writes to `book_positions` instead, so real finishes on current app versions were invisible to both. Both now union completions from `book_positions` too.
- `BadgeService::getLibrarySize()` (the "N in Library" badge tier) only counted books with an explicit status tag (queue/wishlist/completed/etc. in `user_book_status`) — a user with a large scanned-in local library who never explicitly statused any of it would never earn this badge despite a real, large library. Now also counts any book with a `book_positions` row (written for virtually every playback interaction). Note: books that exist only in a local folder scan and have never been played still can't be counted server-side — there's no sync signal for "this book exists in my library" independent of interaction or status; see `todo` for the follow-up.
- `StatisticsController::getDailyStatsOpenApi()` (`GET /statistics/daily`) and `getTimelineStats()`/`getTimelinePeriodDetails()` (`GET /statistics/timeline`) — both actively called by current clients — also read the dead `listening_statistics` table; migrated onto `ListeningActivityService` alongside `getOverview()`. This also collapsed the MySQL/SQLite-specific raw-SQL day-of-week and period-grouping branches into portable Carbon-based logic.
- `sessions:close-orphaned` (the scheduled command that synthesizes a `SESSION_END` for a `SESSION_START` with no matching end, e.g. after a client crash) checked for an existing end event by `device_id === $start->device_id` — but its own synthesized events are written with `device_id = 'server-synthesized'`, which never matches. Every rerun therefore treated the same orphan as still unclosed and synthesized another duplicate `SESSION_END`, unbounded — found in production as a single orphaned session accumulating 96–145 duplicate end events, inflating some users' reported daily listening time past 24 hours. Now also recognizes its own prior synthetic output as closing the orphan. Also fixed the synthesized event's metadata to use the same `sessionDurationMs`/`adjustedDurationMs` camelCase keys real client events use (it was writing `session_duration_ms`, which nothing reads, silently zeroing out the very listening time it was trying to preserve).
- `ListeningActivityService::getSessions()` now deduplicates `SESSION_END` events sharing `(user_id, book_id, device_id, timestamp_ms)` before summing — the server has no way to detect a resynced duplicate at write time (each retry gets a fresh client-generated UUID `id`, its only true dedup key), so without this, any repeated sync of one real session inflated listening totals arbitrarily. This was the direct cause of the >24h/day totals described above, independent of the `sessions:close-orphaned` bug — both real client resyncs and the orphan-closer could produce the same class of duplicate.

### Security

- Docker documentation and defaults now require a TLS-terminating reverse proxy for mobile-client access; the container HTTP listener is loopback-only.
- Fixed path traversal vulnerability in `ImageProxyController` (`/image-proxy` and `/cover/{path}` routes): user-supplied paths are now confined to the book storage root via `realpath()` before serving files
- Fixed path traversal vulnerability in `SkinAssetController` (`/skin-asset/{id}/{path}` route): asset paths are now confined within the resolved skin directory via `realpath()`
- Fixed path traversal vulnerability in `DocsController` (`/docs/{path}` route): documentation paths are now confined to the `docs/` directory via `realpath()`
- Added `throttle:10,1` rate limiting to all authentication endpoints (`/login`, `/register`, `/forgot-password`, `/auth/otp/*`, and OAuth social login routes)

### Changed

- Added host-based library profile routing so one running server can serve multiple isolated library variants (`main`, `librivox`) from the same codebase and `.env`, with request-time DB/storage switching by incoming host
- Import CLI layout redesigned to fit within actual terminal height
- Genre management now stores an emoji plus a local icon path for each genre, shows both on the admin manage page, and returns them from genre API responses
- Genre-related API queries now ignore soft-deleted genres consistently in author filters, listening goals, and listening statistics
    - Replaced outer box with a simple title row; eliminated progress bar gaps
    - Menu fixed at 14 rows with dynamic scroll (all 9 edit-field options visible)
    - Activity Log gets all remaining space and grows with terminal height (6 visible lines at 40 rows)
    - Added `computeLayout()` centralized layout engine
    - Eliminated blank lines below submenus

- Apple Sign-In now performs user lookup by `apple_id` via `DocumentStoreServiceInterface` (no direct DB access from controllers)

### Fixed

- Series-number pivot saves now remove ordinal zero-padding while preserving valid sub-one values and non-numeric text.
- Badge evaluation now only grants badges for reachable conditions and real user activity
    - Canonical badge definitions now align with actual tracked data (goals, playlists, library, recommendations, seasonal activity, and series exploration)
    - Legacy impossible badge definitions are deactivated during canonical seeding, and action badges remain available
    - Speed badges now require meaningful listening time at each playback speed instead of any brief speed change
    - Library and goal badges now use `user_book_status`, playlists, listening goals, and cross-device listening data correctly
- Reading timeline and dashboard stats now aggregate correctly across a user's devices and return usable listening-minute summaries
    - Added day/week/month listening-minute totals to overview and dashboard responses
    - Timeline queries now support detailed day/week/month drill-downs with per-book listening totals
    - Playlist listening goals now count listening from all of the user's devices
    - Timeline queries now support arbitrary date ranges with aggregation by day, week, month, or year
    - Timeline queries now support weekend-only, weekday-only, or specific weekday filtering for client reporting needs

- **CRITICAL**: Fixed auto-processing bug where books were imported without user confirmation
    - reviewAndApprove method was auto-approving books when no enrichment data existed
    - Restructured to always run the review loop regardless of enrichment data presence
    - Ensures user can review and approve ALL imports, set cover images, and verify metadata
    - Fixed default choice to prefer 'Edit' when enrichment data is missing

- OpenAPI spec updated to document Apple/Facebook login responses (401/403/500)
- Badge API `/badges/unnotified` now returns complete badge fields required by clients (e.g. `key`, `name`, `description`, `icon`, `category`, `tier`, `points`, `is_repeatable`)
- Listening statistics endpoints now aggregate correctly across devices for authenticated users by querying `user_id` (and `reportSession` stores `user_id` and `device_id` correctly)
- SQLite test runs no longer fail on MySQL-specific `ALTER TABLE ... MODIFY ...` in listening events migration
- **CRITICAL**: Import now verifies files exist in destination BEFORE deleting source to prevent data loss
    - Fixed moveSpecificFiles to verify destination before deleting cross-filesystem source files
    - Moved assertDirectoryHasAudioFiles check before cleanupSourceDirectory for regular moves
    - Prevents source deletion if move/copy operations fail silently
    - Added exception handling to stop multi-book imports on ANY error (not just merge requests)
    - Enhanced logging for multi-book processing to track each book's import status
- Series names and numbers are now properly removed from book titles in all import paths
    - Added removeSeriesFromTitle call after extractSeriesNumberFromTitle and after enrichment
    - Added patterns for "Series [##] Title", "Series (##) Title", and "Series Title" (space-only) formats
    - Ensures title cleaning happens regardless of metadata source (AI, tags, enrichment)
- Genre is now auto-detected from existing books in the same series by the same author
- Fixed multi-book file grouping to correctly split each file into its own book
    - Replaced fuzzy stripos matching with precise regex patterns using word boundaries
    - Prevents multiple files from being incorrectly grouped into a single book entry
- Restoring a deleted book now restores/updates the existing (soft-deleted) database record and queues restored paths for permission fixing
- Bookmark delete-by-id now permanently deletes the bookmark record (instead of soft-deleting)
- Import UI test mock updated to include `getAllLogs()`
- OpenAPI spec updated to document device management and sync endpoints required by route coverage tests

### Added

- Added `--collection`, `--genre`, and `--pattern` options to `book:import` CLI command
    - `--collection`: Specify a collection name to put all imported items into
    - `--genre`: Specify a default genre for all imported items
    - `--pattern`: Specify an alternate default storage pattern (e.g., `[genre]/VA/[series]/[title] ([author])`)
- Implemented custom directory pattern engine in `BookImportService`
    - Supports placeholders: `[genre]`, `[author]`, `[series]`, `[title]`, `[series_number]`, `[year]`, `[narrator]`
    - Automatically handles path cleanup and consistency with existing directory logic
- Enhanced `bin/import-bk` wrapper script to properly handle options with separate values
- Reorganized test suite by category for better organization and targeted testing
    - tests/Api/ - API tests (156 tests)
    - tests/Web/ - Web/Admin UI tests (111 tests)
    - tests/Cli/ - CLI/command tests (283 tests)
    - tests/Import/ - Import system tests (190 tests)
    - tests/Core/ - Core/service tests (224 tests)
- Added composer test scripts for each category: test:api, test:web, test:cli, test:import, test:core
- GitHub Actions workflows organized by test category for efficient CI/CD
    - api-tests.yml - Runs only API tests when API code changes (~30s)
    - web-tests.yml - Runs only web/admin tests when UI code changes (~25s)
    - cli-tests.yml - Runs only CLI tests when commands change (~60s)
    - import-tests.yml - Runs only import tests when import system changes (~75s)
    - core-tests.yml - Runs only core tests when services/models change (~45s)
    - full-test-suite.yml - Complete suite for main branch, manual runs, and daily schedule
- Path-based workflow triggers minimize unnecessary test runs (run 100-300 tests vs all 1100+)
- Bootstrap-level database safety check that aborts any PHPUnit/artisan test run unless SQLite in-memory configuration is detected, preventing accidental production wipes
- MockDocumentStoreService wiring and helpers for feature/unit tests so web auth, queue controllers, and import flows can run entirely in-memory without touching MySQL
- Book edit page: needs_review_reasons now editable via checkboxes to keep or remove specific review flags
- Book deletion now moves files to trash instead of permanent deletion
- Library Repair enhancements:
    - Added `NUMBERED_SUFFIX_DIRECTORY` detection plus per-issue rescans/imports and stale-issue cleanup
    - Library Repair UI now defaults to pending issues, includes a “Show resolved” toggle, inline AudiobookBay links generated at render time, and replaces “Mark resolved” with targeted Rescan/Import actions
    - MySqlService + controller/view now emit only minimal issue metadata and rebuild presentation details dynamically
- BookDeletionService for unified deletion operations across web and CLI
- Admin trash management page at /admin/trash with restore and permanent delete functionality
- Trash auto-cleanup by age feature with configurable days threshold
- Environment variables: DELETED_BOOKS_PATH and TRASH_AUTO_CLEANUP_DAYS
- Delete button on book edit page with confirmation modal and option to delete files
- Added `/admin/books/search` support for `source=audiobookbay` and `source=hardcover`
- Added standalone external integration test suite for metadata lookup (real network calls; not part of default test run)
- Added import destination audio-file sanity check to prevent successful imports when the destination directory contains no audio files
- Import-from-File: remember selected genre during multi-book imports and reuse it for subsequent books in the same session
- Added `--no-multi-book` flag to `books:import-downloads` command to disable multi-book directory detection for the entire run
- Added `^` suffix support for book directories to disable multi-book detection for specific directories (e.g., "Series Books 1-3^" won't be treated as multi-book)
- Title parsing now automatically strips trailing colons from parsed directory names (manual edits preserve colons)
- Introduced **Library Repair** system:
    - `library:repair-scan` command detects missing/orphan/duplicate/nested directories (JSON output, per-issue filters, optional auto-fixes)
    - Nightly scheduler entry runs the scan and logs to `storage/logs/library-repair.log`
    - `/admin/library-repair` dashboard (linked in admin navbar) surfaces issues with filtering, pagination, AudiobookBay links, and resolve actions
    - Library Repair issues automatically flag books for Needs Review; edit form now lets staff keep/clear reasons individually
    - Comprehensive unit tests for `LibraryRepairService` + command ensure regressions are caught
- User edit prompts now support single space (' ') input to clear a field instead of using the default value
- Added `DocumentStoreServiceInterface::findBookByDirectoryPath()` for consistent directory-based lookups.

### Changed

- Book edit form: needs_review section now interactive with checkboxes (check to keep reasons, uncheck to remove)
- BookController::destroy() now uses trash system instead of direct deletion
- Book delete confirmation shows directory path and file count with option to preserve or delete files
- `books:info --delete` command now uses trash system instead of permanent deletion

### Fixed

- Fixed directory conflict resolution to avoid creating suffixed directories (`_01`, `_02`) when target directory only contains metadata files (librarian.json, cover images)
- Both web-based directory edits and command-line imports now reuse existing directories when they only contain metadata
- Added metadata detection to distinguish between actual content conflicts and overwritable metadata files
- BookDirectoryMoveService and BookImportService now consistently handle directory conflicts with the same logic
- CLI import UI now clears cached cover art between books so stale images are never shown when the next book lacks a cover
- Updated API authentication documentation to match the current bearer token implementation (email or username login; opaque token; logout revokes token)
- Fixed `ShowBookInfo` command opening browser during test runs
    - Added environment detection to skip browser launch when APP_ENV=testing
    - Tests now verify skipping behavior instead of actually opening browser
- Fixed CI failures in Web/Admin and Import test workflows
    - Replaced PHPUnit doc-comment metadata usage with PHP 8 attributes to avoid PHPUnit warnings
    - Added `APP_KEY` to `.env.example` so `php artisan key:generate` works in CI
    - Improved Import test PSR-4 autoloading to prevent Composer from skipping test classes
- LoginFeatureTest, QueueControllerTest, BookDeletionServiceTest, and MoveBookDirectoryCriticalTest now mock DocumentStore interactions correctly and cover rollback scenarios without DB facade hacks
- Authors API pagination tests generate unique author names to avoid SQLite unique-constraint flakes
- DatabaseSafetyCheckTest updated to camelCase + enforced to run first, ensuring safety assertions gate every test invocation
- Fixed TUI import preview Directory to always show the destination `directory_path` under `app.book_root` and made it editable during review
- Fixed TUI prompt area reserving too much vertical space by sizing it dynamically to the current prompt content
- Fixed `books:info` command not finding books when `BOOK_STORAGE_PATH` is a symlink
    - Now resolves symlinks using `realpath()` for consistent path handling
    - Fixes "Could not read image dimensions" errors when displaying cover images
    - Books can now be found regardless of whether paths use symlinks or real paths
- Fixed admin book edit `directoryPath` updates to move/merge files when the destination directory already exists
- Fixed admin book edit `directoryPath` updates not moving files when the old path is a directory (used file-only existence checks)
- Fixed `book-mv`/`books:move` aborting when the destination directory already exists by treating the destination as a parent directory
- Added `books:move --require-book` to abort instead of falling back when no matching books are found
- Added `books:move --verify` and `book-mv --verify` to interactively review planned path/database changes before applying
- Added `book-mv --book-only` and `book-mv --non-book` to force database-aware or filesystem-only behavior
- Fixed import-bk creating duplicate book directories with a `_01` suffix when the destination directory already exists from an earlier step (e.g., cover image creation)
- Fixed admin book edit not persisting series updates when the form submits malformed `series` payloads; also fixed MySqlService `findOrCreateMany()` undefined-method errors by adding missing `findOrCreate*` helpers
- Fixed inconsistent cover image storage by persisting local `coverImage` values as filename-only (relative to `directoryPath`) while remaining backward compatible with legacy values that include the directory path
- Fixed `books:move` command error "Property [name] does not exist on this collection instance"
    - The `series` relationship is `belongsToMany` (returns Collection), not a single model
    - Now correctly uses `->first()` to get the first series before accessing `->name`
- Fixed API returning null series entries (e.g., `{"name":null,"series_number":null}`)
    - `formatSeriesData()` now filters out entries with null or empty series names
    - API responses now return empty `[]` instead of arrays with null values
    - Ensures compliance with OpenAPI spec for series field

### Changed

- Refactored `Admin\BookController` by moving filesystem-related AJAX endpoints into `Admin\BookFilesystemController` and `BookFilesystemService`.

### Added

- Added API health check endpoints for uptime monitoring (no authentication required)
    - `GET /api/v1/health/ping` - Basic ping endpoint for uptime checks
    - `GET /api/v1/health` - Detailed health check with database, format, and spec validation
    - `GET /api/v1/health/validate` - Full OpenAPI spec compliance validation
    - Validates series format, array fields, and book structure
    - Returns 200/healthy or 503/unhealthy status with detailed check results

- Added comprehensive API spec validation test suite (`ApiSpecValidationTest.php`)
    - Run independently with: `php artisan test --filter=ApiSpecValidationTest`
    - Run all spec tests: `php artisan test --group=api-spec`
    - Tests for series field (no null entries), author/narrator/genre arrays
    - Tests for pagination meta structure compliance

### Fixed

- Fixed multi-book series detection to use actual book titles instead of chapter titles
    - Now extracts SERIES and PART metadata fields from M4B files
    - Prefers 'album' metadata field over 'title' field for book titles (avoids "Chapter 1" issues)
    - Filters out chapter/part/track patterns from title field (e.g., "^Chapter \d+")
    - Uses SERIES metadata field for series name when available
    - Falls back to directory name for series when metadata missing
    - Extracts series number from PART metadata field before filename parsing
    - Properly handles "(Unabridged)" and "(Abridged)" suffixes in album names
    - Fixes issue where multi-book archives showed random series like "3 #4"
- Fixed admin books index view error when coverImage is stored as array
    - Added array handling to extract path from coverImage field
    - Handles coverImage as string, array with 'path' key, or indexed array
    - Prevents "Missing required parameter" error in cover.proxy route
    - Added comprehensive test coverage for all coverImage formats
- Fixed genre detection for OpenAudible imports
    - Now reads OpenAudible's books.json file when present
    - Automatically detects books.json in scan directories (up to 5 levels deep)
    - Injects genre and other metadata from books.json into import process
    - Prioritizes OpenAudible genre data over AI-detected genres (when confidence < 90%)
    - Properly handles hierarchical genre formats (e.g., "Science Fiction & Fantasy:Science Fiction")
    - Books receive dual genres: mapped primary + OpenAudible category as secondary
    - Exception: "Science Fiction & Fantasy:Science Fiction/Fantasy" only get single genre
    - Added comprehensive OpenAudible category mappings:
        - Biographies & Memoirs → History
        - Business & Careers → Non Fiction
        - Children's Audiobooks → Kids
        - Computers & Technology → Computer
        - Mystery, Thriller & Suspense → Action
        - Teen & Young Adult → General Fiction
        - And 15+ more category mappings
    - Also imports series, narrator, publisher, release date, and description from books.json
    - Improves accuracy for OpenAudible book imports
- Fixed directory paths storing absolute paths instead of relative paths
    - ImportBooksFromDownloads now strips book root from custom directory paths
    - ImportBooksFromDownloads now handles absolute paths in duplicate detection (4 locations)
    - ImportBooksFromDownloads.handleManualReview() now passes metadata by reference to preserve edits
    - ImportBooksFromDownloads.editMetadataFields() always sets custom_directory_path to preserve edited titles
    - BookImportService now uses makePathRelative() helper for consistent path conversion
    - BookImportService.generateTargetDirectory() now honors custom paths and converts absolute to relative
    - Handles edge cases with trailing slashes and different path formats
    - Prevents doubling of root directory in file operations
    - Custom directory paths and edited titles set during import are now properly preserved
    - Added `books:fix-absolute-paths` command to fix existing books
    - Successfully fixed 990 books with absolute paths (921 + 69 MySQL-only records)
- Fixed cover image import to download images instead of storing URLs
    - BookImportService no longer falls back to storing URL when download fails
    - Cover images are now properly downloaded to book directories during import
    - Added `books:fix-url-covers` command to fix existing books with URL covers
    - Command scans all books, downloads images from external URLs, updates database
    - Uses curl for reliable HTTPS downloads with proper headers
    - Automatically detects source (Audible, Google Books) from URL
    - Skips internal API URLs (books.saturn.generation-i.com)
    - Supports --dry-run and --limit options
    - Comprehensive test coverage for cover download functionality
    - Successfully processing 1700+ books with URL covers

### Fixed

- Fixed admin book list to show books with missing directories
    - Added `includeAllBooks` parameter to MySqlService.listBooks() and MongoService.listBooks()
    - Admin panel now passes `includeAllBooks=true` to show all books
    - Admin panel now passes `include_needs_review=true` to show books flagged for review
    - Books with missing directories are marked with red background and "⚠️ Missing Files" badge
    - API calls still filter out books with missing directories and needs_review (for normal users)
    - Allows admins to find and fix broken book records
    - Fixed issue where books with `needs_review=true` were hidden from admin panel

### Added

- Added `books:fix-invalid-genres` command to fix books with invalid primary genres
    - Maps invalid genres to valid primary genres using GenreMappingService
    - Flags garbage genres (Copyright, locations, etc.) for manual review
    - Updates book genre relationships in database
    - Optionally moves book directories to correct genre folders with `--move-files`
    - Supports `--dry-run` to preview changes
    - Automatically cleans up empty invalid genres after fixing
    - Valid genres: Science Fiction, Fantasy, LitRPG, Romance, History, Historical Fiction, Non Fiction, Religion, Church, Kids, Action, Classic, General Fiction, Computer, Western, Horror, Mystery, Other, Science
    - Found 41 invalid genres affecting hundreds of books
- Added `books:update-genres-from-json` command to update genres from JSON metadata
    - Loads OpenAudible books.json files (1,746 books from multiple sources)
    - Matches books by ASIN to OpenAudible data
    - Falls back to librarian.json for non-OpenAudible books
    - Updates genres based on actual genre data in JSON files
    - Supports `--only-invalid` to target books with invalid genres
    - Supports `--dry-run` to preview changes
    - Maps genres through GenreMappingService for consistency
    - Successfully updated 1,107 books with missing or incorrect genres
- Added genre validation to BookImportService to prevent future invalid genres
    - All genres are now validated and mapped before creation
    - Invalid genres automatically map to valid ones:
        - "Fiction" → "General Fiction"
        - "Biography & Autobiography" → "History"
        - "Science Fiction & Fantasy" → "Science Fiction"
    - First genre is marked as primary, subsequent genres as secondary
    - Comprehensive test coverage ensures no invalid genres can be created
    - Prevents creation of invalid genre directories during import
- Added automatic cover image detection for individual audio files
    - When importing individual audio files (not directories), searches for cover images
    - Priority 1: Image with same basename as audio file (e.g., "Book.m4b" → "Book.jpg")
    - Priority 2: Common cover names (cover.jpg, folder.jpg, albumart.jpg, front.jpg)
    - Supports jpg, jpeg, png, webp, and gif formats
    - BookImportService now handles local file paths in cover_url field
    - Automatically copies cover images from source directory to book directory
    - Files are saved as "cover_local.{ext}" in the book directory
- Added `--skip-ai` option to import command
    - Skips all AI processing for faster imports when metadata is already complete
    - Uses only file metadata (ID3/M4B tags) and OpenAudible data
    - Useful for re-importing books with correct metadata already embedded
    - Works with existing --auto, --dry-run, and other import options
    - Sets confidence to 50% since no AI validation is performed
- Added `books:fix-titles-year-narrator` command to clean up book titles
    - Removes year prefix from titles (e.g., "2005 - The Colorado Kid" → "The Colorado Kid")
    - Removes year suffix in parentheses (e.g., "Book Title (2008)" → "Book Title")
    - Extracts and sets release_date from year (validates 1700 to current year)
    - Skips books with invalid years (future years or before 1700) - leaves title unchanged
    - Extracts narrator information from title parentheses
    - Supports multiple narrator patterns: "read by", "narrated by", "performed by"
    - Handles complex patterns like "(Nonfiction - read by Name)"
    - Handles multiple narrators separated by "and", commas, or "&"
    - Merges with existing narrator data without duplicates
    - Options: `--dry-run`, `--limit=N`
    - Comprehensive test coverage (13 tests)
- Enhanced OpenAudible import to automatically include PDF files
    - Automatically detects and imports PDF files with the same name as audio files
    - Works with both copy and move operations
    - Searches for PDFs in the same directory as the audio file
    - Applies proper file permissions (0664) to imported PDFs
    - Logs PDF import operations for tracking
- Added `books:fix-james-axler-deathlands` command to fix James Axler Deathlands series books
    - Standardizes all books to series 'Deathlands (GraphicAudio)'
    - Extracts series number from directory path or title
    - Handles double-number pattern (e.g., "03 008" extracts "8")
    - Ignores failed import numbers (01, 02, 03)
    - Removes number prefix from titles
    - Sets genre to 'Science Fiction' for all books
    - Merges duplicate books with same series number AND same normalized title
    - Books with same number but different titles are NOT merged (e.g., sub-series)
    - Moves files from duplicate directories
    - Fixes directory paths to standard format with 3-digit zero padding
    - Uses correct book storage path from config
    - Options: `--dry-run`, `--no-backup`
    - Comprehensive test coverage (12 tests)
- Added `books:resolve-duplicate-paths` command to find and resolve duplicate directory paths
    - Scans all books for duplicate `directory_path` values
    - Displays detailed side-by-side comparison with authors, series, narrators
    - Calculates completeness score (% of fields populated)
    - Interactive resolution options:
        - Keep Book #1 or #2 - Choose which book to keep, delete the other
        - Merge manually - Field-by-field merge, choose best value for each field
        - Ignore - Skip this duplicate for now
        - Quit (q) - Exit command safely
    - Options: `--dry-run`, `--auto`, `--limit=N`, `-v` for verbose
    - Field-by-field merge with readable formatting
    - Auto-skips fields when values are identical
    - Shows relationship IDs for reference
    - Syncs authors, series, narrators, genres via pivot tables
    - Safe deletion with logging and confirmation
- Enhanced `books:update` and `books:info` commands to download cover images from URLs
    - Automatically downloads and saves cover images when URL is provided
    - Follows HTTP redirects (up to 10 hops) for Google Images, Goodreads, etc.
    - Validates downloaded content is actually an image
    - Saves as `cover.{ext}` in book directory
    - Supports jpg, jpeg, png, gif, webp formats
    - Stores relative path in database instead of external URL
    - Works with both commands: `books:update --cover=URL` and `books:info -c URL`
    - Example: `books:info /path/to/book -c https://example.com/image.jpg`
- Implemented cover image priority system for imports
    - Priority 1: Existing files in directory (cover.jpg, folder.jpg, \*.jpg)
    - Priority 2: Embedded cover from M4B file
    - Priority 3: Cover from enrichment sources (Audible, Google Books)
    - Added `findExistingCoverImage()` method to scan for cover files
    - Existing and M4B covers are preserved during enrichment merge
    - Clear logging shows which cover source was used

### Fixed

- Fixed books:move command failing when moving book into existing series directory
    - Now checks if destination is an existing directory
    - Treats existing directories as "move into" targets
    - Works even when shell script removes trailing `/`
    - Example: `mv Book Series/` works correctly
- Fixed books:move command path security check with symlinks
    - bookRoot is resolved to real path for consistency
    - Now resolves user-provided paths to real paths before comparison
    - Works with both symlink paths and real paths
    - Example: `/media/audiobooks` (symlink) → `/media/lyra_data1/audiobooks/books` (real)
- Fixed books:move command with `..` in relative paths
    - Now resolves `..` and `.` before security check
    - Example: `../Author/Series/Book` works correctly
    - Security still enforced on final resolved path
- Fixed directory path display in import confirmation prompts
    - Manual path confirmation now shows full path including book title
    - Before: "Fantasy/Author/Series"
    - After: "Fantasy/Author/Series/05 Book Title"
    - Updated editIndividualFields() and editDirectoryPathOnly() methods
    - Path shown now matches actual filesystem location
- Fixed single audio file imports failing with "Source directory does not exist"
    - Added file handling to copyDirectoryContents() and moveDirectoryContents()
    - Methods now detect and handle single files correctly
    - Files moved from actual location to target directory
    - Fixes import of single M4B/M4A/MP3 files from download folder
- Fixed directory_path in database not matching actual filesystem location
    - Changed `BookImportService` to store full path including title directory
    - Database now stores: "Genre/Author/Series/02 Book Title"
    - Previously stored: "Genre/Author/Series" (missing title directory)
    - This fixes move operations failing with path mismatches
    - Added `books:fix-directory-paths` command to repair existing books
- Fixed `BackgroundProcessingService` to properly handle completed processes
    - Changed `maintainConcurrentTasks()` to call `wait()` on `InvokedProcess` before accessing result methods
    - Resolves "Call to undefined method Illuminate\Process\InvokedProcess::exitCode()" error
    - Added comprehensive unit tests for process completion handling
- Fixed directory path generation to include series numbers in book titles
    - `BookImportService::generateTargetDirectory()` now includes series number from pivot table
    - Series numbers are zero-padded (e.g., "01", "09") and prefixed to book titles
    - Display in import command now shows correct path: "Genre/Author/Series/01 Book Title"
    - Added comprehensive unit tests for series number formatting
- Fixed missing `analyzeDirectory()` method in `AudioFileAnalyzer`
    - Added method to extract metadata from audio file tags using getID3
    - Properly handles M4B/M4A files using QuickTime metadata atoms (not ID3 tags)
    - Falls back to ID3 tags for MP3 and other formats
    - Extracts title, author, series, genre, year, publisher, narrator
    - Calculates total duration from all audio files in directory
    - Returns null if no metadata found or directory has no audio files
    - Added comprehensive unit tests for audio analysis functionality
- Enhanced `AIBookProcessor::extractFileTags()` to extract embedded cover images
    - Now extracts picture data from M4B files (`$fileInfo['comments']['picture']`)
    - Extracts picture data from MP3 files (`$fileInfo['id3v2']['APIC']`)
    - Prioritizes front cover (picturetypeid == 3) for MP3 files
    - Returns picture as array with 'data', 'mime', and 'type' fields
    - Enables multi-book series to use embedded covers from individual M4B files
- Fixed "Attempt to read property 'role' on null" error on profile page
    - Moved profile routes inside auth middleware group to require authentication
    - Added `@auth` directive in profile view to handle unauthenticated access gracefully
    - Shows login prompt for unauthenticated users instead of throwing error
    - Removed duplicate profile route definitions
- Fixed admin users page showing no users
    - Removed invalid `roles` relationship from `MySqlService::getAllUsers()`
    - User model uses `role` field, not a `roles` relationship
    - Simplified UserController to remove unnecessary role normalization logic
    - Users now display correctly on `/admin/users` page
- Fixed import-downloads silently failing when database entry exists but files are missing
    - Removed calls to non-existent `promptForDuplicateAction()` method
    - Added proper handling for existing books with missing files
    - Now offers to restore files from new download to existing database entry
    - User can choose to: restore files, skip import, or continue anyway
    - Prevents silent failures and provides clear feedback

### Added

- Graphic Audio multi-part book handling in import-downloads command
    - Detects Graphic Audio books by directory name containing "Graphic Audio"
    - Identifies multi-part books by numbered filenames (01.m4b, 02.m4b, etc.)
    - Extracts actual author from description text ("by [Author Name]")
    - Removes "Graphic Audio" from author field
    - Sets publisher to "GraphicAudio"
    - Cleans up title by removing "X of Y" patterns
    - Moves all parts to single directory
    - Automatically cleans up source directory after successful import
- Multi-book series detection and splitting in import-downloads command
    - Automatically detects when a directory contains multiple books from a series
    - Checks for: multiple large files (>100MB, >3 hours each), different titles
    - Falls back to filename parsing when metadata is unavailable
    - Extracts series number from filename patterns (Book 1, Vol 1, 01-, etc.)
    - Extracts book titles from filenames (e.g., "Willful Child - 01 - Willful Child.m4b" → "Willful Child")
    - Splits multi-book directories into separate database entries during processing
    - Preserves series information and relationships
    - Each book gets proper series number and title from metadata
    - Extracts embedded cover images from individual M4B files (takes priority over external sources)
    - Extracts additional metadata (narrator, year, publisher) from M4B file tags
    - Uses existing AIBookProcessor::extractFileTags() method for metadata extraction
    - Includes extensive debug output to troubleshoot detection issues
    - Added comprehensive unit tests covering all detection and splitting scenarios
- Extended `cover:check` command to validate and fix book cover images
    - Options:
        - `--attempt-audible` to fetch missing covers from Audible using `AudibleService`
        - `--dry-run` to preview changes without modifying files or database
        - `--limit[=N]` to process only the first N books (0 means no limit)
    - Behavior:
        - Tries to find a valid local cover image in the book's directory first
        - If none found and `--attempt-audible` is provided, searches Audible using book title and author
        - Downloads cover via `ExternalCoverService` and saves it to the book directory on the `books` disk
        - Updates `cover_image` and clears `needs_review` flags on success; appends review reason when unresolved
    - Tests: feature tests added for dry-run, limit, and Audible fetch paths

### Changed

- Authors and Series endpoints now exclude `needs_review` books by default
    - `/api/v1/authors` and `/api/v1/series` filter out books flagged as `needs_review` unless explicitly included
    - Counts (e.g., `book_count`) now respect the `needs_review` filter to avoid inflated totals
    - Sorting by `book_count` uses the filtered count to ensure correct order
- `/api/v1/me` endpoint now explicitly returns only the authenticated user's `name` and `email` via `UserApiController@me`
    - Route wired to controller method; no longer aliases full user object
    - Feature and unit tests added to validate response shape and authentication behavior
- Badge icon fields standardized across schema, models, seeders, and API
    - Store a single-character emoji in `icon`
    - Store SVG URI in `image_url` (e.g., `/images/badges/{key}.svg`)
    - Deprecated fields `emoji_icon` and `icon_url` migrated and removed
    - API responses now include both `icon` and `image_url` for badges
- Authentication documentation updated to reflect Laravel Sanctum Bearer tokens instead of Firebase JWT
    - Updated root `README.md`
    - Updated `docs/api/README.md` and `docs/api/authentication.md`
- User role names aligned across docs and middleware: `standard`, `admin`, `superadmin`
- Archived MongoService for application runtime; it is now migration-only
    - `DocumentStoreServiceProvider` always binds `MySqlService` at runtime (even if `DOCUMENT_STORE_DRIVER=mongodb`)
    - Added deprecation docblock to `App\\Services\\MongoService`
- Archived FirestoreService (moved to app/Services/Legacy) as it's no longer used
- Updated service providers to remove FirestoreService registration
- Added database safety check in TestCase to prevent tests from wiping production MySQL database
- Created PersistentDatabaseTestCase for tests that need persistent data

### Added

- AI-assisted suggestions for reconciling book directories
    - Extended Artisan command `books:list-missing-directories` with `--ai-suggest` and `--ai-output`
    - Compares DB-referenced missing directories to on-disk unreferenced audio directories
    - Produces suggested mappings with confidence and reason via the configured AI provider
    - Suggestions appear under `ai_suggestions` (JSON) or as a `# AI suggestions` section (TXT)
- Public helper `AIBookProcessor::complete()` to allow generic prompt completion using the configured model/provider
- Feature test `ListMissingBookDirectoriesAiTest` validating AI suggestion integration with a mocked processor

### Added

- Support for `includeNeedsReview` (also `include_needs_review`) query flag on Authors and Series endpoints
    - When set to a truthy value, responses include books and entities otherwise excluded due to `needs_review`
    - Added feature tests to verify default exclusion and override behavior for both endpoints
- Artisan command: `php artisan books:list-missing-directories` to list book `directory_path` values that don't exist on disk
    - Options: `--disk=books` to select storage disk, `--format=txt|json` (default txt), `--output=path` to write to a file
    - Produces a stable, unique, sorted list; JSON output uses unescaped slashes for readability
    - Feature tests added covering text output and JSON output
- Artisan command: `php artisan badges:generate-icons` to generate per-badge SVG placeholders
    - Writes files to `public/images/badges/{key}.svg`
    - Use `--force` to overwrite existing files
- Artisan command `books:mark-invalid-directories` to mark books with missing/invalid `directory_path` as `needs_review` and append reason `missing_directory`. Supports `--disk`, `--limit`, and `--dry-run`.
- Reading Progress & Statistics requirements documentation
    - Added `docs/requirements/reading-progress-and-stats.md`
    - Linked from root `README.md` and `docs/README.md`
    - Expanded recommended metrics to collect and insights to return
    - Sets API and schema requirements for cross-device progress sync and statistics
- Fix Series Starting With Number command (`php artisan series:fix-number-prefix`) for correcting series names
    - Identifies series entries whose names start with a number
    - Reparses directory paths to determine the correct series name
    - Supports interactive mode for user confirmation when needed
    - Supports dry-run mode for safe testing
    - Handles renaming series or moving books to existing series with correct name
- API Service Client command (`php artisan api:client`) for making authenticated API calls
    - Support for both full URLs and relative URIs
- Fix Remote Images command (`php artisan books:fix-remote-images`) for downloading remote cover images
    - Downloads remote cover images to book directories and updates database URLs
    - Supports dry-run mode and limiting number of books to process
    - User impersonation with fallback to first admin user
    - Support for all HTTP methods (GET, POST, PUT, PATCH, DELETE)
    - JSON data support for POST/PUT/PATCH requests
    - Colored JSON output with syntax highlighting
    - Comprehensive error handling and validation
    - Full test coverage with 11 test cases
- Enhanced database backup and restore scripts
    - Backup script now includes field names (`--complete-insert`) for schema compatibility
    - Backup script uses single-row inserts (`--extended-insert=FALSE`) for better readability
    - Restore script automatically skips confirmation if both `users` and `books` tables are empty
    - Improved error handling for missing tables during restore checks
    - Full test coverage with 14 test cases for script validation
- MongoDB to MySQL migration for series data with pivot table support
    - Added `series_number` field to `book_series` pivot table
    - Updated `Book` and `Series` models to use `BelongsToMany` relationship
    - Enhanced `MigrateMongoToMysql` command to handle series relationships
- MongoDB Atlas Search autocomplete integration for series (fuzzy, prefix, $search aggregation)
- New API endpoint: `/api/v1/series/autocomplete` via `BookApiController@autocompleteSeries`
- Service method: `MongoService::autocompleteSeries`
- Interface update: `DocumentStoreServiceInterface::autocompleteSeries`
- Tests: `BookApiAutocompleteSeriesTest` (feature), interface mocks updated
- Import feature now skips directories without files matching allowed extensions
    - Updated ImportFileController to filter directories during listing
    - Added comprehensive tests to verify directory filtering behavior
    - Improved import experience by showing only relevant directories
- Unified external cover image integration
    - Added `ExternalCoverService` for handling Audible and Google Books cover images
    - Integrated external cover images into the "Select Cover Image" UI block
    - Auto-select external cover image radio buttons after autofill
    - Implemented error handling for external cover image downloads
    - Added validation to prevent form submission with invalid external cover images
    - Ensured a cover image radio button is always selected if any image is available

### Fixed

- Book updates now persist narrator, series, and published year reliably
    - `BookController@update` normalizes plural and snake_case input keys pre-validation
    - `MongoService@updateBook` normalizes payload: plural→singular, snake_case→camelCase, trims/filters arrays, maps legacy series `name`→`seriesName`
    - Added feature tests covering narrator array trimming, series normalization, and persistence
- Fixed API 'recent' books query to correctly return books ordered by creation date
    - Updated MySqlService to handle 'recent' keyword properly in date_added filter
    - Ensured consistent ordering by created_at in descending order
    - Verified alignment between API results and direct database queries
- Fixed cover image URLs in API responses to use the request's hostname and protocol
    - Updated BookApiController to use request's scheme and host for cover URLs
    - Enhanced ApiServiceClient command to preserve hostname information in internal requests
    - Added proper server parameter handling for request forwarding
    - Ensured cover URLs match the original request's domain (e.g., example.com vs localhost)
- Updated API to return series data as an array of objects with name and series number
    - Modified BookApiController to format series data consistently
    - Added formatSeriesData method to handle both direct and relationship-based series data
    - Improved handling of many-to-many series relationships with pivot data
- Fixed 401 Unauthorized error for series autocomplete in admin book form
    - Added admin-accessible endpoint `/admin/series-autocomplete` in BookController
    - Updated JS to use the correct endpoint for series autocomplete
    - Ensured proper normalization of series data using 'seriesName' field
    - Added comprehensive tests for the admin series autocomplete endpoint
- Fixed import file browser JavaScript initialization issues
- Added proper error handling for AJAX requests in import file browser
- Improved DOM element selection for import file browser containers
- Enhanced logging for import file browser initialization and AJAX calls
- Fixed missing routes for import file browser API endpoints
- Improved route definitions for import file browser to ensure proper access
- Added consistent URL variable usage in JavaScript for better maintainability
- Fixed Audible cover download in book update functionality
    - Fixed tests to properly verify cover image storage
    - Added test fixture image for cover testing
    - Ensured proper file extension handling for downloaded covers
- Fixed Audible cover download in book edit form to properly save cover images to book directory
- Added UI feedback during book form submission (spinner and disabled button)
- Improved error handling for Audible cover image downloads with proper logging
- Fixed issue with select button remaining disabled when selecting directories with audio files
- Improved directory listing with direct event attachment to list items
- Enhanced ImportFileController with better logging and error handling
- Improved user-facing error messages for permission issues in ImportFileController
- Added detailed error reporting with specific HTTP status codes for different error types
- Implemented comprehensive permission checking for file and directory operations
- Added informative error details for common file system issues (not found, permission denied, etc.)
- Added robust error handling for getID3 library availability and failures
- Improved parameter validation in ImportFileController extract endpoint
- Enhanced exception handling with detailed stack trace logging
- Added graceful fallback for audio metadata extraction when getID3 fails
- Implemented better error categorization (permission, disk space, library issues)
- Added URL-based navigation to preserve browse location between page loads
- Added support for query string parameters to select initial root and path
- Implemented directory metadata extraction for improved import experience
- Added support for selecting directories containing audio files
- Enhanced metadata extraction from audio files with support for multiple tag formats (ID3v1, ID3v2, QuickTime)
- Improved parsing of title, author, series, narrator, and other metadata from audio files
- Added cover image extraction from audio file picture/APIC tags
- Enhanced series detection from artist parentheses (e.g., "Author Name (Series Name)")
- Improved series number extraction from album prefixes (e.g., "00.1 The Mad Lancers")
- Added robust tag normalization for consistent metadata extraction across different file formats

### Changed

- The `series` field for books is now always stored and processed as an array of objects with `seriesName` and `number` keys.
- All backend, frontend, API, and tests updated to use the canonical format.
- Legacy formats (string, key-value, separate objects) are no longer accepted or produced.
- Documentation and tests updated to reflect this normalization.

### Migration

- If you have existing data in legacy formats, you must migrate it to the new format:
    ```json
    "series": [
      { "seriesName": "Buryoku", "number": "9" }
    ]
    ```

### Added

- Implemented complete import-from-file/audio feature for book management
    - Added backend processing in BookController with new processImport method
    - Enhanced frontend JavaScript for import file browser integration
    - Added metadata extraction and normalization from audio files
    - Implemented cover image import from URLs
    - Added comprehensive unit tests for import functionality
    - Created detailed documentation for the import-from-file feature
- Created unified search endpoint for all book APIs (Audible, Google Books) with source parameter
- Integrated Audible audiobook metadata autofill support alongside Google Books
- Added new backend API endpoint in BookController for Audible searches
- Extended frontend autofill modal to support multiple sources (Google Books, Audible)
- Added support for Audible-specific fields like narrators and Audible ID
- Added narrator autocomplete functionality for book form
- Added comprehensive tests for narrator autocomplete functionality
- Enhanced Audible search response to include missing fields (authors, coverImageUrl, category)
- Updated frontend JavaScript to use the unified search endpoint for book autofill
- Removed unused book source options from autofill modal
- Added tests for Audible search response format and author filtering functionality

### Fixed

- Fixed book autofill author query to properly include author in search requests
    - Modified AudibleService to include author in search options instead of combining with title
    - Enhanced Google Books search to properly format author and title parameters with quotes
    - Google Books search now post-filters results by author for accuracy
    - Added detailed debug logging for search parameters in BookController
    - Added comprehensive unit tests to verify author parameter handling
- Fixed missing title field in Audible search results
    - Added title extraction in the AudibleService transform method
- Changed: narrators are now returned as 'narrators' (not 'narratorList') in AudibleService responses for consistency
- Fixed: coverImageUrl is now always returned as 'coverImageUrl' (not 'audibleCoverImageUrl') in AudibleService responses
- Enhanced MongoDB BSONArray normalization in MongoService to recursively convert all MongoDB BSON types to PHP arrays
- Fixed MongoDB BSONArray conversion issues in all MongoService methods that return book data
- Properly handled nested BSON objects in MongoDB query results to prevent type conversion errors
- Updated MongoDB\BSON\Regex usage with fully qualified namespace to fix lint errors
- Removed orphaned `$container` logic from autofill modal JS, fixed ReferenceError
- Ensured all AJAX autofill logic is inside the correct event handler
- Added Jest test for autofill modal UI logic (`tests/js/autofillModal.test.js`)
- All JS now syntax checked, linted, and tested
- Fixed JavaScript structure in form.blade.php to properly handle narrator rows for Audible autofill
- Fixed authentication in Audible feature tests by using DocumentstoreUser instead of User model
- Added proper initialization of narrator input fields in autofill modal
- Ensured consistent handling of narrator data between Google Books and Audible sources
- Fixed Mockery mock setup in PHPUnit feature tests to use proper class string references
- Fixed middleware reference in tests to use CheckAdminRole instead of AdminMiddleware
- Fixed Blade template lint errors by using @push('scripts') instead of @section('scripts')
- Added IDE type hint support for MongoDB\BSON\Regex class to fix lint warnings
- Added PHPDoc annotations to improve static analysis compatibility
- Restructured Blade template script injection using @push directive to fix decorator and expression lint errors
- Fixed Audible API mock expectations in tests to match actual controller implementation
- Fixed Audible search to properly handle author filtering by implementing a two-step search approach
- Kept Audible ID field as 'id' instead of 'audibleId' for consistency
- Used 'audibleAuthors' field for author values in Audible response
- Used 'genre' field for category values in Audible response
- Renamed 'coverImageUrl' to 'audibleCoverImageUrl' for Audible responses
- Converted Audible publisher field to array format to match Google Books response structure
- Ensured all Audible response keys are in camelCase for consistent frontend integration
- Fixed audio metadata extraction tests by properly overriding extractFileMetadata method in anonymous subclasses
- Improved test reliability by avoiding real getID3 analysis calls in unit tests
- Enhanced test coverage for series extraction from artist parentheses and album prefixes
- Added robust tests for cover image extraction from audio file picture tags
