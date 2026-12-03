<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Settings › Lists › Job types (Eve, 2026-12-03), filled from each
 * organization's Workiz job types: one row per name across its branches, at
 * the lowest Workiz display order, its average length, active unless every
 * branch has it disabled. An organization that already has the list keeps it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $byOrg = DB::table('workiz_records')->where('type', 'job_type')->get(['organization_id', 'payload'])->groupBy('organization_id');
        foreach ($byOrg as $org => $records) {
            if (DB::table('business_list_items')->where('organization_id', $org)->where('list_key', 'jobs.types')->exists()) {
                continue;
            }
            $types = [];
            foreach ($records as $r) {
                $p = json_decode((string) $r->payload, true) ?: [];
                $name = trim((string) ($p['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $k = mb_strtolower($name);
                $t = $types[$k] ?? ['name' => $name, 'order' => PHP_INT_MAX, 'minutes' => 0, 'active' => false];
                $t['order'] = min($t['order'], (int) ($p['displayOrder'] ?? PHP_INT_MAX));
                $t['minutes'] = max($t['minutes'], (int) ($p['avgDuration'] ?? 0));
                $t['active'] = $t['active'] || ! ($p['disabled'] ?? false);
                $types[$k] = $t;
            }
            uasort($types, fn ($a, $b) => [$a['order'], $a['name']] <=> [$b['order'], $b['name']]);
            $sort = 0;
            foreach ($types as $t) {
                DB::table('business_list_items')->insert([
                    'id' => (string) Str::uuid7(), 'organization_id' => $org, 'list_key' => 'jobs.types',
                    'item_key' => $t['name'], 'value' => json_encode(['name' => $t['name'], 'minutes' => $t['minutes'], 'active' => $t['active']]),
                    'sort' => $sort++, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('business_list_items')->where('list_key', 'jobs.types')->delete();
    }
};
