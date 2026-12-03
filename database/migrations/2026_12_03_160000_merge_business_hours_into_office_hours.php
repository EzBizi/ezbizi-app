<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ops.business_hours merged into Business hours, leads.office_hours (Eve,
 * EzAI 01a23c58, 2026-12-03): a place that set the old one and not the new
 * one keeps its week; then the old rows go.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('settings')->where('key', 'ops.business_hours')->get() as $row) {
            $has = DB::table('settings')->where('key', 'leads.office_hours')
                ->where('scope_type', $row->scope_type)->where('scope_id', $row->scope_id)->exists();
            if (! $has) {
                $copy = (array) $row;
                unset($copy['id']);
                $copy['key'] = 'leads.office_hours';
                if (is_string($row->id) || $row->id === null) {
                    $copy['id'] = (string) \Illuminate\Support\Str::uuid7();
                }
                DB::table('settings')->insert($copy);
            }
        }
        DB::table('settings')->where('key', 'ops.business_hours')->delete();
    }
};
