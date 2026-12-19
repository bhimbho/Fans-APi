<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The report as it stood when the run finished. The next run deletes and
     * recreates the workload accounts, so a report can't be rebuilt later.
     */
    public function up(): void
    {
        Schema::table('workload_runs', function (Blueprint $table) {
            $table->text('report')->nullable()->after('finished_at');
        });
    }

    public function down(): void
    {
        Schema::table('workload_runs', function (Blueprint $table) {
            $table->dropColumn('report');
        });
    }
};
