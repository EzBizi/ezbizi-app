<?php

namespace App\Http\Controllers\Api\Phone;

use App\Http\Controllers\Api\Controller;
use App\Models\PhoneConnection;
use App\Models\PhoneNumber;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Communication › Settings › Call masking (Eve, EzAI 01a23ca9, 12-03).
 *
 * GET/PUT /api/v1/phone/masking, the contract UI-UX's pane reads.
 * ponytail: one masking setup per organization (the account that holds it,
 * else the organization's own); per-branch masking when a branch asks.
 */
class MaskingController extends Controller
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function show(Request $request): JsonResponse
    {
        $connection = $this->connection();
        $this->authorize('view', $connection);

        return response()->json(['data' => $this->payload($connection)]);
    }

    public function update(Request $request): JsonResponse
    {
        $connection = $this->connection();
        $this->authorize('update', $connection);

        $input = $request->validate([
            'line_id' => ['present', 'nullable', 'uuid', Rule::exists((new PhoneNumber)->getTable(), 'id')->where('connection_id', $connection->id)],
            'people' => ['sometimes', 'array'],
            'people.*' => ['uuid', Rule::exists('users', 'id')->where('organization_id', $this->tenant->idOrFail())],
            'client_sees' => ['sometimes', Rule::in(['branch', 'area'])],
            'leads' => ['sometimes', 'boolean'],
            'record' => ['sometimes', 'boolean'],
            'disclaimer' => ['sometimes', 'nullable', 'string', 'max:300'],
        ]);

        $connection->forceFill(array_filter([
            'masking_number_id' => $input['line_id'],
            'masking_user_ids' => array_key_exists('people', $input) ? array_values($input['people']) : null,
            'masking_client_sees' => $input['client_sees'] ?? null,
            'masking_leads' => $input['leads'] ?? null,
            'masking_record' => $input['record'] ?? null,
        ], fn ($v) => $v !== null) + ['masking_number_id' => $input['line_id']]
            + (array_key_exists('disclaimer', $input) ? ['masking_disclaimer' => filled($input['disclaimer']) ? trim($input['disclaimer']) : null] : []))->save();

        return response()->json(['data' => $this->payload($connection->refresh())]);
    }

    private function connection(): PhoneConnection
    {
        return PhoneConnection::query()->whereNotNull('masking_number_id')->first()
            ?? PhoneConnection::query()->where('scope_type', PhoneConnection::SCOPE_ORGANIZATION)->first()
            ?? PhoneConnection::query()->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function payload(PhoneConnection $connection): array
    {
        $masked = (array) $connection->masking_user_ids;

        return [
            'connection_id' => $connection->id,
            'lines' => PhoneNumber::query()->where('connection_id', $connection->id)->orderBy('label')->get()
                ->map(fn (PhoneNumber $n) => ['id' => $n->id, 'number' => $n->e164, 'label' => $n->label])->values(),
            'line_id' => $connection->masking_number_id,
            'people' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'masked' => in_array($u->id, $masked, true)])->values(),
            'client_sees' => $connection->masking_client_sees ?? 'branch',
            'leads' => (bool) $connection->masking_leads,
            'record' => (bool) $connection->masking_record,
            'disclaimer' => $connection->masking_disclaimer ?? \App\Support\Phone\CallMasking::DISCLAIMER,
        ];
    }
}
