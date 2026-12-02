<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How and why somebody left (BambooHR review #2). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employment_events', function (Blueprint $table) {
            $table->string('end_type', 32)->nullable()->after('occurred_on');
            $table->string('reason', 100)->nullable()->after('end_type');
            $table->boolean('rehire_eligible')->nullable()->after('reason');
            $table->text('comment')->nullable()->after('rehire_eligible');
        });
    }

    public function down(): void
    {
        Schema::table('employment_events', function (Blueprint $table) {
            $table->dropColumn(['end_type', 'reason', 'rehire_eligible', 'comment']);
        });
    }
};
