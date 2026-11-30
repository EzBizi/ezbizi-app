<?php

namespace App\Support\Jobs;

use App\Models\Automation;
use App\Models\Franchise;
use App\Models\Job;
use App\Models\WorkizJob;
use App\Support\Audit\AuditLogger;
use App\Support\Phone\NumberNames;
use App\Support\Settings\Lists\BusinessLists;
use App\Support\Workiz\WorkizClock;
use App\Support\Workiz\WorkizJobWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * A job's source from the line its client dialed (Jose, 2026-11-16: "when
 * number dialed is PPC it should change the source to PPC both in ezbizi and
 * workiz"). The line → source pairs are the business's list
 * `jobs.sources_by_line`; Workiz is written first, because the reports read
 * its copy and the next sync would put the old source back otherwise.
 *
 * Going forward only: a job booked before the rule was made is left alone
 * (Jose decides any backfill).
 */
class SourceFromDialed
{
    /** How far back each run looks: a job's Workiz call can be tied to it a while after it is booked. */
    public const LOOK_BACK_HOURS = 48;

    public function __construct(
        private readonly DialedLines $lines,
        private readonly BusinessLists $lists,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Each job whose dialed line names a different source: [workiz job, from, to, line].
     *
     * @return list<array{0: WorkizJob, 1: ?string, 2: string, 3: string}>
     */
    public function changes(CarbonImmutable $since, ?array $franchiseIds = null): array
    {
        $jobs = WorkizJob::query()->where('booked_at', '>=', $since->toDateTimeString())
            ->when($franchiseIds !== null, fn ($q) => $q->whereIn('franchise_id', $franchiseIds))->get();
        if ($jobs->isEmpty() || ($rules = $this->lists->rows('jobs.sources_by_line')) === []) {
            return [];
        }
        $branches = Franchise::query()->with('company')->whereIn('id', $jobs->pluck('franchise_id')->unique())->get();
        $zones = $branches->mapWithKeys(fn (Franchise $f) => [$f->getKey() => WorkizClock::zone($f)]);
        $companies = $branches->mapWithKeys(fn (Franchise $f) => [$f->getKey() => $f->company?->name]);
        $rows = $jobs->map(fn (WorkizJob $j) => (object) [
            'workiz_id' => $j->remote_id, 'v2_id' => $j->v2_id, 'created_at' => $j->getRawOriginal('booked_at'),
            'phone' => data_get($j->payload, 'Phone'), 'phone2' => data_get($j->payload, 'SecondPhone'),
            'clock' => $zones[$j->franchise_id] ?? null, 'timezone' => null,
        ]);
        [$dialed] = $this->lines->forJobs($rows, $since, (string) config('app.timezone'));
        $names = $this->lines->names();

        $out = [];
        foreach ($jobs as $job) {
            $number = $dialed[$job->remote_id][0] ?? null;
            $to = $number === null ? null : self::sourceFor(self::rulesFor($rules, $companies[$job->franchise_id] ?? null), $number, $names[$number] ?? null);
            if ($to !== null && mb_strtolower(trim((string) $job->job_source)) !== mb_strtolower($to)) {
                $out[] = [$job, $job->job_source, $to, $names[$number] ?? $number];
            }
        }

        return $out;
    }

    /**
     * The rows that apply to a company's jobs: its own first (Jose 11-30: EverDoors' lines name
     * EverDoors' sources), then those that name no company; another company's never.
     *
     * @param  list<array{key: string, value: array<string, mixed>}>  $rules
     * @return list<array{key: string, value: array<string, mixed>}>
     */
    public static function rulesFor(array $rules, ?string $company): array
    {
        $of = fn (array $row) => mb_strtolower(trim((string) ($row['value']['company'] ?? '')));
        $mine = array_filter($rules, fn ($row) => $of($row) !== '' && $of($row) === mb_strtolower(trim((string) $company)));

        return [...array_values($mine), ...array_values(array_filter($rules, fn ($row) => $of($row) === ''))];
    }

    /**
     * Changes the jobs, Workiz first. Returns [changed, refusals]. $from: a backfill Jose asked for,
     * from that day; otherwise only jobs booked since the rule was made and in the last $hours.
     *
     * @return array{0: int, 1: list<string>}
     */
    public function apply(Automation $rule, int $hours = self::LOOK_BACK_HOURS, ?CarbonImmutable $from = null): array
    {
        $since = $from ?? CarbonImmutable::parse($rule->created_at)->max(CarbonImmutable::now()->subHours($hours));
        $changed = 0;
        $refused = [];
        // A company's rule changes only its own branches' jobs (A-1's PPC lines are not EverDoors' sources).
        $branches = match ($rule->scope_type) {
            'franchise' => [(string) $rule->scope_id],
            'company' => Franchise::query()->where('company_id', $rule->scope_id)->pluck('id')->map(fn ($id) => (string) $id)->all(),
            default => null,
        };
        foreach ($this->changes($since, $branches) as [$mirror, $from, $to, $line]) {
            try {
                $this->writeToWorkiz($mirror, $to);
            } catch (RuntimeException $e) {
                $refused[] = "Job {$mirror->serial_id}: {$e->getMessage()}";

                continue;
            }
            $reason = "dialed {$line}";
            if (($job = Job::query()->find($mirror->job_id)) !== null) {
                $job->forceFill(['job_source' => $to])->save();
            }
            $this->audit->log('job.source_changed', $job ?? $mirror, ['job_source' => ['from' => $from, 'to' => $to]],
                ['reason' => $reason, 'automation_id' => $rule->getKey(), 'workiz_job' => $mirror->remote_id]);
            $changed++;
        }

        return [$changed, $refused];
    }

    /** Workiz's own writer, which checks the name against the branch's list (WorkizJobWriter is final; tests override this). */
    protected function writeToWorkiz(WorkizJob $mirror, string $source): void
    {
        app(WorkizJobWriter::class)->setSource($mirror, $source);
    }

    /**
     * The source a line names: its number, or the end of its name ("NJ - PPC"
     * ends with "- PPC"), as the list says; null when no row matches.
     *
     * @param  list<array{key: string, value: array<string, mixed>}>  $rules
     */
    public static function sourceFor(array $rules, string $number, ?string $name): ?string
    {
        foreach ($rules as $row) {
            $line = trim((string) ($row['value']['line'] ?? $row['key'] ?? ''));
            $source = trim((string) ($row['value']['source'] ?? ''));
            if ($line === '' || $source === '') {
                continue;
            }
            $digits = NumberNames::lastTen($line);
            if ($digits !== null ? $digits === NumberNames::lastTen($number)
                : ($name !== null && str_ends_with(mb_strtolower(trim($name)), mb_strtolower($line)))) {
                return $source;
            }
        }

        return null;
    }
}
