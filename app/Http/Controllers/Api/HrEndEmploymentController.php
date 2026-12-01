<?php

namespace App\Http\Controllers\Api;

use App\Models\EmploymentEvent;
use App\Models\User;
use App\Support\Hr\EndEmployment;
use App\Support\Modules\PermissionCatalogue;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** POST/DELETE hr/people/{user}/end-employment (UI spec 2026-12-01 §2). */
class HrEndEmploymentController extends Controller
{
    public function __construct(
        private readonly EndEmployment $ending,
        private readonly PermissionCatalogue $catalogue,
        private readonly TenantContext $tenant,
    ) {}

    public function store(Request $request, User $user): JsonResponse
    {
        $actor = $this->guard($request, $user);

        $in = $request->validate([
            'last_day' => ['required', 'date'],
            'type' => ['required', Rule::in(EmploymentEvent::END_TYPES)],
            'reason' => ['nullable', 'string', 'max:100'],
            'rehire' => ['nullable', 'boolean'],
            'reassign_to' => ['nullable', 'uuid', Rule::notIn([$user->id]), Rule::exists('users', 'id')
                ->where('organization_id', $this->tenant->idOrFail())->where('is_active', true)],
            'start_offboarding' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! $user->is_active || EndEmployment::pending($user) !== null) {
            throw ValidationException::withMessages(['last_day' => 'Their employment already has an end.']);
        }

        $this->ending->schedule($user, $in, $actor);

        return response()->json(['data' => ['ending' => self::ending($user->fresh()), 'is_active' => (bool) $user->fresh()->is_active]]);
    }

    /** Withdraw a last day still ahead. Offboarding steps already given stay; HR closes them. */
    public function destroy(Request $request, User $user): JsonResponse
    {
        $this->guard($request, $user);
        $pending = EndEmployment::pending($user);
        abort_if($pending === null, 404);
        $pending->delete();

        return response()->json(['data' => ['ending' => null]]);
    }

    /** `ending` for the person payload: {last_day, type, rehire} or null. */
    public static function ending(User $user): ?array
    {
        $e = EndEmployment::pending($user);

        return $e === null ? null : [
            'last_day' => $e->occurred_on->toDateString(), 'type' => $e->end_type, 'rehire' => $e->rehire_eligible,
        ];
    }

    private function guard(Request $request, User $user): User
    {
        $this->authorize('update', $user);
        $actor = $request->user();
        if ($actor->is($user)) {
            throw ValidationException::withMessages(['last_day' => 'You cannot end your own employment here. Ask a colleague in HR.']);
        }
        if ($user->role !== null && ! $this->catalogue->mayAssignRole($actor, $user->role)) {
            throw ValidationException::withMessages(['last_day' => 'Only somebody who could give them their role can end their employment. An administrator can.']);
        }

        return $actor;
    }
}
