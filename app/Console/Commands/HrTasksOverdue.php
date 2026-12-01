<?php

namespace App\Console\Commands;

use App\Models\HrTask;
use App\Models\Organization;
use App\Support\Automations\EventEmitter;
use App\Support\Hr\HrTaskLists;
use App\Support\Notifications\NotificationDispatcher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Onboarding and offboarding steps past their due date (BambooHR review #1):
 * raises `hr_task.overdue` and tells the assignee, once per due date.
 */
class HrTasksOverdue extends Command
{
    protected $signature = 'ezbizi:hr-tasks-overdue';

    protected $description = 'Announce onboarding and offboarding tasks that passed their due date';

    public const KIND = 'hr.task_overdue';

    public function handle(TenantContext $tenant, EventEmitter $events, HrTaskLists $lists, NotificationDispatcher $notify): int
    {
        $sent = 0;
        $orgs = HrTask::query()->withoutGlobalScopes()->whereNull('completed_at')->whereNull('overdue_announced_at')
            ->where('due_on', '<', today())->distinct()->pluck('organization_id');

        foreach (Organization::query()->whereIn('id', $orgs)->get() as $organization) {
            $sent += $tenant->run($organization, function () use ($events, $lists, $notify) {
                $n = 0;
                $due = HrTask::query()->with(['user:id,name', 'assignee'])->whereNull('completed_at')
                    ->whereNull('overdue_announced_at')->where('due_on', '<', today())->get();
                foreach ($due as $task) {
                    $task->forceFill(['overdue_announced_at' => now()])->save();
                    $events->emit('hr_task.overdue', $task, ['after' => $lists->payload($task)]);
                    if ($task->assignee !== null && $task->assignee->is_active) {
                        $notify->dispatch(
                            title: 'Overdue: '.$task->name,
                            body: ucfirst($task->kind).' of '.($task->user?->name ?? 'somebody').', due '.$task->due_on->toFormattedDateString().'.',
                            subject: $task, onlyTo: $task->assignee, source: 'hr', kind: self::KIND,
                        );
                    }
                    $n++;
                }

                return $n;
            });
        }

        $this->info("Announced {$sent} overdue HR tasks.");

        return self::SUCCESS;
    }
}
