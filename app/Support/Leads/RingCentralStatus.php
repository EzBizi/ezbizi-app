<?php

namespace App\Support\Leads;

use App\Models\User;
use App\Support\Notifications\NotificationDispatcher;
use App\Support\Settings\SettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Each RingCentral account's last Leads run, for Leads › Manage › Phone lines,
 * and the alert when one goes quiet while the others file (desk, 2026-11-30:
 * EverDoors' account was refused for 15 hours and nobody knew).
 *
 * ponytail: kept in the cache, not a table; a status line, not history.
 */
final class RingCentralStatus
{
    private const DAYS = 3;

    /** After one run of one account: $filed new calls, or the refusal it met. */
    public static function record(string $account, int $filed, ?string $error): void
    {
        $now = now();
        $was = self::get($account);
        Cache::put(self::key($account), [
            'ran_at' => $now->toIso8601String(),
            'read_at' => $error === null ? $now->toIso8601String() : ($was['read_at'] ?? null),
            'filed_at' => $filed > 0 ? $now->toIso8601String() : ($was['filed_at'] ?? null),
            'error' => $error,
        ], now()->addDays(self::DAYS));
        $day = self::key($account).':'.$now->toDateString();
        Cache::add($day, 0, now()->addDays(2));
        $filed > 0 && Cache::increment($day, $filed);
    }

    /** @return array{ran_at?: ?string, read_at?: ?string, filed_at?: ?string, error?: ?string, filed_today?: int} */
    public static function get(string $account): array
    {
        return (array) Cache::get(self::key($account), []) + ['filed_today' => (int) Cache::get(self::key($account).':'.now()->toDateString(), 0)];
    }

    /**
     * An admin alert, once a day per account, when inside business hours an
     * account has filed nothing for two hours while another of the business's
     * accounts filed in that time.
     *
     * @param  list<string>  $accounts
     */
    public static function alertQuiet(string $organizationId, array $accounts, array $names): void
    {
        if (count($accounts) < 2 || ! self::businessHoursFor($organizationId, 2)) {
            return;
        }
        $since = now()->subHours(2);
        $filedLately = fn (string $a) => ($at = self::get($a)['filed_at'] ?? null) !== null && CarbonImmutable::parse($at)->gte($since);
        $busy = array_filter($accounts, $filedLately);
        if ($busy === []) {
            return;
        }
        foreach (array_diff($accounts, $busy) as $quiet) {
            if (! Cache::add('leads-rc-quiet-alert:'.$quiet.':'.now()->toDateString(), true, now()->addDay())) {
                continue;
            }
            $status = self::get($quiet);
            $why = ($status['error'] ?? null) !== null ? ' RingCentral said: '.$status['error'] : '';
            $admins = User::query()->where('organization_id', $organizationId)->where('is_active', true)
                ->whereHas('role', fn ($q) => $q->where('is_administrator', true))->get();
            foreach ($admins as $admin) {
                app(NotificationDispatcher::class)->dispatch(
                    title: 'RingCentral calls stopped reaching Leads',
                    body: ($names[$quiet] ?? 'A RingCentral account').' has filed no calls into Leads for over 2 hours while the others still do.'.$why,
                    onlyTo: $admin,
                    source: 'system',
                    inAppOnly: true,
                );
            }
        }
    }

    /** Whether now and $hours ago both fall inside the business's hours (Business hours, leads.office_hours, its time zone). */
    private static function businessHoursFor(string $organizationId, int $hours): bool
    {
        $zone = (string) (SettingsResolver::forOrganization('timezone', $organizationId) ?: config('app.timezone'));
        if (SettingsResolver::forOrganization('leads.office_always_open', $organizationId)) {
            return true;
        }
        $week = (array) SettingsResolver::forOrganization('leads.office_hours', $organizationId);
        $open = function (CarbonImmutable $at) use ($week): bool {
            $day = $week[strtolower($at->englishDayOfWeek)] ?? null;

            return is_array($day) && $at->format('H:i') >= (string) $day['open'] && $at->format('H:i') < (string) $day['close'];
        };
        $now = CarbonImmutable::now($zone);

        return $open($now) && $open($now->subHours($hours)) && $now->isSameDay($now->subHours($hours));
    }

    private static function key(string $account): string
    {
        return 'leads-rc-status:'.$account;
    }
}
