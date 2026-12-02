<?php

use App\Support\Modules\PermissionCatalogue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ez AI's two modes (Jose 12-02): Assistant (Grok) for everyone who held the
 * old AI tab, Build (the EzBizi team) for those who held Ez AI until today
 * (Eve, Merav, Administrators). Threads already relayed to the team are Build.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ask_threads', function (Blueprint $table) {
            $table->string('mode', 12)->default('assistant')->after('title');
        });
        DB::table('ask_threads')->whereNotNull('status')->update(['mode' => 'build']);

        $grant = function (string $from, string $to) {
            $old = DB::table('permissions')->where('key', $from)->value('id');
            $roleIds = $old === null ? collect() : DB::table('permission_role')->where('permission_id', $old)->pluck('role_id');
            if ($roleIds->isEmpty()) {
                return;
            }
            $permission = app(PermissionCatalogue::class)->materialise($to);
            DB::table('permission_role')->insertOrIgnore(
                $roleIds->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $permission->id])->all()
            );
        };
        // Build first, from today's holders; then Assistant widens to the old AI tab's holders.
        $grant('ask_ezbizi.view', 'ask_ezbizi.build');
        $grant('ai_assistance.ai.view', 'ask_ezbizi.view');
    }

    public function down(): void
    {
        Schema::table('ask_threads', fn (Blueprint $t) => $t->dropColumn('mode'));
    }
};
