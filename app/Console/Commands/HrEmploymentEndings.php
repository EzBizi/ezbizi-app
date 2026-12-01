<?php

namespace App\Console\Commands;

use App\Models\EmploymentEvent;
use App\Models\Organization;
use App\Models\User;
use App\Support\Hr\EndEmployment;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/** Stops access for people whose last day (End employment) is behind them. */
class HrEmploymentEndings extends Command
{
    protected $signature = 'ezbizi:hr-employment-endings';

    protected $description = 'Switch off people whose last day has arrived';

    public function handle(TenantContext $tenant, EndEmployment $ending): int
    {
        $orgs = EmploymentEvent::query()->withoutGlobalScopes()->where('kind', EmploymentEvent::LEFT)
            ->whereNotNull('end_type')->where('occurred_on', '<', today())->distinct()->pluck('organization_id');
        $done = 0;

        foreach (Organization::query()->whereIn('id', $orgs)->get() as $organization) {
            $done += $tenant->run($organization, function () use ($ending) {
                $n = 0;
                $ids = EmploymentEvent::query()->where('kind', EmploymentEvent::LEFT)->whereNotNull('end_type')
                    ->where('occurred_on', '<', today())->pluck('user_id')->unique();
                foreach (User::query()->whereIn('id', $ids)->where('is_active', true)->get() as $person) {
                    if (EndEmployment::pending($person)?->occurred_on?->lt(today())) {
                        try {
                            $ending->stopAccess($person, null);
                            $n++;
                        } catch (ValidationException $e) {
                            report($e); // the last administrator stays on; HR sees them still active
                        }
                    }
                }

                return $n;
            });
        }

        $this->info("Switched off {$done} people on their last day.");

        return self::SUCCESS;
    }
}
