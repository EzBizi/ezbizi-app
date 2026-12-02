<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A review's job found by inference ("complaint"), not chosen by a person (desk 12-01), as leads.job_matched_by.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', fn (Blueprint $t) => $t->string('job_matched_by', 20)->nullable()->after('job_id'));
    }

    public function down(): void
    {
        Schema::table('reviews', fn (Blueprint $t) => $t->dropColumn('job_matched_by'));
    }
};
