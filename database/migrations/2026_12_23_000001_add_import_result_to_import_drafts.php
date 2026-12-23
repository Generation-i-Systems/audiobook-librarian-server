<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additive: one nullable JSON column holding how a queued draft's import ended
// (imported book, skipped, needs_attention reason or failure). Nothing existing is changed or dropped.
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('import_drafts', function (Blueprint $table) {
            if (!Schema::hasColumn('import_drafts', 'import_result')) {
                $table->json('import_result')->nullable()->after('evidence_requests');
            }
        });
    }

    public function down(): void
    {
        // Intentionally not destructive: the column is left in place.
    }
};
