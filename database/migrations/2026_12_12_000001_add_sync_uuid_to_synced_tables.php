<?php

declare(strict_types=1);

use App\Services\Cluster\SyncedTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Additive only: a nullable, unique sync_uuid per synced table. Existing rows are filled by
     * `php artisan cluster:backfill-uuids`, never here, so a large table cannot lock the live database.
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
