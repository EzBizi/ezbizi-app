<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Titles ("sub roles", Jose 2026-12-04): a name under one role, such as CEO
 * under Administrator. Names only; the role still decides access.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_titles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('role_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->timestamps();
            $table->unique(['role_id', 'name']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignUuid('role_title_id')->nullable()->constrained('role_titles')->nullOnDelete();
        });

        // A role may sit under one of its manager's titles (the CEO card).
        Schema::table('roles', function (Blueprint $table) {
            $table->foreignUuid('reports_to_title_id')->nullable()->after('reports_to_role_id')
                ->constrained('role_titles')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('roles', fn (Blueprint $t) => $t->dropConstrainedForeignId('reports_to_title_id'));
        Schema::table('users', fn (Blueprint $t) => $t->dropConstrainedForeignId('role_title_id'));
        Schema::dropIfExists('role_titles');
    }
};
