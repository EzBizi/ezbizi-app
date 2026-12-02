<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Twilio push credentials for the companion apps (EzCall, 12-02), keyed
 * "{platform}.{app}" (e.g. "ios.ezcall"). A PushCredential is per bundle, so
 * EzCall's iPhone cannot ring with EzBizi's. EzBizi keeps its two columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_connections', function (Blueprint $table) {
            $table->json('push_credentials')->nullable()->after('push_credential_android_sid');
        });
    }

    public function down(): void
    {
        Schema::table('phone_connections', function (Blueprint $table) {
            $table->dropColumn('push_credentials');
        });
    }
};
