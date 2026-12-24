<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('sync_pending_changes')) {
            return;
        }

        Schema::create('sync_pending_changes', function (Blueprint $table): void {
            $table->id();
            $table->char('change_uuid', 40)->unique();
            $table->string('entity', 64);
            $table->char('record_uuid', 36);
            $table->longText('packet');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['entity', 'record_uuid']);
        });
    }

    public function down(): void
    {
        // Intentionally empty: additive only.
    }
};
