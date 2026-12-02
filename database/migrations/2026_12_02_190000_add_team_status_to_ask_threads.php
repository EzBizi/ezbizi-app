<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ez AI relays to the EzBizi team (Jose 12-02): the team's status on each thread. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ask_threads', function (Blueprint $table) {
            $table->string('status', 20)->nullable()->after('suggestion_id');
            $table->string('release_version', 20)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('ask_threads', fn (Blueprint $t) => $t->dropColumn(['status', 'release_version']));
    }
};
