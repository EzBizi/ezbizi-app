<?php

namespace App\Support\Reports;

use App\Models\Franchise;
use App\Models\SocialConnection;
use App\Services\Ads\AdsCost;
use App\Support\Reports\Texts\BranchName;
use App\Support\Reports\Texts\PeriodReport;
use App\Support\Settings\Lists\BusinessLists;
use App\Support\Social\SocialProvider;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ad cost against what it brought in, per branch and Workiz job source (Jose,
 * 2026-10-12: clicks + cost, conversions + cost, jobs created per source,
 * leads to jobs, average cost per job, done jobs, gross sales, profit, and
 * net profit = profit - cost). Leads are the jobs booked without duplicates
 * (Jose 11-30), as Jobs › Overview counts them.
 *
 * Jobs and sales are Workiz's (the same counting as the period PDFs). Profit
 * is Workiz's own when its Sales report (SyncWorkizWebSales) has every done
 * job of the source; otherwise ('profit_estimated') an ESTIMATE, Jose's choice of three: each
 * source's gross is multiplied by the branch's Airtable P&L margin for the
 * same dates, taken BEFORE marketing so the ad cost is not subtracted twice.
 * Ad cost arrives per branch and channel from the Google Ads module; until an
 * account is linked to a branch its cells are null, never zero.
 */
final class MarketingReport
{
    /** Workiz job source => the Google Ads channel that pays for it, until the business edits its list. */
    public const PAID = ['LS Ads' => 'lsa', 'PPC' => 'ppc', 'Meta' => 'meta'];

    /** @return array<string, string> job source => channel (lsa or ppc), as the business has it (Settings › Lists) */
    public static function paid(): array
    {
        $out = [];
        foreach (app(BusinessLists::class)->rows('reports.paid_sources') as $row) {
            $out[(string) ($row['value']['source'] ?? $row['key'])] = strtolower(trim((string) ($row['value']['channel'] ?? '')));
        }

        return $out;
    }

    /**
     * Job source => the sub company whose own ad accounts pay for it (Jose, 2026-11-16: Angi Sweep and
     * Ace showed no cost, their accounts being theirs, not the branch's). Settings › Lists, reports.paid_sources.
     *
     * @return array<string, string>
     */
    public static function companies(): array
    {
        $out = [];
        foreach (app(BusinessLists::class)->rows('reports.paid_sources') as $row) {
            if (($company = trim((string) ($row['value']['company'] ?? ''))) !== '') {
                $out[(string) ($row['value']['source'] ?? $row['key'])] = $company;
            }
        }

        return $out;
    }

    /** The job source a channel's jobs arrive as; null when the business named none. */
    public static function sourceOf(string $channel): ?string
    {
        $source = array_search($channel, self::paid(), true);

        return $source === false ? null : (string) $source;
    }

    /** @var (callable(Franchise, string, string): ?array)|null */
    private $cost;

    /** @var (callable(Collection<int, SocialConnection>, string, string): array)|null */
    private $accountsCost;

    /** @var array<string, array<string, int>> "from|to" => job source => jobs created, the organization's */
    private array $createdAll = [];

    public function __construct(private readonly PeriodReport $period) {}

    /**
     * Where ad cost comes from: fn (branch, from, to) => ['lsa' => [cost_minor,
     * clicks, conversions], 'ppc' => [...]] or null when not known.
     */
    public function withCost(callable $cost): self
    {
        $this->cost = $cost;

        return $this;
    }

    /** Where a sub company's accounts' cost comes from: fn (accounts, from, to) => AdsCost::forAccounts' shape. */
    public function withAccountsCost(callable $cost): self
    {
        $this->accountsCost = $cost;

        return $this;
    }

    /**
     * The rows with Google Ads cost (AdsCost, Google API module), as the
     * screen shows them. Reused by the Grok notes so they read our numbers.
     *
     * @return list<array<string, mixed>>
     */
    public function forBranch(Franchise $branch, string $from, string $to): array
    {
        return $this->withCost(fn ($b, $f, $t) => (app(AdsCost::class)->forBranch($b, CarbonImmutable::parse($f), CarbonImmutable::parse($t)->endOfDay()) ?? []) + self::metaCost($b, $f, $t))
            ->withAccountsCost(fn ($a, $f, $t) => app(AdsCost::class)->forAccounts($a, CarbonImmutable::parse($f), CarbonImmutable::parse($t)->endOfDay()))
            ->rows($branch, $from, $to);
    }

    /**
     * Meta's spend on the branch's own campaigns (MetaSpend, as the Meta tab shows it), as the 'meta'
     * channel (desk audit 11-30: never joined); [] with none, or outside a tenant.
     *
     * @return array<string, array{cost_minor: int, clicks: int, conversions: float}>
     */
    public static function metaCost(Franchise $branch, string $from, string $to): array
    {
        if (app(TenantContext::class)->get() === null) {
            return [];
        }
        $rows = array_filter(MetaSpend::rows($from, $to), fn (array $r) => (string) $r['franchise_id'] === (string) $branch->getKey());

        return $rows === [] ? [] : ['meta' => ['cost_minor' => array_sum(array_column($rows, 'spend_minor')),
            'clicks' => array_sum(array_column($rows, 'clicks')), 'conversions' => (float) array_sum(array_column($rows, 'leads'))]];
    }

    /** @return list<array<string, mixed>> */
    public function rows(Franchise $branch, string $from, string $to): array
    {
        $f = $this->period->figures($branch, $from, $to);
        [$margin, $noProfit] = $this->margin($branch, $from, $to);
        $ads = $this->cost ? ($this->cost)($branch, $from, $to) : null;

        $paid = self::paid();
        $companies = self::companies();
        $sources = array_unique([...array_keys($f['created']), ...array_keys($f['closed']), ...array_keys($paid)]);
        // A channel's cost goes to one source on a branch (Everdoors books its PPC as "Everdoors - PPC",
        // desk audit 11-30): the listed source this branch books most, else the first listed, so two
        // names on one channel never both carry it.
        $owner = [];
        foreach ($paid as $name => $paidBy) {
            $booked = $f['created'][$name]['all'] ?? 0;
            if ($paidBy !== '' && ! isset($companies[$name]) && (! isset($owner[$paidBy]) || $booked > $owner[$paidBy][1])) {
                $owner[$paidBy] = [(string) $name, $booked];
            }
        }
        $rows = [];

        foreach ($sources as $source) {
            $created = $f['created'][$source]['all'] ?? 0;
            $done = $f['closed'][$source]['done'] ?? 0;
            $bookedDone = $f['created'][$source]['done'] ?? 0;
            $gross = (int) round(($f['closed'][$source]['gross'] ?? 0) * 100);
            $channel = isset($companies[$source])
                ? $this->companyCost($branch, $source, $companies[$source], $paid[$source] ?? '', $from, $to, $created)
                : (($owner[$paid[$source] ?? ''][0] ?? null) === $source ? ($ads[$paid[$source]] ?? null) : null);
            $cost = $channel['cost_minor'] ?? null;
            // Workiz's own profit when its Sales report has every done job (A1 Leads 093aa450); else the estimate.
            $workiz = $done > 0 ? ($f['closed'][$source]['profit'] ?? null) : null;
            $profit = $workiz !== null ? (int) round($workiz * 100) : ($margin === null ? null : (int) round($gross * $margin));

            if (! $created && ! $done && $channel === null) {
                continue;
            }

            $rows[] = [
                'branch' => BranchName::of($branch),
                // A channel's cost on a source the branch booked none of in the dates (Everdoors' PPC
                // when it booked no "Everdoors - PPC"): said on the row (desk re-audit 12-01).
                'source' => ! $created && ! isset($companies[$source]) && $channel !== null ? $source.' (no matching jobs)' : $source,
                'clicks' => $channel['clicks'] ?? null,
                'conversions' => $channel['conversions'] ?? null,
                'cost_minor' => $cost,
                // Accounts AdsCost could not read: the cost is then too low.
                'cost_refused' => $channel === null ? 0 : count((isset($companies[$source]) ? $channel : $ads)['refused'] ?? []),
                // A share of a sub company's account that names no branch: an estimate, said on the cell.
                'cost_note' => $channel['note'] ?? null,
                // Leads are the jobs booked, without duplicates (Jose 11-30): the same count as Jobs'
                // "Without duplicates" (ReportJobs::created), never a second one.
                'leads' => $created,
                // Those now Done, so a total can use the column's formula.
                'lead_jobs' => $bookedDone,
                'leads_to_jobs' => $created ? round($bookedDone / $created * 100, 1) : null,
                'jobs_created' => $created,
                'cost_per_job_minor' => $cost === null || ! $created ? null : intdiv($cost, $created),
                'done_jobs' => $done,
                'gross_minor' => $gross,
                'profit_minor' => $profit,
                'profit_estimated' => $workiz === null && $profit !== null,
                'net_profit_minor' => $profit === null ? null : $profit - ($cost ?? 0),
                // Why there is no profit, said on the cell (Jose kept asking).
                'profit_missing' => $noProfit,
            ];
        }

        usort($rows, fn ($a, $b) => [$b['cost_minor'] ?? -1, $b['gross_minor']] <=> [$a['cost_minor'] ?? -1, $a['gross_minor']]);

        return $rows;
    }

    /**
     * A sub company's own Google Ads accounts as one job source's cost on this branch: the
     * accounts whose name ends in one of the branch's codes (Settings › Lists, reports.locations:
     * "AngiSweep - CT" is Connecticut's), plus, for those that end in no branch's code (one
     * "Ace Home Care LLC"), this branch's share of the source's jobs created. Null with no account.
     *
     * @return array{cost_minor: int, clicks: int, conversions: float, refused: list<array>, note: ?string}|null
     */
    private function companyCost(Franchise $branch, string $source, string $company, string $channel, string $from, string $to, int $created): ?array
    {
        $accounts = self::companyAccounts((string) $branch->organization_id, $company);
        if ($accounts->isEmpty() || $this->accountsCost === null) {
            return null;
        }

        $codes = self::locationCodes();
        $code = fn (SocialConnection $a) => self::codeOf($a);
        // Codes key on the branch name, which another company can share (Everdoors · Connecticut took
        // AngiSweep - CT on prod, 11-16): only a branch that books this source takes its accounts.
        $books = ReportJobs::jobs((string) $branch->id)->where('j.job_source', $source)->exists();
        $here = ! $books ? collect() : $accounts->filter(fn ($a) => in_array($code($a), $codes[mb_strtolower(trim((string) $branch->name))] ?? [], true))->values();
        $nowhere = $accounts->reject(fn ($a) => in_array($code($a), array_merge(...array_values($codes ?: [[]])), true))->values();

        $pick = fn (array $cost) => in_array($channel, ['lsa', 'ppc'], true)
            ? $cost[$channel]
            : ['cost_minor' => $cost['lsa']['cost_minor'] + $cost['ppc']['cost_minor'], 'clicks' => $cost['lsa']['clicks'] + $cost['ppc']['clicks'],
                'conversions' => $cost['lsa']['conversions'] + $cost['ppc']['conversions']];
        $out = ['cost_minor' => 0, 'clicks' => 0, 'conversions' => 0.0, 'refused' => [], 'note' => null];
        if ($here->isNotEmpty()) {
            $cost = ($this->accountsCost)($here, $from, $to);
            $out = ['cost_minor' => $pick($cost)['cost_minor'], 'clicks' => $pick($cost)['clicks'], 'conversions' => (float) $pick($cost)['conversions'],
                'refused' => $cost['refused'] ?? [], 'note' => null];
        }

        $all = $this->createdAll($branch, $from, $to)[$source] ?? 0;
        if ($nowhere->isNotEmpty() && $created > 0 && $all > 0) {
            $share = $created / $all;
            $cost = ($this->accountsCost)($nowhere, $from, $to);
            $out['cost_minor'] += (int) round($pick($cost)['cost_minor'] * $share);
            $out['clicks'] += (int) round($pick($cost)['clicks'] * $share);
            $out['conversions'] += round($pick($cost)['conversions'] * $share, 1);
            $out['refused'] = [...$out['refused'], ...($cost['refused'] ?? [])];
            $out['note'] = 'Includes '.round($share * 100).'% of '.$nowhere->pluck('display_name')->implode(', ')
                ." (no branch in its name): this branch's {$created} of the {$all} {$source} jobs created.";
        } elseif ($here->isEmpty()) {
            return null;
        }

        return $out;
    }

    /**
     * A sub company's Google Ads cost that no branch takes, one row per source, so the cost
     * totals match the Google Ads tab (desk re-audit 12-01: Premier - MA's $100.34 ends in MA,
     * and no Massachusetts branch books Premier, so it was in no row). Only where a branch
     * shown books the source.
     *
     * @param  iterable<Franchise>  $branches
     * @return list<array<string, mixed>>
     */
    public function unassigned(iterable $branches, string $from, string $to): array
    {
        $branches = collect($branches);
        if ($branches->isEmpty()) {
            return [];
        }
        $org = (string) $branches->first()->organization_id;
        $codes = self::locationCodes();
        $paid = self::paid();
        $books = fn (Franchise $b, string $source) => ReportJobs::jobs((string) $b->id)->where('j.job_source', $source)->exists();
        $all = Franchise::query()->get();
        $rows = [];
        foreach (self::companies() as $source => $company) {
            if (! $branches->contains(fn (Franchise $b) => $books($b, $source))) {
                continue;
            }
            // An account whose code is a branch's, where no branch of that name books the source.
            $left = self::companyAccounts($org, $company)->filter(function (SocialConnection $a) use ($all, $codes, $books, $source) {
                $named = $all->filter(fn (Franchise $b) => in_array(self::codeOf($a), $codes[mb_strtolower(trim((string) $b->name))] ?? [], true));

                return $named->isNotEmpty() && ! $named->contains(fn (Franchise $b) => $books($b, $source));
            })->values();
            if ($left->isEmpty()) {
                continue;
            }
            $cost = ($this->accountsCost ?? fn ($a, $f, $t) => app(AdsCost::class)->forAccounts($a, CarbonImmutable::parse($f), CarbonImmutable::parse($t)->endOfDay()))($left, $from, $to);
            $channel = $paid[$source] ?? '';
            $minor = in_array($channel, ['lsa', 'ppc'], true) ? $cost[$channel]['cost_minor'] : $cost['lsa']['cost_minor'] + $cost['ppc']['cost_minor'];
            $clicks = in_array($channel, ['lsa', 'ppc'], true) ? $cost[$channel]['clicks'] : $cost['lsa']['clicks'] + $cost['ppc']['clicks'];
            $rows[] = ['branch' => $company, 'source' => 'Unassigned ad cost', 'clicks' => $clicks, 'conversions' => null, 'cost_minor' => $minor,
                'cost_refused' => count($cost['refused'] ?? []),
                'cost_note' => $left->pluck('display_name')->implode(', ')." ({$source}): no branch its name ends in books {$source}.",
                'leads' => 0, 'lead_jobs' => 0, 'leads_to_jobs' => null, 'jobs_created' => 0, 'cost_per_job_minor' => null, 'done_jobs' => 0,
                'gross_minor' => 0, 'profit_minor' => null, 'profit_estimated' => false, 'net_profit_minor' => -$minor, 'profit_missing' => null];
        }

        return $rows;
    }

    /** A sub company's own Google Ads accounts, by its name. */
    private static function companyAccounts(string $org, string $company): Collection
    {
        $companyId = DB::table('companies')->where('organization_id', $org)->whereRaw('lower(trim(name)) = ?', [mb_strtolower($company)])->value('id');

        return $companyId === null ? collect() : SocialConnection::query()->withoutGlobalScopes()
            ->where('organization_id', $org)
            ->where('provider', SocialProvider::GoogleAds->value)
            ->where('status', SocialConnection::STATUS_CONNECTED)
            ->where('is_manager', false)
            ->where('scope_type', SocialConnection::SCOPE_COMPANY)->where('scope_id', $companyId)
            ->get();
    }

    /** The location code ending an account's name, lower case: "Premier - MA" is "ma". */
    private static function codeOf(SocialConnection $account): string
    {
        return mb_strtolower(trim(Str::afterLast((string) $account->display_name, ' - ')));
    }

    /** @return array<string, list<string>> branch name, lower case => its codes, lower case (reports.locations) */
    private static function locationCodes(): array
    {
        $out = [];
        foreach (app(BusinessLists::class)->rows('reports.locations') as $row) {
            $branch = mb_strtolower(trim((string) ($row['value']['branch'] ?? '')));
            foreach (explode(',', (string) ($row['value']['code'] ?? $row['key'])) as $code) {
                if (($code = mb_strtolower(trim($code))) !== '') {
                    $out[$branch][] = $code;
                }
            }
        }

        return $out;
    }

    /** @return array<string, int> job source => jobs created in the dates across the organization (the share's denominator) */
    private function createdAll(Franchise $branch, string $from, string $to): array
    {
        return $this->createdAll[$from.'|'.$to] ??= ReportJobs::created(
            DB::table('workiz_jobs as j')->where('j.organization_id', $branch->organization_id)
                ->whereBetween('j.booked_at', [$from.' 00:00:00', $to.' 23:59:59'])
                ->leftJoin('workiz_records as ec', fn ($on) => $on->on('ec.franchise_id', '=', 'j.franchise_id')
                    ->where('ec.type', 'external_company')->whereRaw("ec.remote_id = concat('EC-', j.external_company_id)"))
                ->get([DB::raw("coalesce(nullif(trim(json_unquote(json_extract(ec.payload, '$.company_name'))), ''), j.job_source) as job_source"),
                    DB::raw("coalesce(json_extract(j.payload, '$.Tags'), json_array()) as tags"), 'j.status', 'j.franchise_id', 'j.client_id',
                    DB::raw("cast(coalesce(json_unquote(json_extract(j.payload, '$.JobTotalPrice')), 0) as decimal(12,2)) as total")])
        )->countBy(fn ($j) => trim((string) $j->job_source) ?: 'No source')->all();
    }

    /**
     * (Net + marketing) / income from the branch's P&L: the margin before
     * marketing; or null and why, when the P&L has no complete figures for
     * the dates (its weeks run Monday to Sunday, so a part week has none).
     *
     * @return array{0: ?float, 1: ?string}
     */
    private function margin(Franchise $branch, string $from, string $to): array
    {
        $pnl = $this->period->profitAndLoss($branch, $from, $to);

        if (! $pnl['income'] || $pnl['net'] === null) {
            return [null, $pnl['why'] ?: 'the P&L is not filled in for every week of these dates'];
        }

        $marketing = array_sum(array_map(fn ($w) => $w['categories']['Marketing']['total'] ?? 0, $pnl['weeks']));

        return [($pnl['net'] + $marketing) / $pnl['income'], null];
    }
}
