<?php

namespace App\Console\Commands;

use App\Models\MetaAdInsight;
use App\Models\Organization;
use App\Models\SocialConnection;
use App\Models\User;
use App\Support\Notifications\NotificationDispatcher;
use App\Support\Settings\OrgTimezone;
use App\Support\Social\MetaAdInsights;
use App\Support\Social\SocialProvider;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Facebook Ads into Reports. Nightly it re-reads the last few days, which Meta
 * keeps revising; --backfill reads everything Meta still holds (totals 37
 * months, the region breakdown 13). A connection seen for the first time is
 * backfilled without being asked.
 */
class MetaAdsSync extends Command
{
    protected $signature = 'ezbizi:meta-ads-sync {--days=3} {--backfill} {--connection= : one connection only, as right after it connects}';

    protected $description = 'Read Facebook ad campaigns and daily ad-set results into Reports';

    private const STALE_HOURS = 48;

    public function handle(TenantContext $tenant, MetaAdInsights $ads): int
    {
        $connections = SocialConnection::query()->withoutGlobalScopes()
            ->where('provider', SocialProvider::FacebookAds->value)
            ->where('status', 'connected')
            ->when($this->option('connection'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        foreach ($connections as $connection) {
            try {
                $tenant->run(Organization::findOrFail($connection->organization_id), function () use ($connection, $ads) {
                    $today = Carbon::now(OrgTimezone::of())->startOfDay();
                    $first = ! MetaAdInsight::query()->where('connection_id', $connection->getKey())->exists();
                    $campaigns = $ads->campaigns($connection);

                    if ($first || $this->option('backfill')) {
                        $written = $ads->sync($connection, $today->copy()->subMonths(MetaAdInsights::TOTALS_MONTHS)->addDay(), $today->copy()->subMonths(MetaAdInsights::REGION_MONTHS), false)
                            + $ads->sync($connection, $today->copy()->subMonths(MetaAdInsights::REGION_MONTHS)->addDay(), $today, true);
                    } else {
                        $written = $ads->sync($connection, $today->copy()->subDays((int) $this->option('days')), $today, true);
                    }

                    $this->line("{$connection->display_name}: {$campaigns} campaigns, {$written} rows");
                    $connection->forceFill(['synced_at' => now()])->save();

                    // Meta answers, yet nothing has been written for two days while campaigns run.
                    $lastWrite = MetaAdInsight::query()->where('connection_id', $connection->getKey())->max('updated_at');
                    if (Carbon::parse($lastWrite ?? $connection->created_at)->lt(now()->subHours(self::STALE_HOURS))
                        && ($active = $ads->activeCampaigns($connection)) > 0) {
                        $this->tellAdmins($connection, "Facebook shows {$active} active campaigns on {$connection->display_name}, "
                            .'but no ad spend has come in for 2 days. Check the ad account in Meta Ads Manager.');
                    }
                });
            } catch (Throwable $e) {
                Log::warning('Facebook Ads sync failed for one connection.', [
                    'connection_id' => $connection->getKey(),
                    'reason' => $e->getMessage(),
                ]);
                $this->warn("{$connection->display_name}: {$e->getMessage()}");

                $organization = Organization::find($connection->organization_id);
                if ($organization !== null && ($connection->synced_at ?? $connection->created_at)->lt(now()->subHours(self::STALE_HOURS))) {
                    $tenant->run($organization, fn () => $this->tellAdmins($connection,
                        "Facebook Ads has not read {$connection->display_name} for 2 days. Meta said: {$e->getMessage()}"));
                }
            }
        }

        return self::SUCCESS;
    }

    /**
     * Every administrator, in the app, once a day per account (Reports re-audit, 2026-12-01:
     * no spend and a silently failing sync looked the same).
     * ponytail: a scheduler that stops running the sync at all alerts nobody here.
     */
    private function tellAdmins(SocialConnection $connection, string $body): void
    {
        if (! Cache::add('meta-ads-stale:'.$connection->getKey().':'.now()->toDateString(), true, now()->addDay())) {
            return;
        }

        User::query()->where('organization_id', $connection->organization_id)->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->where('is_administrator', true))->get()
            ->each(fn (User $admin) => app(NotificationDispatcher::class)->dispatch(
                title: 'Facebook Ads stopped syncing', body: $body, onlyTo: $admin, source: 'system', inAppOnly: true,
            ));
    }
}
