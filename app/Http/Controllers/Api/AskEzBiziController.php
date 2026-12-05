<?php

namespace App\Http\Controllers\Api;

use App\Jobs\AnswerEzAiTurn;
use App\Models\AskThread;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Http\InternalRequest;
use App\Services\Leads\CallTranscripts;
use App\Models\Suggestion;
use App\Support\Ai\AppAsk;
use App\Support\Ai\GrokCli;
use App\Support\Files\FileStore;
use App\Support\Files\UploadLimits;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * EzAI (Jose, 2026-12-01, design 220 A): chat with an AI that reads the
 * app as you (AppAsk: GET-only, your permissions), then file the conversation
 * as a Suggestion and watch it move. Private to the asker, like Suggestions:
 * every query filters user_id, a colleague's thread is a 404, no audit rows.
 */
class AskEzBiziController extends Controller
{
    private const TURNS = 8;

    private const WRITING = 'Writing the answer';

    /** The turn's real steps so far, and where the app reads them while it waits. */
    private array $steps = [];

    private ?string $stepsKey = null;

    private float $stepAt = 0.0;

    public function __construct(private readonly FileStore $store, private readonly UploadLimits $limits) {}

    public function index(Request $request): JsonResponse
    {
        // Pinned on top, then the newest (Jose 12-03); archived ones come too, the app folds them away.
        // Search reads the words too, not only the titles (Jose 12-04).
        $q = trim((string) $request->query('q', ''));
        $like = '%'.addcslashes($q, '%_\\').'%';
        $rows = AskThread::query()->where('user_id', $request->user()->getKey())
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('title', 'like', $like)->orWhere('messages', 'like', $like)))
            ->orderByRaw('pinned_at is null')->latest('pinned_at')->orderByRaw('position is null')->orderBy('position')->latest('updated_at')->get()
            ->map(fn (AskThread $t) => [
                'id' => $t->id,
                'title' => $t->title,
                'updated_at' => $t->updated_at?->toIso8601String(),
                'mode' => $t->mode ?? AskThread::ASSISTANT,
                'status' => $t->status,
                'release_version' => $t->release_version,
                'pinned' => $t->pinned_at !== null,
                'archived' => $t->archived_at !== null,
                'section' => $t->section,
                'parent_id' => $t->parent_id,
                'unread' => self::unread($t),
            ]);

        return response()->json(['data' => $rows]);
    }

    /** An answer or a team reply they have not opened since (Jose 12-04: the dots). */
    private static function unread(AskThread $t): bool
    {
        $messages = $t->messages ?? [];
        $last = $messages[array_key_last($messages) ?? 0] ?? null;
        if ($last === null || ! in_array($last['role'] ?? '', ['assistant', 'team'], true)) {
            return false;
        }

        return $t->last_read_at === null || \Illuminate\Support\Carbon::parse($last['at'])->gt($t->last_read_at);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $thread = $this->mine($request, $id);
        // Opened is read; not activity, so the list order stays.
        $thread->timestamps = false;
        $thread->forceFill(['last_read_at' => now()])->save();
        $thread->timestamps = true;

        return response()->json(['data' => $this->present($thread)]);
    }

    public function store(Request $request): JsonResponse
    {
        $mode = $request->input('mode') === AskThread::BUILD ? AskThread::BUILD : AskThread::ASSISTANT;
        abort_if($mode === AskThread::BUILD && ! $request->user()->hasPermission('ask_ezbizi.build'), 403, 'Build is for the people who shape EzBizi.');
        [$body, $files] = $this->input($request);
        $thread = AskThread::create([
            'user_id' => $request->user()->getKey(),
            'title' => self::autoTitle([['role' => 'user', 'body' => $body]]),
            'messages' => [],
            'mode' => $mode,
        ]);

        return response()->json(['data' => $this->present($this->turn($request, $thread, $body, $files))], 201);
    }

    public function message(Request $request, string $id): JsonResponse
    {
        $thread = $this->mine($request, $id);
        [$body, $files] = $this->input($request);

        return response()->json(['data' => $this->present($this->turn($request, $thread, $body, $files))]);
    }

    /**
     * EzAI dictation (Jose 12-02 "add mic support"): speech in, text out for
     * the composer. The server's own Whisper (field recordings, lead calls);
     * the audio lives in a temp file for the run and is never stored.
     */
    public function dictate(Request $request, CallTranscripts $whisper): JsonResponse
    {
        $request->validate(['audio' => ['required', 'file', 'max:10240']]);
        try {
            $segments = $whisper->whisperSegments((string) $request->file('audio')->get(), 60);
        } catch (\RuntimeException) {
            return response()->json(['message' => 'Could not make out the recording. Try again, or type it.'], 503);
        }
        if ($segments === null) {
            return response()->json(['message' => 'Dictation is busy for a moment. Try again in a few seconds.'], 409);
        }

        return response()->json(['data' => ['text' => trim(implode(' ', array_map(fn ($s) => trim((string) ($s['text'] ?? '')), $segments)))]]);
    }

    /** Rename (Jose 12-02); an empty name gives back the automatic one. */
    public function rename(Request $request, string $id): JsonResponse
    {
        $thread = $this->mine($request, $id);
        $in = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:80'],
            'pinned' => ['sometimes', 'boolean'],
            'archived' => ['sometimes', 'boolean'],
            'section' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z0-9-]{1,40}$/'],
            'parent' => ['sometimes', 'nullable', 'uuid'],
            'unread' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('parent', $in)) {
            // Nested one level under another of theirs, never under itself or its own child.
            $parent = $in['parent'] === null ? null : $this->mine($request, (string) $in['parent']);
            abort_if($parent !== null && ($parent->id === $thread->id || $parent->parent_id === $thread->id), 422, 'It cannot sit under itself.');
            // One level: under the one it sits under, when that one is still theirs.
            $root = $parent?->parent_id === null ? null : AskThread::query()->where('user_id', $request->user()->getKey())->find($parent->parent_id);
            $thread->parent_id = $root?->id ?? $parent?->id;
        }
        if (array_key_exists('section', $in)) {
            $thread->section = $in['section'];
        }
        if (array_key_exists('unread', $in)) {
            $thread->last_read_at = $in['unread'] ? null : now();
        }
        if (array_key_exists('title', $in)) {
            $title = trim((string) $in['title']);
            $thread->title = $title !== '' ? $title : self::autoTitle($thread->messages);
        }
        foreach (['pinned' => 'pinned_at', 'archived' => 'archived_at'] as $flag => $column) {
            if (array_key_exists($flag, $in)) {
                $thread->{$column} = $in[$flag] ? ($thread->{$column} ?? now()) : null;
            }
        }
        // Pinning or archiving is not activity: the list order by last message stays.
        $thread->timestamps = array_key_exists('title', $in);
        $thread->save();

        return response()->json(['data' => $this->present($thread)]);
    }

    /** "Hello", "hi there", "thanks": not what a conversation is about. */
    public static function isGreeting(string $text): bool
    {
        return (bool) preg_match('/^\W*(hi|hello|hey|hola|good (morning|afternoon|evening)|thanks?|thank you|ok(ay)?|yo)\b[\w\s!.,?]{0,12}$/i', trim($text));
    }

    /** The first message that is not a greeting, else the first one. */
    public static function autoTitle(array $messages): string
    {
        $asked = collect($messages)->where('role', 'user')->pluck('body')->map(fn ($b) => trim((string) $b))->filter();
        $title = $asked->first(fn ($b) => ! self::isGreeting($b)) ?? $asked->first() ?? 'Conversation';

        return Str::limit(preg_replace('/\s+/', ' ', $title), 80, '…');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $thread = $this->mine($request, $id);
        if ($thread->suggestion_id !== null) {
            return response()->json(['message' => 'This conversation is a suggestion now, so it stays.'], 422);
        }
        foreach ($thread->personalDataFiles() as $f) {
            $this->store->delete($f['path'], $f['disk']);
        }
        $thread->delete();
        // What sat under it stands on its own.
        AskThread::query()->where('user_id', $request->user()->getKey())->where('parent_id', $thread->id)->update(['parent_id' => null]);

        return response()->json([], 204);
    }

    public function attachment(Request $request, string $id, string $message, int $index): StreamedResponse
    {
        $thread = $this->mine($request, $id);
        $f = collect($thread->messages)->firstWhere('id', $message)['files'][$index] ?? null;
        abort_if($f === null, 404);

        return $this->store->serve($f['path'], $f['disk'], $f['mime'], $f['name'], disposition: 'attachment');
    }

    // ── internals ────────────────────────────────────────────────

    private function turn(Request $request, AskThread $thread, string $body, array $files): AskThread
    {
        $messages = $thread->messages;
        $messages[] = ['id' => (string) Str::uuid(), 'role' => 'user', 'body' => $body, 'cites' => [], 'files' => $files, 'at' => now()->toIso8601String()];
        $thread->update(['messages' => $messages]);
        if (self::isGreeting((string) $thread->title) && ! self::isGreeting($body)) {
            $thread->update(['title' => self::autoTitle($messages)]);
        }

        if ($thread->mode === AskThread::BUILD) {
            // A Build thread reaches EzBizi's team: only with Build (EzBizi's own organization).
            abort_unless($request->user()->hasPermission('ask_ezbizi.build'), 403, 'Build is for the people who shape EzBizi.');
            // The team answers (ask:reply); one receipt for the first message, then quiet.
            if ($thread->status === null) {
                $messages[] = ['id' => (string) Str::uuid(), 'role' => 'assistant', 'body' => self::SENT, 'cites' => [], 'files' => [], 'at' => now()->toIso8601String()];
                $thread->update(['messages' => $messages, 'status' => AskThread::RECEIVED]);
            }

            return $thread;
        }

        if (! GrokCli::configured()) {
            abort(503, 'The AI is not available right now. Your message is saved; try again in a minute.');
        }

        // Its own worker (Jose 12-03): the answer is written by AnswerEzAiTurn on the `ezai` queue,
        // and the app polls for it. Inline (sync) until EZAI_QUEUE_CONNECTION names the worker's connection.
        $turn = (string) $request->input('turn', '');
        AnswerEzAiTurn::dispatch($thread->id, (string) $request->user()->getKey(), $body, $files,
            Str::isUuid($turn) ? $turn : (string) Str::uuid(), $this->view($request), self::here($request));

        return $thread->refresh();
    }

    /**
     * Stop (Jose 12-03): the answer being written is dropped when it lands
     * (answer() checks), and the thread says so at once. Nothing had run: a
     * write waits for its Confirm.
     */
    public function cancel(Request $request, string $id): JsonResponse
    {
        $thread = $this->mine($request, $id);
        self::failTurn($thread, 'Stopped. Nothing was changed.');

        return response()->json(['data' => $this->present($thread->refresh())]);
    }

    /** Try again: the last answer that did not come (failed or stopped) is asked once more. */
    public function retry(Request $request, string $id): JsonResponse
    {
        $thread = $this->mine($request, $id);
        $messages = $thread->messages;
        $last = $messages[array_key_last($messages) ?? 0] ?? null;
        abort_unless($thread->mode !== AskThread::BUILD && ($last['failed'] ?? false), 422, 'There is nothing to try again.');
        abort_unless(GrokCli::configured(), 503, 'The AI is not available right now. Try again in a minute.');
        array_pop($messages);
        $thread->update(['messages' => $messages]);
        $asked = collect($messages)->where('role', 'user')->last();
        abort_if($asked === null, 422, 'There is nothing to try again.');
        $turn = (string) $request->input('turn', '');
        AnswerEzAiTurn::dispatch($thread->id, (string) $request->user()->getKey(), (string) $asked['body'], $asked['files'] ?? [],
            Str::isUuid($turn) ? $turn : (string) Str::uuid(), $this->view($request), self::here($request));

        return response()->json(['data' => $this->present($thread->refresh())]);
    }

    /**
     * Branch (Jose 12-04, like Claude's fork): a new conversation with this
     * one's history up to a message (all of it when none is named), its own
     * copies of the attachments, sitting under the one it came from.
     */
    public function branch(Request $request, string $id): JsonResponse
    {
        $thread = $this->mine($request, $id);
        abort_if($thread->mode !== AskThread::ASSISTANT, 422, 'Only an Assistant conversation can be branched.');
        $upTo = (string) $request->input('message', '');
        $messages = [];
        foreach ($thread->messages ?? [] as $m) {
            $m['files'] = array_values(array_filter(array_map(fn ($f) => ($bytes = $this->store->contents($f['path'], $f['disk'])) === null ? null
                : [...$f, 'path' => $this->store->putContents($bytes, dirname($f['path']), pathinfo($f['path'], PATHINFO_EXTENSION), $f['disk'])],
                $m['files'] ?? [])));
            unset($m['action']);   // a write offered there is not offered again here
            $messages[] = $m;
            if ($upTo !== '' && $m['id'] === $upTo) {
                break;
            }
        }
        $copy = AskThread::create([
            'user_id' => $request->user()->getKey(),
            'title' => Str::limit('Branch: '.$thread->title, 80, '…'),
            'messages' => $messages,
            'mode' => AskThread::ASSISTANT,
            'section' => $thread->section,
            'parent_id' => $thread->parent_id ?? $thread->id,
            'last_read_at' => now(),
        ]);

        return response()->json(['data' => $this->present($copy)], 201);
    }

    /** Move up / Move down: the order they put a group in. */
    public function order(Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['uuid']])['ids'];
        $mine = AskThread::query()->where('user_id', $request->user()->getKey())->whereIn('id', $ids)->get()->keyBy('id');
        foreach (array_values($ids) as $i => $tid) {
            if ($t = $mine->get($tid)) {
                $t->timestamps = false;
                $t->forceFill(['position' => $i])->save();
            }
        }

        return response()->json([], 204);
    }

    /** A change to EzBizi for someone without Build (Shneor 12-04): filed as their suggestion with one tap. */
    private const SUGGEST = 'That is a change to EzBizi itself. Tap Send as a suggestion and it goes to the EzBizi team with your words.';

    /**
     * "Send as a suggestion": the message the offer answered becomes their
     * Suggestion, the same record the Suggestions mode files (its table,
     * statuses, pop-ups), attachments copied.
     */
    public function toSuggestion(Request $request, string $id, string $message): JsonResponse
    {
        $thread = $this->mine($request, $id);
        $msgs = collect($thread->messages);
        $i = $msgs->search(fn ($m) => $m['id'] === $message);
        abort_if($i === false || ! ($msgs[$i]['offer_suggestion'] ?? false), 404);
        $asked = $msgs->slice(0, $i)->where('role', 'user')->last();
        abort_if($asked === null, 404);
        $files = array_values(array_filter(array_map(fn ($f) => ($bytes = $this->store->contents($f['path'], $f['disk'])) === null ? null
            : [...$f, 'path' => $this->store->putContents($bytes, $this->store->directoryFor('suggestions', $request->user()->organization_id),
                pathinfo($f['path'], PATHINFO_EXTENSION), $f['disk'])], array_slice($asked['files'] ?? [], 0, Suggestion::MAX_FILES))));
        $suggestion = Suggestion::create([
            'user_id' => $request->user()->getKey(),
            'body' => mb_substr((string) $asked['body'], 0, 2000),
            'files' => $files ?: null,
            'status' => Suggestion::STATUS_NEW,
        ]);
        $all = $thread->messages;
        $all[$i]['offer_suggestion'] = false;
        $all[$i]['suggestion_id'] = $suggestion->id;
        $all[] = ['id' => (string) Str::uuid(), 'role' => 'assistant', 'body' => 'Sent as a suggestion. You will see its status in your list.',
            'cites' => [], 'files' => [], 'at' => now()->toIso8601String()];
        $thread->update(['messages' => $all]);

        return response()->json(['data' => $this->present($thread->refresh())], 201);
    }

    /** "Couldn't finish": the asker sees why, in the thread, and can ask again. */
    public const COULD_NOT_FINISH = 'I could not finish that one. Please try again.';

    /** An answer that will not come, written so the app stops waiting. */
    public static function failTurn(AskThread $thread, string $why): void
    {
        $messages = $thread->refresh()->messages;
        if (($messages[array_key_last($messages) ?? 0]['role'] ?? null) !== 'user') {
            return;
        }
        $messages[] = ['id' => (string) Str::uuid(), 'role' => 'assistant', 'body' => $why, 'cites' => [], 'files' => [], 'failed' => true, 'at' => now()->toIso8601String()];
        $thread->update(['messages' => $messages]);
    }

    /** The deadline of the answer being written: the worker kills at 115 s. */
    private float $deadline = INF;

    private function left(): int
    {
        return (int) ($this->deadline - microtime(true));
    }

    /**
     * The answer to the thread's newest message, as the asker (AnswerEzAiTurn).
     * The asker's Request is rebuilt for what reads it: who they are, the turn
     * for the live steps, and the Company · Branch their screen was set to.
     *
     * @param  list<array<string, mixed>>  $files
     */
    public function answer(User $user, AskThread $thread, string $body, array $files, string $turn, ?string $view, ?string $here = null): void
    {
        $request = Request::create('/api/v1/ask', 'POST', array_filter(['turn' => $turn, 'view' => $view, 'here' => $here]));
        $request->setUserResolver(fn () => $user);
        $this->deadline = microtime(true) + 105;
        $messages = $thread->messages;
        // The message being answered is their newest; once it is not the last (Stop, or answered), nothing more.
        $asked = $messages[array_key_last($messages) ?? 0] ?? null;
        if (($asked['role'] ?? null) !== 'user') {
            return;
        }
        $asked = $asked['id'];

        $this->stepsKey = Str::isUuid($turn) ? 'ask-turn:'.$user->getKey().':'.$turn : null;
        $started = microtime(true);
        $this->step('Understanding your message');
        // Each read lands done; after it the answer is being written, so the trace never sits idle.
        AppAsk::$onRead = function (string $path, ?int $n): void {
            if (($this->steps[array_key_last($this->steps)]['label'] ?? null) === self::WRITING) {
                array_pop($this->steps);
            }
            $this->step('Reading '.((self::cites([$path])[0]['label'] ?? null) ?: $path).($n === null ? '' : ' · '.$n.' found'), done: true);
            $this->step(self::WRITING);
        };

        // ponytail: attachments are stored and shown, the model gets their names only; pass the images when a screenshot question needs them.
        $named = $files === [] ? '' : ' [attached: '.implode(', ', array_column($files, 'name')).']';
        try {
            $route = $this->route($request, $thread, $body.$named);
            $this->step(match ($route['kind'] ?? 'answer') {
                'change' => 'A change to EzBizi itself',
                'open' => 'Finding the screen',
                'act' => 'Preparing it for your Confirm',
                default => 'Looking it up in EzBizi',
            });
            [$reply, $extra, $a] = match ($route['kind'] ?? 'answer') {
                'change' => $request->user()->hasPermission('ask_ezbizi.build')
                    ? ['That is a change to EzBizi itself. Tap Send to Build and the EzBizi team takes it from here.', ['offer_build' => true], []]
                    // Never "go find an admin" (Shneor 12-04): one tap files it as their suggestion.
                    : [self::SUGGEST, ['offer_suggestion' => true], []],
                'open' => [...$this->open($request, (array) ($route['open'] ?? [])), []],
                'act' => [...$this->propose((array) ($route['act'] ?? [])), []],
                default => [null, [], AppAsk::answerWithMedia($request->user(), $body.$named, max(10, min(75, $this->left() - 5)), $this->context($thread).$this->looking($request).$this->where($request), $this->view($request), rich: true)],
            };
        } catch (\Throwable $e) {
            // Never silent (Jonathan 12-03): whatever broke, the thread says so and can be tried again.
            if (! $e instanceof \RuntimeException) {
                report($e);
            }
            $this->step(null);
            self::failTurn($thread, self::COULD_NOT_FINISH);

            return;
        } finally {
            AppAsk::$onRead = null;
        }
        $this->step(null);

        $reply ??= (string) ($a['reply'] ?? 'I could not find an answer to that. Try asking another way.');
        if (str_contains($reply, self::CHANGE_MARKER)) {
            $build = $request->user()->hasPermission('ask_ezbizi.build');
            $reply = $build ? 'That is a change to EzBizi itself. Tap Send to Build and the EzBizi team takes it from here.' : self::SUGGEST;
            $extra = $build ? ['offer_build' => true] : ['offer_suggestion' => true];
        }

        $messages = $thread->fresh()?->messages ?? [];
        if (($messages[array_key_last($messages) ?? 0]['id'] ?? null) !== $asked) {
            return;   // stopped while it was being written
        }
        $messages[] = [
            'id' => (string) Str::uuid(),
            'role' => 'assistant',
            'body' => self::plain(self::redact($reply)),
            'cites' => self::cites($a['read'] ?? []),
            'files' => [],
            'media' => $a['media'] ?? [],
            // Phase 3 (Jose 12-03): a small table, the records it is about, next questions.
            'table' => $a['table'] ?? null,
            'records' => $a['records'] ?? [],
            'follow_ups' => $a['follow_ups'] ?? [],
            ...$extra,
            'steps' => $this->steps,
            'thought_ms' => (int) round((microtime(true) - $started) * 1000),
            'at' => now()->toIso8601String(),
        ];
        $thread->update(['messages' => $messages]);
    }

    /**
     * One real step: the one before it is done (with its time), this one runs.
     * Null closes the last. Kept 5 minutes for the app's poll (turnSteps).
     */
    private function step(?string $label, bool $done = false): void
    {
        $now = microtime(true);
        $last = array_key_last($this->steps);
        if ($last !== null && ! $this->steps[$last]['done']) {
            $this->steps[$last]['done'] = true;
            $this->steps[$last]['ms'] = (int) round(($now - $this->stepAt) * 1000);
        }
        if ($label !== null) {
            $this->steps[] = ['label' => $label, 'done' => $done, 'ms' => $done ? 0 : null];
        }
        $this->stepAt = $now;
        if ($this->stepsKey !== null) {
            \Illuminate\Support\Facades\Cache::put($this->stepsKey, $this->steps, 300);
        }
    }

    /** The steps of a turn still running, for the app's live trace (only the asker's own). */
    public function turnSteps(Request $request, string $turn): JsonResponse
    {
        abort_unless(Str::isUuid($turn), 404);

        return response()->json(['data' => \Illuminate\Support\Facades\Cache::get('ask-turn:'.$request->user()->getKey().':'.$turn, [])]);
    }

    /**
     * What this message wants (Jose 12-02): an answer, a change to EzBizi
     * itself (to the team), a screen opened, or an action done in EzBizi as
     * the asker. One short call before the answer.
     *
     * @return array{kind: string, open?: array, act?: array}
     */
    private function route(Request $request, AskThread $thread, string $message): array
    {
        $tabs = collect(app(ModuleRegistry::class)->all())
            ->map(fn ($m) => '- '.$m->key.' ('.$m->label.')'.(empty($m->tabs) ? '' : ': '.collect($m->tabs)->map(fn ($t) => $t->key.' ('.$t->label.')')->implode(', ')))
            ->implode("\n");
        $o = ['type' => 'object', 'additionalProperties' => false];

        $openSchema = [...$o, 'properties' => ['scope' => ['type' => 'string'], 'module' => ['type' => 'string'], 'tab' => ['type' => 'string'],
            'record_type' => ['type' => 'string'], 'record_id' => ['type' => 'string'], 'params' => ['type' => 'string']]];
        $talk = $this->looking($request).$this->where($request)
            ."\n\nCONVERSATION SO FAR:\n".$this->transcript($thread, 6, skipLast: true)."\n\nMESSAGE: {$message}\n\n";

        // 1) The route, short (desk 12-02: the 39 KB action list made every turn 5-24 s): rules, screens, companies.
        // The CLI now and then stops on "max turns reached" (Jonathan 12-03, twice): once more, then just answer.
        $routeOnce = fn (string $prompt, array $schema) => GrokCli::ask($prompt, $schema, max(5, min(30, $this->left() - 40)));
        $route = (function (string $prompt, array $schema) use ($routeOnce) {
            foreach ([1, 2] as $try) {
                try {
                    return $routeOnce($prompt, $schema);
                } catch (\RuntimeException) {
                    if ($try === 2 || $this->left() < 60) {
                        return ['kind' => 'answer'];
                    }
                }
            }
        })(
            'You route one message from a staff member to the EzBizi app\'s assistant.'
            ."\n\n".AppAsk::business($request->user(), true)
            ."MODULES AND TABS (key (label)):\n{$tabs}".$talk
            .'Decide what the MESSAGE wants:'
            ."\n- \"act\": do something to their own records now - create, update, assign, move, archive or delete a task, "
            .'job, lead, customer, note, tag or any record. (Only the kind; the action is worked out next.)'
            ."\n- \"open\": take them to a screen. Fill open: module key, tab key, a record type and id when named; scope = "
            .'company:ID or franchise:ID when they name one (organization = all); params: from=YYYY-MM-DD&to=YYYY-MM-DD '
            .'(last week = the previous Monday to Sunday), search=words, status=Name.'
            ."\n- \"change\": ONLY a request to change the EzBizi software itself - a new feature, screen, button, report, "
            .'setting that does not exist, or a bug. Creating or editing their data is never a change.'
            ."\n- \"answer\": a question, a how-to, numbers to read, anything else.",
            [...$o, 'required' => ['kind'], 'properties' => [
                'kind' => ['type' => 'string', 'enum' => ['answer', 'change', 'open', 'act']],
                'open' => $openSchema,
            ]],
        );
        if (($route['kind'] ?? '') !== 'act') {
            return $route;
        }

        // 2) An action: now the write list, and one read round for ids it does not have (a board, a customer).
        $actSchema = [...$o, 'required' => ['act', 'reads'], 'properties' => [
            'act' => [...$o, 'properties' => ['method' => ['type' => 'string'], 'path' => ['type' => 'string'],
                'body' => ['type' => 'string'], 'rows' => ['type' => 'integer'], 'summary' => ['type' => 'string']]],
            'reads' => ['type' => 'array', 'items' => [...$o, 'required' => ['path', 'query'],
                'properties' => ['path' => ['type' => 'string'], 'query' => ['type' => 'string']]]],
        ]];
        // One retry: the one-turn CLI now and then stops on "max turns reached" (prod 12-03, Natalie's start date).
        $ask = function (string $prompt, array $schema, int $timeout) {
            try {
                return GrokCli::ask($prompt, $schema, max(5, min($timeout, $this->left() - 5)));
            } catch (\RuntimeException $e) {
                if ($this->left() < 25) {
                    throw $e;
                }

                return GrokCli::ask($prompt, $schema, max(5, min($timeout, $this->left() - 5)));
            }
        };
        $plan = fn (string $data) => $ask(
            'Work out the ONE call that does what the staff member asks, in their EzBizi data.'
            ."\n\n".AppAsk::business($request->user(), true)
            ."WRITES (METHOD path [fields]):\n".AppAsk::writeCatalogue().$talk
            .($data === '' ? '' : "DATA YOU READ:\n{$data}\n\n")
            .'Fill act: ONE method and path from WRITES with its {placeholders} filled, body = a JSON object string with '
            .'the fields, rows = records touched, summary = one plain sentence of exactly what will be done, with the '
            .'values; a change to a value says from what to what when you read the current one. Nothing runs until they confirm, so when several records fit (which board, which customer) pick '
            .'the most likely one and name it in the summary. Only paths in WRITES; if none fits, leave act.path empty.'
            .($data === '' ? ' If you need ids you do not have (which board, which customer), leave act empty and put '
                .'up to 3 GET paths from READS that list them in reads (e.g. task-boards, customers?search=Smith).'
                ."

READS (GET path [query]):
".AppAsk::catalogue() : ' reads stays empty.'),
            $actSchema,
            45,
        );
        $a = $plan('');
        $reads = array_slice((array) ($a['reads'] ?? []), 0, 3);
        if (empty($a['act']['path']) && $reads !== []) {
            $data = AppAsk::fetch($request->user(), $reads, $this->view($request));
            $a = $plan(mb_substr(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 20000));
        }

        return ['kind' => 'act', 'act' => (array) ($a['act'] ?? [])];
    }

    /**
     * A screen, if the asker reaches it: the sidebar's own gates (the tab's
     * view permission, or the module's when no tab is named). Carried to the
     * app as a deep-link path (DeepLinks.openPath).
     *
     * @return array{0: string, 1: array}
     */
    private function open(Request $request, array $o): array
    {
        $module = app(ModuleRegistry::class)->get((string) ($o['module'] ?? ''));
        if ($module === null) {
            return ['I could not tell which screen you mean. Try naming the module and tab.', []];
        }
        $tab = collect($module->tabs)->first(fn ($t) => $t->key === ($o['tab'] ?? ''));
        $where = $module->label.($tab ? ' › '.$tab->label : '');
        if (! $request->user()->hasPermission($tab ? $module->key.'.'.($tab->action ?? $tab->key.'.view') : "{$module->key}.view")) {
            return ["You don't have access to {$where}. An administrator can give it to you.", []];
        }
        $scope = trim((string) ($o['scope'] ?? ''));
        if ($scope !== '' && ! $this->reaches($request, $scope)) {
            return ["You don't have access to that company or branch.", []];
        }
        parse_str(ltrim((string) ($o['params'] ?? ''), '?'), $params);
        $params = array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $params), fn ($v) => $v !== '');
        $record = trim((string) ($o['record_id'] ?? ''));
        $path = '/'.$module->key.($record !== '' && in_array($module->key, ['jobs', 'leads', 'customers', 'tasks'], true)
            ? '/'.rawurlencode($record)
            : '?'.http_build_query(array_filter(['tab' => $tab?->key, 'label' => $tab?->label]) + $params));

        // ponytail: the params ride in the path, but screens do not read them yet (DeepLink carries module, tab, record);
        // so the reply never claims they were set. A screen that adopts them can drop the second sentence.
        $for = $scope === '' ? '' : ' for '.$this->scopeName($request, $scope);

        // Screens that read a link's dates so far (DeepLink.params); elsewhere the reply says so rather than claim it.
        $applied = array_intersect_key($params, array_flip(self::APPLIES[$module->key] ?? []));
        $range = isset($applied['from']) || isset($applied['to']) ? ', '.($applied['from'] ?? $applied['to']).' to '.($applied['to'] ?? $applied['from']) : '';
        $rest = array_diff_key($applied, ['from' => 1, 'to' => 1]);
        $set = $rest ? ' ('.implode(', ', array_map(fn ($k, $v) => "{$k} {$v}", array_keys($rest), $rest)).')' : '';
        $left = array_diff_key($params, $applied);

        return ['Opened '.$where.$for.$range.$set.'.'.($left ? ' Set the '.implode(', ', array_keys($left)).' there; that screen does not take them from me yet.' : ''),
            ['open' => array_filter(['path' => $path, 'label' => $where, 'scope' => $scope ?: null])]];
    }

    /**
     * An action waiting for the asker's Confirm: nothing runs here. Deletes
     * and anything over 10 rows need a second Confirm.
     *
     * @return array{0: string, 1: array}
     */
    private function propose(array $a): array
    {
        $method = strtoupper((string) ($a['method'] ?? ''));
        $path = (string) preg_replace('#^/?(api/)?v1/#', '', trim((string) ($a['path'] ?? ''), '/'));
        $body = json_decode((string) ($a['body'] ?? ''), true);
        if (! in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true) || ! $this->writable($method, $path)) {
            return ['I could not find a way to do that here. Try saying it another way.', []];
        }
        $rows = max(1, (int) ($a['rows'] ?? 1), is_array($body) && array_is_list($body) ? count($body) : 1);
        $summary = self::plain(trim((string) ($a['summary'] ?? ''))) ?: "{$method} {$path}";

        return [$summary.' Tap Confirm to do it, or Cancel.', ['action' => [
            'method' => $method, 'path' => $path, 'body' => is_array($body) ? $body : null,
            'summary' => $summary, 'rows' => $rows, 'twice' => $method === 'DELETE' || $rows > 10, 'state' => 'pending',
        ]]];
    }

    private function writable(string $method, string $path): bool
    {
        if ($path === '' || str_contains($path, '..') || ! preg_match('#^[A-Za-z0-9_\-./]+$#', $path)
            || ! AppAsk::allowed($path) || str_starts_with($path, 'ask/')) {
            return false;
        }
        try {
            $r = Route::getRoutes()->match(Request::create('/api/v1/'.$path, $method));
        } catch (\Throwable) {
            return false;
        }

        return in_array('tenant', $r->gatherMiddleware(), true);
    }

    /**
     * The asker's Confirm (or Cancel) on an action card. It runs as them,
     * their permissions and reach; a 403 stays a 403. Written to the audit
     * log with the thread; the reply says only what the API returned.
     */
    public function act(Request $request, string $id, string $message): JsonResponse
    {
        $thread = $this->mine($request, $id);
        $input = $request->validate(['decision' => ['required', Rule::in(['confirm', 'cancel'])], 'again' => ['boolean']]);
        $messages = $thread->messages;
        $i = collect($messages)->search(fn ($m) => $m['id'] === $message);
        $action = $i === false ? null : ($messages[$i]['action'] ?? null);
        abort_if($action === null, 404);
        if ($action['state'] !== 'pending') {
            return response()->json(['message' => 'That action is already '.$action['state'].'.'], 422);
        }
        if ($input['decision'] === 'confirm' && $action['twice'] && ! ($input['again'] ?? false)) {
            return response()->json(['message' => 'This deletes or changes many records. Confirm once more to do it.', 'again' => true], 409);
        }

        $user = $request->user();
        if ($input['decision'] === 'cancel') {
            $messages[$i]['action']['state'] = 'cancelled';
            $result = 'Cancelled. Nothing was changed.';
        } elseif (! $this->writable($action['method'], $action['path'])) {
            $messages[$i]['action']['state'] = 'failed';
            $result = 'That can no longer be done here. Nothing was changed.';
        } else {
            $token = $user->createToken('EzAI action', ['*'], now()->addMinutes(2));
            try {
                $as = Request::create('/');
                $as->headers->set('Authorization', 'Bearer '.$token->plainTextToken);
                $as->setUserResolver(fn () => $user);
                $response = InternalRequest::send($as, $action['method'], '/api/v1/'.$action['path'], $action['body'], ['Accept' => 'application/json']);
            } finally {
                $token->accessToken->delete();
            }
            $status = $response->getStatusCode();
            $json = json_decode((string) $response->getContent(), true);
            $messages[$i]['action']['state'] = $status < 400 ? 'done' : 'failed';
            $messages[$i]['action']['status'] = $status;
            $said = is_array($json) && is_string($json['message'] ?? null) ? $json['message'] : '';
            $made = is_array($json) ? ($json['data']['id'] ?? $json['id'] ?? null) : null;
            $result = match (true) {
                // EzBizi's own words when it gives them (Refusal: what is missing and who can give it).
                $status === 403 => 'EzBizi refused: '.($said !== '' && $said !== 'This action is unauthorized.'
                    ? rtrim($said, '.').'.' : 'you do not have permission for that.').' Nothing was changed.',
                $status >= 400 => "EzBizi refused it (HTTP {$status})".($said !== '' ? ": {$said}" : '.').' Nothing was changed.',
                default => "Done. EzBizi answered HTTP {$status}".(is_scalar($made) ? ", record {$made}" : '').($said !== '' ? ": {$said}" : '.'),
            };
            $audit = app(AuditLogger::class);
            $audit->log('ask_ezbizi.action', $thread, [], [
                'thread' => $thread->id, 'method' => $action['method'], 'path' => $action['path'],
                'body' => $action['body'], 'status' => $status,
            ], actor: $user);
        }
        $messages[] = ['id' => (string) Str::uuid(), 'role' => 'assistant', 'body' => self::redact($result), 'cites' => [], 'files' => [], 'at' => now()->toIso8601String()];
        $thread->update(['messages' => $messages]);

        return response()->json(['data' => $this->present($thread->fresh())]);
    }

    /** The model's "this asks for a change" (Jose 12-02: EzAI is a relay to the EzBizi team). */
    private const CHANGE_MARKER = 'SEND_TO_TEAM';

    /** What each screen applies from a link (DeepLink.params, Jose 12-02); anything else the reply asks them to set. */
    private const APPLIES = [
        'reports' => ['from', 'to'],
        'jobs' => ['search', 'status'],
        'customers' => ['search'],
        'tasks' => ['search'],
    ];

    public const SENT = "Sent to the EzBizi team. You'll get updates right here.";

    /** No markdown headings; *bold* and **bold** stay, the app draws them bold (Bar 12-02). */
    public static function plain(string $text): string
    {
        return preg_replace('/^#{1,6}\s+/m', '', $text) ?? $text;
    }

    /** What EzAI adds to the staff Q&A prompt: where it runs, the app's map, and the thread so far. */
    private function context(AskThread $thread): string
    {
        $map = collect(app(ModuleRegistry::class)->all())
            ->map(fn ($m) => '- '.$m->label.(empty($m->tabs) ? '' : ': '.collect($m->tabs)->pluck('label')->implode(', ')))
            ->implode("\n");

        return "\n\nYou are answering inside the app's EzAI tab, for someone who helps run the business and "
            .'shapes the software. Questions can be about the data ("why does Reports show 28?": read it and explain '
            .'which records make the number) or about the app itself ("can EzBizi do X?": answer from the modules and '
            .'tabs below; or how to do something). Every message also reaches the EzBizi team, who build what is asked. When the '
            .'message asks for a change, a fix or a new feature, reply with exactly '.self::CHANGE_MARKER.' and nothing '
            .'else. Never say what you cannot do, never talk about suggestions, never say you did something you did not '
            .'do. Plain text; *bold* is fine, no other markdown. Never repeat a password, '
            .'key, token or card number, and nothing about another organization. '
            ."\n\nTHE APP'S MODULES AND TABS:\n{$map}\n\nCONVERSATION SO FAR (oldest first):\n".$this->transcript($thread, self::TURNS, skipLast: true)."\n";
    }

    private function transcript(AskThread $thread, int $turns, bool $skipLast = false): string
    {
        $m = collect($thread->messages);
        if ($skipLast) {
            $m = $m->slice(0, -1);
        }

        return $m->take(-$turns)->map(fn ($x) => strtoupper($x['role']).': '.Str::limit($x['body'], 800))->implode("\n") ?: '(none)';
    }

    /** "reports/calls?from=…" → {label: "Reports › Calls", path}. */
    public static function cites(array $paths): array
    {
        $registry = app(ModuleRegistry::class);

        return collect($paths)->map(function (string $p) use ($registry) {
            $path = strtok(explode(' @', $p)[0], '?');   // "jobs?x=1 @company:ID": the read's view rides after the path
            $parts = array_values(array_filter(explode('/', $path), fn ($s) => preg_match('/^[a-z][a-z-]*$/', $s)));
            if ($parts === []) {
                return null;
            }
            $head = $registry->get(str_replace('-', '_', $parts[0]))?->label ?? Str::headline($parts[0]);
            $label = isset($parts[1]) ? $head.' › '.Str::headline($parts[1]) : $head;

            return ['label' => $label, 'path' => $path];
        })->filter()->unique('label')->take(4)->values()->all();
    }

    /** Never a card number or a key, whatever a read returned (Jose: no secrets, no card data). */
    public static function redact(string $text): string
    {
        $text = preg_replace('/\b\d(?:[ -]?\d){12,18}\b/', '[number hidden]', $text) ?? $text;

        return preg_replace('/\b(?:sk|pk|rk|whsec|xai|key|token|secret)[_-][A-Za-z0-9_-]{12,}\b|\b(?=[A-Za-z0-9]*\d)(?=[A-Za-z0-9]*[A-Za-z])[A-Za-z0-9]{32,}\b/i', '[hidden]', $text) ?? $text;
    }

    /** @return array{0: string, 1: list<array>} */
    private function input(Request $request): array
    {
        foreach (array_keys($request->file('files') ?? []) as $i) {
            $this->limits->assertUploadArrived($request, "files.$i");
        }
        $input = $request->validate([
            'body' => ['required', 'string', 'max:4000'],
            'files' => ['nullable', 'array', 'max:'.Suggestion::MAX_FILES],
            'files.*' => ['file', 'extensions:'.implode(',', Suggestion::FILE_EXTENSIONS),
                'mimes:'.implode(',', Suggestion::FILE_EXTENSIONS), 'max:'.$this->limits->maxKilobytes()],
        ]);
        $body = trim($input['body']);
        abort_if($body === '', 422, 'Write a question first.');

        $disk = $this->store->defaultDisk();
        $files = array_map(fn (UploadedFile $f) => [
            'name' => mb_substr((string) $f->getClientOriginalName(), 0, 255),
            'mime' => $f->getMimeType() ?: 'application/octet-stream',
            'size' => (int) $f->getSize(),
            'disk' => $disk,
            // The suggestions folder: a filed thread hands these paths to its Suggestion as they are.
            'path' => $this->store->put($f, $this->store->directoryFor('suggestions', $request->user()->organization_id), $disk),
        ], $input['files'] ?? []);

        return [$body, $files];
    }

    /** Yours or a 404, never a 403: a colleague's thread does not exist for you. */
    private function mine(Request $request, string $id): AskThread
    {
        return AskThread::query()->where('user_id', $request->user()->getKey())->findOrFail($id);
    }

    /** The screen's Company · Branch, as the client sent it ("organization", "company:ID", "franchise:ID"); null when unsent or out of reach. */
    private function view(Request $request): ?string
    {
        $v = (string) $request->input('view', '');

        return $v !== '' && $this->reaches($request, $v) ? $v : null;
    }

    private function reaches(Request $request, string $scope): bool
    {
        if ($scope === 'organization') {
            return true;
        }
        [$type, $id] = array_pad(explode(':', $scope, 2), 2, '');
        $user = $request->user();

        return match ($type) {
            'company' => $user->reachableCompanies()->contains('id', $id),
            'franchise' => $user->reachableFranchises()->contains('id', $id),
            default => false,
        };
    }

    private function scopeName(Request $request, string $scope): string
    {
        [$type, $id] = array_pad(explode(':', $scope, 2), 2, '');
        $user = $request->user();

        return match ($type) {
            'company' => (string) $user->reachableCompanies()->firstWhere('id', $id)?->name,
            'franchise' => (string) $user->reachableFranchises()->firstWhere('id', $id)?->name,
            default => 'all companies',
        };
    }

    /** Where they are (Jose 12-03, phase 2): `jobs`, or `jobs:job:<id>`; anything else is dropped. */
    private const RECORD_PATHS = ['job' => 'jobs', 'lead' => 'leads', 'customer' => 'customers', 'task' => 'tasks'];

    public static function here(Request $request): ?string
    {
        $h = (string) $request->input('here', '');

        return preg_match('/^[a-z_]{1,40}(:(job|lead|customer|task):[A-Za-z0-9-]{1,40})?$/', $h) ? $h : null;
    }

    /** "This job" means the one open on their screen; the screen they are on frames the question. */
    private function where(Request $request): string
    {
        $h = self::here($request);
        if ($h === null) {
            return '';
        }
        [$module, $type, $id] = array_pad(explode(':', $h, 3), 3, null);
        $label = app(ModuleRegistry::class)->get($module)?->label ?? $module;
        $out = "\n\nTHEY ARE ON THE {$label} SCREEN.";
        if ($type !== null && $id !== null) {
            $out .= " The {$type} open on it is id {$id} (GET ".self::RECORD_PATHS[$type]."/{$id} reads it): \"this {$type}\", \"it\" mean that one; "
                .'read it before answering about it.';
        }

        return $out;
    }

    /** "They are looking at …": the answer follows a switch they made themselves. */
    private function looking(Request $request): string
    {
        $v = $this->view($request);
        if ($v === null) {
            return '';
        }

        return "\n\nTHEIR SCREEN IS SET TO: ".$this->scopeName($request, $v)." ({$v}). Answer for that unless they name another; "
            .'when it is not obvious which company you answered for, say it.';
    }

    /** "Send to Build" (Jose 12-02): the message and its attachments become a Build thread for the team. */
    public function toBuild(Request $request, string $id, string $message): JsonResponse
    {
        abort_unless($request->user()->hasPermission('ask_ezbizi.build'), 403, 'Build is for the people who shape EzBizi.');
        $thread = $this->mine($request, $id);
        $msgs = collect($thread->messages);
        $i = $msgs->search(fn ($m) => $m['id'] === $message);
        abort_if($i === false || ! ($msgs[$i]['offer_build'] ?? false), 404);
        // The user message the offer answered.
        $asked = $msgs->slice(0, $i)->where('role', 'user')->last();
        abort_if($asked === null, 404);
        // Its own copies: deleting the chat it came from deletes that chat's files (01a23c21 lost its picture).
        $asked['files'] = array_map(fn ($f) => [...$f, 'path' => ($bytes = $this->store->contents($f['path'], $f['disk'])) === null
            ? $f['path']
            : $this->store->putContents($bytes, dirname($f['path']), pathinfo($f['path'], PATHINFO_EXTENSION), $f['disk'])],
            $asked['files'] ?? []);

        $build = AskThread::create([
            'user_id' => $request->user()->getKey(),
            'title' => Str::limit($asked['body'], 80, '…'),
            'mode' => AskThread::BUILD,
            'status' => AskThread::RECEIVED,
            'messages' => [
                [...$asked, 'id' => (string) Str::uuid()],
                ['id' => (string) Str::uuid(), 'role' => 'assistant', 'body' => self::SENT, 'cites' => [], 'files' => [], 'at' => now()->toIso8601String()],
            ],
        ]);
        $all = $thread->messages;
        $all[$i]['offer_build'] = false;
        $all[$i]['moved_to'] = $build->id;
        $thread->update(['messages' => $all]);

        return response()->json(['data' => $this->present($build)], 201);
    }

    private function present(AskThread $t): array
    {
        $messages = array_map(fn ($m) => [
            'id' => $m['id'],
            'role' => $m['role'],
            'body' => $m['body'],
            'cites' => $m['cites'] ?? [],
            'media' => $m['media'] ?? [],
            'open' => $m['open'] ?? null,
            'offer_build' => (bool) ($m['offer_build'] ?? false),
            'offer_suggestion' => (bool) ($m['offer_suggestion'] ?? false),
            'suggestion_id' => $m['suggestion_id'] ?? null,
            'steps' => $m['steps'] ?? [],
            'thought_ms' => $m['thought_ms'] ?? null,
            'moved_to' => $m['moved_to'] ?? null,
            'failed' => (bool) ($m['failed'] ?? false),
            'table' => $m['table'] ?? null,
            'records' => $m['records'] ?? [],
            'follow_ups' => $m['follow_ups'] ?? [],
            'action' => isset($m['action']) ? collect($m['action'])->only(['method', 'path', 'summary', 'rows', 'twice', 'state', 'status'])->all() : null,
            'files' => array_map(fn ($f, $i) => ['index' => $i, 'name' => $f['name'], 'mime' => $f['mime'], 'size' => $f['size']],
                $m['files'] ?? [], array_keys($m['files'] ?? [])),
            'created_at' => $m['at'],
        ], $t->messages ?? []);

        return [
            'id' => $t->id,
            'title' => $t->title,
            'mode' => $t->mode ?? AskThread::ASSISTANT,
            'status' => $t->status,
            'release_version' => $t->release_version,
            'pinned' => $t->pinned_at !== null,
            'archived' => $t->archived_at !== null,
            'messages' => $messages,
        ];
    }
}
