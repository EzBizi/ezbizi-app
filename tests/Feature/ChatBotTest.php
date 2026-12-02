<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ChatController;
use App\Models\Attachment;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Support\Chat\ChatBot;
use App\Support\Chat\ChatBotMessageReceived;
use App\Support\Settings\SettingsResolver;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\SerializableClosure\SerializableClosure;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** The EzBizi bot in Chat: reports moving off WhatsApp (Grok, 12-01). */
class ChatBotTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_a_report_lands_in_the_bot_chat_and_counts_as_received_once_opened(): void
    {
        Storage::fake(config('filesystems.default'));
        $t = $this->provisionTenant();
        $bar = $this->userWithRole($t, 'Tech', ['phone.chat.view'], 'bar@alpha.test');

        // Called as a scheduler would: no request, no tenant set.
        $first = ChatBot::post($bar, 'Daily report: 12 jobs, 3 open');
        $second = ChatBot::post($bar, 'Weekly report', '%PDF-1.4 tiny', 'week-48.pdf');

        $bot = ChatBot::for($t['org']->id);
        $this->assertSame('EzBizi', $bot->name);
        $this->assertFalse((bool) $bot->is_active, 'the bot never signs in');
        $this->assertTrue(ChatBot::isBot($bot));
        $this->assertFalse(ChatBot::isBot($bar));
        $this->assertSame($first->chat_id, $second->chat_id, 'one direct chat, reused');
        $this->assertSame('direct', Chat::query()->withoutGlobalScopes()->find($first->chat_id)->type);
        $this->assertSame('file', $second->kind);
        $this->assertSame('week-48.pdf', Attachment::query()->withoutGlobalScopes()
            ->where('attachable_type', 'chat_messages')->where('attachable_id', $second->id)->value('original_name'));

        // Bar sees it from EzBizi, unread; the bot is no contact of anybody.
        $this->signedInAs($bar)->getJson('/api/v1/chat/chats')
            ->assertJsonPath('data.0.name', 'EzBizi')->assertJsonPath('data.0.unread', 2);
        $this->assertNotContains($bot->id, array_column($this->signedInAs($bar)->getJson('/api/v1/chat/contacts')->json('data'), 'id'));
        $this->postJson('/api/v1/auth/login', ['email' => $bot->email, 'password' => 'anything', 'app' => 'ezchat'])->assertUnauthorized();

        $this->assertFalse(ChatBot::received($bar), 'posted, not yet opened');
        $this->signedInAs($bar)->getJson("/api/v1/chat/chats/{$first->chat_id}/messages")->assertOk();
        $this->assertTrue(ChatBot::received($bar));
    }

    public function test_received_is_false_with_no_bot_report(): void
    {
        $t = $this->provisionTenant();
        $ana = $this->userWithRole($t, 'Office', ['phone.chat.view'], 'ana@alpha.test');
        $this->assertFalse(ChatBot::received($ana));
    }

    public function test_writing_to_the_bot_fires_the_event_and_writing_to_a_person_does_not(): void
    {
        $t = $this->provisionTenant();
        $bar = $this->userWithRole($t, 'Tech', ['phone.chat.view'], 'bar@alpha.test');
        $ana = $this->userWithRole($t, 'Office', ['phone.chat.view'], 'ana@alpha.test');
        $chat = ChatBot::post($bar, 'Hello from EzBizi')->chat_id;
        Event::fake([ChatBotMessageReceived::class]);

        $sent = $this->signedInAs($bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'How many jobs today?'])
            ->assertCreated()->json('data');
        Event::assertDispatched(ChatBotMessageReceived::class, fn (ChatBotMessageReceived $e) => $e->message->id === $sent['id']
            && $e->from->id === $bar->id && ChatBot::isBot($e->bot));

        $people = $this->signedInAs($bar)->postJson('/api/v1/chat/chats', ['user_id' => $ana->id])->json('data.id');
        $this->signedInAs($bar)->postJson("/api/v1/chat/chats/{$people}/messages", ['body' => 'hi'])->assertCreated();
        Event::assertDispatchedTimes(ChatBotMessageReceived::class, 1);
        $this->assertSame(1, ChatMessage::query()->withoutGlobalScopes()->where('chat_id', $chat)->where('sender_id', $bar->id)->count());
    }

    /** Desk 12-02: a bot post's push, queued from a job, ran in a worker with no tenant and failed. */
    public function test_a_queued_push_runs_in_the_tenant_it_was_made_in(): void
    {
        $t = $this->provisionTenant();
        $org = $t['org'];
        $read = fn () => app(SettingsResolver::class)->get('notifications.push_enabled', $org);
        $tenant = app(TenantContext::class);
        $tenant->forget();

        // The control: outside any tenant, the read the push makes refuses.
        try {
            $read();
            $this->fail('reading settings with no tenant should refuse');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No tenant in context', $e->getMessage());
        }

        // Made inside the tenant, carried through the queue's serializer, run outside it.
        $made = $tenant->run($org, fn () => ChatController::tenanted($read));
        $queued = unserialize(serialize(new SerializableClosure($made)))->getClosure();
        $this->assertNull($tenant->id(), 'the worker has no tenant');
        // Run first: the settings read caches, so the expected value after it.
        $ran = $queued();
        $this->assertSame($tenant->run($org, $read), $ran);
        $this->assertNull($tenant->id(), 'and is left without one');
    }
}
