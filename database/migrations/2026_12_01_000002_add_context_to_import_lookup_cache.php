<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additive: one nullable column holding the file tags read during lookup, so the importer does not
// re-read large audio files. Nothing existing is changed or dropped.
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('import_lookup_cache', function (Blueprint $table) {
            if (!Schema::hasColumn('import_lookup_cache', 'context')) {
                $table->longText('context')->nullable()->after('result');
            }
        });
    }

    public function down(): void
    {
        // Intentionally not destructive: the column is left in place.
    }
};
