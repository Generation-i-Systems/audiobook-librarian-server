<?php

declare(strict_types=1);

return [
    /*
    | Capture changes to synced models into the sync_changes outbox. Leave off until the cluster tables are
    | migrated and sync_uuid values are backfilled (see docs/CLUSTER_SYNC.md).
    */
    'enabled' => (bool) env('CLUSTER_ENABLED', false),

    /*
    | Peers must be reached over HTTPS outside local/testing. Set true only for a trusted LAN link.
    */
    'allow_insecure' => (bool) env('CLUSTER_ALLOW_INSECURE', false),

    /*
    | Queue a push to the peers shortly after a change is captured. Pulling still runs every minute, so turning
    | this off only costs latency.
    */
    'push_on_change' => (bool) env('CLUSTER_PUSH_ON_CHANGE', true),

    /*
    | Archive transfer (peers in `archives` mode): keep this much disk free when downloading a book, and let the
    | scheduler fetch books whose files are missing here (at most this many per run).
    */
    'archive_min_free_gb' => (float) env('CLUSTER_ARCHIVE_MIN_FREE_GB', 20),

    'auto_fetch_archives' => (bool) env('CLUSTER_AUTO_FETCH_ARCHIVES', false),

    'auto_fetch_max_books' => (int) env('CLUSTER_AUTO_FETCH_MAX_BOOKS', 5),

    'push_delay_seconds' => (int) env('CLUSTER_PUSH_DELAY_SECONDS', 5),
];
