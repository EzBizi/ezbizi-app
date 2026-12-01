<?php

use App\Support\Modules\PermissionCatalogue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Jose 11-30 (row 75): "already disable it for Eve which is lead manager once
 * its implemented". tasks.open_locked goes to A-1 Group's Lead Manager role
 * (Eve's) and no other. A database without that role (tests, a fresh box) gets nothing.
 */
return new class extends Migration
{
    private const LEAD_MANAGER = '01a01b51-1955-7084-bf13-33df78db8dc6';

    public function up(): void
    {
        if (! DB::table('roles')->where('id', self::LEAD_MANAGER)->exists()) {
            return;
        }
        $permission = app(PermissionCatalogue::class)->materialise('tasks.open_locked');
        DB::table('permission_role')->insertOrIgnore(['role_id' => self::LEAD_MANAGER, 'permission_id' => $permission->id]);
    }

    // Deliberately empty: a later untick in Roles is Jose's decision, not a rollback's.
    public function down(): void {}
};
