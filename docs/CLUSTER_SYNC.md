# Server clustering (application-layer sync)

Status: phases 1-6 (archive transfer included), 1-4 (identity, clock, capture, applier, signed feed, pull and peer commands, accounts, user rows, lists and goals) are implemented. Decisions (confirmed 2026-12-12): sync UUIDs for identity, per-field
last-writer-wins, pull with cursors plus push on change, archive transfer both on demand and automatic.

Each server keeps its **own database** and exchanges change packets with its peers. Nothing below needs a shared
database, so it replaces the shared-DB setup in [PROXMOX.md](PROXMOX.md).

## Modes

| Mode | Book files | What syncs |
| --- | --- | --- |
| `metadata` | kept in sync outside the app (NFS, rsync, Syncthing) | library metadata and user data. A book whose files are not on disk is reported, not fetched. |
| `archives` | moved by the app | everything in `metadata`, plus book archives downloaded from or uploaded to a peer, imported through the normal import service. |

The mode is per peer (`cluster_peers.mode`). Archive transfer can run on demand (admin command/UI) or automatically
(`CLUSTER_AUTO_FETCH`), with a disk-space guard.

## Identity

Auto-increment ids differ per server, so every synced table gets a nullable, unique `sync_uuid` (UUID). Packets only
carry UUIDs; local ids never leave the server. Pivot rows (`author_book`, `book_narrator`, `book_genre`,
`book_series`, `book_tags`) have no identity of their own and travel as arrays of UUIDs inside the owning book's
packet. UUIDs are assigned on create (trait `HasSyncUuid`) and backfilled in chunks by `cluster:backfill-uuids`
(never inside a migration, so a large table cannot lock the live database).

Users are matched across servers by `sync_uuid`; the first time two servers meet, `cluster:link-users` pairs
accounts by email and stamps the same UUID on both sides.

## Clock and conflicts

Every change carries a hybrid logical clock (HLC): `<unix ms, 13 digits>-<counter, 5 digits>-<server id>`. It sorts as
a string, survives clock skew (a received timestamp ahead of the local clock advances the local clock) and breaks
ties by server id. Conflicts resolve **per field**: the field with the greatest HLC wins. A delete is a tombstone with
its own HLC; a later edit resurrects. Losing writes are logged (`sync_conflicts`), not silently dropped.

## Packets

A packet is one JSON object per changed record:

```json
{
  "id": "change uuid",
  "entity": "books",
  "uuid": "record sync_uuid",
  "op": "upsert | delete",
  "hlc": "0001797043971000-00003-srvA",
  "origin": "server uuid",
  "fields": {"title": ["New title", "0001797043971000-00003-srvA"]},
  "relations": {"authors": ["uuid", "uuid"], "genres": ["uuid"]}
}
```

`fields` holds a clock per field, so a receiver can merge field by field. Applying a packet is idempotent (same
`id` twice is a no-op) and never re-emits the change to the peer it came from.

## Change capture

Model observers write a row to `sync_changes` (an outbox with a local auto-increment cursor) for every create,
update and soft delete of a synced model. A delete is the `deleted_at` field changing (no separate `delete` op), so a
later restore wins by clock like any other field; hard deletes are not synced. Capture is off unless
`CLUSTER_ENABLED=true`. Each field's latest clock is kept in `sync_field_clocks` (relations as `@name` with a hash of
their value). Pivot attach/detach raises no model event, so a book's relation sets are re-checked whenever the book is
saved and by `cluster:rescan`; run it from the scheduler to catch attach-only edits. Related records are recorded
before the book that points to them, so a peer applying in cursor order always knows them. Writes done by the sync applier are
flagged so they are not captured again. Bulk query-builder writes that bypass models are not captured; the importer
and repair commands use models, and `cluster:rescan` re-emits a table by comparing hashes for anything else.

### Hard deletes of records with a sync_uuid

Reading lists and goals are removed for good rather than soft deleted. Their delete is recorded as `_deleted`, applied
with the same rule as keyed records (delete when that clock is newer than every other clock), and stored even when the
record was never seen here, so an older create that arrives later cannot bring it back.

### Keyed records (no sync_uuid)

Large or composite-key tables are not given a `sync_uuid`. Their identity is a UUIDv5 of the entity name and key values
(`user`, `book` as sync UUIDs, plus device id or string id), and the packet carries the key values in `keys` so the
receiver can find or create the row. A hard delete is recorded as a `_deleted` pseudo-field; the row is deleted when
that clock is newer than every other clock of the record, and a later write brings it back. Rows whose key is
incomplete (no user, book or device) are skipped. Limits: deletes through the query builder (as positions cleanup does)
raise no model event; for entities that sync hard deletes `cluster:rescan` finds the vanished rows and records the deletion, but positions are not covered; and a change for a row this server lacks is held until the row arrives.

## Delivery order

Packets from different servers can arrive in any order. A packet whose record or referenced records are not here yet
is stored in `sync_pending_changes` and retried after each pull and pushed batch, so results converge regardless of
order or duplicates. Packets whose records never arrive are pruned after 30 days (`cluster:pending --prune`).

## Linking independently built databases

Two servers that each imported the same library have different sync UUIDs for the same author or book. Before the
first rescan, run `cluster:link-records <peer> --dry-run` and then without `--dry-run` on one server (accounts use
`cluster:link-users`). Books match by directory path, everything else by name (case-insensitive); keys that occur twice
on either side are skipped and left to arrive as separate records. The command refuses once changes were captured
because the outbox refers to records by UUID.

## Transport

- **Pull (the safety net):** `GET /api/v1/cluster/changes?cursor=N&limit=500` returns packets after the peer's
  cursor; the scheduler runs `cluster:pull` each minute for each peer and stores the new cursor only after a batch
  applies.
- **Push (latency):** after a captured change, a queued job POSTs the packet batch to
  `/api/v1/cluster/apply` on each peer, with backoff. A failed push is harmless: the peer pulls it later. Each peer has a push cursor over this server's own
  outbox (applied changes are never in it) that moves only after the peer accepted a page; failures back off 30 s,
  60 s, ... up to an hour. The job is queued once per burst (`CLUSTER_PUSH_DELAY_SECONDS`) and needs a queue worker;
  `cluster:push` runs every minute from the scheduler as the safety net.
- **Auth:** peers register the same shared secret on both servers (`cluster:peer:add`). Requests carry
  `X-Cluster-Server`, `X-Cluster-Timestamp` and `X-Cluster-Signature`, where the signature is
  `HMAC-SHA256(secret, METHOD \n path-with-sorted-query \n timestamp \n sha256(body))`; the receiver finds the peer by
  trying each enabled peer's secret (`VerifyClusterPeer`). Requests are accepted within a five-minute window; the secret is stored
  encrypted. HTTPS is required outside `local`.

## Archives

`GET /api/v1/cluster/books/{uuid}/archive` streams a tar of the book directory (range requests supported) with a
manifest of file names, sizes and hashes; `POST` to the same path accepts one. Receiving a book archive goes through
the import service (never raw file moves), verifies hashes, honours the receiving server's directory confirmation
rules, and records the result. Books whose metadata is synced but whose files are absent are listed as
`remote only` and can be fetched individually or in bulk.

## Setting up two servers (metadata mode)

1. On each server: migrate, set `CLUSTER_ENABLED=true`, run `cluster:backfill-uuids`.
2. On server A: `php artisan cluster:peer add b https://b.example` and note the printed secret.
3. On server B: `php artisan cluster:peer add a https://a.example --secret=<that secret>`.
4. On the server that will adopt the other's account ids: `php artisan cluster:link-users <peer> --dry-run`, then without
   `--dry-run`. Then run `cluster:rescan` on both, and
   `php artisan cluster:pull --dry-run` on either side to check reachability, then `cluster:pull`; the scheduler repeats it
   every minute. Servers that started from separate imports of the same library hold the same books under different
   UUIDs and would duplicate them; start the second server from a copy of the first server's database (which carries
   the UUIDs) or wait for the linking step planned in phase 7.
5. Applied changes are not re-emitted, so use a full mesh (every server peers with every other), not a chain.

## Phases

1. **Foundation (done):** `sync_uuid` on books, authors, narrators, series, genres, publishers and users
   (`HasSyncUuid`, `SyncedTables`), `php artisan cluster:backfill-uuids [--table=] [--chunk=] [--dry-run]`, and the
   `HybridLogicalClock`. Run the backfill once after migrating; it is chunked and safe to repeat.
2. **Server identity and peers (done):** `cluster_state` (server id, last clock), `cluster_peers`, `sync_changes` outbox, `ClusterClock` (`nextStamp()`, `observe()`), models `ClusterPeer` (secret encrypted), `SyncChange`.
3. **Metadata sync:** (a) capture observers, `sync_field_clocks`, `cluster:rescan` (done); (b) `ChangeApplier` with per-field
   merge (done); (c) signed auth and the `identity`/`changes` endpoints (done); (d) `cluster:pull` and `cluster:peer` (done). 
4. **User data:** (a) accounts, including password hashes and social ids (decided 2026-12-15), plus `cluster:link-users` (done); (b) keyed rows: positions, progress, bookmarks, statuses, favorite authors, listening events (done); (c) reading lists (with items, members and invites) and listening goals (done). Lists and goals carry a `sync_uuid`; items, members and invites use keyed identities (list + book, user or code); hard deletes of lists and goals travel as `_deleted`. A goal's playlist link is not synced until playlists are.
5. **Push:** queued push job, `cluster:push`, per-peer push cursor, backoff and error shown by `cluster:peer list` (done).
6. **Archives:** manifest and ranged file endpoints, `cluster:archive missing|fetch|send`, disk guard, optional hourly automatic fetch (done). Transfers are per file (resumable, SHA-256 verified) rather than one tar, so a multi-GB book can resume after a failure.
7. **Hardening:** conflict log (done: `sync_conflicts`, `cluster:conflicts`; an admin web view is not built),  `cluster:rescan`, replay and partition tests.

## Risks and untestable areas

Tracked in `UNTESTABLE_REGRESSIONS.md`: real two-server behaviour over a network, clock skew in production,
large-table backfill time on the live database, archive transfer of multi-GB books, and NFS/rsync races between
external file sync and the importer.
