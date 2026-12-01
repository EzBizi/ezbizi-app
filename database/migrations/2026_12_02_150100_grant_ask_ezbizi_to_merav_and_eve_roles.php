<?php

use App\Support\Modules\PermissionCatalogue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ask EzBizi is for Merav, Eve and Administrators (Jose, 2026-12-01). Each of
 * their roles has one holder on prod (Lead Accounting, Lead Manager), so the
 * role is the grant. Administrator already holds every key.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roleIds = DB::table('roles')->whereIn('name', ['Lead Manager', 'Lead Accounting'])->pluck('id');

        if ($roleIds->isEmpty()) {
            return;
        }

        $permission = app(PermissionCatalogue::class)->materialise('ai_assistance.ask.view');

        DB::table('permission_role')->insertOrIgnore(
            $roleIds->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $permission->id])->all()
        );
    }

    public function down(): void {}
};
