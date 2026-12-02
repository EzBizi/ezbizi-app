<?php

use App\Support\Modules\PermissionCatalogue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ask EzBizi left AI Assistance for its own module (Jose 2026-12-01). Every
 * role that held the tab (Lead Manager, Lead Accounting) holds the module;
 * the old key goes inert.
 */
return new class extends Migration
{
    public function up(): void
    {
        $old = DB::table('permissions')->where('key', 'ai_assistance.ask.view')->value('id');
        $roleIds = $old === null ? collect() : DB::table('permission_role')->where('permission_id', $old)->pluck('role_id');
        if ($roleIds->isEmpty()) {
            return;
        }

        $permission = app(PermissionCatalogue::class)->materialise('ask_ezbizi.view');
        DB::table('permission_role')->insertOrIgnore(
            $roleIds->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $permission->id])->all()
        );
    }

    public function down(): void {}
};
