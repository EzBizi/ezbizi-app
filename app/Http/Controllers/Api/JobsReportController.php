<?php

namespace App\Http\Controllers\Api;

use App\Models\Franchise;
use App\Models\Lead;
use App\Support\Jobs\DialedLines;
use App\Support\Notifications\LeadNotificationText;
use App\Support\Reports\ReportJobs;
use App\Support\Reports\ReportView;
use App\Support\Tenancy\TenantContext;
use App\Support\Workiz\WorkizClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/v1/reports/jobs?from&to[&source[]&dialed[]&area&q&offset&limit]
 *
 * Every job created in the dates (Jose, 2026-11-11: "All created Jobs. Filter
 * by Source, Filter by Phone Number Dialed, Filter by Area. extra column with
 * workiz id and ezbizi id"): Workiz's jobs as every report reads them, with
 * the EzBizi job each one is. The number dialed is the line the client called:
 * the Workiz call tied to the job, else the client's last call in before the
 * job was created; Called at is when that call started (Jose, 11-12: "a column
 * of when the number was dialed"), on the same wall clock as Created. Source and
 * Number dialed take several values, and the search reads every column (Jose,
 * 11-12). Filters, count and total cover the whole range; the rows come a page
 * at a time.
 */
class JobsReportController extends Controller
{
    /** How far before a job its client's call can be (a call Friday, booked Monday). */
    private const CALL_DAYS = DialedLines::CALL_DAYS;

    /** A Workiz job with no EzBizi copy this soon after it came in is being copied (1-3 minutes); later it is a stall. */
    private const SYNC_MINUTES = 15;

    public function show(Request $request): JsonResponse
    {
        $q = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            // One value (an older app) or several; 'none' picks the jobs with none.
            'source' => ['nullable', 'max:191'],
            'source.*' => ['string', 'max:191'],
            'dialed' => ['nullable', 'max:191'],
            'dialed.*' => ['string', 'max:32'],
            'area' => ['nullable', 'string', 'max:191'],
            'q' => ['nullable', 'string', 'max:100'],
            'offset' => ['nullable', 'integer', 'min:0'],
            // The left-out jobs, grouped, for the Without duplicates breakdown (Jose 12-01).
            'breakdown' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:5000'],
        ]);
        abort_if(CarbonImmutable::parse($q['from'])->diffInDays(CarbonImmutable::parse($q['to'])) > 92, 422, 'Choose a range of three months or less.');

        $jobs = DB::table('workiz_jobs as j')
            ->where('j.organization_id', app(TenantContext::class)->idOrFail())
            ->whereBetween('j.booked_at', [$q['from'].' 00:00:00', $q['to'].' 23:59:59'])
            ->where(fn ($w) => ReportView::whereInView($w, 'j.franchise_id'))
            ->leftJoin('franchises as f', 'f.id', '=', 'j.franchise_id')
            ->leftJoin('jobs as e', 'e.id', '=', 'j.job_id')
            // The source Workiz's own reports credit: a sub-contracted job's company (ReportJobs::jobs).
            ->leftJoin('workiz_records as ec', fn ($on) => $on->on('ec.franchise_id', '=', 'j.franchise_id')
                ->where('ec.type', 'external_company')
                ->whereRaw("ec.remote_id = concat('EC-', j.external_company_id)"))
            ->orderByDesc('j.booked_at')
            ->get([
                'e.id as ezbizi_id', 'e.number as ezbizi_number', 'j.remote_id as workiz_id', 'j.serial_id as workiz_number', 'j.v2_id', 'j.franchise_id',
                'j.booked_at as created_at', 'j.created_at as mirrored_at', 'f.name as branch', 'f.timezone', 'j.service_area', 'j.job_type', 'j.status', 'j.created_by', 'j.client_id',
                DB::raw("coalesce(nullif(trim(json_unquote(json_extract(ec.payload, '$.company_name'))), ''), j.job_source) as source"),
                DB::raw("trim(concat_ws(' ', json_unquote(json_extract(j.payload, '$.FirstName')), json_unquote(json_extract(j.payload, '$.LastName')))) as client"),
                DB::raw("json_unquote(json_extract(j.payload, '$.Phone')) as phone"),
                DB::raw("json_unquote(json_extract(j.payload, '$.SecondPhone')) as phone2"),
                DB::raw("json_extract(j.payload, '$.Tags') as tags"),
                DB::raw("cast(coalesce(json_unquote(json_extract(j.payload, '$.JobTotalPrice')), 0) as decimal(12,2)) as total"),
            ]);

        $zone = ReportView::zone();
        // Each Workiz account's own clock, which need not be its branch's (IL, TX, MA write Central): one source, WorkizClock.
        $clocks = Franchise::query()->whereIn('id', $jobs->pluck('franchise_id')->unique()->all())->get()
            ->mapWithKeys(fn (Franchise $f) => [$f->getKey() => WorkizClock::zone($f)])->all();
        foreach ($jobs as $j) {
            $j->clock = $clocks[$j->franchise_id] ?? ($j->timezone ?: $zone);
        }
        [$dialed, $read] = $this->dialed($jobs, $q['from']);
        $names = app(DialedLines::class)->names();
        // No call found, but its lead came in online (Jose 11-30): the channel, and when.
        $online = self::online($jobs);
        $web = fn (object $j) => isset($dialed[$j->workiz_id]) ? null : ($online[$j->ezbizi_id] ?? null);
        $syncing = now()->subMinutes(self::SYNC_MINUTES)->toDateTimeString();
        // The two kinds of duplicate "Without duplicates" leaves out: a tag every "jobs created" figure
        // leaves out (Settings › Lists), else Workiz's $0 copy of a finished job.
        $skip = ReportJobs::tags('reports.tags_not_created');
        $copy = ReportJobs::copies($jobs);
        $duplicate = fn (object $j) => ReportJobs::tagged($j->tags ?? [], $skip) ? 'tagged'
            : ($copy($j) ? 'copy' : null);
        $rows = $jobs->map(fn (object $j) => [
            'ezbizi_id' => $j->ezbizi_id,
            'ezbizi_number' => $j->ezbizi_number,
            // Just in from Workiz, its EzBizi job not made yet: "Syncing", not a dash that reads as never.
            'ezbizi_syncing' => $j->ezbizi_id === null && (string) $j->mirrored_at >= $syncing,
            'workiz_id' => $j->workiz_id,
            'workiz_number' => $j->workiz_number === null ? null : (string) $j->workiz_number,
            'created_at' => $j->created_at,
            'client' => $j->client ?: null,
            'phone' => $j->phone ?: null,
            'branch' => $j->branch,
            'service_area' => trim((string) $j->service_area) ?: null,
            'source' => trim((string) $j->source) ?: null,
            'dialed' => $number = $dialed[$j->workiz_id][0] ?? null,
            'online' => $web($j)[0] ?? null,
            'called_at' => $dialed[$j->workiz_id][1] ?? ($web($j)[1] ?? null),
            'dialed_name' => $number === null ? null : ($names[$number] ?? null),
            'job_type' => $j->job_type,
            'status' => $j->status,
            'total' => (float) $j->total,
            'created_by' => $j->created_by,
            'duplicate' => $duplicate($j),
        ]);

        // Each filter's choices are the whole range's; 'none' picks the jobs with none.
        // A job booked online is its own Number dialed choice, 'online'.
        $value = fn (string $key) => fn (array $r) => $key === 'dialed' && $r['dialed'] === null && $r['online'] !== null ? 'online' : ($r[$key] ?? 'none');
        $pick = fn (array $want, string $key) => fn (array $r) => $want === [] || in_array($value($key)($r), $want, true);
        // The search reads every column, as shown (Jose 11-12: "so it gets all columns"), and a phone by its digits.
        $needle = mb_strtolower(trim((string) ($q['q'] ?? '')));
        $digits = (string) preg_replace('/\D/', '', $needle);
        $date = fn (?string $at) => $at === null ? null : date('n/j/Y', (int) strtotime($at));
        $found = fn (array $r) => $needle === ''
            || str_contains(mb_strtolower(implode(' ', [$r['ezbizi_number'], $r['workiz_id'], $r['workiz_number'], $r['client'], $r['phone'],
                $r['branch'], $r['service_area'], $r['source'], $r['dialed'], $r['dialed_name'], $r['online'] === null ? null : 'Booked online '.$r['online'], $r['job_type'], $r['status'], $r['created_by'],
                $r['created_at'], $date($r['created_at']), $r['called_at'], $date($r['called_at']), number_format($r['total'], 2, '.', ''), number_format($r['total'], 2)])), $needle)
            || (strlen($digits) >= 3 && (str_contains((string) preg_replace('/\D/', '', (string) $r['phone']), $digits)
                || str_contains((string) preg_replace('/\D/', '', (string) $r['dialed']), $digits)));
        $shown = $rows->filter($pick((array) ($q['source'] ?? []), 'source'))->filter($pick((array) ($q['dialed'] ?? []), 'dialed'))
            ->filter($pick((array) ($q['area'] ?? []), 'service_area'))->filter($found)->values();
        $counted = fn (string $key) => $rows->countBy($value($key))->sortDesc()
            ->map(fn (int $n, string $value) => ['value' => $value, 'count' => $n])->values();

        return response()->json(['data' => [
            'rows' => $shown->slice((int) ($q['offset'] ?? 0), (int) ($q['limit'] ?? 200))->values(),
            'count' => $shown->count(),
            'unique' => $shown->whereNull('duplicate')->count(),
            // Per company, Settings (Jose 12-01): false hides the Without duplicates box.
            'show_unique' => ReportView::showUnique(),
            'duplicates' => ['tagged' => $shown->where('duplicate', 'tagged')->count(), 'copies' => $shown->where('duplicate', 'copy')->count()],
            'total' => round($shown->sum('total'), 2),
            // A cancelled job's total counted in a gross misleads (Jose 11-30): the same, without them.
            'total_not_canceled' => round($shown->reject(fn (array $r) => $r['status'] === 'Canceled')->sum('total'), 2),
            'sources' => $counted('source'),
            'areas' => $counted('service_area'),
            'dialed' => $counted('dialed')->map(fn (array $d) => $d + ['name' => $d['value'] === 'online' ? 'Booked online' : ($names[$d['value']] ?? null)]),
            // False when the phone system could not be read: no number is then "none".
            'calls_read' => $read,
        ] + ($request->boolean('breakdown') ? ['breakdown' => [
            'rule' => ReportJobs::rule(),
            'groups' => self::groups($shown->whereNotNull('duplicate'), $jobs->keyBy('workiz_id')),
        ]] : [])]);
    }

    /**
     * How Without duplicates was counted (Jose 12-01: "show how this number is calculated"): each
     * left-out job in a group, a copy beside the job it copies (kept: the same client's job in the
     * company, not a copy, ending nearest when the copy was made), a tagged job alone.
     *
     * @param  Collection<int, array>  $dropped  rows whose duplicate is set
     * @param  Collection<string, object>  $jobs  every job in the dates by Workiz id
     * @return list<array{kind: string, jobs: list<array>}>
     */
    private static function groups(Collection $dropped, Collection $jobs): array
    {
        $copies = $dropped->where('duplicate', 'copy')->map(fn (array $r) => $jobs[$r['workiz_id']]);
        $others = $copies->isEmpty() ? collect() : DB::table('workiz_jobs as o')
            ->where('o.organization_id', app(TenantContext::class)->idOrFail())
            ->whereIn('f.company_id', DB::table('franchises')->whereIn('id', $copies->pluck('franchise_id')->unique()->all())->whereNotNull('company_id')->pluck('company_id')->all())
            ->whereIn('o.client_id', $copies->pluck('client_id')->filter()->unique()->all())
            ->join('franchises as f', 'f.id', '=', 'o.franchise_id')
            ->leftJoin('jobs as e', 'e.id', '=', 'o.job_id')
            ->get(['e.id as ezbizi_id', 'e.number as ezbizi_number', 'o.remote_id as workiz_id', 'o.serial_id as workiz_number', 'o.booked_at as created_at',
                'o.franchise_id', 'f.company_id', 'o.client_id', 'o.status',
                DB::raw("trim(concat_ws(' ', json_unquote(json_extract(o.payload, '$.FirstName')), json_unquote(json_extract(o.payload, '$.LastName')))) as client"),
                DB::raw("json_unquote(json_extract(o.payload, '$.Phone')) as phone"),
                DB::raw("json_unquote(json_extract(o.payload, '$.JobEndDateTime')) as ends"),
                DB::raw("cast(coalesce(json_unquote(json_extract(o.payload, '$.JobTotalPrice')), 0) as decimal(12,2)) as total")])
            ->reject(fn (object $o) => ReportJobs::copy($o));
        $job = fn (array|object $j, bool $kept) => [
            'ezbizi_id' => data_get($j, 'ezbizi_id'), 'ezbizi_number' => data_get($j, 'ezbizi_number'),
            'workiz_id' => data_get($j, 'workiz_id'), 'workiz_number' => data_get($j, 'workiz_number') === null ? null : (string) data_get($j, 'workiz_number'),
            'client' => data_get($j, 'client') ?: null, 'phone' => data_get($j, 'phone') ?: null, 'created_at' => data_get($j, 'created_at'),
            'status' => data_get($j, 'status'), 'total' => (float) data_get($j, 'total'), 'kept' => $kept,
        ];
        $company = DB::table('franchises')->whereIn('id', $jobs->pluck('franchise_id')->unique()->all())->pluck('company_id', 'id');
        $groups = [];
        foreach ($dropped as $row) {
            $copy = $row['duplicate'] === 'copy' ? $jobs[$row['workiz_id']] : null;
            $made = strtotime((string) $row['created_at']);
            $original = $copy === null ? null : $others
                ->filter(fn (object $o) => $o->company_id === ($company[$copy->franchise_id] ?? null) && (string) $o->client_id === (string) $copy->client_id)
                ->sortBy(fn (object $o) => abs($made - strtotime((string) ($o->ends ?: $o->created_at))))->first();
            $key = $original === null ? 'alone:'.$row['workiz_id'] : 'of:'.$original->workiz_id;
            $groups[$key] ??= ['kind' => $row['duplicate'], 'jobs' => $original === null ? [] : [$job($original, true)]];
            $groups[$key]['jobs'][] = $job($row, false);
        }

        return array_values($groups);
    }

    /**
     * Workiz job id => [the number the client dialed, when (the job's wall clock)], and whether the call log could be read.
     *
     * @param  Collection<int, object>  $jobs
     * @return array{0: array<string, array{0: string, 1: ?string}>, 1: bool}
     */
    private function dialed(Collection $jobs, string $from): array
    {
        return app(DialedLines::class)->forJobs($jobs, CarbonImmutable::parse($from, ReportView::zone()), ReportView::zone());
    }

    /**
     * EzBizi job id => [the online channel its first online lead came from, when (the job's
     * Workiz clock)]. Only a lead that came in online counts; no call found is not "online".
     *
     * @param  Collection<int, object>  $jobs
     * @return array<string, array{0: string, 1: string}>
     */
    private static function online(Collection $jobs): array
    {
        $clocks = $jobs->whereNotNull('ezbizi_id')->pluck('clock', 'ezbizi_id');
        $out = [];
        foreach (DB::table('leads')->whereIn('job_id', $clocks->keys()->all())->where('is_test', false)->orderBy('received_at')
            ->get(['job_id', 'source', 'lead_type', 'received_at']) as $lead) {
            if (! isset($out[$lead->job_id]) && ($channel = self::channel((string) $lead->source, $lead->lead_type)) !== null) {
                // received_at is UTC; shown on the job's own clock, as Called at is.
                $out[$lead->job_id] = [$channel, CarbonImmutable::parse($lead->received_at, 'UTC')->setTimezone($clocks[$lead->job_id])->format('Y-m-d H:i:s')];
            }
        }

        return $out;
    }

    /** The online channel a lead came from, or null for a call, a text or anything else. */
    private static function channel(string $source, ?string $type): ?string
    {
        return match (true) {
            $source === Lead::SOURCE_WEBSITE_BOOKING => 'website booking',
            $source === Lead::SOURCE_WEBSITE_FORM => 'website form',
            $source === Lead::SOURCE_WEBSITE_CHAT => 'website chat',
            $source === Lead::SOURCE_THUMBTACK => 'Thumbtack',
            $source === Lead::SOURCE_LOCAL_SERVICES && $type === LeadNotificationText::LSA_BOOKING => 'Local Services booking',
            in_array($source, [Lead::SOURCE_FACEBOOK, Lead::SOURCE_INSTAGRAM], true) && $type === LeadNotificationText::META_FORM => 'Meta form',
            $source === Lead::SOURCE_WORKIZ && $type === LeadNotificationText::WORKIZ_ONLINE => 'Workiz online',
            default => null,
        };
    }

    /** The rule lives in DialedLines; kept here for its callers. */
    public static function lastCallIn(array $log, Collection $jobs, string $zone): array
    {
        return DialedLines::lastCallIn($log, $jobs, $zone);
    }
}
