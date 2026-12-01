<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Self-service change requests (UI spec 2026-12-01 §7). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_change_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32);
            $table->text('value'); // encrypted JSON
            $table->text('note')->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignUuid('approver_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('deny_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'status']);
            $table->index(['approver_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_change_requests');
    }
};
