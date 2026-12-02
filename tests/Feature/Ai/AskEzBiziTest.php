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

    public function test_filing_makes_a_suggestion_and_its_progress_shows_in_the_thread(): void
    {
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Accounting', ['ask_ezbizi.view']);
        $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $user->id, 'title' => 'x', 'messages' => [
            ['id' => 'm1', 'role' => 'user', 'body' => 'Reports should split by branch', 'cites' => [], 'files' => [], 'at' => now()->toIso8601String()],
        ]]));
        $this->grok([['body' => 'Split the calls report by branch.', 'module' => 'nonsense']]);

        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/suggestion")
            ->assertOk()->assertJsonPath('data.body', 'Split the calls report by branch.')->assertJsonPath('data.module', null);

        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/suggestion/file", ['body' => 'Split the calls report by branch.'])
            ->assertOk()->assertJsonPath('data.suggestion.status', 'new');

        $s = Suggestion::query()->withoutGlobalScopes()->sole();
        $this->assertSame($user->id, $s->user_id);
        $this->inTenant($t['org'], fn () => $s->update(['status' => 'approved', 'decided_at' => now(), 'progress' => 'releasing', 'release_version' => '0.0.0700']));

        $this->signedInAs($user)->getJson("/api/v1/ask/threads/{$thread->id}")
            ->assertJsonPath('data.suggestion.progress', 'releasing')
            ->assertJsonFragment(['role' => 'status', 'body' => 'Now releasing in 0.0.0700.']);

        // Filed twice is refused; a filed thread is not deleted.
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/suggestion/file", ['body' => 'again'])->assertStatus(422);
        $this->signedInAs($user)->deleteJson("/api/v1/ask/threads/{$thread->id}")->assertStatus(422);
    }

    /** Eve 12-02: the bot offered to file it, she said "Yes", and nothing was filed. */
    public function test_saying_yes_in_the_chat_files_it_with_the_screenshot(): void
    {
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view']);
        $shot = ['name' => 'pasted-1.png', 'mime' => 'image/png', 'size' => 3, 'disk' => 'local', 'path' => 'suggestions/x/pasted-1.png'];
        $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $user->id, 'title' => 'x', 'messages' => [
            ['id' => 'm1', 'role' => 'user', 'body' => 'Make Booking look like Workiz', 'cites' => [], 'files' => [$shot], 'at' => now()->toIso8601String()],
            ['id' => 'm2', 'role' => 'assistant', 'body' => 'Want me to file it?', 'cites' => [], 'files' => [], 'at' => now()->toIso8601String()],
        ]]));
        $this->grok([
            ['calls' => [], 'reply' => 'FILE_SUGGESTION_NOW'],
            ['body' => 'Make the Jobs Booking tab look like Workiz.', 'module' => 'jobs'],
        ]);

        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/messages", ['body' => 'Yes'])
            ->assertOk()->assertJsonPath('data.suggestion.status', 'new')
            ->assertJsonPath('data.messages.3.body', 'Filed as your suggestion (status: New). Its progress shows beside this chat.');

        $s = Suggestion::query()->withoutGlobalScopes()->sole();
        $this->assertSame($user->id, $s->user_id);
        $this->assertSame('pasted-1.png', $s->files[0]['name']);
        $this->assertSame('It is not on Jobs.', \App\Http\Controllers\Api\AskEzBiziController::plain('It is *not* on **Jobs**.'));
    }
}
