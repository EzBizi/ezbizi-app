<?php

namespace App\Support\Reports;

use App\Support\Settings\Lists\BusinessLists;
use App\Support\Settings\Lists\ListRegistry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Where every report reads jobs and payments from: ONE place (Jose,
 * 2026-10-27: "EzBizi is the master system, Workiz is a mirror and will be
 * dropped").
 *
 * Every report goes through these methods and never names a store. Today they
 * read EzBizi's copy of Workiz (workiz_jobs / workiz_records) because Jobs'
 * own money does not exist yet; when it does, these bodies switch to `jobs` and
 * Jobs' payments, and no report changes. A tenant with no Workiz simply has
 * no rows here, and every report still renders.
 *
 * Columns every caller can rely on:
 *   jobs():     ref, serial, job_source, service_area, status ('Done' |
 *               'Canceled' | anything else is open), booked_at, closed_at,
 *               total (decimal), team (JSON list of {id, Name}), tags (JSON list), phone, created_by
 *   payments(): user_ref, amount (decimal), paid_at
 *   sales():    job_source, profit (decimal), job_date: Workiz's Sales report, a row a job
 */
final class ReportJobs
{
    /**
     * A branch's jobs, one row each. job_source is what Workiz's own Sources
     * report credits (WorkizJob::reportedSource): a sub-contracted job's
     * external company, else the job's source. Filter on the raw one as
     * j.job_source.
     */
    public static function jobs(string $branchId): Builder
    {
        return DB::table('workiz_jobs as j')->where('j.franchise_id', $branchId)
            ->leftJoin('workiz_records as ec', fn ($on) => $on->on('ec.franchise_id', '=', 'j.franchise_id')
                ->where('ec.type', 'external_company')
                ->whereRaw("ec.remote_id = concat('EC-', j.external_company_id)"))
            ->select([
                'j.remote_id as ref',
                DB::raw("json_unquote(json_extract(j.payload, '$.SerialId')) as serial"),
                DB::raw("coalesce(nullif(trim(json_unquote(json_extract(ec.payload, '$.company_name'))), ''), j.job_source) as job_source"),
                'j.service_area', 'j.status', 'j.sub_status', 'j.booked_at',
                DB::raw('coalesce(j.closed_at, j.last_status_update) as closed_at'),
                DB::raw("cast(coalesce(json_unquote(json_extract(j.payload, '$.JobTotalPrice')), 0) as decimal(12,2)) as total"),
                DB::raw("coalesce(json_extract(j.payload, '$.Team'), json_array()) as team"),
                DB::raw("coalesce(json_extract(j.payload, '$.Tags'), json_array()) as tags"),
            ]);
    }

    /** A branch's jobs as Workiz's Sales report has them: what each made the company (SyncWorkizWebSales). */
    public static function sales(string $branchId): Builder
    {
        return DB::table('workiz_records')->where('franchise_id', $branchId)->where('type', 'web_sale')
            ->select([
                DB::raw("json_unquote(json_extract(payload, '$.ad_group')) as job_source"),
                DB::raw("cast(coalesce(json_unquote(json_extract(payload, '$.profit')), 0) as decimal(12,2)) as profit"),
                'starts_at as job_date',
            ]);
    }

    /**
     * Workiz's own profit per job (its Sales report, SyncWorkizWebSales), keyed by the job's
     * UUID, jobs()'s ref. A job it has no row for is missing, never 0; so is one whose row
     * is out of date: not Done, or another total than the job's (desk re-audit 12-01: IL
     * 400594440, Done at $6,959.03, read its "In progress" row of $10,334.06, profit $9,658).
     *
     * @param  array<string, float|string>  $totals  ref => the job's total
     * @return array<string, float>
     */
    public static function profits(string $branchId, array $totals): array
    {
        if ($totals === []) {
            return [];
        }
        $field = fn (string $key) => DB::raw("json_unquote(json_extract(payload, '$.{$key}')) as {$key}");

        return DB::table('workiz_records')->where('franchise_id', $branchId)->where('type', 'web_sale')
            ->whereIn(DB::raw("json_unquote(json_extract(payload, '$.job_uuid'))"), array_map('strval', array_keys($totals)))
            ->get([$field('job_uuid'), $field('profit'), $field('status'), $field('total_price')])
            ->filter(fn ($r) => is_numeric($r->profit) && in_array(mb_strtolower(trim((string) $r->status)), ['done', 'paid'], true)
                && is_numeric($r->total_price) && abs((float) $r->total_price - (float) $totals[$r->job_uuid]) < 0.01)
            ->mapWithKeys(fn ($r) => [$r->job_uuid => (float) $r->profit])->all();
    }

    /** Jobs still open that a payment came in for between two wall-clock stamps (a deposit): price, amount due, team. */
    public static function deposited(string $branchId, string $from, string $to): Collection
    {
        return DB::table('workiz_jobs as j')->where('j.franchise_id', $branchId)->whereNotIn('j.status', ['Done', 'Canceled'])
            ->whereIn('j.v2_id', self::received($branchId)->whereBetween('workiz_records.starts_at', [$from, $to])->select('workiz_records.job_remote_id'))
            ->get([
                DB::raw("cast(coalesce(json_unquote(json_extract(j.payload, '$.JobTotalPrice')), 0) as decimal(12,2)) as total"),
                DB::raw("cast(coalesce(json_unquote(json_extract(j.payload, '$.JobAmountDue')), 0) as decimal(12,2)) as due"),
                DB::raw("coalesce(json_extract(j.payload, '$.Team'), json_array()) as team"),
            ]);
    }

    /** A branch's payments received, one row each. */
    public static function payments(string $branchId): Builder
    {
        return self::received($branchId)
            ->select(['user_remote_id as user_ref', 'amount', 'starts_at as paid_at']);
    }

    /** What each person collected between two wall-clock stamps. @return array<string, float> user_ref => amount */
    public static function paidBy(string $branchId, string $from, string $to): array
    {
        return self::received($branchId)
            ->whereBetween('starts_at', [$from, $to])->groupBy('user_remote_id')
            ->selectRaw('user_remote_id, sum(amount) amount')->pluck('amount', 'user_remote_id')
            ->map(fn ($a) => (float) $a)->all();
    }

    /** A branch's payments between two wall-clock stamps, each with its job's team (null when the job isn't synced). */
    public static function paidFor(string $branchId, string $from, string $to): Collection
    {
        return self::received($branchId)->whereBetween('workiz_records.starts_at', [$from, $to])
            ->leftJoin('workiz_jobs as j', fn ($on) => $on->on('j.franchise_id', '=', 'workiz_records.franchise_id')->on('j.v2_id', '=', 'workiz_records.job_remote_id'))
            ->get(['workiz_records.user_remote_id as user_ref', 'workiz_records.amount', DB::raw("json_extract(j.payload, '$.Team') as team")]);
    }

    /** A branch's payments that went through: a pending ACH is not money yet ($1,459.08 at 1 AM, 2026-11-10). */
    private static function received(string $branchId): Builder
    {
        return DB::table('workiz_records')->where('workiz_records.franchise_id', $branchId)->where('workiz_records.type', 'payment')
            ->where(fn ($q) => $q->whereNull('workiz_records.status')->orWhere('workiz_records.status', 'succeeded'));
    }

    /** Who a user_ref / team id is, by name, in a branch. @return array<string, string> */
    public static function people(string $branchId): array
    {
        return DB::table('workiz_team_members')->where('franchise_id', $branchId)->pluck('name', 'remote_id')->all();
    }

    /** When the branch's jobs or payments were last brought up to date; null if never. */
    public static function syncedAt(string $branchId, string $what = 'jobs'): ?string
    {
        $q = DB::table($what === 'jobs' ? 'workiz_jobs' : 'workiz_records')->where('franchise_id', $branchId);

        // 'sales': Workiz's Sales report, read through a signed-in web session that can expire;
        // 'payments': its payments, which come the same way (Everdoors has none read, 11-30).
        return (match ($what) {
            'sales' => $q->where('type', 'web_sale'),
            'payments' => $q->where('type', 'payment'),
            default => $q,
        })->max('synced_at');
    }

    /** The branches that have any job at all, for an organization's reports. @return list<string> */
    public static function branchesWithJobs(?string $organizationId = null): array
    {
        return DB::table('workiz_jobs')->when($organizationId, fn ($q, $o) => $q->where('organization_id', $o))
            ->distinct()->pluck('franchise_id')->all();
    }

    /** The team list a jobs() row carries, never empty: an unassigned job is "Unassigned". @return list<array{id: string, Name: string}> */
    public static function team(object $row): array
    {
        $team = json_decode((string) $row->team, true) ?: [];

        return $team === [] ? [['id' => 'none', 'Name' => 'Unassigned']] : $team;
    }

    /**
     * Workiz's copy of a finished job (Jose, 2026-11-16: "without the duplicates ... its a workiz
     * issue"): made seconds after the job ends, same client, notes and team, no line items, $0, this
     * status. 1,569 of A1-Group's 6,938 jobs, Oct 18 - Nov 16; 362 of them carry no tag the business
     * leaves out ("Free – Estimated" and others).
     */
    public const COPY_STATUS = 'done pending approval';

    /** A row with its status and total that is such a copy. A row without its total is not. */
    public static function copy(mixed $job): bool
    {
        $total = data_get($job, 'total');

        return mb_strtolower(trim((string) data_get($job, 'status'))) === self::COPY_STATUS && is_numeric($total) && (float) $total == 0.0;
    }

    /**
     * Why created() leaves a job out, in words, from the same list and status it reads (Jose 12-01:
     * "show how this number is calculated"). Null for a kind nothing can match.
     *
     * @return array{tagged: ?string, copy: string}
     */
    public static function rule(): array
    {
        $tags = array_keys(self::tags('reports.tags_not_created'));
        $list = app(ListRegistry::class)->get('reports.tags_not_created')?->label;

        return [
            'tagged' => $tags === [] ? null : 'Tagged '.implode(' or ', $tags).': Settings › Lists › '.$list.' leaves it out.',
            'copy' => '$0 and status "'.self::COPY_STATUS.'": the copy Workiz makes of a job when it is finished. The job it copies is counted.',
        ];
    }

    /**
     * The jobs that count as created: less those with a tag the business
     * leaves out (Settings › Lists, reports.tags_not_created: "Paid –
     * Estimated", 22% of Nov 2-8's), and less Workiz's copies (copy()).
     * Every "jobs created" figure reads it.
     *
     * @param  Collection<int, object|array>  $jobs  rows with their tags, status and total
     * @return Collection<int, object|array>
     */
    public static function created(Collection $jobs): Collection
    {
        $skip = self::tags('reports.tags_not_created');

        return $jobs->reject(fn ($job) => self::tagged(data_get($job, 'tags') ?? [], $skip) || self::copy($job))->values();
    }

    /**
     * The names on a Workiz job's Team (its payload's Team, JSON or array), as Period credits
     * them; [] for none. The Tech report and the Cancelled tab read it too (desk audit 11-30:
     * EzBizi's own technician links missed Everdoors' techs).
     *
     * @return list<string>
     */
    public static function teamNames(mixed $team): array
    {
        $team = is_string($team) ? json_decode($team, true) : $team;

        return array_values(array_unique(array_filter(array_map(fn ($t) => trim((string) (is_array($t) ? ($t['Name'] ?? '') : '')), (array) $team))));
    }

    /**
     * A job staff made in training (Jose, 2026-11-27): Workiz's tag "Training",
     * in any case. Out of every performance and scoring number, with its calls
     * (CallReconciliation::withoutTraining).
     */
    public static function training(mixed $job): bool
    {
        return self::tagged(data_get($job, 'tags') ?? [], ['Training' => 'training']);
    }

    /** A tag as a person reads it, letters and digits only: "Paid – Estimated" with any dot in front is "paidestimated". */
    public static function tagKey(string $tag): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($tag));
    }

    /** @return array<string, string> a list's tags as written => as matched */
    public static function tags(string $list): array
    {
        return collect(app(BusinessLists::class)->rows($list))
            ->mapWithKeys(fn (array $row) => [(string) ($row['value']['tag'] ?? $row['key']) => self::tagKey((string) ($row['value']['tag'] ?? $row['key']))])
            ->all();
    }

    /** @param  array<string, string>  $tags  from tags() */
    public static function tagged(mixed $jobTags, array $tags): bool
    {
        $have = array_map(fn ($t) => self::tagKey((string) $t), (array) (is_string($jobTags) ? json_decode($jobTags, true) : $jobTags));

        return array_intersect(array_values($tags), $have) !== [];
    }
}
