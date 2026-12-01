<?php

namespace App\Support\Hr;

use App\Models\Assignment;
use App\Models\EmploymentEvent;
use App\Models\Franchise;
use App\Models\HrTask;
use App\Models\HrTaskTemplate;
use App\Models\User;
use App\Support\Automations\EventEmitter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Turns a company's onboarding or offboarding list into tasks on one person
 * (BambooHR review #1, Jose 2026-11-30), and closes them.
 */
class HrTaskLists
{
    public function __construct(private readonly EventEmitter $events) {}

    /**
     * Copy every active template of $kind that fits $person onto them. Safe to
     * repeat: a template already on the person is skipped (unique key).
     *
     * @return Collection<int, HrTask> the tasks created now
     */
    public function start(User $person, string $kind, ?Carbon $anchor = null): Collection
    {
        $anchor ??= $this->anchor($person, $kind);
        [$companies, $franchises, $everywhere] = $this->places($person);
        $created = collect();

        $templates = HrTaskTemplate::query()->where('kind', $kind)->where('is_active', true)
            ->orderBy('position')->orderBy('created_at')->get();

        foreach ($templates as $t) {
            if (! $this->fits($t, $person, $companies, $franchises, $everywhere)) {
                continue;
            }
            try {
                $task = HrTask::create([
                    'organization_id' => $person->organization_id,
                    'user_id' => $person->getKey(),
                    'template_id' => $t->getKey(),
                    'kind' => $kind,
                    'name' => $t->name,
                    'description' => $t->description,
                    'assignee_user_id' => $this->assignee($t, $person, $franchises),
                    'due_on' => $t->due_offset_days === null ? null : $anchor->copy()->addDays($t->due_offset_days)->toDateString(),
                ]);
            } catch (QueryException $e) {
                if (! str_contains($e->getMessage(), 'Duplicate') && ! str_contains($e->getMessage(), 'UNIQUE')) {
                    throw $e;
                }

                continue; // already on the person
            }
            $created->push($task);
            $this->announceAssigned($task);
        }

        return $created;
    }

    public function announceAssigned(HrTask $task): void
    {
        $this->events->emit('hr_task.assigned', $task, ['after' => $this->payload($task)]);
    }

    /** Tick or untick; the last tick of a list raises "<kind>.tasks_complete". */
    public function setDone(HrTask $task, bool $done, User $actor): void
    {
        if ($done === ($task->completed_at !== null)) {
            return;
        }
        $task->forceFill($done
            ? ['completed_at' => now(), 'completed_by_user_id' => $actor->getKey()]
            : ['completed_at' => null, 'completed_by_user_id' => null])->save();

        if (! $done) {
            return;
        }
        $this->events->emit('hr_task.completed', $task, ['after' => $this->payload($task)], actor: $actor);

        $open = HrTask::query()->where('user_id', $task->user_id)->where('kind', $task->kind)
            ->whereNull('completed_at')->exists();
        if (! $open) {
            $this->events->emit($task->kind === 'offboarding' ? 'offboarding.tasks_complete' : 'onboarding.tasks_complete', $task->user, ['after' => [
                'kind' => $task->kind,
                'tasks' => HrTask::query()->where('user_id', $task->user_id)->where('kind', $task->kind)->count(),
            ]], actor: $actor);
        }
    }

    public function payload(HrTask $task): array
    {
        return [
            'kind' => $task->kind,
            'name' => $task->name,
            'person_id' => $task->user_id,
            'person' => $task->user?->name,
            'assignee_user_id' => $task->assignee_user_id,
            'assignee' => $task->assignee?->name,
            'due_on' => $task->due_on?->toDateString(),
        ];
    }

    /** Due dates count from the start date (onboarding) or the leaving date (offboarding); today if none. */
    private function anchor(User $person, string $kind): Carbon
    {
        $on = EmploymentEvent::query()->where('user_id', $person->getKey())
            ->where('kind', $kind === 'offboarding' ? EmploymentEvent::LEFT : EmploymentEvent::STARTED)
            ->orderByDesc('occurred_on')->value('occurred_on');

        return $on ? Carbon::parse($on)->startOfDay() : today();
    }

    /** @return array{0: array<string>, 1: array<string>, 2: bool} companies, branches, placed org-wide */
    private function places(User $person): array
    {
        $rows = Assignment::query()->where('user_id', $person->getKey())->get();
        $franchises = $rows->pluck('assigned_franchise_id')->filter()->values()->all();
        $companies = $rows->pluck('assigned_company_id')->filter()
            ->merge(Franchise::query()->whereIn('id', $franchises)->pluck('company_id'))
            ->filter()->unique()->values()->all();

        return [$companies, $franchises, $rows->contains(fn ($r) => $r->assigned_organization_id !== null)];
    }

    private function fits(HrTaskTemplate $t, User $person, array $companies, array $franchises, bool $everywhere): bool
    {
        return ($t->company_id === null || $everywhere || in_array($t->company_id, $companies, true))
            && ($t->filter_role_id === null || $t->filter_role_id === $person->role_id)
            && ($t->filter_franchise_id === null || in_array($t->filter_franchise_id, $franchises, true))
            && ($t->filter_hours_type === null || $t->filter_hours_type === $person->hours_type);
    }

    private function assignee(HrTaskTemplate $t, User $person, array $franchises): ?string
    {
        return match ($t->assignee_type) {
            'person' => $person->getKey(),
            'manager' => $person->reports_to_user_id,
            'user' => $t->assignee_user_id,
            // ponytail: the first active holder of the role, someone at the same branch first.
            'role' => User::query()->where('role_id', $t->assignee_role_id)->where('is_active', true)
                ->where('id', '!=', $person->getKey())
                ->orderByRaw('id in (select user_id from assignments where assigned_franchise_id in ('
                    .(count($franchises) ? implode(',', array_fill(0, count($franchises), '?')) : 'null').')) desc', $franchises)
                ->orderBy('name')->value('id'),
            default => null,
        };
    }
}
