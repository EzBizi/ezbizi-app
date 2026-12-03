<?php

namespace App\Support\Reports;

use App\Models\Franchise;
use App\Support\Settings\Lists\BusinessLists;
use App\Support\Settings\Lists\ListRegistry;
use App\Support\Settings\SettingsResolver;
use App\Support\Tenancy\TenantContext;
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
 *               sold_at (when it counts as a sale, null if not yet: soldAt()),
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
                'j.remote_id as ref', 'j.franchise_id', 'j.client_id',
                DB::raw("json_unquote(json_extract(j.payload, '$.SerialId')) as serial"),
                DB::raw("coalesce(nullif(trim(json_unquote(json_extract(ec.payload, '$.company_name'))), ''), j.job_source) as job_source"),
                'j.service_area', 'j.status', 'j.sub_status', 'j.booked_at',
                DB::raw('coalesce(j.closed_at, j.last_status_update) as closed_at'),
                DB::raw(self::soldAt($branchId).' as sold_at'),
                DB::raw("cast(coalesce(json_unquote(json_extract(j.payload, '$.JobTotalPrice')), 0) as decimal(12,2)) as total"),
                DB::raw("coalesce(json_extract(j.payload, '$.Team'), json_array()) as team"),
                DB::raw("coalesce(json_extract(j.payload, '$.Tags'), json_array()) as tags"),
            ]);
    }

    /** The moments jobs.sales_definition can tick, in the order Workiz lists them. */
    public const SALE_MOMENTS = ['estimate_approved', 'first_payment', 'done', 'invoiced', 'paid_in_full'];

    /**
     * When a job counts as a sale (Eve, 2026-12-03: Workiz › Sales definition): the first of
     * its company's ticked moments (jobs.sales_definition) the job has reached; null when it
     * has reached none, and always for a Canceled job. Ticked 'done' alone (the default) is
     * exactly closed_at for a Done job, today's rule. Every date is Workiz's own wall clock:
     *   estimate_approved  an estimate of the job marked Approved or Won, at statusUpdatedAt
     *   first_payment      its first payment received, refunds (negative) left out
     *   done               closed_at, while it is Done
     *   invoiced           its first invoice
     *   paid_in_full       the payment that brought what was received to the job's total
     */
    public static function soldAt(string $branchId): string
    {
        $paid = fn (string $a) => "{$a}.franchise_id = j.franchise_id and {$a}.type = 'payment' and {$a}.job_remote_id = j.v2_id"
            ." and ({$a}.status is null or {$a}.status = 'succeeded')";
        $total = "cast(coalesce(json_unquote(json_extract(j.payload, '$.JobTotalPrice')), 0) as decimal(12,2))";
        $sql = [
            'estimate_approved' => "(select min(coalesce(cast(json_unquote(json_extract(e.payload, '$.statusUpdatedAt')) as datetime), e.starts_at))"
                ." from workiz_records e where e.franchise_id = j.franchise_id and e.type = 'estimate'"
                ." and e.job_remote_id = j.v2_id and e.status in ('Approved', 'Won'))",
            'first_payment' => "(select min(p.starts_at) from workiz_records p where {$paid('p')} and p.amount > 0)",
            'done' => "case when j.status = 'Done' then coalesce(j.closed_at, j.last_status_update) end",
            'invoiced' => "(select min(i.starts_at) from workiz_records i where i.franchise_id = j.franchise_id and i.type = 'invoice' and i.job_remote_id = j.v2_id)",
            'paid_in_full' => "(select min(p.starts_at) from workiz_records p where {$paid('p')} and {$total} > 0"
                ." and (select sum(q.amount) from workiz_records q where {$paid('q')} and q.starts_at <= p.starts_at) >= {$total})",
        ];
        $parts = array_map(fn (string $moment) => $sql[$moment], self::saleMoments($branchId));
        $first = count($parts) === 1 ? $parts[0]
            : 'nullif(least('.implode(', ', array_map(fn (string $part) => "coalesce({$part}, '9999-12-31')", $parts))."), '9999-12-31')";

        return "(case when j.status = 'Canceled' then null else {$first} end)";
    }

    /**
     * A branch's ticked moments: its company's jobs.sales_definition, never empty (then 'done').
     * Read each time, not remembered: queue workers send the scheduled reports for days.
     *
     * @return list<string>
     */
    public static function saleMoments(string $branchId): array
    {
        // Reports run inside and outside a tenant (scheduled texts, PDFs); this reads one branch's chain.
        $ticked = app(TenantContext::class)->runWithoutTenant(function () use ($branchId) {
            $branch = Franchise::query()->withoutGlobalScopes()->find($branchId);

            return $branch === null ? [] : (array) app(SettingsResolver::class)->get('jobs.sales_definition', $branch);
        });
        $moments = array_values(array_intersect(self::SALE_MOMENTS, $ticked));

        return $moments === [] ? ['done'] : $moments;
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

    /** A row with its status and total that looks like such a copy; copies() asks for the job it copies. A row without its total is not. */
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
            'copy' => '$0, status "'.self::COPY_STATUS.'", and the same client has another job in the company: the copy Workiz '
                .'makes of a job when it is finished. The job it copies is counted.',
        ];
    }

    /**
     * Which of these jobs are Workiz's copies: copy(), and the same client has another job in the
     * company that is not one. Without that other job it is a job of its own (12-01: all 223 of
     * EverDoors' November $0 "done pending approval" jobs were Free Estimates with no other job;
     * 1,519 of A-1's 1,531 had one). Rows carry franchise_id and client_id.
     *
     * @param  Collection<int, object|array>  $jobs
     * @return \Closure(object|array): bool
     */
    public static function copies(Collection $jobs): \Closure
    {
        $maybe = $jobs->filter(fn ($job) => self::copy($job));
        if ($maybe->isEmpty()) {
            return fn () => false;
        }
        foreach (['franchise_id', 'client_id'] as $column) {
            if ($maybe->contains(fn ($job) => ! (is_array($job) ? array_key_exists($column, $job) : property_exists($job, $column)))) {
                throw new \LogicException("ReportJobs::copies() needs {$column} on each row: a copy is known by the client's other job.");
            }
        }
        $branches = DB::table('franchises')->whereIn('id', $maybe->pluck('franchise_id')->filter()->unique()->all())->pluck('company_id', 'id');
        $place = fn (?string $branch, mixed $company) => (string) ($company ?? $branch);
        $originals = DB::table('workiz_jobs as o')->join('franchises as f', 'f.id', '=', 'o.franchise_id')
            ->where(fn ($w) => $w->whereIn('f.company_id', $branches->filter()->unique()->values()->all())->orWhereIn('o.franchise_id', $branches->keys()->all()))
            ->whereIn('o.client_id', $maybe->pluck('client_id')->filter()->unique()->values()->all())
            ->get(['o.franchise_id', 'f.company_id', 'o.client_id', 'o.status',
                DB::raw("cast(coalesce(json_unquote(json_extract(o.payload, '$.JobTotalPrice')), 0) as decimal(12,2)) as total")])
            ->reject(fn (object $o) => self::copy($o))
            ->mapWithKeys(fn (object $o) => [$place($o->franchise_id, $o->company_id).'|'.$o->client_id => true]);

        return fn ($job) => self::copy($job) && data_get($job, 'client_id') !== null
            && isset($originals[$place(data_get($job, 'franchise_id'), $branches[data_get($job, 'franchise_id')] ?? null).'|'.data_get($job, 'client_id')]);
    }

    /**
     * The jobs that count as created: less those with a tag the business
     * leaves out (Settings › Lists, reports.tags_not_created: "Paid –
     * Estimated", 22% of Nov 2-8's), and less Workiz's copies (copies()).
     * Every "jobs created" figure reads it.
     *
     * @param  Collection<int, object|array>  $jobs  rows with their tags, status, total, franchise_id and client_id
     * @return Collection<int, object|array>
     */
    public static function created(Collection $jobs): Collection
    {
        $skip = self::tags('reports.tags_not_created');
        $copy = self::copies($jobs);

        return $jobs->reject(fn ($job) => self::tagged(data_get($job, 'tags') ?? [], $skip) || $copy($job))->values();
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
