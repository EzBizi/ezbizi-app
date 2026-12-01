<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Jobs already on the Project Management board count as having joined, so
 * the new "Joined Project Management" trigger fires only for jobs that join
 * from now on, not for every board job at once.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('jobs')->where('tags', 'like', '%DEPOSIT RECEIVED%')
            ->whereNotExists(fn ($q) => $q->from('project_board_messages')->whereColumn('job_id', 'jobs.id')->where('kind', 'entered'))
            ->select(['id', 'organization_id'])->orderBy('id')
            ->chunk(500, fn ($jobs) => DB::table('project_board_messages')->insert($jobs->map(fn ($j) => [
                'id' => (string) Str::uuid7(), 'organization_id' => $j->organization_id, 'job_id' => $j->id,
                'kind' => 'entered', 'for_date' => '', 'created_at' => now(),
            ])->all()));
    }

    public function down(): void
    {
        DB::table('project_board_messages')->where('kind', 'entered')->delete();
    }
};
