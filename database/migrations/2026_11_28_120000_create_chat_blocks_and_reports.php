<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chat's Block and Report (App Review guideline 1.2, 11-28): a person can
 * block a colleague (their messages and calls stop reaching them) and report
 * a message (to the organization's administrators and to EzBizi).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_blocks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('blocked_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'blocked_user_id']);
            $table->index('blocked_user_id');
        });

        Schema::create('chat_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('chat_message_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('sender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 20);
            $table->string('note', 1000)->nullable();
            // What the message said when it was reported: the sender may delete it.
            $table->text('body')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('reviewed_by', 191)->nullable();
            $table->timestamps();

            $table->unique(['chat_message_id', 'reporter_id']);
            $table->index(['reviewed_at', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_reports');
        Schema::dropIfExists('chat_blocks');
    }
};
