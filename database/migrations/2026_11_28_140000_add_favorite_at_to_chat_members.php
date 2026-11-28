<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** WhatsApp's Favorites filter (Jose's reference, 11-28): a chat I starred as a favorite. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_members', function (Blueprint $table) {
            $table->timestamp('favorite_at')->nullable()->after('pinned_at');
        });
    }

    public function down(): void
    {
        Schema::table('chat_members', function (Blueprint $table) {
            $table->dropColumn('favorite_at');
        });
    }
};
