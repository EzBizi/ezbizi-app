<?php

namespace App\Support\Jobs;

use App\Support\Phone\NumberNames;
use App\Support\Reports\Experimental\RingCentralCallLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The line a job's client dialed (Reports › Jobs, Jose 11-11): the Workiz call
 * tied to the job, else the client's last call in before it was booked. Shared
 * by the report and the source-from-dialed automation (desk 11-16).
 *
 * Each job row needs workiz_id, v2_id, phone, phone2, created_at (Workiz wall
 * clock), clock and timezone.
 */
class DialedLines
{
    /** How far before a job its client's call can be (a call Friday, booked Monday). */
    public const CALL_DAYS = 7;

    public function __construct(private readonly RingCentralCallLog $calls) {}

    /** @return array<string, string> number => line name, from every account the reader can see */
    public function names(): array
    {
        $names = [];
        $this->eachAccount(function () use (&$names) {
            $names += $this->calls->numberNames();
        });

        return $names;
    }

    /**
     * Runs $read once per RingCentral account the reader can see. Each account is
     * its own company's (EverDoors has its own, Jose 11-30: reading only the first
     * left its jobs with no line). Returns whether every one was read.
     */
    private function eachAccount(callable $read): bool
    {
        $any = false;
        $failed = false;
        try {
            foreach ($this->calls->accounts() as $account) {
                $this->calls->only($account);
                if (! $this->calls->configured()) {
                    continue;
                }
                try {
                    $read();
                    $any = true;
                } catch (Throwable $e) {
                    report($e);
                    $failed = true;
                }
            }
        } finally {
            $this->calls->only(null);
        }

        return $any && ! $failed;
    }

    /**
     * Workiz job id => [the number the client dialed, when (the job's wall clock)], and whether the call log could be read.
     *
     * @param  Collection<int, object>  $jobs
     * @return array{0: array<string, array{0: string, 1: ?string}>, 1: bool}
     */
    public function forJobs(Collection $jobs, CarbonImmutable $from, string $zone): array
    {
        // A Workiz call tied to the job says it outright.
        // called_at is the Workiz account's wall clock, as the job's own is. Oldest call wins, as it always has.
        $dialed = DB::table('workiz_calls')->where('direction', 'inbound')->whereNotNull('to_number')
            ->whereIn('job_remote_id', $jobs->pluck('v2_id')->filter()->all())->orderByDesc('called_at')
            ->get(['job_remote_id', 'to_number', 'called_at'])
            ->mapWithKeys(fn (object $c) => [$c->job_remote_id => [$c->to_number, $c->called_at]])->all();
        $byJob = [];
        foreach ($jobs as $j) {
            if ($j->v2_id !== null && isset($dialed[$j->v2_id])) {
                $byJob[$j->workiz_id] = $dialed[$j->v2_id];
            }
        }

        $log = [];
        $unread = [];
        // A day further back: a branch's Workiz clock can run behind the organization's.
        // A day the account cannot be read (cooling after a 429) is left out, not the whole
        // account: today's refusal left A-1's 1,133 jobs of the week with no line (desk 12-01).
        $read = $this->eachAccount(function () use (&$log, &$unread, $from, $zone) {
            $log = [...$log, ...$this->calls->forPeriod($from->setTimezone($zone)->subDays(self::CALL_DAYS + 1), CarbonImmutable::now($zone), false, $unread)];
        }) && $unread === [];
        // Newest first across the accounts, as lastCallIn reads it.
        usort($log, fn (array $a, array $b) => strtotime((string) ($b['started_at'] ?? '')) <=> strtotime((string) ($a['started_at'] ?? '')));

        // A Workiz call tied to the job wins; else the client's last call in before it.
        // An account that could not be read says so (false), but the others' lines still show.
        return [$byJob + self::lastCallIn($log, $jobs, $zone), $read];
    }

    /**
     * Workiz job id => [the line its client last called (from either phone on the job) before
     * the job was booked (Workiz's wall clock, read in the job's ->clock, else its branch's
     * zone), within CALL_DAYS, and when, on that same clock].
     * $log newest first, as forPeriod gives it.
     *
     * @param  list<array<string, mixed>>  $log
     * @param  Collection<int, object>  $jobs
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lastCallIn(array $log, Collection $jobs, string $zone): array
    {
        $byPhone = [];
        foreach ($log as $call) {
            if (($phone = NumberNames::lastTen($call['from'] ?? null)) !== null && ($call['to_number'] ?? null) !== null) {
                $byPhone[$phone][] = [strtotime((string) $call['started_at']), (string) $call['to_number']];
            }
        }
        $byJob = [];
        foreach ($jobs as $j) {
            $booked = CarbonImmutable::parse((string) $j->created_at, $tz = ($j->clock ?? null) ?: ($j->timezone ?: $zone))->getTimestamp();
            $last = null;
            foreach (array_unique(array_filter([NumberNames::lastTen($j->phone), NumberNames::lastTen($j->phone2 ?? null)])) as $phone) {
                foreach ($byPhone[$phone] ?? [] as [$at, $number]) {
                    if ($at <= $booked + 300 && $at >= $booked - self::CALL_DAYS * 86400) {
                        $last = $last !== null && $last[0] >= $at ? $last : [$at, $number];
                        break;
                    }
                }
            }
            if ($last !== null) {
                $byJob[$j->workiz_id] = [$last[1], CarbonImmutable::createFromTimestamp($last[0], $tz)->format('Y-m-d H:i:s')];
            }
        }

        return $byJob;
    }
}
