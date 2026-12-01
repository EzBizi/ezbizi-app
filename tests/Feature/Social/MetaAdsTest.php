<?php

namespace Tests\Feature\Social;

use App\Models\Company;
use App\Models\Franchise;
use App\Models\MetaAdCampaign;
use App\Models\MetaAdInsight;
use App\Models\Notification;
use App\Models\ServiceGroup;
use App\Models\SocialConnection;
use App\Support\Social\MetaAdInsights;
use App\Support\Social\SocialOAuthDrivers;
use App\Support\Social\SocialProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Facebook Ads read into Reports (Jose, 2026-10-12). */
class MetaAdsTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private function account(array $t): SocialConnection
    {
        return $this->inTenant($t['org'], fn () => tap(SocialConnection::create([
            'organization_id' => $t['org']->id,
            'scope_type' => SocialConnection::SCOPE_ORGANIZATION,
            'scope_id' => $t['org']->id,
            'provider' => SocialProvider::FacebookAds->value,
            'remote_id' => 'act_111',
            'display_name' => 'A-1 Ads',
        ]), fn ($c) => $c->forceFill(['credentials' => ['access_token' => 'user-token']])->save()));
    }

    public function test_the_ads_driver_and_the_facebook_connect_both_ask_for_ads_read(): void
    {
        $driver = app(SocialOAuthDrivers::class)->byRouteKey('facebook-ads');

        $this->assertNotNull($driver);
        $this->assertSame(SocialProvider::FacebookAds, $driver->provider());
        $this->assertContains('ads_read', $driver->scopes());
        // And the Facebook connect asks for it too, so one connect brings the
        // ad accounts (Jose, 2026-10-14, reversing the separate-connect rule).
        $this->assertContains('ads_read', app(SocialOAuthDrivers::class)->byRouteKey('facebook')->scopes());
    }

    public function test_a_state_is_read_from_the_campaign_name(): void
    {
        $this->assertSame('TX', MetaAdInsights::stateIn('Texas - Chimney sweep leads'));
        $this->assertSame('CT', MetaAdInsights::stateIn('CT | Garage door'));
        $this->assertSame('NJ', MetaAdInsights::stateIn('Chimney New Jersey Fall'));
        // A full name wins over a two-letter word that happens to be a code.
        $this->assertSame('OH', MetaAdInsights::stateIn('Leads IN Ohio'));
        $this->assertNull(MetaAdInsights::stateIn('Brand awareness'));
        // A-1's city campaigns (2026-12-01): $5,266 in 30 days reached no branch.
        $this->assertSame('TX', MetaAdInsights::stateIn('A1 - Meta Leads - DFW'));
        $this->assertSame('OH', MetaAdInsights::stateIn('A1 - Engagement - Columbus'));
        $this->assertSame('IL', MetaAdInsights::stateIn('A1 - Meta Leads - Chicago'));
    }

    public function test_campaigns_are_seeded_once_and_staff_edits_stand(): void
    {
        $t = $this->provisionTenant('A1-Group');
        $connection = $this->account($t);
        $chimney = $this->inTenant($t['org'], fn () => ServiceGroup::create([
            'company_id' => $t['company']->id, 'franchise_id' => $t['franchise']->id, 'name' => 'Chimney',
        ]));

        Http::fake(['graph.facebook.com/*/act_111/campaigns*' => Http::response(['data' => [
            ['id' => '900', 'name' => 'Texas Chimney Leads', 'objective' => 'OUTCOME_LEADS'],
        ]])]);

        $this->inTenant($t['org'], fn () => app(MetaAdInsights::class)->campaigns($connection));
        $campaign = MetaAdCampaign::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame($chimney->id, $campaign->service_group_id);
        $this->assertSame('TX', $campaign->state);

        // Staff say it is really Georgia's; the next sync must not undo that.
        $this->inTenant($t['org'], fn () => $campaign->forceFill(['state' => 'GA'])->save());
        $this->inTenant($t['org'], fn () => app(MetaAdInsights::class)->campaigns($connection));
        $this->assertSame('GA', $campaign->fresh()->state);
    }

    public function test_a_campaign_lands_in_the_one_branch_its_state_names(): void
    {
        $t = $this->provisionTenant('A1-Group');
        $connection = $this->account($t);
        $this->inTenant($t['org'], fn () => $connection->forceFill(['scope_type' => SocialConnection::SCOPE_COMPANY, 'scope_id' => $t['company']->id])->save());
        $jersey = $this->inTenant($t['org'], fn () => Franchise::create([
            'organization_id' => $t['org']->id, 'company_id' => $t['company']->id, 'name' => 'New Jersey',
        ]));

        Http::fake(['graph.facebook.com/*/act_111/campaigns*' => Http::response(['data' => [
            ['id' => '901', 'name' => 'A1 - Meta Leads - NJ', 'objective' => 'OUTCOME_LEADS'],
            ['id' => '902', 'name' => 'A1 - Meta Leads - Chicago', 'objective' => 'OUTCOME_LEADS'],
        ]])]);

        $this->inTenant($t['org'], fn () => app(MetaAdInsights::class)->campaigns($connection));
        $branches = MetaAdCampaign::query()->withoutGlobalScopes()->pluck('franchise_id', 'campaign_id');
        $this->assertSame($jersey->id, $branches['901']);
        $this->assertNull($branches['902']);
    }

    public function test_a_shared_branch_name_resolves_to_the_accounts_company_and_a_later_branch_is_picked_up(): void
    {
        $t = $this->provisionTenant('A1-Group');
        $connection = $this->account($t);
        $branch = fn (string $company, string $name) => $this->inTenant($t['org'], fn () => Franchise::create([
            'organization_id' => $t['org']->id, 'company_id' => $company, 'name' => $name,
        ]));
        $other = $this->inTenant($t['org'], fn () => Company::create(['organization_id' => $t['org']->id, 'name' => 'Everdoors']));
        $jersey = $branch($t['company']->id, 'New Jersey');
        $ours = $branch($t['company']->id, 'Connecticut');
        $branch($other->id, 'Connecticut');

        Http::fake(['graph.facebook.com/*/act_111/campaigns*' => Http::response(['data' => [
            ['id' => '901', 'name' => 'A1 - Meta Leads - NJ', 'objective' => 'OUTCOME_LEADS'],
            ['id' => '903', 'name' => 'A1 - Meta Leads - CT', 'objective' => 'OUTCOME_LEADS'],
            ['id' => '904', 'name' => 'A1 - Meta Leads - Columbus', 'objective' => 'OUTCOME_LEADS'],
        ]])]);
        $read = fn () => $this->inTenant($t['org'], fn () => app(MetaAdInsights::class)->campaigns($connection));
        $branches = fn () => MetaAdCampaign::query()->withoutGlobalScopes()->pluck('franchise_id', 'campaign_id');

        $read();
        $this->assertSame($jersey->id, $branches()['901']);
        $this->assertSame($ours->id, $branches()['903'], 'the Connecticut of the company NJ is in');
        $this->assertNull($branches()['904'], 'no Ohio branch yet');

        // Somebody adds Ohio; the next read files the Columbus campaign there.
        $ohio = $branch($t['company']->id, 'Ohio');
        $read();
        $this->assertSame($ohio->id, $branches()['904']);
    }

    // Reports re-audit, 2026-12-01: no spend and a silently failing sync looked the same.
    public function test_admins_hear_when_the_sync_fails_or_writes_nothing_for_two_days_while_campaigns_run(): void
    {
        $t = $this->provisionTenant('A1-Group');
        $connection = $this->account($t);
        $this->inTenant($t['org'], fn () => $connection->forceFill(['status' => 'connected', 'synced_at' => now()->subHours(49)])->save());
        $this->inTenant($t['org'], fn () => MetaAdInsight::create([
            'organization_id' => $t['org']->id, 'connection_id' => $connection->id, 'date' => '2026-11-11',
            'campaign_id' => '900', 'adset_id' => '77', 'region' => '', 'spend' => 5,
        ]));
        DB::table('meta_ad_insights')->update(['updated_at' => now()->subDays(3)]);
        $bell = fn () => Notification::query()->withoutGlobalScopes()->where('user_id', $t['admin']->id)->pluck('body');

        // One fake whose answer changes: a second Http::fake stacks behind the first.
        $meta = 'refuses';
        Http::fake(function ($r) use (&$meta) {
            return match (true) {
                $meta === 'refuses' => Http::response(['error' => ['code' => 200, 'message' => 'No permission']], 403),
                $meta === 'running' && str_contains($r->url(), 'effective_status') => Http::response(['data' => [['id' => '1'], ['id' => '2']]]),
                default => Http::response(['data' => []]),
            };
        });

        // Meta refuses: the sync has not read the account for 49 hours.
        $this->artisan('ezbizi:meta-ads-sync')->assertSuccessful();
        $this->assertStringContainsString('has not read A-1 Ads for 2 days', (string) $bell()->sole());

        // Meta answers with nothing while two campaigns run: told again the next day, not twice the same day.
        $this->travel(1)->days();
        $meta = 'running';
        $this->artisan('ezbizi:meta-ads-sync')->assertSuccessful();
        $this->artisan('ezbizi:meta-ads-sync')->assertSuccessful();
        $this->assertCount(2, $bell());
        $this->assertStringContainsString('2 active campaigns', (string) $bell()->last());
        $this->assertTrue($connection->fresh()->synced_at->isToday());

        // No campaign running: quiet.
        $this->travel(1)->days();
        $meta = 'idle';
        $this->artisan('ezbizi:meta-ads-sync')->assertSuccessful();
        $this->assertCount(2, $bell());
    }

    public function test_daily_rows_land_as_totals_and_by_region_and_a_resync_does_not_double(): void
    {
        $t = $this->provisionTenant('A1-Group');
        $connection = $this->account($t);

        $row = fn (?string $region) => array_filter([
            'date_start' => '2026-10-10', 'campaign_id' => '900', 'adset_id' => '77', 'adset_name' => 'Houston',
            'spend' => '12.50', 'impressions' => '1000', 'clicks' => '20', 'account_currency' => 'USD',
            'actions' => [['action_type' => 'link_click', 'value' => '20'], ['action_type' => 'lead', 'value' => '3'], ['action_type' => 'onsite_conversion.lead_grouped', 'value' => '2']],
            'region' => $region,
        ]);

        Http::fake(function ($request) use ($row) {
            return Http::response(['data' => [str_contains($request->url(), 'breakdowns=region') ? $row('Texas') : $row(null)]]);
        });

        $sync = fn () => $this->inTenant($t['org'], fn () => app(MetaAdInsights::class)
            ->sync($connection, Carbon::parse('2026-10-10'), Carbon::parse('2026-10-10'), true));

        $sync();
        $sync();

        $rows = MetaAdInsight::query()->withoutGlobalScopes()->orderBy('region')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['', 'Texas'], $rows->pluck('region')->all());
        $this->assertSame('12.50', (string) $rows[0]->spend);
        // "lead", not every action: 3, not 23.
        $this->assertSame(3, (int) $rows[0]->leads);
        // Instant forms alone, for the report texts: the pixel's "leads" are not forms.
        $this->assertSame(2, (int) $rows[0]->forms);

        // Reports' read of totals, in cents.
        $ads = app(MetaAdInsights::class);
        $totals = $ads->rows($t['org'], '2026-10-01', '2026-10-31');
        $this->assertCount(1, $totals);
        $this->assertSame(1250, $totals[0]['spend_minor']);
        $this->assertNull($totals[0]['region']);
    }
}
