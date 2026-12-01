<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\SocialPostTarget;
use App\Support\Social\Publishing\LinksToPosts;
use App\Support\Social\Publishing\Publishers;
use App\Support\Social\Publishing\TikTokPublisher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

/**
 * Fills the "View on <network>" address for posts sent before EzBizi kept it,
 * from the provider id each sent destination already stores. Only reads from
 * the networks (a GET where the address is not derivable); writes only `url`.
 */
class BackfillSocialPostLinks extends Command
{
    protected $signature = 'social:backfill-post-links {--dry-run : List what would be filled, write nothing}';

    protected $description = 'Fill live post links for sent social posts that have a provider id but no link';

    public function handle(TenantContext $tenant): int
    {
        $filled = $missing = 0;

        SocialPostTarget::query()->withoutGlobalScopes()
            ->with(['connection' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('status', SocialPostTarget::STATUS_SENT)
            ->whereNull('url')
            ->whereNotNull('remote_id')
            ->chunkById(100, function ($targets) use (&$filled, &$missing, $tenant) {
                foreach ($targets as $target) {
                    $organization = Organization::query()->withoutGlobalScopes()->find($target->organization_id);
                    if ($organization === null) {
                        continue;
                    }
                    // Each row inside its own tenant: a token renewal or the save needs it.
                    $url = $tenant->run($organization, fn () => $this->linkFor($target));
                    $this->line(($url ?? '-').'  '.$target->getKey());
                    if ($url === null) {
                        $missing++;

                        continue;
                    }
                    $filled++;
                    if (! $this->option('dry-run')) {
                        $tenant->run($organization, fn () => $target->forceFill(['url' => $url])->save());
                    }
                }
            });

        $this->info(($this->option('dry-run') ? 'Would fill ' : 'Filled ').$filled.'; no link for '.$missing.'.');

        return self::SUCCESS;
    }

    private function linkFor(SocialPostTarget $target): ?string
    {
        $connection = $target->connection;
        if ($connection === null) {
            return null;
        }

        $publisher = Publishers::for($connection->providerEnum());
        try {
            if ($publisher instanceof TikTokPublisher) {
                // An older post kept only its publish id: ask TikTok's status
                // read (no write) for the public post id it was given.
                $postId = $target->options['tiktok_post_id']
                    ?? TikTokPublisher::postIdFrom($publisher->status($connection, (string) $target->remote_id));

                return TikTokPublisher::videoUrl($connection, $postId);
            }

            return $publisher instanceof LinksToPosts
                ? $publisher->permalink($connection, (string) $target->remote_id)
                : null;
        } catch (Throwable $e) {
            $this->warn('  '.$e->getMessage());

            return null;
        }
    }
}
