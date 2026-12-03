<?php

namespace App\Support\Reports\Texts;

use App\Models\Franchise;
use App\Models\Organization;
use App\Support\Files\HardenedPdf;
use App\Support\Reports\Airtable\AirtablePnl;
use App\Support\Reports\Airtable\ReportSources;
use App\Support\Reports\LocationOrder;
use App\Support\Reports\MarketingReport;
use App\Support\Reports\ReportJobs;
use App\Support\Settings\OrgTimezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The weekly and monthly PDF, per branch and consolidated, for any
 * organization: ad sources (created and closed, with Workiz's profit), field
 * performance with deposits, open deposits, repair teams, refunds and
 * disputes, Google reviews by technician, the profit and loss, when Workiz was
 * last read; on the consolidated one technician sales across companies, what
 * lost money, HQ office expenses and the office cost per job. The Airtable
 * parts come from the tables the organization mapped in Financials → Settings
 * (ReportSources); colours from its goals (ReportGoals). Not here yet: LSA by
 * location, monthly bills.
 *
 * Workiz stamps are the account's own clock, compared as wall-clock text.
 * The Meta session sends it, after the approver approves.
 */
final class PeriodReport
{
    /**
     * A draft's corrections (ReportChanges): exclude_jobs (job numbers),
     * company_order (branch ids), goals (branch id or '' => key => value).
     *
     * @var array<string, mixed>
     */
    private array $options = [];

    public function __construct(private readonly AirtablePnl $pnl) {}

    /** The same report with a draft's corrections applied. */
    public function withOptions(array $options): self
    {
        $copy = clone $this;
        $copy->options = $options;

        return $copy;
    }

    /** One branch's report, as PDF bytes. $from and $to are Y-m-d, inclusive. */
    public function forFranchise(Franchise $branch, string $from, string $to): string
    {
        return HardenedPdf::render($this->html($branch, $from, $to), 'letter');
    }

    /** The page the PDF is printed from. */
    public function html(Franchise $branch, string $from, string $to): string
    {
        return $this->page($this->title(BranchName::of($branch), $from, $to), $this->branch($branch, $from, $to));
    }

    /**
     * The period as people read it on WhatsApp, sent before its file (Jose,
     * 2026-11-10: the text with the data, then the PDF): each branch's jobs
     * created, done and canceled and its done sales, in the location order,
     * and the total.
     *
     * @param  iterable<Franchise>  $branches
     */
    public function summaryText(string $title, iterable $branches, string $from, string $to): string
    {
        $money = fn (float $v) => ($v < 0 ? '-$' : '$').number_format(abs($v), 2);
        $lines = ["\u{1F4CA} *{$title}*", '_'.CarbonImmutable::parse($from)->format('M j').' – '.CarbonImmutable::parse($to)->format('M j, Y').'_', ''];
        $all = ['created' => 0, 'done' => 0, 'canceled' => 0, 'gross' => 0.0];
        foreach (LocationOrder::sort(collect($branches)) as $branch) {
            $f = $this->figures($branch, $from, $to);
            $n = ['created' => array_sum(array_column($f['created'], 'all')), 'done' => array_sum(array_column($f['closed'], 'done')),
                'canceled' => array_sum(array_column($f['closed'], 'canceled')), 'gross' => (float) array_sum(array_column($f['closed'], 'gross'))];
            if ($n['created'] + $n['done'] + $n['canceled'] === 0 && $n['gross'] == 0) {
                continue;
            }
            $lines[] = '• *'.BranchName::of($branch).'*: '.$n['created'].' created · '.$n['done'].' done · '.$n['canceled'].' canceled · '.$money($n['gross']).' sales';
            foreach ($n as $k => $v) {
                $all[$k] += $v;
            }
        }
        $lines[] = '';
        $lines[] = '*TOTAL: '.$all['created'].' created · '.$all['done'].' done · '.$all['canceled'].' canceled · '.$money($all['gross']).' sales*';

        return implode("\n", $lines);
    }

    /**
     * Every branch with Workiz jobs, after a company summary. $only: a rule's branches.
     *
     * @param  list<string>|null  $only
     */
    public function consolidated(Organization $organization, string $from, string $to, ?array $only = null): string
    {
        return HardenedPdf::render($this->consolidatedHtml($organization, $from, $to, $only), 'letter');
    }

    /** The page the consolidated PDF is printed from. @param  list<string>|null  $only */
    public function consolidatedHtml(Organization $organization, string $from, string $to, ?array $only = null): string
    {
        $branches = Franchise::query()->withoutGlobalScopes()
            ->where('organization_id', $organization->getKey())
            ->switchedOn()
            ->whereIn('id', ReportJobs::branchesWithJobs((string) $organization->getKey()))
            ->when($only !== null, fn ($q) => $q->whereIn('id', $only))
            ->orderBy('name')
            ->get();
        $branches = LocationOrder::sort($branches);

        // A draft's company order; any branch it does not name keeps its place after.
        if (($order = $this->options['company_order'] ?? []) !== []) {
            $branches = $branches->sortBy(fn ($b) => [array_search($b->getKey(), $order, true) === false ? PHP_INT_MAX : array_search($b->getKey(), $order, true), $b->name])->values();
        }

        $summary = [];
        $sales = [];
        $losing = [];
        $unjudged = [];
        $created = 0;
        $word = 'Done';
        $body = '';
        // Four weeks to the end date, for the office cost per job (A1 Leads' last-4-weeks average).
        $four = [CarbonImmutable::parse($to)->subDays(27)->toDateString().' 00:00:00', $to.' 23:59:59'];

        foreach ($branches as $branch) {
            $f = $this->figures($branch, $from, $to);
            $word = $f['sold_word'] === 'Sold' ? 'Sold' : $word;
            $pnl = $this->profitAndLoss($branch, $from, $to);
            $created += ReportJobs::created(ReportJobs::jobs((string) $branch->getKey())->whereBetween('j.booked_at', $four)->get())->count();

            // Technician sales across companies, ranked inside each (A1 Leads 8cccaa25, e18675d1).
            foreach (array_values(array_filter($f['techs'], fn ($t) => $t['done'] > 0)) as $i => $t) {
                $sales[] = [$i === 0 ? BranchName::of($branch) : '', $t['name'], (string) $t['done'], self::money($t['gross']),
                    ($t['profit'] ?? null) === null ? '—' : self::money($t['profit']), self::money($t['gross'] / $t['done'])];
            }

            [$lost, $unknown] = self::losing(app(MarketingReport::class)->forBranch($branch, $from, $to));
            $losing = [...$losing, ...$lost];
            $unjudged = [...$unjudged, ...$unknown];
            $summary[] = [
                BranchName::of($branch),
                (string) array_sum(array_column($f['created'], 'all')),
                (string) array_sum(array_column($f['closed'], 'done')),
                (string) array_sum(array_column($f['closed'], 'canceled')),
                self::money(array_sum(array_column($f['closed'], 'gross'))),
                $f['payments_read'] ? self::money(array_sum(array_column($f['techs'], 'deposits'))) : '—',
                $pnl['income'] === null ? '—' : self::money($pnl['income']),
                $pnl['net'] === null ? '—' : self::money($pnl['net']),
                $pnl['income'] ? self::percent($pnl['net'] / $pnl['income']) : '—',
            ];

            $body .= '<div style="page-break-before:always"><h1>'.e(BranchName::of($branch)).'</h1>'
                .$this->sections($f, $pnl, (string) $branch->getKey(), $from, $to, (string) $branch->organization_id).'</div>';
        }

        $cents = fn (?int $minor) => $minor === null ? '—' : self::money($minor / 100);
        usort($losing, fn ($a, $b) => $a['net_profit_minor'] <=> $b['net_profit_minor']);
        $office = app(AirtableSections::class)->hqExpenseCents((string) $organization->getKey(), substr($four[0], 0, 10), $to);

        $head = '<h2>Company summary</h2>'.self::table(
            ['Company', 'Jobs created', $word, 'Closed as cancelled', 'Gross', 'Deposits', 'P&L income', 'Net', 'Margin'],
            $summary,
        ).'<h2>Technician sales</h2>'.($sales === [] ? '<p class="na">No jobs were done.</p>' : self::table(
            ['Company', 'Technician', $word, 'Gross', 'Profit', 'Avg sale'], $sales,
        ).'<p class="na">Jobs '.($word === 'Done' ? 'done' : 'sold (each company\'s sales definition, Settings › Jobs)').' in the dates; a job worked by two is split between them. Profit: Workiz\'s Sales report.</p>')
            .'<h2>Losing money</h2>'.($losing === [] ? ($unjudged === [] ? '<p class="na">No source with an ad cost made less than it cost.</p>' : '') : self::table(
                ['Company', 'Source', 'Cost', 'Jobs created', $word, 'Gross', 'Profit', 'Net', 'Cost / sales'],
                [...array_map(fn ($m) => [$m['branch'], $m['source'], $cents($m['cost_minor']), (string) $m['jobs_created'], (string) $m['done_jobs'],
                    $cents($m['gross_minor']), $cents($m['profit_minor']).($m['profit_estimated'] ?? false ? ' (est.)' : ''), $cents($m['net_profit_minor']),
                    $m['gross_minor'] ? self::percent(($m['cost_minor'] ?? 0) / $m['gross_minor']) : '—'], $losing),
                    ['Total', '', $cents(array_sum(array_column($losing, 'cost_minor'))), '', '', '', '', $cents(array_sum(array_column($losing, 'net_profit_minor'))), '']],
            ).'<p class="na">Net = profit less ad cost. Profit is Workiz\'s; (est.): its gross times the branch\'s P&amp;L margin, as Marketing shows it.</p>')
            .($unjudged === [] ? '' : '<p class="na">Unavailable, no profit to set the ad cost against: '.e(implode(', ', $unjudged)).'.</p>')
            .'<h2>HQ office expenses</h2>'.app(AirtableSections::class)->hqExpenses((string) $organization->getKey(), $from, $to)
            .($office === null || $created === 0 ? '' : '<p>Office cost per job created, last 4 weeks: <b>'.e(self::money($office / 100 / $created)).'</b> ('
                .e(self::money($office / 100)).' over '.$created.' jobs, '.e(CarbonImmutable::parse($four[0])->format('M j')).' – '.e(CarbonImmutable::parse($to)->format('M j')).').</p>');

        return $this->page($this->title($organization->name.' Consolidated', $from, $to), $head.$body);
    }

    /**
     * What lost money (A1 Leads' areas losing money): the Marketing rows whose profit is under
     * their ad cost, and those with an ad cost and no profit to set it against, which are not
     * judged, never an all-clear.
     *
     * @param  list<array<string, mixed>>  $rows  MarketingReport rows
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    public static function losing(array $rows): array
    {
        $lost = array_values(array_filter($rows, fn ($m) => ($m['net_profit_minor'] ?? 0) < 0));
        $unknown = array_values(array_map(fn ($m) => $m['branch'].' '.$m['source'],
            array_filter($rows, fn ($m) => ($m['net_profit_minor'] ?? null) === null && ($m['cost_minor'] ?? 0) > 0)));

        return [$lost, $unknown];
    }

    private function branch(Franchise $branch, string $from, string $to): string
    {
        return $this->sections($this->figures($branch, $from, $to), $this->profitAndLoss($branch, $from, $to), (string) $branch->getKey(), $from, $to, (string) $branch->organization_id);
    }

    private function sections(array $f, array $pnl, ?string $branchId = null, string $from = '', string $to = '', string $org = ''): string
    {
        // Red when worse than the company's goal (ReportGoals).
        $goals = ReportGoals::for($org, $branchId, $this->options['goals'] ?? []);
        $cancel = fn ($canceled, $of) => ReportGoals::mark(e(self::share($canceled, $of)), $of > 0 && $goals->bad('cancel_rate', $canceled / $of));
        $avg = fn ($gross, $done) => $done ? ReportGoals::mark(e(self::money($gross / $done)), $goals->bad('avg_sale', $gross / $done)) : '—';
        $sourceRows = fn (array $rows, bool $all) => array_map(fn ($name, $r) => array_merge(
            [e($name)],
            $all ? [(string) $r['all'], (string) $r['done'], (string) $r['open']] : [(string) $r['done']],
            [(string) $r['canceled'], $cancel($r['canceled'], $all ? $r['all'] : $r['done'] + $r['canceled']),
                e(self::money($r['gross'])), $avg($r['gross'], $r['done'])],
        ), array_keys($rows), $rows);

        $airtable = app(AirtableSections::class);
        $word = $f['sold_word'] ?? 'Done';

        // Jose's list, 2026-11-03: "ADD KPI's".
        $created = ['all' => array_sum(array_column($f['created'], 'all')), 'done' => array_sum(array_column($f['created'], 'done'))];
        $done = array_sum(array_column($f['closed'], 'done'));
        $canceled = array_sum(array_column($f['closed'], 'canceled'));
        $gross = array_sum(array_column($f['closed'], 'gross'));
        $kpis = '<h2>Key figures</h2>'.self::table(
            ['Jobs created', 'Close rate', $word, 'Closed as cancelled', 'Canc%', 'Gross', 'Avg sale', 'Deposits', 'Net margin'],
            [[(string) $created['all'], e(self::share($created['done'], $created['all'])), (string) $done, (string) $canceled,
                $cancel($canceled, $done + $canceled), e(self::money($gross)), $avg($gross, $done),
                ($f['payments_read'] ?? true) ? e(self::money(array_sum(array_column($f['techs'], 'deposits')))) : '—',
                $pnl['income'] ? e(self::percent($pnl['net'] / $pnl['income'])) : '—']],
            raw: true,
        ).($word === 'Done'
            ? '<p class="na">Jobs created: booked in the dates, without duplicates. Close rate: of those, the ones now Done. Done, Closed as cancelled, Gross: closed in the dates, whenever booked. Canc%: of the jobs closed in the dates.</p>'
            : '<p class="na">Jobs created: booked in the dates, without duplicates. Close rate: of those, the ones now sold. Sold, Gross: jobs that reached the company\'s sales definition (Settings › Jobs) in the dates, whenever booked, at their total. Closed as cancelled: closed in the dates. Canc%: of the jobs sold or cancelled in the dates.</p>');
        $reasons = $f['reasons'] ?? [];
        $breakdown = '<h2>Cancellation breakdown</h2>'.($reasons === [] ? '<p class="na">No jobs were canceled.</p>' : self::table(
            ['Reason', 'Canceled', 'Share', 'Service area', 'Job #s'],
            array_map(fn ($why, $n) => [e($why), (string) $n, e(self::share($n, $canceled)),
                e(implode(', ', array_map(fn ($area, $jobs) => $area.' ('.count($jobs).')', array_keys($f['cancels'][$why] ?? []), $f['cancels'][$why] ?? []))),
                e(implode(', ', array_merge([], ...array_values($f['cancels'][$why] ?? [])))),
            ], array_keys($reasons), $reasons),
            raw: true,
        ));
        // Workiz's own profit (its Sales report); a dash when a done job is not in it yet.
        $profit = fn (?float $p, int $done) => $p === null ? ['—', '—'] : [e(self::money($p)), $done ? e(self::money($p / $done)) : '—'];
        $deposits = $f['deposits'] ?? [];
        $depositSum = fn ($k) => self::money(array_sum(array_column($deposits, $k)));
        $open = $deposits === [] ? '<p class="na">No money was taken on a job still open.</p>' : self::table(
            ['Technician', 'Jobs', 'Total', 'Collected', 'Remaining'],
            [...array_map(fn ($d) => [$d['name'], (string) $d['jobs'], self::money($d['total']), self::money($d['collected']), self::money($d['remaining'])], $deposits),
                ['Total', '', $depositSum('total'), $depositSum('collected'), $depositSum('remaining')]],
        ).'<p class="na">Jobs not done or canceled that a payment came in for in these dates, at their price and amount due now; a job worked by two is split between them.</p>';
        if (! ($f['payments_read'] ?? true)) {
            // No Workiz payments ever read for the branch (Everdoors, 11-30): unavailable, never $0.
            $open = '<p class="na">Unavailable: no Workiz payments are read for this branch yet, so Deposits show a dash.</p>';
        }

        return $kpis.'<h2>Ad sources - created</h2>'
            .self::table(['Source', 'All', $word, 'Open', 'Canc', 'Canc%', 'Gross', 'Avg sale'], $sourceRows($f['created'], true), raw: true)
            .'<h2>Ad sources - closed</h2>'
            .self::table(['Source', $word, 'Canc', 'Canc%', 'Gross', 'Avg sale', 'Profit', 'Avg profit'],
                array_map(fn ($cells, $r) => [...$cells, ...$profit($r['profit'] ?? null, $r['done'])], $sourceRows($f['closed'], false), array_values($f['closed'])), raw: true)
            .'<p class="na">Profit: Workiz\'s Sales report, per job. A dash: a done job is not in it yet.</p>'
            .$breakdown
            // Jose's list, 2026-11-03: "Add Tech KPI's breakdown".
            .'<h2>Field performance (by tech)</h2>'
            .self::table(['Technician', $word, 'Canc', 'Canc%', 'Tech-caused canc', 'Gross', 'Share of gross', 'Avg sale', 'Profit', 'Deposits'], array_map(fn ($t) => [
                e($t['name']), (string) $t['done'], (string) $t['canceled'],
                $cancel($t['canceled'], $t['done'] + $t['canceled']),
                (string) ($t['tech_canceled'] ?? 0),
                e(self::money($t['gross'])), e($gross > 0 ? self::percent($t['gross'] / $gross) : '—'),
                $avg($t['gross'], $t['done']), $profit($t['profit'], $t['done'])[0], ($f['payments_read'] ?? true) ? e(self::money($t['deposits'])) : '—',
            ], $f['techs']), raw: true)
            .'<h2>Open deposits</h2>'.$open
            .($branchId === null ? '' : '<h2>Repair teams</h2>'.$airtable->repairTeams($org, $branchId, $from, $to, $this->options['goals'] ?? [])
                .'<h2>Refunds, disputes and returned checks</h2>'.$airtable->refunds($org, $branchId, $from, $to))
            .($branchId === null ? '' : $this->reviews($branchId, $from, $to))
            .'<h2>Profit &amp; loss</h2>'.$this->pnlSection($pnl)
            .($branchId === null ? '' : $this->readAt($branchId));
    }

    /**
     * Google reviews posted in the dates, and by who did the job they are about (A1 Leads
     * 8cccaa25): the review's job, else a review link's match counted as Review Links counts it.
     */
    private function reviews(string $branchId, string $from, string $to): string
    {
        $zone = OrgTimezone::of();
        $match = "(select m.job_id from review_link_matches m where m.review_id = v.id and m.status != 'rejected'"
            ." and (m.confidence != 'possible' or m.status = 'confirmed') limit 1)";
        $rows = DB::table('reviews as v')->where('v.franchise_id', $branchId)->whereNull('v.removed_at')->whereBetween('v.rating', [1, 5])
            ->whereBetween('v.reviewed_at', [CarbonImmutable::parse($from, $zone)->startOfDay()->utc(), CarbonImmutable::parse($to, $zone)->endOfDay()->utc()])
            ->leftJoin('jobs as j', 'j.id', '=', DB::raw("coalesce(v.job_id, {$match})"))
            ->leftJoin('users as u', 'u.id', '=', 'j.performed_by_user_id')
            ->get(['v.rating', 'u.name']);
        if ($rows->isEmpty()) {
            return '<h2>Google reviews</h2><p class="na">No Google reviews in these dates.</p>';
        }
        $line = fn (string $name, $group) => [$name, (string) $group->count(), (string) $group->where('rating', '>=', 4)->count(),
            (string) $group->where('rating', '<=', 3)->count(), number_format((float) $group->avg('rating'), 2)];
        $none = 'No technician match';
        $people = $rows->groupBy(fn ($r) => $r->name ?? $none)
            ->sortBy(fn ($g, $name) => [$name === $none, -$g->count(), $name]);

        return '<h2>Google reviews</h2>'.self::table(['', 'Reviews', '4–5 stars', '1–3 stars', 'Average'], [$line('All', $rows)])
            .'<h2>Reviews by technician</h2>'.self::table(['Technician', 'Reviews', '4–5 stars', '1–3 stars', 'Average'],
                $people->map(fn ($g, $name) => $line((string) $name, $g))->values()->all())
            .'<p class="na">A review counts for whoever did its job: the job it was matched to, or the review link that led to it.</p>';
    }

    /** When each Workiz source was last read: a report over an old read is not the whole period (A1 Leads 1aabe104). */
    private function readAt(string $branchId): string
    {
        $zone = OrgTimezone::of();
        $parts = [];
        foreach (['jobs' => 'jobs', 'payments' => 'payments', 'sales' => 'the Sales report (profit)'] as $what => $label) {
            $at = ReportJobs::syncedAt($branchId, $what);
            $parts[] = $label.' '.($at === null ? 'never' : CarbonImmutable::parse($at, 'UTC')->setTimezone($zone)->format('M j, g:i A')
                .(CarbonImmutable::parse($at, 'UTC')->lessThan(now()->subDay()) ? ' (over a day ago)' : ''));
        }

        return '<p class="na">Read from Workiz: '.e(implode('; ', $parts)).'.</p>';
    }

    private function pnlSection(array $pnl): string
    {
        if ($pnl['weeks'] === []) {
            return '<p class="na">Unavailable: '.e($pnl['why']).'</p>';
        }

        $out = '';

        // One week: its categories. A month: one line per week.
        if (! $pnl['monthly']) {
            $week = $pnl['weeks'][0];
            $rows = [];

            // Income first, then the expenses.
            $categories = $week['categories'];
            uksort($categories, fn ($a, $b) => [$a !== 'Income', $a] <=> [$b !== 'Income', $b]);

            foreach ($categories as $name => $c) {
                $rows[] = [$name, $c['total'] === null ? 'not filled in' : self::money($c['total']),
                    $c['total'] !== null && $week['income'] ? self::percent($c['total'] / $week['income']) : '—'];
            }

            $out .= self::table(['Category ('.e($week['week']).')', 'Amount', '% of income'], $rows);
        } else {
            $out .= self::table(['Week', 'Income', 'Expenses', 'Net'], array_map(fn ($w) => [
                $w['week'],
                $w['income'] === null ? '—' : self::money($w['income']),
                $w['costs'] === null ? '—' : self::money($w['costs']),
                $w['net'] === null ? '—' : self::money($w['net']),
            ], $pnl['weeks']));
        }

        $out .= self::table(['Income', 'Total expenses', 'Net balance', 'Profit margin'], [[
            $pnl['income'] === null ? '—' : self::money($pnl['income']),
            $pnl['costs'] === null ? '—' : self::money($pnl['costs']),
            $pnl['net'] === null ? '—' : self::money($pnl['net']),
            $pnl['income'] ? self::percent($pnl['net'] / $pnl['income']) : '—',
        ]]);

        foreach ($pnl['missing'] as $label) {
            $out .= '<p class="na">Week '.e($label).' is not in the Airtable P&amp;L yet.</p>';
        }

        foreach ($pnl['weeks'] as $w) {
            if (! $w['complete']) {
                $out .= '<p class="na">Week '.e($w['week']).' is not complete in Airtable, so it carries no totals.</p>';
            }
            foreach ($w['disagreements'] as $d) {
                $out .= '<p class="na">'.e($d).'</p>';
            }
        }

        return $out;
    }

    /**
     * $scheduled: the closed jobs are those SCHEDULED in the period, as Workiz's technician report
     * counts them (report_by=2, Rodrigo's daily); the weekly keeps the closed date (desk, 2026-11-11).
     *
     * @return array{created: array, closed: array, techs: list<array>}
     */
    public function figures(Franchise $branch, string $from, string $to, bool $scheduled = false): array
    {
        $range = [$from.' 00:00:00', $to.' 23:59:59'];
        $jobs = fn () => ReportJobs::jobs((string) $branch->getKey());
        $row = fn () => ['all' => 0, 'done' => 0, 'open' => 0, 'canceled' => 0, 'gross' => 0.0, 'profit' => 0.0];
        $source = fn ($v) => trim((string) $v) ?: 'No source';

        // Created: everything booked in the period, as it stands now.
        $created = [];
        // Jobs a draft leaves out, by Workiz's job number or id.
        $excluded = array_flip(array_map('strval', $this->options['exclude_jobs'] ?? []));
        $kept = fn ($job) => $excluded === [] || ! (isset($excluded[(string) $job->ref]) || isset($excluded[(string) $job->serial]));

        foreach (ReportJobs::created($jobs()->whereBetween('j.booked_at', $range)->get())->filter($kept) as $job) {
            $s = $source($job->job_source);
            $created[$s] ??= $row();
            $created[$s]['all']++;
            $kind = self::saleKind($job);
            $created[$s][$kind]++;
            if ($kind === 'done') {
                $created[$s]['gross'] += (float) $job->total;
            }
        }

        // Closed: sold or canceled in the period, whenever booked. Sold is the company's sales
        // definition (ReportJobs::soldAt: Done by default, when the sweep first saw it closed);
        // canceled is when the sweep first saw it closed, else its latest change for a row
        // closed before that was kept.
        $closed = [];
        $techs = [];
        $reasons = [];
        $sold = ReportJobs::soldAt((string) $branch->getKey());
        $cancels = [];
        $closedJobs = $jobs()->where(fn ($q) => $scheduled
            ? $q->whereBetween('j.scheduled_for', $range)->where(fn ($w) => $w->where('j.status', 'Canceled')->orWhereRaw("{$sold} is not null"))
            : $q->where(fn ($w) => $w->where('j.status', 'Canceled')->whereBetween(DB::raw('coalesce(j.closed_at, j.last_status_update)'), $range))
                ->orWhereRaw("{$sold} between ? and ?", $range))
            ->get()->filter($kept);
        // Workiz's own profit per sold job (its Sales report). A sold job it has no row for
        // leaves its source's and team's profit unknown, never too low (A1 Leads 093aa450).
        $profits = ReportJobs::profits((string) $branch->getKey(), $closedJobs->where('status', '!=', 'Canceled')->mapWithKeys(fn ($j) => [(string) $j->ref => (float) $j->total])->all());
        $plus = fn (?float $sum, ?float $add) => $sum === null || $add === null ? null : $sum + $add;
        foreach ($closedJobs as $job) {
            $s = $source($job->job_source);
            $kind = self::saleKind($job);
            $price = $kind === 'done' ? (float) $job->total : 0.0;
            $profit = $kind === 'done' ? ($profits[(string) $job->ref] ?? null) : 0.0;
            $closed[$s] ??= $row();
            $closed[$s][$kind]++;
            $closed[$s]['gross'] += $price;
            $closed[$s]['profit'] = $plus($closed[$s]['profit'], $profit);
            // Jose's list, 2026-11-03: "Add Cancellation Breakdown". Workiz's
            // sub-status is the reason; most cancels carry none.
            $techFault = false;
            if ($kind === 'canceled') {
                $why = trim((string) ($job->sub_status ?? '')) ?: 'No reason given';
                $reasons[$why] = ($reasons[$why] ?? 0) + 1;
                // Where and which: A1's cancellations by tag, service area and job number (667bf5a2).
                $cancels[$why][trim((string) $job->service_area) ?: 'No service area'][] = (string) ($job->serial ?: $job->ref);
                $techFault = self::techFault($why);
            }

            $team = ReportJobs::team($job);
            foreach ($team as $tech) {
                $id = (string) ($tech['id'] ?? $tech['Name'] ?? 'none');
                $techs[$id] ??= ['name' => trim((string) ($tech['Name'] ?? 'Unassigned')), 'done' => 0, 'canceled' => 0, 'tech_canceled' => 0, 'gross' => 0.0, 'profit' => 0.0, 'deposits' => 0.0];
                $techs[$id][$kind]++;
                $techs[$id]['tech_canceled'] += (int) $techFault;
                // A job worked by two shares its price, so totals stay the job's.
                $techs[$id]['gross'] += $price / count($team);
                $techs[$id]['profit'] = $plus($techs[$id]['profit'], $profit === null ? null : $profit / count($team));
            }
        }

        // A deposit is the job's team's, split like its price; whoever keyed it in only when the job has no
        // team (Nov 10: 46.6% had gone to someone not on the job, desk 2026-11-11).
        $names = ReportJobs::people((string) $branch->getKey());
        foreach (ReportJobs::paidFor((string) $branch->getKey(), ...$range) as $payment) {
            $team = json_decode((string) $payment->team, true) ?: [['id' => (string) $payment->user_ref]];
            foreach ($team as $tech) {
                $id = (string) ($tech['id'] ?? $tech['Name'] ?? 'none');
                $techs[$id] ??= ['name' => trim((string) ($tech['Name'] ?? '')) ?: self::collector($names[$id] ?? null, $id), 'done' => 0, 'canceled' => 0, 'tech_canceled' => 0, 'gross' => 0.0, 'profit' => 0.0, 'deposits' => 0.0];
                $techs[$id]['deposits'] += (float) $payment->amount / count($team);
            }
        }

        $byAll = fn ($a, $b) => [$b['all'] + $b['done'] + $b['canceled'], $b['gross']] <=> [$a['all'] + $a['done'] + $a['canceled'], $a['gross']];
        uasort($created, $byAll);
        uasort($closed, $byAll);
        usort($techs, fn ($a, $b) => [$b['gross'], $b['deposits']] <=> [$a['gross'], $a['deposits']]);
        arsort($reasons);

        // Open deposits (A1 Leads 0523f228): money taken on jobs not yet done, per team member like the
        // price. A done job is out, so a done job's overpayment is never an open balance.
        $deposits = [];
        foreach (ReportJobs::deposited((string) $branch->getKey(), ...$range) as $job) {
            $team = ReportJobs::team($job);
            foreach ($team as $tech) {
                $id = (string) ($tech['id'] ?? $tech['Name'] ?? 'none');
                $deposits[$id] ??= ['name' => trim((string) ($tech['Name'] ?? '')) ?: 'Unassigned', 'jobs' => 0, 'total' => 0.0, 'collected' => 0.0, 'remaining' => 0.0];
                $deposits[$id]['jobs']++;
                $deposits[$id]['total'] += (float) $job->total / count($team);
                $deposits[$id]['collected'] += ((float) $job->total - (float) $job->due) / count($team);
                $deposits[$id]['remaining'] += (float) $job->due / count($team);
            }
        }
        usort($deposits, fn ($a, $b) => $b['remaining'] <=> $a['remaining']);
        ksort($cancels);

        return ['created' => $created, 'closed' => $closed, 'techs' => $techs, 'reasons' => $reasons, 'cancels' => $cancels, 'deposits' => $deposits,
            'payments_read' => ReportJobs::syncedAt((string) $branch->getKey(), 'payments') !== null,
            // "Done" while the company counts a sale at Done (the default), else "Sold".
            'sold_word' => ReportJobs::saleMoments((string) $branch->getKey()) === ['done'] ? 'Done' : 'Sold'];
    }

    /**
     * The P&L weeks that start (Monday) inside the period, from the first
     * Airtable base holding this branch's table with any weeks in it.
     *
     * @return array{weeks: list<array>, missing: list<string>, income: ?float, costs: ?float, net: ?float, why: string, monthly: bool}
     */
    public function profitAndLoss(Franchise $branch, string $from, string $to): array
    {
        $none = fn (string $why) => ['weeks' => [], 'missing' => [], 'income' => null, 'costs' => null, 'net' => null, 'why' => $why, 'monthly' => false];
        // The branch's P&L table, as mapped in Financials → Settings, read
        // from the hourly copy.
        if (! ReportSources::mapped((string) $branch->organization_id, 'pnl', (string) $branch->getKey())) {
            return $none('no profit & loss table is mapped for this branch (Financials → Settings)');
        }

        $rows = ReportSources::allRows((string) $branch->organization_id, 'pnl', (string) $branch->getKey(), $from, $to);

        if ($this->pnl->weeks($rows) === []) {
            return $none('the mapped profit & loss table has no weeks in it yet');
        }

        $labels = [];
        for ($monday = CarbonImmutable::parse($from)->startOfWeek(); $monday->toDateString() <= $to; $monday = $monday->addWeek()) {
            if ($monday->toDateString() >= $from) {
                $labels[] = $monday->format('j M').' - '.$monday->addDays(6)->format('j M');
            }
        }

        $have = $this->pnl->weeks($rows);
        $weeks = array_map(fn ($l) => $this->pnl->week($rows, $l), array_values(array_intersect($labels, $have)));
        $missing = array_values(array_diff($labels, $have));

        if ($weeks === []) {
            return $none('the profit & loss table has no week '.implode(', ', $labels).' yet');
        }

        // A total only when every week is there and complete: a missing week
        // read as zero is a profit that looks ordinary and is too high.
        $whole = $missing === [] && collect($weeks)->every(fn ($w) => $w['complete']);
        $sum = fn ($key) => $whole ? array_sum(array_column($weeks, $key)) : null;

        return ['weeks' => $weeks, 'missing' => $missing, 'income' => $sum('income'), 'costs' => $sum('costs'), 'net' => $sum('net'), 'why' => '', 'monthly' => count($labels) > 1];
    }

    private function title(string $name, string $from, string $to): string
    {
        $a = CarbonImmutable::parse($from);
        $b = CarbonImmutable::parse($to);
        $monthly = $a->day === 1 && $b->isSameDay($a->endOfMonth());

        return $monthly
            ? "{$name} · Monthly Report · ".$a->format('F Y')
            : "{$name} · Weekly Report · ".$a->format('M j').' – '.$b->format('M j, Y');
    }

    private function page(string $title, string $body): string
    {
        return '<!doctype html><html><head><meta charset="utf-8"><style>'
            .'body{font-family:Helvetica,Arial,sans-serif;font-size:9pt;color:#111}'
            .'h1{font-size:15pt;margin:0 0 6pt}h2{font-size:11pt;margin:14pt 0 4pt}'
            .'table{width:100%;border-collapse:collapse;margin-bottom:6pt}'
            .'th,td{border:1px solid #bbb;padding:3pt 5pt;text-align:right}'
            .'th:first-child,td:first-child{text-align:left}th{background:#eee}'
            .'.na{color:#b45309;margin:2pt 0}.foot{color:#666;font-size:7pt;margin-top:14pt}'
            .'</style></head><body><h1>'.e($title).'</h1>'.$body
            .'<p class="foot">Internal management report. From EzBizi\'s copy of Workiz and the Airtable P&amp;L, made '
            .e(CarbonImmutable::now(OrgTimezone::of())->format('M j, Y g:i A T')).'.</p></body></html>';
    }

    /**
     * @param  list<list<string>>  $rows
     * @param  bool  $raw  cells are HTML the caller escaped (goal colours)
     */
    public static function table(array $head, array $rows, bool $raw = false): string
    {
        if ($rows === []) {
            return '<p>None in this period.</p>';
        }

        $cells = fn (array $r, string $tag, bool $html) => '<tr>'.implode('', array_map(fn ($c) => "<{$tag}>".($html ? $c : e($c))."</{$tag}>", $r)).'</tr>';

        return '<table><thead>'.$cells($head, 'th', false).'</thead><tbody>'
            .implode('', array_map(fn ($r) => $cells($r, 'td', $raw), $rows)).'</tbody></table>';
    }

    /**
     * Workiz's API names nobody behind 40% of payments (office and owner
     * logins: /users omits them, 2026-10-06), so the id is shown, for someone
     * who knows it to name.
     */
    public static function collector(?string $name, string $id): string
    {
        return trim((string) $name) ?: "Not in Workiz's API ({$id})";
    }

    /** A cancel the technician caused, by Workiz's reason ("Tech No Call No Show", "Technician Fault"). */
    private static function techFault(string $reason): bool
    {
        return (bool) preg_match('/\btech(nician)?\b/i', $reason);
    }

    /** A jobs() row as the sales definition sees it: canceled, sold ('done', it counts), or open. */
    private static function saleKind(object $job): string
    {
        return $job->status === 'Canceled' ? 'canceled' : ($job->sold_at !== null ? 'done' : 'open');
    }

    private static function money(float $amount): string
    {
        return ($amount < 0 ? '-' : '').'$'.number_format(abs($amount), 2);
    }

    private static function share(int $part, int $of): string
    {
        return $of === 0 ? '—' : self::percent($part / $of);
    }

    private static function percent(float $ratio): string
    {
        return number_format($ratio * 100, 1).'%';
    }
}
