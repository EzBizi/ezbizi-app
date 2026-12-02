<?php

namespace App\Support\Chat;

use App\Models\ChatMessage;
use App\Models\User;

/**
 * Someone wrote to their organization's EzBizi bot (ChatBot) in its direct
 * chat. Fired after the message is saved; staff Q&A listens (Grok, 12-01):
 * Event::listen(ChatBotMessageReceived::class, fn ($e) => ...).
 */
final class ChatBotMessageReceived
{
    public function __construct(
        public readonly ChatMessage $message,
        public readonly User $from,
        public readonly User $bot,
    ) {}
}
