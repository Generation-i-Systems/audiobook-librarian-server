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

    'push_delay_seconds' => (int) env('CLUSTER_PUSH_DELAY_SECONDS', 5),
];
