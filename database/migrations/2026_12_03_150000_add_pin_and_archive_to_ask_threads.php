<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** EzAI's conversation menu (Jose 12-03): pinned stay on top, archived fold away. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ask_threads', function (Blueprint $table) {
            $table->timestamp('pinned_at')->nullable()->after('release_version');
            $table->timestamp('archived_at')->nullable()->after('pinned_at');
        });
    }

    public function down(): void
    {
        Schema::table('ask_threads', fn (Blueprint $t) => $t->dropColumn(['pinned_at', 'archived_at']));
    }
};
