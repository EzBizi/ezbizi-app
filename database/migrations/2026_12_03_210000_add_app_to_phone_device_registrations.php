<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which app registered the device (12-03 coexistence review): EzBizi and
 * EzCall on one phone are two registrations, and a call must ring one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_device_registrations', fn (Blueprint $table) => $table->string('app', 16)->nullable()->after('platform'));
    }

    public function down(): void
    {
        Schema::table('phone_device_registrations', fn (Blueprint $table) => $table->dropColumn('app'));
    }
};
