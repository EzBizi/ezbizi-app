<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why a call was taken out of its person's rating (Jose, 2026-12-02: Rayna's
 * headset broke mid-call). The call report shows it beside the call.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('call_report_overrides', function (Blueprint $table) {
            $table->string('reason', 255)->nullable()->after('value');
        });
    }

    public function down(): void
    {
        Schema::table('call_report_overrides', function (Blueprint $table) {
            $table->dropColumn('reason');
        });
    }
};
