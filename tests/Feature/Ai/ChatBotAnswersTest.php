<?php

namespace Tests\Feature\Ai;

use App\Models\ChatMessage;
use App\Support\Chat\ChatBot;
use App\Support\Chat\ChatBotMessageReceived;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** The EzBizi bot in EzChat answers a staff question (Jose 12-01: EzChat replaces the staff WhatsApp line). */
class ChatBotAnswersTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_a_question_to_the_bot_gets_an_answer_in_the_same_chat(): void
    {
        config(['services.ai.provider' => 'grok']);
        $this->app->instance(\App\Support\Ai\GrokCliProvider::class, new class implements \App\Support\Ai\AiProvider
        {
            public function name(): string { return 'grok'; }

            public function configured(): bool { return true; }

            public function askMany(array $prompts, array $schema, int $timeout, array $files = []): array
            {
                return array_map(fn () => isset($schema['properties']['calls']) ? ['calls' => [], 'reply' => 'Hi from Grok.'] : [], $prompts);
            }
        });
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Desk', ['ai_assistance.ai.view']);

        $asked = ChatBot::post($user, 'Report ready.');   // the chat exists
        event(new ChatBotMessageReceived($asked, $user, ChatBot::for($t['org']->id)));

        $this->assertSame('Hi from Grok.', ChatMessage::query()->withoutGlobalScopes()->where('chat_id', $asked->chat_id)->latest('created_at')->value('body'));
    }
}
