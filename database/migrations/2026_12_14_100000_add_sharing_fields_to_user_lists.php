<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Shared book lists: a list-level comment and the owner's chosen sort mode on the list, and per-book
// order, author and open note on each item. All additive and nullable (or defaulted), so existing
// lists keep working unchanged. Timestamps stay epoch milliseconds like the rest of these tables.
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('user_lists', function (Blueprint $table) {
            $table->text('description')->nullable();
            $table->string('sort_mode', 16)->default('added');
        });

        Schema::table('user_list_items', function (Blueprint $table) {
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_list_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('added_by');
            $table->dropColumn(['position', 'note', 'updated_at']);
        });

        Schema::table('user_lists', function (Blueprint $table) {
            $table->dropColumn(['description', 'sort_mode']);
        });
    }
};
