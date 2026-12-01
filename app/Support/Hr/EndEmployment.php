<?php

namespace App\Support\Hr;

use App\Models\EmploymentEvent;
use App\Models\HeldEquipment;
use App\Models\HrTask;
use App\Models\User;
use App\Models\VehicleAssignment;
use App\Support\Access\AdministratorFloor;
use App\Support\Audit\AuditLogger;
use App\Support\Automations\EventEmitter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * End employment (BambooHR review #2, UI spec 2026-12-01 §2). Giving a last
 * day records how and why, moves their reports, starts offboarding with a
 * "Collect" step for everything they still hold, and raises
 * `person.employment_ending`. Access stops AFTER the last day: at once when it
 * is already past, otherwise by `ezbizi:hr-employment-endings`.
 */
class EndEmployment
{
    public function __construct(
        private readonly EventEmitter $events,
        private readonly HrTaskLists $lists,
        private readonly AdministratorFloor $administrators,
        private readonly AuditLogger $audit,
    ) {}

    /** @param array{last_day:string, type:string, reason?:?string, rehire?:?bool, reassign_to?:?string, start_offboarding?:bool, note?:?string} $in */
    public function schedule(User $person, array $in, User $actor): EmploymentEvent
    {
        return DB::transaction(function () use ($person, $in, $actor) {
            $lastDay = Carbon::parse($in['last_day'])->startOfDay();
            $event = EmploymentEvent::create([
                'organization_id' => $person->organization_id,
                'user_id' => $person->getKey(),
                'kind' => EmploymentEvent::LEFT,
                'occurred_on' => $lastDay->toDateString(),
                'end_type' => $in['type'],
                'reason' => $in['reason'] ?? null,
                'rehire_eligible' => $in['rehire'] ?? null,
                'comment' => $in['note'] ?? null,
            ]);

            $moved = User::query()->where('reports_to_user_id', $person->getKey())
                ->update(['reports_to_user_id' => $in['reassign_to'] ?? $person->reports_to_user_id]);

            $returns = collect()
                ->merge(HeldEquipment::query()->where('user_id', $person->getKey())->whereNull('returned_on')->pluck('name')
                    ->map(fn ($n) => 'Collect: '.$n))
                ->merge(VehicleAssignment::query()->with('vehicle:id,number,label')->where('user_id', $person->getKey())
                    ->whereNull('released_at')->get()
                    ->map(fn ($a) => 'Collect vehicle: '.trim(($a->vehicle?->number ?? '').' '.($a->vehicle?->label ?? ''))));

            if ($in['start_offboarding'] ?? true) {
                $this->lists->start($person, 'offboarding', $lastDay);
                foreach ($returns as $name) {
                    $task = HrTask::query()->firstOrCreate(
                        ['user_id' => $person->getKey(), 'kind' => 'offboarding', 'template_id' => null, 'name' => $name],
                        ['organization_id' => $person->organization_id,
                            'assignee_user_id' => $person->reports_to_user_id ?? $actor->getKey(),
                            'due_on' => $lastDay->toDateString()],
                    );
                    if ($task->wasRecentlyCreated) {
                        $this->lists->announceAssigned($task);
                    }
                }
            }

            $this->audit->log('user.employment_ending', $person, changes: ['after' => [
                'last_day' => $lastDay->toDateString(), 'type' => $in['type'],
            ]], actor: $actor);
            $this->events->emit('person.employment_ending', $person, ['after' => [
                'last_day' => $lastDay->toDateString(),
                'type' => $in['type'],
                'reason' => $in['reason'] ?? null,
                'rehire' => $in['rehire'] ?? null,
                'reports_moved' => $moved,
                'items_to_return' => $returns->count(),
            ]], actor: $actor);

            if ($lastDay->lt(today())) {
                $this->stopAccess($person, $actor);
            }

            return $event;
        });
    }

    /** Switch them off: the same floor and token sweep as deactivating on the record. */
    public function stopAccess(User $person, ?User $actor): void
    {
        DB::transaction(function () use ($person, $actor) {
            $this->administrators->assertNotTheLast($person, 'is_active');
            $person->forceFill(['is_active' => false])->save();
            $person->tokens()->delete();
            $this->audit->log('user.updated', $person, changes: ['before' => ['is_active' => true], 'after' => ['is_active' => false]], actor: $actor);
            $this->events->emit('user.deactivated', $person, [
                'before' => ['is_active' => true], 'after' => ['is_active' => false],
            ], actor: $actor);
        });
    }

    /** The last day still ahead for an active person, or null. */
    public static function pending(User $person): ?EmploymentEvent
    {
        if (! $person->is_active) {
            return null;
        }
        $started = EmploymentEvent::query()->where('user_id', $person->getKey())
            ->where('kind', EmploymentEvent::STARTED)->max('created_at');

        return EmploymentEvent::query()->where('user_id', $person->getKey())->where('kind', EmploymentEvent::LEFT)
            ->whereNotNull('end_type')
            ->when($started, fn ($q) => $q->where('created_at', '>=', $started))
            ->latest('created_at')->first();
    }
}
