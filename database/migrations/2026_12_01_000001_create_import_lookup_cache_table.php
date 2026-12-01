<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additive: a new table holding pre-computed (temporary) import lookup results keyed on source path.
// Nothing existing is changed or dropped.
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('import_lookup_cache')) {
            return;
        }

        Schema::create('import_lookup_cache', function (Blueprint $table) {
            $table->id();
            $table->char('path_hash', 64)->unique();
            $table->text('path');
            $table->char('fingerprint', 40);
            $table->string('variant', 191);
            // pending (queued for the worker) | running (worker) | foreground (import took it) | complete
            $table->string('status', 16)->default('pending');
            $table->unsignedTinyInteger('percent')->default(0);
            $table->string('stage', 32)->nullable();
            $table->string('message', 255)->nullable();
            // Process currently responsible for the row; a dead owner marks an abandoned row.
            $table->unsignedInteger('owner_pid')->nullable();
            $table->longText('result')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Intentionally not destructive: the table is left in place.
    }
};
