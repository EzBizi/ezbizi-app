<?php

namespace Tests\Feature\Hr;

use App\Models\AutomationEvent;
use App\Models\EmploymentEvent;
use App\Models\HeldEquipment;
use App\Models\HrTask;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** End employment (BambooHR review #2, UI spec 2026-12-01 §2). */
class EndEmploymentTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_a_past_last_day_records_why_moves_reports_lists_what_to_collect_and_stops_access(): void
    {
        $t = $this->provisionTenant('Alpha');
        $manager = $this->userWithRole($t, 'Manager', ['hr.view'], 'manager@alpha.test');
        $leaver = $this->userWithRole($t, 'Lead', ['hr.view'], 'leaver@alpha.test');
        $report = $this->userWithRole($t, 'Technician', ['hr.view'], 'report@alpha.test');
        $this->inTenant($t['org'], function () use ($t, $manager, $leaver, $report) {
            $leaver->forceFill(['reports_to_user_id' => $manager->id])->save();
            $report->forceFill(['reports_to_user_id' => $leaver->id])->save();
            HeldEquipment::create(['organization_id' => $t['org']->id, 'user_id' => $leaver->id, 'name' => 'Ladder', 'category' => 'tool', 'issued_on' => '2026-01-01']);
            HeldEquipment::create(['organization_id' => $t['org']->id, 'user_id' => $leaver->id, 'name' => 'Tablet', 'category' => 'tool', 'issued_on' => '2026-01-01', 'returned_on' => '2026-02-01']);
            $van = Vehicle::factory()->create(['company_id' => $t['company']->id, 'franchise_id' => $t['franchise']->id]);
            VehicleAssignment::create(['vehicle_id' => $van->id, 'user_id' => $leaver->id, 'assigned_at' => now()->subMonth()]);
        });
        $leaver->createToken('phone');
        $admin = $this->signedInAs($t['admin']);
        $admin->postJson('/api/v1/hr/task-templates', ['kind' => 'offboarding', 'name' => 'Exit interview', 'assignee_type' => 'manager'])->assertCreated();

        $admin->postJson("/api/v1/hr/people/{$leaver->id}/end-employment", [
            'last_day' => now()->subDay()->toDateString(), 'type' => 'let_go', 'reason' => 'Attendance',
            'rehire' => false, 'note' => 'x',
        ])->assertOk()->assertJsonPath('data.is_active', false);

        $this->inTenant($t['org'], function () use ($leaver, $report, $manager) {
            $left = EmploymentEvent::where('user_id', $leaver->id)->where('kind', EmploymentEvent::LEFT)->sole();
            $this->assertSame(['let_go', 'Attendance', false], [$left->end_type, $left->reason, $left->rehire_eligible]);
            $this->assertSame(now()->subDay()->toDateString(), $left->occurred_on->toDateString());
            $this->assertSame($manager->id, $report->fresh()->reports_to_user_id);
            $this->assertSame(0, $leaver->tokens()->count());

            $tasks = HrTask::where('user_id', $leaver->id)->where('kind', 'offboarding')->pluck('name')->all();
            $this->assertCount(3, $tasks);
            $this->assertContains('Collect: Ladder', $tasks);
            $this->assertContains('Exit interview', $tasks);
            $this->assertNotContains('Collect: Tablet', $tasks, 'A returned item is not asked for again.');
            $this->assertSame(1, AutomationEvent::where('event_key', 'person.employment_ending')->count());
            $this->assertSame(1, AutomationEvent::where('event_key', 'user.deactivated')->count());
        });
    }

    public function test_a_future_last_day_reads_leaving_and_the_command_stops_access_after_it(): void
    {
        $t = $this->provisionTenant('Alpha');
        $leaver = $this->userWithRole($t, 'Lead', ['hr.view'], 'leaver@alpha.test');
        $admin = $this->signedInAs($t['admin']);

        $admin->postJson("/api/v1/hr/people/{$leaver->id}/end-employment", ['type' => 'resigned', 'last_day' => now()->toDateString(), 'reassign_to' => $leaver->id])
            ->assertJsonValidationErrors('reassign_to');
        $admin->postJson("/api/v1/hr/people/{$leaver->id}/end-employment", ['last_day' => now()->addDays(3)->toDateString(), 'type' => 'resigned', 'rehire' => true])
            ->assertOk()->assertJsonPath('data.is_active', true)->assertJsonPath('data.ending.last_day', now()->addDays(3)->toDateString());
        $admin->getJson("/api/v1/hr/people/{$leaver->id}")->assertJsonPath('data.ending.type', 'resigned')->assertJsonPath('data.terminated_on', null);
        // A second end is refused.
        $admin->postJson("/api/v1/hr/people/{$leaver->id}/end-employment", ['last_day' => now()->toDateString(), 'type' => 'resigned'])->assertUnprocessable();

        $this->travel(3)->days();
        $this->artisan('ezbizi:hr-employment-endings')->assertSuccessful();
        $this->assertTrue($this->inTenant($t['org'], fn () => (bool) User::find($leaver->id)->is_active), 'Still working on the last day.');
        $this->travel(1)->days();
        $this->artisan('ezbizi:hr-employment-endings')->assertSuccessful();
        $this->assertFalse($this->inTenant($t['org'], fn () => (bool) User::find($leaver->id)->is_active));
        $this->assertSame(1, $this->inTenant($t['org'], fn () => AutomationEvent::where('event_key', 'user.deactivated')->count()));
    }

    public function test_a_last_day_can_be_withdrawn_and_nobody_ends_their_own(): void
    {
        $t = $this->provisionTenant('Alpha');
        $leaver = $this->userWithRole($t, 'Lead', ['hr.view'], 'leaver@alpha.test');
        $admin = $this->signedInAs($t['admin']);
        $admin->postJson("/api/v1/hr/people/{$t['admin']->id}/end-employment", ['last_day' => now()->toDateString(), 'type' => 'resigned'])->assertUnprocessable();
        $admin->postJson("/api/v1/hr/people/{$leaver->id}/end-employment", ['last_day' => now()->addWeek()->toDateString(), 'type' => 'contract_ended'])->assertOk();
        $admin->deleteJson("/api/v1/hr/people/{$leaver->id}/end-employment")->assertOk();
        $admin->getJson("/api/v1/hr/people/{$leaver->id}")->assertJsonPath('data.ending', null);
    }
}
