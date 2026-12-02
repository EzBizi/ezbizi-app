<?php

namespace App\Http\Controllers\Api;

use App\Models\HrTask;
use App\Models\HrTaskTemplate;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Hr\HrTaskLists;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Onboarding and offboarding task lists (BambooHR review #1, Jose 2026-11-30).
 *
 * The lists themselves (templates) are HR configuration: read with Records,
 * changed with `hr.edit`. A person's tasks are read with their record; anybody
 * a task is given to may tick it, and sees it under "My tasks".
 */
class HrTasksController extends Controller
{
    public function __construct(
        private readonly HrTaskLists $lists,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
    ) {}

    // ── Templates ────────────────────────────────────────────────

    /** GET /api/v1/hr/task-templates?kind= */
    public function templates(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('hr.records.view') || $request->user()->hasPermission('hr.task_lists.view'), Response::HTTP_FORBIDDEN);

        return response()->json(['data' => HrTaskTemplate::query()
            ->when($request->query('kind'), fn ($q, $k) => $q->where('kind', $k))
            ->orderBy('kind')->orderBy('position')->orderBy('created_at')->get()]);
    }

    /** POST /api/v1/hr/task-templates */
    public function storeTemplate(Request $request): JsonResponse
    {
        $this->mayEditLists($request);
        $template = HrTaskTemplate::create($request->validate($this->templateRules(true)) + [
            'organization_id' => $this->tenant->idOrFail(),
        ]);
        $this->audit->log('person.task_template_added', $template);

        return response()->json(['data' => $template], Response::HTTP_CREATED);
    }

    /** PATCH /api/v1/hr/task-templates/{template} */
    public function updateTemplate(Request $request, HrTaskTemplate $template): JsonResponse
    {
        $this->mayEditLists($request);
        $template->update($request->validate($this->templateRules(false)));
        $this->audit->log('person.task_template_changed', $template);

        return response()->json(['data' => $template->fresh()]);
    }

    /** DELETE /api/v1/hr/task-templates/{template} — tasks already handed out stay. */
    public function destroyTemplate(Request $request, HrTaskTemplate $template): JsonResponse
    {
        $this->mayEditLists($request);
        $template->delete();
        $this->audit->log('person.task_template_removed', $template);

        return response()->json(['data' => ['deleted' => true]]);
    }

    // ── A person's tasks ─────────────────────────────────────────

    /** GET /api/v1/hr/people/{user}/tasks */
    public function forPerson(User $user): JsonResponse
    {
        $this->authorize('view', $user);

        return response()->json(['data' => HrTask::query()->with('assignee:id,name')
            ->where('user_id', $user->getKey())->orderBy('kind')->orderByRaw('due_on is null')->orderBy('due_on')
            ->orderBy('created_at')->get()->map(fn (HrTask $t) => $this->present($t))]);
    }

    /** POST /api/v1/hr/people/{user}/tasks/start {kind} — copy the list onto them. */
    public function start(Request $request, User $user): JsonResponse
    {
        $this->authorize('update', $user);
        $kind = $request->validate(['kind' => ['required', Rule::in(HrTaskTemplate::KINDS)]])['kind'];
        $created = $this->lists->start($user, $kind);
        $this->audit->log("person.{$kind}_tasks_started", $user, metadata: ['count' => $created->count()]);

        return response()->json(['data' => ['created' => $created->count()]], Response::HTTP_CREATED);
    }

    /** POST /api/v1/hr/people/{user}/tasks — one extra task, not from a list. */
    public function store(Request $request, User $user): JsonResponse
    {
        $this->authorize('update', $user);
        $input = $request->validate([
            'kind' => ['required', Rule::in(HrTaskTemplate::KINDS)],
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'assignee_user_id' => ['nullable', 'uuid', Rule::exists('users', 'id')->where('organization_id', $this->tenant->idOrFail())],
            'due_on' => ['nullable', 'date'],
        ]);
        $task = HrTask::create($input + ['organization_id' => $user->organization_id, 'user_id' => $user->getKey()]);
        $this->lists->announceAssigned($task);

        return response()->json(['data' => $this->present($task->load('assignee:id,name'))], Response::HTTP_CREATED);
    }

    /** PATCH /api/v1/hr/tasks/{task} {done?, assignee_user_id?, due_on?, name?, description?} */
    public function update(Request $request, HrTask $hrTask): JsonResponse
    {
        $task = $hrTask;
        $actor = $request->user();
        $input = $request->validate([
            'done' => ['sometimes', 'boolean'],
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'assignee_user_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('users', 'id')->where('organization_id', $this->tenant->idOrFail())],
            'due_on' => ['sometimes', 'nullable', 'date'],
        ]);
        $editsBeyondTick = array_diff(array_keys($input), ['done']) !== [];
        // The person it is given to may tick it; changing it is HR's.
        if ($editsBeyondTick || $task->assignee_user_id !== $actor->getKey()) {
            abort_unless($task->user !== null, Response::HTTP_NOT_FOUND);
            $this->authorize('update', $task->user);
        }

        $reassigned = array_key_exists('assignee_user_id', $input) && $input['assignee_user_id'] !== $task->assignee_user_id;
        $task->fill(array_diff_key($input, ['done' => 1]));
        if ($task->isDirty('due_on')) {
            $task->overdue_announced_at = null;
        }
        $task->save();
        if ($reassigned && $task->assignee_user_id !== null) {
            $this->lists->announceAssigned($task);
        }
        if (array_key_exists('done', $input)) {
            $this->lists->setDone($task, (bool) $input['done'], $actor);
        }

        return response()->json(['data' => $this->present($task->fresh()->load('assignee:id,name'))]);
    }

    /** DELETE /api/v1/hr/tasks/{task} */
    public function destroy(HrTask $hrTask): JsonResponse
    {
        $task = $hrTask;
        abort_unless($task->user !== null, Response::HTTP_NOT_FOUND);
        $this->authorize('update', $task->user);
        $task->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** GET /api/v1/hr/tasks/mine — open tasks given to me, any HR grant or none. */
    public function mine(Request $request): JsonResponse
    {
        return response()->json(['data' => HrTask::query()->with(['assignee:id,name', 'user:id,name'])
            ->where('assignee_user_id', $request->user()->getKey())->whereNull('completed_at')
            ->orderByRaw('due_on is null')->orderBy('due_on')->limit(200)->get()
            ->map(fn (HrTask $t) => $this->present($t) + ['person' => $t->user?->name])]);
    }

    private function present(HrTask $t): array
    {
        return [
            'id' => $t->id,
            'kind' => $t->kind,
            'name' => $t->name,
            'description' => $t->description,
            'person_id' => $t->user_id,
            'assignee' => $t->assignee_user_id ? ['id' => $t->assignee_user_id, 'name' => $t->assignee?->name] : null,
            'due_on' => $t->due_on?->toDateString(),
            'overdue' => $t->completed_at === null && $t->due_on !== null && $t->due_on->lt(today()),
            'done' => $t->completed_at !== null,
            'completed_at' => $t->completed_at?->toIso8601String(),
            'from_list' => $t->template_id !== null,
        ];
    }

    private function mayEditLists(Request $request): void
    {
        abort_unless($request->user()->hasPermission('hr.edit'), Response::HTTP_FORBIDDEN);
    }

    private function templateRules(bool $creating): array
    {
        $org = $this->tenant->idOrFail();
        $req = $creating ? 'required' : 'sometimes';

        return [
            'kind' => [$req, Rule::in(HrTaskTemplate::KINDS)],
            'name' => [$req, 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'company_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('companies', 'id')->where('organization_id', $org)],
            'assignee_type' => [$req, Rule::in(HrTaskTemplate::ASSIGNEES)],
            'assignee_role_id' => ['nullable', 'required_if:assignee_type,role', 'uuid', Rule::exists('roles', 'id')->where('organization_id', $org)],
            'assignee_user_id' => ['nullable', 'required_if:assignee_type,user', 'uuid', Rule::exists('users', 'id')->where('organization_id', $org)],
            'due_offset_days' => ['sometimes', 'nullable', 'integer', 'min:-365', 'max:365'],
            'filter_role_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('roles', 'id')->where('organization_id', $org)],
            'filter_franchise_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('franchises', 'id')->where('organization_id', $org)],
            'filter_hours_type' => ['sometimes', 'nullable', Rule::in(['full_time', 'part_time'])],
            'position' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
