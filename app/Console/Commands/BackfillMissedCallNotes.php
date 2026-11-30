<?php

namespace App\Console\Commands;

use App\Models\Automation;
use App\Models\AutomationEvent;
use App\Models\Organization;
use App\Models\Task;
use App\Models\TaskUpdate;
use App\Models\User;
use App\Support\Automations\ActionRunner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Row 74 (Jose 11-30), once: every OPEN call-back task a missed-call rule made
 * before the "Missed call at …" update existed gets one, its owners mentioned.
 * The call's own time is not kept on the task, so the time is when the rule
 * made it (the rule runs within minutes of the call). Owners are tagged, not
 * rung: a bell per old task would bury today's. Safe to run again: a
 * task that already has the update is skipped.
 */
class BackfillMissedCallNotes extends Command
{
    protected $signature = 'ezbizi:backfill-missed-call-notes {--dry-run}';

    protected $description = 'Post the "Missed call at" update on open call-back tasks that lack one (row 74)';

    public function handle(TenantContext $tenant, ActionRunner $runner): int
    {
        $done = 0;
        foreach (Organization::query()->get() as $org) {
            $tenant->run($org, function () use ($org, $runner, &$done) {
                $rules = Automation::query()->withoutGlobalScopes()->where('organization_id', $org->id)->whereIn('trigger_key', ActionRunner::MISSED_CALL_EVENTS)->get()->keyBy('id');
                Task::query()->withoutGlobalScopes()->where('organization_id', $org->id)->whereIn('created_by_automation_id', $rules->keys())->whereNull('completed_at')
                    ->whereNotExists(fn ($q) => $q->from('task_updates')->whereColumn('task_updates.task_id', 'tasks.id')->whereNull('task_updates.deleted_at')->where('task_updates.body', 'like', 'Missed call at %'))
                    ->with('board')->chunkById(200, function ($tasks) use ($rules, $runner, &$done) {
                        foreach ($tasks as $task) {
                            $rule = $rules[$task->created_by_automation_id];
                            $actor = User::query()->find($rule->created_by);
                            if ($actor === null) {
                                continue;
                            }
                            preg_match('/\+?\d[\d\s().-]{8,}\d/', (string) $task->title, $m);
                            $event = new AutomationEvent(['event_key' => $rule->trigger_key,
                                'payload' => ['started_at' => $task->created_at->toIso8601String(), 'from' => $m[0] ?? '']]);
                            if (! $this->option('dry-run')) {
                                $runner->missedCallNote($task, $actor, $event, notify: false);
                            }
                            $done++;
                        }
                    });
            });
        }
        $this->info(($this->option('dry-run') ? 'Would add' : 'Added')." the missed-call update to {$done} open task(s).");

        return self::SUCCESS;
    }
}
