<?php

namespace App\Support\Notifications;

use App\Models\DeviceToken;
use App\Models\Notification;
use Closure;
use Illuminate\Support\Collection;

/**
 * Which app on a person's phone a push goes to: exactly one per person per
 * platform (Jose 12-03: every push arrived once per installed app, EzBizi,
 * EzChat and EzTech each showing it, each badged).
 *
 * The specialist app when it is installed, else EzBizi:
 * chat (messages and chat calls) -> EzChat; field (a job's pushes) -> EzTech;
 * call -> EzCall; everything else -> EzBizi, or EzTech where it is the only
 * app (a technician's whole app).
 *
 * "Installed" is read per person and platform: the apps do not share an
 * install id. ponytail: an iPad with only EzBizi beside an iPhone with EzChat
 * gets no chat push; an install id the apps share would fix it.
 *
 * An app deleted from the phone keeps its token until Apple or Google says
 * so on a send; deliver() then hands the same push to the next app, and a
 * token not re-registered for STALE_DAYS (the apps register on every launch)
 * wins only when nothing fresher is there (Jose 12-03).
 */
final class PushRouting
{
    public const CHAT = 'chat';

    public const FIELD = 'field';

    public const CALL = 'call';

    public const GENERAL = 'general';

    public const STALE_DAYS = 30;

    private const PREFERENCE = [
        self::CHAT => ['ezchat', 'ezbizi'],
        self::FIELD => ['eztech', 'ezbizi'],
        self::CALL => ['ezcall', 'ezbizi'],
        self::GENERAL => ['ezbizi', 'eztech'],
    ];

    /**
     * @param  Collection<int, DeviceToken>  $devices
     * @return Collection<int, DeviceToken> the devices of the one app chosen per person and platform
     */
    public static function pick(Collection $devices, string $kind): Collection
    {
        $order = self::PREFERENCE[$kind];
        $since = now()->subDays(self::STALE_DAYS);

        return $devices
            ->groupBy(fn (DeviceToken $d) => self::key($d))
            ->flatMap(function (Collection $group) use ($order, $since) {
                $fresh = $group->filter(fn (DeviceToken $d) => $d->last_registered_at === null || $d->last_registered_at->gte($since));
                // Fresh tokens first; stale ones only when nothing fresher is there.
                foreach ([$fresh, $group] as $pool) {
                    foreach ($order as $app) {
                        $hit = $pool->filter(fn (DeviceToken $d) => ($d->app ?: 'ezbizi') === $app);
                        if ($hit->isNotEmpty()) {
                            return $hit->values();
                        }
                    }
                }

                return [];
            })
            ->values();
    }

    /**
     * Send to the app pick() chooses; where every token chosen for a person
     * and platform turned out dead on that send (the sender deletes it on
     * Apple's 410 or Google's UNREGISTERED), the same push goes to the next
     * app at once, so an uninstalled EzChat never swallows a message.
     *
     * @param  Collection<int, DeviceToken>  $devices  every token of the recipients
     * @param  Closure(Collection<int, DeviceToken>): mixed  $send
     */
    public static function deliver(Collection $devices, string $kind, Closure $send): void
    {
        $pool = $devices;
        // ponytail: three rounds covers the longest preference list.
        for ($round = 0; $round < 3 && $pool->isNotEmpty(); $round++) {
            $picked = self::pick($pool, $kind);
            if ($picked->isEmpty()) {
                return;
            }
            $send($picked);

            $ids = $picked->map(fn (DeviceToken $d) => $d->getKey())->all();
            $alive = DeviceToken::query()->withoutGlobalScopes()->whereKey($ids)->pluck('id')->all();
            $lost = $picked->groupBy(fn (DeviceToken $d) => self::key($d))
                ->filter(fn (Collection $group) => $group->every(fn (DeviceToken $d) => ! in_array($d->getKey(), $alive, true)))
                ->keys()->all();
            $pool = $pool->filter(fn (DeviceToken $d) => in_array(self::key($d), $lost, true)
                && ! in_array($d->getKey(), $ids, true));
        }
    }

    /** Unread bell rows: the badge of the app that is not EzChat. */
    public static function bellUnread(string $userId): int
    {
        return Notification::query()->withoutGlobalScopes()
            ->where('user_id', $userId)->whereNull('read_at')->count();
    }

    private static function key(DeviceToken $d): string
    {
        return $d->user_id.'|'.$d->platform;
    }
}
