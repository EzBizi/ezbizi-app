<?php

namespace App\Http\Controllers\Api;

use App\Models\AuditEvent;
use App\Models\Job;
use App\Models\JobNote;
use App\Models\PhoneCall;
use App\Models\PhoneMessage;
use App\Models\WorkizRecord;
use App\Support\NotesMarkup;
use App\Support\Phone\PhoneNumberAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/jobs/{job}/timeline: everything that happened on a job, newest
 * first, as Workiz's job Timeline (Eve, 2026-12-03): notes, texts and calls
 * with its client on the lines the reader may see, status changes, and the
 * payments Workiz holds. Each is {at, kind, who, text, direction?, seconds?}.
 */
class JobTimelineController extends Controller
{
    public function __invoke(Request $request, Job $job): JsonResponse
    {
        $this->authorize('view', $job);
        $job->loadMissing('customer');
        $phone = (string) ($job->customer?->phone ?? '');
        $lines = app(PhoneNumberAccess::class)->readable($request->user())->pluck('id');
        $who = fn (?string $e164, string $direction) => $direction === 'inbound' ? ($job->customer?->name ?? $e164) : null;

        $notes = JobNote::query()->where('job_id', $job->id)->with('user:id,name')->latest()->limit(200)->get()
            ->map(fn (JobNote $n) => ['at' => $n->created_at?->toIso8601String(), 'kind' => 'note', 'who' => $n->user?->name,
                'text' => NotesMarkup::plain((string) $n->body)]);

        $texts = $phone === '' ? collect() : PhoneMessage::query()->whereIn('number_id', $lines)
            ->where(fn ($q) => $q->where('from_e164', $phone)->orWhere('to_e164', $phone))->latest()->limit(200)->get()
            ->map(fn (PhoneMessage $m) => ['at' => $m->created_at?->toIso8601String(), 'kind' => 'text', 'direction' => $m->direction,
                'who' => $who($m->from_e164, (string) $m->direction), 'text' => (string) $m->body]);

        $calls = $phone === '' ? collect() : PhoneCall::query()->whereIn('number_id', $lines)
            ->where(fn ($q) => $q->where('from_e164', $phone)->orWhere('to_e164', $phone))->latest()->limit(100)->get()
            ->map(fn (PhoneCall $c) => ['at' => $c->created_at?->toIso8601String(), 'kind' => 'call', 'direction' => $c->direction,
                'who' => $who($c->from_e164, (string) $c->direction), 'text' => ucfirst((string) $c->status), 'seconds' => $c->duration_seconds]);

        $changes = AuditEvent::query()->where('target_type', Job::class)->where('target_id', $job->id)
            ->latest('occurred_at')->limit(100)->get()
            ->map(fn (AuditEvent $e) => ['at' => $e->occurred_at?->toIso8601String(), 'kind' => 'change', 'who' => $e->actor_label,
                'text' => self::describe($e)]);

        $payments = WorkizRecord::query()->where('job_id', $job->id)->where('type', 'payment')->latest('starts_at')->limit(50)->get()
            ->map(fn (WorkizRecord $p) => ['at' => $p->starts_at?->toIso8601String(), 'kind' => 'payment', 'who' => null,
                'text' => 'Payment $'.number_format((float) ($p->payload['amount'] ?? $p->payload['Amount'] ?? 0), 2)]);

        $all = collect([...$notes, ...$texts, ...$calls, ...$changes, ...$payments])->filter(fn ($e) => $e['at'] !== null)
            ->sortByDesc('at')->values();

        return response()->json(['data' => $all]);
    }

    /** "Status: Submitted → Canceled", or the action in words. */
    private static function describe(AuditEvent $e): string
    {
        $changes = (array) ($e->changes ?? []);
        $before = (array) ($changes['before'] ?? []);
        $after = (array) ($changes['after'] ?? []);
        if (array_key_exists('status', $after)) {
            return 'Status: '.($before['status'] ?? '—').' → '.($after['status'] ?? '—');
        }
        $fields = array_keys($after);

        return $fields === [] ? ucfirst(str_replace(['job.', '_'], ['', ' '], (string) $e->action))
            : 'Updated '.implode(', ', array_map(fn ($f) => str_replace('_', ' ', (string) $f), array_slice($fields, 0, 4)));
    }
}
