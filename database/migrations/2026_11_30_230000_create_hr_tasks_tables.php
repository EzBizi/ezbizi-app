<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Onboarding and offboarding task lists (BambooHR review #1, Jose 2026-11-30).
 * A template says what to do for whom; starting a list copies the matching
 * templates onto the person as tasks with a real assignee and due date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_task_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('company_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // onboarding | offboarding
            $table->string('name', 160);
            $table->string('description', 2000)->nullable();
            $table->string('assignee_type', 16); // person | manager | role | user
            $table->foreignUuid('assignee_role_id')->nullable()->constrained('roles')->nullOnDelete();
            $table->foreignUuid('assignee_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->integer('due_offset_days')->nullable(); // null = no due date; days from the start or end date
            $table->foreignUuid('filter_role_id')->nullable()->constrained('roles')->nullOnDelete();
            $table->foreignUuid('filter_franchise_id')->nullable()->constrained('franchises')->nullOnDelete();
            $table->string('filter_hours_type', 16)->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['organization_id', 'kind']);
        });

        Schema::create('hr_tasks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete(); // who the task is about
            $table->foreignUuid('template_id')->nullable()->constrained('hr_task_templates')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('name', 160);
            $table->string('description', 2000)->nullable();
            $table->foreignUuid('assignee_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignUuid('completed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('overdue_announced_at')->nullable();
            $table->timestamps();
            // Starting a list twice never doubles a step.
            $table->unique(['user_id', 'template_id']);
            $table->index(['organization_id', 'completed_at', 'due_on']);
            $table->index('assignee_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_tasks');
        Schema::dropIfExists('hr_task_templates');
    }
};
