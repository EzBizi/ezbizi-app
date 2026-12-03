<?php

namespace Tests\Feature\Api;

use App\Models\AutomationEvent;
use App\Models\Customer;
use App\Models\Franchise;
use App\Models\Job;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * Task 5: whose trade a job is, who did it, and when the money was earned
 * (spec §6, §8.1, §14).
 *
 * ── The brief's PATCH to `/api/v1/settings/organization` is not a route ──
 *
 * Same finding JobEarnedStatusesTest already made about a different brief: the
 * real endpoint is `PATCH /api/v1/settings/{key}`, and it requires
 * `scope_type`/`scope_id` on the query string (SettingsController::resolveScope()).
 * Every test below that touches `jobs.earned_statuses` uses that shape.
 */
class JobAssignmentTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    /**
     * Set by aJob(), so jobRow() can read back inside the same tenant without
     * every call site having to pass it again.
     *
     * @var array{org: \App\Models\Organization, admin: User, company: \App\Models\Company, franchise: \App\Models\Franchise}|null
     */
    private ?array $tenant = null;

    public function test_a_job_names_a_role_and_the_role_does_not_gate_it(): void
    {
        $alpha  = $this->provisionTenant('Alpha');
        $roleId = $this->aRoleNamed($alpha, 'Chimney Technician');
        $jobId  = $this->aJob($alpha);

        $this->signedInAs($alpha['admin'])
            ->patchJson("/api/v1/jobs/{$jobId}", ['assigned_role_id' => $roleId])
            ->assertOk()
            ->assertJsonPath('data.assigned_role.name', 'Chimney Technician');

        // Somebody whose role is NOT the assigned one still opens it: naming a
        // role says whose trade this is, not who may look.
        $other = $this->aUserWithRole($alpha, 'Inspector', ['jobs.view']);

        $this->signedInAs($other)
            ->getJson("/api/v1/jobs/{$jobId}")
            ->assertOk();
    }

    public function test_a_role_from_another_organization_is_refused(): void
    {
        $alpha = $this->provisionTenant('Alpha');
        $beta  = $this->provisionTenant('Beta');

        $foreign = $this->aRoleNamed($beta, 'Their Role');
        $jobId   = $this->aJob($alpha);

        $this->signedInAs($alpha['admin'])
            ->patchJson("/api/v1/jobs/{$jobId}", ['assigned_role_id' => $foreign])
            ->assertStatus(422);
    }

    /**
     * `earned_at` is a MySQL TIMESTAMP — one-second resolution — and this
     * whole scenario can run in under a second. Without a controlled clock, a
     * re-stamp bug would round to the same second as the first stamp and this
     * test would pass for the wrong reason (confirmed: it did, the first time
     * this was written, against a version of the controller with the
     * `earned_at === null` guard deliberately removed). `Carbon::setTestNow()`
     * puts a full day between the two stamps so a re-stamp cannot hide.
     */
    public function test_leaving_earned_clears_the_stamp_and_returning_stamps_the_return(): void
    {
        $alpha = $this->provisionTenant('Alpha');

        $this->signedInAs($alpha['admin'])
            ->patchJson('/api/v1/settings/jobs.earned_statuses?scope_type=organization&scope_id='
                .$alpha['org']->id, ['value' => ['completed']])
            ->assertOk();

        $jobId = $this->aJob($alpha);

        $this->assertNull($this->jobRow($jobId)->earned_at);

        try {
            Carbon::setTestNow(Carbon::parse('2026-01-10 09:00:00'));

            $this->signedInAs($alpha['admin'])
                ->patchJson("/api/v1/jobs/{$jobId}", ['status' => 'completed'])->assertOk();

            $first = $this->jobRow($jobId)->earned_at;
            $this->assertNotNull($first);

            // POLICY REVERSED 2026-09-24 (Jobs), deliberately and not to make
            // a red go green. This test used to assert the opposite -- out of
            // earned and back in KEPT the first stamp, "a later correction must
            // not move a closed month". That rule had a hole it never tested:
            // a job that leaves earned and STAYS out kept its stamp, and Revenue
            // (whereNotNull, no status clause) went on counting it. Real and
            // imminent: Workiz re-reads move jobs a stale A1 Tools copy had as
            // Done back to "done pending approval", which Jose ruled is not
            // earned ("Only Done"). Status alone cannot tell a correction that
            // should not un-earn from one revealing the job was never earned;
            // of the two failures, counting money that was never earned is the
            // one that is wrong about money. So: earned_at is NOT NULL exactly
            // when the job is earned. Leaving clears; returning stamps the
            // return. A full day apart, so a re-stamp cannot round to the same
            // second -- the clock control is still what makes this readable.
            Carbon::setTestNow(Carbon::parse('2026-01-11 09:00:00'));

            $this->signedInAs($alpha['admin'])
                ->patchJson("/api/v1/jobs/{$jobId}", ['status' => 'scheduled'])->assertOk();

            $this->assertNull($this->jobRow($jobId)->earned_at,
                'Out of every earned status: no longer earned, no stamp.');

            $this->signedInAs($alpha['admin'])
                ->patchJson("/api/v1/jobs/{$jobId}", ['status' => 'completed'])->assertOk();

            $this->assertNotEquals($first, $this->jobRow($jobId)->earned_at,
                'Back in: the RETURN is the earned moment, not the first one.');
            $this->assertSame('2026-01-11 09:00:00',
                Carbon::parse($this->jobRow($jobId)->earned_at)->utc()->toDateTimeString());
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * `job.completed`'s condition checks the OLD status was not earned as well
     * as the new one being earned — not just "is the new status earned". Two
     * earned statuses in a row (an earned-to-earned move, never having left the
     * earned set) must not raise it a second time, which a naive
     * "isEarned(new)" condition would get wrong.
     */
    public function test_job_completed_does_not_fire_again_between_two_earned_statuses(): void
    {
        $alpha = $this->provisionTenant('Alpha');

        $this->signedInAs($alpha['admin'])
            ->patchJson('/api/v1/settings/jobs.earned_statuses?scope_type=organization&scope_id='
                .$alpha['org']->id, ['value' => ['in_progress', 'completed']])
            ->assertOk();

        $jobId = $this->aJob($alpha);

        // scheduled (not earned) -> in_progress (earned): fires.
        $this->signedInAs($alpha['admin'])
            ->patchJson("/api/v1/jobs/{$jobId}", ['status' => 'in_progress'])->assertOk();

        // in_progress (already earned) -> completed (still earned): must NOT
        // fire again — the job never left the earned set.
        $this->signedInAs($alpha['admin'])
            ->patchJson("/api/v1/jobs/{$jobId}", ['status' => 'completed'])->assertOk();

        $count = $this->inTenant($alpha['org'], fn () => AutomationEvent::query()
            ->where('event_key', 'job.completed')
            ->where('subject_id', $jobId)
            ->count());

        $this->assertSame(1, $count);
    }

    /**
     * `performed_by_user_id`'s `exists` rule only proves the id is a real
     * user in this organization — it says nothing about reach (§4). This is
     * NOT the cross-tenant case (test_a_role_from_another_organization_is_refused's
     * sibling would be a foreign-org user, which `existsInTenant` already
     * refuses with 422 on its own); this user is in the same organization,
     * just assigned only to a franchise other than the job's.
     */
    public function test_naming_a_performer_who_cannot_reach_the_jobs_franchise_is_refused(): void
    {
        $alpha     = $this->provisionTenant('Alpha');
        $elsewhere = $this->aFranchise($alpha, 'Alpha F2');

        $outOfReach = $this->userWithRole($alpha, 'Technician', [], onlyAt: $elsewhere);

        $jobId = $this->aJob($alpha); // belongs to $alpha['franchise'], not $elsewhere

        $this->signedInAs($alpha['admin'])
            ->patchJson("/api/v1/jobs/{$jobId}", ['performed_by_user_id' => $outOfReach->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.performed_by_user_id.0',
                'That person is not assigned anywhere this job can be seen.');
    }

    /**
     * The other half of the same check: somebody who genuinely CAN reach the
     * job's franchise must still be nameable. A reach check that refuses
     * everybody would pass the test above on its own — this is what proves
     * it does not.
     */
    public function test_naming_a_performer_who_can_reach_the_jobs_franchise_succeeds(): void
    {
        $alpha = $this->provisionTenant('Alpha');

        $inReach = $this->userWithRole($alpha, 'Technician', [], onlyAt: $alpha['franchise']);

        $jobId = $this->aJob($alpha);

        $this->signedInAs($alpha['admin'])
            ->patchJson("/api/v1/jobs/{$jobId}", ['performed_by_user_id' => $inReach->id])
            ->assertOk()
            ->assertJsonPath('data.performed_by.name', 'Technician');
    }

    /** The technician picker lists exactly who the save above would accept (Jose, 2026-11-12). */
    public function test_the_technician_picker_lists_only_people_who_reach_the_job(): void
    {
        $alpha = $this->provisionTenant('Alpha');
        $elsewhere = $this->aFranchise($alpha, 'Alpha F2');
        $inReach = $this->userWithRole($alpha, 'technician', [], onlyAt: $alpha['franchise']);
        $outOfReach = $this->userWithRole($alpha, 'Local Manager', [], onlyAt: $elsewhere);
        $jobId = $this->aJob($alpha);

        $ids = array_column($this->signedInAs($alpha['admin'])
            ->getJson("/api/v1/jobs/{$jobId}/performers")->assertOk()->json('data'), 'id');

        $this->assertContains($inReach->id, $ids);
        $this->assertNotContains($outOfReach->id, $ids);
    }

    /** Jose, 2026-11-16: the picker shows only Technician / Local Manager unless Settings says otherwise. */
    public function test_the_technician_roles_setting_defaults_to_technician_and_local_manager(): void
    {
        $this->assertSame(['Technician', 'Local Manager'],
            app(\App\Support\Settings\SettingRegistry::class)->get('project_board.technician_roles')->default);
    }

    public function test_the_picker_lists_only_the_technician_roles_and_keeps_an_outside_assignee(): void
    {
        $alpha = $this->provisionTenant('Alpha');
        $tech = $this->userWithRole($alpha, 'Technician', [], onlyAt: $alpha['franchise']);
        $dispatcher = $this->userWithRole($alpha, 'Dispatcher', [], onlyAt: $alpha['franchise']);
        $jobId = $this->aJob($alpha);

        $data = $this->signedInAs($alpha['admin'])
            ->getJson("/api/v1/jobs/{$jobId}/performers")->assertOk()->json('data');
        $ids = array_column($data, 'id');
        $this->assertContains($tech->id, $ids);
        $this->assertNotContains($dispatcher->id, $ids);
        // You always find yourself, though no technician role is yours (Jose, 2026-11-25).
        $this->assertContains($alpha['admin']->id, $ids);

        // Assigned by Workiz sync, not through the picker: still shown, flagged.
        $this->inTenant($alpha['org'], fn () => \App\Models\Job::whereKey($jobId)->update(['performed_by_user_id' => $dispatcher->id]));
        $row = collect($this->signedInAs($alpha['admin'])
            ->getJson("/api/v1/jobs/{$jobId}/performers")->json('data'))->firstWhere('id', $dispatcher->id);
        $this->assertTrue($row['outside_roles'] ?? false);
    }

    public function test_assigning_someone_outside_the_technician_roles_is_refused(): void
    {
        $alpha = $this->provisionTenant('Alpha');
        $dispatcher = $this->userWithRole($alpha, 'Dispatcher', [], onlyAt: $alpha['franchise']);
        $jobId = $this->aJob($alpha);

        $this->signedInAs($alpha['admin'])
            ->patchJson("/api/v1/jobs/{$jobId}", ['performed_by_user_id' => $dispatcher->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.performed_by_user_id.0',
                "That person's role cannot be picked as Technician. Project Management › Settings lists the roles that can.");

        // The setting is what decides: add Dispatcher and the same save passes.
        $this->signedInAs($alpha['admin'])
            ->patchJson('/api/v1/settings/project_board.technician_roles?scope_type=organization&scope_id='
                .$alpha['org']->id, ['value' => ['dispatcher']])->assertOk();
        $this->signedInAs($alpha['admin'])
            ->patchJson("/api/v1/jobs/{$jobId}", ['performed_by_user_id' => $dispatcher->id])
            ->assertOk();
    }

    // ── helpers ──────────────────────────────────────────────────

    private function aFranchise(array $tenant, string $name): Franchise
    {
        return $this->inTenant($tenant['org'], fn () => Franchise::create([
            'organization_id' => $tenant['org']->id,
            'company_id'      => $tenant['company']->id,
            'name'            => $name,
        ]));
    }

    private function aRoleNamed(array $tenant, string $name): string
    {
        return $this->inTenant($tenant['org'], fn () => Role::create([
            'organization_id' => $tenant['org']->id,
            'name'            => $name,
            'is_system'       => false,
        ])->getKey());
    }

    /** Model: Tests\Concerns\BuildsTenants::userWithRole(), which every other test builds a non-admin user from. */
    private function aUserWithRole(array $tenant, string $roleName, array $permissionKeys = []): User
    {
        return $this->userWithRole($tenant, $roleName, $permissionKeys);
    }

    /** Eve, 2026-12-03: a job set to Canceled says why, from Settings › Lists › Job sub-statuses. */
    public function test_cancelling_a_job_needs_one_of_the_canceled_sub_statuses(): void
    {
        $alpha = $this->provisionTenant('Alpha');
        $jobId = $this->aJob($alpha);
        $cancel = $this->inTenant($alpha['org'], function () use ($alpha) {
            foreach ([['Client Requested Cancellation', 'Canceled'], ['Duplicate Job', 'Canceled'], ['Waiting on parts', 'On Hold']] as $i => [$name, $status]) {
                \App\Models\BusinessListItem::create(['organization_id' => $alpha['org']->id, 'list_key' => 'jobs.sub_statuses', 'item_key' => $name,
                    'value' => ['name' => $name, 'status' => $status, 'colour' => '#1F4E8C'], 'sort' => $i, 'active' => true]);
            }
            $statuses = Job::allowedStatuses($alpha['org']);
            app(\App\Support\Settings\SettingsResolver::class)->set('jobs.statuses', $alpha['org'], [...$statuses, 'Canceled']);

            return 'Canceled';
        });
        $api = $this->signedInAs($alpha['admin']);

        $api->patchJson("/api/v1/jobs/{$jobId}", ['status' => $cancel])->assertUnprocessable()
            ->assertJsonValidationErrors(['sub_status' => 'Client Requested Cancellation, Duplicate Job']);
        $api->patchJson("/api/v1/jobs/{$jobId}", ['status' => $cancel, 'sub_status' => 'Waiting on parts'])->assertUnprocessable();
        $api->patchJson("/api/v1/jobs/{$jobId}", ['status' => $cancel, 'sub_status' => 'Duplicate Job'])->assertOk();

        $labels = $api->getJson('/api/v1/jobs')->assertOk()->json('meta.labels');
        $this->assertSame(['Client Requested Cancellation', 'Duplicate Job'], $labels['sub_status_by_status']['Canceled']);
        $this->assertSame('#1F4E8C', $labels['sub_status_colours']['Duplicate Job']);
    }

    /** Eve, 2026-12-03: Workiz's job Timeline: notes, texts with the client, status changes, newest first. */
    public function test_the_job_timeline_gathers_notes_texts_and_status_changes_newest_first(): void
    {
        $alpha = $this->provisionTenant('Alpha');
        $jobId = $this->aJob($alpha);
        $this->inTenant($alpha['org'], function () use ($alpha, $jobId) {
            $job = Job::query()->find($jobId);
            $job->customer->forceFill(['phone' => '+15555550139'])->save();
            $c = \App\Models\PhoneConnection::factory()->create(['scope_type' => \App\Models\PhoneConnection::SCOPE_ORGANIZATION,
                'scope_id' => $alpha['org']->id, 'status' => \App\Models\PhoneConnection::STATUS_CONNECTED]);
            $n = \App\Models\PhoneNumber::factory()->create(['connection_id' => $c->id, 'scope_type' => \App\Models\PhoneNumber::SCOPE_ORGANIZATION,
                'scope_id' => $alpha['org']->id]);
            \App\Models\PhoneMessage::create(['number_id' => $n->id, 'connection_id' => $c->id, 'direction' => 'inbound', 'twilio_sid' => 'SM1',
                'from_e164' => '+15555550139', 'to_e164' => '+15555550100', 'body' => 'YES'])->forceFill(['created_at' => now()->subHours(2)])->save();
            \App\Models\PhoneMessage::create(['number_id' => $n->id, 'connection_id' => $c->id, 'direction' => 'inbound', 'twilio_sid' => 'SM2',
                'from_e164' => '+15555550777', 'to_e164' => '+15555550100', 'body' => 'someone else']);
            \App\Models\JobNote::create(['job_id' => $jobId, 'user_id' => $alpha['admin']->id, 'body' => '<b>Bring</b> the ladder'])
                ->forceFill(['created_at' => now()->subHour()])->save();
        });
        $api = $this->signedInAs($alpha['admin']);
        $status = $this->inTenant($alpha['org'], fn () => collect(Job::allowedStatuses($alpha['org']))->reject(fn ($s) => str_contains(strtolower($s), 'cancel'))->last());
        $api->patchJson("/api/v1/jobs/{$jobId}", ['status' => $status])->assertOk();

        $rows = $api->getJson("/api/v1/jobs/{$jobId}/timeline")->assertOk()->json('data');

        $this->assertSame(['change', 'note', 'text'], array_column($rows, 'kind'), 'newest first; another number\'s text is not here');
        $this->assertStringStartsWith('Status: ', $rows[0]['text']);
        $this->assertSame('Bring the ladder', $rows[1]['text']);
        $this->assertSame(['YES', 'inbound'], [$rows[2]['text'], $rows[2]['direction']]);
    }

    private function aJob(array $tenant): string
    {
        $this->tenant = $tenant;

        return $this->inTenant($tenant['org'], function () use ($tenant) {
            $customer = Customer::create([
                'owning_franchise_id' => $tenant['franchise']->id,
                'number'              => 'C-'.bin2hex(random_bytes(3)),
                'name'                => 'A Customer',
            ]);

            return Job::create([
                'franchise_id' => $tenant['franchise']->id,
                'customer_id'  => $customer->id,
                'number'       => 'J-'.bin2hex(random_bytes(3)),
                'title'        => 'A job',
                'status'       => 'scheduled',
            ])->getKey();
        });
    }

    private function jobRow(string $id): Job
    {
        return $this->inTenant($this->tenant['org'], fn () => Job::withoutGlobalScopes()->findOrFail($id));
    }
}
