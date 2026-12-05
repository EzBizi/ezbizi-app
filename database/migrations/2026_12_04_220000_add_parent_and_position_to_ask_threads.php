<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** EzAI's branches and order (Jose 12-04, sidebar A): the conversation one came from or sits under, and where it sits. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ask_threads', function (Blueprint $table) {
            $table->uuid('parent_id')->nullable()->after('section');
            $table->unsignedInteger('position')->nullable()->after('parent_id');
        });
    }

    public function down(): void
    {
        Schema::table('ask_threads', fn (Blueprint $t) => $t->dropColumn(['parent_id', 'position']));
    }
};
