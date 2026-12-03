<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Settings › Lists › Job sub-statuses (Eve, 2026-12-03), filled from each
 * organization's Workiz sub-statuses: one row per name under its status, in
 * Workiz's order, Workiz's colour names as hex. One that already has the
 * list keeps it.
 */
return new class extends Migration
{
    private const COLOURS = ['denim' => '#1F4E8C', 'crimson' => '#B3123B', 'yellow' => '#E0B400', 'azure' => '#2F8FD8', 'red' => '#D93025',
        'cerise' => '#C2185B', 'anthracite' => '#37474F', 'silver' => '#9AA0A6', 'green' => '#188038', 'orange' => '#E8710A',
        'purple' => '#7B1FA2', 'blue' => '#1A73E8', 'grey' => '#80868B', 'gray' => '#80868B', 'pink' => '#E91E63', 'teal' => '#00897B'];

    public function up(): void
    {
        $byOrg = DB::table('workiz_records')->where('type', 'sub_status')->orderBy('id')->get(['organization_id', 'payload'])->groupBy('organization_id');
        foreach ($byOrg as $org => $records) {
            if (DB::table('business_list_items')->where('organization_id', $org)->where('list_key', 'jobs.sub_statuses')->exists()) {
                continue;
            }
            $rows = [];
            foreach ($records as $r) {
                $p = json_decode((string) $r->payload, true) ?: [];
                $name = trim((string) ($p['name'] ?? ''));
                if ($name === '' || isset($rows[mb_strtolower($name)])) {
                    continue;
                }
                $colour = mb_strtolower(trim((string) ($p['color'] ?? '')));
                $rows[mb_strtolower($name)] = ['name' => $name, 'status' => trim((string) ($p['parentName'] ?? '')),
                    'colour' => self::COLOURS[$colour] ?? (preg_match('/^#[0-9a-f]{6}$/i', $colour) ? strtoupper($colour) : '')];
            }
            $sort = 0;
            foreach ($rows as $row) {
                DB::table('business_list_items')->insert([
                    'id' => (string) Str::uuid7(), 'organization_id' => $org, 'list_key' => 'jobs.sub_statuses', 'item_key' => $row['name'],
                    'value' => json_encode($row), 'sort' => $sort++, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('business_list_items')->where('list_key', 'jobs.sub_statuses')->delete();
    }
};
