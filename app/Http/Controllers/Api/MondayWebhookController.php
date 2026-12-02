<?php

namespace App\Http\Controllers\Api;

use App\Jobs\SyncMondayItem;
use App\Models\MondayOutboxEntry;
use App\Models\SocialConnection;
use App\Models\Task;
use App\Models\TaskBoard;
use App\Support\Social\SocialProvider;
use App\Support\Tasks\Monday\MondayClient;
use App\Support\Tasks\Monday\MondayWebhookSignature;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * POST /api/v1/integrations/monday/webhook — Monday says an item changed.
 *
 * Unauthenticated by necessity (Monday calls it); what makes it Monday is the
 * JWT in the Authorization header, signed with the app's Signing Secret
 * (MondayWebhookSignature). An unsigned or wrongly signed event is a 401 and
 * changes nothing. The event names an item; the item is re-read from Monday
 * (SyncMondayItem), so nothing in the request body is written anywhere.
 *
 * Monday's one-time `challenge` on registration is echoed back: it carries no
 * data and reaches nothing.
 */
class MondayWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (is_string($request->json('challenge')) && $request->json('event') === null) {
            return response()->json(['challenge' => $request->json('challenge')]);
        }

        $claims = MondayWebhookSignature::verify($request->header('Authorization'), (string) config('services.monday.signing_secret'));
        if ($claims === null) {
            return response()->json(['message' => 'Not signed by Monday.'], 401);
        }

        $event = (array) $request->json('event', []);
        // Monday's delete and archive events name the item as itemId, not pulseId (desk 11-30:
        // Adeline's two deletes on NW were answered "no item" and stayed live here).
        $itemId = (string) ($event['parentItemId'] ?? $event['pulseId'] ?? $event['itemId'] ?? '');
        $boardId = (string) ($event['boardId'] ?? '');
        if ($itemId === '' || ! ctype_digit($itemId)) {
            return response()->json(['queued' => 0]);
        }

        // Where it lands: the task already holding the item, else the board
        // holding Monday's board (a new item). Every organization that has it.
        $rows = Task::query()->withoutGlobalScopes()->where('tasks.external_ref', 'monday:'.$itemId)->whereNull('tasks.deleted_at')
            ->join('task_boards', 'task_boards.id', '=', 'tasks.board_id')
            ->get(['tasks.organization_id', 'task_boards.external_ref', 'tasks.external_synced_at']);
        // Our own push coming back (desk 11-18): a change Monday made at or before the moment we
        // last wrote or read this item is already here. Dropped, not queued as a read.
        $at = isset($event['triggerTime']) ? rescue(fn () => CarbonImmutable::parse((string) $event['triggerTime']), null, false) : null;
        // A delete or archive is never our echo: EzBizi deletes nothing on Monday by itself (desk 11-18:
        // an item deleted seconds after our push was dropped as an echo and stayed live here).
        $removal = (bool) preg_match('/delete|archive/i', (string) ($event['type'] ?? ''));
        if (! $removal && $at !== null && $rows->isNotEmpty() && $rows->every(fn ($r) => $r->external_synced_at !== null && ! $at->greaterThan(CarbonImmutable::parse($r->external_synced_at)))) {
            return response()->json(['queued' => 0, 'echo' => true]);
        }
        $targets = $rows->map(fn ($r) => [$r->organization_id, $r->external_ref]);
        // Moved to another board on Monday (desk 11-30, NW to IL): the board it is on now is read
        // too, where the sync follows the move.
        if ($targets->isNotEmpty() && ctype_digit($boardId) && ! $targets->contains(fn ($t) => $t[1] === 'monday:'.$boardId)) {
            $targets = $targets->merge(TaskBoard::query()->withoutGlobalScopes()->where('external_ref', 'monday:'.$boardId)->whereNull('deleted_at')
                ->whereIn('organization_id', $targets->pluck(0))->get(['organization_id', 'external_ref'])
                ->map(fn ($b) => [$b->organization_id, $b->external_ref]));
        }
        if ($targets->isEmpty() && ctype_digit($boardId)) {
            $targets = TaskBoard::query()->withoutGlobalScopes()->where('external_ref', 'monday:'.$boardId)->whereNull('deleted_at')
                ->get(['organization_id', 'external_ref'])->map(fn ($b) => [$b->organization_id, $b->external_ref]);
        }

        $queued = 0;
        foreach ($targets as [$organizationId, $boardRef]) {
            if (! is_string($boardRef) || ! str_starts_with($boardRef, 'monday:')) {
                continue;
            }
            $connection = SocialConnection::query()->withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('provider', SocialProvider::Monday->value)
                ->where('status', SocialConnection::STATUS_CONNECTED)
                // The account the token was signed for, when Monday says which.
                ->when(isset($claims['accountId']), fn ($q) => $q->where('remote_id', (string) $claims['accountId']))
                ->first();
            if ($connection !== null && ! $removal && $at !== null && $this->ourEcho($connection, $itemId, (string) ($event['userId'] ?? ''), $at)) {
                continue;
            }
            if ($connection !== null) {
                // Read a little later: when the item is one MondayPush just made, Monday calls before
                // push has stored the item id on the task, and an immediate read would make a twin.
                SyncMondayItem::dispatchIf(config('services.monday.enabled'), (string) $connection->getKey(), substr($boardRef, strlen('monday:')), $itemId)
                    ->delay(now()->addSeconds(30));
                $queued++;
            }
        }

        return response()->json(['queued' => $queued, 'echo' => $queued === 0 && $targets->isNotEmpty()]);
    }

    /**
     * Our own push coming back, decided at the door (desk 11-18: 12k echoes of a backlog push
     * queued ahead of people's changes). Made by our API user (Monday's me) AND this item had a
     * row of ours sent around then, or one still in flight. A person's change (another user, or
     * no write of ours nearby) is always queued.
     */
    private function ourEcho(SocialConnection $connection, string $itemId, string $userId, CarbonImmutable $at): bool
    {
        $me = Cache::remember('monday-me:'.$connection->getKey(), 86400,
            fn () => (string) (MondayClient::for($connection)->query('{ me { id } }')['me']['id'] ?? ''));
        if ($me === '' || $userId !== $me) {
            return false;
        }
        // A direct write of ours (a remap or column move, not through the outbox) registered itself.
        if (Cache::has(self::directKey($itemId))) {
            return true;
        }
        $taskIds = Task::query()->withoutGlobalScopes()->where('external_ref', 'monday:'.$itemId)->pluck('id');

        return MondayOutboxEntry::query()->withoutGlobalScopes()->whereIn('task_id', $taskIds)
            ->where(fn ($q) => $q->whereBetween('sent_at', [$at->subSeconds(10), $at->addSeconds(120)])
                ->orWhere(fn ($p) => $p->where('state', MondayOutboxEntry::PENDING)->where('changed_at', '<=', $at)))
            ->exists();
    }

    /**
     * Mark items we are about to write on Monday directly (not via the outbox), so their
     * webhooks are dropped as echoes (desk 11-19: a 1,700-item label remap came back as
     * 441 sync jobs). Lasts 15 minutes from the call.
     *
     * @param  list<string|int>  $itemIds
     */
    public static function expectDirectWrites(array $itemIds): void
    {
        foreach ($itemIds as $id) {
            Cache::put(self::directKey((string) $id), true, now()->addMinutes(15));
        }
    }

    private static function directKey(string $itemId): string
    {
        return 'monday-direct-write:'.$itemId;
    }
}
