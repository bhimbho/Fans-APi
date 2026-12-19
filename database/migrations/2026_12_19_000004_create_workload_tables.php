<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Repeatable workload runs and the queue samples taken during them. */
    public function up(): void
    {
        Schema::create('workload_runs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('mode', 16);
            $table->jsonb('settings');
            $table->timestamp('started_at', 3);
            $table->timestamp('finished_at', 3)->nullable();
            $table->timestamps();
        });

        Schema::create('queue_samples', function (Blueprint $table) {
            $table->id();
            $table->string('run_id')->index();
            $table->timestamp('sampled_at', 3);
            $table->unsignedInteger('waiting');
            $table->unsignedInteger('delayed_due');
            $table->unsignedInteger('delayed_total');
            $table->unsignedInteger('reserved');
            $table->unsignedInteger('oldest_waiting_age_ms')->nullable();
            // {account_id: age_ms}: a cooled-down account's held jobs must not hide another's wait
            $table->jsonb('oldest_waiting_age_ms_by_account')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_samples');
        Schema::dropIfExists('workload_runs');
    }
};
