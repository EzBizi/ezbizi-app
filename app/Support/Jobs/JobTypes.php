<?php

namespace App\Support\Jobs;

use App\Support\Settings\Lists\BusinessLists;

/**
 * The organization's job types (Eve, 2026-12-03, as Workiz's Settings › Job
 * types): Settings › Lists › Job types, one row each with its name, default
 * length in minutes and an Active switch; the row order is the display order.
 * Seeded from the branches' Workiz lists. A Workiz branch still books only
 * the types its own account has; this list orders, hides and times them.
 */
final class JobTypes
{
    public const LIST = 'jobs.types';

    /** @return list<array{name: string, minutes: int, active: bool}> in display order */
    public static function all(): array
    {
        return collect(app(BusinessLists::class)->rows(self::LIST))->sortBy('sort')
            ->map(fn (array $r) => ['name' => trim((string) ($r['value']['name'] ?? $r['key'])),
                'minutes' => (int) ($r['value']['minutes'] ?? 0), 'active' => (bool) ($r['value']['active'] ?? true)])
            ->filter(fn (array $t) => $t['name'] !== '')->values()->all();
    }

    /**
     * [names] (a branch's own, or null for the list itself) in display order,
     * without the inactive; a name the list does not know keeps its place last.
     *
     * @param  list<string>|null  $names
     * @return list<string>
     */
    public static function arrange(?array $names): array
    {
        $list = self::all();
        $key = fn (string $n) => mb_strtolower(trim($n));
        $order = collect($list)->mapWithKeys(fn (array $t, int $i) => [$key($t['name']) => [$i, $t['active']]]);
        if ($names === null || $names === []) {
            return collect($list)->where('active', true)->pluck('name')->values()->all();
        }

        // Unknown names keep the order they came in (most used first), after the list's.
        return collect($names)->values()->reject(fn (string $n) => ($order[$key($n)][1] ?? true) === false)
            ->sortBy(fn (string $n, int $i) => [$order[$key($n)][0] ?? PHP_INT_MAX, $i])->values()->all();
    }

    /** @return array<string, int> name => default length in minutes, for those that have one */
    public static function minutes(): array
    {
        return collect(self::all())->filter(fn (array $t) => $t['minutes'] > 0)->mapWithKeys(fn (array $t) => [$t['name'] => $t['minutes']])->all();
    }
}
