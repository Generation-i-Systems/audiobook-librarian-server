<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('cluster_peers') || Schema::hasColumn('cluster_peers', 'push_cursor')) {
            return;
        }

        Schema::table('cluster_peers', function (Blueprint $table): void {
            $table->unsignedBigInteger('push_cursor')->default(0);
            $table->unsignedInteger('push_failures')->default(0);
            $table->timestamp('next_push_at')->nullable();
            $table->text('last_push_error')->nullable();
        });
    }

    public function down(): void
    {
        // Intentionally empty: additive only.
    }
};
