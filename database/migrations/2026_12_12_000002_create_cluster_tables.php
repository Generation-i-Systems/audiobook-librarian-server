<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('cluster_state')) {
            Schema::create('cluster_state', function (Blueprint $table): void {
                $table->id();
                $table->char('server_id', 36)->unique();
                $table->string('last_hlc', 80)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('cluster_peers')) {
            Schema::create('cluster_peers', function (Blueprint $table): void {
                $table->id();
                $table->char('uuid', 36)->nullable()->unique();
                $table->string('name')->unique();
                $table->string('url');
                $table->text('secret');
                $table->string('mode', 16)->default('metadata');
                $table->unsignedBigInteger('pull_cursor')->default(0);
                $table->boolean('enabled')->default(true);
                $table->timestamp('last_pulled_at')->nullable();
                $table->timestamp('last_pushed_at')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('sync_changes')) {
            Schema::create('sync_changes', function (Blueprint $table): void {
                $table->id();
                $table->char('change_uuid', 36)->unique();
                $table->string('entity', 64);
                $table->char('record_uuid', 36);
                $table->string('op', 16);
                $table->string('hlc', 80);
                $table->char('origin', 36);
                $table->json('payload');
                $table->timestamp('created_at')->nullable();
                $table->index(['entity', 'record_uuid']);
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: sync state is never dropped automatically.
    }
};
