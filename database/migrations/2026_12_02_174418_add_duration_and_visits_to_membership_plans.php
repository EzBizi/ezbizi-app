<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Service plans (Eve, 2026-12-02: "the plans that our technician need to sell
 * to our clients"), Workiz's plan templates: a duration and a number of visits
 * per plan. The defaults are what every plan was until now: a year, one visit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_plans', function (Blueprint $table) {
            $table->unsignedSmallInteger('duration_months')->default(12)->after('billing');
            $table->unsignedSmallInteger('visits_per_plan')->default(1)->after('duration_months');
        });
    }

    public function down(): void
    {
        Schema::table('membership_plans', function (Blueprint $table) {
            $table->dropColumn(['duration_months', 'visits_per_plan']);
        });
    }
};
