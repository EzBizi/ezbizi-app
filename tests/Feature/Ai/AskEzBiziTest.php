<?php

namespace Tests\Feature\Ai;

use App\Http\Controllers\Api\AskEzBiziController;
use App\Models\AskThread;
use App\Models\Suggestion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Ez AI (Jose, 2026-12-01): the tab's tick, privacy, the AI turn, filing a Suggestion. */
class AskEzBiziTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public array $prompts = [];

    /** Grok answering whole structured replies from a queue; prompts kept. */
    private function grok(array $answers): void
    {
        config(['services.ai.provider' => 'grok']);
        $test = $this;
        $this->app->instance(\App\Support\Ai\GrokCliProvider::class, new class($answers, $test) implements \App\Support\Ai\AiProvider
        {
            public function __construct(private array $answers, private $test) {}

            public function name(): string { return 'grok'; }

            public function configured(): bool { return true; }

            public function askMany(array $prompts, array $schema, int $timeout, array $files = []): array
            {
                array_push($this->test->prompts, ...$prompts);

                return array_map(fn () => array_shift($this->answers), $prompts);
            }
        });
    }

    public function test_without_the_tab_tick_the_chat_is_refused(): void
    {
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Tech', ['ai_assistance.ai.view']);

        $this->signedInAs($user)->getJson('/api/v1/ask/threads')->assertForbidden();
    }

    public function test_a_turn_answers_cites_the_screen_and_carries_the_thread(): void
    {
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view']);
        $this->grok([
            ['calls' => [], 'reply' => 'Hi! Ask me about any screen.'],
            ['calls' => [], 'reply' => 'Card 4111 1111 1111 1111 was on file.'],
        ]);

        $id = $this->signedInAs($user)->postJson('/api/v1/ask/threads', ['body' => 'hello'])
            ->assertCreated()->assertJsonPath('data.messages.1.body', 'Hi! Ask me about any screen.')->json('data.id');

        $this->signedInAs($user)->postJson("/api/v1/ask/threads/$id/messages", ['body' => 'what card is on file?'])
            ->assertOk()->assertJsonPath('data.messages.3.body', 'Card [number hidden] was on file.');

        // The second question went with the first turn.
        $this->assertStringContainsString('ASSISTANT: Hi! Ask me about any screen.', end($this->prompts));
        $this->assertStringContainsString('Ez AI', end($this->prompts));
    }

    public function test_cites_name_the_screen(): void
    {
        $this->assertSame(
            [['label' => 'Reports › Calls', 'path' => 'reports/calls']],
            AskEzBiziController::cites(['reports/calls?from=2026-11-01', 'reports/calls']),
        );
    }

    public function test_a_colleagues_thread_does_not_exist_for_you(): void
    {
        $t = $this->provisionTenant('Alpha');
        $a = $this->userWithRole($t, 'A', ['ask_ezbizi.view'], 'a@x.test');
        $b = $this->userWithRole($t, 'B', ['ask_ezbizi.view'], 'b@x.test');
        $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $a->id, 'title' => 'x', 'messages' => []]));

        $this->signedInAs($b)->getJson("/api/v1/ask/threads/{$thread->id}")->assertNotFound();
        $this->signedInAs($b)->getJson('/api/v1/ask/threads')->assertJsonCount(0, 'data');
    }

    /** Jose 12-02: Ez AI relays change requests to the team; the team answers in the thread with a status. */
    public function test_a_change_request_goes_to_the_team_and_the_team_replies_in_the_thread(): void
    {
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view']);
        $shot = ['name' => 'pasted-1.png', 'mime' => 'image/png', 'size' => 3, 'disk' => 'local', 'path' => 'suggestions/x/pasted-1.png'];
        $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $user->id, 'title' => 'Booking like Workiz', 'messages' => [
            ['id' => 'm1', 'role' => 'user', 'body' => 'Hello', 'cites' => [], 'files' => [], 'at' => now()->toIso8601String()],
            ['id' => 'm2', 'role' => 'assistant', 'body' => 'Hi.', 'cites' => [], 'files' => [], 'at' => now()->toIso8601String()],
            ['id' => 'm3', 'role' => 'user', 'body' => 'Make Booking look like Workiz', 'cites' => [], 'files' => [$shot], 'at' => now()->toIso8601String()],
        ]]));
        $this->grok([['calls' => [], 'reply' => 'SEND_TO_TEAM']]);

        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/messages", ['body' => 'Please, exactly like it'])
            ->assertOk()->assertJsonPath('data.status', 'received')
            ->assertJsonPath('data.messages.4.body', "Sent to the EzBizi team. You'll get updates right here.");
        $this->assertStringContainsString('never talk about suggestions', end($this->prompts));
        $this->assertSame(0, Suggestion::query()->withoutGlobalScopes()->count());

        // The desk sees both unanswered user messages, with the screenshot's id.
        \Illuminate\Support\Facades\Artisan::call('ask:pending', ['--json' => true]);
        $pending = json_decode(\Illuminate\Support\Facades\Artisan::output(), true);
        $this->assertSame($thread->id, $pending[0]['thread']);
        $this->assertSame(['Hello', 'Make Booking look like Workiz', 'Please, exactly like it'], array_column($pending[0]['messages'], 'text'));
        $this->assertSame("{$thread->id}:m3:0", $pending[0]['messages'][1]['attachments'][0]['id']);

        $this->artisan('ask:reply', ['thread' => $thread->id, 'status' => 'merged', 'message' => 'Done, ships next.', '--release' => '0.0.0693'])->assertSuccessful();
        $this->artisan('ask:reply', ['thread' => $thread->id, 'status' => 'nope', 'message' => 'x'])->assertFailed();

        $this->signedInAs($user)->getJson("/api/v1/ask/threads/{$thread->id}")
            ->assertJsonPath('data.status', 'merged')->assertJsonPath('data.release_version', '0.0.0693')
            ->assertJsonPath('data.messages.5.role', 'team')->assertJsonPath('data.messages.5.body', 'Done, ships next.');
        $this->signedInAs($user)->getJson('/api/v1/ask/threads')->assertJsonPath('data.0.status', 'merged');
        $this->assertSame(1, \App\Models\Notification::query()->withoutGlobalScopes()->where('user_id', $user->id)->count());

        // Answered: nothing pending.
        $this->artisan('ask:pending', ['--json' => true])->doesntExpectOutputToContain($thread->id)->assertSuccessful();
        $this->assertSame('It is not on Jobs.', \App\Http\Controllers\Api\AskEzBiziController::plain('It is *not* on **Jobs**.'));
    }
}
