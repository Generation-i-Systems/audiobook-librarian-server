# AI Prompts Log

This file contains the text of prompts sent to the AI assistant.

---

it still seems to hang after copying the first book with no progress indicated. Also the copy progress is showing at the top AND in the activity log. Leave the top for an overall progress and use a nicely colored line in the activity log for the copy and data gathering progress.

---

when getting info for a book it appears to hang while doing lookups. It should show a progress bar there too. And while the copy for one book is running the next book should start the data lookup. we don't need a progress bar for the work done in the background so in this case the progress may start at a point above 0. The amount of percentage assigned to each step should be based on an estimate of the lookup times for each step historically

---

update the import to do the database backup in the background but make sure it is complete before the first data change (insert/update)

---

with that change add a progress bar for the import

---

imports are stalling at an unknown point and ctrl-c doesn't even work I ran "ibk Death\ Masks" in the /media/downloads dir and clicked on accept and it hangs

---

when a book is edited in the admin or as an option in the `book` script update the book length based on the length, count, and list of the audio files if they have changed (based on simple file info)

---

## 2026-09-18

commit that. on a related note when a user submits an edit where does that go? is there a server path to validate and apply it? if not make one and also have the server email the admin user(s) that there is an edit to approve

---

https://books.ablibrarian.com/authors/410/edit shows no books, but deletion is blocked because an active book remains attached. Show the linked book consistently with the deletion safeguard.

---

find author entries that contain two authors separated with ',' or '&' or 'and' or similar and if there are no books for them delete the author but if there are still books we need to split them to list the authors separately. Remove names whose only listed credit is editor, translator, contributor, or foreword; keep Critical Role and Various as one entry.

---

https://books.ablibrarian.com/authors/2963/browse -> shows 1 book
the view books link on that page https://books.ablibrarian.com/books?author=Linus%20Torvald&series=Linus%20Torvalds%20%26%20David%20Diamond -> shows 0 books

---

the redirect from legacy /admin/* routes to the new ones that remove /admin doesn't maintain the http params get or post

---

there is a bug in the author book counts such as https://books.ablibrarian.com/authors?search=Lindsey+Sterling&sort=name&direction=asc&perPage=25 that says authors have 0 books. and because of missing it I just deleted about 20 authors! I need to restore them and fix the bug

---

## 2026-09-17

implement the user rebuild to use roles and permissions. roles should be treated as groups of permissions. the normal user case will be a simple role that implys varous permissions

---

## 2026-09-17

playing an audio file from the edit page is failing to open the file. the time shown is 0:00 / 0:00
https://books.ablibrarian.com/admin/books/11634/edit

---

## 2026-08-18

update the web search and the api search to support searching by tag and by the elements in qdrant and update searches by genre, author, or series to support searching by name or the element

(Clarified: "elements in qdrant" = an opt-in semantic similarity search reusing the existing per-book embedding pipeline; "name or the element" for genre/author/series = extending the inline search-token syntax to accept `genre:Name`/`author:Name`/`series:Name` alongside the existing `genreId:N`/`authorId:N`/`seriesId:N` id tokens.)

---

## 2026-08-16

Update the Skin and Theme navigation links to go directly to their pages on `www.ablibrarian.com`.

---

## 2026-08-16

Fix the embedded Adminer page failing with `Cannot instantiate abstract class Adminer\\Plugin` on `GET /admin/adminer`.

---

## 2026-08-08

pm notice run vite build
vite v6.4.3 building for production...
Sass emits deprecation warnings for application and Bootstrap `@import` usage. Please migrate the dependency and stylesheet so production builds remain clean.

---

## 2026-08-10

watch the github actions and fix any changes and recommit and repush after fixing anything that needs fixing

---

adding a cover image from the web book edit silently fails

editing https://books.ablibrarian.com/admin/books/14469/edit?search=cannon&sort=recent_desc

---

Call to undefined method App\Auth\DocumentstoreUser::groups() when opening /admin/books/5809

---

I should be able to update tags from the admin book edit page both for my use and system tags

---

update the import script to use more AI by including the previous imports of other books in the same parent directory if they were user modified so that patterns modified by the user may be applied to the other files in the same parent dir (ignoring generic parents). in the edit menu add an item to reverse the title and series and make sure this is something that the AI would notice

---

## 2026-08-03

build a backend-independent Skin Store at www.ablibrarian.com. Phase 1 must provide remote free-skin browsing, previews, downloads, and skin-packaged rules for every client backend; paid skins remain previewable and clearly unavailable until a later Phase 2 commerce release. Keep the self-hosted server gallery proxy only for legacy compatibility.

---

if an email server is configured add support for logging into the web with a onetime password code or email link similar to what the app does. and create a server capabilities endpoint in the api the will allow the client to request login capabilities from the server. Also add an option in the user management to show a QR code and/or send an email that will allow loging in through a onetime login. make sure it works with the deep links in the client for hosted server installs

---

## 2026-07-22

the qr generation on the login page is not working

---

## 2026-07-17

it also seems that series number from enrichment sources is being ignored too

---

something has changed in the import script that has made series number not work very often. For example "/media/lyra_data/download/Magic Eater 5" is not getting a series number even though it is clearly in the directory name

---

## 2026-07-12

make sure https only is documented in the install instructions and docker for the server and for the lite server

---

## 2026-07-12

then update to your suggested flow

---

## 2025-10-16

test that this line gets added to prompts.md

get a count of books in the database

get a count of books in the database that have missing directories

add a filter for api operations that surpresses those books based on a daily rescan of the file system to validate if directories are missing. Also scan for directories that do not have books and build a report page in the app showing both categories. including AI processing to attempt to match them up to see if some of the directories just need to be renamed

yes

on the admin page the pagination is messed up with huge forward and back icons. and the import button doesn't work. There should also be a delete option and a move (rename) options for orphaned directories. Import should go to the regular import flow as if import was selected from the web import from directory flow and returning from that import should put the user back on the same page as before (only hopefully with the imported item removed)

ebook directories should not be conisdered for import. nor should any other directory that does not contain audio files

the import link doesn't work. it just goes to the directory browse screen. Instead it should import using the edit form LIKE what is used on that directory browse screen

rename doesn't work ( it doesn't do anything) it should rename in place for the full directory path (beneath root obviously)

on import no data is prepopulated

rename button still doesn't do anytyhing

the pagination buttons are still ENORMOUS ~300px x ~500px

deleting one row cleared the entire orphaned data

the page is showin AI suggestions now but the only action shown is "rename" and the ai text is showing as white on light grey

the icons are still ENORMOUS and the orphaned list is still 0 entries

rescan now just makes the page unable to load. because it takes so long the only way to do areload is in the background with a job

I believe there are crons already setup. check permissions as part of scan so that renames and such are only offered if possible. and a warning shown if not. Also AI should not even show matches below 75% confidence

build a special importer for "/media/lyra_data1/audiobooks/books/Science Fiction/VA/Top 100-ish Sci-Fi Books" the number is for a "collection" which needs to be a special type of series. It is never a primary series but it should be stored as a series with a new flag added. edit form will also need a checkbox that can be set to show that the "series" is a collection. and it will need to be added to the api as well. For this directory parse the subdirs like '82 - The Lathe of Heaven - Ursula K Le Guin - 1971' as '[collectionNum] - [title] - [author or authors] - [year]' and the collection name is "Top 100-ish Sci-Fi Books" the books should be moved to their proper locaton based on the author and have a normal book title directory. Collections to not create subdirectories in the storage path like a regular series does. get cover image and other enrichment like a normal import. the script should have a dry run that would show the details for each book to be moved and imported. and should be able to be run with specific books for testing by specifying them on the commandline. add collections to the docs and all the places where series is used

---

## 2025-10-17

continue

the import-bk script needs to support this

add a rule to always add the user prompt to prompts.md or update the one that should already be there to work

Full error trace: Method App\Console\Commands\ImportBooksFromDownloads::getStoragePath does not exist.

add collection to the book listing on import and book info. make sure that the image gets set to the correct file IN the destination directory for all imports not the source directory

this is definately a collection: /media/lyra_data1/audiobooks/books/Science Fiction/VA/Top 100-ish Sci-Fi Books/24 - Snow Crash - Neal Stephenson - 1992

Revelation Space book showing Collection: No even though it detected the collection. The AI found the actual Revelation Space series which is correct, but it should show BOTH the primary series AND the collection

no fix, actually worse because it is createing a phantom series. Gray Lensman shows "Detected collection" message but then Collection field shows "No"

the message says the book was moved successfully but it didn't get moved at all. not at the dest location and still in the source location

the files are being moved to directories that use the Collection NOT what is shown in the summary. This is MAJOR issue. the data shown for approval MUST be EXACTLY what is used.

there MUST be nothing that modifies the data AFTER it is approved. The approved data was correct. but far more important that this fix is that the data as presented is what is used.

on import the messages make it look like creating the db entry takes a long time when the real time seems to be moving the files. add a message to make that clear

on the book edit screen autofill metadata button doesn't work. Error: Cannot read properties of undefined (reading 'match') at form.js:161

the button is still not functional neither is the raw json edit button. no console logs. no function

when a new image is updated from the autofill the image in the corner of the form should update to show that. it should always show the image that would be "selected" on the radio buttons if you click on it

when doing autofill when results come back select the first option by default. add a magic autofill button (with just a magic wand icon) that runs with the search and populates the form with the first result. Default the autofill to audible not google books. in the autofill popup instead of having a dropdown to select the source add a separate search button for each source. and a button with the search icon only that searches all sources and shows all results as they come in in the same list

---

## 2026-04-04

the backend is granting badges that don't make sense like monthly goal crusher for people who have never set a goal. or 5 series explorer for users who haven't finished a single book. but not books like "First Library" for users with multiple books in their library. We also don't have a wishlist so "First Wishlist" is impossible. Evaluate all logic for granting badges and make sure that they are granted correctly and that all badges can be earned

for listening speeds also make sure the user listened for a reasonable time at each speed to count

I would also like to have stats showing minutes listened per day, per week, and per month. There may be goals set for an ammount listened within a play list

"Reading Timeline" is always blank

in theory I should be able to go back and look at an given day/week/month and get the time listened along with requesting the details of which books and time per book

from the server perspective the user should be able to request timeline data for any time period with any resolution of agregation. aka request one value per month for specified date range. or simply now-[specified start time]. Or get the same data for week or only on weekends, or only on thursdays. So there should be much flexibility based on client needs to get ranges summarized or specific data.
include this in the final pass on timeline data

---

## 2026-02-13

implement applie login and facebook login support and document in openapi.json

---

## 2025-12-19

admin/BookController.php is too large move functionality out of it where possible

---

## 2025-12-10

The clients are getting api responses from `https://books.thelin.org/api/v1/books/10708` and similar urls containing things like "series":[{"name":null,"series_number":null}] this doesn't follow the spec listed at `api-docs/openapi.json`. Fix that and make a test suite that can be run independently of other tests that verifies the api output. Make an api endpoint that can be hit without auth by an uptime monitor that will show that each api endpoint is returning data that follows the spec

---

## 2025-12-11

implement the metadata lookup for audiobookbay and hardcover. audiobookbay should not need auth credentials for any of the features currently implemented. validate the data with integration tests that hit the actual audiobookbay url. Do the same for hardcover. these tests should not be part of any existing test suite. They are only for developing the endpoint handlers or for verifying the handlers going forward so they would need to be ran specifically and not even in global test suite runs. among other things this is an example url that should work https://books.thelin.org/admin/books/search?source=audiobookbay&title=The%20Last%20Guardian&author=Eoin%20Colfer&series=&api_id=

---

## 2025-12-13

add a sanity check for imports to make sure there are audio files in the destination directory

when importing a multi book directory default to using the same genre for all future books after selecting a genre in one book

the directory should be set at the beginning of the import and just USED (do not create a \_01 directory)

---

## 2025-12-15

I am trying to save an update that changes the coverimage and the series but neither are being saved.

---

## 2026-02-21

Android client crashes parsing `/api/v1/badges/unnotified` with: `Unexpected symbol 'n' in numeric literal` at `criteria_met.first_listening_date` because the API returns `null` for date fields where the client expects a number. Fix the API response to be type-stable and update OpenAPI + tests.

still not seeing recent activity not from this device

all cover images should be relative to the directoryPath. So "coverImage": "Romance/J.R. Ward/Black Dagger Brotherhood/02 Lover Eternal/cover_audible_1765842643.jpg", should just be cover_audible_1765842643.jpg. Look at import edit and display logics to make sure we are using the new format. But also support existing data that includes the directoryPath

---

## 2025-12-17

updating the path in the form still isn't moving the files

---

## 2025-12-18

I am trying to optimize the sizes of the blocks in the import cli. but have been unable to increase the size of the submenu for editing individual fields but one row so that all content shows up without scrolling and maximizes all other box sizes according to the section sizes

---

## 2026-02-07

restoring a deleted book doesn't restore the db record and does not set the file permissions using the permissions script

fix auto-processing bug where books were imported without user confirmation even without --auto flag

fix series name removal from book titles across all import paths (multi-book splits, single books, enrichment overrides)

add logic to check for existing books in a series when determining genre. If there are already other books by that author with that series then use the same genre as them

for multi-book archives the title still has the series

commit all changes

---

## 2026-04-13

delete genres that do not contain any books

make sure the api endpoints ignore deleted genres

add an icon and an emoji to the genre table for each genre. Search the internet for good images

make sure to add the new content to the genre manage page and to the api (and obviously openapi.json)

---

## 2026-04-17

I need a separate server instance that uses a separate db and separate file source that is 100% api compatible with the main server. The admin interface will be somewhat different because the source of the books will be the librivox api. it should allow browsing books that are already on librivox and selecting which ones to download and store on the server but also may expose the librivox content directly via the api and provide a passthrough to the client without ever storing the book locally as anything more than a cache. this may be able to expose the librivox books based on a permission on the server. I haven't decided if it needs to be a fully separate instance or integrated into the regular app and gated between the two libraries on permissions. One core goal is to be able to test the client app or even distribute it entirely based on librivox content but using an api that is 100% compatible with the regular content.

I also need to make sure that there is 0!!! drift in the api between the two variants. If there is ever any drift the project will have failed.

it is this 0 drift requirement that makes me wonder if the idea of useing a separate project or even instance may be the wrong direction

local ids with librivox ids also available in the db

Make full and Lite self-hosted deployments portable across Linux, macOS, and Windows: eliminate machine-specific `/media` storage defaults, retain Docker Desktop support, document native PHP deployment, and require HTTPS for client-facing endpoints.

1
add the ability to scan a QR code on the api selection page that will be the primary way that clients change modes. So they will hit a different instance by changing the api. The client should never know that the two modes exist just that they get data from an api and that api confirms to the expected standards

Allow running both "instances" from the same codebase gated on the uri requesting the data. so the same .env can support both variants and swap the data sources based on the incoming address

proceed on a branch

---

## 2026-07-26

Cache the file chunk hashes that are optionally sent in download manifests after first generation.
Add an Artisan command to pre-generate them for specific books, newest books, all books, or a list
of books, with a system-load threshold so it can run frequently from cron and only work when the
server is not busy.

## 2026-07-26

Update installation documentation for all users so required server cron/scheduler scripts and
optional maintenance jobs are covered. Include Docker vs native behavior, required scheduler and
queue worker setup, scheduled maintenance commands, and optional low-load chunk-hash precompute
cron examples.

## 2026-07-26

Update the chunk hash script to show the author and title along with book_id.

## 2026-07-26

Update the chunk hash script so it only processes books that do not already have fresh file hashes.
Repeated `--newest=10` runs should eventually advance through all hashable books instead of
staying on the newest already-cached books.

## 2026-07-26

Update normal chunk-hash command runs to use a DB-only missing-cache filter so already-cached books
do not require filesystem operations before the batch starts. Add `--refresh` for the slower path
that lists files and compares size/mtime against cached rows. Do not print per-book lines for
skipped or missing candidates.

## 2026-07-26

Print the processing time for each book in the chunk-hash command output. Reduce startup latency by
streaming candidate books and loading authors only for processed books that are actually printed.

## 2026-07-26

Simplify chunk-hash command output by removing cached/missing/skipped counts unless they are
nonzero for the processed book.

---

## 2026-07-26

implement an app:refresh command ported from /home/devel/src/school-bus-dashboard

## 2026-07-26

Create server-side audiobook chapter autodetection similar to chunk metadata handling so
`librarian.json` includes chapters when embedded chapter metadata is available.

## 2026-07-26

Store detected chapters in the database so `librarian.json` can be regenerated from DB rows.
If existing `librarian.json` chapters are found and the database has none, import those chapters
into the database.

## 2026-07-26

Make sure both `books:cache-file-chunk-hashes` and `books:detect-chapters` support inclusive
book-id ranges with `--book`, while preserving repeated single-book selections.

## 2026-07-27

Address the npm audit issues reported by the pre-push hook for `brace-expansion` and `postcss`.

## 2026-07-27

When editing a book and running metadata update, genres are being added with many blank entries
and the genre already set from the directory path is being changed. Neither should happen.

## 2026-07-28

Normal Jest hook runs are failing because the new autofill regression test imports large DOM
wiring files with low coverage, dropping global coverage below the enforced threshold.

## 2026-08-10

Enhance the admin book-edit tags control with existing-tag autocomplete and pseudo-chip editing.

---

Saving tags clears other modifications like a cover update.

---

Tags are not saving unless clicked twice, and tag changes must also be saved with the main book form.

---

Saving the book after tag edits raised a duplicate `author_book` pivot constraint error.

---

make sure that tags and file size are returned with all book records for the book details screen in the client

---

update all list search operations such as genre, series, or book to allow filtering by tag as specified in the api request to support specifying tags both to require or ban (tag or -tag) results with a tag for the returned results

---

update the autofill book metadata on the edit book page to replace the description with the updated one and update the parse path to fields to not add leading zeros to the series number even if they are in the path

---

also update the auto fill dialog to select an entry from clicking anywhere on that row not just on the radio button itself

---

descriptions are still only being set if they started out blank

---

commit

---

update the db save logic to enforce series-number leading-zero normalization going forward while preserving leading zeroes for values below one

---

## 2026-08-12

add a needs review entry for all books whose storage-path genre is not represented in the database genre assignments, and let the Library Repair page filter by any existing Needs Review tag. Add path-genre and title-directory mismatch detection to the nightly repair scan, resolving either issue when a later scan finds it was fixed outside the repair UI. Ensure every repair scan type automatically verifies its outstanding items and resolves those that are no longer valid.

---

build a script to redo the import logic for the titles of those 2071 books using First m4b (or mp3) tags, then directory names and update the db title entry because the import script had a glitch that day

---

this will be very similar to a full re-import under the same directory and using the same db id. so it should go through the full import confirmation flow

---

This needs to be correctly handle cases where the source and destinations are the same and do a metadata only import without attempting to move files

---

the fix is not only needed for these repairs it is also needed for cases where the files are already in the correct directory before importing

---

the repair should normally skip things not marked for repair ie where the title already matches the expected title. Other should not be included in the extra genres. Other is only for the rare case where no genre can be established. I should be able to edit the extra genres. currently only the main genre is updatable

---

the count is not updated for these repairs

---

Progress: [0% (0/0)]

---

that lost the genre selection logic, bad

---

now, no books are found to process

---

Refusing title-mismatch repair: expected 2071 records, found 2066.

---

Why was the author not identified?

---

and that author should have been fed INTO the AI

---

when updating the directory from these fixes the files are not actually moved.

---

when I request updating the cover offer downloading a new cover from the enrichment or from the cover tags in the book or show each image in the dir and let me pick one

---

## 2026-08-30

as part of the verification add the ability to require or ban tags for the user. also support adding tags to the user either to be limited or ignored as part of user edit.

---

the search genreId:1 tag:-spicy should be showing Fantasy books that do NOT have spicy tag

---

the import isn't taking the tags from the commandline. I am passing "--tags=spicy" but Tags: N/A

---

when parsing a title if removing the series name leaves "The Complete Series" or someting like that put the series name back

---

fix issues blocking push

---

## 2026-09-17

there is a task underway to merge the admin(/admin/books) and user(/books) into one template that contains all the best functionality of both

---

length is not showing in list view

---

App\Services\BookTagService::visibleTagsForBook(): Argument #1 ($user) must be of type App\Models\User, App\Auth\DocumentstoreUser given

---

# Error - Internal Server Error: Call to undefined method App\Auth\DocumentstoreUser::bookStatuses() on GET /my-library/history. "this is a significant issue as we are migrating to a permissions based site. There are going to be many places that have this issue" ... "maybe we are better off sticking with Eloquent User and updating the auth to return it?"

---

getting api errors. look at the logs and address them

---

getting api errors. look at the logs and address them

## 2026-09-19

- update the books page to remember the default view to remember its state (list/list/grid, sort, per page, and such settings) per user

## 2026-09-21

fix all issues in both projects

## 2026-09-24

Look for ways the server is tied to this build environment and make it portable and installable. The database must use Laravel's configured SQL connection rather than assume MySQL; SQLite, PostgreSQL, and other supported SQL drivers should be considered.

2026-09-25: Continue the portability and SQL-driver work; approved changing the disposable-test migration design for `user_book_status` from a composite primary key to a unique user/book constraint so `book_id` can become nullable.

2026-09-25: The state of the `/books` page is not being retained.

## 2026-09-26

expand the tag filters to allow user filters and system filters. system filters are edited by an admin or other designated user for a given account (parent) user filters are added by the user themselves and can be added or removed at will both on the web or on the client (the client already supports this)

## 2026-09-29

Plan and build reviews and book recommendation sharing between users of the same self-hosted server, including admin-to-user recommendations and community features within the server. No remote push and no reliance on a central server: notifications are delivered through sync only. Each server is a closed community open to all its users and groups; users on different servers have no connection. Groups are created by admins; members can recommend to groups they belong to. On the public demo the features are shown but explain that they need a self-hosted server.

Continue enhancing and building out the importer according to the docs/IMPORTER_REBUILD_PLAN.md document (audiobook-librarian-importer repo): a client/server importer with a command-line tool and a GUI on the client side, and server support for everything specified, such as sending files remotely as part of the upload. The UI must be very user friendly, clear, attractive and modern, with no generic file inputs or API keys that would confuse end users. The terminal UI must be as good as or better than the server's built-in import TUI, with image previews and multi-level menus.

Implement importer rebuild phases 2 and 3 on the server (branch feature/import-interpretation): ImportObservationInterpreter run by a queued InterpretImportDraftJob after draft creation (created -> interpreting -> awaiting_review, or needs_attention/failed with a safe error code), reusing BookImportService tag/NFO/filename/genre/duplicate/path logic; produce the contract recommendation (metadata, field_provenance, duplicate_candidates, relative target_candidates, warnings, required_decisions); optional fail-soft external enrichment behind config; GET /imports/drafts/{id}/events?after=<cursor>; revision-safe PATCH /imports/drafts/{id} (If-Match + Idempotency-Key); POST /imports/drafts/{id}/approve validating an ImportPlan and locking it exactly as approved; add serverName to GET /health/capabilities; feature and unit tests; keep openapi.json and docs current.

Fix the import draft review contract gap: when approval fails with target_unavailable, re-derive the draft's target candidates and required_decisions (a server recommendation, not user data), bump the revision once, record a targets_refreshed event and return the new revision in the error details; make a no-op PATCH recheck target availability the same way; document when the target decision's default is null. Never touch the user's metadata edits or an approved plan (fail loudly instead).

## 2026-09-30

Implement importer rebuild phase 5 on the server (branch feature/import-transfer): resumable remote transfer per the imports.v1 contract - POST /imports/drafts/{id}/uploads, HEAD/PATCH /uploads/{fileId} with tus-compatible offsets, chunk limits and completion hashing, POST /verify binding verified files to draft_id + plan_revision, staged-byte cleanup on cancel and a scheduled purge, plan invalidation resetting the transfer, separate rate limits, additive migration, tests and openapi.json. Do not queue or import anything.

## 2026-10-01

Handle an unavailable BOOK_STORAGE_PATH gracefully in the API and the web (clean 503 page instead of a framework exception). Then: openapi.json needs to be correct and support what the mobile client expects - add the missing PUT /user profile endpoint, make auth ids integers, and do a full validation of the accuracy of docs/openapi.json against the routes, validation rules and real responses.

Fantasy has more than 4,500 books, but `GET /api/v1/genres/Fantasy/books?sort=recent&page=1&per_page=24` returned an empty page. Fix the data and block the directory validator when the storage path is missing.

## 2026-10-03

Fix npm security issues. When this is done, push.

## 2026-10-05

Get rid of `user` as an account role choice. Default new users created in admin to `library-user`.

## 2026-10-09

in those unavailable books look for duplicates that are already replaced in the library but not quite the same so the unavailable book sshould be deleted

is there a directory for any of those? or are they all missing directories?

## 2026-10-09: books page series display
the updated /books page doesn't show the series info (with the number) like the old one did
OH, I SEE IT YOU JUST DIDN'T CREATE THE ACTUAL COLUMN (follow-up: restore Series and # list columns)
That makes sense. this is an architectural failure. It should NOT be searching without QUERY_STRING. This is a fundamental problem in how this page works
(context: "after editing a book it no longer returns to the search page as it was left. the search is losing the previous data.")

## 2026-10-14: books is not a series
`books` is not a series. but there IS a series in both the metadata AND in the OpenAudible data (import review showed Series: books #1 for All Fired Up)

1/1????  (progress bar during a 36-book split)

narrator data is in the OpenBooks data AND the tags yet not being set
"per-book split code deliberately drops the narrator" this is WRONG

AI is to be used for CONFIRMATION of existing data or in cases where we don't have valid data it should NOT be used in place of openaudible OR tag data
images are being used from the WRONG book; this book DOES have a cover in the m4b file but it is not being used
## 2026-10-21: in-place import directory conflict

The importer needs to handle the special case where the import is already in place and we are just creating a db record, because the source and destination paths are the same.

## 2026-10-21: AI query follow-up TypeError

TypeError on POST /admin/ai-query/process: AIQueryService::processQuery(): Argument #3 ($contextQueryId) must be of type ?int, string given (AIQueryController.php line 47), from the follow-up form on /admin/ai-query/results/71.

## 2026-10-21: messages page recipient

(admin Messages page listing many "You earned the ... badge!" rows) the same badge is "earned" many times

the issue seems to be the messages page not showing the recipent. it should default to the current user but allow other users for admins

## 2026-10-21

Implement phase 3 of the text-sync plan on the server: optional Whisper speech-to-text endpoints. A faster-whisper sidecar behind a `transcription` docker-compose profile (default model `base.en`); `POST /api/v1/books/{book}/files/{file}/transcriptions` (JSON `startMs`, `durationMs`, `language?`, `expectedSize`, `expectedChunkHash?`; ffmpeg cut to 16 kHz mono WAV, 404/409/422 checks) and `POST /api/v1/transcriptions` (multipart WAV/FLAC up to 30 s and 1 MB), both returning `{words[{text,startMs,endMs,confidence}], language, model, durationMs, source}`; 503/504 for an unavailable or slow sidecar; one shared per-user rate limit; store nothing; `TRANSCRIPTION` and `TRANSCRIPTION_SERVER_FILES` capability tokens; tests, Bruno requests, OpenAPI and docs.

Fix the failing GitHub Actions job "security". Analyze the Actions logs, identify the root cause of the failure, and implement a fix. Job URL: https://github.com/Generation-i-Systems/audiobook-librarian-server/actions/runs/39680745581/job/119502269708

## 2026-10-22: message delivered status

messages should also be noted as "new" only until actually delivered to a client

## 2026-10-22: book search autocomplete and Enter

the autocomplete on the book search doesn't work. it just shows blank lines [screenshot: Author "vi" with empty suggestion rows] also pressing enter on any of the fields in that search should perform the search

## 2026-10-22: edit history timeline, remove autofill button

update the edit page to show a timeline of edits including the first import and to view all not shown data.
remove the autofill button from the books list (/books)

## 2026-10-23: import ignores filenames when AI fails

something is wrong and the import is not even looking at filenames this is being ran from the download directory /media/download with `ibk C*` [screenshot: title "Cassius Lange", no author, 25% confidence]
yes, it is failing it should be able to use the filename to get author series and title from the WITHOUT AI

## 2026-10-23: split imports overwrite one record; fixed book not moved

look at the import logs because the last few imports have failed. I am getting files copied but no db entry '/media/lyra_data1/audiobooks/books/Kids/Charlie Higson/Young Bond/02 By Royal Command' or db entries with the files copied somewhere else 'Action/Charlie Higson & Ian Fleming/James Bond/01 On His Majesty's Secret Service' (id 15073)
if you are running a new ai request for the files in the split the ai result from the parent should be not be used at all
do 1. 2 is not possible and the import needs to handle it better because we can't be expected to modify source files

## 2026-10-23: series location choice ignored

[screenshot: "Use an existing series location instead?" menu] making changes to this don't get applied. I selected 2 and the change didn't happen

## 2026-10-28: GraphicAudio author directory

[screenshot: import details for A Court of Splintered Harmony, Directory `Romance/Graphic Audio/A Court of Splintered Harmony (GraphicAudio)/...`] This book is not graphic audio. And even if it were WHY would the the directory path use GraphicAudio instead of the author???

## 2026-10-29: database backup retention

create a script to clear old db backups keeping one per month, one per week for the last month, one per day for the last day

The default should NOT be dry run. Add to AGENTS.md that all scripts should support -n and --dry-run; -h and --help; -v and --verbose, including numeric verbosity or repeated -v flags.

The completed `import-books` and `pre-*` database backups should be covered by retention too. Make the cleanup run daily.

## 2026-11-02: profile page out of memory

https://books.ablibrarian.com/profile — FatalError: Allowed memory size of 134217728 bytes exhausted (ProfileController@index; last query `select * from listening_events where user_id = '2' order by timestamp_ms desc`).

## 2026-11-05: local transfer install instructions

add instructions to the install section of the server readme as appropriate

## 2026-11-06: local transfer env example

those .env values should be in the .env.example

## 2026-11-06: local transfer on a shared IP

you cannot take over .242 for all ports. only this one port but that is the ip that must be used

## 2026-11-06: local transfer not used by the phone

I tried a download and it is not using the local. no traffic in the local logs

## 2026-11-06: X-Accel-Redirect

the server is meant to be able to run on various webservers so as long as it doesn't hurt implement it anyway

yes, the symfony update is fine

## 2026-11-07: Read-to-finished promotion

A book marked "read" whose last listening progress is over 90% becomes finished at 100%; fix existing data with a one-time command.

## 2026-11-14: Welcome email app install steps

generate server specific instructions for installing the apps (including beta if desired or there is no prod release) to include with the welcome email when an account is created on the server

## 2026-11-09: list view tags row

add a row that spans the title through length columns on every row of /books that lists tags on each book

## 2026-12-01: Import lookup prefetch

add an option that is enabled by default on the command line to have another thread of work that moves ahead of the UI generating the initial import data for all imports in the batch. it should store the data in the db in temporary files keyed on the file path of the import. it does not have to be a 100% hit rate but doing the initial processing separately and not waiting for the user will greatly speed up large imports. the cache should be skippable and cleared upon import. and upon import exit do a verification pass on the cache to clear the records for files that no longer exist. there should also be flags that can be given to the import that instead of running an import on a directory or file is generates, shows or clears the cache for that book

the prefetch should always be optional. and an attempt should be made to avoid doing the work twice. for example on the first import in the batch. or if the prefetch is already running when the user moves on to the next book. the prefetch should be able to show the progress just like an inline fetch. an in-memory sqlite isn't a good answer because the prefetch should be storing data outside of the current import process in case it needs to be canceled and restarted

## 2026-12-01: Box sets with multiple books

add support for importing books like box sets that contain multiple books, the best approach is probably to create multiple series values for the book and to allow that on the file path listing the book numbers included

## 2026-12-01: Unreadable subdirectory crash

Import crashed with UnexpectedValueException (Permission denied) in processAudiobookDirectory for /media/lyra_data/download/software/Atari ST TOSEC & GamebaseST/GBST v3.1d.

## 2026-12-01: prefetch-status Array to string

`ibk --prefetch-status` crashed with ErrorException "Array to string conversion" at ImportBooksFromDownloads.php:1023 after listing the first entries.

## 2026-12-11: year in review

Build the Wrapped-style year in review: month with the most listening time, month with the most books, favorite genre and other interesting stats, with a server endpoint alongside the client-side fallback.

## 2026-12-11: add user tag filters and notes

Update the add user screen to support setting tag filters while creating and to have a notes section for the user that is visible to admins.

## 2026-12-11: proxmox container install

The server can already deploy to docker. Follow the inkyard project's Proxmox implementation to add Proxmox support with a community-scripts-style script: install the server as a new container on the pve host (books.saturn.generation-i.com) that can be updated like public-script containers from a release, a tag or a branch, and that will cluster with the local server. Decision: for now use the local database and the host NFS mounts for books; application-layer sync comes later.

## 2026-12-12: server synchronization

Start on server synchronization. Assume book files are kept in sync externally in one mode; in another mode support downloading/uploading book archives between the servers as well as synchronizing metadata and user metadata. Decisions: sync UUIDs for identity, per-field last-writer-wins, pull plus push transport, archives both on demand and automatic. Phase 1: identity and clock.

## 2026-12-12: server synchronization, phase 2

Continue the sync work: server identity, peers and the change outbox tables.

## 2026-12-14: shared book lists, server side

Build the server changes for shared book lists (design in the client repo's docs/SHARED_BOOK_LISTS_DESIGN.md): extend the existing lists, members who are editors by default and can be made view-only, sharing by notification, a short code and a QR code that all end in an accept step, an optional list comment and per-book notes, the owner's manual or sorted order shown to everyone, and blocking a sender when declining. Work on the current branch without creating a feature branch.

## 2026-12-15: server synchronization, phase 3

Start phase 3: metadata sync (capture, applier, pull endpoint, auth, peer commands). Sub-step a: change capture.

Phase 3b: the change applier (per-field merge of received packets).

Phase 3c: HMAC peer authentication and the identity/changes endpoints.

Phase 3d: cluster:pull, cluster:peer and the scheduler entries.

Phase 4a: sync user accounts (password hashes and social ids included) and link accounts by email.

Phase 4b: sync user-owned rows (positions, progress, bookmarks, statuses, favorite authors, listening events).

Phase 4c: sync reading lists (items, members, invites) and listening goals.

Phase 5: push changes to peers (apply endpoint, push cursor, backoff, job and command).

Phase 6: archive transfer between peers (manifest, ranged files, fetch/send/missing command, disk guard, automatic fetch).

Phase 7a: conflict log for concurrent edits.

Phase 7b: detect deletes made without model events in the rescan.

Phase 7c: link independently imported books, authors, narrators, series, genres and publishers.

Phase 7d: replay/partition convergence tests, and hold packets that arrive before their records.

## 2026-12-15: release workflow

Update the workflow to use a develop branch and to tag releases and to deploy those releases automatically to the local proxmox server. (Chosen: the container pulls new releases with a timer; a merge of develop into main cuts the tag.)

## 2026-12-19: Wrapped finished-book count

The wrapped is showing that a user finished 53 books in October but it said they only finished 19 books of 152 books on the main stats page it shows 102 finished all were this year.

Books that were listened to more than 95% or within 5 minutes of finish should count as finished for all stats and history.

## 2026-12-26: importer roadmap, queue hand-off

Make sure the importer work lands on main and continue the roadmap.
