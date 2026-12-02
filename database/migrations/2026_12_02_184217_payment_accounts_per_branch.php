<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A branch may be paid into its own bank (Jose, 2026-12-02: "One per branch"
 * for A-1 Chimney's state branches). A row with a franchise_id is that
 * branch's Stripe account; one without is the company's, which every branch
 * without its own uses (a brand with one bank).
 *
 * The composite unique is added before the old one goes, so company_id's
 * foreign key always has an index to stand on. MySQL treats NULLs as
 * distinct, so "one company-level row" is held by onboarding's lookup, not
 * by this index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->foreignUuid('franchise_id')->nullable()->after('company_id')->constrained()->cascadeOnDelete();
            $table->unique(['company_id', 'franchise_id']);
        });
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->dropUnique(['company_id']);
        });
    }

    public function down(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->unique('company_id');
        });
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'franchise_id']);
            $table->dropConstrainedForeignId('franchise_id');
        });
    }
};
