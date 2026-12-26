# Untestable Regressions

These are known areas where automated tests **cannot** detect regressions because they require
real external services, real audio/image files, a real browser, or real filesystem state.

**Before making any change, cross-reference it against this list.**
- If your change **touches** an area below → think extra hard about the implications and call
  out the untestable risk explicitly to the user.
- If your change **introduces a new untestable area** → add it here in the same PR/commit.

---

## 1. External API Integrations

Changes to request structure, headers, parsing, or error handling for any of these services
cannot be verified by the test suite — only by live calls.

| Service | Files | What breaks silently |
|---------|-------|----------------------|
| **Anthropic Claude API** | `app/Services/AI/Providers/ClaudeProvider.php` | Prompt format, schema-mode output, token cost calculations. `describeImage()`/`callAPIWithImage()` (used by `EmbedBookJob` to caption book covers for the recommendation embedding pipeline) sends a vision-content-block request whose exact accepted shape (base64 image + text block ordering, media_type values) can only be confirmed against the real Anthropic API. |
| **AI tool filesystem prompt** | `app/Services/AI/AIToolService.php` | Tests confirm the configured book path appears in the prompt, but only a real model response can show whether the model uses that path correctly for tool calls. |
| **AI-generated SQL dialect** | `app/Services/AIQueryService.php` | Tests inspect SQLite, PostgreSQL, and SQL Server example syntax, but only real model responses and database executions can show whether generated queries follow the configured SQL driver. |
| **OpenAI Whisper (transcription)** | `app/Services/AI/Providers/OpenAIProvider.php` `transcribe()` | Requires real audio; mock cannot verify transcription accuracy |
| **Whisper sidecar (text-sync transcription)** | `app/Services/Transcription/WhisperTranscriptionService.php`, `docker-compose.yml` `whisper` service (`--profile transcription`) | Tests fake `Http` only. Not proven against a real faster-whisper/speaches server: that `POST /v1/audio/transcriptions` accepts `timestamp_granularities[]=word` with `verbose_json` and returns `words[].word/start/end/probability` (a server without `probability` gives `confidence: null`), that `GET /health` is the right liveness probe (it drives the `TRANSCRIPTION`/`TRANSCRIPTION_SERVER_FILES` capability tokens, cached 60 s), that the default model id `Systran/faster-whisper-base.en` is accepted and preloaded by `PRELOAD_MODELS` (newer speaches may need `POST /v1/models/{id}` first), how a reported language name like `english` is mapped (falls back to the request or `.en` model), timeout detection by the `cURL error 28` message, real latency of a 30 s clip on CPU against the 30 s timeout, and word-time accuracy for audiobook narration. Manually verify: start the profile, confirm both capability tokens appear, transcribe a known 30 s range and compare word times with the audio. |
| **OpenAI Chat / GPT** | `app/Services/AI/Providers/OpenAIProvider.php` | Structured JSON schema responses. `describeImage()`/`callAPIWithImage()` sends a Chat Completions vision request (`image_url` with a `data:` URI) whose real-API acceptance can't be proven by mocks. |
| **Google Gemini** | `app/Services/AI/Providers/GeminiProvider.php` | Any model-response format changes. `describeImage()`/`callAPIWithImage()` sends `inline_data` with a real cover image's bytes; only a mocked HTTP response is exercised by tests, not the real Gemini vision endpoint's actual acceptance/limits (e.g. max image size). |
| **AIBookProcessor prompt (import metadata extraction)** | `app/Services/AIBookProcessor.php` `buildPrompt()`/`extractMetadataFromTranscription()` (separate, older Gemini/Claude/OpenAI caller from the `AI/Providers/*` classes above) | Whether the model actually returns a `tags` field, and whether it reliably infers the "spicy" tag only when warranted (vs. over/under-tagging), can only be judged against real AI responses on real book directories — unit tests only cover `normalizeMetadata()`'s parsing of an already-returned `tags` array, not the model's judgment in producing one. |
| **Google Books API** | `app/Services/GoogleBooksApiService.php` | Search queries, duration-matching tolerance (±15%), result ranking |
| **Hardcover API (GraphQL)** | `app/Services/HardcoverService.php` | Token expiry email flow; GraphQL schema changes |
| **Audible API** | `app/Services/AudibleService.php`, `AudibleApiService.php`, `BookEnrichmentService::searchAudible()` | Search filtering, cover image download, rate-limiting headers; import enrichment's edition choice (skipping GraphicAudio "[Dramatized Adaptation]" results) relies on Audible's real title/publisher strings and ranking |
| **Audnex API** | `app/Services/AudnexApiService.php`, used by `AudibleService::enrichWithAudnex()` | Response schema changes (audnex is an unofficial third-party wrapper around Audible); outage-vs-no-data caching split (only confirmed outcomes are cached — see `getBookByAsin()`); `AUDNEX_ENABLED` kill switch |
| **LibriVox API** | `app/Services/LibriVoxApiService.php` | 24-hour cache TTL logic; chapter metadata structure |
| **AudioBook Bay scraper** | `app/Services/AudiobookBayApiService.php`, `AudiobookBayCategoryScraperService.php` | XPath selectors break if site HTML changes; login/session |
| **Google Custom Image Search** | `app/Services/GoogleImageSearchService.php` | API key scopes, result quality filtering |
| **External cover image fetch** | `app/Services/ExternalCoverService.php` | Binary download, timeout handling, file caching |
| **Book contribution admin email** | `app/Services/BookContributionNotifier.php`, `app/Mail/BookContributionSubmittedMail.php` | Tests verify that each active admin recipient is selected and mailed through Laravel's mail fake, but real SMTP credentials, delivery, spam filtering, and the admin's ability to act on the email must be verified in production. |
| **Embedding provider APIs (OpenAI/Gemini/Voyage/Mistral text embeddings)** | `app/Services/Embeddings/EmbeddingPipeline.php::resolveEmbeddingProvider()`, `NeuronAI\RAG\Embeddings\*` (vendor package) | These call the real embedding endpoint per provider; response shape (vector length matching the configured `dimensions`, rate limits) can only be confirmed live. `EmbedBookJob` treats an embedding-call failure as an uncaught exception (job retry), which is also unverified against real API error responses. `App\Services\Search\SemanticBookSearchService::rankedBookIds()` (used by the opt-in `semantic=true` param on `GET /books`, `GET /books/search`, and the web book-search page's "Smart search" toggle) calls the same `embedText()` + `resolveVectorStore()->similaritySearch()` pair at query time; automated tests mock `EmbeddingPipeline` (same pattern as `AbstractSimilarityStrategy`'s tests), so real provider latency/rate limits and actual nearest-neighbor result quality for a raw query embedding (as opposed to a whole-book embedding) are unverified by the suite. Manually verify: run a real `semantic=true` search against a populated vector store and confirm result ordering looks reasonable. |
| **AI ranking fallback for discovery shelves** | `app/Services/Recommendations/Strategies/AbstractSimilarityStrategy.php::rankWithAi()` | Used by `SimilarToRecentBooksStrategy`/`NewForYouStrategy` when the vector store has no usable data yet: sends a candidate-book catalog to whichever provider is configured via `completeStructured()` and expects a `{"book_ids": [...]}` JSON response. Tests substitute a fake `AIProviderInterface` via the `aiProvider()` extension point (never make a real call), so the real provider's actual willingness/ability to follow this schema instruction is unverified — a bad response is designed to degrade to plain SQL recency order rather than error, but that degradation path itself has only been proven with a fake failure response, not a real malformed one. |

---

## 2. OAuth / Social Authentication

Token verification depends on the current public keys of external providers; keys rotate
without notice and are never present in the test environment.

- **Google OAuth** — `AuthController::googleLogin()` — `Google_Client::verifyIdToken()`
- **Facebook Login** — `AuthController::facebookLogin()` — profile data fetch
- **Apple Sign-In** — `AuthController::appleLogin()` — JWT + rotating Apple signing keys
- **Discord OAuth** — `AuthController::discordLogin()` — token exchange

---

## 3. Real Audio File Processing

- **Book audio duration refresh** (`BookAudioDurationRefresh`, admin saves and `book --update-length`) — tests use mocked durations and temporary files. Real codec support, large-library scan latency, mount availability and file changes during a scan require real audiobook and deployment checks; fingerprints use paths, sizes and modification times, not file contents.
- **`books:rescan-files`** (`app/Console/Commands/RescanBookFiles.php`, `app/Services/BookFileRescan/`) — tests mock `BookAudioDurationRefresh`, `ChapterDetectionService`, `AudioFileAnalyzer` and `AIBookProcessor::extractFileTags`, and use tiny fake files, so they prove selection, skip flags, dry-run, stale-chapter clearing, per-file chapter generation, cover ledger/decisions and exit codes only. Real ffprobe/getID3 results, embedded-picture extraction across containers, the zero-run threshold on real incomplete torrents (3 consecutive zero 256 KiB blocks), run time over NFS (the scan reads every audio byte; `--all` on the whole library is very slow, use `--skip-verify` to avoid that) and the `--review-covers --open` image viewer (`xdg-open`) need a real-library check. Use `--dry-run` on a few books first.
No test fixture can substitute for a real binary audio file when the feature reads codec
metadata or shell-invokes `ffprobe`.

- **`AudioFileAnalyzer`** (`app/Services/AudioFileAnalyzer.php`) — `validateAudioFile()`,
  duration extraction via `ffprobe` + fallback to getID3. Affects all formats: mp3, m4a, m4b,
  m4p, mp4, aac, ogg, oga, wav, flac, wma.
- **Duration matching in Google Books** — `GoogleBooksApiService::searchAndMerge()` —
  the ±15% tolerance check uses the actual audio duration from disk.
- **Embedded ID3 tag / cover art extraction** — import pipeline reads artist, title, and
  embedded cover images directly from audio file headers.
- **Embedded chapter extraction for `librarian.json`** — `ChapterDetectionService` shells out to
  `ffprobe -show_chapters`; fixtures can verify normalization, but only real audiobook files can
  prove chapter availability across container formats and encoders.
- **OpenAI Whisper transcription** — real audio bytes required; mock responses cannot
  validate accuracy or API contract.
- **Server-file transcription clips** (`app/Services/Transcription/AudioClipExtractor.php`) — tests fake
  `Process`, so the real `ffmpeg -ss <start> -t <dur> -i <file> -ac 1 -ar 16000 -f wav` cut is never run.
  Unverified: input-seek accuracy on real M4B/M4A (AAC priming, edit lists, a `moov` at the end) and on VBR MP3
  without a Xing/LAME header, where `-ss` can land hundreds of ms off and every returned word time shifts by that
  much relative to the client's player; `ffprobe` durations used for the 422 range check and the end-of-file clamp
  on the same files; and how long a cut takes deep into a large non-fast-start M4B on slow storage (counted against
  `TRANSCRIPTION_TIMEOUT_SECONDS`). Manually verify with a real multi-hour M4B and a VBR MP3: transcribe a range
  near the end and compare the first word's time with the client's playback position.
- **Uploaded clip header parsing** (`AudioClipInspector`) — unit-tested with synthetic WAV/FLAC headers; real
  client encoders (Android `MediaCodec` FLAC, iOS `AVAudioFile` WAV with `FLLR`/`LIST` chunks) are unverified.

---

## 4. Filesystem-Dependent Features

These features require real directory trees and file contents on disk.

- **`BookFilesystemService`** — `renameItem()`, `listFiles()`, `browseDirectories()` — real
  `rename()` and `scandir()` calls; moving book files to trash.
- **`BookDirectoryParser`** — Symfony Finder scanning real directories for audio files.
- **`BookImportService::lookupOpenAudibleMetadata()`** — expects `books.json` in the real
  OpenAudible directory layout.
  Per-book series for a flat `OpenAudible/books` split (`processMultiBookSplit()`) is unit-tested with a mocked
  parser and synthetic tags only; real `books.json` series fields and real m4b title tags (`(Series, Book N)`)
  can only be verified by importing from a real OpenAudible folder.
  Likewise the per-book embedded cover (`extractEmbeddedPicture()`, real getID3 on real m4b files) and the
  `composer`-tag narrator fallback are only tested with mocked/synthetic data.
- **`CoverImageAnalysisService::isTextOnWhiteCover()`** — reads real image pixels via
  Intervention\Image; cannot determine cover quality from a mock.
- **`ValidateAudioFilesCommand`, `ValidateBookDirectoriesCommand`** — walk real filesystem. The directory validator now aborts before changing records when the storage root is absent, but tests cannot prove that the production mount stays available during a long scan or that every stored relative path matches a real directory.
- **`CacheBookFileChunkHashes`** (`books:cache-file-chunk-hashes`) — walks real book
  directories and reads full file bytes to pre-generate manifest chunk hashes; fake-disk tests
  cannot prove production mount permissions, I/O contention, or hash throughput on real files.
- **`GenerateLibraryJson`, `ListMissingBookDirectories`** — check actual `directory_path` on
  disk.
- **ZIP file upload and validation** — `SkinController::store()` / `ThemeController` — real
  ZIP bytes required.
- **`ApiHealthController::checkStorageVolumes()`** — reads real filesystem state via `is_dir()`,
  `is_readable()`, `disk_free_space()`, `disk_total_space()`. Tests use `/tmp` as a stand-in;
  they cannot verify that the actual production mounts (e.g. `/media/audiobooks/books`) are
  mounted, readable, or have sufficient free space.
- **`BookStorageUnavailableException` handling** (`BookController::edit/update`, `BookFormController`, `BookExportController`) — tests prove the 503 rendering, but not that Flysystem actually throws `UnableToCreateDirectory` for a real unmounted `/media/audiobooks/books` (it depends on the adapter and filesystem permissions); an unmount that surfaces as a different exception would still be a 500.
- **`AppRefreshCommand`** (`app:refresh`) — recursively updates filesystem permissions of all storage/cache directories on disk, runs database migrations, restarts queue workers, resets SAPI/CLI OPcaches, and reloads SAPI `php-fpm` via systemd (`systemctl reload`). Automated tests run in an isolated sandbox where real system privileges, group ownerships, SAPI process state, and systemctl commands are stubbed/skipped, so tests cannot verify SAPI reload or permissions updates in production.
- **Admin badge image upload** (`Admin\BadgeController::storeUploadedImage()`) — writes to
  `storage/app/public/badges` on the `public` disk. Tests use `Storage::fake('public')`, which
  proves the controller logic but not that the real `public/storage` symlink exists, is
  writable by the web server user, or that uploaded files are actually served at the resulting
  `image_url` in production. A missing/broken symlink or permission mismatch on the real
  deployment silently produces badges with broken image links.
- **Adding an uploaded import to the library** — `ImportExecutionService` / `ProcessImportDraftJob` copy a verified
  upload into the book root through `BookImportService::moveFilesToLibrary()`. Tests use small random files on a local
  temp directory with a faked queue, so they cannot show: a real queue worker's write access and file ownership on the
  library mount, large copies over NFS, the disk-space check, real M4B duration/tag/cover reading, or a queue
  `retry_after` shorter than the copy. Verify by hand with one small real upload, then one multi-gigabyte one.
- **Cross-filesystem file copy during import (e.g. NFS mounts)** — `BookImportService::copyFile()`
  uses user-space chunked streams (`fread`/`fwrite`) rather than PHP's native `File::copy()` / `copy()`.
  On Linux NFSv4.2 mounts (such as downloads staged on `/media/lyra_data` moving to `/media/audiobooks` on
  `/media/lyra_data1`), PHP native `copy()` invokes `copy_file_range(2)` to request Server-Side Copy (SSC).
  For large audio files (multi-hundred MB), the Linux kernel delegates SSC to `handle_async_copy()` which hangs
  waiting for completion notifications (`CB_OFFLOAD`), freezing the import indefinitely. Automated tests on local
  temporary filesystems cannot reproduce NFS SSC async copy deadlocks. Verify manually on real NFS cross-mount paths.
  `SourceTrashService` (source cleanup / "Delete source" after a duplicate conflict) has the same hazard: its
  cross-filesystem rename fallback now uses chunked stream copy too (previously `File::copy`/`copyDirectory` hung the
  import after "Removing source directory"). Verify by deleting a duplicate source on `/media/lyra_data` with the
  trash disk on another mount. Also `rename()`: on `EXDEV` PHP silently falls back to the same hanging native copy, so `SourceTrashService::renamePath()` only renames within one device (tests fake the device check; the real cross-mount hang needs the manual check above, with a ~1 GB file). `App\Support\CrossDeviceFile` (used by the admin import-file moves, collection import, trash moves, `MoveBookDirectory`, series merges and directory splits) is tested across a real second device (`/dev/shm`), but not across real NFS mounts; verify by moving a ~1 GB file from the download mount into the library through the admin Import Files screen.

---

- **OpenAPI spec vs real responses** (`docs/openapi.json`) — `OpenApiIntegrityTest` and `OpenApiClientContractTest` prove structure, auth, path parameters and the real responses of the client's auth/user endpoints. The request bodies, query parameters and status codes of the other ~250 operations were derived from controller source by static analysis, and their response *bodies* are not checked against the schemas at runtime; endpoints whose success path needs external services (Google/Apple/Discord/Facebook sign-in, email delivery, the skin/theme gallery proxy, imports.v1 transfers) cannot be exercised, so their documented responses can drift from the code unnoticed.

## 5. Interactive Terminal UI

- **Import edit-menu navigation** (`BookImportService::editMetadataFields`, `ImportUIService`, `HybridUIService`, `PromptsUIService`) — tests exercise default selection and prompt key events, but raw terminal input and screen rendering need a real TTY check in each UI mode. Verify next-field highlighting after editing and Left/Right jumps to the first/last menu entries.

The import command uses raw TTY operations that cannot be driven by PHPUnit.

- **`ImportUIService`** (`app/Services/ImportUIService.php`) — `readLineWithPrompt()`,
  cursor positioning, ANSI control codes, STDIN reading.
- **`ImportBooksFromDownloads` command** — the entire interactive review loop, field editing,
  confidence prompts, cover selection menu.
- Any change to callback signatures in `processAudiobook()` (25+ callbacks) may silently
  break the interactive flow.
- **Review-time Accept directory-conflict resolution** — `BookImportService::resolveReviewDirectoryConflict()`,
  invoked from `attemptAcceptFromReview()` when `directoryPathHasRealConflict()` finds the
  proposed target directory already has real content. Previously Accept just blocked with a
  warning telling the user to fix the path manually via the edit menu; it now shows an
  interactive menu (replace/rename existing/rename new/merge/cancel, reusing
  `resolveDirectoryConflictChoice()` — the same logic `handleDirectoryConflict()` uses at
  move time), a narrator-suffix quick option when a narrator is set, and lets the user play
  both copies via `playAudioFiles()` (mpv/mplayer) or list their contents
  (`listDirectoryContents()`) before deciding. The select loop and its wiring into
  `attemptAcceptFromReview()` are unit-tested (`BookImportServiceReviewDirectoryConflictTest`),
  but actually reaching and driving this menu from a live `book:import` run cannot be — verify
  manually: get Accept blocked by a directory conflict, confirm all the listed options work,
  and confirm the narrator option only appears when a narrator is set. Also verify a real
  library path reached through a symlink to the book root accepts as an in-place import
  without showing this menu or moving audio files.
- **`ReviewProgressionFantasyDuplicates` command** (`app/Console/Commands/ReviewProgressionFantasyDuplicates.php`)
  — interactive menu driven by `$this->ask()`, and shells out to the external `mplayer` binary
  via `passthru()` to play audio for manual A/B comparison. Neither the TTY menu loop nor the
  mplayer playback can be exercised by PHPUnit; only the pure duplicate-pair-finding logic
  (`findDuplicatePairs()`/`findBookOccupyingSlot()`) is realistically testable in isolation.
- **`BookImportService::playAudioFiles()`** (`app/Services/BookImportService.php`) — shells out
  to `mpv` (preferred) or `mplayer` via `passthru()` from the main import duplicate-conflict
  screens (`selectDuplicateAction()`'s `p`/`e` options), used to A/B-compare source vs. existing
  audio for narrator/quality judgment. `resolveAudioPlayerBinary()`'s `command -v` check and the
  empty-file-list branch are unit tested; actual playback, terminal takeover, and `q`-to-quit
  behavior cannot be — verify manually with both mpv and mplayer installed and neither installed.
- **`ImportUIService::resize()`** (`app/Services/ImportUIService.php`) and the `SIGWINCH` handler
  in `ImportBooksFromDownloads::setupSignalHandlers()` — redraws the import TUI at a new size
  when the terminal window is resized mid-import. `pcntl_signal(SIGWINCH, ...)` cannot be
  triggered from PHPUnit (no real TTY/signal delivery in the test runner); only the deterministic
  plain-mode width/height update is unit tested. Verify manually by resizing a real terminal
  while `book:import` is running.
- **Genre typeahead selector** — `ImportUIService::selectFilteredWithArrowKeys()` (raw-TTY
  arrow-key + type-to-filter loop, used in `--ui=ncurses` mode) and
  `HybridUIService::selectFiltered()` / `App\Services\ScrollableSearchPrompt` (Laravel Prompts
  `SearchPrompt`-based, used in the default `--ui=hybrid` mode) cannot be driven by PHPUnit since
  `terminalSupportsArrowInput()` is forced false under `app()->environment('testing')`. Only the
  filtering/sorting algorithm (`App\Support\TypeaheadFilter`) and the non-arrow fallback loop
  (`ImportUIService::selectFilteredFallback()`) are unit tested. Verify manually in a real
  terminal: typing should narrow the Genre list (earliest match first), Backspace should widen it
  again, and Enter/arrow-key navigation should still pick the highlighted genre. Escape should
  back out of just that selection (empty-string return, not the `'q'` quit sentinel — the caller
  falls back to the field's current/default value) without exiting the whole import, in both
  `--ui=ncurses` and the default `--ui=hybrid` mode — verify manually since raw ESC-key handling
  and `Laravel\Prompts\SearchPrompt`'s internal loop can't be driven by PHPUnit either.
- **Menus whose option keys start at `'0'`** (e.g. "Use an existing series location instead?") —
  Laravel Prompts returns the selected *label* for list-shaped options and the key otherwise;
  `App\Support\PromptSelection::keyFor()` maps it back in `HybridUIService` and `PromptsUIService`.
  Tests drive the prompts with `Prompt::fake()`, but `HybridUIService::select()` itself needs a
  real terminal: verify in `book:import` that choosing option 2 of the series-location menu
  changes the Directory shown.
- **Text field editing (Title, Directory Path, etc.)** — `ImportUIService::readLineWithEditableDefault()`
  (raw-TTY line editor, `--ui=ncurses`) and `HybridUIService::ask()` / `App\Services\ScrollableTextPrompt`
  (Laravel Prompts `TextPrompt`-based, default `--ui=hybrid` mode) have the same
  PHPUnit-can't-drive-a-raw-TTY limitation as the genre selector above. Verify manually: typing
  should edit the prefilled default text, Enter should submit whatever's currently in the field,
  and Escape should discard any edits and leave the field's original value untouched (not blank
  it out, and not quit the import).
- **Real-time file copy progress bar during import** (`BookImportService::createCopyProgressCallback`, `ImportUIService::drawProgress`, `ImportUIService::logMessage`) — unit tests verify in-place log replacement, progress string formatting, and plain-mode carriage return output, but real-time screen redraws and cursor positioning in the TUI alternate buffer (`--ui=hybrid`, `--ui=ncurses`) and unbuffered ANSI carriage returns in plain mode (`--ui=plain`) require visual confirmation in a real terminal while transferring large multi-hundred-MB audiobook files.
- **Visual metadata lookup progress bar and pipelined background preloading during copy** (`ImportUIService::updateLookupProgress`, `BookImportService::lookupBookMetadata`, `ImportBooksFromDownloads::handleCopyStart`, `LookupBookMetadata`) — unit tests verify stage weight calculation (10% tags, 55% AI, 80% enrichment, 90% duplicates, 100% finalizing), progress rendering in TUI and plain mode, and background process hand-off starting at partial percentages (>0%). However, live external network latency (Gemini and Audible APIs), asynchronous process scheduling concurrently with chunked filesystem stream copying, and raw terminal redraws require interactive verification with multiple real audiobook downloads.
- **Box-set series numbers** (`SeriesNumbers::detectInText`, `BookImportService::applyBoxSetNumbers`, `ImportUIService` current-book header `#1-3`) — detection is unit tested on representative names only; real download folder naming varies endlessly (`Omnibus`, `Box Set`, `Collection`, `Bundle` with no numbers cannot be detected and need a manual series number in review). The TUI header suffix and a real box set going through review, move and a library rescan need a live check: import one `Books 1-3` folder, confirm `01-03 Title` in review, on disk and in the book's series list.
- **Bounded getID3 reads** (`App\Support\BoundedGetId3`, used by `AIBookProcessor::extractFileTags`, `AudioFileAnalyzer`, `BookImportService`) — tests only prove the memory cap is set and an MP3 ID3 tag still parses. Whether tags, cover, duration and chapters stay identical for real `.m4b` containers (moov at the end, chapter text tracks stored in `mdat`, multi-GB files) can only be checked on real audiobooks: it was compared against default getID3 on four OpenAudible `.m4b` files only. Verify new container types with a before/after comparison.
- **Import lookup prefetch worker and cache** (`ImportBooksFromDownloads::startLookupPrefetch`/`applyCachedLookup`/`waitForPrefetchedLookup`, `PrefetchImportLookups`, `ImportLookupCacheService`) — tests use mocked runners, an in-memory SQLite database and fake processes. Not covered: the real detached `book:prefetch-lookups` process (start-up, `posix_kill` liveness of owner PIDs, being stopped on exit/Ctrl+C or when the import is killed), concurrent claims from two real processes on MySQL, real Gemini/Audible latency during a long batch (and API cost of looking up books you later skip), very large rows (embedded cover bytes in `result` vs MySQL `max_allowed_packet`), and the in-place "Gathering data" bar while waiting on the worker in a real terminal. Verify manually: import 3+ real books, confirm book 2 shows prefetched data or the worker's progress, kill the import mid-batch and re-run (pending/running rows are released, finished ones reused), and run `--prefetch-show`/`--prefetch-clear`.
- **Background `book:lookup` hand-off of enrichment and embedded cover** — the encode/decode of binary cover bytes is unit tested, but real Audible/Google enrichment from the child process and a real m4b's embedded picture reaching the review screen need a live check: import 2+ books and confirm the second shows enrichment results and a cover.
- **Ebook filing and pending-download JSON registration** (`EbookImportService`, `AbbImportJsonService`, `ebooks:import`, `abb:register-json`, and their hooks at the start/end of `ImportBooksFromDownloads::handle()`) — tests use synthetic temp trees. Not covered: matching quality against a real library (fuzzy author/title thresholds), real ebook file naming from the chosen source, moves across NFS mounts, and the real JSON files a browser extension writes. Verify manually: run `ebooks:import --dry-run` against the real folders and review the previews before the first live run; confirm a registered JSON's metadata reaches the matching download during `book:import`.
- **Ctrl-C during blocking syscalls or raw-TTY character reads** — `readLineWithEditableDefault()`, `selectWithArrowKeys()`,
  and `selectFilteredWithArrowKeys()` in `ImportUIService.php` all read one raw character at a time
  from `/dev/tty` while `setupSignalHandlers()` (`ImportBooksFromDownloads.php`) has `pcntl_signal(SIGINT, ..., false)`
  and `pcntl_signal(SIGTERM, ..., false)` handlers registered via `pcntl_async_signals(true)`.
  Without setting `restart_syscalls = false` in `pcntl_signal()`, glibc's `SA_RESTART` flag auto-resumes interrupted
  blocking system calls (such as `read()` or kernel file offload calls) before PHP's async dispatch gets control to run
  the handler, causing Ctrl-C to appear completely ignored (reproduced live during TTY prompt reads and during NFS file copies).
  Signal handlers must maintain `restart_syscalls = false`, and raw TTY reads must use `ImportUIService::readCharInterruptible()`.
  This cannot be driven by PHPUnit — verify manually by starting `book:import` and pressing Ctrl-C during prompts and file transfers.
- **Automatic cover-source selection appears frozen in `--ui=hybrid`** — `handleCoverSelection()`
  (`BookImportService.php`) automatically prompts via `selectCoverWithPreview()` /
  `selectWithArrowKeys()` whenever a book has more than one cover source (e.g. an embedded cover
  *and* a standalone `cover.jpg` next to the audio file — reproduced live with exactly that layout).
  That prompt is a raw-TTY method, not a Laravel Prompts one: it populates `$this->promptLines`
  directly and depends on `drawPrompt()` to draw it. `HybridUIService::drawPrompt()` used to be an
  unconditional no-op (correct for `ask()`/`select()`/`selectFiltered()`/`confirm()`, which render
  via Laravel Prompts and never touch `$this->promptLines` — but wrong for this one raw-TTY caller):
  the menu was computed and the loop correctly sat waiting for input, but nothing was ever drawn, so
  the very first prompt for any such book looked identical to a genuine hang — confirmed live via a
  captured PHP call stack showing `HybridUIService` inside `selectWithArrowKeys()`. Fixed by having
  `HybridUIService::drawPrompt()` fall back to `parent::drawPrompt()` whenever `$this->promptLines`
  is non-empty. Covered by `HybridUIServiceDrawPromptTest` at the `drawPrompt()`/`Screen` level, but
  the end-to-end "does the actual cover-picker prompt appear and work in a real terminal" behavior
  can't be driven by PHPUnit — verify manually with a book whose directory has both an embedded
  cover and a standalone `cover.*`/`folder.*` file.

## 6. Browser / JavaScript UI

- **Book edit series numbers** (`resources/views/admin/books/partials/form_content.blade.php`) — rendering and editing non-numeric series labels needs a real-browser check, including save and reload.

- **Admin navigation dropdown** (`resources/views/layouts/app.blade.php`) — rendered links and access visibility are tested, but dropdown interaction and responsive layout require a real browser check.

- **Livewire / Pulse dashboard** (`resources/views/vendor/pulse/dashboard.blade.php`) — Livewire upgrades need a real-browser check of Pulse dashboard loading and interactions; automated tests do not exercise the real browser runtime.

- **Book list review badge** (`resources/views/books/index.blade.php`) — rendered output is tested, but badge visibility and layout in grid, compact, and list views, and the list action buttons remaining on one line, require a real browser check.

- **System tag browsing and bulk selection** (`resources/views/tags/index.blade.php`) — real browser layout, select-all behavior, and navigation at small screen sizes require manual verification. Bulk changes apply only to selected books on the current page; verify selection and the resulting tags in a browser.

These features require a live browser with DOM and event-loop; Jest tests cover logic but not
rendering or real user interactions.

- **Book search form on /books** (`resources/js/books/search-form.js`) — Jest covers the response
  mapping, keyboard-vs-click detection and Enter on selects/checkboxes, but not real jQuery UI:
  that the suggestion menu shows names, that Enter on a highlighted suggestion fills the field and
  submits (relies on jQuery UI passing the keydown as the select event's `originalEvent`), and that
  a click only fills it. Suggestions only load for users with `manage-books` (the autocomplete
  endpoints require it). Verify in a browser after jQuery UI upgrades.

- **Adminer SQL driver login** (`app/Http/Controllers/Admin/AdminerController.php`,
  `resources/adminer/adminer-custom-class.php`) — connection defaults can be unit tested, but
  the embedded Adminer login and database browsing require a live browser and database for each
  driver.
- **Cover image selection UI** (`resources/js/admin/books/form-cover.js`) —
  `ensureCoverImageSelected()`, radio button handlers, `syncCornerPreview()`.
- **Import file browser** (`resources/js/admin/books/import_file.js`) — AJAX directory tree,
  file selection, preview rendering.
- **Directory browser widget** (`resources/js/admin/books/directory-browser.js`) — real-time
  list updates.
- **Book form autocomplete** (`resources/js/admin/books/form-autocomplete.js`) — author /
  narrator / series autocomplete dropdowns.
- **Book form initialization** (`resources/js/admin/books/init-book-form.js`) — jQuery DOM
  wiring on page load.
- **Related books modal** (`resources/js/admin/books/related-books-modal.js`) — Bootstrap modal
  open/close, AJAX-loaded book list rendering; only the backend `relatedBooksAjax` JSON endpoint
  is covered by Feature tests.
- **Save button spinner** (`resources/js/admin/books/save-button-spinner.js`) — depends on script
  load order relative to `directory-conflict.js` (registers its `submit` handler after it, so
  `e.isDefaultPrevented()` correctly reflects an in-progress async directory-conflict check); a
  reordering of the `@vite([...])` list in `form_support_modals.blade.php` or `vite.config.js`
  could silently break this without any test catching it.
- **Admin login QR modal** (`resources/js/admin/users/login-qr.js`) — Bootstrap modal
  open, AJAX fetch of a fresh login OTP, and `qrcode` canvas rendering (reusing
  `renderAppConnectQr()` from `resources/js/app-connect-qr.js`); only the backend
  `generateLoginQr` JSON response and its `/auth/otp/verify` redemption are covered by
  feature tests, not that a phone camera can actually scan the rendered canvas. The QR
  payload now also carries the username and the plaintext 6-digit code as query
  parameters for the Librarian app's connect-screen scanner — whether the browser →
  magic landing → `ablibrarian://` handoff still completes with those extra parameters
  on real device browsers, and whether long self-hosted URLs stay scannable (QR density),
  can only be proven on real hardware. The QR is a short-lived bearer credential: anyone
  who photographs or screenshots it before its first use/sign-out can take over the
  account, so the modal's "treat like a password" note must never be removed.
- **Inline cover preview during import** — the cover candidate list with inline `<img>` tags
  rendered in the terminal; verifying display requires a human.
- **Skin designer rendering parity** (`public/js/skin-designer.js` `SkinRenderer.renderElement()`)
  — must stay in sync with the Android client's renderer (`ElementRenderers.kt`, separate repo
  `audiobook-librarian-client`) and `tools/preview_skin.py`, both outside this repo and untouched
  by this repo's test suite. Any new element property (e.g. `foregroundImage`) can silently render
  correctly here but differently — or not at all — on the other two, with no automated check
  across repos. Verify new rendering properties manually in all three places.
- **Skin manifest content passes through unvalidated** — `SkinController::store()` never parses
  `manifest.json` out of the uploaded ZIP; it only validates the multipart upload's top-level
  fields (`name`/`author`/`version`/`file` mime+size) and proxies the raw file to
  `audiobook-librarian-www`, which is the actual source of truth for manifest structure (see the
  class docblock). This applies to the whole schema, not just the new per-element `animations`
  field (engines/triggers/keyframes/`contentAnimation`/`stateBinding`, added to the Android client
  and to `audiobook-librarian-www`'s `SkinValidationService`) — a malformed or malicious manifest
  is only ever caught by www's validation or by the Android client's own `SkinValidator`, never
  here. No PHPUnit test in this repo exercises manifest-shape validation because there is none to
  exercise.

---

- **Localization rendering** (`resources/views/layouts/app.blade.php` `window.APP_I18N`, `resources/js/i18n.js`) — tests prove locale selection, the stored preference and the `t()` helper, but not that a real browser receives the inline `APP_I18N` script on every page, that translated text fits its buttons/layouts, or that right-to-left languages render correctly. Also unverified: the Spanish text is machine-written and needs a native-speaker review; longer Spanish labels may overflow buttons, table headers and the navbar; auto-wrapped strings inside inline `<script>` blocks (`window.__(...)`) and `confirm()` attributes (`Js::from`) are only compile-checked, not exercised in a browser; fragments split around `{{ }}` expressions read awkwardly when translated.

## 7. File Download / Streaming

Real bytes streamed to a client cannot be verified by unit or feature tests.

- **`BookDownloadController::download()`** — 8 MB chunked file streaming. Also reads every file's
  size via `freshFileSize()` (`clearstatcache()` then `filesize()`) instead of a bare
  `Storage::size()`/`filesize()` call. Root-caused a real incident: a client's manifest reported
  a book's `.m4b` at 368,773,186 bytes while the file on disk was a stable, complete 603,039,422
  bytes (unchanged mtime, hours old) — not a live write race, but PHP's per-process stat cache
  serving a size some earlier read in that worker had cached, indefinitely, until the worker
  recycled. The client trusted that manifest size as authoritative, downloaded exactly that many
  bytes, and ended up with a file missing its trailing MP4 `moov` atom. `freshFileSize()`'s
  actual behavior (clearing PHP's real stat cache) is **not** covered by an automated test: an
  earlier unit test tried to reproduce it by growing a real temp file after an initial
  `filesize()` read and asserting the stale-vs-fresh precondition, but whether PHP's stat cache
  actually goes stale for a given path depends on php.ini/OS-level caching behavior that differs
  between environments — the precondition held on the dev machine but failed on CI (fresh read
  both times), making the test flaky in a way that couldn't be fixed without mocking `filesize()`/
  `clearstatcache()` at the PHP-namespace-function level. The test was deleted rather than kept
  as a false safety net. A regression here (e.g. someone replacing `freshFileSize()` with a bare
  `filesize()` call) must be caught by code review, not tests.
- **`BookDownloadController::downloadFile()`** — same `freshFileSize()` fix, for the
  `Content-Length`/Range-header size used by the actual byte-streaming endpoint.
- **`FILE_DELIVERY` (`App\Support\FileDelivery`, `config/file_delivery.php`, `docker/nginx/*.conf`
  `/_protected_books/`, `docs/FILE_DELIVERY.md`)** — with `x-accel-redirect`/`x-sendfile`,
  `downloadFile()` returns an empty response carrying the header and the web server sends the
  bytes. Feature tests check the header and that the default still streams through PHP; they
  cannot check that a web server acts on it. Checked by hand once (2026-11-06) with throwaway
  nginx 1.24 (internal `alias`, percent-encoded path, Range → 206, direct access → 404) and Caddy
  2.11 (`php_fastcgi` + `handle_response` with `{rp.header.X-Accel-Redirect}`); the Docker image's
  nginx only passed `nginx -t`; Apache mod_xsendfile and lighttpd were never tried. A web server
  that ignores the header sends the apps empty files.
- **`BookDownloadController::downloadUrl()`** — same `freshFileSize()` fix, for the per-file
  `size` field in its signed-URL response (unused by the current Android client, which calls
  `download()` for its manifest, but shares the same bug class).
- **`BookDownloadController::queueDownload()`** — multi-file ZIP creation from real book files.
- **`BookDownloadController::remoteDownload()`** — proxy to LibriVox / archive.org CDN.
- **`librivoxManifest()`** — builds download manifest from live CDN URLs (ia800.archive.org).
- **`BookCoverController::cover()`** — serves cover images from disk or proxies remote URLs.
- **`SkinController::download()`, `ThemeController::download()`** — ZIP file streaming.

---

## 8. Email Delivery

Mail is caught by the test fake, but actual SMTP delivery, formatting in real clients,
and OTP arrival timing cannot be verified.

- **OTP email flow** (`EmailOtpController`) — real OTP must arrive in inbox before it expires.
  The web inline-code-entry path (`EmailOtpController::verifyCodeWeb()`) and the admin
  "Send login email" / "Show QR code" actions (`AdminUserController::sendOtp()`,
  `generateLoginQr()`) share this same real-arrival-timing risk — tests can only verify the
  DB record and mail-fake dispatch, not that a real inbox receives it in time.
- **Welcome email app install steps** (`ClientAppInstallOptions`, `emails/auth/welcome.blade.php`) —
  tests check which store/beta links are chosen and that they render, but not that the Google
  Play test-track opt-in and TestFlight links work for a new tester's account, or how the steps
  look in real mail clients.
- **Password reset emails** (`PasswordResetController`).
- **Web-based account deletion** (`ProfileController::destroy()`) — reuses the same
  `AccountDeletionScheduledMail` as the app's API-based deletion flow (`AuthController::
  deleteAccount()`), but is reached via the existing OTP web-login session
  (`EmailOtpController::verifyCodeWeb()`) rather than a bearer token, so it also inherits that
  OTP flow's real-inbox-arrival-timing risk. This is the app-store-required "delete your
  account without the app" path (Amazon/Google Play) — tests cover the scheduling/mail-fake
  dispatch and DB state, but the full "receive OTP email, log in, click delete" journey has
  only been exercised end-to-end for the *existing* login flow it builds on, not this
  specific delete-after-login path, and only manually against a real inbox/SMTP setup can
  confirm the whole chain works for a real user with no app installed.
- **Hardcover token expiry notification** (`HardcoverTokenExpiring` Mailable).
- **Daily favourite book notifications** (`SendDailyFavoriteNotifications` scheduled command).
- **New user registration notification**.

---

## 9. Background Queue Jobs

Jobs dispatched to the queue run outside the HTTP request and cannot be observed by
feature tests without running a real queue worker.

- **`ProcessQueuedImportJob`** — reads real files, calls AI, updates DB.
- **`ImportBookFromDirectoryJob`** — requires the target directory to exist.
- **`CreateImportJobsForDirectory`** — real filesystem scan.
- **`EmbedBookJob`** (`app/Jobs/EmbedBookJob.php`) — reads a real cover image file, calls a real AI vision API for a cover caption and a real embedding-provider API, then writes to the recommendation vector store. Unit tests cover the branching logic (skip-when-unavailable, skip-when-unchanged, force) with mocked `EmbeddingPipeline`/`EmbeddingsProviderInterface`, but real end-to-end behavior — actual vision/embedding API responses, and the vector store write itself under real queue-worker conditions — can't be observed by PHPUnit. This job is dispatched onto a dedicated `embeddings` queue that **must** be run with a single worker (see the `FileVectorStore` note below); nothing in the test suite can verify that the deployed queue configuration actually honors that.
- **`FileVectorStore`'s concurrent-write safety** (`vendor/neuron-core/neuron-ai/src/RAG/VectorStore/FileVectorStore.php`, used by `EmbeddingPipeline::resolveVectorStore()`) — `addDocuments()` appends to its `.store` file via `file_put_contents(..., FILE_APPEND)` with no `flock`/`LOCK_EX`. Unit tests exercise it against a real temp-directory file (not mocked), so single-writer correctness is proven, but interleaved writes from two concurrent `EmbedBookJob` queue workers — the actual risk during a bulk `books:backfill-embeddings` run or a burst of book edits — cannot be simulated by PHPUnit's single-process test runner. Verify manually: run `queue:work --queue=embeddings` with more than one process against a real backfill and confirm the `.store` file isn't corrupted (every line still parses as JSON).
- **`RecomputeRecommendationsJob`** (`app/Jobs/RecomputeRecommendationsJob.php`) — runs `RecommendationEngine::fromConfig()->recompute()` for one user, which in turn (via `SimilarToRecentBooksStrategy`/`NewForYouStrategy`) may do a real `FileVectorStore::similaritySearch()` scan and/or a real AI ranking call. Dispatched onto a dedicated `recommendations` queue on every `BookStatusUpdated` event (via `RefreshRecommendationsListener`) and by the daily `books:refresh-recommendations` sweep; unit tests cover the job/listener/command wiring and `RecommendationEngine`'s orchestration logic with mocked strategies, but real multi-user queue throughput (e.g. a `books:refresh-recommendations` run across a large user base, each doing an O(n) vector scan) has not been — and can't be — load-tested by PHPUnit.

- **Import drafts API (`imports.v1`)** (`ImportDraftController`, `ImportDraftService`, `RequireImportIdempotency`) — the contract is covered by `tests/Feature/Api/Imports/ImportDraftApiTest.php`, but real clients are the separate Kotlin desktop/terminal importer: whether its actual JSON (real scanner output from real audiobook folders, Windows/macOS path spellings, large manifests near `IMPORT_DRAFT_MAX_FILES`) is accepted can only be proven by running that client against a deployed server. Reverse-proxy body-size limits and `IMPORT_DRAFTS_ENABLED`/`import-books` configuration on the live server are also deployment-only.
- **Import book discovery** (`ImportBookDiscovery`, `ImportListing`, `POST /imports/discoveries`) — characterization tests pin `scanForAudiobooks`/`processSpecificPaths` on temp trees and prove the listing version returns the same books, but the rules were never specified: odd real layouts (symlinks followed by the client once each, never in a loop, case-only name differences across filesystems, Windows/macOS path spellings and Unicode normalisation, thousands of entries near `IMPORT_DISCOVERY_MAX_ENTRIES`, hidden files) can only be proven by running the real Kotlin clients against a real library. Flat-archive detection needs album/title tags the client reads, so its split decision depends on real tag readers. The old command's per-book `is_multi_book_part` follow-ups (author-based series-name cleaning after AI) happen later, in interpretation, not in discovery.
- **Import draft interpretation** (`InterpretImportDraftJob`, `ImportObservationInterpreter`, `ImportRecommendationPolicy`) — tests run the job on the sync queue with synthetic observations. Not provable locally: that a production queue worker is running and picks up the job (otherwise drafts stay in `created`/`interpreting`), that the library-profile re-activation inside the worker targets the same database and book root as the request on multi-profile hosts, recommendation quality for real Kotlin tag readers (jaudiotagger key names/values for real MP3/M4B files, multi-disc folders), destination and duplicate checks against the real library tree and database, and the optional online enrichment (`IMPORT_DRAFTS_ENRICHMENT_ENABLED`) against the real Audible/Google Books/Hardcover APIs (rate limits, latency within the job timeout).
- **Import draft resumable uploads** (`ImportTransferService`, `ImportStagingStore`, `imports:purge-staging`) - tests use sqlite `:memory:`, a temp staging directory and 64-byte chunks in-process. Not provable locally: real multi-GB uploads over flaky networks and client/server restarts at chunk boundaries; PHP `post_max_size`/`upload_max_filesize`/`memory_limit` and reverse-proxy body limits (nginx `client_max_body_size`, Cloudflare's 100 MB cap) versus the 16 MiB chunk size, and proxy request buffering to disk; staging-disk exhaustion mid-append (a partial write fails the request but leaves the confirmed offset authoritative); hashing a multi-GB file at completion and in `verify` within PHP-FPM/proxy timeouts (completion hashing runs while the draft row lock is held, blocking other appends to that draft); concurrent PATCH serialization via `lockForUpdate` on MySQL/PostgreSQL (sqlite ignores row locks); and `imports:purge-staging` on multi-profile hosts sharing one staging root (directories whose draft is not in the active database are deliberately left alone, so another profile's cancelled drafts are only purged when the scheduler runs for that profile).
- **Import draft review menus** (`custom_directory` destination, `series_location_N` candidates, `POST /imports/drafts/{id}/enrichment`, `metadata.year`) — tests use temp directories and a mocked enricher. Not provable locally: that a typed folder behaves on the real book root (case-insensitive or Unicode-normalising filesystems, long paths, a folder that exists only as a symlink), that `findAlternateSeriesDirectories` stays fast on a very large library tree (it walks genre/author/series folders on every `PATCH` of a book with a series), and the real Audible/Google Books/Hardcover answers behind the on-demand lookup (rate limits, latency, a different edition of the book).
- **Import draft review and approval** (`ImportDraftReviewService`, `ImportPlanService`) — the approval re-checks target folder occupancy against the book root at approval time, but nothing holds that folder until the (later) import runs, so another import or a manual copy can still occupy it in between; the import phase must re-check. When approval finds the folder occupied, or a no-op PATCH is sent, the draft's destinations are re-derived and the revision bumped (`targets_refreshed`); whether the real Kotlin client reloads the draft on `target_unavailable`/`details.current_revision` and shows the refreshed destinations (including a `null` target default) can only be proven with that client. A folder that flips between occupied and free while the user reviews makes every no-op PATCH bump the revision, which a real client may surface as repeated conflicts. Genre validation uses the live library genre list, so a genre renamed between review and approval is rejected only on a real library. How the real Kotlin review screens round-trip edited metadata (Unicode names, series numbers such as `1.5`, empty descriptions) can only be proven with that client against a deployed server.

---

## 10. Time-Dependent Logic

- **Hardcover API token expiration** — timer-based check + email; requires real time passage
  or a mocked clock wired through the service.
- **LibriVox 24-hour API cache** — cache invalidation is invisible to the test suite.
- **`SendDailyFavoriteNotifications`** — scheduled via cron; never runs in test context.

---

## 11. Device / Client Specifics

- **`DeviceController`** — device fingerprinting via request headers varies by real
  Android/iOS hardware; cannot be reliably simulated.
- **Audio playback progress sync** — position tracking is driven by the mobile client;
  server-side tests only verify storage, not end-to-end accuracy.
- **Read-to-finished promotion** (`ReadToFinishedPromoter`, `books:promote-read-to-finished`) —
  tests prove the server finishes a marked-read book over 90% and records a `BOOK_FINISH` event
  with `device_id` `server`. Not provable here: that the Android/iOS clients pull that event and
  show the book as finished at 100% (instead of re-sending their older position, or treating the
  unknown `server` device oddly), and how a client reacts to the `finished: true` response of
  `POST /status/{book}/read` when it expected `is_read: true`. Verify on a device: mark a book
  read at >90%, sync a second device, confirm both show it finished.
- **Mobile app QR/server-connect redirector** — QR scanning, custom URL scheme dispatch,
  app-store fallback behavior, and returning after first install depend on real Android/iOS
  devices, installed app variants, browser behavior, and store availability.
- **Magic-link deep links carrying `apiUrl`** (`AppConnectLinks::magicPlayerDeepLink()`,
  `magicLibraryDeepLink()`, `androidMagicIntentLink()`, used by
  `EmailOtpController::magicLanding()`) — this repo can only verify the URL string these
  helpers produce (see `EmailOtpControllerTest::test_magic_landing_page_includes_api_url_in_deep_links_for_self_hosted_server`).
  Whether the mobile client actually reads the `apiUrl` query param from the deep link and
  targets that self-hosted server (rather than a default/other server) can only be verified
  on a real device against the separate client app repo.
- **Push token registration (`DeviceController::updatePushToken`)** — this endpoint only
  stores the FCM/ADM token; there is no send-side integration (no Firebase Admin SDK / ADM
  HTTP client wired up anywhere yet). Whether a stored token is actually valid, whether it
  belongs to the store variant it claims (`fcm` vs `adm`), and whether a push notification
  built from it would actually reach a device can only be verified against a real Google
  Play / Amazon Appstore install, not this test suite.
- **Community notifications delivered through sync** (`NotificationController`, the
  `notifications` summary in `EventController::sync()`) — the server only records
  notifications and reports a cursor; when a user actually sees one depends on the client's
  background sync schedule (Android background work, iOS background app refresh), which only
  real devices can show. Tests cover the cursor, unread count and preference handling.
- **Message delivery status** (`messages.delivered_at`, `MessageHistoryService::markDelivered()`,
  admin Messages "New/Delivered/Read") — a message counts as delivered once the server returns it
  from `GET /messages` or the received box of `GET /messages/history`. Whether the client actually
  received and stored that response (dropped connection, app killed mid-request, a client that
  fetches but never shows the message) cannot be seen by the server or the tests. Messages sent and
  never acknowledged before the column existed stay "New" until a client fetches them again.
- **Community demo mode on the public demo server** — `CommunityStatus` reports `demo` only
  when that deployment sets `DEMO_MODE=true`; whether demo.ablibrarian.com (and not the
  private books.ablibrarian.com) actually has that setting is deployment configuration no
  test here can see.
- **Series book order and paging** (`SqlDatabaseService::listBooks()` `series_number` sort, `GET /series/{id}/books`)
  — tests run on SQLite only. The numeric ordering is driver-specific SQL: MySQL reads labels like `1-3` or
  `Book 2` leniently as numbers, PostgreSQL sorts them after the plain numbers. Whether the real client pages
  through a large series (329+ books), keeps books that sit in several series in the right place, and shows
  `series_number` for the open series needs a check with the real client against MySQL and PostgreSQL.

---

## 12. Docker / Container Deployment

- **Configured SQL backup and restore** (`DatabaseBackupWriter`, `backup:database`) — an
  isolated SQLite snapshot test and container smoke checks exercise SQLite, MySQL, and PostgreSQL
  backup creation. They cannot prove that a populated production database can be restored from
  the resulting file or that a host's custom backup directory has the right permissions.
- **Background database backup during import** (`ImportBooksFromDownloads::startDatabaseBackupInBackground`, `BookImportService::ensureDatabaseBackupComplete`)
  — automated unit tests mock the backup process and verify that persistence waits for process completion before the first database write. Real production mysqldump execution running concurrently with terminal UI rendering, file scanning, and AI processing requires verification in a live environment to ensure database lock contention does not delay scanning or interactive prompts.
- **Database backup retention** (`DatabaseBackupPruner`, `scripts/prune-db-backups.php`) — tests
  exercise temporary files, named backup selection, and retention boundaries, but cannot prove that every real backup is
  restorable, that the configured production directory is the intended mount, or that files are
  not changed by another process between planning and deletion. Preview the live plan and verify
  a retained backup on the target host before applying manual cleanup.
- **Nullable book-status key migration** (`database/migrations/2026_01_30_223000_support_non_library_books_and_enhanced_messages.php`)
  — fresh disposable PostgreSQL/MySQL installs verify the unique user/book constraint, but do
  not exercise an existing populated installation. Back up and review that schema before applying
  pending migrations to a live database.

The `Dockerfile`, `docker-compose*.yml`, and `docker/entrypoint.sh` orchestrate image build,
first-boot bootstrap (APP_KEY generation, SQLite file creation or MySQL/PostgreSQL
readiness wait, `migrate --force`, `storage:link`, config/route/view caching), and
supervisor-managed nginx + php-fpm + queue worker + scheduler processes inside one
container. None of this is exercised by PHPUnit/Jest — a passing test suite says nothing
about whether the image actually builds, boots, serves traffic, or persists data correctly.

- **`docker/entrypoint.sh`** — first-boot logic (SQLite creation, external DB wait loop,
  migrations, caching) only runs when a container starts; a broken condition here silently
  produces a container that never becomes healthy, or worse, runs with a stale/empty schema.
- **`docker-compose.mysql.yml` / `docker-compose.pgsql.yml` overlays** — CI checks fresh
  installs, but cannot verify an existing deployment's volumes, credentials, or network.
- **Volume/bind-mount book storage** (`HOST_BOOK_STORAGE_PATH`, `HOST_DELETED_BOOKS_PATH`)
  — see section 4; inside a container, a wrong host path or permission mismatch on the
  bind mount is invisible until `checkStorageVolumes()` or an import job hits it.
- **Supervisor process supervision** (`docker/supervisor/supervisord.conf`) — if php-fpm,
  nginx, the queue worker, or the scheduler crashes inside the container, only supervisor's
  restart behavior recovers it; no automated check verifies all four stay up.
- **Role→permission bundle seeding on deploy** (`database/migrations/2026_09_17_000003_seed_roles_and_role_permissions.php`,
  `app/Models/Role.php`) — the canonical role/permission bundles live in the `Role` class constants and are
  pushed into the real database by this migration (`updateOrCreate` + `sync`, additive only). Tests run against
  fresh SQLite migrations, so what only a real deploy can reveal: (a) the seed migration must apply to live MySQL
  before traffic, or every role resolves to zero permissions; and (b) seeding **changes access for every existing
  user immediately** — live `library-user`/`hybrid-user`/`user` accounts gain the standard management bundle with
  no per-user action. If an operator hand-edits `roles`/`role_permission` rows on a running server, that drift
  silently reverts on the next deploy (the seed re-`sync`s). Verify manually after deploying: sign in as one known
  non-admin account and confirm the intended management surfaces work, and check `roles`/`role_permission` row
  counts match `Role::ROLE_PERMISSIONS`.
- **Books page preference JS** (`resources/views/books/index.blade.php`) — the view-toggle, per-page and sort
  `change`/click handlers that POST to `books.set-preference` are browser-only; the endpoint and service are
  tested, but a broken selector or payload key fails silently (the page still works, it just stops remembering).
  The `users.book_list_preferences` migration must also be applied on live before saves succeed.

- **LAN download listener** (`docker/nginx/local-transfer.conf`, the certificate step in
  `docker/entrypoint.sh`, `LOCAL_URL`/`LOCAL_PORT`, `App\Support\LocalTransfer`, `GET /local-transfer`) —
  PHPUnit covers the route answer and the key pin against a fixture certificate. Not provable there: that the
  image's openssl writes a certificate nginx accepts on every start (nginx refuses to start without it, taking
  port 80 down too), that the storage volume keeps it across rebuilds (a new key makes every app refuse the
  listener until it refreshes), that the listener refuses everything but downloads and the ping, that Range and
  large files stream through it, and that a phone on the LAN reaches the published port (host firewalls, Docker
  Desktop). Check with the `curl --pinnedpubkey` commands in `docs/LOCAL_TRANSFER.md` after deploying.

- **`transcription` compose profile** (`docker-compose.yml` `whisper` service, `ffmpeg` in the `Dockerfile`) —
  `docker compose config` validates the file, but nothing here pulls the `speaches` image, checks that the model
  cache volume path (`/home/ubuntu/.cache/huggingface/hub`) matches the image, that the app container reaches
  `http://whisper:8000`, or that the default `latest-cpu` tag stays compatible; pin `TRANSCRIPTION_WHISPER_IMAGE`.

- **Audit archive** (`AuditArchiveService`, `audits:archive`, `audits:restore`) — tests run on SQLite with
  small fixtures. Not provable there: how the live MySQL `audits` `old_values`/`new_values` columns (utf8mb4_bin
  text/JSON) round-trip through export and `audits:restore` for odd real payloads; runtime and memory for the first
  ~150k-row backlog run; the permissions, free space and persistence of the real `AUDIT_ARCHIVE_PATH` offline
  mount (a path left inside the backed-up storage defeats the purpose); and that InnoDB actually shrinks
  `mysqldump` output after the deletes. The command deletes live rows — after the first real run, spot-check one
  archive file and run `audits:restore` against a copy before trusting it.
- **Book edit history** (`BookHistoryService`, edit page "Edit history" / "Other data") — tests build audits
  through the `Auditable` trait on SQLite. Not provable there: every shape of the ~150k live `audits` rows (written
  double-encoded, `created` rows with camelCase keys from `toArray()`, older rows from earlier versions of the trait)
  renders sensibly. Once `audits:archive` runs, a book's first import and older edits leave the database and the
  timeline falls back to "Added to library" from `books.created_at`; archived history is not read back. Author,
  narrator, series and genre links are pivot tables with no audit, so those changes never appear.

- **Proxmox container install and updater** (`deploy/proxmox/librarian-ct.sh`, `librarian-update`, `Caddyfile`,
  `librarian-*.service`) — `librarian-update-test.sh` covers channel resolution and option parsing only. Not
  provable locally: that `pct`/`pveam`/idmap commands work on the Proxmox version, that the unprivileged
  container can write the NFS books (gid 29/uid 33 pass-through), the apt package set on Debian 13, the
  composer/npm build inside the container, `migrate:status --pending` output detection, mysqldump/migrate
  against the shared live database, Caddy's `php_fastcgi` handling of `X-Forwarded-Proto` behind the proxy, and
  the health-check rollback. Verify on the host with `librarian-ct.sh -n create`, then a real create, `update
  --check`, `update --release`, and `update --rollback`.

- **Cluster sync UUID backfill on the live database** (`cluster:backfill-uuids`, migration
  `2026_12_12_000001_add_sync_uuid_to_synced_tables`) — tests run on empty in-memory SQLite. Not provable
  locally: lock time of adding the unique index to the real MariaDB tables, backfill duration over the real row
  counts (run `--dry-run` first and use a small `--chunk`), that every importer path creating records through
  the query builder (not models) still leaves `sync_uuid` null until the backfill, and that API clients tolerate the
  new `sync_uuid` field on records.

- **Cluster tables migration on the live database** (`2026_12_12_000002_create_cluster_tables`) — additive `Schema::create` only, tested on in-memory SQLite. Not provable here: behaviour on the live MariaDB (index key lengths, JSON column). `ClusterClock` concurrency across PHP workers relies on `lockForUpdate`, which SQLite tests do not exercise.

- **Cluster change capture on live import and edit flows** (`SyncCaptureObserver`, `ChangeRecorder`, `cluster:rescan`) — tests use factories. Not provable here: that every real importer/edit path saves through models (bulk query-builder writes and pivot-only edits are caught only by `cluster:rescan`), per-save overhead on large imports, and the first full rescan of ~11k books on the live database. Capture stays off until `CLUSTER_ENABLED=true`.

- **Cluster applier on real libraries** (`ChangeApplier`) — tests apply hand-built and round-tripped packets on SQLite. Not provable here: merging into a live library whose records were never linked by UUID (two independently imported copies of one book become duplicates until linked), `BookObserver` side effects (librarian.json writes, embedding jobs) when a packet is applied on a server whose files are absent, and relation targets that arrive out of order.

- **Cluster peer endpoints behind the real reverse proxy** (`VerifyClusterPeer`, `/api/v1/cluster/*`) — tests send signed requests in-process. Not provable here: that Caddy/Cloudflare forward the path and query string unchanged (the signature covers them), that `X-Forwarded-Proto` marks proxied requests secure, and clock skew between servers beyond the five-minute window.

- **Cluster pull between two real servers** (`cluster:pull`, `PeerClient`, scheduler entries) — tests fake the HTTP peer. Not provable here: TLS/proxy behaviour, timeouts on slow links, a first pull of tens of thousands of packets (page size, memory, one transaction per page), and the scheduler actually running on the intended server (the Proxmox container keeps it off while sharing a database).

- **Cluster account sync** (`users` entity, `UserLinker`, `cluster:link-users`) — tests use factories and a faked peer. Not provable here: a unique-constraint clash (email/username/social id) when an unlinked local account already uses a value from a peer account (the pull fails with `last_error` until linked), password hashes written with a different bcrypt cost on each server, and real user-facing login on both servers after sync.

- **Cluster user-data sync on live data** (`KeyedRecordMerger`, `RecordIdentity`, keyed entities in `SyncSchema`) — tests use factories on SQLite. Not provable here: the first rescan of ~183k listening events (time, outbox size, page count for the first pull), MariaDB NOT NULL/strict-mode behaviour for rows inserted with the query builder, position/progress writes made by clients on both servers at once (last writer wins per field by wall clock), query-builder deletes of listening positions (only caught for hard-delete entities by the rescan), and rows whose `last_event_id` points at an event not yet synced.
- **Cluster list and goal sync on live data** (`UserList`/`ListeningGoal` `sync_uuid`, `ChangeApplier` hard deletes) — tests use SQLite. Not provable here: the migration and `cluster:backfill-uuids` on the live MariaDB, cascade deletion of items, members and invites when a list is deleted through the database foreign keys (the peer deletes the same children by cascade, but nothing is captured for them), and a list being edited on both servers at once (per-field last writer wins).
- **Cluster record linking on real data** (`RecordLinker`, `cluster:link-records`) — tests use a few synthetic names. Not provable here: how many real books/authors match by directory path or exact name between the two production libraries (spelling variants, differing directory layouts), and that the ambiguity rule skips the right records. Always run with `--dry-run` first and read the counts.
- **Cluster held packets on live data** (`PendingChanges`) — tests hold a handful of packets on SQLite. Not provable here: how many packets stay pending on the real libraries (check `cluster:pending` after the first full sync; a large steady count means a referenced record never syncs) and the cost of the retry pass after each pull when many are pending.
- **Cluster push over a real link** (`PeerPusher`, `PushClusterChanges`, `POST /cluster/apply`) — tests fake HTTP and run the queue synchronously. Not provable here: delivery between two real servers through the reverse proxy (body size limits for 500-packet pages, TLS, clock skew beyond the 5-minute signature window), a queue worker actually running the delayed job in production, and the time of the first push of a large outbox (about 183k listening events).
- **Cluster archive transfer on real libraries** (`BookArchive`, `ArchiveFetcher`, `cluster:archive`) — tests move small files between temp directories with faked HTTP. Not provable here: multi-GB files over a real link and reverse proxy (timeouts, buffering, Range through the proxy), SHA-256 hashing time on the NFS mount (manifests hash every file once, then cache by path, size and mtime), file ownership and permissions of downloaded files on the shared mount (the permissions queue is not run), disk-space accounting on the real filesystem, and books whose `directory_path` differs between servers. Verify with one real book in each direction before enabling `CLUSTER_AUTO_FETCH_ARCHIVES`.
- **Shared book lists** (`Api\UserListController`, `Api\UserListSharingController`, `Models\UserList::resolveRouteBinding`, migrations `2026_12_14_100000`/`100001`) — tests run on in-memory SQLite with one user at a time. Not provable here: two real accounts on two devices seeing each other's edits and the pending share, that a `list_share` notification reaches the recipient on their next sync and raises a local notification (nothing is pushed), the QR scan and deep link on each platform, share-code entry under the `throttle:30,1` limiter behind a real proxy (client IP), and the migrations on the live MariaDB (`user_list_items.position` default, foreign keys to `users`). Authorization is checked in `AuthorizesListAccess` rather than Gate because admins bypass Gate; any new list route must call it. Several users may hold lists with the same client-generated `string_id`; binding prefers the list the caller owns or belongs to.

---

## Adding New Items

When you introduce a feature that belongs in any category above:
1. Add a row or bullet to the relevant section with the service/file name and **what breaks
   silently**.
2. Include it in the same commit as the feature code.
3. Call out the untestable risk in the PR description.
- **Import draft audio sample requests** (`ImportEvidenceService`, `ResumeImportDraftInterpretationJob`, `AIBookProcessor::processAudioSample`) - tests mock the AI and answer in-process on the sync queue. Not provable locally: that the delayed expiry job really fires on the production queue (otherwise an unanswered request leaves the draft `interpreting` until the client gives up), that real Gemini/OpenAI audio analysis returns usable title/author/narrator from a 20-second clip of a real audiobook intro (many books open with music or a publisher jingle), real container/codec handling of clips cut by a real ffmpeg on the client, the cost per request, and the `evidence_requests` migration on the live database (run `php artisan migrate` before enabling `IMPORT_DRAFTS_AUDIO_EVIDENCE_ENABLED`).
- **Release tagging and automatic Proxmox deploys** (`.github/workflows/release.yml`, `deploy/release/next-version.sh`,
  `deploy/proxmox/librarian-update --auto`, `librarian-update.timer`) — the version calculation and option parsing
  are tested against throwaway repositories, but the GitHub Actions run (`workflow_run` after CI, token
  permission to create releases), the systemd timer and service units, a real `composer install`/`npm run build`
  in the container, migrations against the shared database and the health-check swap-back only happen on the real
  repository and container. A release that passes CI can still fail to build or migrate on the server, and a
  deployed migration is not rolled back (a dump is in `/var/backups/librarian`). After the first automatic run,
  check `update --status`, `systemctl list-timers librarian-update.timer` and `journalctl -u librarian-update`.
