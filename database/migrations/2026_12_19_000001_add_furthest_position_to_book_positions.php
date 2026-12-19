<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Additive only: the furthest position a device ever reported for a book and when, so a book
     * listened to the end still counts as finished after the player rewinds it. Existing rows are
     * filled by `php artisan stats:backfill-furthest-positions`.
     */
    public function up(): void
    {
        Schema::table('book_positions', function (Blueprint $table): void {
            if (! Schema::hasColumn('book_positions', 'furthest_position_ms')) {
                $table->unsignedBigInteger('furthest_position_ms')->nullable();
            }
            if (! Schema::hasColumn('book_positions', 'furthest_position_at_ms')) {
                $table->unsignedBigInteger('furthest_position_at_ms')->nullable();
            }
        });
    }

    public function down(): void
    {
        // Intentionally empty: never drop columns that may hold live listening data.
    }
};
