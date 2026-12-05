<?php

namespace Tests\Feature\Ai;

use App\Http\Controllers\Api\AskEzBiziController;
use App\Models\AskThread;
use App\Models\Suggestion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** EzAI (Jose, 2026-12-01): the tab's tick, privacy, the AI turn, filing a Suggestion. */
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

    /** Jose 12-03, security: Build reaches EzBizi's team, so only EzBizi's own organization has it. */
    public function test_build_exists_only_for_ezbizis_own_organization(): void
    {
        $ours = $this->provisionTenant('Triplex');
        $theirs = $this->provisionTenant('Outsider');
        config(['ezai.build_orgs' => [(string) $ours['org']->id]]);
        $outsider = $this->userWithRole($theirs, 'Owner', ['ask_ezbizi.view', 'ask_ezbizi.build', 'roles.view', 'roles.edit']);

        // Granted in their role, and still not theirs: refused, not in /me, not offered, not grantable.
        $this->signedInAs($outsider)->postJson('/api/v1/ask/threads', ['body' => 'Add a button', 'mode' => 'build'])->assertForbidden();
        $this->assertNotContains('ask_ezbizi.build', $this->signedInAs($outsider)->getJson('/api/v1/me')->json('data.permissions'));
        $offered = collect($this->signedInAs($outsider)->getJson('/api/v1/roles/catalogue')->json('data.modules') ?? [])
            ->firstWhere('key', 'ask_ezbizi');
        $this->assertNotContains('ask_ezbizi.build', array_column($offered['actions'] ?? [], 'key'));
        $this->assertFalse($this->inTenant($theirs['org'], fn () => $outsider->hasPermission('ask_ezbizi.build')));

        // A Build thread already in their org (from before): no messages in it, and the relay never sees it.
        $old = $this->inTenant($theirs['org'], fn () => AskThread::create(['user_id' => $outsider->id, 'title' => 'x', 'mode' => AskThread::BUILD,
            'status' => AskThread::RECEIVED, 'messages' => []]));
        $this->signedInAs($outsider)->postJson("/api/v1/ask/threads/{$old->id}/messages", ['body' => 'Hello team'])->assertForbidden();
        $this->inTenant($theirs['org'], fn () => $old->update(['messages' => [['id' => 'm', 'role' => 'user', 'body' => 'Hi', 'cites' => [], 'files' => [], 'at' => now()->toIso8601String()]]]));
        \Illuminate\Support\Facades\Artisan::call('ask:pending', ['--json' => true]);
        $this->assertSame([], json_decode(\Illuminate\Support\Facades\Artisan::output(), true));
        $this->artisan('ask:reply', ['thread' => $old->id, 'status' => 'building', 'message' => 'x'])->assertFailed();

        // EzBizi's own: Build works.
        $mine = $this->userWithRole($ours, 'Builder', ['ask_ezbizi.view', 'ask_ezbizi.build']);
        $this->signedInAs($mine)->postJson('/api/v1/ask/threads', ['body' => 'Add a button', 'mode' => 'build'])->assertCreated();
        $this->assertContains('ask_ezbizi.build', $this->signedInAs($mine)->getJson('/api/v1/me')->json('data.permissions'));
    }

    /** Jose 12-03 ("worried about permissions"): each EzAI mode is refused by the server to whoever does not hold it. */
    public function test_each_mode_is_refused_without_its_grant(): void
    {
        $t = $this->provisionTenant('Alpha');
        $plain = $this->userWithRole($t, 'Plain', []);
        $this->signedInAs($plain)->getJson('/api/v1/ask/threads')->assertForbidden();
        $this->signedInAs($plain)->postJson('/api/v1/ask/threads', ['body' => 'Hi'])->assertForbidden();
        // Suggestions is everyone's.
        $this->signedInAs($plain)->postJson('/api/v1/suggestions', ['body' => 'Dark mode, please'])->assertCreated();
        $this->signedInAs($plain)->getJson('/api/v1/suggestions')->assertOk()->assertJsonPath('data.0.body', 'Dark mode, please');

        $asker = $this->userWithRole($t, 'Asker', ['ask_ezbizi.view']);
        $this->signedInAs($asker)->postJson('/api/v1/ask/threads', ['body' => 'Add a button', 'mode' => 'build'])->assertForbidden();
        // AI Knowledge is not EzAI's: its own grants.
        $this->signedInAs($asker)->getJson('/api/v1/ai-assistance/menu')->assertForbidden();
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
            ['kind' => 'answer'],
            ['calls' => [], 'reply' => 'Hi! Ask me about any screen.'],
            ['kind' => 'answer'],
            ['calls' => [], 'reply' => 'Card 4111 1111 1111 1111 was on file.'],
        ]);

        $id = $this->signedInAs($user)->postJson('/api/v1/ask/threads', ['body' => 'hello'])
            ->assertCreated()->assertJsonPath('data.messages.1.body', 'Hi! Ask me about any screen.')->json('data.id');

        $this->signedInAs($user)->postJson("/api/v1/ask/threads/$id/messages", ['body' => 'what card is on file?'])
            ->assertOk()->assertJsonPath('data.messages.3.body', 'Card [number hidden] was on file.');

        // The second question went with the first turn.
        $this->assertStringContainsString('ASSISTANT: Hi! Ask me about any screen.', end($this->prompts));
        $this->assertStringContainsString('EzAI', end($this->prompts));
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

    /** Health 12-03 (01a23c21): the Build thread keeps its picture after the chat it came from is deleted. */
    public function test_send_to_build_copies_the_attachments(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::disk('local')->put('suggestions/x/shot.png', 'PNG');
        $t = $this->provisionTenant('Alpha');
        config(['ezai.build_orgs' => [(string) $t['org']->id]]);   // Build is EzBizi's own org's
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view', 'ask_ezbizi.build']);
        $shot = ['name' => 'pasted-1.png', 'mime' => 'image/png', 'size' => 3, 'disk' => 'local', 'path' => 'suggestions/x/shot.png'];
        $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $user->id, 'title' => 'x', 'messages' => [
            ['id' => 'm1', 'role' => 'user', 'body' => 'Automations like Workiz', 'cites' => [], 'files' => [$shot], 'at' => now()->toIso8601String()],
            ['id' => 'm2', 'role' => 'assistant', 'body' => 'Send it?', 'cites' => [], 'files' => [], 'offer_build' => true, 'at' => now()->toIso8601String()],
        ]]));

        $build = $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/to-build/m2")->assertCreated()->json('data');
        $this->signedInAs($user)->deleteJson("/api/v1/ask/threads/{$thread->id}")->assertSuccessful();

        $this->assertSame('PNG', $this->signedInAs($user)->get("/api/v1/ask/threads/{$build['id']}/files/{$build['messages'][0]['id']}/0")
            ->assertOk()->streamedContent());
    }

    /** Jose 12-02: EzAI relays change requests to the team; the team answers in the thread with a status. */
    public function test_a_change_request_moves_to_build_and_the_team_replies_there(): void
    {
        $t = $this->provisionTenant('Alpha');
        config(['ezai.build_orgs' => [(string) $t['org']->id]]);   // Build is EzBizi's own org's
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view', 'ask_ezbizi.build']);
        $shot = ['name' => 'pasted-1.png', 'mime' => 'image/png', 'size' => 3, 'disk' => 'local', 'path' => 'suggestions/x/pasted-1.png'];
        $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $user->id, 'title' => 'Booking like Workiz', 'messages' => [
            ['id' => 'm1', 'role' => 'user', 'body' => 'Make Booking look like Workiz', 'cites' => [], 'files' => [$shot], 'at' => now()->toIso8601String()],
        ]]));
        $this->grok([['kind' => 'change']]);

        // Assistant never refuses: it offers Build.
        $offer = $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/messages", ['body' => 'Exactly like it, please'])
            ->assertOk()->assertJsonPath('data.mode', 'assistant')->assertJsonPath('data.status', null)
            ->assertJsonPath('data.messages.2.offer_build', true)->json('data.messages.2.id');
        $this->assertStringContainsString('"change"', end($this->prompts));
        $this->assertSame(0, Suggestion::query()->withoutGlobalScopes()->count());

        $build = $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/to-build/{$offer}")
            ->assertCreated()->assertJsonPath('data.mode', 'build')->assertJsonPath('data.status', 'received')
            ->assertJsonPath('data.messages.0.body', 'Exactly like it, please')
            ->assertJsonPath('data.messages.1.body', "Sent to the EzBizi team. You'll get updates right here.")->json('data.id');
        $this->signedInAs($user)->getJson("/api/v1/ask/threads/{$thread->id}")
            ->assertJsonPath('data.messages.2.offer_build', false)->assertJsonPath('data.messages.2.moved_to', $build);

        // A follow-up in Build goes to the team with no AI and no second receipt.
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$build}/messages", ['body' => 'Also the colours'])
            ->assertOk()->assertJsonCount(3, 'data.messages');

        // The desk sees Build threads only.
        \Illuminate\Support\Facades\Artisan::call('ask:pending', ['--json' => true]);
        $pending = json_decode(\Illuminate\Support\Facades\Artisan::output(), true);
        $this->assertSame([$build], array_column($pending, 'thread'));
        $this->assertSame(['Exactly like it, please', 'Also the colours'], array_column($pending[0]['messages'], 'text'));

        $this->artisan('ask:reply', ['thread' => $build, 'status' => 'merged', 'message' => 'Done, ships next.', '--release' => '0.0.0693'])->assertSuccessful();
        $this->artisan('ask:reply', ['thread' => $build, 'status' => 'nope', 'message' => 'x'])->assertFailed();
        $this->signedInAs($user)->getJson("/api/v1/ask/threads/{$build}")
            ->assertJsonPath('data.status', 'merged')->assertJsonPath('data.release_version', '0.0.0693')
            ->assertJsonPath('data.messages.3.role', 'team')->assertJsonPath('data.messages.3.body', 'Done, ships next.');
        $this->assertSame(1, \App\Models\Notification::query()->withoutGlobalScopes()->where('user_id', $user->id)->count());
        $this->artisan('ask:pending', ['--json' => true])->doesntExpectOutputToContain($build)->assertSuccessful();
        $this->assertSame('It is *not* on **Jobs**.', \App\Http\Controllers\Api\AskEzBiziController::plain('## It is *not* on **Jobs**.'));

        // Assistant only: no Build offer, no Build thread.
        $plain = $this->userWithRole($t, 'Dispatcher', ['ask_ezbizi.view']);
        $this->signedInAs($plain)->postJson('/api/v1/ask/threads', ['body' => 'x', 'mode' => 'build'])->assertForbidden();
        $this->grok([['kind' => 'change']]);
        $this->signedInAs($plain)->postJson('/api/v1/ask/threads', ['body' => 'Add a purple button'])
            ->assertCreated()->assertJsonPath('data.messages.1.offer_build', false);
    }

    /** Jose 12-02: "it must also recognize switching companies": reads follow the screen; a switch is checked against reach. */
    public function test_the_screens_company_is_followed_and_a_switch_is_checked(): void
    {
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view', 'leads.view', 'leads.local_services.view']);
        $company = $t['franchise']->company_id;
        $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $user->id, 'title' => 'x', 'messages' => []]));
        $this->grok([
            ['kind' => 'answer'], ['calls' => [], 'reply' => 'Hi.'],
            ['kind' => 'open', 'open' => ['module' => 'leads', 'tab' => 'local_services', 'scope' => "company:{$company}"]],
            ['kind' => 'open', 'open' => ['module' => 'leads', 'tab' => 'local_services', 'scope' => 'company:not-mine']],
        ]);

        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/messages", ['body' => 'How many?', 'view' => "franchise:{$t['franchise']->id}"])->assertOk();
        $this->assertStringContainsString("THEIR SCREEN IS SET TO: {$t['franchise']->name}", end($this->prompts));

        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/messages", ['body' => 'Open LSA for the company'])
            ->assertOk()->assertJsonPath('data.messages.3.open.scope', "company:{$company}");
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/messages", ['body' => 'Open LSA for someone else'])
            ->assertOk()->assertJsonPath('data.messages.5.open', null)
            ->assertJsonPath('data.messages.5.body', "You don't have access to that company or branch.");
    }

    /** Jose 12-02: mic in EzAI. Speech to text by the server's Whisper; the audio is not kept. */
    public function test_dictation_turns_speech_into_text_and_keeps_no_audio(): void
    {
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view']);
        $heard = [];
        $this->app->instance(\App\Services\Leads\CallTranscripts::class, new class($heard) extends \App\Services\Leads\CallTranscripts
        {
            public function __construct(private array &$heard) {}

            public function whisperSegments(string $audio, int $timeout = 120): ?array
            {
                $this->heard[] = $audio;

                return count($this->heard) === 1
                    ? [['start_s' => 0, 'end_s' => 1, 'text' => ' Make Booking '], ['start_s' => 1, 'end_s' => 2, 'text' => 'look like Workiz.']]
                    : null;
            }
        });
        \Illuminate\Support\Facades\Storage::fake('local');
        $audio = \Illuminate\Http\UploadedFile::fake()->createWithContent('voice.m4a', 'AUDIO');

        $this->signedInAs($user)->post('/api/v1/ask/threads/dictate', ['audio' => $audio], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.text', 'Make Booking look like Workiz.');
        $this->assertSame(['AUDIO'], $heard);
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('local')->allFiles());
        $this->assertSame(0, AskThread::query()->withoutGlobalScopes()->count());

        // Whisper busy with another job: say so, never a failure.
        $this->signedInAs($user)->post('/api/v1/ask/threads/dictate', ['audio' => \Illuminate\Http\UploadedFile::fake()->createWithContent('v.m4a', 'X')], ['Accept' => 'application/json'])
            ->assertStatus(409);
        $outsider = $this->userWithRole($t, 'Tech', ['ai_assistance.ai.view']);
        $this->signedInAs($outsider)->post('/api/v1/ask/threads/dictate', ['audio' => \Illuminate\Http\UploadedFile::fake()->createWithContent('v.m4a', 'X')], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    /** Jose 12-02 (Bar's thread): "open Reports › Jobs for Everdoors, last week" lands there, if they reach it. */
    public function test_opening_a_screen_follows_the_sidebar_gates(): void
    {
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view', 'leads.view', 'leads.local_services.view']);
        $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $user->id, 'title' => 'x', 'messages' => []]));
        $this->grok([
            ['kind' => 'open', 'open' => ['module' => 'leads', 'tab' => 'local_services', 'params' => 'from=2026-11-23&to=2026-11-29']],
            ['kind' => 'open', 'open' => ['module' => 'hr', 'tab' => 'records']],
        ]);

        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/messages", ['body' => 'Open the leads board for last week'])
            ->assertOk()
            ->assertJsonPath('data.messages.1.open.path', fn ($p) => str_starts_with($p, '/leads?tab=local_services&') && str_ends_with($p, '&from=2026-11-23&to=2026-11-29'))
            ->assertJsonPath('data.messages.1.body', fn ($b) => str_starts_with($b, 'Opened '));
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/messages", ['body' => 'Open HR records'])
            ->assertOk()->assertJsonPath('data.messages.3.open', null)
            ->assertJsonPath('data.messages.3.body', fn ($b) => str_starts_with($b, "You don't have access to "));
    }

    /** Jose 12-02 "MCP powers": a write waits for Confirm, runs as the asker, a 403 stays a 403, audited. */
    public function test_an_action_runs_only_after_confirm_as_the_asker_and_is_audited(): void
    {
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view']);
        $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $user->id, 'title' => 'x', 'messages' => []]));
        $route = ['kind' => 'act'];
        $create = ['reads' => [], 'act' => ['method' => 'POST', 'path' => 'customers', 'rows' => 1, 'summary' => 'Create the customer **Ann Lee**.',
            'body' => json_encode(['owning_franchise_id' => $t['franchise']->id, 'name' => 'Ann Lee'])]];
        $this->grok([$route, $create]);

        $res = $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/messages", ['body' => 'Add customer Ann Lee'])
            ->assertOk()->assertJsonPath('data.messages.1.action.state', 'pending')
            ->assertJsonPath('data.messages.1.body', 'Create the customer **Ann Lee**. Tap Confirm to do it, or Cancel.');
        $this->assertSame(0, \App\Models\Customer::query()->withoutGlobalScopes()->where('name', 'Ann Lee')->count());
        $this->assertArrayNotHasKey('body', $res->json('data.messages.1.action'));

        // Without customers.create: EzBizi's own 403, nothing made.
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$thread->id}/actions/".$res->json('data.messages.1.id'), ['decision' => 'confirm'])
            ->assertOk()->assertJsonPath('data.messages.1.action.state', 'failed')
            ->assertJsonPath('data.messages.2.body', 'EzBizi refused: You do not have permission to add a customer. That is part of a role rather than of an account, so somebody who can edit roles can add it to yours. Nothing was changed.');
        $this->assertSame(0, \App\Models\Customer::query()->withoutGlobalScopes()->where('name', 'Ann Lee')->count());

        // With it: made, as them, audited with the thread.
        $admin = $t['admin'];
        $mine = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $admin->id, 'title' => 'y', 'messages' => []]));
        $this->grok([$route, $create]);
        $msg = $this->signedInAs($admin)->postJson("/api/v1/ask/threads/{$mine->id}/messages", ['body' => 'Add customer Ann Lee'])->json('data.messages.1.id');
        $this->signedInAs($admin)->postJson("/api/v1/ask/threads/{$mine->id}/actions/{$msg}", ['decision' => 'confirm'])
            ->assertOk()->assertJsonPath('data.messages.1.action.state', 'done')->assertJsonPath('data.messages.1.action.status', 201)
            ->assertJsonPath('data.messages.2.body', fn ($b) => str_starts_with($b, 'Done. EzBizi answered HTTP 201, record '));
        $this->assertSame(1, \App\Models\Customer::query()->withoutGlobalScopes()->where('name', 'Ann Lee')->count());
        $audit = \App\Models\AuditEvent::query()->withoutGlobalScopes()->where('action', 'ask_ezbizi.action')->where('metadata->thread', $mine->id)->sole();
        $this->assertSame($mine->id, $audit->metadata['thread']);
        $this->assertSame((string) $admin->id, (string) $audit->actor_id);
        // Twice is refused.
        $this->signedInAs($admin)->postJson("/api/v1/ask/threads/{$mine->id}/actions/{$msg}", ['decision' => 'confirm'])->assertStatus(422);

        // A delete asks a second time.
        $this->grok([$route, ['reads' => [], 'act' => ['method' => 'DELETE', 'path' => 'customers/'.\App\Models\Customer::query()->withoutGlobalScopes()->where('name', 'Ann Lee')->value('id'), 'rows' => 1, 'summary' => 'Delete Ann Lee.', 'body' => '']]]);
        $del = $this->signedInAs($admin)->postJson("/api/v1/ask/threads/{$mine->id}/messages", ['body' => 'Delete her'])->json('data.messages.4');
        $this->assertTrue($del['action']['twice']);
        $this->signedInAs($admin)->postJson("/api/v1/ask/threads/{$mine->id}/actions/{$del['id']}", ['decision' => 'confirm'])->assertStatus(409);
        $this->signedInAs($admin)->postJson("/api/v1/ask/threads/{$mine->id}/actions/{$del['id']}", ['decision' => 'cancel'])
            ->assertOk()->assertJsonPath('data.messages.4.action.state', 'cancelled');
        $this->assertSame(1, \App\Models\Customer::query()->withoutGlobalScopes()->where('name', 'Ann Lee')->count());

        // Someone else's thread does not exist for you.
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$mine->id}/actions/{$msg}", ['decision' => 'confirm'])->assertNotFound();
    }

    /** Jose 12-03, EzAI's own worker: the request returns at once; the job on `ezai` writes the answer, or says it could not. */
    public function test_the_answer_is_written_by_the_ezai_worker_not_the_request(): void
    {
        config(['services.ai.ezai_connection' => 'database-ezai']);
        \Illuminate\Support\Facades\Queue::fake();
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view']);
        $this->grok([]);
        $turn = (string) \Illuminate\Support\Str::uuid();

        $id = $this->signedInAs($user)->postJson('/api/v1/ask/threads', ['body' => 'How many customers?', 'turn' => $turn])
            ->assertCreated()->assertJsonCount(1, 'data.messages')->assertJsonPath('data.messages.0.role', 'user')->json('data.id');
        $this->assertSame([], $this->prompts, 'no AI inside the request');

        $jobs = [];
        \Illuminate\Support\Facades\Queue::assertPushedOn('ezai', \App\Jobs\AnswerEzAiTurn::class, function ($job) use (&$jobs) {
            $jobs[] = $job;

            return true;
        });
        $this->assertSame('database-ezai', $jobs[0]->connection);
        $this->assertSame($turn, $jobs[0]->turn);

        // The worker answers, as them.
        $this->grok([['kind' => 'answer'], ['calls' => [], 'reply' => 'None yet.']]);
        $jobs[0]->handle(app(\App\Support\Tenancy\TenantContext::class));
        $this->signedInAs($user)->getJson("/api/v1/ask/threads/{$id}")
            ->assertJsonPath('data.messages.1.role', 'assistant')->assertJsonPath('data.messages.1.body', 'None yet.')
            ->assertJsonPath('data.messages.1.steps.0.label', 'Understanding your message');

        // The AI failing, or the worker killed: the thread says so, never a hang.
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$id}/messages", ['body' => 'And jobs?'])->assertOk();
        $this->grok([new \RuntimeException('The Grok CLI failed (exit 1)')]);
        $jobs = [];
        \Illuminate\Support\Facades\Queue::assertPushedOn('ezai', \App\Jobs\AnswerEzAiTurn::class, function ($job) use (&$jobs) {
            $jobs[] = $job;

            return true;
        });
        end($jobs)->handle(app(\App\Support\Tenancy\TenantContext::class));
        $this->signedInAs($user)->getJson("/api/v1/ask/threads/{$id}")
            ->assertJsonPath('data.messages.3.body', \App\Http\Controllers\Api\AskEzBiziController::COULD_NOT_FINISH);
        end($jobs)->failed(new \RuntimeException('timed out'));   // after an answer: nothing more
        $this->signedInAs($user)->getJson("/api/v1/ask/threads/{$id}")->assertJsonCount(4, 'data.messages');

        // Out of EzAI since asking: not answered.
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$id}/messages", ['body' => 'Leads?'])->assertOk();
        $this->inTenant($t['org'], fn () => $user->forceFill(['is_active' => false])->save());
        $jobs = [];
        \Illuminate\Support\Facades\Queue::assertPushedOn('ezai', \App\Jobs\AnswerEzAiTurn::class, function ($job) use (&$jobs) {
            $jobs[] = $job;

            return true;
        });
        $this->grok([]);
        end($jobs)->handle(app(\App\Support\Tenancy\TenantContext::class));
        $this->assertSame('You no longer have EzAI, so this was not answered.',
            $this->inTenant($t['org'], fn () => AskThread::find($id))->messages[5]['body']);
    }

    /** Live 12-04: never silent (Jonathan), honest about what it could not read (Eric), and a change is filed as a suggestion (Shneor). */
    public function test_live_fixes_of_12_04(): void
    {
        $t = $this->provisionTenant('Alpha');
        config(['ezai.build_orgs' => ['none']]);
        $user = $this->userWithRole($t, 'Coordinator', ['ask_ezbizi.view', 'customers.view']);

        // Jonathan: the route stops on "max turns reached" twice; it answers anyway.
        $max = fn () => new \RuntimeException('The Grok CLI failed (exit 1): Error: max turns reached');
        $this->grok([$max(), $max(), ['calls' => [], 'reply' => 'Yes, they can be merged.']]);
        $id = $this->signedInAs($user)->postJson('/api/v1/ask/threads', ['body' => 'can this be merged'])->assertCreated()
            ->assertJsonPath('data.messages.1.body', 'Yes, they can be merged.')->json('data.id');

        // Eric: what it could not read is said so, never "not on file".
        $this->grok([['kind' => 'answer'], ['calls' => [['path' => 'customers', 'query' => '', 'view' => '']]], ['reply' => 'One customer.']]);
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$id}/messages", ['body' => 'Their phones?'])->assertOk();
        $this->assertStringContainsString("never conclude from it that a value is missing, empty or \"not on file\"", end($this->prompts));

        // Shneor: a change, without Build: one tap files it as his suggestion, never "ask an administrator".
        $this->grok([['kind' => 'change']]);
        $offer = $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$id}/messages", ['body' => 'Add a second contractor cost column'])
            ->assertOk()->assertJsonPath('data.messages.5.offer_suggestion', true)->assertJsonPath('data.messages.5.offer_build', false)
            ->json('data.messages.5');
        $this->assertStringNotContainsString('administrator', $offer['body']);
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$id}/to-suggestion/{$offer['id']}")->assertCreated()
            ->assertJsonPath('data.messages.5.offer_suggestion', false)
            ->assertJsonPath('data.messages.6.body', 'Sent as a suggestion. You will see its status in your list.');
        $this->signedInAs($user)->getJson('/api/v1/suggestions')->assertJsonPath('data.0.body', 'Add a second contractor cost column');
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$id}/to-suggestion/{$offer['id']}")->assertNotFound();
    }

    /** Jose 12-03, phase 3: a table, the records it is about (only ids the asker read), follow-ups. */
    public function test_a_rich_answer_keeps_only_records_the_asker_read(): void
    {
        $t = $this->provisionTenant('Alpha');
        $customer = $this->inTenant($t['org'], fn () => \App\Models\Customer::create(['owning_franchise_id' => $t['franchise']->id, 'number' => 'C-1', 'name' => 'Marta Quill']));
        $this->grok([
            ['kind' => 'answer'],
            ['calls' => [['path' => 'customers', 'query' => '', 'view' => '']]],
            ['reply' => 'One customer.', 'table' => ['columns' => ['Name', 'Number'], 'rows' => [['Marta Quill', 'C-1']]],
                'records' => [['type' => 'customer', 'id' => (string) $customer->id, 'label' => 'Marta Quill'],
                    ['type' => 'customer', 'id' => '01ffffff-0000-0000-0000-000000000000', 'label' => 'Someone they never read']],
                'follow_ups' => ['Her open jobs?', 'Her invoices?', 'Her address?', 'A fourth?']],
        ]);

        $m = $this->signedInAs($t['admin'])->postJson('/api/v1/ask/threads', ['body' => 'Who are my customers?'])->assertCreated()->json('data.messages.1');
        $this->assertEquals(['columns' => ['Name', 'Number'], 'rows' => [['Marta Quill', 'C-1']]], $m['table']);
        $this->assertEquals([['type' => 'customer', 'id' => (string) $customer->id, 'label' => 'Marta Quill']], $m['records']);
        $this->assertSame(['Her open jobs?', 'Her invoices?', 'Her address?'], $m['follow_ups']);
        $this->assertStringContainsString('follow_ups: up to 3', end($this->prompts));
    }

    /** Jose 12-03, phase 2: the screen and the record open on it frame the question; a malformed one is dropped. */
    public function test_the_record_on_screen_is_this_one(): void
    {
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view']);
        $this->grok([['kind' => 'answer'], ['calls' => [], 'reply' => 'It is booked.']]);
        $this->signedInAs($user)->postJson('/api/v1/ask/threads', ['body' => 'Summarize this job', 'here' => 'jobs:job:01abc-9'])->assertCreated();
        $this->assertStringContainsString('THEY ARE ON THE Jobs SCREEN. The job open on it is id 01abc-9 (GET jobs/01abc-9 reads it)', $this->prompts[0]);
        $this->assertStringContainsString('The job open on it is id 01abc-9', end($this->prompts));

        $this->prompts = [];
        $this->grok([['kind' => 'answer'], ['calls' => [], 'reply' => 'Hm.']]);
        $this->signedInAs($user)->postJson('/api/v1/ask/threads', ['body' => 'Hi', 'here' => 'jobs:job:1 OR 1=1'])->assertCreated();
        $this->assertStringNotContainsString('THEY ARE ON', implode('', $this->prompts));
    }

    /** Jose 12-03, phase 1: Stop drops the answer being written; Try again asks once more. */
    public function test_stop_drops_the_answer_and_try_again_asks_again(): void
    {
        config(['services.ai.ezai_connection' => 'database-ezai']);
        \Illuminate\Support\Facades\Queue::fake();
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view']);
        $this->grok([]);
        $id = $this->signedInAs($user)->postJson('/api/v1/ask/threads', ['body' => 'How many customers?'])->json('data.id');
        $job = fn () => collect(\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\AnswerEzAiTurn::class))->last();

        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$id}/cancel")->assertOk()
            ->assertJsonPath('data.messages.1.body', 'Stopped. Nothing was changed.')->assertJsonPath('data.messages.1.failed', true);
        // The answer lands after Stop: dropped.
        $this->grok([['kind' => 'answer'], ['calls' => [], 'reply' => 'None yet.']]);
        $job()->handle(app(\App\Support\Tenancy\TenantContext::class));
        $this->signedInAs($user)->getJson("/api/v1/ask/threads/{$id}")->assertJsonCount(2, 'data.messages');

        // Try again: the stop goes, the question is asked once more.
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$id}/retry")->assertOk()->assertJsonCount(1, 'data.messages');
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\AnswerEzAiTurn::class, 2);
        $this->assertSame('How many customers?', $job()->body);
        $this->grok([['kind' => 'answer'], ['calls' => [], 'reply' => 'None yet.']]);
        $job()->handle(app(\App\Support\Tenancy\TenantContext::class));
        $this->signedInAs($user)->getJson("/api/v1/ask/threads/{$id}")->assertJsonPath('data.messages.1.body', 'None yet.')
            ->assertJsonPath('data.messages.1.failed', false);
        // Nothing to try again after an answer.
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$id}/retry")->assertStatus(422);
    }

    /** Jose 12-03 (Eve, Natalie's start date): HR changes go through EzAI as the asker, after Confirm, with EzBizi's own refusal. */
    public function test_a_start_date_changes_after_confirm_only_with_the_hr_grant(): void
    {
        $t = $this->provisionTenant('Alpha');
        $natalie = $this->userWithRole($t, 'Customer Relations Specialist', ['ask_ezbizi.view']);
        $this->inTenant($t['org'], fn () => \App\Support\Hr\StartDate::record($natalie, '2026-08-10'));
        $this->assertStringContainsString('started_on', \App\Support\Ai\AppAsk::writeCatalogue());

        $plan = ['reads' => [], 'act' => ['method' => 'PATCH', 'path' => "hr/people/{$natalie->id}", 'rows' => 1,
            'summary' => "Change Natalie Escobar's start date from Aug 10, 2026 to Oct 16, 2025.", 'body' => json_encode(['started_on' => '2025-10-16'])]];
        $started = fn () => $this->inTenant($t['org'], fn () => \App\Models\EmploymentEvent::query()->where('user_id', $natalie->id)
            ->where('kind', \App\Models\EmploymentEvent::STARTED)->value('occurred_on')?->toDateString());

        foreach (['refused' => ['ask_ezbizi.view'], 'allowed' => ['ask_ezbizi.view', 'hr.view', 'hr.edit']] as $case => $grants) {
            $eve = $this->userWithRole($t, 'HR '.$case, $grants);
            $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $eve->id, 'title' => 'x', 'messages' => []]));
            // The CLI's "max turns reached" once: retried, not a 503.
            $this->grok([['kind' => 'act'], new \RuntimeException('The Grok CLI failed (exit 1): Error: max turns reached'), $plan]);
            $card = $this->signedInAs($eve)->postJson("/api/v1/ask/threads/{$thread->id}/messages", ['body' => "Change Natalie Escobar's start date to Oct 16 2025"])
                ->assertOk()->assertJsonPath('data.messages.1.action.state', 'pending')
                ->assertJsonPath('data.messages.1.body', "Change Natalie Escobar's start date from Aug 10, 2026 to Oct 16, 2025. Tap Confirm to do it, or Cancel.")
                ->json('data.messages.1.id');
            $this->assertSame('2026-08-10', $started());

            $res = $this->signedInAs($eve)->postJson("/api/v1/ask/threads/{$thread->id}/actions/{$card}", ['decision' => 'confirm'])->assertOk();
            if ($case === 'refused') {
                $res->assertJsonPath('data.messages.1.action.state', 'failed');
                $this->assertStringStartsWith('EzBizi refused: ', $res->json('data.messages.2.body'));
                $this->assertStringNotContainsString('This action is unauthorized', $res->json('data.messages.2.body'));
                $this->assertSame('2026-08-10', $started());
            } else {
                $res->assertJsonPath('data.messages.1.action.state', 'done');
                $this->assertSame('2025-10-16', $started());
                $change = \App\Models\AuditEvent::query()->withoutGlobalScopes()->where('action', 'user.start_date_changed')->sole();
                $this->assertSame((string) $eve->id, (string) $change->actor_id);
                $this->assertSame((string) $eve->id, (string) \App\Models\AuditEvent::query()->withoutGlobalScopes()
                    ->where('action', 'ask_ezbizi.action')->where('metadata->thread', $thread->id)->sole()->actor_id);
            }
        }
    }

    /** Bar 12-02: "Everdoors jobs last week" answered from a name search; a company reads through its view, sub-companies included. */
    public function test_a_company_question_reads_through_its_view_with_its_sub_companies(): void
    {
        $t = $this->provisionTenant('Alpha');
        [$parent, $child] = $this->inTenant($t['org'], function () use ($t) {
            $parent = \App\Models\Company::create(['organization_id' => $t['org']->id, 'name' => 'Everdoors']);
            \App\Models\Franchise::create(['company_id' => $parent->id, 'name' => 'Everdoors CT']);
            $child = \App\Models\Company::create(['organization_id' => $t['org']->id, 'name' => 'Speedy', 'parent_company_id' => $parent->id]);
            $speedy = \App\Models\Franchise::create(['company_id' => $child->id, 'name' => 'Speedy NJ']);
            \App\Models\Customer::create(['owning_franchise_id' => $speedy->id, 'name' => 'Sub Company Customer', 'number' => 'C-1']);
            \App\Models\Customer::create(['owning_franchise_id' => $t['franchise']->id, 'name' => 'Elsewhere Customer', 'number' => 'C-2']);

            return [$parent, $child];
        });
        $this->grok([
            ['calls' => [['path' => 'customers', 'query' => '', 'view' => "company:{$parent->id}"]]],
            ['reply' => 'Everdoors (with Speedy): 1 customer.'],
        ]);

        $a = $this->inTenant($t['org'], fn () => \App\Support\Ai\AppAsk::answerWithMedia($t['admin'], 'How many customers does Everdoors have?', 75));

        $this->assertSame('Everdoors (with Speedy): 1 customer.', $a['reply']);
        $data = end($this->prompts);
        $this->assertStringContainsString('Sub Company Customer', $data);
        $this->assertStringNotContainsString('Elsewhere Customer', $data);
        $plan = $this->prompts[0];
        $this->assertStringContainsString("Speedy [{$child->id}] (sub-company of Everdoors)", $plan);
        $this->assertStringContainsString('Never total a company by searching its name', $plan);
        $this->assertSame([['label' => 'Customers', 'path' => 'customers']], \App\Http\Controllers\Api\AskEzBiziController::cites($a['read']));
    }

    /** Jose 12-02: rename a conversation; "Hello" is never its title. */
    public function test_a_greeting_gives_way_and_a_thread_can_be_renamed(): void
    {
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view']);
        $this->grok([['kind' => 'answer'], ['calls' => [], 'reply' => 'Hi!'], ['kind' => 'answer'], ['calls' => [], 'reply' => 'Here.']]);

        $id = $this->signedInAs($user)->postJson('/api/v1/ask/threads', ['body' => 'Hello'])->json('data.id');
        $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$id}/messages", ['body' => 'Booking tab like Workiz'])
            ->assertJsonPath('data.title', 'Booking tab like Workiz');

        $this->signedInAs($user)->patchJson("/api/v1/ask/threads/{$id}", ['title' => 'Workiz booking'])->assertOk()->assertJsonPath('data.title', 'Workiz booking');
        $this->signedInAs($user)->patchJson("/api/v1/ask/threads/{$id}", ['title' => str_repeat('x', 81)])->assertStatus(422);
        $this->signedInAs($user)->patchJson("/api/v1/ask/threads/{$id}", ['title' => ''])->assertJsonPath('data.title', 'Booking tab like Workiz');

        $other = $this->userWithRole($t, 'Dispatcher', ['ask_ezbizi.view']);
        $this->signedInAs($other)->patchJson("/api/v1/ask/threads/{$id}", ['title' => 'Mine now'])->assertNotFound();
    }

    /** Jose 12-04, sidebar A phase 3: branch from a message, nest under, and their own order. */
    public function test_branch_nest_and_order(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::disk('local')->put('suggestions/x/roster.png', 'PNG');
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view']);
        $m = fn (string $id, string $role, string $body, array $files = []) => ['id' => $id, 'role' => $role, 'body' => $body, 'cites' => [], 'files' => $files, 'at' => now()->toIso8601String()];
        $shot = ['name' => 'roster.png', 'mime' => 'image/png', 'size' => 3, 'disk' => 'local', 'path' => 'suggestions/x/roster.png'];
        $a = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $user->id, 'title' => 'Dispatchers', 'section' => 'hiring', 'messages' => [
            $m('m1', 'user', 'Dispatchers?', [$shot]), $m('m2', 'assistant', '13 of them.'), $m('m3', 'user', 'Phones?'), $m('m4', 'assistant', 'Extensions…'),
        ]]));
        $b = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $user->id, 'title' => 'Other', 'messages' => []]));

        $branch = $this->signedInAs($user)->postJson("/api/v1/ask/threads/{$a->id}/branch", ['message' => 'm2'])->assertCreated()->json('data');
        $this->assertSame(['m1', 'm2'], array_column($branch['messages'], 'id'));
        $row = collect($this->signedInAs($user)->getJson('/api/v1/ask/threads')->json('data'))->firstWhere('id', $branch['id']);
        $this->assertSame($a->id, $row['parent_id']);
        $this->assertSame('hiring', $row['section']);
        // Its own copy of the picture: deleting the original leaves it.
        $this->signedInAs($user)->deleteJson("/api/v1/ask/threads/{$a->id}")->assertSuccessful();
        $this->assertSame('PNG', $this->signedInAs($user)->get("/api/v1/ask/threads/{$branch['id']}/files/m1/0")->streamedContent());

        // Nest under, never under itself.
        $this->signedInAs($user)->patchJson("/api/v1/ask/threads/{$b->id}", ['parent' => $branch['id']])->assertOk();
        $this->signedInAs($user)->patchJson("/api/v1/ask/threads/{$b->id}", ['parent' => $b->id])->assertStatus(422);
        $this->assertSame($branch['id'], collect($this->signedInAs($user)->getJson('/api/v1/ask/threads')->json('data'))->firstWhere('id', $b->id)['parent_id']);

        // Their order.
        $this->signedInAs($user)->postJson('/api/v1/ask/threads/order', ['ids' => [$b->id, $branch['id']]])->assertNoContent();
        $this->assertSame([$b->id, $branch['id']], array_column($this->signedInAs($user)->getJson('/api/v1/ask/threads')->json('data'), 'id'));
        $this->signedInAs($user)->postJson('/api/v1/ask/threads/order', ['ids' => [$branch['id'], $b->id]])->assertNoContent();
        $this->assertSame([$branch['id'], $b->id], array_column($this->signedInAs($user)->getJson('/api/v1/ask/threads')->json('data'), 'id'));
    }

    /** Jose 12-04, sidebar A: sections, unread dots, read on open, and search over the words. */
    public function test_sections_unread_and_search(): void
    {
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view']);
        $msg = fn (string $role, string $body) => ['id' => (string) \Illuminate\Support\Str::uuid(), 'role' => $role, 'body' => $body, 'cites' => [], 'files' => [], 'at' => now()->toIso8601String()];
        $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $user->id, 'title' => 'Dispatchers', 'messages' => [
            $msg('user', 'Who are the dispatchers?'), $msg('assistant', 'Briana Montano and 12 more.'),
        ]]));

        $this->signedInAs($user)->getJson('/api/v1/ask/threads')->assertJsonPath('data.0.unread', true)->assertJsonPath('data.0.section', null);
        $this->signedInAs($user)->getJson("/api/v1/ask/threads/{$thread->id}")->assertOk();
        $this->signedInAs($user)->getJson('/api/v1/ask/threads')->assertJsonPath('data.0.unread', false);
        $this->signedInAs($user)->patchJson("/api/v1/ask/threads/{$thread->id}", ['unread' => true, 'section' => 'hiring'])->assertOk();
        $this->signedInAs($user)->getJson('/api/v1/ask/threads')->assertJsonPath('data.0.unread', true)->assertJsonPath('data.0.section', 'hiring');
        $this->signedInAs($user)->patchJson("/api/v1/ask/threads/{$thread->id}", ['section' => 'Not A Slug!'])->assertStatus(422);

        // Search finds the words, not only the title.
        $this->signedInAs($user)->getJson('/api/v1/ask/threads?q=Montano')->assertJsonCount(1, 'data');
        $this->signedInAs($user)->getJson('/api/v1/ask/threads?q=nobody-said-this')->assertJsonCount(0, 'data');

        // The sections themselves are theirs: names, order, folded.
        $this->signedInAs($user)->patchJson('/api/v1/me/preferences', ['preferences' => ['ezai.sections' => [
            ['id' => 'hiring', 'name' => '  Hiring ', 'collapsed' => true], ['id' => 'BAD id', 'name' => 'x'], ['id' => 'web', 'name' => ''],
        ]]])->assertOk();
        $this->assertSame([['id' => 'hiring', 'name' => 'Hiring', 'collapsed' => true]],
            $this->signedInAs($user)->getJson('/api/v1/me/preferences')->json('data.ezai.sections') ?? $this->signedInAs($user)->getJson('/api/v1/me/preferences')->json('data')['ezai.sections']);
    }

    /** Jose 12-03: the conversation menu pins (on top) and archives, without reordering by activity. */
    public function test_a_thread_can_be_pinned_and_archived(): void
    {
        $t = $this->provisionTenant('Alpha');
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view']);
        [$old, $new] = $this->inTenant($t['org'], fn () => [
            AskThread::create(['user_id' => $user->id, 'title' => 'Old', 'messages' => []]),
            AskThread::create(['user_id' => $user->id, 'title' => 'New', 'messages' => []]),
        ]);
        $this->inTenant($t['org'], fn () => AskThread::query()->whereKey($old->id)->toBase()->update(['updated_at' => now()->subDay()]));
        $this->signedInAs($user)->getJson('/api/v1/ask/threads')->assertJsonPath('data.0.title', 'New');

        $this->signedInAs($user)->patchJson("/api/v1/ask/threads/{$old->id}", ['pinned' => true])
            ->assertOk()->assertJsonPath('data.pinned', true)->assertJsonPath('data.title', 'Old');
        $this->signedInAs($user)->getJson('/api/v1/ask/threads')
            ->assertJsonPath('data.0.title', 'Old')->assertJsonPath('data.0.pinned', true)->assertJsonPath('data.1.pinned', false);
        // Pinning is not activity.
        $this->assertTrue($this->inTenant($t['org'], fn () => AskThread::find($old->id))->updated_at->lt(now()->subHours(23)));

        $this->signedInAs($user)->patchJson("/api/v1/ask/threads/{$new->id}", ['archived' => true])->assertJsonPath('data.archived', true);
        $this->signedInAs($user)->getJson('/api/v1/ask/threads')->assertJsonPath('data.1.archived', true);
        $this->signedInAs($user)->patchJson("/api/v1/ask/threads/{$new->id}", ['archived' => false])->assertJsonPath('data.archived', false);
        $this->signedInAs($user)->patchJson("/api/v1/ask/threads/{$old->id}", ['pinned' => false]);
        $this->signedInAs($user)->getJson('/api/v1/ask/threads')->assertJsonPath('data.0.title', 'New');
    }

    /** Live check 12-02: an action needing an id it does not have reads first, then proposes. */
    public function test_an_action_reads_the_ids_it_needs_first(): void
    {
        $t = $this->provisionTenant('Alpha');
        $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $t['admin']->id, 'title' => 'x', 'messages' => []]));
        $this->grok([
            ['kind' => 'act'],
            ['act' => [], 'reads' => [['path' => 'franchises', 'query' => '']]],
            ['reads' => [], 'act' => ['method' => 'POST', 'path' => 'customers', 'rows' => 1, 'summary' => 'Create the customer Ann Lee.',
                'body' => json_encode(['owning_franchise_id' => $t['franchise']->id, 'name' => 'Ann Lee'])]],
        ]);

        $this->signedInAs($t['admin'])->postJson("/api/v1/ask/threads/{$thread->id}/messages", ['body' => 'Add customer Ann Lee'])
            ->assertOk()->assertJsonPath('data.messages.1.action.state', 'pending');
        $this->assertCount(3, $this->prompts);
        // The route is short; the write list goes only to the action's plan (desk 12-02: speed).
        $this->assertStringNotContainsString('WRITES', $this->prompts[0]);
        $this->assertStringContainsString('WRITES', $this->prompts[1]);
        $this->assertStringContainsString('DATA YOU READ', $this->prompts[2]);
        $this->assertStringContainsString($t['franchise']->name, $this->prompts[2]);
        $this->assertStringContainsString('Creating or editing their data is never a change', $this->prompts[0]);
    }

    /** Jose 12-02: the team sends a preview of how it will look; it is a thread file, read with the session. */
    public function test_a_team_reply_carries_a_preview_file(): void
    {
        $t = $this->provisionTenant('Alpha');
        config(['ezai.build_orgs' => [(string) $t['org']->id]]);   // Build is EzBizi's own org's
        $user = $this->userWithRole($t, 'Lead Manager', ['ask_ezbizi.view', 'ask_ezbizi.build']);
        $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $user->id, 'title' => 'x', 'mode' => 'build', 'messages' => []]));
        \Illuminate\Support\Facades\Storage::fake('local');
        $html = tempnam(sys_get_temp_dir(), 'p').'.html';
        file_put_contents($html, '<h1>Proposed</h1>');

        $this->artisan('ask:reply', ['thread' => $thread->id, 'status' => 'building', 'message' => 'Here is how it will look.', '--file' => [$html]])->assertSuccessful();
        $this->artisan('ask:reply', ['thread' => $thread->id, 'status' => 'building', 'message' => 'x', '--file' => [__FILE__]])->assertFailed();

        $m = $this->signedInAs($user)->getJson("/api/v1/ask/threads/{$thread->id}")->assertOk()->json('data.messages.0');
        $this->assertSame('team', $m['role']);
        $this->assertSame('text/html', $m['files'][0]['mime']);
        $body = $this->signedInAs($user)->get("/api/v1/ask/threads/{$thread->id}/files/{$m['id']}/0")->assertOk()->streamedContent();
        $this->assertSame('<h1>Proposed</h1>', $body);
        @unlink($html);
    }

    /** Jose 12-02 "feel alive": the trace shows the real steps, as they happen and on the answer. */
    public function test_a_turn_records_its_real_steps(): void
    {
        $t = $this->provisionTenant('Alpha');
        $thread = $this->inTenant($t['org'], fn () => AskThread::create(['user_id' => $t['admin']->id, 'title' => 'x', 'messages' => []]));
        $this->grok([
            ['kind' => 'answer'],
            ['calls' => [['path' => 'customers', 'query' => '', 'view' => ''], ['path' => 'jobs', 'query' => '', 'view' => '']]],
            ['reply' => 'None yet.'],
        ]);
        $turn = (string) \Illuminate\Support\Str::uuid();

        $m = $this->signedInAs($t['admin'])->postJson("/api/v1/ask/threads/{$thread->id}/messages", ['body' => 'How many customers?', 'turn' => $turn])
            ->assertOk()->json('data.messages.1');
        $labels = array_column($m['steps'], 'label');
        $this->assertSame('Understanding your message', $labels[0]);
        $this->assertContains('Looking it up in EzBizi', $labels);
        $this->assertContains('Reading Customers · 0 found', $labels);
        // After the reads the answer is being written: the trace is never idle.
        $this->assertSame('Writing the answer', end($labels));
        $this->assertSame(1, array_count_values($labels)['Writing the answer']);
        $this->assertTrue(collect($m['steps'])->every(fn ($s) => $s['done']));
        $this->assertIsInt($m['thought_ms']);

        $this->signedInAs($t['admin'])->getJson("/api/v1/ask/threads/turns/{$turn}")->assertOk()->assertJsonPath('data.0.label', 'Understanding your message');
        // Only the asker's own turn.
        $other = $this->userWithRole($t, 'Dispatcher', ['ask_ezbizi.view']);
        $this->signedInAs($other)->getJson("/api/v1/ask/threads/turns/{$turn}")->assertOk()->assertJsonPath('data', []);
    }
}
