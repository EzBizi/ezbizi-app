<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jose + Shoval 2026-11-23: a project job can take several appointments,
 * each with its own crew and items: [{starts_at 'Y-m-d H:i' wall time,
 * crew, items}], earliest first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jobs', fn (Blueprint $t) => $t->json('appointments')->nullable());
    }

    public function down(): void
    {
        Schema::table('jobs', fn (Blueprint $t) => $t->dropColumn('appointments'));
    }
};
