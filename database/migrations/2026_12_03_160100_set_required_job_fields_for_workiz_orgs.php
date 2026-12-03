<?php

use App\Models\Organization;
use App\Support\Jobs\JobRequirements;
use App\Support\Settings\SettingsResolver;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Required fields for new jobs (Eve, 2026-12-03): an organization that books
 * into Workiz gets the switches Workiz has, A-1's values; everyone else keeps
 * them off. One that already set any is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $orgs = DB::table('workiz_records')->where('type', 'job_type')->distinct()->pluck('organization_id');
        foreach (Organization::query()->withoutGlobalScopes()->whereIn('id', $orgs)->get() as $org) {
            if (DB::table('settings')->where('organization_id', $org->id)->where('key', 'like', 'jobs.require.%')->exists()) {
                continue;
            }
            app(TenantContext::class)->run($org, function () use ($org) {
                foreach (JobRequirements::FIELDS as $field => [, $on]) {
                    app(SettingsResolver::class)->set('jobs.require.'.$field, $org, $on);
                }
            });
        }
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'like', 'jobs.require.%')->delete();
    }
};
