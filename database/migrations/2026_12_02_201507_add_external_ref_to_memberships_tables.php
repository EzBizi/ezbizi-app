<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Service plans imported from Workiz (Eve, 2026-12-02): each plan and each
 * subscription remembers the Workiz id it came from, so the import can run
 * again without duplicating anything.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['membership_plans', 'memberships'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('external_ref', 64)->nullable();
                $table->unique(['organization_id', 'external_ref']);
            });
        }
    }

    public function down(): void
    {
        foreach (['membership_plans', 'memberships'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropUnique($name.'_organization_id_external_ref_unique');
                $table->dropColumn('external_ref');
            });
        }
    }
};
