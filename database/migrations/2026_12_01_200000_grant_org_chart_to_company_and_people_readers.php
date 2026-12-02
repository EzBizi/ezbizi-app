<?php

use App\Support\Modules\PermissionCatalogue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Company retired into HR › People › Org chart (design 219 option A, Jose
 * 2026-12-01). Every role that could read Company's Ownership, or HR's people,
 * gets hr.org_chart.view, so nobody loses the tree they could see. The
 * company.* rows go inert: the registry no longer declares them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sources = DB::table('permissions')
            ->whereIn('key', ['company.view', 'company.ownership.view', 'hr.records.view'])
            ->pluck('id');

        if ($sources->isEmpty()) {
            return;
        }

        $roleIds = DB::table('permission_role')
            ->whereIn('permission_id', $sources)
            ->distinct()
            ->pluck('role_id');

        if ($roleIds->isEmpty()) {
            return;
        }

        // materialise() rather than a select: on a fresh database the row
        // does not exist until `ezbizi:sync-permissions` runs.
        $permission = app(PermissionCatalogue::class)->materialise('hr.org_chart.view');

        // insertOrIgnore: a role may already hold it, or this may run twice.
        DB::table('permission_role')->insertOrIgnore(
            $roleIds->map(fn ($roleId) => [
                'role_id' => $roleId,
                'permission_id' => $permission->id,
            ])->all()
        );
    }

    public function down(): void
    {
        // Deliberately empty: revoking wholesale would overwrite any role an
        // administrator narrowed since. Undeclared keys go inert on rollback.
    }
};
