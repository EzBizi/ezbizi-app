<?php

namespace App\Support\Leads;

use App\Models\Lead;
use App\Support\Settings\Lists\BusinessLists;

/**
 * A business's own lead statuses (Eve 12-03, EzAI 01a23c59: "implement the
 * lead statuses into EzBizi", Workiz › Settings › Lead Status).
 *
 * Each is a row of Settings › Lists `leads.statuses`: a name the business
 * picks, and which of EzBizi's eight built-in statuses it works like. The
 * built-in one stays in `leads.status`, so every tab, count and Unreplied rule
 * keeps working; `leads.status_key` says which of the business's rows it is.
 * A built-in row's key IS its built-in status, so renaming "Booked" to
 * "Scheduled" renames every booked lead with no write.
 */
final class LeadStatuses
{
    public const LIST = 'leads.statuses';

    /** What each built-in status is called before a business renames it. */
    public const KINDS = [
        Lead::STATUS_NEW => 'New',
        Lead::STATUS_BOOKED => 'Booked',
        Lead::STATUS_FOLLOW_UP => 'Follow Up',
        Lead::STATUS_COMPLETED => 'Completed',
        Lead::STATUS_LOST => 'Lost',
        Lead::STATUS_NOT_A_LEAD => 'Not a lead',
        Lead::STATUS_ARCHIVED => 'Archived',
        Lead::STATUS_JOB_APPLICANT => 'Job applicant',
    ];

    /** @return list<array{key: string, value: array{name: string, works_like: string}}> */
    public static function defaults(): array
    {
        return array_map(fn (string $kind, string $name) => ['key' => $kind, 'value' => ['name' => $name, 'works_like' => $kind]],
            array_keys(self::KINDS), self::KINDS);
    }

    /** @return list<array{key: string, name: string, kind: string}> the business's statuses, in its order */
    public static function all(): array
    {
        return array_values(array_filter(array_map(fn (array $r) => [
            'key' => (string) $r['key'],
            'name' => (string) ($r['value']['name'] ?? $r['key']),
            // Added with no "Works like" picked: an open lead.
            'kind' => (string) ($r['value']['works_like'] ?? Lead::STATUS_NEW),
        ], app(BusinessLists::class)->rows(self::LIST)), fn (array $s) => isset(self::KINDS[$s['kind']])));
    }

    /** The row a key names, or null. */
    public static function find(?string $key, ?array $all = null): ?array
    {
        foreach ($all ?? self::all() as $s) {
            if ($s['key'] === $key) {
                return $s;
            }
        }

        return null;
    }

    /** What a person calls this lead's status: its own row, else the first row working like its built-in one. */
    public static function nameOf(Lead $lead, ?array $all = null): string
    {
        $all ??= self::all();
        $row = self::find($lead->status_key, $all) ?? self::find($lead->status, $all);
        foreach ($row === null ? $all : [] as $s) {
            if ($s['kind'] === $lead->status) {
                return $s['name'];
            }
        }

        return $row['name'] ?? (self::KINDS[$lead->status] ?? (string) $lead->status);
    }

    /**
     * Put a lead on a row: its built-in status follows the row, and the row is
     * remembered unless it is the built-in one itself.
     *
     * @return bool false when the key is neither a row nor a built-in status
     */
    public static function apply(Lead $lead, string $key, ?array $all = null): bool
    {
        $row = self::find($key, $all);
        $kind = $row['kind'] ?? (isset(self::KINDS[$key]) ? $key : null);
        if ($kind === null) {
            return false;
        }
        $lead->status = $kind;
        $lead->status_key = isset(self::KINDS[$key]) ? null : $key;

        return true;
    }

    /** A row removed from the list: its leads go to $to (a row key), or keep only their built-in status. */
    public static function moveLeads(string $from, ?string $to): int
    {
        $target = $to === null ? null : self::find($to);
        if ($target === null) {
            return Lead::query()->where('status_key', $from)->update(['status_key' => null]);
        }

        return Lead::query()->where(fn ($q) => isset(self::KINDS[$from])
            ? $q->where('status', $from)->whereNull('status_key')
            : $q->where('status_key', $from))
            ->update(['status' => $target['kind'], 'status_key' => isset(self::KINDS[$target['key']]) ? null : $target['key']]);
    }
}
