<?php

use App\Support\Modules\PermissionCatalogue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fleet moved inside Inventory with two new pills, Assignments and Service
 * (Jose approved design 218, 2026-12-02). Every role that could open the
 * register gets both, or the lists would stay hidden until somebody found the
 * new checkboxes. On prod on 12-02 that is three roles (Lead Manager,
 * Accounting, Lead Accounting), each already holding Vehicles.
 */
return new class extends Migration
{
    public function up(): void
    {
        $viewId = DB::table('permissions')->where('key', 'fleet_management.vehicles.view')->value('id');
        if ($viewId === null) {
            return;
        }

        $roleIds = DB::table('permission_role')->where('permission_id', $viewId)->pluck('role_id');
        if ($roleIds->isEmpty()) {
            return;
        }

        foreach (['fleet_management.assignments.view', 'fleet_management.service.view'] as $tab) {
            $permission = app(PermissionCatalogue::class)->materialise($tab);

            DB::table('permission_role')->insertOrIgnore(
                $roleIds->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $permission->id])->all()
            );
        }
    }

    public function down(): void
    {
        // Empty on purpose, as the other tab grants are: revoking could undo a
        // deliberate grant made since.
    }
};
