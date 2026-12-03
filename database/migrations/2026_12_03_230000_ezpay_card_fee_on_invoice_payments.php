<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EzPay's card fee to the customer (Jose, 2026-12-03): what an online payment
 * carried on top of the invoice, and how much of it went back because the
 * card turned out to be debit or prepaid, where the law forbids the fee.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->unsignedInteger('card_fee_cents')->default(0)->after('fee_cents');
            $table->unsignedInteger('card_fee_refunded_cents')->default(0)->after('card_fee_cents');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->dropColumn(['card_fee_cents', 'card_fee_refunded_cents']);
        });
    }
};
