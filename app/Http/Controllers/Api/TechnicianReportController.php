<?php

namespace App\Http\Controllers\Api;

use App\Models\Franchise;
use App\Support\Reports\Experimental\RingCentralCallLog;
use App\Support\Reports\ReportJobs;
use App\Support\Reports\ReportView;
use App\Support\Settings\Lists\BusinessLists;
use App\Support\Tenancy\TenantContext;
use App\Support\Workiz\WorkizClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/v1/reports/tech-checks?from&to[&tech&check]   (AI checks)
 * GET /api/v1/reports/technicians?from&to                (Tech report)
 *
 * Shoval, 2026-11-18: "AI to recognize techs not calling with eta in time,
 * closing on time, not making inspection reports, not enough photos" and
 * "Tech report and account (complaints and every issue automated)". Rules,
 * not a model (Grok, 11-20: the checks are rules; photo judging is not worth
 * it). Over the jobs done that were scheduled in the dates, per technician
 * (a job with two is on both rows):
 *  - eta: no call out to the client from N hours before the start to M hours
 *    after it, the arrival window (Jose 12-01: techs call in the window, not
 *    before it) (Workiz's and RingCentral's calls; EzBizi's texts) — derived, a call from a personal phone is not seen,
 *    and a branch with no Workiz calls read in the dates is not checked;
 *  - close: closed more than N hours after the start (Workiz rewrites the
 *    scheduled end to the close, so the start is the measure);
 *  - inspection: a job of a type the business says needs an inspection
 *    report with none submitted (no types listed: not checked);
 *  - photos: fewer photos than the business's minimum (Workiz's attachments
 *    and EzBizi's own; a Workiz copy with no file list read yet is not checked).
 * The hours and counts are Settings › Lists › Technician check rules; the
 * types, Settings › Lists › Job types that need an inspection report.
 * The Tech report adds, per technician: revenue, complaints raised about
 * their jobs, and redo jobs (types in Settings › Lists › Redo job types).
 * With tech and check, the jobs behind one cell instead.
 */
class TechnicianReportController extends Controller
{
    public const RULES = 'reports.tech_check_rules';

    public const INSPECTION_TYPES = 'reports.inspection_job_types';

    public const REDO_TYPES = 'reports.redo_job_types';

    public const CHECKS = ['eta', 'close', 'inspection', 'photos'];

    public function show(Request $request, BusinessLists $lists, string $kind): JsonResponse
    {
        $q = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'tech' => ['nullable', 'string', 'max:191'],
            'check' => ['nullable', 'string', 'in:'.implode(',', self::CHECKS)],
        ]);
        abort_if(CarbonImmutable::parse($q['from'])->diffInDays(CarbonImmutable::parse($q['to'])) > 92, 422, 'Choose a range of three months or less.');
        $org = app(TenantContext::class)->idOrFail();
        $rule = fn (string $key, float $default) => (float) (collect($lists->rows(self::RULES))
            ->filter(fn (array $r) => ($r['value']['rule'] ?? $r['key']) === $key)->last()['value']['value'] ?? $default);
        [$etaHours, $etaAfter, $closeHours, $minPhotos] = [$rule('eta_hours', 3), $rule('eta_after_hours', 3), $rule('close_hours', 12), (int) $rule('min_photos', 3)];
        $types = fn (string $list) => collect($lists->rows($list))->map(fn (array $r) => mb_strtolower(trim((string) ($r['value']['type'] ?? $r['key']))))->filter()->values()->all();
        $inspectionTypes = $types(self::INSPECTION_TYPES);

        $jobs = $this->jobs($org, $q['from'], $q['to']);
        [$ahead, $phonesRead] = $this->contactsOut($org, $jobs);
        // A branch none of whose calls are read (Everdoors · CT, 11-20: no Workiz calls ever) cannot be checked
        // for calling ahead; every branch can when the phone system was read for every day.
        $calling = DB::table('workiz_calls')->where('organization_id', $org)->where('direction', 'outgoing')
            ->whereBetween('called_at', [CarbonImmutable::parse($q['from'])->subDay()->toDateString(), CarbonImmutable::parse($q['to'])->addDays(2)->toDateString()])
            ->distinct()->pluck('franchise_id')->flip();
        if ($phonesRead) {
            $calling = $jobs->pluck('franchise_id')->unique()->flip();
        }
        foreach ($jobs as $j) {
            $start = $j->start === null ? null : CarbonImmutable::parse($j->start, $j->zone)->utc();
            $from = $start?->subMinutes((int) round($etaHours * 60))->toDateTimeString();
            $until = $start?->addMinutes((int) round($etaAfter * 60))->toDateTimeString();
            $j->unchecked = array_keys(array_filter(['eta' => ! isset($calling[$j->franchise_id]), 'inspection' => $inspectionTypes === [], 'photos' => $j->photos === null]));
            $j->misses = array_keys(array_filter([
                'eta' => isset($calling[$j->franchise_id]) && $start !== null && $j->phone !== null
                    && ! collect($ahead[$j->phone] ?? [])->contains(fn (string $at) => $at >= $from && $at <= $until),
                'close' => $start !== null && $j->closed_at !== null
                    && CarbonImmutable::parse($j->closed_at, $j->zone)->utc()->greaterThan($start->addMinutes((int) round($closeHours * 60))),
                'inspection' => $inspectionTypes !== [] && in_array(mb_strtolower(trim((string) $j->job_type)), $inspectionTypes, true) && ! $j->inspected,
                'photos' => $j->photos !== null && $j->photos < $minPhotos,
            ]));
        }

        if (isset($q['tech'], $q['check'])) {
            return response()->json(['data' => ['rows' => $jobs->filter(fn (object $j) => in_array($q['tech'], $j->techs ?: ['none'], true)
                && in_array($q['check'], $j->misses, true))->map(fn (object $j) => $this->jobRow($j))->values()]]);
        }

        $complaints = $kind === 'report' ? $this->complaints($org, $jobs) : [];
        $redo = $types(self::REDO_TYPES);
        $byTech = [];
        foreach ($jobs as $j) {
            foreach ($j->techs ?: ['none'] as $tech) {
                $byTech[$tech][] = $j;
            }
        }
        $rows = collect($byTech)->map(function (array $mine, string $tech) use ($kind, $complaints, $redo) {
            $mine = collect($mine);
            $miss = fn (string $check) => $mine->filter(fn (object $j) => in_array($check, $j->misses, true))->count();
            $row = ['tech' => $tech === 'none' ? null : $tech, 'jobs' => $mine->count()];
            foreach (self::CHECKS as $check) {
                // None of their jobs could be checked: not checked, rather than none missed.
                $row[$check.'_missed'] = $mine->every(fn (object $j) => in_array($check, $j->unchecked, true)) ? null : $miss($check);
            }
            if ($kind === 'report') {
                $row += [
                    // A job two technicians share is split between them, as Period splits it.
                    'revenue_minor' => (int) round($mine->sum(fn (object $j) => $j->total_minor / max(1, count($j->techs)))),
                    'complaints' => $mine->sum(fn (object $j) => $complaints[$j->id] ?? 0),
                    'redo' => $redo === [] ? null : $mine->filter(fn (object $j) => in_array(mb_strtolower(trim((string) $j->job_type)), $redo, true))->count(),
                ];
            }

            return $row;
        })->sortByDesc('jobs')->values();

        return response()->json(['data' => [
            'rows' => $rows,
            'rules' => ['eta_hours' => $etaHours, 'eta_after_hours' => $etaAfter, 'close_hours' => $closeHours, 'min_photos' => $minPhotos, 'inspection_types' => $inspectionTypes],
            'jobs' => $jobs->count(),
        ]]);
    }

    /**
     * Done jobs scheduled in the dates: EzBizi's own, with the Workiz copy's
     * start, close, phone and photos where there is one.
     *
     * @return Collection<int, object>
     */
    private function jobs(string $org, string $from, string $to): Collection
    {
        $zone = ReportView::zone();
        $jobs = DB::table('jobs as j')->where('j.organization_id', $org)->whereNull('j.deleted_at')
            ->where(fn ($w) => ReportView::whereInView($w, 'j.franchise_id'))
            ->whereIn(DB::raw('lower(trim(j.status))'), ['done', 'completed'])
            ->leftJoin('workiz_jobs as w', 'w.job_id', '=', 'j.id')->leftJoin('customers as c', 'c.id', '=', 'j.customer_id')
            ->whereBetween(DB::raw('coalesce(w.scheduled_for, j.scheduled_for)'), [CarbonImmutable::parse($from)->subDay()->toDateString(), CarbonImmutable::parse($to)->addDays(2)->toDateString()])
            ->get(['j.id', 'j.number', 'j.franchise_id', 'j.job_type', 'j.amount_minor', 'j.scheduled_for as native_start', 'w.scheduled_for as workiz_start', 'w.closed_at',
                'w.serial_id', 'c.name as client', DB::raw("coalesce(json_unquote(json_extract(w.payload, '$.Phone')), c.phone) as phone"),
                'w.remote_id as workiz_remote', DB::raw("json_length(json_extract(w.payload, '$.Attachments')) as workiz_photos"),
                DB::raw("cast(coalesce(json_unquote(json_extract(w.payload, '$.JobTotalPrice')), 0) as decimal(12,2)) as workiz_total"),
                DB::raw("json_extract(w.payload, '$.Team') as team")]);
        $ids = $jobs->pluck('id')->all();
        $techs = DB::table('job_technicians as jt')->join('scheduling_technicians as t', 't.id', '=', 'jt.technician_id')->whereIn('jt.job_id', $ids)
            ->get(['jt.job_id', 't.name'])->groupBy('job_id')->map(fn ($r) => $r->pluck('name')->unique()->values()->all());
        $photos = DB::table('attachments')->where('attachable_type', 'jobs')->whereIn('attachable_id', $ids)->groupBy('attachable_id')
            ->selectRaw('attachable_id, count(*) n')->pluck('n', 'attachable_id');
        $inspected = DB::table('inspection_reports')->whereIn('job_id', $ids)->whereNotNull('submitted_at')->pluck('job_id')->flip();
        $zones = Franchise::query()->withoutGlobalScopes()->whereIn('id', $jobs->pluck('franchise_id')->unique()->filter()->all())->get()
            ->mapWithKeys(fn (Franchise $f) => [$f->getKey() => WorkizClock::zone($f)]);

        return $jobs->map(function (object $j) use ($techs, $photos, $inspected, $zones, $zone) {
            // Workiz's times are its account's wall clock; EzBizi's are UTC.
            $j->workiz_zone = $zones[$j->franchise_id] ?? 'America/New_York';
            $j->zone = $j->workiz_start !== null ? $j->workiz_zone : 'UTC';
            $j->start = $j->workiz_start ?? $j->native_start;
            $j->day = $j->start === null ? null : CarbonImmutable::parse($j->start, $j->zone)->setTimezone($zone)->toDateString();
            // Workiz's Team, as Period reads it; EzBizi's own links for a job with no Workiz copy.
            $j->techs = ReportJobs::teamNames($j->team) ?: ($techs[$j->id] ?? []);
            // Only Workiz's single read carries a job's files; a copy that only
            // a list read touched has no Attachments: its photos are unknown, not none.
            $j->photos = $j->workiz_remote !== null && $j->workiz_photos === null ? null : (int) $j->workiz_photos + (int) ($photos[$j->id] ?? 0);
            $j->inspected = isset($inspected[$j->id]);
            $j->total_minor = $j->workiz_start !== null ? (int) round(((float) $j->workiz_total) * 100) : (int) $j->amount_minor;
            $j->phone = strlen($d = substr((string) preg_replace('/\D/', '', (string) $j->phone), -10)) === 10 ? $d : null;
            $j->misses = $j->unchecked = [];

            return $j;
        })->filter(fn (object $j) => $j->day !== null && $j->day >= $from && $j->day <= $to)->values();
    }

    /**
     * Phone (last ten digits) => when each call or text went out to it (UTC), around the jobs' days:
     * Workiz's calls (its account's wall clock), EzBizi's texts and RingCentral's calls; and whether
     * RingCentral was read for every one of those days.
     *
     * @param  Collection<int, object>  $jobs
     * @return array{0: array<string, list<string>>, 1: bool}
     */
    private function contactsOut(string $org, Collection $jobs): array
    {
        $phones = $jobs->pluck('phone')->filter()->unique()->values();
        if ($phones->isEmpty()) {
            return [[], false];
        }
        [$first, $last] = [(string) $jobs->min('day'), (string) $jobs->max('day')];
        $range = [CarbonImmutable::parse($first)->subDay()->toDateString(), CarbonImmutable::parse($last)->addDays(2)->toDateString()];
        // A Workiz call is on its branch's Workiz clock, whichever job the branch's last one was.
        $zones = $jobs->pluck('workiz_zone', 'franchise_id')->all();
        $out = [];
        foreach (DB::table('workiz_calls')->where('organization_id', $org)->where('direction', 'outgoing')->whereBetween('called_at', $range)
            ->whereIn(DB::raw('right(to_number, 10)'), $phones)->get(['franchise_id', 'to_number', 'called_at']) as $c) {
            $out[substr((string) preg_replace('/\D/', '', (string) $c->to_number), -10)][] = CarbonImmutable::parse($c->called_at, $zones[$c->franchise_id] ?? 'America/New_York')->utc()->toDateTimeString();
        }
        foreach (DB::table('phone_messages')->where('organization_id', $org)->where('direction', 'outbound')->whereBetween('created_at', $range)
            ->whereIn(DB::raw('right(to_e164, 10)'), $phones)->get(['to_e164', 'created_at']) as $m) {
            $out[substr((string) preg_replace('/\D/', '', (string) $m->to_e164), -10)][] = (string) $m->created_at;
        }
        // RingCentral's calls out, from any line of any account (desk re-audit 12-01).
        $log = app(RingCentralCallLog::class);
        $zone = ReportView::zone();
        [$calls, $unread] = $log->configured()
            ? $log->inView(CarbonImmutable::parse($range[0], $zone), CarbonImmutable::parse($range[1], $zone)->endOfDay()->min(CarbonImmutable::now($zone)), true, everyLine: true)
            : [[], ['none']];
        $wanted = $phones->flip();
        foreach ($calls as $c) {
            $to = substr((string) preg_replace('/\D/', '', (string) ($c['to_number'] ?? '')), -10);
            if ($c['direction'] === 'Outbound' && isset($wanted[$to]) && ($c['started_at'] ?? null) !== null) {
                $out[$to][] = CarbonImmutable::parse((string) $c['started_at'])->utc()->toDateTimeString();
            }
        }

        return [$out, $unread === []];
    }

    /**
     * Complaints raised about each job: a call complaint or bad rating whose lead is the job's, or a bad review tied to the job.
     *
     * @param  Collection<int, object>  $jobs
     * @return array<string, int>
     */
    private function complaints(string $org, Collection $jobs): array
    {
        $ids = $jobs->pluck('id')->all();

        return DB::table('complaints as c')->where('c.organization_id', $org)
            ->leftJoin('leads as l', fn ($on) => $on->on('l.id', '=', 'c.source_id')->where('c.source_type', 'lead'))
            ->leftJoin('reviews as r', fn ($on) => $on->on('r.id', '=', 'c.source_id')->where('c.source_type', 'review'))
            ->where(fn ($w) => $w->whereIn('l.job_id', $ids)->orWhereIn('r.job_id', $ids))
            ->selectRaw('coalesce(l.job_id, r.job_id) as job_id, count(*) as n')->groupBy(DB::raw('coalesce(l.job_id, r.job_id)'))
            ->pluck('n', 'job_id')->map(fn ($n) => (int) $n)->all();
    }

    private function jobRow(object $j): array
    {
        return ['job_id' => $j->id, 'number' => $j->number, 'workiz_number' => $j->serial_id === null ? null : (string) $j->serial_id,
            'start' => $j->start, 'closed_at' => $j->closed_at, 'client' => $j->client, 'job_type' => $j->job_type, 'photos' => $j->photos,
            'techs' => $j->techs, 'misses' => $j->misses];
    }
}
