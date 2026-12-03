<?php

namespace Tests\Feature\Leads;

use App\Models\Company;
use App\Models\Lead;
use App\Support\Settings\SettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Jose, 2026-10-22: office hours set from Leads › Manage, per company and branch, with the time zone. */
class LeadOfficeHoursTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private const LATE = ['monday' => ['open' => '08:00', 'close' => '20:00'], 'tuesday' => ['open' => '08:00', 'close' => '20:00'],
        'wednesday' => ['open' => '08:00', 'close' => '20:00'], 'thursday' => ['open' => '08:00', 'close' => '20:00'],
        'friday' => ['open' => '08:00', 'close' => '20:00'], 'saturday' => null, 'sunday' => null];

    public function test_a_place_inherits_until_it_sets_its_own_and_the_replies_read_it(): void
    {
        $t = $this->provisionTenant('A1-Group');
        $manager = $this->userWithRole($t, 'Lead manager', ['leads.view', 'leads.manage']);
        $sub = $this->inTenant($t['org'], fn () => Company::create(['organization_id' => $t['org']->id, 'parent_company_id' => $t['company']->id, 'name' => 'AngiSweep']));

        $places = collect($this->signedInAs($manager)->getJson('/api/v1/leads/office-hours')->assertOk()->json('data.places'))->keyBy('id');
        $branch = $places[$t['franchise']->id];
        $this->assertSame(['franchise', false, null, '17:00'], [$branch['scope'], $branch['hours_own'], $branch['hours_from'], $branch['hours']['monday']['close']], 'the default');
        $this->assertSame($t['company']->id, $places[$sub->id]['parent_id'], 'a sub company sits under its parent');

        // The company stays open till 8 PM; its branch and sub company follow.
        $this->signedInAs($manager)->putJson("/api/v1/leads/office-hours/company/{$t['company']->id}", ['hours' => self::LATE])->assertOk()
            ->assertJsonPath('data.hours_own', true);
        $places = collect($this->signedInAs($manager)->getJson('/api/v1/leads/office-hours')->json('data.places'))->keyBy('id');
        $this->assertSame(['20:00', false, $t['company']->name], [$places[$t['franchise']->id]['hours']['monday']['close'],
            $places[$t['franchise']->id]['hours_own'], $places[$t['franchise']->id]['hours_from']]);
        $this->assertSame('20:00', $places[$sub->id]['hours']['monday']['close']);

        // A branch in Texas keeps Central time.
        $this->signedInAs($manager)->putJson("/api/v1/leads/office-hours/franchise/{$t['franchise']->id}", ['timezone' => 'America/Chicago'])
            ->assertOk()->assertJsonPath('data.timezone', 'America/Chicago')->assertJsonPath('data.hours.monday.close', '20:00');

        // 6:30 PM in Texas, a Wednesday: open, so no "closed" reply.
        $this->travelTo(CarbonImmutable::parse('2026-10-21 18:30', 'America/Chicago'));
        $lead = $this->inTenant($t['org'], fn () => Lead::create(['organization_id' => $t['org']->id, 'company_id' => $t['company']->id,
            'franchise_id' => $t['franchise']->id, 'source' => Lead::SOURCE_THUMBTACK, 'remote_id' => 'x', 'status' => 'new', 'received_at' => now()]));
        $this->assertTrue($this->inTenant($t['org'], fn () => $lead->fresh()->office_open));

        // Cleared: inherits again.
        $this->signedInAs($manager)->putJson("/api/v1/leads/office-hours/company/{$t['company']->id}", ['hours' => null])->assertOk()
            ->assertJsonPath('data.hours_own', false)->assertJsonPath('data.hours.monday.close', '17:00');
        $this->signedInAs($manager)->putJson("/api/v1/leads/office-hours/company/{$t['company']->id}", ['hours' => ['monday' => 'x']])->assertStatus(422);
    }

    /** Desk review, 2026-10-27: leads.manage at one branch reached the organization's and every branch's hours. */
    public function test_a_branch_manager_sees_and_sets_only_their_branch(): void
    {
        $t = $this->provisionTenant('A1-Group');
        $other = $this->extraFranchise($t, 'Dallas');
        $manager = $this->userWithRole($t, 'Branch lead manager', ['leads.view', 'leads.manage'], onlyAt: $t['franchise']);

        $ids = collect($this->signedInAs($manager)->getJson('/api/v1/leads/office-hours')->assertOk()->json('data.places'))->pluck('id')->all();
        $this->assertSame([$t['franchise']->id], $ids);

        $this->signedInAs($manager)->putJson("/api/v1/leads/office-hours/franchise/{$t['franchise']->id}", ['hours' => self::LATE])->assertOk();
        foreach (["organization/{$t['org']->id}", "company/{$t['company']->id}", "franchise/{$other->id}"] as $place) {
            $this->signedInAs($manager)->putJson("/api/v1/leads/office-hours/{$place}", ['hours' => self::LATE])->assertNotFound();
        }
        $this->assertSame('17:00', $this->inTenant($t['org'], fn () => app(SettingsResolver::class)->get('leads.office_hours', $other)['monday']['close']));
    }

    public function test_only_a_leads_manager_reaches_it(): void
    {
        $t = $this->provisionTenant('A1-Group');
        $viewer = $this->userWithRole($t, 'Dispatcher', ['leads.view']);

        $this->signedInAs($viewer)->getJson('/api/v1/leads/office-hours')->assertForbidden();
        $this->signedInAs($viewer)->putJson("/api/v1/leads/office-hours/company/{$t['company']->id}", ['hours' => self::LATE])->assertForbidden();
        $this->assertSame('17:00', $this->inTenant($t['org'], fn () => app(SettingsResolver::class)->get('leads.office_hours', $t['company'])['monday']['close']));
    }

    /** Eve, EzAI 01a23c58 (2026-12-03): Workiz's Always open and Open on holidays, from Scheduling too. */
    public function test_always_open_and_a_holiday_change_whether_the_office_is_open(): void
    {
        $t = $this->provisionTenant('A1-Group');
        $scheduler = $this->userWithRole($t, 'Scheduler', ['scheduling.view', 'scheduling.edit']);
        $branch = $t['franchise'];
        $area = $this->inTenant($t['org'], fn () => \App\Models\ServiceArea::create(['franchise_id' => $branch->id, 'name' => 'Metro']));
        $hours = app(\App\Support\Leads\LeadOfficeHours::class);
        $at = fn (string $when) => $this->inTenant($t['org'], fn () => $hours->isOpenAt($branch->fresh(), CarbonImmutable::parse($when, 'America/New_York')));

        // Thursday 2026-12-24, 11 PM: closed by the 8-5 default.
        $this->assertFalse($at('2026-12-24 23:00'));
        $this->signedInAs($scheduler)->putJson("/api/v1/leads/office-hours/franchise/{$branch->id}", ['always_open' => true])
            ->assertOk()->assertJsonPath('data.always_open', true);
        $this->assertTrue($at('2026-12-24 23:00'));

        // Christmas closed in Scheduling: still open while Open on holidays is on (the default).
        $this->signedInAs($scheduler)->putJson("/api/v1/leads/office-hours/franchise/{$branch->id}", ['always_open' => false])->assertOk();
        $this->inTenant($t['org'], fn () => \App\Models\ServiceAreaDateOverride::create(['service_area_id' => $area->id, 'date' => '2026-12-25', 'start_time' => null]));
        $this->assertTrue($at('2026-12-25 10:00'));
        $this->signedInAs($scheduler)->putJson("/api/v1/leads/office-hours/franchise/{$branch->id}", ['open_on_holidays' => false])
            ->assertOk()->assertJsonPath('data.open_on_holidays', false);
        $this->assertFalse($at('2026-12-25 10:00'));
        $this->assertTrue($at('2026-12-24 10:00'), 'the day before is no holiday');
    }
}
