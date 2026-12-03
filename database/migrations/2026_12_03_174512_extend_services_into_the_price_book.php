<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Services catalogue becomes the Price book (Eve, 2026-12-03, via the desk):
 * one list of what A-1 sells, used by estimates, invoices and job lines.
 * Extended rather than a new table, so the 45 services already here keep
 * their ids, numbers, photos and the job lines that point at them.
 *
 * Additive only. Every new column is nullable or defaulted to what an
 * existing row already means: a service, active, not taxable, not bookable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->string('type', 16)->default('service')->after('name');
            $table->unsignedBigInteger('cost_minor')->nullable()->after('price_minor');
            $table->string('brand', 191)->nullable();
            $table->string('model', 191)->nullable();
            $table->boolean('taxable')->default(false);
            $table->boolean('bookable')->default(false);
            $table->boolean('active')->default(true);
            $table->foreignUuid('inventory_item_id')->nullable()
                ->constrained('inventory_items')->nullOnDelete();
            // Where an imported row came from: the Workiz connection (one per
            // branch account) and that account's ITM- id. Unique together, so a
            // re-run updates instead of duplicating.
            $table->uuid('workiz_connection_id')->nullable();
            $table->string('workiz_id', 64)->nullable();
            $table->unique(['workiz_connection_id', 'workiz_id']);
            $table->index(['organization_id', 'active']);
        });
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->dropUnique(['workiz_connection_id', 'workiz_id']);
            $table->dropIndex(['organization_id', 'active']);
            $table->dropConstrainedForeignId('inventory_item_id');
            $table->dropColumn(['type', 'cost_minor', 'brand', 'model', 'taxable', 'bookable', 'active', 'workiz_connection_id', 'workiz_id']);
        });
    }
};
