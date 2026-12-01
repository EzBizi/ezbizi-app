<?php

namespace Tests\Feature\Hr;

use App\Models\AutomationEvent;
use App\Models\EmploymentEvent;
use App\Models\HrTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Onboarding and offboarding task lists (BambooHR review #1, 2026-11-30). */
class HrTaskListsTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_a_list_lands_on_the_matching_person_with_assignees_and_due_dates(): void
    {
        $t = $this->provisionTenant('Alpha');
        $manager = $this->userWithRole($t, 'Manager', ['hr.view'], 'manager@alpha.test');
        $hire = $this->userWithRole($t, 'Technician', ['hr.view'], 'hire@alpha.test');
        $office = $this->userWithRole($t, 'Office', ['hr.view'], 'office@alpha.test');
        $this->inTenant($t['org'], function () use ($hire, $manager, $t) {
            $hire->forceFill(['reports_to_user_id' => $manager->id, 'hours_type' => 'full_time'])->save();
            EmploymentEvent::create(['organization_id' => $t['org']->id, 'user_id' => $hire->id,
                'kind' => EmploymentEvent::STARTED, 'occurred_on' => '2026-12-01']);
        });
        $admin = $this->signedInAs($t['admin']);

        $post = fn (array $body) => $admin->postJson('/api/v1/hr/task-templates', $body + ['kind' => 'onboarding'])->assertCreated();
        $post(['name' => 'Order uniform', 'assignee_type' => 'manager', 'due_offset_days' => -3]);
        $post(['name' => 'Ride-along', 'assignee_type' => 'person', 'due_offset_days' => 7]);
        $post(['name' => 'Add to Workiz', 'assignee_type' => 'role', 'assignee_role_id' => $office->role_id]);
        // Filters that do NOT fit this hire: part-timers only, and another role only.
        $post(['name' => 'Part-time paperwork', 'assignee_type' => 'person', 'filter_hours_type' => 'part_time']);
        $post(['name' => 'Office keys', 'assignee_type' => 'person', 'filter_role_id' => $office->role_id]);

        $admin->postJson("/api/v1/hr/people/{$hire->id}/tasks/start", ['kind' => 'onboarding'])
            ->assertCreated()->assertJsonPath('data.created', 3);
        // Repeating never doubles a step.
        $admin->postJson("/api/v1/hr/people/{$hire->id}/tasks/start", ['kind' => 'onboarding'])
            ->assertJsonPath('data.created', 0);

        $tasks = collect($admin->getJson("/api/v1/hr/people/{$hire->id}/tasks")->assertOk()->json('data'))->keyBy('name');
        $this->assertSame(['Order uniform', 'Ride-along', 'Add to Workiz'], array_values(array_intersect(
            ['Order uniform', 'Ride-along', 'Add to Workiz'], $tasks->keys()->all())));
        $this->assertCount(3, $tasks);
        $this->assertSame('2026-11-28', $tasks['Order uniform']['due_on']);
        $this->assertSame($manager->id, $tasks['Order uniform']['assignee']['id']);
        $this->assertSame('2026-12-08', $tasks['Ride-along']['due_on']);
        $this->assertSame($hire->id, $tasks['Ride-along']['assignee']['id']);
        $this->assertSame($office->id, $tasks['Add to Workiz']['assignee']['id']);
        $this->assertNull($tasks['Add to Workiz']['due_on']);
        $this->assertSame(3, $this->inTenant($t['org'], fn () => AutomationEvent::where('event_key', 'hr_task.assigned')->count()));
    }

    public function test_the_assignee_ticks_their_own_task_and_the_last_tick_closes_the_list(): void
    {
        $t = $this->provisionTenant('Alpha');
        $hire = $this->userWithRole($t, 'Technician', ['hr.view'], 'hire@alpha.test');
        $other = $this->userWithRole($t, 'Helper', ['hr.view'], 'other@alpha.test');
        $admin = $this->signedInAs($t['admin']);
        $admin->postJson('/api/v1/hr/task-templates', ['kind' => 'onboarding', 'name' => 'Sign handbook', 'assignee_type' => 'person'])->assertCreated();
        $admin->postJson('/api/v1/hr/task-templates', ['kind' => 'onboarding', 'name' => 'Issue tablet', 'assignee_type' => 'user', 'assignee_user_id' => $t['admin']->id])->assertCreated();
        $admin->postJson("/api/v1/hr/people/{$hire->id}/tasks/start", ['kind' => 'onboarding'])->assertCreated();

        $mine = $this->signedInAs($hire)->getJson('/api/v1/hr/tasks/mine')->assertOk()->json('data');
        $this->assertCount(1, $mine);
        $this->assertSame('Sign handbook', $mine[0]['name']);

        // Someone it was not given to, without HR edit, cannot tick it.
        $this->signedInAs($other)->patchJson("/api/v1/hr/tasks/{$mine[0]['id']}", ['done' => true])->assertForbidden();
        // The assignee can tick, but not rename.
        $this->signedInAs($hire)->patchJson("/api/v1/hr/tasks/{$mine[0]['id']}", ['name' => 'x'])->assertForbidden();
        $this->signedInAs($hire)->patchJson("/api/v1/hr/tasks/{$mine[0]['id']}", ['done' => true])->assertOk()->assertJsonPath('data.done', true);

        $count = fn ($key) => $this->inTenant($t['org'], fn () => AutomationEvent::where('event_key', $key)->count());
        $this->assertSame(0, $count('onboarding.tasks_complete'), 'One step is still open.');

        $tablet = $this->inTenant($t['org'], fn () => HrTask::where('name', 'Issue tablet')->value('id'));
        $this->signedInAs($t['admin'])->patchJson("/api/v1/hr/tasks/{$tablet}", ['done' => true])->assertOk();
        $this->assertSame(2, $count('hr_task.completed'));
        $this->assertSame(1, $count('onboarding.tasks_complete'));
    }

    public function test_overdue_is_announced_once_and_lists_need_hr_edit(): void
    {
        $t = $this->provisionTenant('Alpha');
        $hire = $this->userWithRole($t, 'Technician', ['hr.view', 'hr.records.view'], 'hire@alpha.test');
        $this->signedInAs($hire)->postJson('/api/v1/hr/task-templates', ['kind' => 'onboarding', 'name' => 'x', 'assignee_type' => 'person'])->assertForbidden();
        // The Onboarding › Task lists pill reads on its own tab grant.
        $lists = $this->userWithRole($t, 'Coordinator', ['hr.task_lists.view'], 'lists@alpha.test');
        $this->signedInAs($lists)->getJson('/api/v1/hr/task-templates')->assertOk();

        $this->signedInAs($t['admin'])->postJson("/api/v1/hr/people/{$hire->id}/tasks", [
            'kind' => 'onboarding', 'name' => 'Ladder', 'assignee_user_id' => $hire->id, 'due_on' => now()->subDay()->toDateString(),
        ])->assertCreated()->assertJsonPath('data.overdue', true);

        $this->artisan('ezbizi:hr-tasks-overdue')->assertSuccessful();
        $this->artisan('ezbizi:hr-tasks-overdue')->assertSuccessful();
        $this->assertSame(1, $this->inTenant($t['org'], fn () => AutomationEvent::where('event_key', 'hr_task.overdue')->count()));
    }
}
