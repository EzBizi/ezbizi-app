<?php

namespace App\Console\Commands;

use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Organization;
use App\Models\WorkizClient;
use App\Models\WorkizRecord;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Workiz's Service Plans into Memberships (Eve, 2026-12-02: "the plans that
 * our technician need to sell to our clients"). Reads what the Workiz
 * session's reader landed in workiz_records ('service_plan', 'client_plan');
 * never calls Workiz. Keyed on Workiz's ids, so it runs again safely.
 */
class MembershipsImportWorkizPlans extends Command
{
    protected $signature = 'memberships:import-workiz-plans {organization : organization id} {--dry-run}';

    protected $description = 'Import Workiz service plans and subscriptions into Memberships';

    public function handle(TenantContext $tenant): int
    {
        $organization = Organization::query()->withoutGlobalScopes()->findOrFail($this->argument('organization'));

        return $tenant->run($organization, function () {
            $dry = (bool) $this->option('dry-run');
            $plans = [];
            $byName = [];
            $made = ['plans' => 0, 'members' => 0, 'offered' => 0, 'skipped_draft' => 0, 'skipped_no_customer' => 0, 'skipped_deleted' => 0];

            foreach (WorkizRecord::query()->where('type', 'service_plan')->get() as $row) {
                $p = (array) $row->payload;
                $period = (int) ($p['servicePeriodNumber'] ?? 1);
                $cycle = $p['billingOptions'][0]['billingCycle'] ?? 'annually';
                $values = [
                    'name'            => mb_substr(trim((string) ($p['name'] ?? 'Service plan')), 0, 120),
                    'description'     => isset($p['description']) ? mb_substr((string) $p['description'], 0, 255) : null,
                    'price_minor'     => (int) round(((float) ($p['price'] ?? $row->amount ?? 0)) * 100),
                    'billing'         => $cycle === 'monthly' ? 'monthly' : 'yearly',
                    'duration_months' => ($p['servicePeriodType'] ?? 'year') === 'month' ? max(1, $period) : max(1, $period) * 12,
                    'visits_per_plan' => max(1, (int) ($p['visits'] ?? 1)),
                    'job_type'        => $this->jobTypeName($row->franchise_id, (string) ($p['jobType'] ?? '')),
                    'is_active'       => ! ($p['archived'] ?? false),
                ];
                // Workiz copies each template into every branch (same name, same
                // price): one EzBizi plan per name, holding the first copy's id.
                $plan = $byName[$values['name']] ??= MembershipPlan::query()->where('name', $values['name'])->first() ?? new MembershipPlan;
                $plan->external_ref ??= 'workiz:'.$row->remote_id;
                $plan->fill(array_filter($values, fn ($v) => $v !== null));
                if (! $dry) {
                    $plan->save();
                }
                $plans[$row->remote_id] = $plan;
            }

            foreach (WorkizRecord::query()->where('type', 'client_plan')->get() as $row) {
                $p = (array) $row->payload;
                if (($p['isDeleted'] ?? false) === true) {
                    $made['skipped_deleted']++;
                    continue;
                }
                // Draft was never sent: not imported. "Pending approval" comes in
                // as an offer to follow up on (Eve 12-02), a member once active.
                $status = strtok(strtolower((string) ($p['status'] ?? '')), ' ');
                if ($status === 'draft') {
                    $made['skipped_draft']++;
                    continue;
                }
                $plan = $plans[(string) ($p['templatePlanId'] ?? '')] ?? null;
                $customerId = WorkizClient::query()->where('franchise_id', $row->franchise_id)
                    ->where('client_id', (string) ($p['clientId'] ?? ''))->value('customer_id');
                if ($plan === null || $customerId === null) {
                    $made['skipped_no_customer']++;
                    continue;
                }
                $starts = CarbonImmutable::parse($p['startDate'] ?? $row->starts_at ?? 'today')->startOfDay();
                $ends = isset($p['endDate']) ? CarbonImmutable::parse($p['endDate'])->startOfDay()->subDay()
                    : $starts->addMonths($plan->duration_months ?: 12)->subDay();
                $member = Membership::query()->withoutGlobalScope('members')->firstOrNew(['external_ref' => 'workiz:'.$row->remote_id]);
                $member->external_ref = 'workiz:'.$row->remote_id;
                $member->fill([
                    'franchise_id'       => $row->franchise_id,
                    'customer_id'        => $customerId,
                    'membership_plan_id' => $plan->getKey(),
                    'enrollment'         => ((int) ($p['numberOfRenewals'] ?? 0)) > 0 ? 'renewal' : 'new',
                    'starts_on'          => $starts,
                    'ends_on'            => $ends,
                    // ponytail: Workiz gives the latest cycle's payment only, not a
                    // lifetime total; the template's collectedRevenue is per plan.
                    'paid_minor'         => (int) round(((float) ($p['lastBillingCycle']['amountPaid'] ?? 0)) * 100),
                ]);
                $member->offered_at = $status === 'pending' ? ($member->offered_at ?? now()) : null;
                $member->cancelled_at = ($p['isCanceled'] ?? false) ? ($member->cancelled_at ?? now()) : null;
                if (! $dry) {
                    $member->save();
                }
                $made[$status === 'pending' ? 'offered' : 'members']++;
            }

            $made['plans'] = count($byName);
            $this->line(($dry ? 'Dry run: ' : '').json_encode($made));

            return self::SUCCESS;
        });
    }

    /** The branch's job type name for a Workiz job type id, or null. */
    private function jobTypeName(?string $franchiseId, string $id): ?string
    {
        if ($id === '' || $franchiseId === null) {
            return null;
        }
        $type = WorkizRecord::query()->where('franchise_id', $franchiseId)->where('type', 'job_type')
            ->where('remote_id', $id)->first();

        return $type ? (trim((string) (((array) $type->payload)['name'] ?? '')) ?: null) : null;
    }
}
