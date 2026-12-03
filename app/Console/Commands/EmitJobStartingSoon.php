<?php

namespace App\Console\Commands;

use App\Models\AutomationEvent;
use App\Models\Job;
use App\Models\Organization;
use App\Support\Automations\EventEmitter;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * `job.starting_soon`: a job's appointment is 24 hours away, then 2 hours
 * away (Customer messages' appointment reminder, Eve, 2026-12-03). Each
 * (job, start time, lead) fires once, so a rescheduled job is reminded again
 * for its new time. A done or cancelled job is never reminded.
 *
 * ponytail: two fixed leads; a per-rule lead time when someone needs a third.
 */
class EmitJobStartingSoon extends Command
{
    public const TRIGGER = 'job.starting_soon';

    public const LEADS = [24, 2];

    protected $signature = 'jobs:emit-starting-soon';

    protected $description = 'Raise job.starting_soon 24 and 2 hours before a job starts';

    public function handle(TenantContext $tenant, EventEmitter $events): int
    {
        $raised = 0;

        foreach (Organization::query()->get() as $organization) {
            $tenant->run($organization, function () use ($events, &$raised) {
                // Wall times are each branch's own clock: a day either side
                // covers every timezone, and the exact test is below.
                Job::query()->whereBetween('scheduled_for', [now()->subDay(), now()->addDays(2)])
                    ->whereRaw("COALESCE(status, '') NOT REGEXP 'cancel|done|complete|paid|lost'")
                    ->with('franchise:id,timezone')
                    ->chunkById(500, function ($jobs) use ($events, &$raised) {
                        foreach ($jobs as $job) {
                            $starts = $job->scheduled_for;
                            $hours = now()->diffInMinutes($starts, false) / 60;
                            $lead = $hours <= 0 ? null : ($hours <= 2 ? 2 : ($hours <= 24 ? 24 : null));
                            if ($lead === null) {
                                continue;
                            }
                            $at = $starts->toIso8601String();
                            $done = AutomationEvent::query()->where('event_key', self::TRIGGER)->where('subject_id', $job->id)
                                ->where('payload->after->hours_before', $lead)->where('payload->after->starts_at', $at)->exists();
                            if ($done) {
                                continue;
                            }
                            $events->emit(self::TRIGGER, $job, ['after' => [
                                'hours_before' => $lead,
                                'starts_at' => $at,
                                'status' => $job->status,
                            ]]);
                            $raised++;
                        }
                    });
            });
        }

        $this->info("Raised {$raised}.");

        return self::SUCCESS;
    }
}
