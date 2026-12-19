<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('username')->unique();

            // Profile data from upstream.
            $table->string('name')->nullable();
            $table->text('about')->nullable();
            $table->string('avatar_url', 2048)->nullable();
            $table->string('header_url', 2048)->nullable();
            $table->unsignedInteger('posts_count')->nullable();
            $table->unsignedInteger('photos_count')->nullable();
            $table->unsignedInteger('videos_count')->nullable();
            $table->bigInteger('likes')->nullable();
            $table->boolean('is_verified')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->jsonb('extra')->nullable();

            // The last accepted upstream revision.
            $table->bigInteger('revision')->nullable();

            // Refresh bookkeeping, kept separate so attempts, successes and
            // failures can be told apart.
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->text('last_failure_reason')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('next_refresh_at')->nullable()->index();
            $table->timestamp('refresh_pending_since')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};
