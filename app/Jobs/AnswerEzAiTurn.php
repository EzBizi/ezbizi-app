<?php

namespace App\Jobs;

use App\Http\Controllers\Api\AskEzBiziController;
use App\Models\AskThread;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * One EzAI answer, off the web request (Jose 12-03: "EzAI gets its own
 * worker"): up to ~105 s of AI no longer holds a PHP-FPM child. Runs as the
 * asker, re-read here: someone switched off or out of EzAI since asking gets
 * no answer. Writes nothing; a write waits for their Confirm, which is its own
 * request as them. The app polls the thread and the turn's live steps.
 */
class AnswerEzAiTurn implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;   // a retry would answer twice

    public int $timeout = 115;   // the answer keeps to 105 s; under database-ezai's retry_after (150)

    /** @param  list<array<string, mixed>>  $files */
    public function __construct(
        public string $threadId,
        public string $userId,
        public string $body,
        public array $files,
        public string $turn,
        public ?string $view,
        public ?string $here = null,
    ) {
        // EZAI_QUEUE_CONNECTION=database-ezai once deploy/ezbizi-worker-ezai@.service runs;
        // until then 'sync': answered inline as before, so nothing waits on a queue nobody serves.
        $this->onConnection((string) config('services.ai.ezai_connection', 'sync'))->onQueue('ezai');
    }

    public function handle(TenantContext $tenant): void
    {
        $user = User::query()->withoutGlobalScopes()->find($this->userId);
        $thread = AskThread::query()->withoutGlobalScopes()->find($this->threadId);
        if ($user === null || $thread === null || (string) $thread->user_id !== (string) $user->getKey()) {
            return;
        }
        $tenant->run(Organization::withoutGlobalScopes()->findOrFail($thread->organization_id), function () use ($user, $thread) {
            if (! $user->is_active || ! $user->hasPermission('ask_ezbizi.view')) {
                AskEzBiziController::failTurn($thread, 'You no longer have EzAI, so this was not answered.');

                return;
            }
            app(AskEzBiziController::class)->answer($user, $thread, $this->body, $this->files, $this->turn, $this->view, $this->here);
        });
    }

    /** Killed (the timeout) or thrown: the thread says so, never a hang. */
    public function failed(?\Throwable $e): void
    {
        $thread = AskThread::query()->withoutGlobalScopes()->find($this->threadId);
        if ($thread !== null) {
            app(TenantContext::class)->run(Organization::withoutGlobalScopes()->findOrFail($thread->organization_id),
                fn () => AskEzBiziController::failTurn($thread->fresh() ?? $thread, AskEzBiziController::COULD_NOT_FINISH));
        }
    }
}
