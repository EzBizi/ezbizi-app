<?php

namespace Tests\Feature\Reports;

use App\Models\Company;
use App\Models\Franchise;
use App\Models\MetaAdCampaign;
use App\Models\MetaAdInsight;
use App\Models\SocialConnection;
use App\Models\WorkizJob;
use App\Support\Reports\MarketingReport;
use App\Support\Social\SocialProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\Concerns\MapsAirtableTables;
use Tests\TestCase;

/** Jose, 2026-10-12: ad cost against jobs, sales and profit per source. */
class MarketingReportTest extends TestCase
{
    use BuildsTenants;
    use MapsAirtableTables;
    use RefreshDatabase;

    public function test_cost_jobs_sales_and_estimated_profit_per_source(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];

        $this->inTenant($t['org'], function () use ($t, $f) {
            $f->update(['name' => 'Connecticut']);
            $c = new SocialConnection;
            $c->forceFill([
                'organization_id' => $t['org']->id, 'scope_type' => SocialConnection::SCOPE_ORGANIZATION,
                'scope_id' => (string) $t['org']->id, 'provider' => SocialProvider::Airtable->value,
                'remote_id' => 'appPNL', 'display_name' => 'P&L', 'handle' => 'appPNL',
            ]);
            $c->connect(['refresh_token' => 'pat', 'api_token' => 'pat', 'base_id' => 'appPNL']);
            $c->save();

            // Two LS Ads jobs booked in the week, one done for $1,000.
            $this->job($f, ['job_source' => 'LS Ads', 'status' => 'Submitted', 'booked_at' => '2026-09-22 09:00:00']);
            $this->job($f, ['job_source' => 'LS Ads', 'status' => 'Done', 'booked_at' => '2026-09-22 10:00:00', 'client_id' => 71,
                'last_status_update' => '2026-09-24 10:00:00', 'payload' => ['JobTotalPrice' => 1000]]);
            // Workiz's $0 copy of the done job (same client): a duplicate, in no count.
            $this->job($f, ['job_source' => 'LS Ads', 'status' => 'done pending approval', 'booked_at' => '2026-09-22 11:00:00', 'client_id' => 71, 'payload' => ['JobTotalPrice' => 0]]);
            $this->job($f, ['job_source' => 'GMB /SEO', 'status' => 'Done', 'booked_at' => '2026-09-23 10:00:00',
                'last_status_update' => '2026-09-25 10:00:00', 'payload' => ['JobTotalPrice' => 500]]);
        });

        // Income 1,000, marketing 200, net 300: 50% before marketing.
        $this->airtableTable($t, (string) $f->id, 'pnl', [
            ['Week' => '21 Sep - 27 Sep', 'Income' => 'Cash', 'Income Amount' => 1000],
            ['Week' => '21 Sep - 27 Sep', 'Marketing' => 'Ads', 'Marketing Amount' => 200],
            ['Week' => '21 Sep - 27 Sep', 'Payroll' => 'Techs', 'Payroll Amount' => 500],
        ]);

        $rows = app(MarketingReport::class)
            ->withCost(fn () => ['lsa' => ['cost_minor' => 30000, 'clicks' => 40, 'conversions' => 5]])
            ->rows(Franchise::query()->withoutGlobalScopes()->find($f->id), '2026-09-21', '2026-09-27');
        $by = collect($rows)->keyBy('source');

        $ls = $by['LS Ads'];
        $this->assertSame([40, 5, 30000, 2, 15000, 1, 100000, 50000, 20000], [
            $ls['clicks'], $ls['conversions'], $ls['cost_minor'], $ls['jobs_created'], $ls['cost_per_job_minor'],
            $ls['done_jobs'], $ls['gross_minor'], $ls['profit_minor'], $ls['net_profit_minor'],
        ]);

        // Leads are the jobs booked without duplicates (Jose 11-30), one of the two now Done.
        $this->assertSame([2, 1, 50.0], [$ls['leads'], $ls['lead_jobs'], $ls['leads_to_jobs']]);

        // No ad cost: null, not zero; profit is still the margin's.
        $this->assertNull($by['GMB /SEO']['cost_minor']);
        $this->assertSame(25000, $by['GMB /SEO']['net_profit_minor']);
        $this->assertNull($ls['profit_missing']);

        // A part week the P&L has no figures for: no profit, and why.
        $part = collect(app(MarketingReport::class)->rows(Franchise::query()->withoutGlobalScopes()->find($f->id), '2026-09-22', '2026-09-23'))->keyBy('source');
        $this->assertNull($part['LS Ads']['profit_minor']);
        $this->assertNotNull($part['LS Ads']['profit_missing']);

        // PPC is paid for but had nothing and no cost: left out.
        $this->assertFalse($by->has('PPC'));
    }

    /**
     * Desk audit 11-30: Everdoors books its PPC as "Everdoors - PPC". With both names on the PPC channel,
     * the cost goes to the one this branch books, once, never to both rows.
     */
    public function test_two_sources_on_one_channel_carry_its_cost_once(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $this->signedInAs($t['admin'])->postJson('/api/v1/settings/lists/reports.paid_sources/items',
            ['value' => ['source' => 'Everdoors - PPC', 'channel' => 'PPC']])->assertSuccessful();
        $rows = fn () => collect($this->inTenant($t['org'], fn () => app(MarketingReport::class)
            ->withCost(fn () => ['ppc' => ['cost_minor' => 12300, 'clicks' => 9, 'conversions' => 1]])
            ->rows(Franchise::query()->find($f->id), '2026-09-21', '2026-09-27')))->keyBy('source');

        // Neither booked: the first listed carries it, and the row says it has no jobs (desk re-audit 12-01).
        $this->assertSame([12300, 0], [$rows()['PPC (no matching jobs)']['cost_minor'], $rows()['PPC (no matching jobs)']['leads']]);

        $this->inTenant($t['org'], fn () => $this->job($f, ['job_source' => 'Everdoors - PPC', 'status' => 'Submitted', 'booked_at' => '2026-09-22 09:00:00']));
        $by = $rows();
        $this->assertSame(12300, $by['Everdoors - PPC']['cost_minor']);
        $this->assertFalse($by->has('PPC'), 'no second row carrying the same cost');

        // Both booked: the one booked most carries it; the other shows no cost, not the same again.
        $this->inTenant($t['org'], function () use ($f) {
            $this->job($f, ['job_source' => 'PPC', 'status' => 'Submitted', 'booked_at' => '2026-09-22 10:00:00']);
            $this->job($f, ['job_source' => 'PPC', 'status' => 'Submitted', 'booked_at' => '2026-09-22 11:00:00']);
        });
        $by = $rows();
        $this->assertSame([12300, null], [$by['PPC']['cost_minor'], $by['Everdoors - PPC']['cost_minor']]);
    }

    /** Desk audit 11-30: Meta's spend was never joined. The branch's own campaigns' spend is the meta channel's cost. */
    public function test_meta_spend_on_the_branchs_campaigns_is_the_meta_cost(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $cost = $this->inTenant($t['org'], function () use ($t, $f) {
            $c = new SocialConnection;
            $c->forceFill(['organization_id' => $t['org']->id, 'scope_type' => SocialConnection::SCOPE_ORGANIZATION, 'scope_id' => (string) $t['org']->id,
                'provider' => 'facebook_ads', 'remote_id' => 'act_1', 'display_name' => 'A1', 'handle' => 'act_1']);
            $c->connect(['access_token' => 'x']);
            $c->save();
            $other = Franchise::create(['company_id' => $t['company']->id, 'name' => 'Other']);
            MetaAdCampaign::query()->create(['connection_id' => $c->id, 'campaign_id' => '1', 'name' => 'CT Chimney', 'franchise_id' => $f->id]);
            MetaAdCampaign::query()->create(['connection_id' => $c->id, 'campaign_id' => '2', 'name' => 'TX Garage', 'franchise_id' => $other->id]);
            // Region '' is each day's total; a region row is Meta's breakdown of it, never added on top.
            foreach ([['1', '', 100.50, 4], ['1', 'Connecticut', 80.00, 3], ['2', '', 50.00, 1]] as [$campaign, $region, $spend, $forms]) {
                MetaAdInsight::query()->create(['connection_id' => $c->id, 'date' => '2026-09-22', 'campaign_id' => $campaign,
                    'adset_id' => 'as'.$campaign, 'region' => $region, 'spend' => $spend, 'leads' => 999, 'forms' => $forms, 'clicks' => 10, 'impressions' => 100]);
            }

            return MarketingReport::metaCost($f, '2026-09-21', '2026-09-27');
        });

        $this->assertEquals(['meta' => ['cost_minor' => 10050, 'clicks' => 10, 'conversions' => 4.0]], $cost);
    }

    /** Jose, 2026-11-04: which job source an ad channel pays for is the business's list, not "PPC" in code. */
    public function test_a_paid_source_set_on_the_list_carries_that_channels_cost(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $this->signedInAs($t['admin'])->postJson('/api/v1/settings/lists/reports.paid_sources/items',
            ['value' => ['source' => 'Google Search', 'channel' => 'PPC']])->assertSuccessful();
        $this->signedInAs($t['admin'])->deleteJson('/api/v1/settings/lists/reports.paid_sources/items/PPC')->assertSuccessful();

        $rows = $this->inTenant($t['org'], fn () => app(MarketingReport::class)
            ->withCost(fn () => ['ppc' => ['cost_minor' => 12300, 'clicks' => 9, 'conversions' => 1]])
            ->rows(Franchise::query()->find($f->id), '2026-09-21', '2026-09-27'));
        $by = collect($rows)->keyBy('source');

        $this->assertSame(12300, $by['Google Search (no matching jobs)']['cost_minor']);
        $this->assertFalse($by->has('PPC'));
    }

    /**
     * Jose, 2026-11-16: Angi Sweep and Ace showed no cost; their own companies' accounts pay for them.
     * "AngiSweep - CT" is Connecticut's by its code; one that names no branch is shared by jobs created.
     */
    public function test_a_sub_company_source_takes_its_accounts_by_branch_code_and_a_share_of_the_rest(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $nj = $this->extraFranchise($t, 'New Jersey');
        $as = $this->signedInAs($t['admin']);
        $as->postJson('/api/v1/settings/lists/reports.paid_sources/items', ['value' => ['source' => 'Angi Sweep', 'channel' => '', 'company' => 'AngiSweep']])->assertSuccessful();
        $as->postJson('/api/v1/settings/lists/reports.locations/items', ['value' => ['branch' => 'Connecticut', 'code' => 'CT']])->assertSuccessful();
        $as->postJson('/api/v1/settings/lists/reports.locations/items', ['value' => ['branch' => 'New Jersey', 'code' => 'NJ']])->assertSuccessful();

        $elsewhere = $this->inTenant($t['org'], function () use ($t, $f, $nj) {
            $f->update(['name' => 'Connecticut']);
            // Another company's Connecticut, which never books Angi Sweep (prod 11-16: Everdoors · Connecticut).
            $everdoors = Franchise::create(['company_id' => Company::create(['organization_id' => $t['org']->id, 'name' => 'Everdoors'])->id, 'name' => 'Connecticut']);
            $angi = Company::create(['organization_id' => $t['org']->id, 'name' => 'AngiSweep']);
            foreach (['AngiSweep - CT', 'AngiSweep - NJ', 'Angi Home Care LLC'] as $i => $name) {
                $c = new SocialConnection;
                $c->forceFill(['organization_id' => $t['org']->id, 'scope_type' => SocialConnection::SCOPE_COMPANY, 'scope_id' => $angi->id,
                    'provider' => SocialProvider::GoogleAds->value, 'remote_id' => '10000000'.$i, 'display_name' => $name, 'is_manager' => false]);
                $c->connect(['refresh_token' => 'r']);
                $c->save();
            }
            // Three Angi Sweep jobs in Connecticut, one in New Jersey.
            foreach ([$f, $f, $f, $nj] as $branch) {
                $this->job($branch, ['job_source' => 'Angi Sweep', 'status' => 'Submitted', 'booked_at' => '2026-09-22 09:00:00']);
            }

            return $everdoors;
        });

        $spend = ['AngiSweep - CT' => [10000, 20, 2.0], 'AngiSweep - NJ' => [5000, 9, 1.0], 'Angi Home Care LLC' => [8000, 40, 4.0]];
        $report = fn (Franchise $branch) => $this->inTenant($t['org'], fn () => app(MarketingReport::class)
            ->withCost(fn () => null)
            ->withAccountsCost(function ($accounts) use ($spend) {
                $sum = ['cost_minor' => 0, 'clicks' => 0, 'conversions' => 0.0];
                foreach ($accounts as $a) {
                    [$cost, $clicks, $conv] = $spend[$a->display_name];
                    $sum = ['cost_minor' => $sum['cost_minor'] + $cost, 'clicks' => $sum['clicks'] + $clicks, 'conversions' => $sum['conversions'] + $conv];
                }

                return ['lsa' => $sum, 'ppc' => ['cost_minor' => 0, 'clicks' => 0, 'conversions' => 0.0], 'accounts' => count($accounts), 'refused' => []];
            })
            ->rows(Franchise::query()->find($branch->id), '2026-09-21', '2026-09-27'));
        $angi = collect($report($f))->keyBy('source')['Angi Sweep'];

        // CT's own account, and three quarters of the one that names no branch; never NJ's.
        $this->assertSame([16000, 50, 5.0, 3], [$angi['cost_minor'], $angi['clicks'], $angi['conversions'], $angi['jobs_created']]);
        $this->assertStringContainsString('75% of Angi Home Care LLC', $angi['cost_note']);
        // The other company's Connecticut shares the name, not the source: CT's account is counted once.
        $this->assertNull(collect($report($elsewhere))->keyBy('source')->get('Angi Sweep')['cost_minor'] ?? null);
    }

    /**
     * Desk re-audit 12-01: Premier - MA ends in MA, and no Massachusetts branch books Premier, so its
     * cost was in no row. It is the company's "Unassigned ad cost", so the total is the Google Ads tab's.
     */
    public function test_a_sub_company_account_no_branch_takes_is_unassigned_ad_cost(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $as = $this->signedInAs($t['admin']);
        $as->postJson('/api/v1/settings/lists/reports.paid_sources/items', ['value' => ['source' => 'Premier Garage Door Repair', 'channel' => '', 'company' => 'Premier']])->assertSuccessful();
        $as->postJson('/api/v1/settings/lists/reports.locations/items', ['value' => ['branch' => 'Connecticut', 'code' => 'CT']])->assertSuccessful();
        $as->postJson('/api/v1/settings/lists/reports.locations/items', ['value' => ['branch' => 'Massachusetts', 'code' => 'MA']])->assertSuccessful();
        $this->extraFranchise($t, 'Massachusetts');   // books no Premier
        $this->inTenant($t['org'], function () use ($t, $f) {
            $f->update(['name' => 'Connecticut']);
            $premier = Company::create(['organization_id' => $t['org']->id, 'name' => 'Premier']);
            foreach (['Premier - CT', 'Premier - MA'] as $i => $name) {
                $c = new SocialConnection;
                $c->forceFill(['organization_id' => $t['org']->id, 'scope_type' => SocialConnection::SCOPE_COMPANY, 'scope_id' => $premier->id,
                    'provider' => SocialProvider::GoogleAds->value, 'remote_id' => '20000000'.$i, 'display_name' => $name, 'is_manager' => false]);
                $c->connect(['refresh_token' => 'r']);
                $c->save();
            }
            $this->job($f, ['job_source' => 'Premier Garage Door Repair', 'status' => 'Submitted', 'booked_at' => '2026-09-22 09:00:00']);
        });

        $spend = ['Premier - CT' => 900, 'Premier - MA' => 10034];
        $report = $this->inTenant($t['org'], fn () => app(MarketingReport::class)->withCost(fn () => null)
            ->withAccountsCost(fn ($accounts) => ['lsa' => ['cost_minor' => $accounts->sum(fn ($a) => $spend[$a->display_name]), 'clicks' => 3, 'conversions' => 0.0],
                'ppc' => ['cost_minor' => 0, 'clicks' => 0, 'conversions' => 0.0], 'accounts' => $accounts->count(), 'refused' => []]));
        $branch = $this->inTenant($t['org'], fn () => Franchise::query()->find($f->id));

        $this->assertSame(900, collect($this->inTenant($t['org'], fn () => $report->rows($branch, '2026-09-21', '2026-09-27')))->keyBy('source')['Premier Garage Door Repair']['cost_minor']);
        $left = $this->inTenant($t['org'], fn () => $report->unassigned([$branch], '2026-09-21', '2026-09-27'));
        $this->assertSame([['Premier', 'Unassigned ad cost', 10034, 0]], array_map(fn ($r) => [$r['branch'], $r['source'], $r['cost_minor'], $r['leads']], $left));
        $this->assertStringContainsString('Premier - MA', $left[0]['cost_note']);
    }

    public function test_it_needs_the_profit_and_loss_permission(): void
    {
        $t = $this->provisionTenant('Alpha');

        $this->signedInAs($this->userWithRole($t, 'technician'))
            ->getJson('/api/v1/reports/marketing?from=2026-09-21&to=2026-09-27')
            ->assertForbidden();

        // The tab alone is not enough: profit is the P&L's margin.
        $this->signedInAs($this->userWithRole($t, 'marketer', ['reports.marketing.view']))
            ->getJson('/api/v1/reports/marketing?from=2026-09-21&to=2026-09-27')
            ->assertForbidden();

        $this->signedInAs($this->userWithRole($t, 'accountant', ['profit_loss.view', 'reports.marketing.view']))
            ->getJson('/api/v1/reports/marketing?from=2026-09-21&to=2026-09-27')
            ->assertOk()
            ->assertJsonPath('data.rows', []);
    }

    private function job($franchise, array $attributes): void
    {
        WorkizJob::query()->create($attributes + [
            'franchise_id' => $franchise->id,
            'remote_id' => 'JOB-'.bin2hex(random_bytes(4)),
            'payload' => [],
            'synced_at' => now(),
        ]);
    }
}
