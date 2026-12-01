<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ask EzBizi (Jose, 2026-12-01, design 220 A): one row per conversation. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ask_threads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('user_id');
            $table->string('title', 120);
            // ponytail: messages as JSON on the thread; a table when threads grow past ~100 turns.
            $table->json('messages');
            $table->uuid('suggestion_id')->nullable();
            $table->timestamps();

            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('suggestion_id')->references('id')->on('suggestions')->nullOnDelete();
            $table->index(['user_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ask_threads');
    }
};
