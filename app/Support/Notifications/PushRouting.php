<?php

namespace App\Support\Notifications;

use App\Models\DeviceToken;
use App\Models\Notification;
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
 */
final class PushRouting
{
    public const CHAT = 'chat';

    public const FIELD = 'field';

    public const CALL = 'call';

    public const GENERAL = 'general';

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

        return $devices
            ->groupBy(fn (DeviceToken $d) => $d->user_id.'|'.$d->platform)
            ->flatMap(function (Collection $group) use ($order) {
                foreach ($order as $app) {
                    $hit = $group->filter(fn (DeviceToken $d) => ($d->app ?: 'ezbizi') === $app);
                    if ($hit->isNotEmpty()) {
                        return $hit->values();
                    }
                }

                return [];
            })
            ->values();
    }

    /** Unread bell rows: the badge of the app that is not EzChat. */
    public static function bellUnread(string $userId): int
    {
        return Notification::query()->withoutGlobalScopes()
            ->where('user_id', $userId)->whereNull('read_at')->count();
    }
}
