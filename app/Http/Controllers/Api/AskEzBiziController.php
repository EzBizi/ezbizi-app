<?php

namespace App\Http\Controllers\Api;

use App\Models\AskThread;
use App\Models\Suggestion;
use App\Support\Ai\AppAsk;
use App\Support\Ai\GrokCli;
use App\Support\Files\FileStore;
use App\Support\Files\UploadLimits;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Ez AI (Jose, 2026-12-01, design 220 A): chat with an AI that reads the
 * app as you (AppAsk: GET-only, your permissions), then file the conversation
 * as a Suggestion and watch it move. Private to the asker, like Suggestions:
 * every query filters user_id, a colleague's thread is a 404, no audit rows.
 */
class AskEzBiziController extends Controller
{
    private const TURNS = 8;

    public function __construct(private readonly FileStore $store, private readonly UploadLimits $limits) {}

    public function index(Request $request): JsonResponse
    {
        $rows = AskThread::query()->where('user_id', $request->user()->getKey())
            ->latest('updated_at')->get()
            ->map(fn (AskThread $t) => [
                'id' => $t->id,
                'title' => $t->title,
                'updated_at' => $t->updated_at?->toIso8601String(),
                'status' => $t->status,
                'release_version' => $t->release_version,
            ]);

        return response()->json(['data' => $rows]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->present($this->mine($request, $id))]);
    }

    public function store(Request $request): JsonResponse
    {
        [$body, $files] = $this->input($request);
        $thread = AskThread::create([
            'user_id' => $request->user()->getKey(),
            'title' => Str::limit($body, 80, '…'),
            'messages' => [],
        ]);

        return response()->json(['data' => $this->present($this->turn($request, $thread, $body, $files))], 201);
    }

    public function message(Request $request, string $id): JsonResponse
    {
        $thread = $this->mine($request, $id);
        [$body, $files] = $this->input($request);

        return response()->json(['data' => $this->present($this->turn($request, $thread, $body, $files))]);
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

        if (! GrokCli::configured()) {
            abort(503, 'The AI is not available right now. Your message is saved; try again in a minute.');
        }

        // ponytail: attachments are stored and shown, the model gets their names only; pass the images when a screenshot question needs them.
        $named = $files === [] ? '' : ' [attached: '.implode(', ', array_column($files, 'name')).']';
        try {
            $a = AppAsk::answerWithMedia($request->user(), $body.$named, 75, $this->context($thread));
        } catch (\RuntimeException) {
            abort(503, 'The AI is not available right now. Your message is saved; try again in a minute.');
        }

        $reply = (string) ($a['reply'] ?? 'I could not find an answer to that. Try asking another way, or make it a suggestion.');
        if (str_contains($reply, self::CHANGE_MARKER)) {
            $reply = self::SENT;
            $thread->status ??= AskThread::RECEIVED;
        }

        $messages[] = [
            'id' => (string) Str::uuid(),
            'role' => 'assistant',
            'body' => self::plain(self::redact($reply)),
            'cites' => self::cites($a['read'] ?? []),
            'files' => [],
            'media' => $a['media'] ?? [],
            'at' => now()->toIso8601String(),
        ];
        $thread->update(['messages' => $messages]);

        return $thread;
    }

    /** The model's "this asks for a change" (Jose 12-02: Ez AI is a relay to the EzBizi team). */
    private const CHANGE_MARKER = 'SEND_TO_TEAM';

    public const SENT = "Sent to the EzBizi team. You'll get updates right here.";

    /** No markdown in a plain-text bubble: *not* → not. */
    public static function plain(string $text): string
    {
        return preg_replace(['/\*\*(\S(?:[^*\n]*\S)?)\*\*/', '/(?<![*\w])\*(\S(?:[^*\n]*\S)?)\*(?![*\w])/', '/^#{1,6}\s+/m'], ['$1', '$1', ''], $text) ?? $text;
    }

    /** What Ez AI adds to the staff Q&A prompt: where it runs, the app's map, and the thread so far. */
    private function context(AskThread $thread): string
    {
        $map = collect(app(ModuleRegistry::class)->all())
            ->map(fn ($m) => '- '.$m->label.(empty($m->tabs) ? '' : ': '.collect($m->tabs)->pluck('label')->implode(', ')))
            ->implode("\n");

        return "\n\nYou are answering inside the app's Ez AI tab, for someone who helps run the business and "
            .'shapes the software. Questions can be about the data ("why does Reports show 28?": read it and explain '
            .'which records make the number) or about the app itself ("can EzBizi do X?": answer from the modules and '
            .'tabs below; or how to do something). Every message also reaches the EzBizi team, who build what is asked. When the '
            .'message asks for a change, a fix or a new feature, reply with exactly '.self::CHANGE_MARKER.' and nothing '
            .'else. Never say what you cannot do, never talk about suggestions, never say you did something you did not '
            .'do. Plain text only, no markdown or asterisks. Never repeat a password, '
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
            $path = strtok($p, '?');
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

    private function present(AskThread $t): array
    {
        $messages = array_map(fn ($m) => [
            'id' => $m['id'],
            'role' => $m['role'],
            'body' => $m['body'],
            'cites' => $m['cites'] ?? [],
            'media' => $m['media'] ?? [],
            'files' => array_map(fn ($f, $i) => ['index' => $i, 'name' => $f['name'], 'mime' => $f['mime'], 'size' => $f['size']],
                $m['files'] ?? [], array_keys($m['files'] ?? [])),
            'created_at' => $m['at'],
        ], $t->messages ?? []);

        return [
            'id' => $t->id,
            'title' => $t->title,
            'status' => $t->status,
            'release_version' => $t->release_version,
            'messages' => $messages,
        ];
    }
}
