<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each payee's Stripe Terminal location (EzTech Take payment, 2026-12-04):
 * made once, kept, and handed to the app with every connection token so its
 * readers and Tap to Pay take money into that payee's account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->string('terminal_location_id', 64)->nullable()->after('stripe_account_id');
        });
    }

    public function down(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->dropColumn('terminal_location_id');
        });
    }
};
