<?php

declare(strict_types=1);

return [
    /*
    | Capture changes to synced models into the sync_changes outbox. Leave off until the cluster tables are
    | migrated and sync_uuid values are backfilled (see docs/CLUSTER_SYNC.md).
    */
    'enabled' => (bool) env('CLUSTER_ENABLED', false),
];
