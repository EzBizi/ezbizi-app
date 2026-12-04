<?php

namespace App\Http\Controllers\Api;

use App\Models\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Settings › Roles › Hierarchy (Jose, 2026-12-04): each role answers to one
 * other role or to nobody. Display only: it grants and routes nothing.
 */
class RoleHierarchyController extends Controller
{
    public function show(): JsonResponse
    {
        $this->authorize('viewAny', Role::class);

        return response()->json(['data' => $this->rows()]);
    }

    /** Body: {links: {roleId: parentRoleId|null, ...}}; roles not named keep theirs. */
    public function update(Request $request): JsonResponse
    {
        $this->authorize('arrange', Role::class);

        $links = $request->validate(['links' => ['required', 'array']])['links'];

        // Tenant-scoped: another organization's id is simply not here.
        $parents = Role::query()->pluck('reports_to_role_id', 'id')->all();

        foreach ($links as $id => $parent) {
            if (! array_key_exists($id, $parents) || ($parent !== null && ! array_key_exists($parent, $parents))) {
                throw ValidationException::withMessages(['links' => 'One of these roles does not exist.']);
            }
            $parents[$id] = $parent;
        }

        // No role may end up above itself.
        foreach (array_keys($links) as $id) {
            $seen = [];
            for ($at = $id; $at !== null; $at = $parents[$at]) {
                if (isset($seen[$at])) {
                    throw ValidationException::withMessages(['links' => 'A role cannot report to itself or to one of its own reports.']);
                }
                $seen[$at] = true;
            }
        }

        DB::transaction(function () use ($links) {
            foreach ($links as $id => $parent) {
                Role::query()->whereKey($id)->update(['reports_to_role_id' => $parent]);
            }
        });

        return response()->json(['data' => $this->rows()]);
    }

    /** @return list<array{id: string, name: string, reports_to: ?string, users_count: int}> */
    private function rows(): array
    {
        return Role::query()->withCount('users')->orderBy('name')->get()
            ->map(fn (Role $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'reports_to' => $r->reports_to_role_id,
                'users_count' => $r->users_count,
            ])->all();
    }
}
