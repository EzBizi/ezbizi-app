<?php

namespace App\Http\Controllers\Api;

use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Models\VehiclePayment;
use App\Models\VehicleServiceVisit;
use App\Support\Fleet\FleetSummary;
use App\Support\Inventory\InventoryVisibility;
use App\Support\Scoping\ViewScope;
use App\Support\Time\ViewTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Fleet's two whole-fleet lists inside Inventory › Fleet (design 218, F1):
 * every assignment and every service visit across the vehicles the caller can
 * see. Same visibility as the vehicle list: InventoryVisibility + ViewScope.
 */
class FleetListsController extends Controller
{
    /** GET /api/v1/fleet/assignments?q=&status=current|past|all&page= */
    public function assignments(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Vehicle::class);
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'status' => ['nullable', 'in:current,past,all'],
            'per_page' => ['nullable', 'integer'],
        ]);

        $query = VehicleAssignment::query()
            ->whereIn('vehicle_id', $this->visibleVehicleIds($request))
            ->with(['vehicle.company:id,name', 'vehicle.franchise:id,name', 'user:id,name']);

        match ($input['status'] ?? 'all') {
            'current' => $query->whereNull('released_at'),
            'past' => $query->whereNotNull('released_at'),
            default => null,
        };

        if (filled($input['q'] ?? null)) {
            $like = '%'.trim($input['q']).'%';
            $query->where(fn (Builder $q) => $q
                ->whereHas('vehicle', fn (Builder $v) => $this->vehicleMatches($v, $like))
                ->orWhereHas('user', fn (Builder $u) => $u->where('name', 'like', $like)));
        }

        $page = $query->orderByDesc('assigned_at')->paginate($this->perPage($input));

        return response()->json([
            'data' => collect($page->items())->map(fn (VehicleAssignment $a) => [
                'id' => $a->id,
                'vehicle' => $this->vehicle($a->vehicle),
                'driver' => $a->user?->name,
                'from' => $a->assigned_at?->toIso8601String(),
                'to' => $a->released_at?->toIso8601String(),
                'company' => $a->vehicle?->company?->name,
                'branch' => $a->vehicle?->franchise?->name,
            ]),
            'meta' => $this->pageMeta($page),
        ]);
    }

    /**
     * GET /api/v1/fleet/service?q=&status=overdue|due_soon|done|all&page=
     *
     * A visit's status: the newest visit of a vehicle speaks for its next
     * service (overdue / due_soon by the fleet.soon_* settings, else done);
     * every older visit is done. `cost` is the payments linked to the visit,
     * and only with financials - absent without, never 0.
     */
    public function service(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Vehicle::class);
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'status' => ['nullable', 'in:overdue,due_soon,done,all'],
            'per_page' => ['nullable', 'integer'],
        ]);

        $user = $request->user();
        $today = Carbon::now(ViewTimezone::forUser($user))->toDateString();
        $soon = Carbon::now(ViewTimezone::forUser($user))->addDays(FleetSummary::soonDays($user))->toDateString();
        $margin = FleetSummary::soonMiles($user);

        $overdue = fn (Builder $v) => $v->where(fn (Builder $q) => $q
            ->where(fn (Builder $d) => $d->whereNotNull('next_service_on')->whereDate('next_service_on', '<', $today))
            ->orWhere(fn (Builder $m) => $m->whereNotNull('next_service_miles')->whereNotNull('odometer_miles')
                ->whereColumn('odometer_miles', '>=', 'next_service_miles')));
        $dueSoon = fn (Builder $v) => $v->where(fn (Builder $q) => $q
            ->where(fn (Builder $d) => $d->whereNotNull('next_service_on')->whereDate('next_service_on', '<=', $soon))
            ->orWhere(fn (Builder $m) => $m->whereNotNull('next_service_miles')->whereNotNull('odometer_miles')
                ->whereRaw('odometer_miles >= next_service_miles - ?', [$margin])))
            ->whereNot(fn (Builder $n) => $overdue($n));

        // The newest visit per vehicle (ties broken by id, so exactly one).
        $newest = fn (Builder $q) => $q->whereNotExists(fn ($later) => $later
            ->from('vehicle_service_visits as later')
            ->whereColumn('later.vehicle_id', 'vehicle_service_visits.vehicle_id')
            ->where(fn ($w) => $w
                ->whereColumn('later.occurred_on', '>', 'vehicle_service_visits.occurred_on')
                ->orWhere(fn ($t) => $t
                    ->whereColumn('later.occurred_on', 'vehicle_service_visits.occurred_on')
                    ->whereColumn('later.id', '>', 'vehicle_service_visits.id'))));

        $query = VehicleServiceVisit::query()
            ->whereIn('vehicle_id', $this->visibleVehicleIds($request))
            ->with('vehicle');

        match ($input['status'] ?? 'all') {
            'overdue' => $newest($query)->whereHas('vehicle', $overdue),
            'due_soon' => $newest($query)->whereHas('vehicle', $dueSoon),
            'done' => $query->where(fn (Builder $q) => $q
                ->whereNot(fn (Builder $n) => $newest($n))
                ->orWhere(fn (Builder $l) => $newest($l)->whereHas('vehicle', fn (Builder $v) => $v
                    ->whereNot(fn (Builder $n) => $overdue($n))
                    ->whereNot(fn (Builder $n) => $dueSoon($n))))),
            default => null,
        };

        if (filled($input['q'] ?? null)) {
            $like = '%'.trim($input['q']).'%';
            $query->where(fn (Builder $q) => $q
                ->whereHas('vehicle', fn (Builder $v) => $this->vehicleMatches($v, $like))
                ->orWhere('kind', 'like', $like)
                ->orWhere('notes', 'like', $like)
                ->orWhere('performed_by', 'like', $like));
        }

        $page = $query->orderByDesc('occurred_on')->orderByDesc('id')->paginate($this->perPage($input));
        $visits = collect($page->items());

        $newestIds = VehicleServiceVisit::query()
            ->whereIn('id', $visits->pluck('id'))
            ->where(fn (Builder $q) => $newest($q))
            ->pluck('id')->flip();
        $overdueIds = Vehicle::query()->whereIn('id', $visits->pluck('vehicle_id'))->where(fn (Builder $q) => $overdue($q))->pluck('id')->flip();
        $soonIds = Vehicle::query()->whereIn('id', $visits->pluck('vehicle_id'))->where(fn (Builder $q) => $dueSoon($q))->pluck('id')->flip();

        $financials = $user->hasPermission('fleet_management.financials');
        $costs = $financials
            ? VehiclePayment::query()->whereIn('service_visit_id', $visits->pluck('id'))
                ->selectRaw('service_visit_id, SUM(amount_cents) as total')
                ->groupBy('service_visit_id')->pluck('total', 'service_visit_id')
            : collect();

        return response()->json([
            'data' => $visits->map(function (VehicleServiceVisit $s) use ($newestIds, $overdueIds, $soonIds, $financials, $costs) {
                $status = ! isset($newestIds[$s->id]) ? 'done'
                    : (isset($overdueIds[$s->vehicle_id]) ? 'overdue'
                        : (isset($soonIds[$s->vehicle_id]) ? 'due_soon' : 'done'));

                $row = [
                    'id' => $s->id,
                    'vehicle' => $this->vehicle($s->vehicle),
                    'what' => $s->kind->value,
                    'notes' => $s->notes,
                    'date' => $s->occurred_on?->toDateString(),
                    'odometer_miles' => $s->odometer_miles,
                    'next_service_on' => $s->next_service_on?->toDateString(),
                    'next_service_miles' => $s->next_service_miles,
                    'status' => $status,
                ];
                if ($financials) {
                    $row['cost_cents'] = isset($costs[$s->id]) ? (int) $costs[$s->id] : null;
                }

                return $row;
            }),
            'meta' => $this->pageMeta($page),
        ]);
    }

    private function visibleVehicleIds(Request $request): Builder
    {
        // `franchise_id`: the Company · Branch picker on both lists, inside
        // what the view already allows (a branch out of reach matches nothing).
        return InventoryVisibility::constrain(Vehicle::query(), $request->user(), ViewScope::forUser($request->user()))
            ->when(
                is_string($request->query('franchise_id')) && $request->query('franchise_id') !== '',
                fn (Builder $q) => $q->where('vehicles.franchise_id', $request->query('franchise_id')),
            )
            ->select('vehicles.id');
    }

    private function vehicleMatches(Builder $v, string $like): Builder
    {
        return $v->where(fn (Builder $q) => $q
            ->where('label', 'like', $like)
            ->orWhere('plate', 'like', $like)
            ->orWhere('number', 'like', $like)
            ->orWhere('vin', 'like', $like));
    }

    /** @return array{id: string, name: string|null, plate: string|null}|null */
    private function vehicle(?Vehicle $vehicle): ?array
    {
        return $vehicle === null ? null : [
            'id' => $vehicle->id,
            'name' => $vehicle->label,
            'plate' => $vehicle->plate,
        ];
    }

    private function perPage(array $input): int
    {
        return max(1, min((int) ($input['per_page'] ?? 50), 200));
    }
}
