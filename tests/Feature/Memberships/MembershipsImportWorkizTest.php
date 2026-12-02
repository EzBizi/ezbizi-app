<?php

namespace Tests\Feature\Memberships;

use App\Models\Customer;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\WorkizClient;
use App\Models\WorkizRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Workiz service plans and subscriptions become Memberships (Eve, 2026-12-02). */
class MembershipsImportWorkizTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_plans_and_subscribers_import_once_and_rerun_safely(): void
    {
        $t = $this->provisionTenant('Alpha');
        $customerId = $this->inTenant($t['org'], function () use ($t) {
            $f = $t['franchise']->id;
            $c = Customer::create(['owning_franchise_id' => $f, 'number' => 'C-1', 'name' => 'Marta Quill']);
            WorkizClient::create(['franchise_id' => $f, 'client_id' => '1001', 'customer_id' => $c->id, 'name' => 'Marta Quill', 'synced_at' => now()]);
            $rec = fn (string $type, string $id, array $p) => WorkizRecord::create([
                'franchise_id' => $f, 'type' => $type, 'remote_id' => $id, 'payload' => $p, 'synced_at' => now(),
            ]);
            $rec('job_type', 'JT-9', ['id' => 'JT-9', 'name' => 'Annual Maintenance ']);
            $rec('service_plan', 'SP-1', ['_id' => 'SP-1', 'name' => 'Gold', 'price' => 319.9, 'servicePeriodNumber' => 2,
                'servicePeriodType' => 'year', 'visits' => 2, 'jobType' => 'JT-9', 'archived' => false,
                'billingOptions' => [['billingCycle' => 'monthly', 'amount' => 13.33]]]);
            // Another branch's copy of the same template: still one plan.
            $rec('service_plan', 'SP-2', ['_id' => 'SP-2', 'name' => 'Gold', 'price' => 319.9, 'servicePeriodNumber' => 2,
                'servicePeriodType' => 'year', 'visits' => 2, 'jobType' => 'JT-9', 'billingOptions' => [['billingCycle' => 'monthly']]]);
            $rec('client_plan', 'CP-1', ['_id' => 'CP-1', 'templatePlanId' => 'SP-1', 'clientId' => '1001', 'status' => 'active',
                'startDate' => '2026-03-01', 'endDate' => '2028-03-01', 'isCanceled' => false, 'lastBillingCycle' => ['amountPaid' => 13.33]]);
            $rec('client_plan', 'CP-2', ['_id' => 'CP-2', 'templatePlanId' => 'SP-1', 'clientId' => '1001', 'status' => 'Pending approval']);
            $rec('client_plan', 'CP-4', ['_id' => 'CP-4', 'templatePlanId' => 'SP-1', 'clientId' => '1001', 'status' => 'Draft']);
            $rec('client_plan', 'CP-3', ['_id' => 'CP-3', 'templatePlanId' => 'SP-1', 'clientId' => '404', 'status' => 'active', 'startDate' => '2026-01-01']);

            return $c->id;
        });

        $this->artisan('memberships:import-workiz-plans', ['organization' => $t['org']->id, '--dry-run' => true])->assertSuccessful();
        $this->inTenant($t['org'], fn () => $this->assertSame(0, MembershipPlan::whereNotNull('external_ref')->count(), 'A dry run writes nothing.'));

        foreach ([1, 2] as $_) {
            $this->artisan('memberships:import-workiz-plans', ['organization' => $t['org']->id])
                ->expectsOutputToContain('"plans":1,"members":1,"offered":1,"skipped_draft":1,"skipped_no_customer":1')->assertSuccessful();
        }

        $this->inTenant($t['org'], function () use ($customerId) {
            $plan = MembershipPlan::where('external_ref', 'workiz:SP-1')->sole();
            $this->assertSame(['Gold', 31990, 'monthly', 24, 2, 'Annual Maintenance', true],
                [$plan->name, $plan->price_minor, $plan->billing, $plan->duration_months, $plan->visits_per_plan, $plan->job_type, $plan->is_active]);
            // The pending one is an offer: not a member, on the follow-up list.
            $offer = Membership::withoutGlobalScope('members')->where('external_ref', 'workiz:CP-2')->sole();
            $this->assertSame('offered', $offer->state());
            $m = Membership::whereNotNull('external_ref')->sole();
            $this->assertSame([$customerId, $plan->id, '2026-03-01', '2028-02-29', 1333, null],
                [$m->customer_id, $m->membership_plan_id, $m->starts_on->toDateString(), $m->ends_on->toDateString(), $m->paid_minor, $m->cancelled_at]);
        });
    }
}
