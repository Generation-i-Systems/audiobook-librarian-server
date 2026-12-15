<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('sync_field_clocks')) {
            return;
        }

        Schema::create('sync_field_clocks', function (Blueprint $table): void {
            $table->id();
            $table->string('entity', 64);
            $table->char('record_uuid', 36);
            $table->string('field', 64);
            $table->string('hlc', 80);
            $table->char('value_hash', 40)->nullable();
            $table->unique(['entity', 'record_uuid', 'field']);
        });
    }

    public function down(): void
    {
        // Intentionally empty: sync state is never dropped automatically.
    }
};
