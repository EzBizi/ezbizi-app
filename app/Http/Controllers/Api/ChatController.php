<?php

namespace App\Http\Controllers\Api;

use App\Models\Attachment;
use App\Models\Chat;
use App\Models\ChatBlock;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatReport;
use App\Models\DeviceToken;
use App\Models\Job;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\PhoneConnection;
use App\Models\User;
use App\Support\Chat\ChatBot;
use App\Support\Chat\ChatBotMessageReceived;
use App\Support\Chat\ChatCalls;
use App\Support\Chat\ChatPulse;
use App\Support\Files\AttachmentUploader;
use App\Support\Files\FileStore;
use App\Support\Files\UploadLimits;
use App\Support\Notifications\ApnsSender;
use App\Support\Notifications\PushRouting;
use App\Support\Notifications\PushSender;
use App\Support\Settings\SettingsResolver;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chat: EzBizi's own WhatsApp between EzBizi accounts (Jose, 2026-11-25).
 *
 * Messages are ours, end to end: no Twilio, no SMS, nothing billed per text.
 * Calls are placed by the client on the Twilio identity that already rings a
 * colleague (`client:<id>`); this controller only records them as a line in
 * the chat.
 *
 * Every route sits behind `phone.chat.view` (routes/api.php). Inside it, the
 * boundary is MEMBERSHIP: a chat you are not in is a 404, exactly like one in
 * another organization, so an id says nothing about whether it exists.
 *
 * There is no websocket in this app. Clients poll GET chat/pulse (cheap: two
 * cache reads) and refetch only when its `rev` moves; ChatPulse::bump moves
 * it for every member on every write.
 */
class ChatController extends Controller
{
    /** WhatsApp's window for editing a sent message. */
    private const EDIT_MINUTES = 15;

    /** Photos, documents, and the audio/video types the global list leaves out. */
    private const MEDIA_EXTENSIONS = ['m4a', 'aac', 'mp3', 'ogg', 'oga', 'opus', 'wav', 'webm', 'mp4', 'mov', 'gif', 'zip', 'ppt', 'pptx'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ChatPulse $pulse,
        private readonly ChatCalls $calls,
    ) {}

    // ── people ───────────────────────────────────────────────────

    /** GET chat/contacts — every active colleague who can use Chat. */
    public function contacts(Request $request): JsonResponse
    {
        $me = $request->user();
        $online = $this->pulse->online(User::query()->where('is_active', true)->pluck('id')->all());
        $blocked = $this->blocked($me->id);

        $rows = User::query()
            ->where('is_active', true)
            ->whereKeyNot($me->getKey())
            ->orderBy('name')
            ->get()
            ->filter(fn (User $u) => $u->hasPermission('phone.chat.view'))
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'online' => in_array($u->id, $online, true),
                'last_seen' => $this->pulse->lastSeen($u->id),
                'blocked' => in_array($u->id, $blocked, true),
            ])->values();

        return response()->json(['data' => $rows]);
    }

    // ── chats ────────────────────────────────────────────────────

    /** GET chat/chats — my conversations, newest activity first. */
    public function index(Request $request): JsonResponse
    {
        $me = $request->user();
        $mine = ChatMember::query()->where('user_id', $me->id)->whereNull('left_at')->get()->keyBy('chat_id');
        $chats = Chat::query()->whereIn('id', $mine->keys())->with(['activeMembers.user:id,name', 'job.customer:id,city'])->get();

        $unread = ChatMessage::unreadFor($me->id, $mine->keys()->all())
            ->groupBy('chat_messages.chat_id')
            ->select('chat_messages.chat_id', DB::raw('COUNT(*) as n'))
            ->pluck('n', 'chat_id');

        $rows = $chats->map(function (Chat $chat) use ($me, $mine, $unread) {
            $member = $mine[$chat->id];
            // ponytail: one query per chat for the last line; a lateral join if lists grow past hundreds.
            $last = $this->visible($chat, $member)->latest('created_at')->first();

            return [
                ...$this->chatRow($chat, $me),
                'last' => $last ? $this->snippet($last, $me, $chat) : null,
                'unread' => (int) ($unread[$chat->id] ?? 0),
                'marked_unread' => $member->marked_unread,
                'pinned' => $member->pinned_at !== null,
                'favorite' => $member->favorite_at !== null,
                'archived' => $member->archived_at !== null,
                'muted' => $member->isMuted(),
                'activity_at' => ($last?->created_at ?? $chat->created_at)?->toIso8601ZuluString('microsecond'),
            ];
        })->sortByDesc('activity_at')->values();

        return response()->json(['data' => $rows]);
    }

    /** POST chat/chats — open a direct chat (user_id) or create a group (name, user_ids). */
    public function store(Request $request): JsonResponse
    {
        $me = $request->user();
        $input = $request->validate([
            'user_id' => ['nullable', 'uuid'],
            'name' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'user_ids' => ['nullable', 'array', 'max:256'],
            'user_ids.*' => ['uuid'],
            'job_id' => ['nullable', 'uuid'],
        ]);
        $job = $this->jobFor($request, $input['job_id'] ?? null);

        if (! empty($input['user_id'])) {
            $other = $this->colleague($input['user_id']);
            abort_if($other->id === $me->id, Response::HTTP_UNPROCESSABLE_ENTITY, 'You cannot start a chat with yourself.');

            $chat = DB::transaction(function () use ($me, $other) {
                $key = Chat::directKey($me->id, $other->id);
                $chat = Chat::query()->where('direct_key', $key)->lockForUpdate()->first()
                    ?? Chat::query()->create([
                        'organization_id' => $this->tenant->idOrFail(),
                        'type' => 'direct',
                        'direct_key' => $key,
                        'created_by' => $me->id,
                    ]);
                foreach ([$me, $other] as $person) {
                    ChatMember::query()->firstOrCreate(
                        ['chat_id' => $chat->id, 'user_id' => $person->id],
                        ['organization_id' => $chat->organization_id],
                    )->forceFill(['left_at' => null, 'archived_at' => null])->save();
                }

                return $chat;
            });

            if ($job !== null) {
                $chat->forceFill(['job_id' => $job->id])->save();
            }

            return response()->json(['data' => $this->chatRow($chat->fresh('activeMembers.user'), $me)], Response::HTTP_CREATED);
        }

        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Give the group a name.']);
        }
        $people = collect($input['user_ids'] ?? [])->unique()->reject(fn ($id) => $id === $me->id)
            ->map(fn ($id) => $this->colleague($id));

        $chat = DB::transaction(function () use ($me, $name, $input, $people, $job) {
            $chat = Chat::query()->create([
                'organization_id' => $this->tenant->idOrFail(),
                'type' => 'group',
                'name' => $name,
                'description' => $input['description'] ?? null,
                'job_id' => $job?->id,
                'created_by' => $me->id,
            ]);
            ChatMember::query()->create(['organization_id' => $chat->organization_id, 'chat_id' => $chat->id, 'user_id' => $me->id, 'is_admin' => true]);
            foreach ($people as $person) {
                ChatMember::query()->create(['organization_id' => $chat->organization_id, 'chat_id' => $chat->id, 'user_id' => $person->id]);
            }
            $this->system($chat, $me, 'created', ['name' => $name]);

            return $chat;
        });

        $this->pulse->bump($chat);

        return response()->json(['data' => $this->chatRow($chat->fresh('activeMembers.user'), $me)], Response::HTTP_CREATED);
    }

    /** GET chat/chats/{chat} — contact/group info. */
    public function show(Request $request, Chat $chat): JsonResponse
    {
        $me = $request->user();
        $member = $this->member($chat, $me);
        $chat->load(['activeMembers.user:id,name,email,role_id', 'activeMembers.user.role:id,name']);
        $online = $this->pulse->online($chat->activeMembers->pluck('user_id')->all());

        return response()->json(['data' => [
            ...$this->chatRow($chat, $me),
            'description' => $chat->description,
            'only_admins_send' => $chat->only_admins_send,
            'created_at' => $chat->created_at?->toIso8601String(),
            // An automatic group's admins are the organization's administrators.
            'i_am_admin' => $chat->auto_key !== null ? $me->isAdministrator() : $member->is_admin,
            'muted' => $member->isMuted(),
            'muted_until' => $member->muted_until?->toIso8601String(),
            'pinned' => $member->pinned_at !== null,
            'favorite' => $member->favorite_at !== null,
            'archived' => $member->archived_at !== null,
            'media_count' => $this->visible($chat, $member)->whereIn('kind', ['image', 'video', 'file', 'audio'])->count(),
            'starred_count' => $this->visible($chat, $member)->whereJsonContains('starred_by', $me->id)->count(),
            'members' => $chat->activeMembers->map(fn (ChatMember $m) => [
                'id' => $m->user_id,
                'name' => $m->user?->name,
                'email' => $m->user?->email,
                // The role line under a member's name (WhatsApp's "about").
                'role' => $m->user?->role?->name,
                'is_admin' => $m->is_admin,
                'online' => in_array($m->user_id, $online, true),
                'last_seen' => $this->pulse->lastSeen($m->user_id),
            ])->sortBy(fn ($m) => [$m['id'] !== $me->id, ! $m['is_admin'], $m['name']])->values(),
        ]]);
    }

    /** GET chat/chats/{chat}/changes — WhatsApp's "View member changes": who joined, was added, removed or left. */
    public function changes(Request $request, Chat $chat): JsonResponse
    {
        $me = $request->user();
        $this->member($chat, $me);
        $rows = $chat->messages()->where('kind', 'system')->with('sender:id,name')
            ->latest('created_at')->limit(200)->get()
            ->filter(fn (ChatMessage $m) => in_array($m->meta['event'] ?? null, ['created', 'added', 'removed', 'left'], true))
            ->map(fn (ChatMessage $m) => [
                'id' => $m->id,
                'event' => $m->meta['event'] ?? null,
                'by_id' => $m->sender_id,
                'by' => $m->sender?->name,
                'user_id' => $m->meta['user_id'] ?? null,
                'name' => $m->meta['name'] ?? null,
                'at' => $m->created_at?->toIso8601ZuluString(),
            ])->values();

        return response()->json(['data' => $rows]);
    }

    /** PATCH chat/chats/{chat} — group name, description, who may send (admins). */
    public function update(Request $request, Chat $chat): JsonResponse
    {
        $me = $request->user();
        $member = $this->member($chat, $me);
        abort_unless($chat->type === 'group', Response::HTTP_UNPROCESSABLE_ENTITY, 'Only a group has a name and description.');
        abort_unless($member->is_admin, Response::HTTP_FORBIDDEN, 'Only group admins can change the group.');

        $input = $request->validate([
            'name' => ['sometimes', 'string', 'min:1', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'only_admins_send' => ['sometimes', 'boolean'],
        ]);
        $before = $chat->only(array_keys($input));
        $chat->fill($input)->save();

        if (isset($input['name']) && $input['name'] !== $before['name']) {
            $this->system($chat, $me, 'renamed', ['name' => $input['name']]);
        }
        if (array_key_exists('description', $input) && $input['description'] !== $before['description']) {
            $this->system($chat, $me, 'described');
        }
        $this->pulse->bump($chat);

        return $this->show($request, $chat);
    }

    /** PATCH chat/chats/{chat}/job {job_id|null} — tie the chat to a job, or untie it. Any member. */
    public function setJob(Request $request, Chat $chat): JsonResponse
    {
        $me = $request->user();
        $this->member($chat, $me);
        $input = $request->validate(['job_id' => ['present', 'nullable', 'uuid']]);
        $job = $this->jobFor($request, $input['job_id']);
        $chat->forceFill(['job_id' => $job?->id])->save();
        $this->pulse->bump($chat);

        return response()->json(['data' => $this->chatRow($chat->fresh(), $me)]);
    }

    /** A job the caller may see, by id; 404 for one they may not. */
    private function jobFor(Request $request, ?string $id): ?Job
    {
        if ($id === null || $id === '') {
            return null;
        }
        $job = Job::query()->find($id);
        abort_if($job === null || $request->user()->cannot('view', $job), Response::HTTP_NOT_FOUND, 'That job is not one you can see.');

        return $job;
    }

    /** POST chat/chats/{chat}/members — add people to a group (admins). */
    public function addMembers(Request $request, Chat $chat): JsonResponse
    {
        $me = $request->user();
        $this->adminOfGroup($chat, $me);
        $input = $request->validate(['user_ids' => ['required', 'array', 'min:1', 'max:256'], 'user_ids.*' => ['uuid']]);

        foreach (collect($input['user_ids'])->unique() as $id) {
            $person = $this->colleague($id);
            $row = ChatMember::query()->firstOrNew(['chat_id' => $chat->id, 'user_id' => $person->id]);
            if ($row->exists && $row->left_at === null) {
                continue;
            }
            // A person added back sees only what is said from now on, as WhatsApp.
            $row->forceFill(['organization_id' => $chat->organization_id, 'left_at' => null, 'is_admin' => false, 'cleared_at' => now()])->save();
            $this->system($chat, $me, 'added', ['user_id' => $person->id, 'name' => $person->name]);
        }
        $this->pulse->bump($chat);

        return $this->showOrOk($request, $chat);
    }

    /** PATCH chat/chats/{chat}/members/{user} — make or dismiss an admin. */
    public function updateMember(Request $request, Chat $chat, string $user): JsonResponse
    {
        $me = $request->user();
        $this->adminOfGroup($chat, $me);
        $input = $request->validate(['is_admin' => ['required', 'boolean']]);
        $row = $chat->activeMembers()->where('user_id', $user)->firstOrFail();
        $row->forceFill(['is_admin' => $input['is_admin']])->save();
        $this->pulse->bump($chat);

        return $this->showOrOk($request, $chat);
    }

    /** An administrator outside an automatic group changed it: nothing of theirs to show. */
    private function showOrOk(Request $request, Chat $chat): JsonResponse
    {
        $in = $chat->members()->where('user_id', $request->user()->id)->whereNull('left_at')->exists();

        return $in ? $this->show($request, $chat) : response()->json(['ok' => true]);
    }

    /** DELETE chat/chats/{chat}/members/{user} — an admin removes someone, or you leave. */
    public function removeMember(Request $request, Chat $chat, string $user): JsonResponse
    {
        $me = $request->user();
        if ($chat->auto_key !== null) {
            // Nobody leaves an automatic group or removes from it, but an administrator.
            $this->adminOfGroup($chat, $me);
        } else {
            $member = $this->member($chat, $me);
            abort_unless($chat->type === 'group', Response::HTTP_UNPROCESSABLE_ENTITY, 'You cannot leave a direct chat; archive or clear it instead.');
            abort_unless($user === $me->id || $member->is_admin, Response::HTTP_FORBIDDEN, 'Only group admins can remove people.');
        }

        $row = $chat->activeMembers()->where('user_id', $user)->firstOrFail();
        $row->forceFill(['left_at' => now(), 'is_admin' => false])->save();
        $this->system($chat, $me, $user === $me->id ? 'left' : 'removed', ['user_id' => $user, 'name' => $row->user?->name]);

        // A group never loses its last admin: the longest-standing member takes over.
        // An automatic group has none; the administrators look after it.
        if ($chat->auto_key === null && ! $chat->activeMembers()->where('is_admin', true)->exists()) {
            $chat->activeMembers()->oldest()->first()?->forceFill(['is_admin' => true])->save();
        }
        $this->pulse->bump($chat, also: [$user]);

        return response()->json(['ok' => true]);
    }

    /** PATCH chat/chats/{chat}/settings — my own pin, archive, mute, unread mark, clear. */
    public function settings(Request $request, Chat $chat): JsonResponse
    {
        $me = $request->user();
        $member = $this->member($chat, $me);
        $input = $request->validate([
            'pinned' => ['sometimes', 'boolean'],
            'favorite' => ['sometimes', 'boolean'],
            'archived' => ['sometimes', 'boolean'],
            // Hours; 0 unmutes, -1 is "always".
            'mute_hours' => ['sometimes', 'integer', 'min:-1', 'max:8760'],
            'marked_unread' => ['sometimes', 'boolean'],
            'clear' => ['sometimes', 'accepted'],
        ]);

        if (($input['pinned'] ?? false) && $member->pinned_at === null
            && ChatMember::query()->where('user_id', $me->id)->whereNotNull('pinned_at')->whereNull('left_at')->count() >= 3) {
            throw ValidationException::withMessages(['pinned' => 'You can pin up to 3 chats.']);
        }

        if (array_key_exists('pinned', $input)) {
            $member->pinned_at = $input['pinned'] ? now() : null;
        }
        if (array_key_exists('favorite', $input)) {
            $member->favorite_at = $input['favorite'] ? now() : null;
        }
        if (array_key_exists('archived', $input)) {
            $member->archived_at = $input['archived'] ? now() : null;
        }
        if (array_key_exists('mute_hours', $input)) {
            $hours = $input['mute_hours'];
            $member->muted_until = match (true) {
                $hours === 0 => null,
                // "Always": the furthest a TIMESTAMP column holds (2038); 2100 was refused.
                $hours < 0 => Carbon::create(2038, 1, 1),
                default => now()->addHours($hours),
            };
        }
        if (array_key_exists('marked_unread', $input)) {
            $member->marked_unread = $input['marked_unread'];
            // "Mark as read" reads what is there, so the count clears too.
            if (! $input['marked_unread']) {
                $this->readUpToLatest($chat, $member);
            }
        }
        if (! empty($input['clear'])) {
            $member->cleared_at = now();
        }
        $member->save();
        $this->pulse->bump($chat, only: [$me->id]);

        return response()->json(['ok' => true]);
    }

    /** POST chat/read-all — "Mark all read": every chat of mine, read up to now. */
    public function readAll(Request $request): JsonResponse
    {
        $me = $request->user();
        $members = ChatMember::query()->where('user_id', $me->id)->whereNull('left_at')->with('chat')->get();
        foreach ($members as $member) {
            if ($member->chat === null) {
                continue;
            }
            $member->marked_unread = false;
            $this->readUpToLatest($member->chat, $member);
            $member->save();
        }

        return response()->json(['ok' => true]);
    }

    /** My read and delivered marks moved to the chat's latest message; the senders see blue ticks. */
    private function readUpToLatest(Chat $chat, ChatMember $member): void
    {
        $latest = $chat->messages()->max('created_at');
        if ($latest !== null && ($member->read_at === null || $member->read_at->lt(Carbon::parse($latest)))) {
            $member->forceFill(['delivered_at' => $latest, 'read_at' => $latest]);
            $this->pulse->bump($chat);
            $this->nativeNote([$member->user_id], ['type' => 'chat_read', 'chat_id' => $chat->id]);
        }
    }

    /** POST chat/chats/{chat}/typing — "typing…" / "recording audio…" for six seconds. */
    public function typing(Request $request, Chat $chat): JsonResponse
    {
        $this->member($chat, $request->user());
        $input = $request->validate(['state' => ['nullable', 'in:typing,recording,stop']]);
        $this->pulse->typing($chat, $request->user(), $input['state'] ?? 'typing');

        return response()->json(['ok' => true]);
    }

    /** GET chat/pulse — has anything moved? Polled every few seconds. */
    public function pulse(Request $request): JsonResponse
    {
        $me = $request->user();
        $this->pulse->seen($me->id);
        $chatIds = ChatMember::query()->where('user_id', $me->id)->whereNull('left_at')->pluck('chat_id')->all();
        // This handset has this chat on screen: its pushes for it stay quiet
        // there, and only there (WhatsApp; desk 11-27).
        $viewing = $request->query('viewing');
        $device = $request->query('device');
        if (is_string($viewing) && in_array($viewing, $chatIds, true) && is_string($device) && $device !== '' && strlen($device) <= 255) {
            // The platform of the device saying so: that phone's every app stays quiet.
            $platform = DeviceToken::query()->where('user_id', $me->id)->where('token', $device)->value('platform');
            if (is_string($platform)) {
                $this->pulse->viewing($me->id, $platform, $viewing);
            }
        }

        return response()->json(['data' => [
            'rev' => $this->pulse->rev($me->id),
            'typing' => $this->pulse->typingIn($chatIds, $me->id),
        ]]);
    }

    // ── messages ─────────────────────────────────────────────────

    /**
     * GET chat/chats/{chat}/messages?before=&after=
     *
     * Opening a chat delivers and reads what is in it (blue ticks), as WhatsApp.
     */
    public function messages(Request $request, Chat $chat): JsonResponse
    {
        $me = $request->user();
        $member = $this->member($chat, $me);
        $input = $request->validate([
            'before' => ['nullable', 'date'],
            'after' => ['nullable', 'date'],
            'around' => ['nullable', 'uuid'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $limit = (int) ($input['limit'] ?? 60);

        $query = $this->visible($chat, $member)->with(['sender:id,name', 'replyTo.sender:id,name', 'attachments']);
        if (! empty($input['after'])) {
            $rows = $query->where('created_at', '>', $this->ts(Carbon::parse($input['after'])))->oldest('created_at')->limit($limit)->get();
        } else {
            if (! empty($input['around'])) {
                $anchor = $this->visible($chat, $member)->whereKey($input['around'])->firstOrFail();
                $input['before'] = $this->visible($chat, $member)->where('created_at', '>=', $this->ts($anchor->created_at))
                    ->oldest('created_at')->skip(20)->value('created_at')?->addMicrosecond()?->toIso8601ZuluString('microsecond');
            }
            if (! empty($input['before'])) {
                $query->where('created_at', '<', $this->ts(Carbon::parse($input['before'])));
            }
            $rows = $query->latest('created_at')->limit($limit)->get()->reverse()->values();
        }

        $latest = $chat->messages()->max('created_at');
        if ($latest !== null) {
            $wasUnread = $member->read_at === null || $member->read_at->lt(Carbon::parse($latest));
            $member->forceFill([
                'delivered_at' => $latest,
                'read_at' => $latest,
                'marked_unread' => false,
            ])->save();
            $this->pulse->bump($chat);
            if ($wasUnread) {
                $this->nativeNote([$me->id], ['type' => 'chat_read', 'chat_id' => $chat->id]);
            }
        }

        $receipts = $this->receipts($chat, $me);

        return response()->json([
            'data' => $rows->map(fn (ChatMessage $m) => $this->row($m, $me, $receipts))->all(),
            'has_more' => $rows->count() === $limit,
        ]);
    }

    /**
     * POST chat/chats/{chat}/messages — text, a file (multipart `file`), or a
     * call record (kind=call, meta.status, meta.duration).
     */
    public function send(Request $request, Chat $chat, UploadLimits $limits, AttachmentUploader $uploader): JsonResponse
    {
        $me = $request->user();
        $member = $this->member($chat, $me);
        $this->mayWrite($chat, $member);
        $this->notBlocking($chat, $me);

        if ($request->hasFile('file') || $request->has('file')) {
            $limits->assertUploadArrived($request, 'file');
        }

        $input = $request->validate([
            'body' => ['nullable', 'string', 'max:65000'],
            'kind' => ['nullable', 'in:text,image,video,audio,voice,file,call'],
            'reply_to_id' => ['nullable', 'uuid'],
            // @mentions in a group (desk 11-27): ids of members named in the text.
            'mentions' => ['nullable', 'array', 'max:50'],
            'mentions.*' => ['uuid'],
            'meta' => ['nullable', 'array'],
            'meta.status' => ['nullable', 'in:answered,missed,declined,failed'],
            'meta.duration' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'meta.seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'file' => ['nullable', 'file',
                'mimes:'.implode(',', array_unique([...$limits->extensions(), ...self::MEDIA_EXTENSIONS])),
                'max:'.$limits->maxKilobytes()],
        ], $limits->messagesFor('file'));

        $file = $request->file('file');
        $kind = $input['kind'] ?? null;
        $body = isset($input['body']) ? trim($input['body']) : null;

        if ($file !== null) {
            $mime = (string) $file->getMimeType();
            $kind = match (true) {
                $kind === 'voice' => 'voice',
                str_starts_with($mime, 'image/') => 'image',
                str_starts_with($mime, 'video/') => 'video',
                str_starts_with($mime, 'audio/') => 'audio',
                default => 'file',
            };
        } elseif ($kind === 'call') {
            $body = null;
        } else {
            $kind = 'text';
            if ($body === null || $body === '') {
                throw ValidationException::withMessages(['body' => 'Type a message.']);
            }
        }

        $replyTo = null;
        if (! empty($input['reply_to_id'])) {
            $replyTo = $chat->messages()->whereKey($input['reply_to_id'])->first();
            abort_if($replyTo === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'That message is no longer in this chat.');
        }

        // Only people in this group, never myself; kept with their names so the
        // bubble can highlight them as they were called when it was sent.
        $mentions = [];
        if ($chat->type === 'group' && $kind === 'text' && ! empty($input['mentions'])) {
            $mentions = $chat->activeMembers()->with('user:id,name')
                ->whereIn('user_id', array_unique($input['mentions']))->where('user_id', '!=', $me->id)->get()
                ->map(fn (ChatMember $m) => ['id' => $m->user_id, 'name' => $m->user?->name])->values()->all();
        }

        $message = DB::transaction(function () use ($chat, $me, $kind, $body, $replyTo, $input, $file, $uploader, $mentions) {
            $message = ChatMessage::query()->create([
                'organization_id' => $chat->organization_id,
                'chat_id' => $chat->id,
                'sender_id' => $me->id,
                'kind' => $kind,
                'body' => $body === '' ? null : $body,
                'reply_to_id' => $replyTo?->id,
                // A voice note arrives as multipart, where every field is text:
                // stored as "3", it threw `as int` in the app and greyed the
                // whole chat (Jose's iPhone, 12-01). Numbers are kept as numbers.
                'meta' => $kind === 'call' || $kind === 'voice'
                    ? collect($input['meta'] ?? [])->reject(fn ($v) => $v === null)
                        ->map(fn ($v, $k) => in_array($k, ['seconds', 'duration'], true) ? (int) $v : $v)->all()
                    : ($mentions !== [] ? ['mentions' => $mentions] : null),
            ]);
            if ($file !== null) {
                $uploader->upload($me, $message, $file, 'chat_messages');
            }

            return $message;
        });

        $this->delivered($chat, $message);

        // Written to the EzBizi bot: staff Q&A answers it (Grok listens).
        if ($chat->type === 'direct') {
            $other = $chat->activeMembers()->where('user_id', '!=', $me->id)->with('user')->first()?->user;
            if ($other !== null && ChatBot::isBot($other)) {
                event(new ChatBotMessageReceived($message, $me, $other));
            }
        }

        return response()->json(['data' => $this->row(
            $message->load(['sender:id,name', 'replyTo.sender:id,name', 'attachments']),
            $me,
            $this->receipts($chat, $me),
        )], Response::HTTP_CREATED);
    }

    /** POST chat/messages/{chatMessage}/forward — to one or more of my chats (max 5, as WhatsApp). */
    public function forward(Request $request, ChatMessage $chatMessage): JsonResponse
    {
        $me = $request->user();
        $this->member($chatMessage->chat, $me);
        abort_if($chatMessage->deleted_at !== null || in_array($chatMessage->kind, ['call', 'system'], true),
            Response::HTTP_UNPROCESSABLE_ENTITY, 'That message cannot be forwarded.');
        $input = $request->validate(['chat_ids' => ['required', 'array', 'min:1', 'max:5'], 'chat_ids.*' => ['uuid']]);

        foreach (array_unique($input['chat_ids']) as $id) {
            $target = Chat::query()->find($id);
            abort_if($target === null, Response::HTTP_NOT_FOUND);
            $this->mayWrite($target, $this->member($target, $me));

            $copy = DB::transaction(function () use ($target, $me, $chatMessage) {
                $copy = ChatMessage::query()->create([
                    'organization_id' => $target->organization_id,
                    'chat_id' => $target->id,
                    'sender_id' => $me->id,
                    'kind' => $chatMessage->kind,
                    'body' => $chatMessage->body,
                    'forwarded' => true,
                    'meta' => $chatMessage->kind === 'voice' ? $chatMessage->meta : null,
                ]);
                // The same bytes, a second row: each message owns its file's lifetime.
                foreach ($chatMessage->attachments as $a) {
                    $copy->attachments()->make([
                        'organization_id' => $copy->organization_id,
                        'original_name' => $a->original_name,
                        'mime' => $a->mime,
                        'uploaded_by_user_id' => $me->id,
                    ])->forceFill([
                        'disk' => $a->disk, 'path' => $a->path, 'size_bytes' => $a->size_bytes,
                        'checksum' => $a->checksum, 'encrypted' => $a->encrypted,
                    ])->save();
                }

                return $copy;
            });
            $this->delivered($target, $copy);
        }

        return response()->json(['ok' => true]);
    }

    /** PATCH chat/messages/{chatMessage} — edit my own text within 15 minutes. */
    public function edit(Request $request, ChatMessage $chatMessage): JsonResponse
    {
        $me = $request->user();
        $this->member($chatMessage->chat, $me);
        abort_unless($chatMessage->sender_id === $me->id, Response::HTTP_FORBIDDEN, 'You can only edit your own messages.');
        abort_unless($chatMessage->kind === 'text' && $chatMessage->deleted_at === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'Only a text message can be edited.');
        abort_if($chatMessage->created_at->lt(now()->subMinutes(self::EDIT_MINUTES)), Response::HTTP_UNPROCESSABLE_ENTITY,
            'A message can be edited for 15 minutes after it is sent.');

        $input = $request->validate(['body' => ['required', 'string', 'max:65000']]);
        $chatMessage->forceFill(['body' => trim($input['body']), 'edited_at' => now()])->save();
        $this->pulse->bump($chatMessage->chat);

        return response()->json(['data' => $this->row($chatMessage->load(['sender:id,name', 'replyTo.sender:id,name', 'attachments']), $me, $this->receipts($chatMessage->chat, $me))]);
    }

    /** DELETE chat/messages/{chatMessage}?everyone=1 — delete for me, or for everyone (my own, within two days). */
    public function destroy(Request $request, ChatMessage $chatMessage): JsonResponse
    {
        $me = $request->user();
        $chat = $chatMessage->chat;
        $member = $this->member($chat, $me);

        if ($request->boolean('everyone')) {
            $mayAsAdmin = $chat->type === 'group' && $member->is_admin;
            abort_unless($chatMessage->sender_id === $me->id || $mayAsAdmin, Response::HTTP_FORBIDDEN, 'You can only delete your own messages for everyone.');
            abort_if($chatMessage->sender_id === $me->id && $chatMessage->created_at->lt(now()->subDays(2)),
                Response::HTTP_UNPROCESSABLE_ENTITY, 'A message can be deleted for everyone for two days after it is sent.');

            DB::transaction(function () use ($chatMessage, $me) {
                $chatMessage->forceFill(['body' => null, 'deleted_at' => now(), 'reactions' => null, 'meta' => ['deleted_by' => $me->id]])->save();
                $chatMessage->attachments()->get()->each(function ($a) {
                    // Bytes shared with a forwarded copy stay until the last row naming them goes.
                    $shared = Attachment::query()->where('path', $a->path)->whereKeyNot($a->id)->exists();
                    if (! $shared) {
                        app(FileStore::class)->delete($a->path, $a->disk);
                    }
                    $a->delete();
                });
            });
            $this->pulse->bump($chat);
        } else {
            $hidden = $chatMessage->hidden_for ?? [];
            $chatMessage->forceFill(['hidden_for' => array_values(array_unique([...$hidden, $me->id]))])->save();
            $this->pulse->bump($chat, only: [$me->id]);
        }

        return response()->json(['ok' => true]);
    }

    /** POST chat/messages/{chatMessage}/react {emoji} — one reaction each; the same or empty removes it. */
    public function react(Request $request, ChatMessage $chatMessage): JsonResponse
    {
        $me = $request->user();
        $this->member($chatMessage->chat, $me);
        abort_if($chatMessage->deleted_at !== null, Response::HTTP_UNPROCESSABLE_ENTITY);
        $input = $request->validate(['emoji' => ['nullable', 'string', 'max:16']]);

        DB::transaction(function () use ($chatMessage, $me, $input) {
            $row = ChatMessage::query()->whereKey($chatMessage->id)->lockForUpdate()->first();
            $reactions = $row->reactions ?? [];
            $emoji = trim((string) ($input['emoji'] ?? ''));
            if ($emoji === '' || ($reactions[$me->id] ?? null) === $emoji) {
                unset($reactions[$me->id]);
            } else {
                $reactions[$me->id] = $emoji;
            }
            $row->forceFill(['reactions' => $reactions ?: null])->save();
        });
        $this->pulse->bump($chatMessage->chat);

        return response()->json(['ok' => true]);
    }

    /** POST chat/messages/{chatMessage}/star — toggle my star. */
    public function star(Request $request, ChatMessage $chatMessage): JsonResponse
    {
        $me = $request->user();
        $this->member($chatMessage->chat, $me);
        $stars = collect($chatMessage->starred_by ?? []);
        $starred = ! $stars->contains($me->id);
        $chatMessage->forceFill(['starred_by' => ($starred ? $stars->push($me->id) : $stars->reject(fn ($id) => $id === $me->id))->values()->all() ?: null])->save();
        $this->pulse->bump($chatMessage->chat, only: [$me->id]);

        return response()->json(['data' => ['starred' => $starred]]);
    }

    /** GET chat/messages/{chatMessage}/info — who it was delivered to and read by. */
    public function info(Request $request, ChatMessage $chatMessage): JsonResponse
    {
        $me = $request->user();
        $this->member($chatMessage->chat, $me);
        abort_unless($chatMessage->sender_id === $me->id, Response::HTTP_FORBIDDEN, 'Message info is for messages you sent.');

        $rows = $chatMessage->chat->activeMembers()->with('user:id,name')->where('user_id', '!=', $me->id)->get()
            ->map(fn (ChatMember $m) => [
                'id' => $m->user_id,
                'name' => $m->user?->name,
                'read' => $m->read_at !== null && $m->read_at->gte($chatMessage->created_at),
                'delivered' => $m->delivered_at !== null && $m->delivered_at->gte($chatMessage->created_at),
                // When this member last caught up, which is when they had this message at the latest.
                'read_at' => $m->read_at !== null && $m->read_at->gte($chatMessage->created_at) ? $m->read_at->toIso8601String() : null,
                'delivered_at' => $m->delivered_at !== null && $m->delivered_at->gte($chatMessage->created_at) ? $m->delivered_at->toIso8601String() : null,
            ]);

        return response()->json(['data' => $rows->values()]);
    }

    /** GET chat/starred — my starred messages across every chat. */
    public function starred(Request $request): JsonResponse
    {
        return $this->across($request, fn ($q) => $q->whereJsonContains('chat_messages.starred_by', $request->user()->id));
    }

    /** GET chat/calls — my recent calls across every chat, newest first (the Calls tab). */
    public function recentCalls(Request $request): JsonResponse
    {
        $rows = $this->across($request, fn ($q) => $q->where('chat_messages.kind', 'call'))->getData(true)['data'];

        return response()->json(['data' => array_map(fn (array $row) => [
            ...$row,
            'chat_name' => $row['chat']['name'] ?? null,
            // The other party: the colleague in a direct chat, the group otherwise.
            'other' => ($row['chat']['type'] ?? null) === 'direct'
                ? ['user_id' => $row['chat']['user_id'] ?? null, 'name' => $row['chat']['name'] ?? null]
                : ['user_id' => null, 'name' => $row['chat']['name'] ?? null],
            'direction' => $row['mine'] ? 'out' : 'in',
            'missed' => in_array($row['meta']['status'] ?? null, ['missed', 'declined'], true),
            'video' => (bool) ($row['meta']['video'] ?? false),
            'started_at' => $row['meta']['started_at'] ?? $row['sent_at'],
            'duration_s' => (int) ($row['meta']['duration'] ?? 0),
        ], $rows)]);
    }

    /** GET chat/search?q= — messages across every chat I am in. */
    public function search(Request $request): JsonResponse
    {
        $q = mb_strtolower(trim((string) $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q']));
        // Bodies are encrypted at rest, so SQL cannot LIKE them: read my chats'
        // newest texts back and match here.
        // ponytail: the newest 5000 messages with text; an index of hashed words if that falls short.
        $ids = ChatMessage::query()
            ->whereIn('chat_id', ChatMember::query()->where('user_id', $request->user()->id)->whereNull('left_at')->select('chat_id'))
            ->whereNull('deleted_at')->whereNotNull('body')
            ->latest('created_at')->limit(5000)->get(['id', 'body'])
            ->filter(fn (ChatMessage $m) => str_contains(mb_strtolower((string) $m->body), $q))
            ->take(100)->pluck('id');

        return $this->across($request, fn ($query) => $query->whereIn('chat_messages.id', $ids));
    }

    /** GET chat/chats/{chat}/media?kind=media|docs — the chat's photos, videos and documents. */
    public function media(Request $request, Chat $chat): JsonResponse
    {
        $me = $request->user();
        $member = $this->member($chat, $me);
        $kinds = $request->query('kind') === 'docs' ? ['file', 'audio'] : ['image', 'video'];
        $rows = $this->visible($chat, $member)->whereIn('kind', $kinds)->with(['sender:id,name', 'attachments'])
            ->latest('created_at')->limit(200)->get();
        $receipts = $this->receipts($chat, $me);

        return response()->json(['data' => $rows->map(fn ($m) => $this->row($m, $me, $receipts))->values()]);
    }

    // ── calls ────────────────────────────────────────────────────

    /**
     * POST chat/chats/{chat}/calls {video} — start a voice or video call and
     * ring everybody else in the chat. Answers the caller's own token.
     */
    public function startCall(Request $request, Chat $chat): JsonResponse
    {
        $me = $request->user();
        $member = $this->member($chat, $me);
        $this->mayWrite($chat, $member);
        $this->notBlocking($chat, $me);
        $video = $request->boolean('video');
        $connection = $this->calls->connection();
        abort_if($connection === null, Response::HTTP_CONFLICT,
            'Calls need the company Twilio account connected under Communication › Settings.');

        // One call at a time per chat: a second Call press joins the one in progress.
        $call = $chat->messages()->where('kind', 'call')
            ->where('created_at', '>', now()->subHours(4))
            ->latest('created_at')->get()
            ->first(fn (ChatMessage $m) => in_array($m->meta['status'] ?? null, ['ringing', 'ongoing'], true));

        if ($call === null) {
            $call = ChatMessage::query()->create([
                'organization_id' => $chat->organization_id,
                'chat_id' => $chat->id,
                'sender_id' => $me->id,
                'kind' => 'call',
                'meta' => [
                    'status' => 'ringing',
                    'video' => $video,
                    'started_at' => now()->toIso8601String(),
                    'joined' => [$me->id],
                ],
            ]);
            $this->calls->ring($chat, $call, $me, $video);
            $this->delivered($chat, $call);
        }

        return $this->callAnswer($connection, $me, $call->fresh(), $chat, Response::HTTP_CREATED);
    }

    /** GET v1/chat/call — the page a call runs in (resources/views/chat-call.blade.php). Public, holds nothing. */
    public function callPage(): \Illuminate\Http\Response
    {
        return response()->view('chat-call')->withHeaders([
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'Permissions-Policy' => 'camera=(self), microphone=(self), autoplay=(self)',
        ]);
    }

    /** GET chat/calls/ringing — calls ringing for me now. One cache read; the whole app polls it. */
    public function ringing(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->calls->ringingFor($request->user()->id)]);
    }

    /** POST chat/calls/{chatMessage}/join — answer, or join a group call in progress. */
    public function joinCall(Request $request, ChatMessage $chatMessage): JsonResponse
    {
        $me = $request->user();
        $chat = $this->callChat($chatMessage, $me);
        $status = $chatMessage->meta['status'] ?? null;
        abort_unless(in_array($status, ['ringing', 'ongoing'], true), Response::HTTP_GONE, 'That call has ended.');
        $connection = $this->calls->connection();
        abort_if($connection === null, Response::HTTP_CONFLICT,
            'Calls need the company Twilio account connected under Communication › Settings.');

        DB::transaction(function () use ($chatMessage, $me) {
            $row = ChatMessage::query()->whereKey($chatMessage->id)->lockForUpdate()->first();
            $meta = $row->meta ?? [];
            $meta['joined'] = array_values(array_unique([...($meta['joined'] ?? []), $me->id]));
            if (($meta['status'] ?? null) === 'ringing') {
                $meta['status'] = 'ongoing';
                $meta['answered_at'] = now()->toIso8601String();
            }
            $row->forceFill(['meta' => $meta])->save();
        });
        $this->calls->silence($chatMessage, $chat->type === 'direct' ? null : [$me->id]);
        $this->nativeNote([$me->id], ['type' => 'chat_call_end', 'chat_id' => $chat->id, 'call_id' => $chatMessage->id, 'reason' => 'answered_elsewhere']);
        $this->pulse->bump($chat);

        return $this->callAnswer($connection, $me, $chatMessage->fresh(), $chat);
    }

    /** POST chat/calls/{chatMessage}/decline — stop it ringing for me; a 1:1 call ends there. */
    public function declineCall(Request $request, ChatMessage $chatMessage): JsonResponse
    {
        $me = $request->user();
        $chat = $this->callChat($chatMessage, $me);
        if ($chat->type === 'direct' && ($chatMessage->meta['status'] ?? null) === 'ringing') {
            $this->endCall($chatMessage, 'declined');
        } else {
            $this->calls->silence($chatMessage, [$me->id]);
        }
        $this->pulse->bump($chat);

        return response()->json(['ok' => true]);
    }

    /**
     * POST chat/calls/{chatMessage}/leave {alone} — I hung up. A 1:1 call, or
     * the last person out of a group call (`alone`, as the call page saw the
     * room), ends it: answered with its length, or missed if nobody came.
     */
    public function leaveCall(Request $request, ChatMessage $chatMessage): JsonResponse
    {
        $me = $request->user();
        $chat = $this->callChat($chatMessage, $me);
        $alone = $request->boolean('alone');
        $status = $chatMessage->meta['status'] ?? null;
        if (in_array($status, ['ringing', 'ongoing'], true) && ($chat->type === 'direct' || $alone)) {
            $this->endCall($chatMessage, $status === 'ringing' ? 'missed' : 'answered');
        }
        $this->pulse->bump($chat);

        return response()->json(['ok' => true]);
    }

    private function endCall(ChatMessage $call, string $status): void
    {
        DB::transaction(function () use ($call, $status) {
            $row = ChatMessage::query()->whereKey($call->id)->lockForUpdate()->first();
            $meta = $row->meta ?? [];
            if (! in_array($meta['status'] ?? null, ['ringing', 'ongoing'], true)) {
                return;
            }
            $meta['status'] = $status;
            $meta['duration'] = isset($meta['answered_at'])
                ? max(0, (int) Carbon::parse($meta['answered_at'])->diffInSeconds(now(), true))
                : 0;
            $row->forceFill(['meta' => $meta])->save();
        });
        $this->calls->silence($call);
        // Stop the ring on every handset, the caller's other ones too.
        $this->nativeNote($call->chat->members()->pluck('user_id')->all(), [
            'type' => 'chat_call_end', 'chat_id' => $call->chat_id, 'call_id' => $call->id,
            'reason' => match ($status) {
                'missed' => 'missed', 'answered' => 'answered_elsewhere', default => 'cancelled'
            },
        ]);

        // Nobody answered: "Missed voice call" on everyone else's phone.
        $call->refresh();
        if ($status === 'missed' && ($call->meta['status'] ?? null) === 'missed') {
            $chat = $call->chat;
            $others = $chat->activeMembers()->where('user_id', '!=', $call->sender_id)->pluck('user_id')->all();
            if ($others !== []) {
                $from = $call->sender?->name ?? 'Someone';
                $this->push($others, $chat->type === 'group' ? (string) $chat->name : $from,
                    ($chat->type === 'group' ? $from.': ' : '').$this->callLine($call), $chat->organization_id, $chat->id, hidden: null,
                    native: ['type' => 'chat_message', 'message_id' => $call->id, 'sender' => $from, 'body' => $this->callLine($call),
                        'is_group' => $chat->type === 'group' ? '1' : '0', 'sent_at' => (string) $call->created_at->getTimestampMs()]);
            }
        }
    }

    private function callChat(ChatMessage $call, User $me): Chat
    {
        $chat = $call->chat;
        $this->member($chat, $me);
        abort_unless($call->kind === 'call', Response::HTTP_NOT_FOUND);

        return $chat;
    }

    private function callAnswer(PhoneConnection $connection, User $me, ChatMessage $call, Chat $chat, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json(['data' => [
            'call_id' => $call->id,
            'chat_id' => $chat->id,
            'room' => $this->calls->room($call),
            'video' => (bool) ($call->meta['video'] ?? false),
            'group' => $chat->type === 'group',
            'identity' => $me->id,
            'token' => $this->calls->token($connection, $me, $call),
            // Who the page names on each tile: identity is a user id.
            'names' => $chat->activeMembers()->with('user:id,name')->get()
                ->mapWithKeys(fn (ChatMember $m) => [$m->user_id => $m->user?->name])->all(),
            'ring_seconds' => ChatCalls::RING_SECONDS,
        ]], $status);
    }

    // ── helpers ──────────────────────────────────────────────────

    /** @param callable(Builder): void $narrow */
    private function across(Request $request, callable $narrow): JsonResponse
    {
        $me = $request->user();
        $members = ChatMember::query()->where('user_id', $me->id)->whereNull('left_at')->get()->keyBy('chat_id');

        $query = ChatMessage::query()
            ->whereIn('chat_id', $members->keys())
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('hidden_for')->orWhereJsonDoesntContain('hidden_for', $me->id))
            ->with(['sender:id,name', 'attachments', 'chat.activeMembers.user:id,name']);
        $this->withoutBlocked($query, $me->id);
        $narrow($query);

        $rows = $query->latest('created_at')->limit(100)->get()
            ->filter(fn (ChatMessage $m) => $members[$m->chat_id]->cleared_at === null || $m->created_at->gt($members[$m->chat_id]->cleared_at))
            ->map(fn (ChatMessage $m) => [
                ...$this->row($m, $me, []),
                'chat' => $this->chatRow($m->chat, $me),
            ]);

        return response()->json(['data' => $rows->values()]);
    }

    // ── block and report (App Review 1.2, 11-28) ─────────────────

    /**
     * The people this person blocked, read once per request. Kept on the
     * request, not on $this: the route reuses one controller instance.
     *
     * @return string[]
     */
    private function blocked(string $userId): array
    {
        $memo = request()->attributes;
        $key = "chat.blocked.{$userId}";
        if (! $memo->has($key)) {
            $memo->set($key, ChatBlock::blockedBy($userId));
        }

        return $memo->get($key);
    }

    /** Messages and calls from people this person blocked are not theirs to see; system lines stay. */
    private function withoutBlocked(Builder $q, string $userId): void
    {
        $blocked = $this->blocked($userId);
        if ($blocked !== []) {
            $q->where(fn ($q) => $q->where('chat_messages.kind', 'system')->orWhereNull('chat_messages.sender_id')->orWhereNotIn('chat_messages.sender_id', $blocked));
        }
    }

    /** A direct chat with someone I blocked takes no messages or calls until I unblock (WhatsApp). */
    private function notBlocking(Chat $chat, User $me): void
    {
        if ($chat->type !== 'direct') {
            return;
        }
        $other = $chat->activeMembers()->where('user_id', '!=', $me->id)->value('user_id');
        abort_if($other !== null && in_array($other, $this->blocked($me->id), true),
            Response::HTTP_FORBIDDEN, 'You blocked this contact. Unblock them to send a message or call.');
    }

    /** GET chat/blocks: the colleagues I blocked. */
    public function blocks(Request $request): JsonResponse
    {
        $ids = $this->blocked($request->user()->id);

        return response()->json(['data' => User::query()->whereKey($ids)->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()]);
    }

    /** POST chat/blocks {user_id}: their messages, calls and notifications stop reaching me. */
    public function block(Request $request): JsonResponse
    {
        $me = $request->user();
        $id = (string) $request->validate(['user_id' => ['required', 'uuid']])['user_id'];
        abort_if($id === $me->id, Response::HTTP_UNPROCESSABLE_ENTITY, 'You cannot block yourself.');
        abort_if(User::query()->whereKey($id)->doesntExist(), Response::HTTP_NOT_FOUND);

        $this->blockPerson($me, $id);

        return response()->json(['ok' => true], Response::HTTP_CREATED);
    }

    private function blockPerson(User $me, string $id): void
    {
        ChatBlock::query()->firstOrCreate(
            ['user_id' => $me->id, 'blocked_user_id' => $id],
            ['organization_id' => $me->organization_id]);
        request()->attributes->remove("chat.blocked.{$me->id}");
        $this->calls->silenceFrom($me->id, $id);
        $this->pulse->bumpUser($me->id);
    }

    /** DELETE chat/blocks/{user}: unblock. */
    public function unblock(Request $request, string $user): JsonResponse
    {
        $me = $request->user();
        $user = User::query()->whereKey($user)->firstOrFail()->id;
        ChatBlock::query()->where('user_id', $me->id)->where('blocked_user_id', $user)->delete();
        $this->pulse->bumpUser($me->id);

        return response()->json(['ok' => true]);
    }

    /**
     * POST chat/messages/{chatMessage}/report {reason, note?, block?}: to the
     * organization's administrators (a pop-up) and to EzBizi (Development,
     * Chat reports), with the text as it is now. `block` also blocks the sender.
     */
    public function report(Request $request, ChatMessage $chatMessage): JsonResponse
    {
        $me = $request->user();
        $member = $this->member($chatMessage->chat, $me);
        abort_unless($this->visible($chatMessage->chat, $member)->whereKey($chatMessage->id)->exists(), Response::HTTP_NOT_FOUND);
        $input = $request->validate([
            'reason' => ['required', 'in:'.implode(',', ChatReport::REASONS)],
            'note' => ['nullable', 'string', 'max:1000'],
            'block' => ['nullable', 'boolean'],
        ]);
        abort_if($chatMessage->sender_id === null || $chatMessage->sender_id === $me->id || $chatMessage->kind === 'system',
            Response::HTTP_UNPROCESSABLE_ENTITY, 'Only a message from someone else can be reported.');

        $report = ChatReport::query()->updateOrCreate(
            ['chat_message_id' => $chatMessage->id, 'reporter_id' => $me->id],
            [
                'organization_id' => $chatMessage->organization_id,
                'sender_id' => $chatMessage->sender_id,
                'reason' => $input['reason'],
                'note' => $input['note'] ?? null,
                'body' => $chatMessage->body ?? $this->preview($chatMessage),
                'reviewed_at' => null,
                'reviewed_by' => null,
            ]);

        if ($report->wasRecentlyCreated) {
            $sender = $chatMessage->sender?->name ?? 'a colleague';
            $admins = User::query()->where('is_active', true)->whereKeyNot($me->id)->with('role')->get()
                ->filter(fn (User $u) => $u->isAdministrator());
            if ($admins->isNotEmpty()) {
                Notification::insert($admins->map(fn (User $u) => [
                    'id' => (string) Str::uuid7(),
                    'organization_id' => $chatMessage->organization_id,
                    'user_id' => $u->id,
                    'source' => 'alert',
                    'title' => Str::limit("Chat report: {$me->name} reported a message from {$sender} ({$input['reason']})", 250, '…'),
                    'body' => Str::limit((string) $report->body, 500, '…'),
                    'subject_type' => ChatReport::class,
                    'subject_id' => $report->id,
                    'created_at' => now(),
                ])->values()->all());
            }
        }

        if ($request->boolean('block')) {
            $this->blockPerson($me, (string) $chatMessage->sender_id);
        }

        return response()->json(['ok' => true], Response::HTTP_CREATED);
    }

    /** What this member can see in a chat: after their clear, not hidden by them, and not before they joined a group. */
    private function visible(Chat $chat, ChatMember $member): Builder
    {
        $q = ChatMessage::query()->where('chat_id', $chat->id)
            ->where(fn ($q) => $q->whereNull('hidden_for')->orWhereJsonDoesntContain('hidden_for', $member->user_id));
        $this->withoutBlocked($q, $member->user_id);
        if ($member->cleared_at !== null) {
            $q->where('created_at', '>', $this->ts($member->cleared_at));
        }

        return $q;
    }

    /** A moment as the query builder must see it: its default format drops microseconds. */
    private function ts(Carbon|\DateTimeInterface $at): string
    {
        return $at->format('Y-m-d H:i:s.u');
    }

    private function member(Chat $chat, User $user): ChatMember
    {
        $member = $chat->members()->where('user_id', $user->id)->whereNull('left_at')->first();
        abort_if($member === null, Response::HTTP_NOT_FOUND);

        return $member;
    }

    private function adminOfGroup(Chat $chat, User $me): ?ChatMember
    {
        // An automatic group follows the role (ChatAutoGroups); only an
        // administrator changes who is in it (Jose, 11-27).
        if ($chat->auto_key !== null) {
            abort_unless($me->isAdministrator(), Response::HTTP_FORBIDDEN, 'This group follows the role by itself; only an administrator changes it.');

            return $chat->members()->where('user_id', $me->id)->whereNull('left_at')->first();
        }

        $member = $this->member($chat, $me);
        abort_unless($chat->type === 'group', Response::HTTP_UNPROCESSABLE_ENTITY, 'A direct chat has no members to manage.');
        abort_unless($member->is_admin, Response::HTTP_FORBIDDEN, 'Only group admins can do that.');

        return $member;
    }

    private function mayWrite(Chat $chat, ChatMember $member): void
    {
        abort_if($chat->type === 'group' && $chat->only_admins_send && ! $member->is_admin,
            Response::HTTP_FORBIDDEN, 'Only admins can send messages to this group.');
    }

    /** An active colleague in this organization who can use Chat; 404 otherwise. */
    private function colleague(string $id): User
    {
        $user = User::query()->whereKey($id)->where('is_active', true)->first();
        abort_if($user === null || ! $user->hasPermission('phone.chat.view'), Response::HTTP_NOT_FOUND, 'That person cannot use Chat.');

        return $user;
    }

    private function system(Chat $chat, User $by, string $event, array $meta = []): void
    {
        ChatMessage::query()->create([
            'organization_id' => $chat->organization_id,
            'chat_id' => $chat->id,
            'sender_id' => $by->id,
            'kind' => 'system',
            'meta' => ['event' => $event, ...$meta],
        ]);
        $chat->forceFill(['last_message_at' => now()])->save();
    }

    /**
     * After a new message: touch the chat, unarchive it for others, move
     * everyone's pulse, push the absent. Public for ChatBot, whose posts go out
     * exactly as a person's do.
     */
    public function delivered(Chat $chat, ChatMessage $message): void
    {
        $chat->forceFill(['last_message_at' => $message->created_at])->save();
        // The sender has read their own message; nobody else has yet.
        $chat->members()->where('user_id', $message->sender_id)->update(['read_at' => $message->created_at->format('Y-m-d H:i:s.u'), 'delivered_at' => $message->created_at->format('Y-m-d H:i:s.u')]);
        // A new message brings an archived chat back for everyone not muting it, as WhatsApp.
        $chat->members()->whereNotNull('archived_at')->where(fn ($q) => $q->whereNull('muted_until')->orWhere('muted_until', '<', now()))->update(['archived_at' => null]);
        $this->pulse->bump($chat);

        $sender = $message->sender?->name ?? 'Someone';
        $title = $chat->type === 'group' ? (string) $chat->name : $sender;
        $line = ($chat->type === 'group' ? $sender.': ' : '').$this->preview($message);

        // A ringing call reaches every phone, muted chat or not, whatever else is open.
        if ($message->kind === 'call' && ($message->meta['status'] ?? null) === 'ringing') {
            $everyone = $chat->activeMembers()->where('user_id', '!=', $message->sender_id)->pluck('user_id')
                ->diff(ChatBlock::blockersOf((string) $message->sender_id))->values()->all();
            if ($everyone !== []) {
                $this->push($everyone, $title, $line, $chat->organization_id, $chat->id, urgent: true, hidden: null,
                    native: ['type' => 'chat_call', 'call_id' => $message->id, 'sender' => $sender,
                        'video' => ($message->meta['video'] ?? false) ? '1' : '0', 'is_group' => $chat->type === 'group' ? '1' : '0'],
                    ttl: 30);
            }

            return;
        }

        // Every phone of everyone not muting it, open elsewhere or not; only a
        // handset with this chat on screen stays quiet (see push()).
        // A mention reaches a person who muted the group (WhatsApp).
        $mentioned = array_column((array) ($message->meta['mentions'] ?? []), 'id');
        $recipients = $chat->activeMembers()->where('user_id', '!=', $message->sender_id)->get()
            ->reject(fn (ChatMember $m) => $m->isMuted() && ! in_array($m->user_id, $mentioned, true))->pluck('user_id')
            ->diff(ChatBlock::blockersOf((string) $message->sender_id))->values()->all();
        if ($recipients === []) {
            return;
        }

        $this->push($recipients, $title, $line, $chat->organization_id, $chat->id, native: [
            'type' => 'chat_message', 'message_id' => $message->id, 'sender' => $sender,
            'body' => $this->preview($message), 'is_group' => $chat->type === 'group' ? '1' : '0',
            'sent_at' => (string) $message->created_at->getTimestampMs(),
        ]);
    }

    /**
     * Pushes go after the response in a request, so the person who sent waits
     * for nothing. From a job or a command (ChatBot) there is no response, and a
     * queue worker never "terminates" between jobs, so they are queued instead.
     */
    private function later(\Closure $work): void
    {
        $job = dispatch(self::tenanted($work));
        if (! app()->runningInConsole() || app()->runningUnitTests()) {
            $job->afterResponse();
        }
    }

    /**
     * $work bound to the tenant it was made in. A queued closure runs in the
     * worker, which has no tenant: ChatBot's posts from jobs and tinker failed
     * there reading Settings ("No tenant in context", desk 12-02).
     */
    public static function tenanted(\Closure $work): \Closure
    {
        $organization = app(TenantContext::class)->id();

        return static function () use ($work, $organization) {
            $tenant = app(TenantContext::class);
            if ($organization === null || $tenant->id() === $organization) {
                return $work();
            }

            return $tenant->run(Organization::query()->findOrFail($organization), $work);
        };
    }

    /** @param string[] $userIds push to these people's devices, after the response is sent */
    /**
     * A push per person: tapping it opens the chat (`chat:{id}`, read by the
     * app as it reads the bell's rows), one stack per chat, and the icon's
     * badge is everything they have not read (WhatsApp, Jose 11-27). `urgent`
     * uses Android's urgent channel: an incoming call.
     */
    private function push(array $userIds, string $title, string $line, string $organization, string $chatId, bool $urgent = false, ?string $hidden = 'New message', array $native = [], ?int $ttl = null): void
    {
        $userIds = array_values($userIds);
        $this->later(static function () use ($userIds, $title, $line, $organization, $chatId, $urgent, $hidden, $native, $ttl) {
            $push = app(PushSender::class);
            $org = Organization::query()->find($organization);
            if (! $push->configured() || $org === null || ! app(SettingsResolver::class)->get('notifications.push_enabled', $org)) {
                return;
            }
            $pulse = app(ChatPulse::class);
            $prefs = User::query()->withoutGlobalScopes()->whereIn('id', $userIds)->pluck('preferences', 'id')
                ->map(fn ($p) => is_array($p) ? $p : (array) json_decode((string) $p, true))->all();
            // One app per person and platform: EzChat where installed, else
            // EzBizi (PushRouting; Jose 12-03, every push came once per app).
            // A deleted EzChat's push goes on to EzBizi at once (PushRouting::deliver).
            PushRouting::deliver(DeviceToken::query()->withoutGlobalScopes()->whereIn('user_id', $userIds)->get(), PushRouting::CHAT,
                fn (Collection $picked) => $picked
                // Not the handset with this very chat open.
                    ->reject(fn (DeviceToken $d) => ! $urgent && $pulse->isViewing($d->user_id, $d->platform, $chatId))
                    ->groupBy('user_id')
                    ->each(function (Collection $devices, string $userId) use ($push, $title, $line, $chatId, $urgent, $hidden, $prefs, $native, $ttl) {
                        $chats = ChatMember::query()->withoutGlobalScopes()->where('user_id', $userId)->whereNull('left_at')->pluck('chat_id')->all();
                        // "Show preview" off: who wrote, never what (a call line is not private).
                        $private = $hidden !== null && (($prefs[$userId] ?? [])['chat.show_preview'] ?? true) === false;
                        $badge = ChatMessage::unreadFor($userId, $chats)->count();
                        // EzChat's icon counts chat; EzBizi's (when it carries chat
                        // here) counts its bell as well, so neither shows the other's.
                        $badgeFor = fn (DeviceToken $d) => $d->app === 'ezchat' ? $badge : $badge + PushRouting::bellUnread($userId, $d->app ?: 'ezbizi');
                        // A handset that draws Chat itself (Android, 11-27) gets the data;
                        // the rest get a ready notification.
                        [$draws, $plain] = $devices->partition(fn (DeviceToken $d) => $native !== [] && $d->drawsChat());
                        // A ringing call on an iPhone with a VoIP token: CallKit, and no
                        // alert as well for that app (Apple, 11-27).
                        if (($native['type'] ?? null) === 'chat_call') {
                            $voip = $plain->filter(fn (DeviceToken $d) => $d->platform === 'ios_voip');
                            if ($voip->isNotEmpty()) {
                                app(ApnsSender::class)->sendRaw($voip, [
                                    'type' => 'chat_call', 'call_id' => $native['call_id'], 'chat_id' => $chatId,
                                    'caller_name' => $native['sender'] ?? $title, 'video' => ($native['video'] ?? '0') === '1',
                                ], 'voip');
                                $apps = $voip->pluck('app')->all();
                                $plain = $plain->reject(fn (DeviceToken $d) => $d->platform === 'ios' && in_array($d->app, $apps, true));
                            }
                        }
                        foreach ($draws->groupBy(fn (DeviceToken $d) => $badgeFor($d)) as $count => $group) {
                            $push->sendData($group, [...$native, 'chat_id' => $chatId, 'title' => $title,
                                'body' => $private ? $hidden : ($native['body'] ?? $line), 'badge' => (int) $count], $ttl);
                        }
                        foreach ($plain->groupBy(fn (DeviceToken $d) => $badgeFor($d)) as $count => $group) {
                            $push->send($group, $title, $private ? $hidden : $line, urgent: $urgent, notificationId: 'chat:'.$chatId,
                                thread: 'chat-'.$chatId, badge: (int) $count,
                                category: ($native['type'] ?? null) === 'chat_message' ? 'CHAT_MESSAGE' : null);
                        }
                    }));
        });
    }

    /**
     * A quiet note to the handsets that draw Chat themselves: `chat_call_end`
     * stops a ring everywhere, `chat_read` clears a chat's notification once
     * it was read on another device (Android, 11-27).
     */
    private function nativeNote(array $userIds, array $data): void
    {
        $userIds = array_values(array_unique($userIds));
        if ($userIds === []) {
            return;
        }
        $this->later(static function () use ($userIds, $data) {
            $push = app(PushSender::class);
            // The apps that show Chat only: EzTech and EzCall have no chat to clear (desk 12-03 #14).
            $all = DeviceToken::query()->withoutGlobalScopes()->whereIn('user_id', $userIds)->whereIn('app', ['ezchat', 'ezbizi'])->get();
            $devices = $all->filter(fn (DeviceToken $d) => $d->drawsChat());
            if ($push->configured() && $devices->isNotEmpty()) {
                $push->sendData($devices, $data);
            }
            // iPhones: a background push the app reads the same way.
            $phones = $all->filter(fn (DeviceToken $d) => $d->platform === 'ios');
            if ($phones->isNotEmpty()) {
                app(ApnsSender::class)->sendRaw($phones, $data, 'background');
            }
        });
    }

    /**
     * Other members' receipts: the earliest anyone has read / been delivered to.
     * A message is read (blue) when everyone else has read it, as WhatsApp groups.
     *
     * @return array{read: ?Carbon, delivered: ?Carbon}
     */
    private function receipts(Chat $chat, User $me): array
    {
        $others = $chat->activeMembers()->where('user_id', '!=', $me->id)->get(['read_at', 'delivered_at']);
        if ($others->isEmpty()) {
            return ['read' => null, 'delivered' => null];
        }

        return [
            'read' => $others->contains(fn ($m) => $m->read_at === null) ? null : $others->min('read_at'),
            'delivered' => $others->contains(fn ($m) => $m->delivered_at === null) ? null : $others->min('delivered_at'),
        ];
    }

    private function chatRow(Chat $chat, User $me): array
    {
        $members = $chat->relationLoaded('activeMembers') ? $chat->activeMembers : $chat->activeMembers()->with('user:id,name')->get();
        $other = $chat->type === 'direct' ? $members->firstWhere('user_id', '!=', $me->id) : null;

        return [
            'id' => $chat->id,
            'type' => $chat->type,
            // Automatic (Dispatchers / Technicians): no Leave, no Remove.
            'auto' => $chat->auto_key !== null,
            'name' => $chat->type === 'direct' ? ($other?->user?->name ?? 'Former colleague') : $chat->name,
            'user_id' => $other?->user_id,
            // A direct chat with someone I blocked: the composer offers Unblock instead.
            'blocked' => $other !== null && in_array($other->user_id, $this->blocked($me->id), true),
            'member_count' => $members->count(),
            'member_names' => $chat->type === 'group' ? $members->map(fn ($m) => $m->user_id === $me->id ? 'You' : $m->user?->name)->filter()->values() : [],
            'online' => $other ? in_array($other->user_id, $this->pulse->online([$other->user_id]), true) : false,
            'last_seen' => $other ? $this->pulse->lastSeen($other->user_id) : null,
            // EzChat's job line: "JOB-05112 · Hartford". Number and city only,
            // shown to every member; opening the job is still the job's policy.
            'job' => $chat->job_id === null ? null : (function () use ($chat) {
                $job = $chat->relationLoaded('job') ? $chat->job : $chat->job()->with('customer:id,city')->first();

                return $job === null ? null : ['id' => $job->id, 'number' => $job->number, 'city' => $job->customer?->city];
            })(),
        ];
    }

    /** @param array{read?: ?Carbon, delivered?: ?Carbon} $receipts */
    private function row(ChatMessage $m, User $me, array $receipts): array
    {
        $mine = $m->sender_id === $me->id;
        $attachment = $m->attachments->first();
        $reactions = collect($m->reactions ?? []);

        return [
            'id' => $m->id,
            'chat_id' => $m->chat_id,
            'kind' => $m->kind,
            'body' => $m->deleted_at ? null : $m->body,
            'mine' => $mine,
            'sender_id' => $m->sender_id,
            'sender_name' => $m->sender?->name,
            'sent_at' => $m->created_at?->toIso8601ZuluString('microsecond'),
            'edited' => $m->edited_at !== null,
            'deleted' => $m->deleted_at !== null,
            'forwarded' => $m->forwarded,
            'meta' => $m->meta,
            'starred' => in_array($me->id, $m->starred_by ?? [], true),
            'reactions' => $reactions->groupBy(fn ($e) => $e, preserveKeys: true)->map(fn ($who, $emoji) => [
                'emoji' => $emoji,
                'count' => $who->count(),
                'mine' => ($reactions[$me->id] ?? null) === $emoji,
                'user_ids' => $who->keys()->values(),
            ])->values(),
            'status' => ! $mine || in_array($m->kind, ['system', 'call'], true) ? null : match (true) {
                ($receipts['read'] ?? null) !== null && $receipts['read']->gte($m->created_at) => 'read',
                ($receipts['delivered'] ?? null) !== null && $receipts['delivered']->gte($m->created_at) => 'delivered',
                default => 'sent',
            },
            'reply_to' => $m->replyTo ? [
                'id' => $m->replyTo->id,
                'sender_name' => $m->replyTo->sender_id === $me->id ? 'You' : $m->replyTo->sender?->name,
                'kind' => $m->replyTo->kind,
                'body' => $m->replyTo->deleted_at ? null : mb_substr((string) $m->replyTo->body, 0, 200),
            ] : null,
            'attachment' => $attachment && ! $m->deleted_at ? [
                'id' => $attachment->id,
                'name' => $attachment->original_name,
                'mime' => $attachment->mime,
                'size' => $attachment->size_bytes,
            ] : null,
        ];
    }

    private function snippet(ChatMessage $m, User $me, Chat $chat): array
    {
        return [
            'id' => $m->id,
            'kind' => $m->kind,
            'text' => $this->preview($m),
            'mine' => $m->sender_id === $me->id,
            'sender_name' => $m->sender_id === $me->id ? 'You' : $m->sender?->name,
            'sent_at' => $m->created_at?->toIso8601ZuluString('microsecond'),
            'deleted' => $m->deleted_at !== null,
            'status' => $m->sender_id === $me->id && ! in_array($m->kind, ['system', 'call'], true)
                ? $this->row($m, $me, $this->receipts($chat, $me))['status'] : null,
        ];
    }

    private function preview(ChatMessage $m): string
    {
        if ($m->deleted_at !== null) {
            return 'This message was deleted';
        }

        return match ($m->kind) {
            'image' => '📷 '.($m->body ?: 'Photo'),
            'video' => '🎥 '.($m->body ?: 'Video'),
            'voice' => '🎤 Voice message',
            'audio' => '🎵 '.($m->body ?: 'Audio'),
            'file' => '📄 '.($m->body ?: ($m->attachments->first()?->original_name ?? 'Document')),
            'call' => $this->callLine($m),
            'system' => $this->systemLine($m),
            default => mb_substr((string) $m->body, 0, 200),
        };
    }

    private function callLine(ChatMessage $m): string
    {
        $video = (bool) ($m->meta['video'] ?? false);
        $what = $video ? 'video call' : 'voice call';
        $icon = $video ? '🎥' : '📞';

        return match ($m->meta['status'] ?? '') {
            'missed' => "{$icon} Missed {$what}",
            'declined' => "{$icon} Declined {$what}",
            'ringing' => "{$icon} Incoming {$what}",
            'ongoing' => "{$icon} ".ucfirst($what).' in progress',
            default => "{$icon} ".ucfirst($what),
        };
    }

    private function systemLine(ChatMessage $m): string
    {
        $who = $m->sender?->name ?? 'Someone';
        $meta = $m->meta ?? [];

        return match ($meta['event'] ?? '') {
            'created' => "{$who} created group \"".($meta['name'] ?? '').'"',
            'renamed' => "{$who} changed the group name to \"".($meta['name'] ?? '').'"',
            'described' => "{$who} changed the group description",
            'added' => "{$who} added ".($meta['name'] ?? 'someone'),
            'removed' => "{$who} removed ".($meta['name'] ?? 'someone'),
            'left' => "{$who} left",
            default => '',
        };
    }
}
