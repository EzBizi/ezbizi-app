<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\User;
use App\Support\Automations\EventEmitter;
use App\Support\Hr\HrOverview;
use App\Support\Settings\SettingsResolver;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Raise `hr.document_expiring` on each reminder day before a certification or
 * contract expiry date (UI spec 2026-12-01 §3). The days are the org's
 * `hr.alerts.expiry_reminder_days`; once per document, date and offset.
 * ponytail: a day the scheduler misses is not caught up; the next offset still fires.
 */
class HrDocumentsExpiring extends Command
{
    protected $signature = 'ezbizi:hr-documents-expiring';

    protected $description = 'Raise hr.document_expiring on the reminder days before documents expire';

    public function handle(TenantContext $tenant, EventEmitter $events, HrOverview $overview, SettingsResolver $settings): int
    {
        $raised = 0;
        foreach (Organization::query()->get() as $org) {
            $raised += $tenant->run($org, function () use ($org, $events, $overview, $settings) {
                $offsets = array_values(array_unique(array_map('intval', array_filter((array) $settings->get('hr.alerts.expiry_reminder_days', $org), 'is_numeric'))));
                if ($offsets === [] || max($offsets) < 0) {
                    return 0;
                }
                $n = 0;
                foreach ($overview->expiringEverywhere($org->id, max($offsets)) as $row) {
                    $daysBefore = (int) now()->startOfDay()->diffInDays($row['date'], false);
                    if (! in_array($daysBefore, $offsets, true)
                        || ! Cache::add("hr-doc-expiring:{$row['user_id']}:{$row['certification']}:{$row['date']}:{$daysBefore}", true, now()->addDays(3))) {
                        continue;
                    }
                    $person = User::query()->find($row['user_id']);
                    if ($person === null || ! $person->is_active) {
                        continue;
                    }
                    $events->emit('hr.document_expiring', $person, ['after' => [
                        'person_name' => $person->name,
                        'document' => $row['certification'],
                        'expires_on' => $row['date'],
                        'days_before' => $daysBefore,
                    ]]);
                    $n++;
                }

                return $n;
            });
        }
        $this->info("Raised {$raised}.");

        return self::SUCCESS;
    }
}
