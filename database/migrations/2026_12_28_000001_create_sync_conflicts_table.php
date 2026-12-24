<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('sync_conflicts')) {
            return;
        }

        Schema::create('sync_conflicts', function (Blueprint $table): void {
            $table->id();
            $table->string('entity', 64);
            $table->char('record_uuid', 36);
            $table->string('field', 64);
            $table->json('kept_value')->nullable();
            $table->json('lost_value')->nullable();
            $table->string('kept_hlc', 64);
            $table->string('lost_hlc', 64);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['entity', 'record_uuid']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        // Intentionally empty: additive only.
    }
};
