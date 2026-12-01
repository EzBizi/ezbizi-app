<?php

namespace Tests\Feature\Fleet;

use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Models\VehiclePayment;
use App\Models\VehicleServiceVisit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Inventory › Fleet's whole-fleet lists (design 218). */
class FleetListsTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_assignments_filter_current_and_past_and_search_by_driver(): void
    {
        $t = $this->provisionTenant('Alpha');

        [$van, $truck] = $this->inTenant($t['org'], function () use ($t) {
            $van = Vehicle::factory()->create(['company_id' => $t['company']->id, 'franchise_id' => $t['franchise']->id, 'plate' => 'VAN-1']);
            $truck = Vehicle::factory()->create(['company_id' => $t['company']->id, 'franchise_id' => $t['franchise']->id, 'plate' => 'TRK-1']);
            VehicleAssignment::create([
                'organization_id' => $t['org']->id, 'vehicle_id' => $van->id, 'user_id' => $t['admin']->id,
                'assigned_at' => now()->subMonth(), 'released_at' => now()->subWeek(),
            ]);
            VehicleAssignment::create([
                'organization_id' => $t['org']->id, 'vehicle_id' => $truck->id, 'user_id' => $t['admin']->id,
                'assigned_at' => now()->subDay(),
            ]);

            return [$van, $truck];
        });

        $get = fn (string $q) => $this->signedInAs($t['admin'])->getJson('/api/v1/fleet/assignments'.$q)->assertOk()->json();

        $current = $get('?status=current');
        $this->assertSame([$truck->id], array_column(array_column($current['data'], 'vehicle'), 'id'));
        $this->assertNull($current['data'][0]['to']);
        $this->assertSame($t['admin']->name, $current['data'][0]['driver']);

        $this->assertSame([$van->id], array_column(array_column($get('?status=past')['data'], 'vehicle'), 'id'));
        $this->assertSame(2, $get('')['meta']['total']);
        $this->assertSame([$van->id], array_column(array_column($get('?q=VAN-1')['data'], 'vehicle'), 'id'));
    }

    public function test_the_branch_picker_narrows_both_lists(): void
    {
        $t = $this->provisionTenant('Alpha');
        $other = $this->extraFranchise($t, 'Alpha F2');
        $this->inTenant($t['org'], function () use ($t, $other) {
            foreach ([[$t['franchise']->id, 'HERE-1'], [$other->id, 'THERE-1']] as [$branch, $plate]) {
                $v = Vehicle::factory()->create(['company_id' => $t['company']->id, 'franchise_id' => $branch, 'plate' => $plate]);
                VehicleAssignment::create([
                    'organization_id' => $t['org']->id, 'vehicle_id' => $v->id, 'user_id' => $t['admin']->id,
                    'assigned_at' => now()->subDay(),
                ]);
            }
        });

        $plates = fn (string $q) => array_column(array_column(
            $this->signedInAs($t['admin'])->getJson('/api/v1/fleet/assignments'.$q)->assertOk()->json('data'),
            'vehicle',
        ), 'plate');

        $this->assertCount(2, $plates(''));
        $this->assertSame(['THERE-1'], $plates('?franchise_id='.$other->id));
    }

    public function test_service_status_is_the_newest_visit_and_cost_needs_financials(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 15:00:00', 'UTC'));
        $t = $this->provisionTenant('Alpha');

        [$old, $newest] = $this->inTenant($t['org'], function () use ($t) {
            $van = Vehicle::factory()->create([
                'company_id' => $t['company']->id, 'franchise_id' => $t['franchise']->id,
                'next_service_on' => '2026-11-20', 'next_service_miles' => null,
            ]);
            $old = VehicleServiceVisit::create(['organization_id' => $t['org']->id, 'vehicle_id' => $van->id, 'kind' => 'oil', 'occurred_on' => '2026-05-01']);
            $newest = VehicleServiceVisit::create(['organization_id' => $t['org']->id, 'vehicle_id' => $van->id, 'kind' => 'brakes', 'occurred_on' => '2026-08-01']);
            VehiclePayment::create([
                'organization_id' => $t['org']->id, 'vehicle_id' => $van->id, 'category' => 'maintenance',
                'amount_cents' => 25000, 'occurred_on' => '2026-08-01', 'method' => 'credit_card', 'service_visit_id' => $newest->id,
            ]);

            return [$old, $newest];
        });

        $all = $this->signedInAs($t['admin'])->getJson('/api/v1/fleet/service')->assertOk()->json('data');
        $byId = collect($all)->keyBy('id');
        $this->assertSame('overdue', $byId[$newest->id]['status']);
        $this->assertSame('done', $byId[$old->id]['status'], 'an older visit is done, whatever the vehicle owes');
        $this->assertSame(25000, $byId[$newest->id]['cost_cents']);
        $this->assertNull($byId[$old->id]['cost_cents']);

        $overdue = $this->signedInAs($t['admin'])->getJson('/api/v1/fleet/service?status=overdue')->json('data');
        $this->assertSame([$newest->id], array_column($overdue, 'id'));
        $done = $this->signedInAs($t['admin'])->getJson('/api/v1/fleet/service?status=done')->json('data');
        $this->assertSame([$old->id], array_column($done, 'id'));

        $viewer = $this->userWithRole($t, 'Viewer', ['fleet_management.view', 'fleet_management.vehicles.view', 'fleet_management.service.view']);
        $plain = $this->signedInAs($viewer)->getJson('/api/v1/fleet/service')->assertOk()->json('data');
        $this->assertArrayNotHasKey('cost_cents', $plain[0], 'absent without financials, never 0');
    }
}
