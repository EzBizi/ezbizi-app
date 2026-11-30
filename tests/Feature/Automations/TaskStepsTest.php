<?php

namespace Tests\Feature\Automations;

use App\Models\Automation;
use App\Models\AutomationEvent;
use App\Models\Notification;
use App\Models\Task;
use App\Models\TaskBoard;
use App\Support\Automations\ActionRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * Task Board steps (2026-10-13): a rule adds a task, gives it to somebody and
 * moves its status, written as the rule's creator through TaskWriter, with no
 * request or top-bar view behind the run.
 */
class TaskStepsTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_a_rule_adds_assigns_and_moves_a_task_and_a_viewer_rule_is_refused(): void
    {
        $t = $this->provisionTenant('Alpha');
        $viewer = $this->userWithRole($t, 'Viewer', ['tasks.view']);

        $this->inTenant($t['org'], function () use ($t, $viewer) {
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'task.created', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $runner = app(ActionRunner::class);
            $event = new AutomationEvent(['event_key' => 'job.created', 'payload' => [],
                'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]);

            $made = $runner->run(['type' => 'task.create', 'title' => 'Call back {{ missing }}'], $event, null, automation: $rule);
            $this->assertTrue($made['ok'], $made['detail']);
            $task = Task::query()->sole();
            $this->assertSame(TaskBoard::query()->where('franchise_id', $t['franchise']->id)->value('id'), $task->board_id);
            $this->assertSame($rule->id, $task->created_by_automation_id);

            $given = $runner->run(['type' => 'task.assign', 'user_field' => 'user:'.$viewer->id], $event, $task, automation: $rule);
            $this->assertTrue($given['ok'], $given['detail']);
            $this->assertSame($viewer->id, $task->fresh()->assignee_user_id);

            $moved = $runner->run(['type' => 'change_status', 'value' => 'done'], $event, $task->fresh(), automation: $rule);
            $this->assertTrue($moved['ok'], $moved['detail']);
            $this->assertSame('done', $task->fresh()->status);

            // A board's own status, by name in any case; one it lacks is refused.
            \App\Models\TaskStatus::create(['organization_id' => $t['org']->id, 'board_id' => $task->board_id,
                'name' => 'Waiting on parts', 'position' => 9, 'is_done' => false]);
            $custom = $runner->run(['type' => 'change_status', 'value' => 'waiting ON parts'], $event, $task->fresh(), automation: $rule);
            $this->assertTrue($custom['ok'], $custom['detail']);
            $unknown = $runner->run(['type' => 'change_status', 'value' => 'Invented'], $event, $task->fresh(), automation: $rule);
            $this->assertFalse($unknown['ok']);
            $this->assertStringContainsString('no status called Invented', $unknown['detail']);

            // A rule may do nothing its creator could not: a viewer cannot edit
            // a franchise board by hand, so their rule is refused, not obeyed.
            $theirs = Automation::create(['name' => 'V', 'trigger_key' => 'task.created', 'is_active' => false, 'created_by' => $viewer->id]);
            $before = $task->fresh()->status_id;
            $refused = $runner->run(['type' => 'change_status', 'value' => 'stuck'], $event, $task->fresh(), automation: $theirs);
            $this->assertFalse($refused['ok']);
            $this->assertSame($before, $task->fresh()->status_id, 'a refused rule changes nothing');
        });
    }

    /** Jose, 2026-10-22: the card filled from the job, owned by EzBizi, the technician tagged in a column. */
    public function test_a_job_card_carries_the_jobs_client_and_technician_and_no_owner(): void
    {
        $t = $this->provisionTenant('Alpha');
        $tech = $this->userWithRole($t, 'Tech', ['tasks.view']);

        $this->inTenant($t['org'], function () use ($t, $tech) {
            $customer = \App\Models\Customer::create(['owning_franchise_id' => $t['franchise']->id, 'number' => 'C-1',
                'name' => 'Ann Client', 'phone' => '+13055550123', 'address_line1' => '1 Main St', 'city' => 'Columbus']);
            $job = \App\Models\Job::create(['franchise_id' => $t['franchise']->id, 'customer_id' => $customer->id, 'number' => 'J-7',
                'title' => 'Chimney Sweep', 'status' => 'scheduled', 'currency' => 'USD', 'performed_by_user_id' => $tech->id]);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'job.payment_received', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $event = new AutomationEvent(['event_key' => 'job.payment_received', 'payload' => [],
                'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]);

            $made = app(ActionRunner::class)->run(['type' => 'task.create', 'title' => 'Paid: {{number}}', 'group' => 'Project Management',
                'values' => ['Client name' => '{{customer_name}}', 'Phone number' => '{{customer_phone}}',
                    'Description' => '{{title}} · {{customer_address}}', 'Technician' => '{{technician_user_id}}', 'Empty' => '{{nothing}}']],
                $event, $job, automation: $rule);

            $this->assertTrue($made['ok'], $made['detail']);
            $task = Task::query()->sole();
            $this->assertSame([], $task->owners()->pluck('user_id')->all(), 'EzBizi made it; no person owns it');
            $cols = \App\Models\TaskColumn::query()->where('board_id', $task->board_id)->pluck('type', 'name');
            $this->assertSame('person', $cols['Technician']);
            $this->assertArrayNotHasKey('Empty', $cols->all(), 'a blank value makes no column');
            $value = fn (string $name) => $task->values()->where('column_id', \App\Models\TaskColumn::query()
                ->where('board_id', $task->board_id)->where('name', $name)->value('id'))->first();
            $this->assertSame('Ann Client', $value('Client name')->value_text);
            $this->assertSame('+13055550123', $value('Phone number')->value_text);
            $this->assertSame('Chimney Sweep · 1 Main St, Columbus', $value('Description')->value_text);
            $this->assertSame($tech->id, $value('Technician')->value_user_id);
        });
    }

    /** Jose 11-17: a missed-call task opens the caller's lead; no lead, nothing linked. */
    public function test_a_task_from_a_call_is_about_the_callers_lead(): void
    {
        $t = $this->provisionTenant('Alpha');

        $this->inTenant($t['org'], function () use ($t) {
            $lead = \App\Models\Lead::create(['organization_id' => $t['org']->id, 'company_id' => $t['company']->id, 'franchise_id' => $t['franchise']->id,
                'source' => 'website_form', 'remote_id' => 'call-1', 'status' => 'NEW', 'received_at' => now(), 'contact_name' => 'Ann', 'phone_digits' => '13055550101']);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'reports.call.missed', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $call = fn (string $from) => new AutomationEvent(['event_key' => 'reports.call.missed', 'payload' => ['from' => $from],
                'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]);

            app(ActionRunner::class)->run(['type' => 'task.create', 'title' => 'Call back'], $call('+1 (305) 555-0101'), null, automation: $rule);
            app(ActionRunner::class)->run(['type' => 'task.create', 'title' => 'Call stranger'], $call('+13055550199'), null, automation: $rule);

            $this->assertSame(['lead', $lead->id], [Task::query()->where('title', 'Call back')->value('about_type'), Task::query()->where('title', 'Call back')->value('about_id')]);
            $this->assertNull(Task::query()->where('title', 'Call stranger')->value('about_type'));
        });
    }

    public function test_a_rule_moves_a_task_to_a_group_on_its_own_board_only(): void
    {
        $t = $this->provisionTenant('Alpha');

        $this->inTenant($t['org'], function () use ($t) {
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'task.status_changed', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $runner = app(ActionRunner::class);
            $event = new AutomationEvent(['event_key' => 'job.created', 'payload' => [],
                'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]);
            $runner->run(['type' => 'task.create', 'title' => 'T'], $event, null, automation: $rule);
            $task = Task::query()->sole();
            $finished = \App\Models\TaskGroup::create(['organization_id' => $t['org']->id, 'board_id' => $task->board_id, 'name' => 'Finished', 'position' => 9]);
            $elsewhere = \App\Models\TaskGroup::create(['organization_id' => $t['org']->id,
                'board_id' => TaskBoard::create(['organization_id' => $t['org']->id, 'kind' => 'personal', 'owner_user_id' => $t['admin']->id, 'name' => 'Mine'])->id,
                'name' => 'Other', 'position' => 9]);

            $moved = $runner->run(['type' => 'task.move_group', 'group_id' => $finished->id], $event, $task, automation: $rule);
            $this->assertTrue($moved['ok'], $moved['detail']);
            $this->assertSame($finished->id, $task->fresh()->group_id);

            $again = $runner->run(['type' => 'task.move_group', 'group_id' => $finished->id], $event, $task->fresh(), automation: $rule);
            $this->assertTrue($again['skipped'] ?? false, 'already there is a skip, not a failure');

            $refused = $runner->run(['type' => 'task.move_group', 'group_id' => $elsewhere->id], $event, $task->fresh(), automation: $rule);
            $this->assertFalse($refused['ok'], 'a group on another board is refused');
            $this->assertSame($finished->id, $task->fresh()->group_id);
        });
    }

    /** Jose, 2026-10-20: one complaint task with both owners, in Customer Experience, its columns filled. */
    public function test_one_task_has_every_owner_its_group_and_its_columns(): void
    {
        $t = $this->provisionTenant('Alpha');
        $second = $this->userWithRole($t, 'Viewer', ['tasks.view']);

        $this->inTenant($t['org'], function () use ($t, $second) {
            $board = TaskBoard::query()->where('franchise_id', $t['franchise']->id)->first();
            $group = \App\Models\TaskGroup::query()->create(['board_id' => $board->id, 'name' => 'Customer Experience', 'position' => 9]);
            $col = \App\Models\TaskColumn::query()->create(['board_id' => $board->id, 'name' => 'Phone number', 'type' => 'text', 'position' => 1]);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'lead.received', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $event = new AutomationEvent(['event_key' => 'lead.received', 'payload' => ['after' => ['phone' => '+13055550123']],
                'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]);

            $made = app(ActionRunner::class)->run(['type' => 'task.create', 'title' => 'Complaint',
                'assignees' => ['user:'.$t['admin']->id, 'user:'.$second->id], 'group' => 'Customer Experience',
                'values' => ['Phone number' => '{{phone}}']], $event, null, automation: $rule);

            $this->assertTrue($made['ok'], $made['detail']);
            $task = Task::query()->sole();
            $this->assertSame([$t['admin']->id, $second->id], $task->owners()->pluck('user_id')->all());
            $this->assertSame($group->id, $task->group_id);
            $this->assertSame('+13055550123', $task->values()->where('column_id', $col->id)->value('value_text'));

            // A group the board lacks is made there, once (PM Action 1, 2026-10-22).
            foreach ([1, 2] as $_) {
                $again = app(ActionRunner::class)->run(['type' => 'task.create', 'title' => 'Paid', 'assignee' => 'user:'.$t['admin']->id,
                    'group' => 'Project Management'], $event, null, automation: $rule);
                $this->assertTrue($again['ok'], $again['detail']);
            }
            $made = $board->groups()->where('name', 'Project Management')->sole();
            $this->assertSame(2, Task::query()->where('group_id', $made->id)->count());
        });
    }

    /** Health sweep 2026-11-17: "{{started_at}}" into a date column crashed every missed-call task. */
    public function test_a_timestamp_into_a_date_column_is_that_day(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->inTenant($t['org'], function () use ($t) {
            $board = TaskBoard::query()->where('franchise_id', $t['franchise']->id)->first();
            $col = \App\Models\TaskColumn::query()->create(['board_id' => $board->id, 'name' => 'Date Received', 'type' => 'date', 'position' => 1]);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'reports.call.missed', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $event = new AutomationEvent(['event_key' => 'reports.call.missed', 'payload' => ['started_at' => '2026-11-16T22:17:50.883Z'],
                'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]);

            $made = app(ActionRunner::class)->run(['type' => 'task.create', 'title' => 'Missed', 'assignee' => 'user:'.$t['admin']->id,
                'values' => ['Date Received' => '{{started_at}}']], $event, null, automation: $rule);

            $this->assertTrue($made['ok'], $made['detail']);
            $this->assertSame('2026-11-16', (string) substr((string) Task::query()->sole()->values()->where('column_id', $col->id)->value('value_date'), 0, 10));
        });
    }

    /** Jose 11-30 (row 74): a missed-call task gets "Missed call at <branch time>" with the caller, and its owner is @mentioned; a repeat call adds another. */
    public function test_a_missed_call_task_carries_the_time_and_mentions_its_owner(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->inTenant($t['org'], function () use ($t) {
            $t['franchise']->forceFill(['timezone' => 'America/New_York'])->save();
            $owner = $this->userWithRole($t, 'Dispatcher', ['tasks.view', 'tasks.edit']);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'reports.call.missed', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $call = fn (string $at) => new AutomationEvent(['event_key' => 'reports.call.missed', 'payload' => ['started_at' => $at, 'from' => '+13055550101'],
                'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]);
            $step = ['type' => 'task.create', 'title' => 'Call back +13055550101', 'dedupe' => '{{from}}', 'assignee' => 'user:'.$owner->id];

            $made = app(ActionRunner::class)->run($step, $call('2026-11-30T19:05:00Z'), null, automation: $rule);
            $this->assertTrue($made['ok'], $made['detail']);
            $task = Task::query()->sole();
            $update = \App\Models\TaskUpdate::query()->where('task_id', $task->id)->sole();
            $this->assertSame('Missed call at 2:05 PM EST, Mon Nov 30 from +13055550101. @'.$owner->name, $update->body);
            $this->assertSame([(string) $owner->id], $update->mentions);
            $this->assertTrue(\App\Models\Notification::query()->where('user_id', $owner->id)->exists(), 'the owner is told');

            app(ActionRunner::class)->run($step, $call('2026-11-30T20:10:00Z'), null, automation: $rule);
            $this->assertSame(1, Task::query()->count(), 'one task per caller');
            $this->assertSame(2, \App\Models\TaskUpdate::query()->where('task_id', $task->id)->count(), 'the repeat call is on it too');
        });
    }

    /** Row 74 backfill: an open call-back task without the update gets one, tagged but not rung; a second run adds nothing. */
    public function test_the_backfill_adds_the_missed_call_update_once_without_a_bell(): void
    {
        $t = $this->provisionTenant('Alpha');
        $owner = $this->userWithRole($t, 'Dispatcher', ['tasks.view', 'tasks.edit']);
        $task = $this->inTenant($t['org'], function () use ($t, $owner) {
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'reports.call.missed', 'is_active' => false, 'created_by' => $t['admin']->id]);
            app(ActionRunner::class)->run(['type' => 'task.create', 'title' => 'Call back +13055550101', 'assignee' => 'user:'.$owner->id],
                new AutomationEvent(['event_key' => 'reports.call.missed', 'payload' => ['from' => '+13055550101'],
                    'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]), null, automation: $rule);
            \App\Models\TaskUpdate::query()->forceDelete(); // made before row 74
            \App\Models\Notification::query()->delete();

            return Task::query()->sole();
        });

        $this->artisan('ezbizi:backfill-missed-call-notes')->expectsOutputToContain('1 open')->assertSuccessful();
        $this->artisan('ezbizi:backfill-missed-call-notes')->assertSuccessful();

        $this->inTenant($t['org'], function () use ($task, $owner) {
            $update = \App\Models\TaskUpdate::query()->where('task_id', $task->id)->sole();
            $this->assertStringStartsWith('Missed call at ', $update->body);
            $this->assertStringContainsString('from +13055550101. @'.$owner->name, $update->body);
            $this->assertSame([(string) $owner->id], $update->mentions);
            $this->assertSame(0, \App\Models\Notification::query()->count(), 'no bell for an old task');
        });
    }

    /** Jose, 2026-11-17: Area blank on every missed-call task. A label picks the option; an unknown one is left blank and said. */
    public function test_an_option_column_takes_a_label_and_leaves_an_unknown_one_blank(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->inTenant($t['org'], function () use ($t) {
            $board = TaskBoard::query()->where('franchise_id', $t['franchise']->id)->first();
            $col = \App\Models\TaskColumn::query()->create(['board_id' => $board->id, 'name' => 'Area', 'type' => 'status', 'position' => 1,
                'settings' => ['options' => [['id' => 'o1', 'label' => 'Ohio', 'colour' => '#000000'], ['id' => 'o2', 'label' => 'Texas', 'colour' => '#000000']]]]);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'reports.call.missed', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $run = fn (string $branch) => app(ActionRunner::class)->run(['type' => 'task.create', 'title' => 'Missed '.$branch, 'assignee' => 'user:'.$t['admin']->id,
                'values' => ['Area' => '{{branch}}']], new AutomationEvent(['event_key' => 'reports.call.missed', 'payload' => ['branch' => $branch],
                    'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]), null, automation: $rule);

            $this->assertTrue($run('ohio')['ok']);
            $this->assertSame('o1', Task::query()->where('title', 'Missed ohio')->sole()->values()->where('column_id', $col->id)->value('value_text'));
            $blank = $run('Massachusetts');
            $this->assertTrue($blank['ok'], $blank['detail']);
            $this->assertStringContainsString('Area "Massachusetts"', $blank['detail']);
            $this->assertFalse(Task::query()->where('title', 'Missed Massachusetts')->sole()->values()->where('column_id', $col->id)->exists());
        });
    }

    /** Desk for Jose, 2026-11-17: a dispatcher's complaint and the AI's are one task; the AI adds an update. */
    public function test_a_phone_dedupe_finds_the_caller_in_a_column_and_adds_an_update(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->inTenant($t['org'], function () use ($t) {
            $board = TaskBoard::query()->where('franchise_id', $t['franchise']->id)->first();
            $group = \App\Models\TaskGroup::query()->create(['board_id' => $board->id, 'name' => 'Customer Experience', 'position' => 9]);
            $phoneCol = \App\Models\TaskColumn::query()->create(['board_id' => $board->id, 'name' => 'Phone number', 'type' => 'text', 'position' => 1]);
            $mine = app(\App\Support\Tasks\TaskWriter::class)->create($board, ['title' => 'Angry about the chimney', 'group' => 'Customer Experience',
                'values' => [$phoneCol->id => '(305) 555-0123']], $t['admin']);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'lead.call_complaint', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $event = new AutomationEvent(['event_key' => 'lead.call_complaint', 'payload' => ['after' => ['phone' => '+13055550123', 'summary' => 'Wants the manager']],
                'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]);
            $step = ['type' => 'task.create', 'title' => '{{summary}}', 'assignee' => 'user:'.$t['admin']->id, 'group' => 'Customer Experience',
                'dedupe' => '{{phone}}', 'dedupe_days' => 3, 'on_duplicate' => 'comment', 'duplicate_note' => 'AI review also flagged this call: {{summary}}'];

            $made = app(ActionRunner::class)->run($step, $event, null, automation: $rule);

            $this->assertTrue($made['ok'], $made['detail']);
            $this->assertSame(1, Task::query()->count(), 'no second task');
            $this->assertStringContainsString('AI review also flagged this call: Wants the manager', (string) $mine->updates()->value('body'));

            $mine->forceFill(['created_at' => now()->subDays(4)])->saveQuietly();
            app(ActionRunner::class)->run($step, $event, null, automation: $rule);
            $this->assertSame(2, Task::query()->count(), 'an older one is not the same complaint');
        });
    }

    /** Eric via Jose, 2026-11-20: a dispatcher logs a complaint with only name and job number; the AI adds an update, never a twin. */
    public function test_a_dispatchers_complaint_by_job_number_gets_the_ai_update_and_a_missed_one_is_still_made(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->inTenant($t['org'], function () use ($t) {
            $board = TaskBoard::query()->where('franchise_id', $t['franchise']->id)->first();
            \App\Models\TaskGroup::query()->create(['board_id' => $board->id, 'name' => '🤝 Customer Relations Board - Natalie', 'position' => 9]);
            $jobCol = \App\Models\TaskColumn::query()->create(['board_id' => $board->id, 'name' => 'EzBizi Job #', 'type' => 'text', 'position' => 1]);
            $customer = \App\Models\Customer::factory()->create(['owning_franchise_id' => $t['franchise']->id, 'name' => 'Joe', 'phone' => '+13305550102']);
            $job = \App\Models\Job::factory()->create(['franchise_id' => $t['franchise']->id, 'customer_id' => $customer->id]);
            $dispatcher = app(\App\Support\Tasks\TaskWriter::class)->create($board, ['title' => 'Joe .', 'group' => '🤝 Customer Relations Board - Natalie',
                'values' => [$jobCol->id => $job->number]], $t['admin']);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'lead.call_complaint', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $step = ['type' => 'task.create', 'title' => '{{summary}}', 'assignee' => 'user:'.$t['admin']->id, 'group' => 'Customer Relations',
                'dedupe' => '{{phone}}', 'dedupe_days' => 7, 'on_duplicate' => 'comment', 'duplicate_note' => 'AI review also flagged this call: {{summary}}'];
            $call = fn (string $phone) => new AutomationEvent(['event_key' => 'lead.call_complaint', 'payload' => ['after' => ['phone' => $phone, 'summary' => 'Paid half, wants a date']],
                'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]);

            $made = app(ActionRunner::class)->run($step, $call('+13305550102'), null, automation: $rule);
            $this->assertTrue($made['ok'], $made['detail']);
            $this->assertSame(1, Task::query()->count(), 'no AI twin of the dispatcher\'s task');
            $this->assertStringContainsString('Paid half, wants a date', (string) $dispatcher->updates()->value('body'));

            $missed = app(ActionRunner::class)->run($step, $call('+12165550105'), null, automation: $rule);
            $this->assertTrue($missed['ok'], $missed['detail']);
            $this->assertSame(2, Task::query()->count(), 'a complaint nobody logged is still added');
        });
    }

    /** Desk for Jose, 2026-11-17: the caller replied or booked, so the untouched call-back task closes itself. */
    public function test_the_callers_untouched_call_back_task_is_closed_with_a_note(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->inTenant($t['org'], function () use ($t) {
            $board = TaskBoard::query()->where('franchise_id', $t['franchise']->id)->first();
            $maker = Automation::create(['name' => 'Missed', 'trigger_key' => 'reports.call.missed', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $open = app(\App\Support\Tasks\TaskWriter::class)->create($board, ['title' => 'NJ - PPC +13055550123'], $t['admin'], $maker->id);
            $touched = app(\App\Support\Tasks\TaskWriter::class)->create($board, ['title' => 'NJ - PPC +13055550123 again', 'status' => 'Working on it'], $t['admin'], $maker->id);
            $other = app(\App\Support\Tasks\TaskWriter::class)->create($board, ['title' => 'NJ - PPC +13055550999'], $t['admin'], $maker->id);
            $rule = Automation::create(['name' => 'Close', 'trigger_key' => 'lead.customer_replied', 'is_active' => false, 'created_by' => $t['admin']->id]);

            $done = app(ActionRunner::class)->run(['type' => 'task.complete_matching', 'board' => $board->id, 'made_by' => $maker->id,
                'phone' => '{{phone}}', 'note' => 'Closed: the caller replied.'], new AutomationEvent(['event_key' => 'lead.customer_replied',
                    'payload' => ['after' => ['phone' => '(305) 555-0123']]]), null, automation: $rule);

            $this->assertTrue($done['ok'], $done['detail']);
            $this->assertNotNull($open->fresh()->completed_at);
            $this->assertSame('Closed: the caller replied.', $open->updates()->value('body'));
            $this->assertNull($touched->fresh()->completed_at, 'a person already moved it');
            $this->assertNull($other->fresh()->completed_at, 'another number');
        });
    }

    /** Jose, 2026-11-17: the complaint rule made a duplicate "Customer Experience" group and left Area empty. */
    public function test_a_group_by_part_of_its_name_and_the_records_branch_as_area(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->inTenant($t['org'], function () use ($t) {
            $board = TaskBoard::query()->where('franchise_id', $t['franchise']->id)->first();
            $real = \App\Models\TaskGroup::query()->create(['board_id' => $board->id, 'name' => '🤝 Customer Relations Board - Adeline', 'position' => 9]);
            $area = \App\Models\TaskColumn::query()->create(['board_id' => $board->id, 'name' => 'Area', 'type' => 'status', 'position' => 1,
                'settings' => ['options' => [['id' => 'a1', 'label' => $t['franchise']->name, 'colour' => '#000000']]]]);
            $lead = \App\Models\Lead::create(['organization_id' => $t['org']->id, 'franchise_id' => $t['franchise']->id, 'source' => \App\Models\Lead::SOURCE_LOCAL_SERVICES,
                'remote_id' => 'c1', 'contact_name' => 'Pat', 'lead_type' => 'PHONE_CALL', 'status' => \App\Models\Lead::STATUS_NEW, 'received_at' => now()]);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'lead.call_complaint', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $made = app(ActionRunner::class)->run(['type' => 'task.create', 'title' => 'Complaint', 'assignee' => 'user:'.$t['admin']->id,
                'group' => 'Customer Relations', 'values' => ['Area' => '{{branch}}']],
                new AutomationEvent(['event_key' => 'lead.call_complaint', 'payload' => ['after' => []],
                    'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]), $lead, automation: $rule);

            $this->assertTrue($made['ok'], $made['detail']);
            $task = Task::query()->sole();
            $this->assertSame($real->id, $task->group_id, 'the board\'s own group, not a new one');
            $this->assertSame('a1', $task->values()->where('column_id', $area->id)->value('value_text'));
        });
    }

    /** Desk for Jose, 2026-11-18: Done, then back to Working on it; the rule still moved the task to Done. */
    public function test_a_status_change_undone_before_the_rule_runs_is_not_acted_on(): void
    {
        $t = $this->provisionTenant('Alpha');
        \Illuminate\Support\Facades\Queue::fake();   // the worker is late here, so the undo lands first
        $this->inTenant($t['org'], function () use ($t) {
            $board = TaskBoard::query()->where('franchise_id', $t['franchise']->id)->first();
            $rule = Automation::create(['organization_id' => $t['org']->id, 'name' => 'To Done', 'trigger_key' => 'task.status_changed', 'is_active' => true, 'created_by' => $t['admin']->id]);
            $rule->addVersion(null, [['type' => 'task.move_group', 'group' => 'Done']], $t['admin']);
            $w = app(\App\Support\Tasks\TaskWriter::class);
            $task = $w->create($board, ['title' => 'Job'], $t['admin']);
            $w->update($task->load('board'), ['status' => 'Done'], $t['admin']);
            $w->update($task->fresh()->load('board'), ['status' => 'Working on it'], $t['admin']);
            $done = AutomationEvent::query()->where('event_key', 'task.status_changed')->oldest('id')->first();

            app(\App\Support\Automations\AutomationEngine::class)->deliver($done);

            $this->assertSame('skipped', \App\Models\AutomationRun::query()->where('event_id', $done->id)->value('status'));
            $this->assertNotSame('Done', $task->fresh()->group?->name);
        });
    }

    /** Desk, 2026-11-18: two bad reviews got no task; the whole review as title overflowed the New-task bell. */
    public function test_a_long_title_is_cut_on_a_word_and_kept_whole_as_the_first_update(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->inTenant($t['org'], function () use ($t) {
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'lead.received', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $review = str_repeat('They left a mess with soot everywhere and nobody called back. ', 6);
            $made = app(ActionRunner::class)->run(['type' => 'task.create', 'title' => '{{comment}}', 'assignee' => 'user:'.$t['admin']->id],
                new AutomationEvent(['event_key' => 'lead.received', 'payload' => ['after' => ['comment' => $review]],
                    'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]), null, automation: $rule);

            $this->assertTrue($made['ok'], $made['detail']);
            $task = Task::query()->sole();
            $this->assertLessThanOrEqual(121, mb_strlen($task->title));
            $this->assertStringEndsWith('…', $task->title);
            $this->assertStringNotContainsString(' …', $task->title);
            $this->assertSame(trim($review), $task->updates()->value('body'));
        });
    }

    /** Desk, 2026-11-18: a task deleted before its "assign creator" rule ran counted as a failure. */
    public function test_a_step_on_a_task_deleted_before_it_ran_is_skipped(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->inTenant($t['org'], function () use ($t) {
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'task.created', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $done = app(ActionRunner::class)->run(['type' => 'task.assign', 'user_field' => 'created_by_user_id'],
                new AutomationEvent(['event_key' => 'task.created', 'subject_type' => (new Task)->getMorphClass(), 'subject_id' => (string) \Illuminate\Support\Str::uuid(), 'payload' => []]),
                null, automation: $rule);
            $this->assertTrue($done['ok']);
            $this->assertTrue($done['skipped'] ?? false);
        });
    }

    /** Desk for Jose, 11-19: a complaint at another company is made there, owned by its General Manager group person, never a failed run. */
    public function test_an_owner_who_cannot_be_on_the_board_gives_way_to_its_general_manager(): void
    {
        $t = $this->provisionTenant('Alpha');
        $other = $this->userWithRole($t, 'Helper', [], 'outside@example.test'); $other->forceFill(['is_active' => false])->saveQuietly(); // not assignable here
        $this->inTenant($t['org'], function () use ($t, $other) {
            $board = TaskBoard::query()->where('franchise_id', $t['franchise']->id)->first();
            \App\Models\TaskGroup::query()->create(['board_id' => $board->id, 'name' => 'General Manager - '.$t['admin']->name, 'position' => 9]);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'lead.call_complaint', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $made = app(ActionRunner::class)->run(['type' => 'task.create', 'title' => 'Complaint', 'assignees' => ['user:'.$other->id]],
                new AutomationEvent(['event_key' => 'lead.call_complaint', 'payload' => ['after' => []],
                    'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]), null, automation: $rule);

            $this->assertTrue($made['ok'], $made['detail']);
            $this->assertSame([$t['admin']->id], Task::query()->sole()->owners()->pluck('user_id')->all());
        });
    }

    /** Desk, 11-19: a missed-call task (no lead) gets client and job from the caller's number in its title. */
    public function test_a_missed_call_task_fills_from_the_number_in_its_title(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->inTenant($t['org'], function () use ($t) {
            $board = TaskBoard::query()->where('franchise_id', $t['franchise']->id)->first();
            $name = \App\Models\TaskColumn::query()->create(['board_id' => $board->id, 'name' => 'Client name', 'type' => 'text', 'position' => 1]);
            $customer = \App\Models\Customer::factory()->create(['owning_franchise_id' => $t['franchise']->id, 'name' => 'Sam Caller', 'phone' => '(732) 555-0199']);
            \App\Models\Job::factory()->create(['franchise_id' => $t['franchise']->id, 'customer_id' => $customer->id]);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'reports.call.missed', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $made = app(ActionRunner::class)->run(['type' => 'task.create', 'title' => '{{task_title}}', 'assignee' => 'user:'.$t['admin']->id, 'fill_from_record' => true],
                new AutomationEvent(['event_key' => 'reports.call.missed', 'payload' => ['task_title' => 'NJ - PPC +17325550199'],
                    'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]), null, automation: $rule);

            $this->assertTrue($made['ok'], $made['detail']);
            $this->assertSame('Sam Caller', \App\Models\TaskColumnValue::query()->where('column_id', $name->id)->value('value_text'));
        });
    }

    public function test_a_notification_can_go_to_whoever_the_task_is_given_to(): void
    {
        $t = $this->provisionTenant('Alpha');
        $worker = $this->userWithRole($t, 'Viewer', ['tasks.view']);

        $this->inTenant($t['org'], function () use ($t, $worker) {
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'task.created', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $runner = app(ActionRunner::class);
            $step = ['type' => 'notify', 'message' => 'A task for you', 'to_assignee' => true];

            $given = new AutomationEvent(['event_key' => 'task.created', 'payload' => ['assignee_user_id' => $worker->id, 'after' => []]]);
            $told = $runner->run($step, $given, null, automation: $rule);
            $this->assertTrue($told['ok'], $told['detail']);
            $this->assertSame([$worker->id], Notification::query()->pluck('user_id')->unique()->values()->all());

            // Nobody assigned and nobody else named is skipped, never "tell everybody".
            $nobody = $runner->run($step, new AutomationEvent(['event_key' => 'task.created', 'payload' => ['after' => []]]), null, automation: $rule);
            $this->assertTrue($nobody['skipped'] ?? false);
            $this->assertSame(1, Notification::query()->count());
        });
    }

    /** Bar's edit, 2026-10-13: named people saved as "a,b" told neither of them. */
    public function test_named_people_saved_as_one_joined_string_are_all_told(): void
    {
        $t = $this->provisionTenant('Alpha');
        $one = $this->userWithRole($t, 'Viewer', ['tasks.view']);
        $two = $this->userWithRole($t, 'Clerk', ['tasks.view']);

        $this->inTenant($t['org'], function () use ($t, $one, $two) {
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'task.created', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $told = app(ActionRunner::class)->run(
                ['type' => 'notify', 'message' => 'Hi', 'user_ids' => $one->id.','.$two->id],
                new AutomationEvent(['event_key' => 'task.created', 'payload' => []]), null, automation: $rule,
            );

            $this->assertTrue($told['ok'], $told['detail']);
            $this->assertEqualsCanonicalizing([$one->id, $two->id], Notification::query()->pluck('user_id')->unique()->values()->all());
        });
    }

    /**
     * Jose, 2026-10-13: complaint tasks for Adeline and Jonathan. A personal
     * board is its owner's alone, so the task goes on the place's board and
     * is given to them, rather than being refused on theirs.
     */
    public function test_a_task_given_to_somebody_else_lands_on_the_places_board(): void
    {
        $t = $this->provisionTenant('Alpha');
        $dispatcher = $this->userWithRole($t, 'Viewer', ['tasks.view']);

        $this->inTenant($t['org'], function () use ($t, $dispatcher) {
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'lead.call_complaint', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $event = new AutomationEvent(['event_key' => 'lead.call_complaint', 'payload' => [],
                'scope_snapshot' => ['type' => 'company', 'id' => $t['company']->id, 'company_chain' => [$t['company']->id]]]);

            $made = app(ActionRunner::class)->run(['type' => 'task.create', 'title' => 'Complaint', 'assignee' => 'user:'.$dispatcher->id], $event, null, automation: $rule);

            $this->assertTrue($made['ok'], $made['detail']);
            $task = Task::query()->sole();
            $this->assertSame($dispatcher->id, $task->assignee_user_id);
            $this->assertSame(TaskBoard::query()->where('kind', 'company')->where('company_id', $t['company']->id)->value('id'), $task->board_id);
        });
    }

    public function test_a_sub_companys_task_lands_on_its_parents_board_with_every_owner(): void
    {
        $t = $this->provisionTenant('Alpha');
        $second = $this->userWithRole($t, 'Viewer', ['tasks.view']);

        $this->inTenant($t['org'], function () use ($t, $second) {
            $sub = \App\Models\Company::query()->create(['name' => 'Sub', 'parent_company_id' => $t['company']->id]);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'lead.call_complaint', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $event = new AutomationEvent(['event_key' => 'lead.call_complaint', 'payload' => [],
                'scope_snapshot' => ['type' => 'company', 'id' => $sub->id, 'company_chain' => [$sub->id, $t['company']->id]]]);

            // Was the first owner's personal board, which refused the second (Complaint call, 11-10).
            $made = app(ActionRunner::class)->run(['type' => 'task.create', 'title' => 'Complaint',
                'assignees' => ['user:'.$second->id, 'user:'.$t['admin']->id]], $event, null, automation: $rule);

            $this->assertTrue($made['ok'], $made['detail']);
            $task = Task::query()->sole();
            $this->assertSame(TaskBoard::query()->where('kind', 'company')->where('company_id', $t['company']->id)->value('id'), $task->board_id);
            $this->assertSame([$second->id, $t['admin']->id], $task->owners()->pluck('user_id')->all());
        });
    }

    public function test_a_named_board_takes_the_task_and_dedupe_skips_a_second_call_while_the_first_is_open(): void
    {
        $t = $this->provisionTenant('Alpha');
        $viewer = $this->userWithRole($t, 'Viewer', ['tasks.view']);

        $this->inTenant($t['org'], function () use ($t, $viewer) {
            $board = app(\App\Support\Tasks\TaskBoards::class)->ensureFor($t['franchise']);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'lead.missed_call', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $event = fn (string $phone) => new AutomationEvent(['event_key' => 'lead.missed_call', 'payload' => ['after' => ['phone' => $phone]],
                'scope_snapshot' => ['type' => 'company', 'id' => $t['company']->id, 'company_chain' => [$t['company']->id]]]);
            $step = ['type' => 'task.create', 'title' => 'NJ Ads {{phone}}', 'board' => $board->id, 'group' => 'Missed Calls', 'dedupe' => '{{phone}}'];

            $first = app(ActionRunner::class)->run($step, $event('(281) 555-0100'), null, automation: $rule);
            $this->assertTrue($first['ok'], $first['detail']);
            $this->assertSame($board->id, Task::query()->sole()->board_id, 'the named board, not the company one');

            $again = app(ActionRunner::class)->run($step, $event('(281) 555-0100'), null, automation: $rule);
            // Row 74: a repeat missed call is no second task, but an update on the first.
            $this->assertTrue($again['ok'], $again['detail']);
            $this->assertSame(1, Task::query()->count());
            $this->assertSame(2, \App\Models\TaskUpdate::query()->where('body', 'like', 'Missed call at %from (281) 555-0100.%')->count());

            app(ActionRunner::class)->run($step, $event('(305) 555-0101'), null, automation: $rule);
            $this->assertSame(2, Task::query()->count(), 'another caller is another task');

            Task::query()->where('title', 'like', '%555-0100%')->update(['completed_at' => now()]);
            app(ActionRunner::class)->run($step, $event('(281) 555-0100'), null, automation: $rule);
            $this->assertSame(3, Task::query()->count(), 'once the first is done, a new call is a new task');

            $theirs = Automation::create(['name' => 'V', 'trigger_key' => 'lead.missed_call', 'is_active' => false, 'created_by' => $viewer->id]);
            $refused = app(ActionRunner::class)->run([...$step, 'dedupe' => ''], $event('(212) 555-0199'), null, automation: $theirs);
            $this->assertFalse($refused['ok'], 'the board still decides who may write it');
            $this->assertSame(3, Task::query()->count());
        });
    }

    public function test_one_rule_adds_one_task_per_record_in_ten_minutes(): void
    {
        // Review 2026-11-02: one call read as two transcripts made two
        // identical complaint tasks 3 seconds apart; one payment made two.
        $t = $this->provisionTenant('Alpha');

        $this->inTenant($t['org'], function () use ($t) {
            $customer = \App\Models\Customer::create(['owning_franchise_id' => $t['franchise']->id, 'number' => 'C-1', 'name' => 'Ann Client']);
            $job = \App\Models\Job::create(['franchise_id' => $t['franchise']->id, 'customer_id' => $customer->id, 'number' => 'J-7',
                'title' => 'Chimney Sweep', 'status' => 'scheduled', 'currency' => 'USD']);
            $other = \App\Models\Job::create(['franchise_id' => $t['franchise']->id, 'customer_id' => $customer->id, 'number' => 'J-8',
                'title' => 'Chimney Sweep', 'status' => 'scheduled', 'currency' => 'USD']);
            $rule = Automation::create(['name' => 'R', 'trigger_key' => 'job.payment_received', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $second = Automation::create(['name' => 'S', 'trigger_key' => 'job.payment_received', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $event = new AutomationEvent(['event_key' => 'job.payment_received', 'payload' => [],
                'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => []]]);
            $run = fn ($job, $rule) => app(ActionRunner::class)->run(['type' => 'task.create', 'title' => 'Paid: {{number}}'], $event, $job, automation: $rule);

            $this->assertTrue($run($job, $rule)['ok']);
            $again = $run($job, $rule);
            $this->assertTrue($again['ok']);
            $this->assertTrue($again['skipped'] ?? false, 'the same rule, the same job, seconds later');
            $this->assertArrayNotHasKey('skipped', $run($other, $rule), 'another job is its own task');
            $this->assertArrayNotHasKey('skipped', $run($job, $second), 'another rule is its own task');
            $this->assertSame(3, Task::query()->count());

            $this->travel(11)->minutes();
            $this->assertArrayNotHasKey('skipped', $run($job, $rule), 'after the window, a new event is a new task');
            $this->assertSame(4, Task::query()->count());
        });
    }
}
