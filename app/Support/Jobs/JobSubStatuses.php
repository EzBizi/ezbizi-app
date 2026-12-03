<?php

namespace App\Support\Jobs;

use App\Support\Settings\Lists\BusinessLists;

/**
 * Job sub-statuses as Workiz keeps them (Eve, 2026-12-03): Settings › Lists ›
 * Job sub-statuses, each under its status with a colour, in display order;
 * seeded from Workiz. A job set to Canceled must say which one.
 */
final class JobSubStatuses
{
    public const LIST = 'jobs.sub_statuses';

    /** @return list<array{name: string, status: string, colour: string}> */
    public static function all(): array
    {
        return collect(app(BusinessLists::class)->rows(self::LIST))->sortBy('sort')
            ->map(fn (array $r) => ['name' => trim((string) ($r['value']['name'] ?? $r['key'])),
                'status' => trim((string) ($r['value']['status'] ?? '')), 'colour' => (string) ($r['value']['colour'] ?? '')])
            ->filter(fn (array $s) => $s['name'] !== '')->values()->all();
    }

    /** Canceled, Cancelled, "Canceled by client": one family. */
    public static function sameStatus(string $a, string $b): bool
    {
        $n = fn (string $s) => str_replace('cancelled', 'canceled', mb_strtolower(trim($s)));

        return $n($a) === $n($b) || (str_contains($n($a), 'cancel') && str_contains($n($b), 'cancel'));
    }

    /** @return list<string> the sub-statuses listed under [status] */
    public static function for(string $status): array
    {
        return collect(self::all())->filter(fn (array $s) => self::sameStatus($s['status'], $status))->pluck('name')->values()->all();
    }

    /** Moving to a cancel status needs one of its listed reasons (none listed: no rule). */
    public static function reasonMissing(string $status, ?string $subStatus): bool
    {
        if (! str_contains(mb_strtolower($status), 'cancel')) {
            return false;
        }
        $reasons = self::for($status);

        return $reasons !== [] && ! in_array(mb_strtolower(trim((string) $subStatus)), array_map('mb_strtolower', $reasons), true);
    }
}
