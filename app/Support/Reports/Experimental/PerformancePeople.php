<?php

namespace App\Support\Reports\Experimental;

use App\Http\Controllers\Api\ExperimentalCallReportController;
use App\Models\CallReportConversion;
use App\Models\CallReportDispatcherTag;
use App\Models\User;
use App\Support\Reports\ReportJobs;
use App\Support\Reports\ReportView;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Performance's People rows for a period, built from the same inputs as
 * ExperimentalCallReportController::show, so Scoring's conversion rate is the
 * number Performance shows (Jose, 2026-10-14). Change one, change both.
 */
class PerformancePeople
{
    public function __construct(
        private RingCentralCallLog $calls,
        private WorkizJobs $workiz,
        private CallReconciliation $reconcile,
    ) {}

    /**
     * $connection reads that RingCentral account alone; null, the default one.
     * $branches: only those branches' Workiz jobs; null, every one in view.
     *
     * @param  list<string>|null  $branches
     * @return array<string, array<string, mixed>> person => row; empty without RingCentral
     */
    public function for(?User $user, CarbonImmutable $start, CarbonImmutable $end, ?string $connection = null, ?array $branches = null): array
    {
        return array_column($this->report($start, $end, $connection, $branches)['people'], null, 'person');
    }

    /**
     * The whole reconciliation, its people and its calls (Leaderboard › My
     * performance lists one person's calls, 2026-11-25). Kept per tenant, reader
     * and dates, so Scoring and My performance read one request's dates once.
     *
     * @param  list<string>|null  $branches
     * @return array{people: list<array<string, mixed>>, calls: list<array<string, mixed>>}
     */
    public function report(CarbonImmutable $start, CarbonImmutable $end, ?string $connection = null, ?array $branches = null): array
    {
        return $this->read[serialize([app(TenantContext::class)->id(), auth()->id(), $start->toIso8601String(), $end->toIso8601String(), $connection, $branches])] ??= $this->reconciled($start, $end, $connection, $branches);
    }

    /**
     * The calls left out as training (CallReconciliation::withoutTraining), for
     * Scoring's scored calls, which are read from the transcripts, not from here.
     *
     * @return list<string> call ids
     */
    public function trainingCalls(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->report($start, $end)['training_calls'] ?? [];
    }

    /** @var array<string, array{people: list<array<string, mixed>>, calls: list<array<string, mixed>>, training_calls?: list<string>}> */
    private array $read = [];

    /**
     * The reconciliation as Performance shows it, with when Workiz was last read
     * (workiz_synced_at) and the days the phones could not be read (calls_unread).
     *
     * @param  list<string>|null  $branches
     */
    private function reconciled(CarbonImmutable $start, CarbonImmutable $end, ?string $connection, ?array $branches): array
    {
        $this->calls->only($connection);
        try {
            if (! $this->calls->configured()) {
                return ['people' => [], 'calls' => [], 'training_calls' => [], 'calls_unread' => [], 'workiz_synced_at' => null];
            }
        } finally {
            $this->calls->only(null);
        }

        // Jobs created as every report counts them, less the tags left out (2026-11-10).
        $stored = $this->workiz->allAccounts() !== []
            ? $this->workiz->storedAll($start->subDays(ReportView::lookbackDays())->toDateString(), $branches)
            : ['jobs' => [], 'synced_at' => null];
        [$calls, $unread] = $this->calls->inView($start, $end, true, $connection);

        $report = $this->reconcile->forRange(
            $calls,
            ReportJobs::created(collect($stored['jobs']))->all(),
            $start->toDateString(),
            $end->toDateString(),
            CallReportConversion::query()->whereBetween('call_started_at', [$start->utc(), $end->utc()])->pluck('call_id')->all(),
            CallReportDispatcherTag::query()->pluck('tag', 'person')->all(),
        );

        return $report + ['calls_unread' => $unread, 'workiz_synced_at' => $stored['synced_at']];
    }
}
