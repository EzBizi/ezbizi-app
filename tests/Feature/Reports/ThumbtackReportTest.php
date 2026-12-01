<?php

namespace Tests\Feature\Reports;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Franchise;
use App\Models\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Jose, 2026-10-13: "add the Thumbtack financials as well". */
class ThumbtackReportTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_spend_counts_charged_leads_and_booked_ones_cost(): void
    {
        $t = $this->provisionTenant('Alpha');
        $job = $this->makeJobId($t);

        foreach ([
            ['CHARGED', 1490, $job, '2026-10-05 10:00:00'],
            ['CHARGED', 2510, null, '2026-10-06 10:00:00'],
            ['CREDITED', 3000, null, '2026-10-06 11:00:00'],   // refunded: not spend
            ['CHARGED', 9999, null, '2026-09-01 10:00:00'],    // outside the dates
        ] as [$charge, $cost, $jobId, $at]) {
            DB::table('leads')->insert([
                'id' => (string) Str::uuid(), 'organization_id' => $t['org']->id, 'company_id' => $t['company']->id,
                'franchise_id' => $t['franchise']->id, 'source' => 'thumbtack', 'is_test' => false,
                'remote_id' => Str::random(8), 'category' => 'Chimney Sweep', 'service_state' => 'CT', 'charge_status' => $charge,
                'lead_cost_minor' => $cost, 'job_id' => $jobId, 'received_at' => $at,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $user = $this->userWithRole($t, 'Marketer', ['reports.thumbtack.view']);

        $this->signedInAs($user)
            ->getJson('/api/v1/reports/thumbtack?from=2026-10-01&to=2026-10-07')
            ->assertOk()
            ->assertJsonPath('data.rows.0', [
                'category' => 'Chimney Sweep', 'state' => 'CT', 'branch' => $t['franchise']->name, 'leads' => 3, 'charged' => 2,
                'credited' => 1, 'spend_minor' => 4000, 'cost_per_lead_minor' => 2000, 'booked' => 1,
                'cost_per_booked_minor' => 4000,
            ])
            ->assertJsonPath('data.categories', ['Chimney Sweep'])
            ->assertJsonPath('data.states', ['CT']);

        $this->signedInAs($user)
            ->getJson('/api/v1/reports/thumbtack?from=2026-10-01&to=2026-10-07&state=NJ')
            ->assertOk()
            ->assertJsonPath('data.rows', []);

        // A lead no branch has claimed still shows in a company's view, as "No
        // branch" (2026-11-04: all 19 of A-1's had none, so the view was empty).
        DB::table('leads')->insert([
            'id' => (string) Str::uuid(), 'organization_id' => $t['org']->id, 'company_id' => $t['company']->id,
            'franchise_id' => null, 'source' => 'thumbtack', 'is_test' => false, 'remote_id' => Str::random(8),
            'category' => 'Chimney Sweep', 'service_state' => 'NY', 'charge_status' => 'CHARGED', 'lead_cost_minor' => 500,
            'received_at' => '2026-10-06 12:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->signedInAs($user)->withHeader('X-EzBizi-View', 'company:'.$t['company']->id)
            ->getJson('/api/v1/reports/thumbtack?from=2026-10-01&to=2026-10-07&state=NY')
            ->assertOk()
            ->assertJsonPath('data.rows.0.branch', null)
            ->assertJsonPath('data.rows.0.leads', 1);

        // The days are the organization's, not UTC's (audit 2026-11-27): 10 pm
        // in New York on the 7th is in, the evening of 30 September is not.
        config(['app.timezone' => 'America/New_York']);
        foreach (['2026-10-08 02:00:00' => 100, '2026-10-01 02:00:00' => 7] as $at => $cost) {
            DB::table('leads')->insert(['id' => (string) Str::uuid(), 'organization_id' => $t['org']->id, 'company_id' => $t['company']->id,
                'franchise_id' => $t['franchise']->id, 'source' => 'thumbtack', 'is_test' => false, 'remote_id' => Str::random(8),
                'category' => 'Gutters', 'service_state' => 'CT', 'charge_status' => 'CHARGED', 'lead_cost_minor' => $cost,
                'received_at' => $at, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->signedInAs($user)->getJson('/api/v1/reports/thumbtack?from=2026-10-01&to=2026-10-07&category=Gutters')
            ->assertOk()->assertJsonPath('data.rows.0.leads', 1)->assertJsonPath('data.rows.0.spend_minor', 100);

        $this->signedInAs($this->userWithRole($t, 'Tech', []))
            ->getJson('/api/v1/reports/thumbtack?from=2026-10-01&to=2026-10-07')
            ->assertForbidden();
    }

    /**
     * Desk, 2026-11-30: EverDoors' view showed 16 A-1 Chimney rows, because a
     * lead with no branch showed in every view. It belongs to its own company's
     * views only; with no company either, to the organization view alone.
     */
    public function test_a_lead_with_no_branch_shows_only_in_its_own_companys_view(): void
    {
        $t = $this->provisionTenant('Alpha');
        $doors = $this->inTenant($t['org'], function () use ($t) {
            $other = Company::query()->create(['organization_id' => $t['org']->id, 'name' => 'Doors', 'is_active' => true]);

            return Franchise::query()->create(['organization_id' => $t['org']->id, 'company_id' => $other->id, 'name' => 'Doors CT',
                'timezone' => 'America/New_York', 'currency' => 'USD', 'is_active' => true]);
        });
        foreach ([[$t['company']->id, null, 'Chimney'], [$doors->company_id, $doors->id, 'Doors'], [null, null, 'Orphan']] as [$company, $branch, $category]) {
            DB::table('leads')->insert([
                'id' => (string) Str::uuid(), 'organization_id' => $t['org']->id, 'company_id' => $company,
                'franchise_id' => $branch, 'source' => 'thumbtack', 'is_test' => false, 'remote_id' => Str::random(8),
                'category' => $category, 'charge_status' => 'CHARGED', 'lead_cost_minor' => 100,
                'received_at' => '2026-10-06 12:00:00', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $user = $this->userWithRole($t, 'Marketer', ['reports.thumbtack.view']);
        $categories = fn (string $view) => collect($this->signedInAs($user)->withHeader('X-EzBizi-View', $view)
            ->getJson('/api/v1/reports/thumbtack?from=2026-10-01&to=2026-10-07')->assertOk()->json('data.rows'))->pluck('category')->sort()->values()->all();

        $this->assertSame(['Doors'], $categories('company:'.$doors->company_id));
        $this->assertSame(['Chimney'], $categories('company:'.$t['company']->id));
        $this->assertSame(['Chimney', 'Doors', 'Orphan'], $categories('organization'));
    }

    private function makeJobId(array $t): string
    {
        return $this->inTenant($t['org'], fn () => Job::factory()->create([
            'franchise_id' => $t['franchise']->id,
            'customer_id' => Customer::factory()->create(['owning_franchise_id' => $t['franchise']->id])->id,
        ])->id);
    }
}
