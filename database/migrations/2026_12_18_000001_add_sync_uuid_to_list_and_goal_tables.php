<?php

declare(strict_types=1);

use App\Services\Cluster\SyncedTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Additive only: gives the list and goal tables a nullable, unique sync_uuid when an earlier run of the sync_uuid
     * migration predates them. Rows are filled by `php artisan cluster:backfill-uuids`.
     */
    public function up(): void
    {
        foreach (SyncedTables::names() as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'sync_uuid')) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->char('sync_uuid', 36)->nullable()->unique();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: never drop a column that may hold live identifiers.
    }
};
