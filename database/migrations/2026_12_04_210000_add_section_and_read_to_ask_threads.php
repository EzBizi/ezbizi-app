<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** EzAI's sidebar (Jose 12-04, A): the section a conversation sits in, and when its owner last read it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ask_threads', function (Blueprint $table) {
            $table->string('section', 40)->nullable()->after('archived_at');
            $table->timestamp('last_read_at')->nullable()->after('section');
        });
        // What is already there has been seen: no dots on every old conversation.
        DB::table('ask_threads')->update(['last_read_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('ask_threads', fn (Blueprint $t) => $t->dropColumn(['section', 'last_read_at']));
    }
};
