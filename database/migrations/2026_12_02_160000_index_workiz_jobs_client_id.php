<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ReportJobs::copies() looks up a client's other jobs for every "jobs created" figure (12-01):
 * by client_id, so it has an index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workiz_jobs', function (Blueprint $table) {
            $table->index('client_id');
        });
    }

    public function down(): void
    {
        Schema::table('workiz_jobs', function (Blueprint $table) {
            $table->dropIndex(['client_id']);
        });
    }
};
