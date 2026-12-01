<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a data sync last finished reading the account (Facebook Ads first).
 * Not last_reached_at: the daily health check stamps that, so a sync that stopped
 * would still look fresh (Reports re-audit, 2026-12-01).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_connections', fn (Blueprint $table) => $table->timestamp('synced_at')->nullable()->after('last_checked_at'));
    }

    public function down(): void
    {
        Schema::table('social_connections', fn (Blueprint $table) => $table->dropColumn('synced_at'));
    }
};
