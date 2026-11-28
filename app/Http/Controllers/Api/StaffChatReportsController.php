<?php

namespace App\Http\Controllers\Api;

use App\Models\ChatReport;
use App\Models\Concerns\TenantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Development › Chat reports: messages people reported in Chat, every
 * organization's, unreviewed first (App Review 1.2, 11-28). Behind the
 * `staff` middleware; unscoped on purpose, as StaffSuggestionsController.
 */
class StaffChatReportsController extends Controller
{
    /** GET /api/v1/staff/chat-reports */
    public function index(): JsonResponse
    {
        $rows = ChatReport::query()->withoutGlobalScopes()
            ->with([
                'organization:id,name',
                'reporter' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)->select('id', 'name'),
                'sender' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)->select('id', 'name'),
            ])
            ->orderByRaw('reviewed_at IS NOT NULL')
            ->latest('created_at')
            ->limit(200)
            ->get()
            ->map(fn (ChatReport $r) => [
                'id' => $r->id,
                'organization' => $r->organization?->name,
                'reporter' => $r->reporter?->name,
                'sender' => $r->sender?->name,
                'reason' => $r->reason,
                'note' => $r->note,
                'body' => $r->body,
                'created_at' => $r->created_at?->toIso8601ZuluString(),
                'reviewed_at' => $r->reviewed_at?->toIso8601ZuluString(),
            ]);

        return response()->json(['data' => $rows]);
    }

    /** POST /api/v1/staff/chat-reports/{report}/review */
    public function review(Request $request, string $report): JsonResponse
    {
        $row = ChatReport::query()->withoutGlobalScopes()->findOrFail($report);
        $row->forceFill(['reviewed_at' => now(), 'reviewed_by' => (string) $request->user()?->getKey()])->save();

        return response()->json(['ok' => true]);
    }
}
