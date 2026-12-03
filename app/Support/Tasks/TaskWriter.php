<?php

namespace App\Support\Tasks;

use App\Http\Controllers\Api\TasksController;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\Franchise;
use App\Models\Job;
use App\Models\Organization;
use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\TaskAssignee;
use App\Models\TaskBoard;
use App\Models\TaskColumn;
use App\Models\TaskColumnValue;
use App\Models\TaskGroup;
use App\Models\TaskStatus;
use App\Models\TaskUpdate;
use App\Models\User;
use App\Models\WorkizJob;
use App\Support\Audit\AuditLogger;
use App\Support\Automations\EventEmitter;
use App\Support\Files\FileStore;
use App\Support\Jobs\JobTechnicianSync;
use App\Support\Live\ChangeFeed;
use App\Support\NotesMarkup;
use App\Support\Notifications\NotificationDispatcher;
use App\Support\Tasks\Monday\MondayOutbox;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The one write path for tasks: the controller and the automation runner both
 * call this, so a rule can do nothing a person could not and both raise the
 * same events. Permission is the CALLER's job (policy / runner).
 *
 * Payloads carry ids and the task's own fields only — never a phone or email.
 * In payloads `status` is the status NAME (built-in and custom alike), with
 * status_id, status_key (tasks.status) and is_done beside it.
 *
 * tasks.status stays the built-in key; a custom status maps to `done` when it
 * is_done and `not_started` otherwise, so Reports keep reading one column.
 */
class TaskWriter
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EventEmitter $events,
    ) {}

    /**
     * @param  array{title: string, parent_task_id?: ?string, group_id?: ?string, status?: ?string, status_id?: ?string, assignee_user_id?: ?string, due_on?: ?string, about_type?: ?string, about_id?: ?string, priority?: ?string, estimate_minutes?: ?int, values?: array<string, mixed>}  $input
     *
     * `status` is a built-in key or a status name on this board (any case).
     * `group` is a group NAME (any case), an alternative to group_id.
     * `assignee_user_ids` lists every owner, the first the primary
     * (assignee_user_id); assignee_user_id alone still works.
     * `values` may be keyed by column id or by column name (any case).
     */
    private function isCompanyInfo(TaskBoard $board, string $groupId): bool
    {
        $first = TaskGroup::query()->where('board_id', $board->id)->whereNull('archived_at')->orderBy('position')->first();

        return $first !== null && $first->id === $groupId && mb_strtolower(trim((string) $first->name)) === 'company info';
    }

    public function create(TaskBoard $board, array $input, ?User $actor, ?string $automationId = null): Task
    {
        return DB::transaction(function () use ($board, $input, $actor, $automationId) {
            $parent = null;
            if (! empty($input['parent_task_id'])) {
                $parent = Task::query()->where('board_id', $board->id)->find($input['parent_task_id'])
                    ?? throw ValidationException::withMessages(['parent_task_id' => 'That task is not on this board.']);
                if ($parent->parent_task_id !== null) {
                    throw ValidationException::withMessages(['parent_task_id' => 'A subtask cannot have subtasks of its own.']);
                }
            }

            $owners = $this->ownersFrom($board, $input, []);
            $groupId = $this->groupIdFrom($board, $input);
            $groupId = match (true) {
                $parent !== null => $parent->group_id,
                // Desk 12-01 (Carliner Henley, IL): a person naming the board's first group "Company Info"
                // (its add line, a picker) gets Open Tasks; that group holds the board's notes, never work.
                $groupId !== null && $automationId === null && $this->isCompanyInfo($board, $groupId) => $this->openTasks($board)->id,
                $groupId !== null => $this->groupOn($board, $groupId)->id,
                // No group named: "Open Tasks", made at the end where missing. Never the board's first
                // group, which on a Monday-mirrored board is "Company Info" (desk 11-19: 33 flags filed there).
                default => $this->openTasks($board)->id,
            };

            $status = $this->resolveStatus($board, $input)
                // The board's chosen default label (gap review P1), else Not started.
                ?? $board->statuses()->where('is_default', true)->first()
                ?? $board->statuses()->where('key', Task::STATUS_NOT_STARTED)->first()
                ?? $board->statuses()->first();

            $task = Task::query()->create([
                'organization_id' => $board->organization_id,
                'board_id' => $board->id,
                'parent_task_id' => $parent?->id,
                'group_id' => $groupId,
                'position' => (int) Task::query()->where('group_id', $groupId)->max('position') + 1,
                // A subtask is filed exactly where its parent is.
                'company_id' => $parent ? $parent->company_id : TaskBoards::companyIdOf($board),
                'franchise_id' => $parent ? $parent->franchise_id : $board->franchise_id,
                'title' => $input['title'],
                // A subtask of a sensitive task is sensitive too (SensitiveTasks).
                'sensitive' => (bool) ($input['sensitive'] ?? false) || (bool) $parent?->sensitive,
                'status' => $status?->statusKey() ?? Task::STATUS_NOT_STARTED,
                'status_id' => $status?->id,
                'assignee_user_id' => $input['assignee_user_id'] ?? null,
                'due_on' => $input['due_on'] ?? null,
                'completed_at' => ($status?->is_done ?? false) ? now() : null,
                'about_type' => $input['about_type'] ?? null,
                'about_id' => $input['about_id'] ?? null,
                'priority' => $input['priority'] ?? null,
                'estimate_minutes' => $input['estimate_minutes'] ?? null,
                'created_by_user_id' => $actor?->getKey(),
                'created_by_automation_id' => $automationId,
                // No person and no rule: a system command (desk 11-18), shown as EzBizi.
                'created_by_system' => $actor === null && $automationId === null ? mb_substr((string) ($input['source'] ?? 'system'), 0, 40) : null,
            ]);

            if ($owners !== null) {
                $this->syncOwners($task, $owners, $actor);
            }

            $jobValues = array_diff_key($this->jobValues($task), $input['values'] ?? []);
            $input['values'] = ($input['values'] ?? []) + $jobValues;
            MondayOutbox::owe($task->id, array_map(fn ($c) => 'values:'.$c, array_keys($jobValues)));
            if (! empty($input['values'])) {
                $this->writeValues($task, $input['values'], $actor);
            }

            // A task about a job gets every board column the job can fill, whoever wrote it
            // (desk 11-20: flag and overbooked tasks arrived with no client, phone or address).
            // Only empty cells; not while the Monday sync writes what Monday already has.
            if (! $this->syncing && $parent === null && $task->about_type === 'job' && $task->about_id !== null
                && ($job = Job::query()->find($task->about_id)) !== null) {
                $filled = app(TaskRecordFill::class)->fill($task, null, $actor, job: $job, writer: $this);
                // Made by the Monday import (recording off): Monday lacks these, so they are owed to it.
                MondayOutbox::owe($task->id, array_map(fn ($c) => 'values:'.$c, array_keys($filled)));
            }

            if ($automationId !== null && $parent === null) {
                $this->linkTwins($task);
            }

            $this->audit->log('task.created', $task, actor: $actor);
            if ($task->external_ref === null) {
                app(MondayOutbox::class)->record($task, ['create']);
            }
            $this->events->emitAfterCommit('task.created', $task, [
                'assignee_user_id' => $task->assignee_user_id,
                'assignee_user_ids' => $this->ownerIds($task),
                'board_id' => $task->board_id,
                'board_name' => $task->board?->name,
                'after' => $this->snapshot($task),
            ]);
            $this->checkRules($task);

            return $task;
        });
    }

    /** Management's board rules, once the write is saved (BoardRules). */
    private function checkRules(Task $task): void
    {
        if (! $this->syncing) {
            DB::afterCommit(fn () => app(BoardRules::class)->check($task));
        }
    }

    /** Only the keys present in $input change. */
    public function update(Task $task, array $input, ?User $actor): Task
    {
        return DB::transaction(function () use ($task, $input, $actor) {
            if (array_key_exists('about_id', $input) || array_key_exists('about_type', $input)) {
                $input['values'] = ($input['values'] ?? []) + $this->jobValues($task, $input['about_type'] ?? $task->about_type, $input['about_id'] ?? $task->about_id);
            }
            app(MondayOutbox::class)->record($task, self::mondayKinds($input));
            ModuleBoard::changed($task, self::mondayKinds($input));
            ComplaintLink::changed($task, self::mondayKinds($input));
            // A branch task that now names a phone or job may be a complaint's copy (Jose 11-25, CX).
            if (! empty($input['values'])) {
                DB::afterCommit(fn () => rescue(fn () => ComplaintLink::linkTask($task->fresh() ?? $task)));
            }
            $seen = $this->readable($task);
            $owners = $this->ownersFrom($task->board, $input, $this->ownerIds($task));
            if (empty($input['group_id']) && isset($input['group'])) {
                $input['group_id'] = $this->groupIdFrom($task->board, $input);
            }
            $fields = array_intersect_key($input, array_flip([
                'title', 'group_id', 'assignee_user_id', 'due_on', 'about_type',
                'about_id', 'priority', 'estimate_minutes',
            ]));

            if (isset($fields['group_id'])) {
                if ($task->parent_task_id !== null && $fields['group_id'] !== $task->group_id) {
                    throw ValidationException::withMessages(['group_id' => 'A subtask stays in its parent\'s group.']);
                }
                $this->groupOn($task->board, $fields['group_id']);
            }

            $before = $this->statusOf($task);
            $task->fill($fields);

            $status = $this->resolveStatus($task->board, $input);
            if ($status !== null && $status->id !== $task->status_id) {
                $this->applyStatus($task, $status, $before['is_done']);
            }
            if ($task->isDirty('due_on')) {
                // A new due date is a new chance to be overdue.
                $task->overdue_announced_at = null;
            }

            if (! empty($input['values']) && is_array($input['values'])) {
                $this->writeValues($task, $input['values'], $actor, announce: true);
            }

            $ownersChanged = $owners !== null && $owners !== $this->ownerIds($task);
            if ($ownersChanged) {
                // Desk 12-03: missed-call tasks' rule owners are put back to an old trio at :27 by a
                // writer not yet named. A rule-made task's owners changed off a request leave a trace.
                // ponytail: diagnostic; remove once the writer is found.
                $this->syncOwners($task, $owners, $actor);
                if (! $task->isDirty()) {
                    $this->audit->log('task.owners_changed', $task, metadata: ['assignee_user_ids' => $owners], actor: $actor);
                }
            }

            if (! $task->isDirty()) {
                // A column value or owner lives in its own table: date the
                // task anyway, so an open board's changes feed sees it.
                if ($ownersChanged || ! empty($input['values'])) {
                    Task::query()->whereKey($task->id)->update(['updated_at' => now()]);
                    ChangeFeed::record($task, 'tasks');
                }
                if ($ownersChanged) {
                    $this->syncLinked($task, [], false, true, $actor);
                }
                $this->recordChanges($task, $seen, $actor);

                return $task;
            }

            $synced = array_keys(array_intersect_key($task->getDirty(), array_flip(self::SYNCED)));
            $statusChanged = $task->isDirty('status_id') || $task->isDirty('status');
            $groupChanged = $task->isDirty('group_id');
            $this->audit->logChange('task.updated', $task, $actor);
            $task->save();

            if ($groupChanged) {
                Task::query()->withTrashed()->where('parent_task_id', $task->id)->update(['group_id' => $task->group_id]);
            }

            if ($statusChanged) {
                $this->events->emitAfterCommit('task.status_changed', $task, [
                    'assignee_user_id' => $task->assignee_user_id,
                    'assignee_user_ids' => $this->ownerIds($task),
                    'board_id' => $task->board_id,
                    'board_name' => $task->board?->name,
                    'before' => $before,
                    'after' => $this->snapshot($task),
                ]);
            }
            $this->syncLinked($task, $synced, $statusChanged, $ownersChanged, $actor);
            $this->recordChanges($task, $seen, $actor);
            if ($statusChanged || $groupChanged || array_key_exists('title', $fields)) {
                $this->checkRules($task);
            }

            return $task;
        });
    }

    /**
     * The fields an update names, as the Monday outbox counts them; it reads
     * the values from the task when it sends.
     *
     * @return list<string>
     */
    private static function mondayKinds(array $input): array
    {
        $kinds = [];
        foreach (['title' => 'title', 'status' => 'status', 'status_id' => 'status', 'due_on' => 'due', 'assignee_user_id' => 'owners',
            'assignee_user_ids' => 'owners', 'group' => 'group', 'group_id' => 'group'] as $key => $kind) {
            if (array_key_exists($key, $input)) {
                $kinds[] = $kind;
            }
        }
        foreach (array_keys((array) ($input['values'] ?? [])) as $column) {
            $kinds[] = 'values:'.$column;
        }

        return array_values(array_unique($kinds));
    }

    /**
     * The task's own fields as the board shows them, for its Activity log.
     *
     * @return array<string, array{0: string, 1: ?string}>
     */
    private function readable(Task $task): array
    {
        $task->unsetRelation('statusRow')->unsetRelation('group');
        $owners = TaskAssignee::query()->where('task_id', $task->id)->orderBy('position')
            ->join('users', 'users.id', '=', 'task_assignees.user_id')->pluck('users.name')->implode(', ');

        return [
            'title' => ['Task', $task->title],
            'status' => ['Status', $task->statusRow?->name ?? $task->status],
            'owner' => ['Owner', $owners !== '' ? $owners : null],
            'due' => ['Due date', $task->due_on?->toDateString()],
            'group' => ['Group', $task->group?->name],
        ];
    }

    /** One Activity row per field that changed since [seen]. */
    private function recordChanges(Task $task, array $seen, ?User $actor): void
    {
        foreach ($this->readable($task) as $field => [$label, $now]) {
            if (($seen[$field][1] ?? null) !== $now) {
                $this->activity($task, $field, $label, $seen[$field][1] ?? null, $now, $actor);
            }
        }
    }

    private function activity(Task $task, string $field, string $label, ?string $from, ?string $to, ?User $actor): void
    {
        TaskActivity::query()->create([
            'organization_id' => $task->organization_id, 'task_id' => $task->id, 'user_id' => $actor?->id,
            'field' => mb_substr($field, 0, 64), 'label' => mb_substr($label, 0, 120),
            // A sensitive task's diffs are sealed like its fields (SensitiveTasks).
            'from' => $task->sensitive ? SensitiveTasks::seal($from) : $from,
            'to' => $task->sensitive ? SensitiveTasks::seal($to) : $to,
        ]);
    }

    /**
     * An automation filed the same task on a company board and on one of its
     * branches' (Jose, 2026-10-29: both remain, synced): link it at once to
     * an open twin from the last day, by the key ezbizi:link-duplicate-tasks
     * uses (automation-made, top level, same title any case, same About).
     */
    private function linkTwins(Task $task): void
    {
        $board = $task->board;
        $companyId = TaskBoards::companyIdOf($board);
        if ($companyId === null || ! in_array($board->kind, [TaskBoard::KIND_COMPANY, TaskBoard::KIND_FRANCHISE], true)) {
            return;
        }
        $related = $board->kind === TaskBoard::KIND_COMPANY
            ? TaskBoard::query()->where('kind', TaskBoard::KIND_FRANCHISE)
                ->whereIn('franchise_id', Franchise::query()->where('company_id', $companyId)->select('id'))
            : TaskBoard::query()->where('kind', TaskBoard::KIND_COMPANY)->where('company_id', $companyId);

        Task::query()->whereIn('board_id', $related->select('id'))
            ->whereNull('parent_task_id')->whereNotNull('created_by_automation_id')->whereNull('completed_at')
            ->where('created_at', '>=', now()->subDay())
            ->where('about_type', $task->about_type)->where('about_id', $task->about_id)
            ->get()
            ->filter(fn (Task $t) => mb_strtolower(trim($t->title)) === mb_strtolower(trim($task->title)))
            ->each(fn (Task $t) => TaskLinks::link($task, $t, null));
    }

    /** Fields a linked task keeps the same (Jose, 2026-10-29: "both remain and should be synced"). */
    /**
     * The one path for a bulk script or backfill (desk 11-18: a backfill through
     * update() raised 9,282 automation events that held up real missed calls for
     * 20 minutes): $fn gets a writer that rings no bell, emits no automation
     * event and queues nothing for Monday. The app's emitter is put back after.
     *
     * @template T
     *
     * @param  callable(TaskWriter): T  $fn
     * @return T
     */
    public static function bulk(callable $fn, bool $toMonday = false): mixed
    {
        $had = app()->bound(EventEmitter::class) ? app(EventEmitter::class) : null;
        app()->instance(EventEmitter::class, new class extends EventEmitter
        {
            public function __construct() {}

            public function emitAfterCommit(string $eventKey, ?Model $subject = null, array $payload = []): void {}
        });
        try {
            $writer = app()->make(self::class);
            $writer->quiet = true;

            // $toMonday: a backfill whose values Monday must still get (11-19 fill), only the events are silenced.
            return $toMonday ? MondayOutbox::asBackfill(fn () => $fn($writer)) : MondayOutbox::suppress(fn () => $fn($writer));
        } finally {
            $had !== null ? app()->instance(EventEmitter::class, $had) : app()->forgetInstance(EventEmitter::class);
        }
    }

    public const DEFAULT_GROUP = 'Open Tasks';

    /** Where a task with no group named goes. */
    public function openTasks(TaskBoard $board): TaskGroup
    {
        $groups = $board->groups()->orderBy('position')->get();
        $open = $groups->first(fn (TaskGroup $g) => mb_strtolower(trim($g->name)) === mb_strtolower(self::DEFAULT_GROUP));
        if ($open !== null) {
            return $open;
        }
        // Desk 11-24: a group deleted on Monday is never made again. Its work goes to the
        // board's last group that is not a done or archive one (never the first: Company Info).
        if (in_array(mb_strtolower(self::DEFAULT_GROUP), (array) ($board->builtin_columns['_monday_deleted_groups'] ?? []), true)) {
            $last = $groups->reverse()->first(fn (TaskGroup $g) => ! preg_match('/done|complete|closed|archive|cancel/i', $g->name)
                && $g->id !== $groups->first()?->id);
            if ($last !== null) {
                return $last;
            }
        }

        return TaskGroup::query()->create(['organization_id' => $board->organization_id, 'board_id' => $board->id, 'name' => self::DEFAULT_GROUP,
            'colour' => '#579BFC', 'position' => (int) $board->groups()->max('position') + 1]);
    }

    public const WORKIZ_JOB_COLUMN = 'Workiz Job ID';

    public const EZBIZI_JOB_COLUMN = 'EzBizi Job #';

    /**
     * A task about a job carries both job ids as columns, made on the board when
     * missing (Jose 11-18: "a column with the job id, both the workiz one and the
     * ezbizi one"). Top-level tasks only; a subtask's parent carries them.
     *
     * @return array<string, string> column id => value
     */
    public function jobValues(Task $task, ?string $type = null, ?string $id = null): array
    {
        $type ??= $task->about_type;
        $id ??= $task->about_id;
        if ($type !== 'job' || $id === null || $task->parent_task_id !== null) {
            return [];
        }
        $job = Job::query()->find($id);
        if ($job === null) {
            return [];
        }
        $workiz = WorkizJob::query()->where('job_id', $job->id)->first();
        $out = [];
        foreach ([self::WORKIZ_JOB_COLUMN => $workiz ? (string) ($workiz->serial_id ?? $workiz->remote_id) : null, self::EZBIZI_JOB_COLUMN => (string) $job->number] as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $column = TaskColumn::query()->firstOrCreate(['board_id' => $task->board_id, 'name' => $name], [
                'organization_id' => $task->organization_id, 'type' => 'text',
                'position' => (int) TaskColumn::query()->where('board_id', $task->board_id)->max('position') + 1,
            ]);
            $out[$column->id] = $value;
        }

        return $out;
    }

    private const SYNCED = ['title', 'due_on', 'priority', 'estimate_minutes', 'about_type', 'about_id'];

    /** True while a change is being copied across a link: the copies do not copy on. */
    private bool $syncing = false;

    /** The Monday mirror writes quietly: only EzBizi-origin changes ring a bell. */
    public bool $quiet = false;

    /**
     * Copy what changed to every linked task. Status goes by name on the
     * other board, else Done / reopened by its first done status or Not
     * started; owners go when the other board can take them.
     *
     * @param  list<string>  $fields
     */
    private function syncLinked(Task $task, array $fields, bool $statusChanged, bool $ownersChanged, ?User $actor): void
    {
        if ($this->syncing || ($fields === [] && ! $statusChanged && ! $ownersChanged) || $task->parent_task_id !== null) {
            return;
        }
        $this->syncing = true;
        try {
            foreach (TaskLinks::of($task) as $other) {
                if ($other->board === null) {
                    continue;
                }
                $input = [];
                foreach ($fields as $f) {
                    $input[$f] = $f === 'due_on' ? $task->due_on?->toDateString() : $task->getAttribute($f);
                }
                if ($statusChanged && ($target = $this->matchingStatus($task, $other)) !== null) {
                    $input['status_id'] = $target->id;
                }
                $owners = $ownersChanged ? ['assignee_user_ids' => $this->ownerIds($task)] : [];
                if ($input === [] && $owners === []) {
                    continue;
                }
                try {
                    $this->update($other, $input + $owners, $actor);
                } catch (ValidationException) {
                    // An owner the other board cannot take: the rest still goes.
                    if ($owners !== [] && $input !== []) {
                        $this->update($other, $input, $actor);
                    }
                }
            }
        } finally {
            $this->syncing = false;
        }
    }

    private function matchingStatus(Task $task, Task $other): ?TaskStatus
    {
        $statuses = $other->board->statuses()->get();
        $name = mb_strtolower(trim((string) $task->statusRow?->name));
        $same = $statuses->first(fn (TaskStatus $s) => mb_strtolower(trim($s->name)) === $name);
        if ($same !== null) {
            return $same->id === $other->status_id ? null : $same;
        }
        $done = $this->statusOf($task)['is_done'];
        if ($this->statusOf($other)['is_done'] === $done) {
            return null;
        }

        return $done
            ? $statuses->firstWhere('is_done', true)
            : ($statuses->first(fn (TaskStatus $s) => ! $s->is_done && $s->key === Task::STATUS_NOT_STARTED)
                ?? $statuses->firstWhere('is_done', false));
    }

    /**
     * Move a top-level task (and its subtasks) to a group, on this board or
     * another, at a 0-based position among that group's top-level tasks; the
     * group is renumbered. Across boards the task is refiled to the new place
     * and takes the new board's status with the same key (else Not started).
     * The caller has checked write on both boards.
     */
    public function move(Task $task, TaskGroup $group, ?int $position, ?User $actor): Task
    {
        return DB::transaction(function () use ($task, $group, $position, $actor) {
            if ($task->parent_task_id !== null) {
                throw ValidationException::withMessages(['task' => 'A subtask moves with its parent.']);
            }
            $board = $group->board;
            $fields = ['group_id' => $group->id];
            if ($board->id !== $task->board_id) {
                $statuses = $board->statuses()->get();
                $status = $statuses->firstWhere('key', $task->status) ?? $statuses->firstWhere('key', Task::STATUS_NOT_STARTED) ?? $statuses->first();
                $fields += [
                    'board_id' => $board->id,
                    'company_id' => TaskBoards::companyIdOf($board),
                    'franchise_id' => $board->franchise_id,
                    'status_id' => $status?->id,
                    'status' => $status?->statusKey() ?? $task->status,
                ];
            }

            $ids = Task::query()->where('group_id', $group->id)->whereNull('parent_task_id')
                ->whereKeyNot($task->id)->orderBy('position')->orderBy('created_at')->pluck('id')->all();
            $at = $position === null ? count($ids) : max(0, min($position, count($ids)));
            array_splice($ids, $at, 0, [$task->id]);

            // Desk 11-29: off a Monday board onto one with none (Merav's copy moved to a person
            // board): archived on Monday and unlinked, never left behind there (recorded while the
            // task still reads the board it is leaving).
            if (isset($fields['board_id']) && str_starts_with((string) $task->external_ref, 'monday:')
                && ! str_starts_with((string) $board->external_ref, 'monday:')) {
                app(MondayOutbox::class)->record($task, ['leave']);
            }
            $task->fill($fields);
            $this->audit->logChange('task.moved', $task, $actor);
            $task->save();
            Task::query()->withTrashed()->where('parent_task_id', $task->id)
                ->update(array_intersect_key($fields, array_flip(['group_id', 'board_id', 'company_id', 'franchise_id'])));
            foreach ($ids as $i => $id) {
                Task::query()->whereKey($id)->update(['position' => $i]);
            }
            // Into a Monday board for the first time: made there (desk 11-23, row 35's 3 tasks
            // never reached Operatrion's Monday board). Already on Monday: moved there.
            $task->setRelation('board', $board); // the outbox reads the board it is on now, not the one it left
            app(MondayOutbox::class)->record($task, isset($fields['board_id']) && ! str_starts_with((string) $task->external_ref, 'monday:') ? ['create'] : ['group']);
            $this->checkRules($task);

            return $task->refresh();
        });
    }

    /**
     * Monday's "Convert to item" ($parent null) and "Convert to subitem". The same row moves, so its
     * history, updates and files come along. On Monday the old item is archived and a new one made
     * in its new place, with its updates re-posted (Monday's API has no convert).
     */
    public function convert(Task $task, ?Task $parent, ?User $actor): Task
    {
        return DB::transaction(function () use ($task, $parent, $actor) {
            if ($parent === null) {
                if ($task->parent_task_id === null) {
                    throw ValidationException::withMessages(['task' => 'That task is already an item.']);
                }
                $fields = ['parent_task_id' => null,
                    'position' => (int) Task::query()->where('group_id', $task->group_id)->whereNull('parent_task_id')->max('position') + 1];
            } else {
                if ($parent->board_id !== $task->board_id || $parent->parent_task_id !== null || $parent->is($task)) {
                    throw ValidationException::withMessages(['parent_task_id' => 'Pick another item on this board.']);
                }
                if (Task::query()->where('parent_task_id', $task->id)->exists()) {
                    throw ValidationException::withMessages(['task' => 'An item with subitems cannot become a subitem.']);
                }
                $fields = ['parent_task_id' => $parent->id, 'group_id' => $parent->group_id,
                    'position' => (int) Task::query()->where('parent_task_id', $parent->id)->max('position') + 1];
            }
            $task->fill($fields);
            $this->audit->logChange('task.converted', $task, $actor);
            $task->save();
            if (str_starts_with((string) $task->external_ref, 'monday:')) {
                app(MondayOutbox::class)->record($task, ['convert', 'create']);
            }

            return $task->refresh();
        });
    }

    /** A new task like this one, on $group's board: title, dates, About, owners; its columns' values when the board is the same. */
    public function copy(Task $task, TaskGroup $group, ?User $actor): Task
    {
        $sameBoard = $group->board_id === $task->board_id;
        $input = [
            'title' => $task->title,
            'group_id' => $group->id,
            'due_on' => $task->due_on?->toDateString(),
            'about_type' => $task->about_type,
            'about_id' => $task->about_id,
            'priority' => $task->priority,
            'estimate_minutes' => $task->estimate_minutes,
            'sensitive' => (bool) $task->sensitive,
        ];
        if ($sameBoard) {
            $input['status_id'] = $task->status_id;
            $input['values'] = $task->values()->with('column')->get()->mapWithKeys(fn (TaskColumnValue $v) => [$v->column_id => TasksController::valueOf($v)])->filter(fn ($v) => $v !== null)->all();
            $input['assignee_user_ids'] = $this->ownerIds($task);
        }

        $copy = $this->create($group->board, $input, $actor);
        $map = $this->copyFiles($task, $copy, $actor);
        // A Files cell on the same board points at the copy's own files, not the original's.
        if ($sameBoard && $map !== []) {
            foreach ($copy->values()->with('column')->get() as $v) {
                if ($v->column?->type === 'files') {
                    $ids = json_decode((string) SensitiveTasks::open($v->value_text), true) ?: [];
                    $text = json_encode(array_values(array_map(fn ($id) => $map[$id] ?? $id, $ids)));
                    $v->forceFill(['value_text' => SensitiveTasks::isSealed($v->value_text) ? SensitiveTasks::seal($text) : $text])->saveQuietly();
                }
            }
        }

        return $copy;
    }

    /**
     * Merav 11-29 (row 72): a duplicate carries its files. Every file on the
     * original's updates is copied, bytes and all, onto one update on the copy,
     * so deleting a file on one task never touches the other's.
     *
     * @return array<string, string> original attachment id => its copy's id
     */
    private function copyFiles(Task $from, Task $to, ?User $actor): array
    {
        $files = Attachment::query()->where('attachable_type', 'task_updates')
            ->whereIn('attachable_id', TaskUpdate::query()->where('task_id', $from->id)->select('id'))
            ->orderBy('created_at')->get();
        if ($files->isEmpty()) {
            return [];
        }
        $store = app(FileStore::class);
        $update = TaskUpdate::query()->create([
            'organization_id' => $to->organization_id, 'task_id' => $to->id,
            'user_id' => $actor?->id ?? $from->created_by_user_id,
            'body' => (fn (string $b) => $to->sensitive ? SensitiveTasks::seal($b) : $b)('Files copied from "'.$from->title.'"'),
        ]);
        $map = [];
        foreach ($files as $a) {
            $bytes = $store->contents((string) $a->path, $a->disk);
            if ($bytes === null) {
                continue; // gone on the disk: nothing to copy
            }
            $copy = $a->replicate(['attachable_id']);
            $copy->attachable_id = $update->id;
            $copy->forceFill([
                'path' => $store->putContents($bytes, dirname((string) $a->path), pathinfo((string) $a->path, PATHINFO_EXTENSION) ?: 'bin', $a->disk),
                'uploaded_by_user_id' => $actor?->id ?? $a->uploaded_by_user_id,
            ])->save();
            $map[(string) $a->id] = (string) $copy->id;
        }

        return $map;
    }

    /** Undo a delete: the task and the subtasks that went with it. */
    public function restore(Task $task, ?User $actor): Task
    {
        return DB::transaction(function () use ($task, $actor) {
            $at = $task->deleted_at;
            // Subtasks go a moment before their parent (delete()), so a second
            // can tick between them: take the ones deleted in the 5 s up to it.
            Task::onlyTrashed()->where('parent_task_id', $task->id)
                ->whereBetween('deleted_at', [$at->copy()->subSeconds(5), $at])->get()
                ->each(fn (Task $c) => $c->restore());
            $task->restore();
            if ($task->archived_at !== null) {
                $task->forceFill(['archived_at' => null])->saveQuietly();
            }
            $this->audit->log('task.restored', $task, actor: $actor);

            return $task;
        });
    }

    /** Monday's Archive item (row 69): off the board into its Archive, archived on Monday, restorable. */
    public function archive(Task $task, ?User $actor): void
    {
        DB::transaction(function () use ($task, $actor) {
            $task->forceFill(['archived_at' => now()])->saveQuietly();
            $this->audit->log('task.archived', $task, actor: $actor);
            $this->delete($task, $actor);
        });
    }

    /** Deleting a parent takes its subtasks with it (soft, like the parent). */
    public function delete(Task $task, ?User $actor): void
    {
        DB::transaction(function () use ($task, $actor) {
            foreach ($task->subtasks as $child) {
                $this->audit->log('task.deleted', $child, actor: $actor);
                $child->delete();
            }
            $this->audit->log('task.deleted', $task, actor: $actor);
            app(MondayOutbox::class)->record($task, ['delete']); // archived on Monday; its subitems go with it
            $task->delete();
        });
    }

    /** [$at]: a time to post it (Monday's scheduled update); until then nobody sees or hears of it. */
    public function comment(Task $task, User $author, string $body, array $mentions = [], ?TaskUpdate $parent = null, ?\DateTimeInterface $at = null): TaskUpdate
    {
        $later = $at !== null && $at > now();

        return DB::transaction(function () use ($task, $author, $body, $mentions, $parent, $later, $at) {
            $update = TaskUpdate::query()->create([
                'organization_id' => $task->organization_id,
                'task_id' => $task->id,
                'parent_update_id' => $parent?->id,
                'user_id' => $author->getKey(),
                'body' => $task->sensitive ? SensitiveTasks::seal($body) : $body,
                'mentions' => $mentions ?: null,
            ]);
            if ($later) {
                $update->forceFill(['scheduled_for' => $at, 'created_at' => $at, 'updated_at' => $at])->saveQuietly();
                $this->audit->log('task.update_scheduled', $task, actor: $author);

                return $update;
            }
            $this->audit->log('task.update_posted', $task, actor: $author);
            app(MondayOutbox::class)->record($task, [], $update);
            ModuleBoard::changed($task, ['update'], $update);
            ComplaintLink::changed($task, ['update'], $update);
            if (! $this->quiet) {
                DB::afterCommit(fn () => self::tellFollowers($update, $mentions));
            }

            return $update;
        });
    }

    /** Its author changed it: the old text goes to the audit log, the new one to Monday (row 43). */
    public function editComment(TaskUpdate $update, string $body, User $actor): void
    {
        DB::transaction(function () use ($update, $body, $actor) {
            $task = Task::query()->findOrFail($update->task_id);
            $old = (string) SensitiveTasks::open($update->body);
            if ($old === $body) {
                return;
            }
            $update->forceFill(['body' => $task->sensitive ? SensitiveTasks::seal($body) : $body, 'edited_at' => now()])->save();
            $this->audit->log('task.update_edited', $task, ['body' => ['from' => $task->sensitive ? '(sensitive)' : $old, 'to' => $task->sensitive ? '(sensitive)' : $body]],
                ['task_update_id' => $update->id], actor: $actor);
            app(MondayOutbox::class)->record($task, ['update_edit'], $update);
        });
    }

    public function deleteComment(TaskUpdate $update, User $actor): void
    {
        DB::transaction(function () use ($update, $actor) {
            $task = Task::query()->findOrFail($update->task_id);
            $this->audit->log('task.update_deleted', $task, ['body' => ['from' => $task->sensitive ? '(sensitive)' : (string) SensitiveTasks::open($update->body), 'to' => null]],
                ['task_update_id' => $update->id], actor: $actor);
            $update->delete();
            app(MondayOutbox::class)->record($task, ['update_delete'], $update);
            // Row 67: the item's owners and the thread's people hear it went (not who deleted it).
            $ids = $task->owners()->pluck('user_id')->merge([$update->user_id])
                ->merge($update->parent_update_id ? TaskUpdate::query()->where(fn ($q) => $q->whereKey($update->parent_update_id)->orWhere('parent_update_id', $update->parent_update_id))->pluck('user_id') : [])
                ->filter()->map(fn ($id) => (string) $id)->unique()->diff([(string) $actor->id])->values()->all();
            DB::afterCommit(function () use ($task, $ids, $actor) {
                foreach (User::query()->whereKey($ids)->where('is_active', true)->get() as $user) {
                    if (Gate::forUser($user)->check('view', $task)) {
                        app(NotificationDispatcher::class)->dispatch(
                            title: $actor->name.' deleted an update on '.$task->title, body: null,
                            subject: $task, onlyTo: $user, kind: 'task.update_deleted', source: 'tasks', actor: $actor,
                        );
                    }
                }
            });
        });
    }

    /**
     * A status's is_done was edited: every task on it (deleted ones too) gets
     * tasks.status and completed_at re-derived.
     */
    public function rederive(TaskStatus $status): void
    {
        $tasks = Task::query()->withTrashed()->where('status_id', $status->id);
        $tasks->clone()->update(['status' => $status->statusKey()]);
        $status->is_done
            ? $tasks->clone()->whereNull('completed_at')->update(['completed_at' => now()])
            : $tasks->clone()->update(['completed_at' => null]);
    }

    /** Before a status is deleted: its tasks move to $to (live ones through update, so events fire). */
    public function moveStatus(TaskStatus $from, TaskStatus $to, ?User $actor): void
    {
        Task::query()->where('status_id', $from->id)->get()
            ->each(fn (Task $t) => $this->update($t, ['status_id' => $to->id], $actor));
        $wasDone = $from->is_done;
        $trashed = Task::onlyTrashed()->where('status_id', $from->id);
        $trashed->clone()->update(['status_id' => $to->id, 'status' => $to->statusKey()]
            + ($to->is_done === $wasDone ? [] : ['completed_at' => $to->is_done ? now() : null]));
    }

    /** group_id as given, or the id of the group named by `group` (any case); null when neither. */
    private function groupIdFrom(TaskBoard $board, array $input): ?string
    {
        if (! empty($input['group_id'])) {
            return (string) $input['group_id'];
        }
        if (! isset($input['group']) || ! is_string($input['group']) || trim($input['group']) === '') {
            return null;
        }
        $wanted = mb_strtolower(trim($input['group']));

        return TaskGroup::query()->where('board_id', $board->id)->get()
            ->first(fn (TaskGroup $g) => mb_strtolower(trim($g->name)) === $wanted)?->id
            ?? throw ValidationException::withMessages(['group' => "This board has no group called {$input['group']}."]);
    }

    /**
     * The owners $input asks for, primary first, or null when it names none.
     * Sets $input['assignee_user_id'] to the primary. A lone
     * assignee_user_id replaces the primary and keeps the other owners.
     *
     * @param  list<string>  $current
     * @return list<string>|null
     */
    private function ownersFrom(TaskBoard $board, array &$input, array $current): ?array
    {
        if (array_key_exists('assignee_user_ids', $input)) {
            $ids = $input['assignee_user_ids'] ?? [];
            if (! is_array($ids) || count($ids) > 50) {
                throw ValidationException::withMessages(['assignee_user_ids' => 'A list of up to 50 people.']);
            }
            $assignable = app(TaskBoards::class)->assignable($board)->pluck('name', 'id');
            $out = [];
            foreach (array_values($ids) as $i => $id) {
                if (! is_string($id) || ! $assignable->has($id)) {
                    $name = is_string($id) ? User::query()->whereKey($id)->value('name') : null;
                    throw ValidationException::withMessages(["assignee_user_ids.{$i}" => $name !== null
                        ? ($board->isPrivate() ? "Add {$name} to this board first." : "{$name} cannot own a task on this board.")
                        : 'That person is not in this organization.']);
                }
                $out[$id] = true;
            }
            $out = array_keys($out);
            $input['assignee_user_id'] = $out[0] ?? null;

            return $out;
        }

        if (array_key_exists('assignee_user_id', $input)) {
            $primary = $input['assignee_user_id'];
            // The same check as a list (audit 11-27): a lone id may not name somebody who cannot own a task here.
            if ($primary !== null && $primary !== '' && ! app(TaskBoards::class)->assignable($board)->pluck('id')->map(fn ($id) => (string) $id)->contains((string) $primary)) {
                throw ValidationException::withMessages(['assignee_user_id' => $board->isPrivate() ? 'Add this person to this board first.' : 'This person cannot own a task on this board.']);
            }

            return $primary === null || $primary === ''
                ? []
                : array_values(array_unique([(string) $primary, ...array_slice($current, 1)]));
        }

        return null;
    }

    /** @return list<string> every owner, primary first */
    private function ownerIds(Task $task): array
    {
        if (! $task->exists) {
            return [];
        }

        return TaskAssignee::query()->where('task_id', $task->id)->orderBy('position')->pluck('user_id')->all();
    }

    /** @param  list<string>  $ids */
    private function syncOwners(Task $task, array $ids, ?User $actor = null): void
    {
        $had = TaskAssignee::query()->where('task_id', $task->id)->pluck('user_id')->all();
        TaskAssignee::query()->where('task_id', $task->id)->whereNotIn('user_id', $ids)->delete();
        foreach ($ids as $position => $id) {
            TaskAssignee::query()->updateOrCreate(
                ['task_id' => $task->id, 'user_id' => $id],
                ['organization_id' => $task->organization_id, 'position' => $position],
            );
        }
        $task->unsetRelation('owners');

        // Jose 11-17: whoever is newly given a task hears about it, whether a
        // person or a rule gave it; not the person who gave it to themselves,
        // and not again for a linked twin.
        $new = array_values(array_diff($ids, $had, [$actor?->getKey()]));
        if ($new !== [] && ! $this->quiet && ! $this->syncing) {
            DB::afterCommit(fn () => self::tellAssigned($task, $new, $actor));
        }
    }

    /**
     * An update rings the bell of the task's followers, as Monday's item
     * subscribers: its owners, its maker and whoever posted on it before
     * (suggestion 01a20956, Jennine 11-23: techs' updates reached nobody).
     * Not the author, not those already told by a mention, only who can see it.
     *
     * @param  string[]  $skip
     */
    public static function tellFollowers(TaskUpdate $update, array $skip = []): int
    {
        $org = Organization::query()->withoutGlobalScopes()->find($update->organization_id);

        // The poster, for the bell's avatar.
        $poster = $update->user_id === null ? null : User::query()->find($update->user_id);

        return $org === null ? 0 : app(TenantContext::class)->run($org, function () use ($update, $skip, $poster) {
            $task = Task::query()->with('board')->find($update->task_id);
            if ($task === null) {
                return 0;
            }
            // Monday's kinds, each its own setting (row 67): one bell per person, the closest reason wins.
            $kinds = [];
            $give = function (iterable $ids, string $kind) use (&$kinds) {
                foreach ($ids as $id) {
                    if ($id !== null && $id !== '') {
                        $kinds[(string) $id] ??= $kind;
                    }
                }
            };
            if ($update->parent_update_id !== null && ($parent = TaskUpdate::query()->find($update->parent_update_id)) !== null) {
                $give([$parent->user_id], 'task.reply.mine');
                $thread = TaskUpdate::query()->where('parent_update_id', $parent->id)->whereKeyNot($update->id)->get(['user_id', 'likes']);
                $give([
                    ...$thread->pluck('user_id')->all(),
                    ...(array) ($parent->likes ?? []),
                    ...$thread->pluck('likes')->flatten()->all(),
                    ...(array) ($parent->followers ?? []),
                ], 'task.reply.thread');
            }
            $give($task->owners()->pluck('user_id'), 'task.update.owner');
            $give([$task->created_by_user_id, ...TaskUpdate::query()->where('task_id', $task->id)->whereKeyNot($update->id)->pluck('user_id')->all()], 'task.update.subscribed');
            foreach ([...$skip, $update->user_id] as $gone) {
                unset($kinds[(string) $gone]);
            }
            $who = $update->sender_label ?? $update->user()->value('name') ?? 'Monday';
            $told = 0;
            foreach (User::query()->whereKey(array_keys($kinds))->where('is_active', true)->get() as $user) {
                if (Gate::forUser($user)->check('view', $task)) {
                    $kind = $kinds[(string) $user->id];
                    $told += app(NotificationDispatcher::class)->dispatch(
                        title: match ($kind) {
                            'task.reply.mine' => $who.' replied to your update on '.$task->title,
                            'task.reply.thread' => $who.' replied on '.$task->title,
                            default => $who.' posted on '.$task->title,
                        },
                        body: $task->sensitive ? SensitiveTasks::NOTICE : Str::limit(trim((string) NotesMarkup::plain((string) $update->body)), 160),
                        subject: $task, onlyTo: $user, kind: $kind, source: 'tasks', actor: $poster,
                    );
                }
            }

            return $told;
        });
    }

    /** Row 67: a like on my update rings me (task.reaction); never my own like. */
    public static function tellReaction(TaskUpdate $update, User $by): int
    {
        if ($update->user_id === null || (string) $update->user_id === (string) $by->id) {
            return 0;
        }
        $task = Task::query()->find($update->task_id);
        $author = User::query()->whereKey($update->user_id)->where('is_active', true)->first();
        if ($task === null || $author === null || ! Gate::forUser($author)->check('view', $task)) {
            return 0;
        }

        return app(NotificationDispatcher::class)->dispatch(
            title: $by->name.' liked your update on '.$task->title,
            body: $task->sensitive ? SensitiveTasks::NOTICE : Str::limit(trim((string) NotesMarkup::plain((string) SensitiveTasks::open($update->body))), 160),
            subject: $task, onlyTo: $author, kind: 'task.reaction', source: 'tasks', actor: $by,
        );
    }

    /**
     * A @mention made on Monday rings here as one made here does: "Mentioned"
     * (Dieuve 11-23). Only who can see the task, never the author.
     *
     * @param  string[]  $userIds
     */
    public static function tellMentioned(TaskUpdate $update, array $userIds): int
    {
        $org = Organization::query()->withoutGlobalScopes()->find($update->organization_id);
        if ($org === null || $userIds === []) {
            return 0;
        }

        return app(TenantContext::class)->run($org, function () use ($update, $userIds) {
            $task = Task::query()->find($update->task_id);
            if ($task === null) {
                return 0;
            }
            $who = $update->user()->value('name') ?? 'Somebody on Monday';
            $told = 0;
            foreach (User::query()->whereKey(array_diff($userIds, [$update->user_id]))->where('is_active', true)->get() as $user) {
                if (Gate::forUser($user)->check('view', $task)) {
                    $told += app(NotificationDispatcher::class)->dispatch(
                        title: $who.' mentioned you',
                        body: $task->sensitive ? SensitiveTasks::NOTICE : Str::limit(trim((string) NotesMarkup::plain((string) $update->body)), 160),
                        subject: $task, onlyTo: $user, source: 'mention', kind: 'task.mentioned', actor: $update->user_id === null ? null : User::query()->find($update->user_id),
                    );
                }
            }

            return $told;
        });
    }

    /** @param  string[]  $userIds */
    public static function tellAssigned(Task $task, array $userIds, ?User $by = null): int
    {
        // After commit a command may have left its tenant: tell in the task's.
        $org = Organization::query()->withoutGlobalScopes()->find($task->organization_id);

        return $org === null ? 0 : app(TenantContext::class)->run($org, function () use ($task, $userIds, $by) {
            $told = 0;
            foreach (User::query()->whereKey($userIds)->get() as $user) {
                $told += app(NotificationDispatcher::class)->dispatch(
                    title: 'New task: '.$task->title,
                    body: 'On '.($task->board?->name ?? 'the Task Board'),
                    subject: $task, onlyTo: $user, kind: 'task.assigned', actor: $by,
                );
            }

            return $told;
        });
    }

    private function groupOn(TaskBoard $board, string $groupId): TaskGroup
    {
        return TaskGroup::query()->where('board_id', $board->id)->find($groupId)
            ?? throw ValidationException::withMessages(['group_id' => 'That group is not on this board.']);
    }

    /** The status named in $input (status_id, or `status` as a key or a name), or null when neither is given. */
    private function resolveStatus(TaskBoard $board, array $input): ?TaskStatus
    {
        if (! empty($input['status_id'])) {
            $own = TaskStatus::query()->where('board_id', $board->id)->find($input['status_id']);
            if ($own !== null) {
                return $own;
            }
            // A branch task shown on its company board (roll-up) is sent the
            // company board's status: take the task's board's of the same name.
            $other = TaskStatus::query()->find($input['status_id']);
            $wanted = $other ? mb_strtolower(trim($other->name)) : null;

            return ($wanted === null ? null : TaskStatus::query()->where('board_id', $board->id)->get()
                ->first(fn (TaskStatus $s) => mb_strtolower(trim($s->name)) === $wanted))
                ?? throw ValidationException::withMessages(['status_id' => $other
                    ? "The board this task is on has no status called {$other->name}."
                    : 'That status is not on this board.']);
        }

        if (! isset($input['status']) || $input['status'] === '') {
            return null;
        }

        $wanted = (string) $input['status'];

        return TaskStatus::query()->where('board_id', $board->id)->where('key', $wanted)->first()
            ?? TaskStatus::query()->where('board_id', $board->id)->get()
                ->first(fn (TaskStatus $s) => mb_strtolower($s->name) === mb_strtolower($wanted))
            ?? throw ValidationException::withMessages(['status' => "This board has no status called {$wanted}."]);
    }

    private function applyStatus(Task $task, TaskStatus $status, bool $wasDone): void
    {
        $task->status_id = $status->id;
        $task->status = $status->statusKey();
        $task->setRelation('statusRow', $status);

        if ($status->is_done && ! $wasDone) {
            $task->completed_at = now();
        } elseif (! $status->is_done) {
            $task->completed_at = null;
        }
    }

    /** @return array{status: string, status_id: ?string, status_name: string, status_key: string, is_done: bool} */
    private function statusOf(Task $task): array
    {
        $row = $task->status_id ? $task->statusRow : null;
        $name = $row?->name ?? (Task::STATUSES[$task->status] ?? (string) $task->status);

        return [
            'status' => $name,
            'status_id' => $task->status_id,
            'status_name' => $name,
            'status_key' => (string) $task->status,
            'is_done' => $row?->is_done ?? $task->status === Task::STATUS_DONE,
        ];
    }

    /**
     * column_id => value; null clears. Each value is checked against its
     * column's type before anything is written.
     *
     * @param  array<string, mixed>  $values
     */
    private function writeValues(Task $task, array $values, ?User $actor, bool $announce = false): void
    {
        $columns = TaskColumn::query()->where('board_id', $task->board_id)->get()->keyBy('id');
        $assignable = null;
        $rows = [];

        foreach ($values as $columnId => $value) {
            $key = "values.{$columnId}";
            $column = $columns->get($columnId)
                ?? $columns->first(fn (TaskColumn $c) => mb_strtolower(trim($c->name)) === mb_strtolower(trim((string) $columnId)))
                ?? throw ValidationException::withMessages([$key => "This board has no column called {$columnId}."]);

            if ($value === null) {
                $rows[$column->id] = null;

                continue;
            }

            [$row, $why] = $this->encode($column, $value, $task->board, $assignable);
            $ok = $row !== null;
            // A card's Technician is its job's (Jose, 2026-10-22): the job takes it first, or nothing is saved.
            if ($ok && $column->type === 'person' && JobTechnicianSync::isTechnicianColumn($column)) {
                JobTechnicianSync::toJob($task, $value, $key);
            }

            if (! $ok) {
                throw ValidationException::withMessages([$key => $why]);
            }
            if ($task->sensitive && SensitiveTasks::sealsColumn($column->type)) {
                $row['value_text'] = SensitiveTasks::seal($row['value_text']);
            }
            $rows[$column->id] = $row;
        }

        $was = TaskColumnValue::query()->with('column')->where('task_id', $task->id)
            ->whereIn('column_id', array_keys($rows))->get()->keyBy('column_id');

        foreach ($rows as $columnId => $row) {
            $row === null
                ? TaskColumnValue::query()->where('task_id', $task->id)->where('column_id', $columnId)->delete()
                : TaskColumnValue::query()->updateOrCreate(
                    ['task_id' => $task->id, 'column_id' => $columnId],
                    ['organization_id' => $task->organization_id] + $row,
                );
        }

        // Ids only: a text value can hold anything somebody typed. The words
        // go to the task's own Activity log, which erasure reaches.
        $this->audit->log('task.values_changed', $task, metadata: ['column_ids' => array_keys($rows)], actor: $actor);
        $now = TaskColumnValue::query()->with('column')->where('task_id', $task->id)
            ->whereIn('column_id', array_keys($rows))->get()->keyBy('column_id');
        foreach (array_keys($rows) as $columnId) {
            $from = $was->has($columnId) ? ColumnConverter::words($columns[$columnId], $was[$columnId]) : null;
            $to = $now->has($columnId) ? ColumnConverter::words($columns[$columnId], $now[$columnId]) : null;
            if ($from !== $to) {
                $this->activity($task, $columnId, $columns[$columnId]->name, $from, $to, $actor);
                if ($announce) {
                    // Monday's "when Area changes to Connecticut" (parity audit 2026-11-13):
                    // one event per column that changed, its value as a person reads it.
                    $payload = [
                        'assignee_user_id' => $task->assignee_user_id,
                        'assignee_user_ids' => $this->ownerIds($task),
                        'board_id' => $task->board_id,
                        'board_name' => $task->board?->name,
                        'before' => ['value' => $from],
                        'after' => $this->snapshot($task) + ['column_id' => $columnId, 'column' => $columns[$columnId]->name, 'value' => $to],
                    ];
                    // In the task's own organization: a command's outer transaction can commit after its tenant run ended.
                    DB::afterCommit(fn () => app(TenantContext::class)->run(
                        Organization::query()->withoutGlobalScopes()->findOrFail($task->organization_id),
                        // emitAfterCommit, not emit: with no transaction open it emits now, and an
                        // import's silenced emitter (MondayImport) still silences it.
                        fn () => $this->events->emitAfterCommit('task.column_changed', $task, $payload),
                    ));
                }
            }
        }
    }

    /**
     * One value as its stored row for [column], or null with why not. The
     * one place a type's rule lives: writing a task and converting a column
     * to another type both come here.
     *
     * @param  list<string>|null  $assignable  filled on first use of a person column
     * @return array{0: ?array<string, mixed>, 1: string}
     */
    public function encode(TaskColumn $column, mixed $value, TaskBoard $board, ?array &$assignable = null): array
    {
        $row = ['value_text' => null, 'value_number' => null, 'value_date' => null, 'value_user_id' => null];
        $ok = true;
        $why = '';
        $string = fn (int $max) => is_string($value) && trim($value) !== '' && mb_strlen($value) <= $max;

        switch ($column->type) {
            case 'text':
                $ok = is_string($value) && mb_strlen($value) <= 5000;
                $why = 'Text, up to 5000 characters.';
                $row['value_text'] = $value;
                break;
            case 'long_text':
                $ok = is_string($value) && mb_strlen($value) <= 20000;
                $why = 'Text, up to 20000 characters.';
                $row['value_text'] = $value;
                break;
            case 'phone':
                $digits = is_string($value) ? preg_replace('/\D/', '', $value) : '';
                $ok = $string(40) && strlen($digits) >= 7 && strlen($digits) <= 15 && preg_match('/^[\d\s()+.\-]+$/', $value);
                $why = 'A phone number, 7 to 15 digits.';
                $row['value_text'] = $ok ? trim($value) : null;
                break;
            case 'email':
                $ok = $string(254) && filter_var(trim($value), FILTER_VALIDATE_EMAIL) !== false;
                $why = 'An email address.';
                $row['value_text'] = $ok ? trim($value) : null;
                break;
            case 'url':
                $ok = $string(2000) && filter_var(trim($value), FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', trim($value));
                $why = 'A web address starting http:// or https://.';
                $row['value_text'] = $ok ? trim($value) : null;
                break;
            case 'datetime':
                $ok = is_string($value) && (\DateTime::createFromFormat('!Y-m-d H:i', $value) ?: null)?->format('Y-m-d H:i') === $value;
                $why = 'A date and time as YYYY-MM-DD HH:MM.';
                $row['value_text'] = $value;
                break;
            case 'tags':
                $ids = array_column($column->options(), 'id');
                $ok = is_array($value) && array_is_list($value) && $value !== []
                    && array_diff($value, $ids) === [] && count($value) === count(array_unique($value));
                $why = 'A list of this column\'s options.';
                $row['value_text'] = $ok ? json_encode(array_values($value)) : null;
                break;
            case 'link':
                $ok = is_string($value) && self::linkOf($value) !== null;
                $why = 'A customer or job, as customer:<id> or job:<id>.';
                $row['value_text'] = $value;
                break;
            case 'number':
            case 'currency':
                $ok = (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)))
                    && abs((float) $value) < 1e11;
                $why = 'This column takes a number.';
                $row['value_number'] = $ok ? (float) $value : null;
                break;
            case 'date':
                $ok = is_string($value) && (\DateTime::createFromFormat('!Y-m-d', $value) ?: null)?->format('Y-m-d') === $value;
                $why = 'A date as YYYY-MM-DD.';
                $row['value_date'] = $value;
                break;
            case 'person':
                $assignable ??= app(TaskBoards::class)->assignable($board)->pluck('id')->all();
                $ok = in_array($value, $assignable, true);
                $why = 'That person cannot be named on this board.';
                $row['value_user_id'] = $value;
                break;
            case 'people':
                // Several people (Monday's People column): a list of user ids.
                $assignable ??= app(TaskBoards::class)->assignable($board)->pluck('id')->all();
                $ids = is_array($value) && array_is_list($value) ? array_values(array_unique($value)) : null;
                $ok = $ids !== null && $ids !== [] && count($ids) <= 50 && array_diff($ids, $assignable) === [];
                $why = 'A list of people who can be named on this board.';
                $row['value_text'] = $ok ? json_encode($ids) : null;
                break;
            case 'timeline':
                $day = fn ($d) => is_string($d) && (\DateTime::createFromFormat('!Y-m-d', $d) ?: null)?->format('Y-m-d') === $d;
                $ok = is_array($value) && $day($value['from'] ?? null) && $day($value['to'] ?? null) && $value['from'] <= $value['to'];
                $why = 'A range as {from, to}, YYYY-MM-DD, from no later than to.';
                $row['value_date'] = $ok ? $value['from'] : null;
                $row['value_text'] = $ok ? $value['to'] : null;
                break;
            case 'location':
                // {address, lat|null, lng|null}
                $lat = $value['lat'] ?? null;
                $lng = $value['lng'] ?? null;
                $ok = is_array($value) && is_string($value['address'] ?? null) && trim($value['address']) !== ''
                    && mb_strlen($value['address']) <= 500
                    && ($lat === null || (is_numeric($lat) && abs((float) $lat) <= 90))
                    && ($lng === null || (is_numeric($lng) && abs((float) $lng) <= 180));
                $why = 'A place as {address, lat, lng}; lat and lng may be empty.';
                $row['value_text'] = $ok ? json_encode(['address' => trim($value['address']),
                    'lat' => $lat === null ? null : (float) $lat, 'lng' => $lng === null ? null : (float) $lng]) : null;
                break;
            case 'rating':
                $max = (int) ($column->settings['max'] ?? 5);
                $ok = is_int($value) || (is_string($value) && ctype_digit($value));
                $ok = $ok && (int) $value >= 0 && (int) $value <= $max;
                $why = "A whole number from 0 to {$max}.";
                $row['value_number'] = $ok ? (int) $value : null;
                break;
            case 'files':
                // Files already on the task (its attachments), by id.
                $ids = is_array($value) && array_is_list($value) ? array_values(array_unique(array_map('strval', $value))) : null;
                $ok = $ids !== null && $ids !== [] && count($ids) <= 50
                    // Only files on this board's task updates (audit 11-27: any id showed another record's file name).
                    && Attachment::query()->whereIn('id', $ids)->where('attachable_type', 'task_updates')
                        ->whereIn('attachable_id', TaskUpdate::query()->select('id')
                            ->whereIn('task_id', Task::withTrashed()->where('board_id', $board->id)->select('id')))
                        ->count() === count($ids);
                $why = 'A list of files added to this task.';
                $row['value_text'] = $ok ? json_encode($ids) : null;
                break;
            case 'connect':
            case 'dependency':
                // Other tasks: anywhere in the organization (connect) or on this board (dependency).
                $ids = is_array($value) && array_is_list($value) ? array_values(array_unique(array_map('strval', $value))) : null;
                $found = $ids === null ? 0 : Task::query()->whereIn('id', $ids)
                    ->when($column->type === 'dependency', fn ($q) => $q->where('board_id', $board->id))->count();
                $ok = $ids !== null && $ids !== [] && count($ids) <= 50 && $found === count($ids);
                $why = $column->type === 'dependency' ? 'A list of tasks on this board.' : 'A list of tasks.';
                $row['value_text'] = $ok ? json_encode($ids) : null;
                break;
            case 'last_updated':
            case 'creation_log':
            case 'mirror':
                // Read from the task (or the tasks it is connected to); nothing to store.
                $ok = false;
                $why = 'This column fills itself in.';
                break;
            case 'formula':
                // Worked out from the other columns where it is shown; nothing to store.
                $ok = false;
                $why = 'A formula column works itself out.';
                break;
            case 'checkbox':
                $ok = in_array($value, [true, false, 0, 1, '0', '1'], true);
                $why = 'This column takes true or false.';
                $row['value_number'] = $ok && (bool) $value ? 1 : 0;
                break;
            default: // status, dropdown: the option's id
                $ok = is_string($value) && in_array($value, array_column($column->options(), 'id'), true);
                $why = 'That is not one of this column\'s options.';
                $row['value_text'] = $value;
        }

        return [$ok ? $row : null, $why];
    }

    /**
     * A link value as {type, id, label}, or null when it names nothing in this
     * organization. ponytail: one query per linked value; batch if boards grow.
     *
     * @return array{type: string, id: string, label: string}|null
     */
    public static function linkOf(?string $value): ?array
    {
        if (! is_string($value) || ! preg_match('/^(customer|job):([0-9a-f\-]{36})$/i', $value, $m)) {
            return null;
        }
        $model = $m[1] === 'customer' ? Customer::query()->find($m[2]) : Job::query()->with('customer:id,name')->find($m[2]);
        if ($model === null) {
            return null;
        }

        return ['type' => $m[1], 'id' => $model->id, 'label' => $m[1] === 'customer'
            ? (string) $model->name
            : trim($model->number.' · '.($model->customer?->name ?? ''), ' ·')];
    }

    private function snapshot(Task $task): array
    {
        return [
            'board_id' => $task->board_id,
            'parent_task_id' => $task->parent_task_id,
            'title' => $task->title,
            ...$this->statusOf($task),
            'assignee_user_id' => $task->assignee_user_id,
            'assignee_user_ids' => $this->ownerIds($task),
            'created_by_user_id' => $task->created_by_user_id,
            'group_id' => $task->group_id,
            'due_on' => $task->due_on?->toDateString(),
            'about_type' => $task->about_type,
            'about_id' => $task->about_id,
        ];
    }
}
