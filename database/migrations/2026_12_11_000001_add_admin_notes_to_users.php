<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Additive only: nullable free-text notes about a user, visible to admins only.
     */
    public function up(): void
    {
        if (Schema::hasColumn('users', 'admin_notes')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->text('admin_notes')->nullable();
        });
    }

    public function down(): void
    {
        // Intentionally empty: never drop a column that may hold live user data.
    }
};
