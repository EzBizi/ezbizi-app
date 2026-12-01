<?php

use App\Support\Modules\PermissionCatalogue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * My Info (design 218, Jose 2026-12-01): everyone's own record, so EVERY role
 * gets hr.my_info.view. A role that held no HR grant before now reaches Human
 * Resources with that one tab, which reads only GET /hr/me.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roleIds = DB::table('roles')->pluck('id');

        if ($roleIds->isEmpty()) {
            return;
        }

        // materialise() rather than a select: on a fresh database the row
        // does not exist until `ezbizi:sync-permissions` runs.
        $permission = app(PermissionCatalogue::class)->materialise('hr.my_info.view');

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
