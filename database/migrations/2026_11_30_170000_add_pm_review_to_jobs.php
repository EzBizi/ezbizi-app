<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jose's PM flow (2026-11-23): the PM's quality review and financials
 * sign-off, {quality: {at, by, note}, financials: {at, by, note}}; a board
 * job is Done only with both (DoneGate).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jobs', fn (Blueprint $t) => $t->json('pm_review')->nullable());
    }

    public function down(): void
    {
        Schema::table('jobs', fn (Blueprint $t) => $t->dropColumn('pm_review'));
    }
};
