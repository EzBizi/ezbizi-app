<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When each step was reached (Jose 12-04, the suggestion timeline): {step: ISO time}. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suggestions', function (Blueprint $table) {
            $table->json('steps')->nullable()->after('release_version');
        });
    }

    public function down(): void
    {
        Schema::table('suggestions', fn (Blueprint $t) => $t->dropColumn('steps'));
    }
};
