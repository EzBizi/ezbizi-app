<?php

namespace App\Http\Controllers\Api;

use App\Models\EmergencyContact;
use App\Models\HrChangeRequest;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Automations\EventEmitter;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Self-service change requests and the approvals inbox (UI spec 2026-12-01
 * §6-§7). The approver is the person's manager; anybody holding hr.edit
 * may also decide.
 * ponytail: one step, manager-or-HR. The ordered chains of §6 slot in here.
 */
class HrChangeRequestsController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly EventEmitter $events) {}

    /** POST /me/hr-changes {kind, value, note} */
    public function store(Request $request): JsonResponse
    {
        $me = $request->user();
        $in = $request->validate([
            'kind' => ['required', Rule::in(HrChangeRequest::KINDS)],
            'value' => ['required', 'array'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $in['value'] = $request->validate(self::rules($in['kind']))['value'];

        $change = HrChangeRequest::create([
            'organization_id' => $me->organization_id,
            'user_id' => $me->id,
            'kind' => $in['kind'],
            'value' => $in['value'],
            'note' => $in['note'] ?? null,
            'approver_user_id' => $me->reports_to_user_id,
        ]);
        $this->events->emit('hr_change.requested', $me, ['after' => ['kind' => $change->kind, 'approver_user_id' => $change->approver_user_id]], actor: $me);

        return response()->json(['data' => $this->present($change->load('approver:id,name'), mine: true)], 201);
    }

    /** GET /me/hr-changes */
    public function mine(Request $request): JsonResponse
    {
        return response()->json(['data' => HrChangeRequest::query()->with('approver:id,name')
            ->where('user_id', $request->user()->id)->latest()->limit(50)->get()
            ->map(fn ($c) => $this->present($c, mine: true))->all()]);
    }

    /** GET /hr/approvals/mine?q= — pending requests this person may decide. */
    public function approvals(Request $request): JsonResponse
    {
        $me = $request->user();
        $q = trim((string) $request->query('q', ''));

        $rows = $this->decidable($me)->with(['user:id,name', 'approver:id,name'])
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('kind', 'like', "%{$q}%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$q}%"))))
            ->oldest()->limit(200)->get();

        return response()->json(['data' => $rows->map(fn ($c) => [
            'id' => $c->id,
            'kind' => 'change',
            'change_kind' => $c->kind,
            'person_id' => $c->user_id,
            'person' => $c->user?->name,
            'summary' => self::summary($c),
            // Bank numbers show their last four only.
            'value' => $c->kind === 'bank_account'
                ? array_map(fn ($x) => is_string($x) && strlen($x) > 4 ? '••••'.substr($x, -4) : $x, $c->value)
                : $c->value,
            'current' => self::current($c),
            'note' => $c->note,
            'submitted_at' => $c->created_at?->toIso8601String(),
            'step' => 1,
        ])->all()]);
    }

    public function approve(Request $request, HrChangeRequest $change): JsonResponse
    {
        $me = $request->user();
        $this->assertDecidable($me, $change);

        // The stored value is checked again: a request written before a rule tightened is refused, not a 500.
        try {
            $value = $change->value;
        } catch (DecryptException) {
            throw ValidationException::withMessages(['value' => 'This request can no longer be read. Ask them to send it again.']);
        }
        // Only the kinds approve writes are checked again; the rest are a record for HR to act on.
        if (in_array($change->kind, ['address', 'legal_name', 'emergency_contact'], true)) {
            validator(['value' => $value], self::rules($change->kind))->validate();
        }

        DB::transaction(function () use ($change, $me) {
            $this->apply($change);
            $change->forceFill(['status' => 'approved', 'decided_by_user_id' => $me->id, 'decided_at' => now()])->save();
            // The kind only: the values are personal and the row keeps them encrypted.
            $this->audit->log('hr.change_approved', $change->user, changes: ['after' => ['kind' => $change->kind]], actor: $me);
            $this->events->emit('hr_change.decided', $change->user, ['after' => ['kind' => $change->kind, 'status' => 'approved']], actor: $me);
        });

        return response()->json(['data' => ['id' => $change->id, 'status' => 'approved']]);
    }

    public function deny(Request $request, HrChangeRequest $change): JsonResponse
    {
        $me = $request->user();
        $this->assertDecidable($me, $change);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        $change->forceFill(['status' => 'denied', 'decided_by_user_id' => $me->id, 'decided_at' => now(), 'deny_reason' => $reason])->save();
        $this->audit->log('hr.change_denied', $change->user, changes: ['after' => ['kind' => $change->kind]], actor: $me);
        $this->events->emit('hr_change.decided', $change->user, ['after' => ['kind' => $change->kind, 'status' => 'denied']], actor: $me);

        return response()->json(['data' => ['id' => $change->id, 'status' => 'denied']]);
    }

    private function decidable(User $me)
    {
        return HrChangeRequest::query()->where('status', 'pending')->where('user_id', '!=', $me->id)
            ->when(! $me->hasPermission('hr.edit'), fn ($q) => $q->where('approver_user_id', $me->id));
    }

    private function assertDecidable(User $me, HrChangeRequest $change): void
    {
        if (! $this->decidable($me)->whereKey($change->id)->exists()) {
            abort(403, 'Only their manager or HR can decide this request, and only while it is waiting.');
        }
    }

    /** Writes what can be written; bank and other are approved for HR to act on. */
    private function apply(HrChangeRequest $change): void
    {
        $person = $change->user;
        $v = $change->value;
        match ($change->kind) {
            'address' => (function () use ($person, $v) {
                foreach (User::ADDRESS_PARTS as $part) {
                    $person->setAttribute($part, $v[$part] ?? null);
                }
                $person->address = User::composeAddress($person->only(User::ADDRESS_PARTS));
                $person->save();
            })(),
            'legal_name' => (function () use ($person, $v) {
                $person->forceFill(['first_name' => $v['first_name'], 'middle_name' => $v['middle_name'] ?? null, 'last_name' => $v['last_name']]);
                $person->name = trim(implode(' ', array_filter([$person->first_name, $person->middle_name, $person->last_name])));
                $person->save();
            })(),
            'emergency_contact' => EmergencyContact::create([
                'organization_id' => $person->organization_id, 'user_id' => $person->id,
                'name' => $v['name'], 'relationship' => $v['relationship'] ?? null, 'phone' => $v['phone'] ?? null,
            ]),
            default => null,
        };
    }

    private static function rules(string $kind): array
    {
        return match ($kind) {
            'address' => ['value.address_line1' => ['required', 'string', 'max:191'], 'value.address_line2' => ['nullable', 'string', 'max:191'],
                'value.city' => ['nullable', 'string', 'max:191'], 'value.state' => ['nullable', 'string', 'max:191'],
                'value.postal_code' => ['nullable', 'string', 'max:32'], 'value.country' => ['nullable', 'string', 'max:191'], 'value' => ['array']],
            'legal_name' => ['value.first_name' => ['required', 'string', 'max:100'], 'value.middle_name' => ['nullable', 'string', 'max:100'],
                'value.last_name' => ['required', 'string', 'max:100'], 'value' => ['array']],
            'emergency_contact' => ['value.name' => ['required', 'string', 'max:120'], 'value.relationship' => ['nullable', 'string', 'max:60'],
                'value.phone' => ['nullable', 'string', 'max:40'], 'value' => ['array']],
            'bank_account' => ['value.bank' => ['nullable', 'string', 'max:120'], 'value.routing' => ['required', 'string', 'max:20'],
                'value.account' => ['required', 'string', 'max:34'], 'value' => ['array']],
            default => ['value.text' => ['required', 'string', 'max:2000'], 'value' => ['array']],
        };
    }

    /** What is on the record now, for the old-vs-new view. Bank details are never echoed. */
    private static function current(HrChangeRequest $c): ?array
    {
        $p = $c->user;

        return match ($c->kind) {
            'address' => $p?->addressParts(),
            'legal_name' => $p ? $p->only(['first_name', 'middle_name', 'last_name']) : null,
            default => null,
        };
    }

    private static function summary(HrChangeRequest $c): string
    {
        return match ($c->kind) {
            'address' => 'New address',
            'legal_name' => 'Legal name change',
            'emergency_contact' => 'New emergency contact',
            'bank_account' => 'New bank account',
            default => 'Other change',
        };
    }

    private function present(HrChangeRequest $c, bool $mine): array
    {
        return [
            'id' => $c->id,
            'kind' => $c->kind,
            'summary' => self::summary($c),
            'status' => $c->status,
            'approver' => $c->approver ? ['id' => $c->approver->id, 'name' => $c->approver->name] : null,
            'deny_reason' => $c->deny_reason,
            'submitted_at' => $c->created_at?->toIso8601String(),
            'decided_at' => $c->decided_at?->toIso8601String(),
        ];
    }
}
