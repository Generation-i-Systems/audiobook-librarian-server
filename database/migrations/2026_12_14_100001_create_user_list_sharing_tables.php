<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Who a list is shared with (a pending or accepted membership with an editor or viewer role) and the
// short codes an owner hands out (also carried by QR codes). Timestamps are epoch milliseconds.
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('user_list_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_list_id')->constrained('user_lists')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16)->default('editor');
            $table->string('status', 16)->default('pending');
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('invited_via', 16)->default('notification');
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('accepted_at')->nullable();
            $table->unique(['user_list_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('user_list_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_list_id')->constrained('user_lists')->cascadeOnDelete();
            $table->string('code', 16)->unique();
            $table->string('role', 16)->default('editor');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('expires_at');
            $table->unsignedBigInteger('revoked_at')->nullable();
            $table->unsignedInteger('use_count')->default(0);
            $table->unsignedBigInteger('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_list_invites');
        Schema::dropIfExists('user_list_members');
    }
};
