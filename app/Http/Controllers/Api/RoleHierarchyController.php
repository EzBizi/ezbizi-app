<?php

namespace App\Http\Controllers\Api;

use App\Models\Role;
use App\Models\RoleTitle;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Roles › Hierarchy (Jose, 2026-12-04): each role answers to one other role,
 * to a title of one, or to nobody. Titles sit under one role. Display only:
 * nothing here grants, routes or is read by a permission.
 */
class RoleHierarchyController extends Controller
{
    /** Every active member may read it: roles, titles, and names + avatars only. */
    public function show(): JsonResponse
    {
        return response()->json($this->payload());
    }

    /** Body: {name}. */
    public function storeTitle(Request $request, Role $role): JsonResponse
    {
        $this->authorize('arrange', Role::class);
        $name = trim($request->validate(['name' => ['required', 'string', 'max:80']])['name']);

        if (RoleTitle::query()->where('role_id', $role->id)->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => 'This role already has that title.']);
        }
        RoleTitle::create(['organization_id' => $role->organization_id, 'role_id' => $role->id, 'name' => $name]);

        return response()->json($this->payload(), 201);
    }

    /** Roles under it move up to its role; people lose the title (FK nulls). */
    public function destroyTitle(RoleTitle $title): JsonResponse
    {
        $this->authorize('arrange', Role::class);
        $title->delete();

        return response()->json($this->payload());
    }

    /**
     * Body: {links: {roleId: parentRoleId|null}, title_links: {roleId: titleId|null}}.
     * Roles not named keep theirs. A title link also sets the role link to the
     * title's role, so the cycle check below covers both.
     */
    public function update(Request $request): JsonResponse
    {
        $this->authorize('arrange', Role::class);

        $body = $request->validate(['links' => ['array'], 'title_links' => ['array']]);
        $links = $body['links'] ?? [];
        $titleLinks = $body['title_links'] ?? [];
        if ($links === [] && $titleLinks === []) {
            throw ValidationException::withMessages(['links' => 'Nothing to change.']);
        }

        // Tenant-scoped: another organization's id is simply not here.
        $parents = Role::query()->pluck('reports_to_role_id', 'id')->all();
        $titleRoles = RoleTitle::query()->pluck('role_id', 'id')->all();

        foreach ($titleLinks as $id => $title) {
            if ($title !== null && ! array_key_exists($title, $titleRoles)) {
                throw ValidationException::withMessages(['title_links' => 'That title does not exist.']);
            }
            $links[$id] = $title !== null ? $titleRoles[$title] : ($links[$id] ?? $parents[$id] ?? null);
        }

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

        DB::transaction(function () use ($links, $titleLinks) {
            foreach ($links as $id => $parent) {
                Role::query()->whereKey($id)->update([
                    'reports_to_role_id' => $parent,
                    'reports_to_title_id' => $titleLinks[$id] ?? null,
                ]);
            }
        });

        return response()->json($this->payload());
    }

    private function payload(): array
    {
        $people = User::query()->where('is_active', true)->whereNotNull('role_id')
            ->with('roleTitle')->orderBy('name')->get();

        return [
            'data' => Role::query()->orderBy('name')->get()->map(fn (Role $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'reports_to' => $r->reports_to_role_id,
                'reports_to_title' => $r->reports_to_title_id,
                'users_count' => $people->where('role_id', $r->id)->count(),
            ])->all(),
            'titles' => RoleTitle::query()->orderBy('name')->get()
                ->map(fn (RoleTitle $t) => ['id' => $t->id, 'role_id' => $t->role_id, 'name' => $t->name])->all(),
            // Names and avatars only: never contact details.
            'people' => $people->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'role_id' => $u->role_id,
                'title_id' => $u->titleName() === null ? null : $u->role_title_id,
                'has_avatar' => $u->avatar_path !== null,
                'avatar_version' => $u->avatar_path === null ? null : substr(md5($u->avatar_path), 0, 12),
            ])->values()->all(),
        ];
    }
}
