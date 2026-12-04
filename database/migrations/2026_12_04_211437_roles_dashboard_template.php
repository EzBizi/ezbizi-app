<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each role's default dashboard template (Jose, 2026-12-04: "set a default
 * dashboard template for each role, they can change it later or choose
 * another"). A person with no saved layout gets their role's template; their
 * own layout always wins. Null keeps the standard layout.
 *
 * A-1 Group is seeded by role name with the desk's mapping. Its roles were
 * dumped before this ran (Dashboard session scratchpad,
 * a1-roles-dump-2026-12-04.json, 25 rows).
 */
return new class extends Migration
{
    private const A1 = '019fd712-74fd-712c-b179-fd88052cc371';

    private const SEED = [
        'owner' => ['Administrator', 'Chief Operating Officer', 'General Manager', 'Local Manager', 'Project Manager', 'Accounting', 'Lead Accounting'],
        'office' => ['Dispatcher', 'Remote Dispatcher', 'Digital Lead Dispatcher', 'Dispatch Supervisor', 'Dispatch Manager', 'Customer Relations Specialist', 'Customer Relations Manager', 'Pipeline Coordinator'],
        'field' => ['Technician', 'Field Manager', 'Field Operations Manager', 'Remote Field Manager'],
        'sales' => ['Sales', 'Marketing', 'Lead Manager'],
        'people' => ['Recruiter', 'Training'],
    ];

    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->string('dashboard_template', 32)->nullable();
        });

        foreach (self::SEED as $template => $names) {
            DB::table('roles')
                ->where('organization_id', self::A1)
                ->whereIn('name', $names)
                ->update(['dashboard_template' => $template]);
        }
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('dashboard_template');
        });
    }
};
