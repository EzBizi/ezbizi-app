<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Settings › Lists › Job custom fields (Eve, 2026-12-03), filled from each
 * organization's Workiz job custom fields: one row per name across its
 * branches, their choices and job types together, required if any branch
 * requires it. An organization that already has the list keeps it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $byOrg = DB::table('workiz_records')->where('type', 'custom_field')->get(['organization_id', 'payload'])->groupBy('organization_id');
        foreach ($byOrg as $org => $records) {
            if (DB::table('business_list_items')->where('organization_id', $org)->where('list_key', 'jobs.custom_fields')->exists()) {
                continue;
            }
            $fields = [];
            foreach ($records as $r) {
                $p = json_decode((string) $r->payload, true) ?: [];
                $name = trim((string) ($p['name'] ?? ''));
                if ($name === '' || strtoupper((string) ($p['entityType'] ?? 'JOB')) !== 'JOB') {
                    continue;
                }
                $k = mb_strtolower($name);
                $f = $fields[$k] ?? ['name' => $name, 'type' => 'text', 'options' => [], 'types' => [], 'required' => false, 'pos' => PHP_INT_MAX];
                $type = mb_strtolower((string) ($p['type'] ?? ''));
                $f['type'] = str_contains($type, 'drop') ? 'dropdown' : (str_contains($type, 'file') ? 'files' : $f['type']);
                $f['options'] = array_values(array_unique([...$f['options'], ...array_map('trim', (array) ($p['options'] ?? []))]));
                $f['types'] = array_values(array_unique([...$f['types'], ...array_map(fn ($t) => trim((string) ($t['name'] ?? '')), (array) ($p['jobTypes'] ?? []))]));
                $f['required'] = $f['required'] || (bool) ($p['required'] ?? false);
                $f['pos'] = min($f['pos'], (int) ($p['position'] ?? PHP_INT_MAX));
                $fields[$k] = $f;
            }
            uasort($fields, fn ($a, $b) => [$a['pos'], $a['name']] <=> [$b['pos'], $b['name']]);
            $sort = 0;
            foreach ($fields as $f) {
                DB::table('business_list_items')->insert([
                    'id' => (string) Str::uuid7(), 'organization_id' => $org, 'list_key' => 'jobs.custom_fields', 'item_key' => $f['name'],
                    'value' => json_encode(['name' => $f['name'], 'type' => $f['type'], 'options' => implode(' | ', array_filter($f['options'])),
                        'job_types' => implode(' | ', array_filter($f['types'])), 'required' => $f['required']]),
                    'sort' => $sort++, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('business_list_items')->where('list_key', 'jobs.custom_fields')->delete();
    }
};
