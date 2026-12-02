<?php

namespace App\Jobs;

use App\Models\User;
use App\Support\Ai\StaffAnswer;
use App\Support\Chat\ChatBot;
use App\Support\Chat\ChatBotMessageReceived;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A staff question written to the EzBizi bot in EzChat, answered as the
 * WhatsApp staff line answers it (StaffAnswer, as the asker) - the line moves
 * to EzChat (Jose 12-01). Queued: an answer takes up to ~90 s.
 */
class AnswerChatBotMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 150;

    public function __construct(public string $userId, public string $text) {}

    public static function listen(ChatBotMessageReceived $e): void
    {
        $text = trim((string) $e->message->body);
        if ($text !== '') {
            self::dispatch($e->from->getKey(), $text);
        }
    }

    public function handle(TenantContext $tenant): void
    {
        $user = User::query()->withoutGlobalScopes()->find($this->userId);
        if ($user === null || ! $user->is_active) {
            return;
        }

        $reply = $tenant->run($user->organization, function () use ($user) {
            try {
                return StaffAnswer::answer($user, $user->organization, $this->text, 'ezchat', 120)['reply'] ?? null;
            } catch (\RuntimeException $e) {
                report($e);

                return 'I could not reach the answer just now. Try again in a minute.';
            }
        });

        ChatBot::post($user, $reply ?? 'I did not find an answer to that. Try asking another way.');
    }
}
