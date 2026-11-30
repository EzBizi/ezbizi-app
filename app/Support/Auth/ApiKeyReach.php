<?php

namespace App\Support\Auth;

use App\Models\User;
use App\Support\Modules\ModuleDefinition;
use App\Support\Modules\ModuleRegistry;

/**
 * What an API key can actually reach, module by module and tab by tab
 * (suggestion 01a1eaee, Rodrigo 11-17).
 *
 * The owner's role decides which tabs open and whether the module writes; the
 * key's level (capped by the role today, {@see ApiKey::effectiveLevel()}) can
 * only take writing away. A Viewer key therefore never shows "edit".
 */
final class ApiKeyReach
{
    /**
     * @return list<array{module: string, label: string, tabs: list<array{key: string, label: string, access: string}>}>
     */
    public static function for(User $user, ?string $level): array
    {
        if ($level === null) {
            return [];
        }

        $keyWrites = $level !== 'viewer';
        $reach = [];

        foreach (app(ModuleRegistry::class)->all() as $module) {
            if ($module->rolesGroup === ModuleDefinition::ROLES_OMIT) {
                continue;
            }

            $access = $keyWrites && self::roleWrites($user, $module) ? 'edit' : 'read';
            $tabs = [];

            foreach ($module->tabs as $tab) {
                if ($user->hasPermission("{$module->key}.{$tab->action()}")) {
                    $tabs[] = ['key' => $tab->key, 'label' => $tab->label, 'access' => $access];
                }
            }

            // A module without tabs is one screen: its own view is the tab.
            if ($module->tabs === [] && $user->hasPermission("{$module->key}.view")) {
                $tabs[] = ['key' => $module->key, 'label' => $module->label, 'access' => $access];
            }

            if ($tabs !== []) {
                $reach[] = ['module' => $module->key, 'label' => $module->label, 'tabs' => $tabs];
            }
        }

        return $reach;
    }

    private static function roleWrites(User $user, ModuleDefinition $module): bool
    {
        foreach ($module->actions as $action) {
            if (in_array($action, ModuleDefinition::READ_ONLY_ACTIONS, true) || str_ends_with($action, '.view')) {
                continue;
            }
            if ($user->hasPermission("{$module->key}.{$action}")) {
                return true;
            }
        }

        return false;
    }
}
