<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One row per upstream HTTP call: the source of truth for what happened. */
    public function up(): void
    {
        Schema::create('refresh_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('job_uuid')->nullable()->index();
            $table->unsignedInteger('job_attempt')->default(1);
            $table->unsignedInteger('attempt_no'); // upstream call number within this job run
            $table->string('handler', 16);
            $table->string('outcome', 32);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->bigInteger('revision')->nullable();
            $table->bigInteger('likes')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->unsignedInteger('peak_memory_kb')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['profile_id', 'created_at']);
            $table->index(['account_id', 'outcome']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_attempts');
    }
};
