<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Chat;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatReport;
use App\Models\Customer;
use App\Models\Job;
use App\Models\Notification;
use App\Models\User;
use App\Support\Chat\ChatCalls;
use App\Support\Settings\SettingsResolver;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Chat: EzBizi's own WhatsApp between EzBizi accounts (Jose, 2026-11-25). */
class ChatTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private array $t;

    private User $bar;

    private User $ana;

    private User $eve;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant();
        $this->bar = $this->userWithRole($this->t, 'Tech', ['phone.chat.view'], 'bar@alpha.test');
        $this->ana = $this->userWithRole($this->t, 'Office', ['phone.chat.view'], 'ana@alpha.test');
        $this->eve = $this->userWithRole($this->t, 'Dispatch', ['phone.chat.view'], 'eve@alpha.test');
    }

    private function direct(User $from, User $to): string
    {
        return $this->signedInAs($from)->postJson('/api/v1/chat/chats', ['user_id' => $to->id])
            ->assertCreated()->json('data.id');
    }

    private function say(User $from, string $chat, string $body, array $extra = []): array
    {
        return $this->signedInAs($from)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => $body, ...$extra])
            ->assertCreated()->json('data');
    }

    public function test_a_direct_chat_is_one_per_pair_whoever_opens_it(): void
    {
        $a = $this->direct($this->bar, $this->ana);
        $b = $this->direct($this->ana, $this->bar);

        $this->assertSame($a, $b);
        $this->signedInAs($this->ana)->getJson('/api/v1/chat/chats')->assertOk()
            ->assertJsonPath('data.0.name', $this->bar->name);
    }

    public function test_ticks_go_sent_then_read_and_unread_counts_the_other_side(): void
    {
        $chat = $this->direct($this->bar, $this->ana);
        $sent = $this->say($this->bar, $chat, 'Is the van back?');
        $this->assertSame('sent', $sent['status']);
        $this->assertTrue($sent['mine']);

        $this->signedInAs($this->ana)->getJson('/api/v1/chat/chats')
            ->assertJsonPath('data.0.unread', 1)
            ->assertJsonPath('data.0.last.text', 'Is the van back?');

        // Ana opens the chat: read.
        $this->signedInAs($this->ana)->getJson("/api/v1/chat/chats/{$chat}/messages")->assertOk()
            ->assertJsonPath('data.0.mine', false)
            ->assertJsonPath('data.0.status', null);
        $this->signedInAs($this->ana)->getJson('/api/v1/chat/chats')->assertJsonPath('data.0.unread', 0);

        $this->signedInAs($this->bar)->getJson("/api/v1/chat/chats/{$chat}/messages")
            ->assertJsonPath('data.0.status', 'read');
        $this->signedInAs($this->bar)->getJson("/api/v1/chat/messages/{$sent['id']}/info")
            ->assertJsonPath('data.0.read', true);
    }

    public function test_someone_outside_the_chat_gets_404_everywhere(): void
    {
        $chat = $this->direct($this->bar, $this->ana);
        $msg = $this->say($this->bar, $chat, 'private');

        $this->signedInAs($this->eve)->getJson("/api/v1/chat/chats/{$chat}/messages")->assertNotFound();
        $this->signedInAs($this->eve)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'hi'])->assertNotFound();
        $this->signedInAs($this->eve)->postJson("/api/v1/chat/messages/{$msg['id']}/react", ['emoji' => '👍'])->assertNotFound();
        $this->signedInAs($this->eve)->getJson('/api/v1/chat/search?q=private')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_without_the_chat_tab_every_route_is_refused(): void
    {
        $no = $this->userWithRole($this->t, 'Nobody', [], 'no@alpha.test');
        $this->signedInAs($no)->getJson('/api/v1/chat/chats')->assertForbidden();
        // And nobody can start a chat with them.
        $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', ['user_id' => $no->id])->assertNotFound();
        $this->signedInAs($this->bar)->getJson('/api/v1/chat/contacts')->assertOk()
            ->assertJsonMissing(['id' => $no->id]);
    }

    public function test_another_organization_cannot_be_reached(): void
    {
        $other = $this->provisionTenant('Beta');
        $stranger = $this->userWithRole($other, 'Tech', ['phone.chat.view'], 'x@beta.test');
        $chat = $this->direct($this->bar, $this->ana);

        $this->signedInAs($stranger)->getJson("/api/v1/chat/chats/{$chat}")->assertNotFound();
        $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', ['user_id' => $stranger->id])->assertNotFound();
    }

    public function test_reply_react_star_edit_and_delete(): void
    {
        $chat = $this->direct($this->bar, $this->ana);
        $q = $this->say($this->bar, $chat, 'Is the van back?');
        $a = $this->say($this->ana, $chat, 'Ten minutes', ['reply_to_id' => $q['id']]);
        $this->assertSame($this->bar->name, $a['reply_to']['sender_name']);
        $this->assertSame($q['id'], $a['reply_to']['id']);

        $this->signedInAs($this->bar)->postJson("/api/v1/chat/messages/{$a['id']}/react", ['emoji' => '👍'])->assertOk();
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/messages/{$a['id']}/star")->assertJsonPath('data.starred', true);
        $this->signedInAs($this->ana)->patchJson("/api/v1/chat/messages/{$a['id']}", ['body' => 'Five minutes'])->assertOk()
            ->assertJsonPath('data.edited', true);
        $this->signedInAs($this->bar)->patchJson("/api/v1/chat/messages/{$a['id']}", ['body' => 'hijack'])->assertForbidden();

        $rows = $this->signedInAs($this->bar)->getJson("/api/v1/chat/chats/{$chat}/messages")->json('data');
        $this->assertSame('Five minutes', $rows[1]['body']);
        $this->assertSame([['emoji' => '👍', 'count' => 1, 'mine' => true, 'user_ids' => [$this->bar->id]]], $rows[1]['reactions']);
        $this->signedInAs($this->bar)->getJson('/api/v1/chat/starred')->assertJsonCount(1, 'data');

        // Delete for me hides it only for me; for everyone blanks it.
        $this->signedInAs($this->bar)->deleteJson("/api/v1/chat/messages/{$q['id']}")->assertOk();
        $this->signedInAs($this->bar)->getJson("/api/v1/chat/chats/{$chat}/messages")->assertJsonCount(1, 'data');
        $this->signedInAs($this->ana)->getJson("/api/v1/chat/chats/{$chat}/messages")->assertJsonCount(2, 'data');
        $this->signedInAs($this->ana)->deleteJson("/api/v1/chat/messages/{$q['id']}?everyone=1")->assertForbidden();
        $this->signedInAs($this->ana)->deleteJson("/api/v1/chat/messages/{$a['id']}?everyone=1")->assertOk();
        $this->signedInAs($this->bar)->getJson("/api/v1/chat/chats/{$chat}/messages")
            ->assertJsonPath('data.0.deleted', true)->assertJsonPath('data.0.body', null);
    }

    public function test_an_edit_after_fifteen_minutes_is_refused(): void
    {
        $chat = $this->direct($this->bar, $this->ana);
        $m = $this->say($this->bar, $chat, 'typo');
        $this->travel(16)->minutes();
        $this->signedInAs($this->bar)->patchJson("/api/v1/chat/messages/{$m['id']}", ['body' => 'fixed'])->assertUnprocessable();
    }

    public function test_groups_admins_members_and_only_admins_send(): void
    {
        $g = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', [
            'name' => 'NJ crew', 'user_ids' => [$this->ana->id],
        ])->assertCreated()->json('data');
        $this->assertSame('group', $g['type']);
        $this->assertSame(2, $g['member_count']);

        // Ana is not an admin.
        $this->signedInAs($this->ana)->postJson("/api/v1/chat/chats/{$g['id']}/members", ['user_ids' => [$this->eve->id]])->assertForbidden();
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$g['id']}/members", ['user_ids' => [$this->eve->id]])->assertOk()
            ->assertJsonCount(3, 'data.members');

        $this->signedInAs($this->bar)->patchJson("/api/v1/chat/chats/{$g['id']}", ['only_admins_send' => true])->assertOk();
        $this->signedInAs($this->ana)->postJson("/api/v1/chat/chats/{$g['id']}/messages", ['body' => 'hi'])->assertForbidden();
        $this->say($this->bar, $g['id'], 'Meeting at 8');

        // The last admin leaving hands the group to the next member.
        $this->signedInAs($this->bar)->deleteJson("/api/v1/chat/chats/{$g['id']}/members/{$this->bar->id}")->assertOk();
        $this->signedInAs($this->bar)->getJson("/api/v1/chat/chats/{$g['id']}")->assertNotFound();
        $info = $this->signedInAs($this->ana)->getJson("/api/v1/chat/chats/{$g['id']}")->json('data');
        $this->assertCount(1, array_filter($info['members'], fn ($m) => $m['is_admin']));

        $lines = collect($this->signedInAs($this->ana)->getJson("/api/v1/chat/chats/{$g['id']}/messages")->json('data'))
            ->where('kind', 'system')->pluck('meta.event')->all();
        $this->assertSame(['created', 'added', 'left'], $lines);
    }

    public function test_pin_mute_archive_and_clear_are_mine_only(): void
    {
        $chat = $this->direct($this->bar, $this->ana);
        $this->say($this->ana, $chat, 'one');
        $this->signedInAs($this->bar)->patchJson("/api/v1/chat/chats/{$chat}/settings", [
            'pinned' => true, 'mute_hours' => 8, 'archived' => true,
        ])->assertOk();
        $this->signedInAs($this->bar)->getJson('/api/v1/chat/chats')
            ->assertJsonPath('data.0.pinned', true)->assertJsonPath('data.0.muted', true)->assertJsonPath('data.0.archived', true);
        $this->signedInAs($this->ana)->getJson('/api/v1/chat/chats')
            ->assertJsonPath('data.0.pinned', false)->assertJsonPath('data.0.muted', false);

        $this->signedInAs($this->bar)->patchJson("/api/v1/chat/chats/{$chat}/settings", ['clear' => true])->assertOk();
        $this->signedInAs($this->bar)->getJson("/api/v1/chat/chats/{$chat}/messages")->assertJsonCount(0, 'data');
        $this->signedInAs($this->ana)->getJson("/api/v1/chat/chats/{$chat}/messages")->assertJsonCount(1, 'data');
    }

    public function test_a_new_message_unarchives_unless_muted(): void
    {
        $chat = $this->direct($this->bar, $this->ana);
        $this->signedInAs($this->bar)->patchJson("/api/v1/chat/chats/{$chat}/settings", ['archived' => true])->assertOk();
        $this->say($this->ana, $chat, 'ping');
        $this->signedInAs($this->bar)->getJson('/api/v1/chat/chats')->assertJsonPath('data.0.archived', false);
    }

    public function test_a_photo_is_stored_as_an_attachment_only_members_can_open(): void
    {
        Storage::fake(config('filesystems.default'));
        $chat = $this->direct($this->bar, $this->ana);
        $sent = $this->signedInAs($this->bar)->post("/api/v1/chat/chats/{$chat}/messages", [
            'file' => UploadedFile::fake()->image('van.jpg', 40, 40),
            'body' => 'the dent',
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');

        $this->assertSame('image', $sent['kind']);
        $this->assertSame('van.jpg', $sent['attachment']['name']);
        $this->assertSame('chat_messages', Attachment::query()->withoutGlobalScopes()->find($sent['attachment']['id'])->attachable_type);

        $this->signedInAs($this->ana)->get("/api/v1/attachments/{$sent['attachment']['id']}")->assertOk();
        $this->signedInAs($this->eve)->get("/api/v1/attachments/{$sent['attachment']['id']}")->assertForbidden();

        // Forwarded copies carry the file.
        $other = $this->direct($this->bar, $this->eve);
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/messages/{$sent['id']}/forward", ['chat_ids' => [$other]])->assertOk();
        $this->signedInAs($this->eve)->getJson("/api/v1/chat/chats/{$other}/messages")
            ->assertJsonPath('data.0.forwarded', true)->assertJsonPath('data.0.attachment.name', 'van.jpg');
    }

    /** Audit 11-27: "Mark as read" and "Mark all read" clear the real count. */
    public function test_mark_read_and_mark_all_read_clear_the_unread_count(): void
    {
        $one = $this->direct($this->bar, $this->ana);
        $two = $this->direct($this->eve, $this->ana);
        $this->say($this->bar, $one, 'one');
        $this->say($this->eve, $two, 'two');

        $this->signedInAs($this->ana)->patchJson("/api/v1/chat/chats/{$one}/settings", ['marked_unread' => false])->assertOk();
        $unread = collect($this->signedInAs($this->ana)->getJson('/api/v1/chat/chats')->json('data'))->pluck('unread', 'id');
        $this->assertSame(0, $unread[$one]);
        $this->assertSame(1, $unread[$two]);

        $this->signedInAs($this->ana)->postJson('/api/v1/chat/read-all')->assertOk();
        $unread = collect($this->signedInAs($this->ana)->getJson('/api/v1/chat/chats')->json('data'))->pluck('unread', 'id');
        $this->assertSame(0, $unread[$two]);
    }

    /** Audit 11-27: someone removed from a group no longer opens its files. */
    public function test_a_removed_member_cannot_open_the_chats_files(): void
    {
        Storage::fake(config('filesystems.default'));
        $chat = $this->direct($this->bar, $this->ana);
        $sent = $this->signedInAs($this->bar)->post("/api/v1/chat/chats/{$chat}/messages", [
            'file' => UploadedFile::fake()->image('van.jpg', 40, 40),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');
        $this->signedInAs($this->ana)->get("/api/v1/attachments/{$sent['attachment']['id']}")->assertOk();

        ChatMember::query()->withoutGlobalScopes()->where('chat_id', $chat)->where('user_id', $this->ana->id)
            ->update(['left_at' => now()]);
        $this->signedInAs($this->ana)->get("/api/v1/attachments/{$sent['attachment']['id']}")->assertForbidden();
    }

    /**
     * Jose 11-27: automatic Dispatchers / Technicians / Leadership groups, fed by
     * role lists an administrator edits, joined and left by the role itself.
     */
    public function test_automatic_groups_follow_the_role_lists(): void
    {
        $disp = $this->userWithRole($this->t, 'Dispatcher', ['phone.chat.view'], 'disp@alpha.test');
        $remote = $this->userWithRole($this->t, 'Remote Dispatcher', ['phone.chat.view'], 'remote@alpha.test');
        $tech = $this->userWithRole($this->t, 'Technician', ['phone.chat.view'], 'tech@alpha.test');
        $lead = $this->userWithRole($this->t, 'Lead Manager', ['phone.chat.view'], 'lead@alpha.test');
        // Assigned to a branch only, as most technicians are: still their company's group.
        $branchTech = $this->userWithRole($this->t, 'Branch Technician', ['phone.chat.view'], 'branch@alpha.test', $this->t['franchise']);
        $settings = app(SettingsResolver::class);
        $this->inTenant($this->t['org'], function () use ($settings, $disp, $remote, $tech, $lead, $branchTech) {
            $settings->set('phone.chat_groups_dispatchers', $this->t['org'], [$disp->role_id, $remote->role_id, $lead->role_id]);
            $settings->set('phone.chat_groups_technicians', $this->t['org'], [$tech->role_id, $lead->role_id, $branchTech->role_id]);
            $settings->set('phone.chat_groups_leadership', $this->t['org'], [$lead->role_id]);
        });
        $this->artisan('chat:auto-groups')->assertSuccessful();
        $c = $this->t['company']->name;

        $groups = fn (User $u) => collect($this->signedInAs($u)->getJson('/api/v1/chat/chats')->json('data'))
            ->where('auto', true)->pluck('name')->sort()->values()->all();
        $this->assertSame(["{$c} Dispatchers"], $groups($disp));
        $this->assertSame(["{$c} Dispatchers"], $groups($remote));
        $this->assertSame(["{$c} Technicians"], $groups($tech));
        $this->assertSame(["{$c} Dispatchers", "{$c} Leadership", "{$c} Technicians"], $groups($lead));
        $this->assertSame(["{$c} Technicians"], $groups($branchTech), 'a branch is reach in its company');
        $this->assertSame([], $groups($this->bar), 'a role in no list is in no group');

        // Members cannot leave, nor remove each other.
        $chat = collect($this->signedInAs($disp)->getJson('/api/v1/chat/chats')->json('data'))->firstWhere('auto', true)['id'];
        $this->signedInAs($disp)->deleteJson("/api/v1/chat/chats/{$chat}/members/{$disp->id}")->assertForbidden();
        $this->signedInAs($disp)->deleteJson("/api/v1/chat/chats/{$chat}/members/{$remote->id}")->assertForbidden();

        // A role change moves the technician over; deactivation takes the remote dispatcher out.
        $this->inTenant($this->t['org'], fn () => $tech->forceFill(['role_id' => $disp->role_id])->save());
        $this->assertSame(["{$c} Dispatchers"], $groups($tech));
        $this->inTenant($this->t['org'], fn () => $remote->forceFill(['is_active' => false])->save());
        $members = ChatMember::query()->withoutGlobalScopes()->where('chat_id', $chat)->whereNull('left_at')->pluck('user_id')->all();
        $this->assertEqualsCanonicalizing([$disp->id, $tech->id, $lead->id], $members);

        // The backfill is quiet and idempotent: no lines, nothing doubled.
        $this->artisan('chat:auto-groups')->assertSuccessful();
        $this->assertSame(0, ChatMessage::query()->withoutGlobalScopes()->where('chat_id', $chat)->count());
        $this->assertSame(3, Chat::query()->withoutGlobalScopes()->whereNotNull('auto_key')->count());
    }

    public function test_a_call_is_recorded_as_a_line(): void
    {
        $chat = $this->direct($this->bar, $this->ana);
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", [
            'kind' => 'call', 'meta' => ['status' => 'missed', 'duration' => 0],
        ])->assertCreated()->assertJsonPath('data.kind', 'call')->assertJsonPath('data.meta.status', 'missed');
        $this->signedInAs($this->ana)->getJson('/api/v1/chat/chats')->assertJsonPath('data.0.last.text', '📞 Missed voice call');
    }

    public function test_pulse_moves_on_a_message_and_carries_typing(): void
    {
        $chat = $this->direct($this->bar, $this->ana);
        $before = $this->signedInAs($this->ana)->getJson('/api/v1/chat/pulse')->assertOk()->json('data.rev');
        $this->say($this->bar, $chat, 'hello');
        $after = $this->signedInAs($this->ana)->getJson('/api/v1/chat/pulse')->json('data.rev');
        $this->assertNotSame($before, $after);

        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/typing")->assertOk();
        $this->signedInAs($this->ana)->getJson('/api/v1/chat/pulse')
            ->assertJsonPath("data.typing.{$chat}.0.user_id", $this->bar->id);
        // Your own typing is not shown back to you.
        $this->signedInAs($this->bar)->getJson('/api/v1/chat/pulse')->assertJsonMissingPath("data.typing.{$chat}");

        // Pulsing marks you online for colleagues.
        $this->signedInAs($this->bar)->getJson('/api/v1/chat/contacts')
            ->assertJsonFragment(['id' => $this->ana->id, 'online' => true]);
    }

    public function test_messages_survive_microsecond_ordering_and_paging(): void
    {
        $chat = $this->direct($this->bar, $this->ana);
        foreach (range(1, 5) as $i) {
            $this->say($this->bar, $chat, "m{$i}");
        }
        $page = $this->signedInAs($this->ana)->getJson("/api/v1/chat/chats/{$chat}/messages?limit=2")->json();
        $this->assertSame(['m4', 'm5'], array_column($page['data'], 'body'));
        $this->assertTrue($page['has_more']);
        $older = $this->signedInAs($this->ana)->getJson("/api/v1/chat/chats/{$chat}/messages?limit=10&before=".urlencode($page['data'][0]['sent_at']))->json('data');
        $this->assertSame(['m1', 'm2', 'm3'], array_column($older, 'body'));
        $this->assertSame(5, ChatMessage::query()->withoutGlobalScopes()->count());
    }

    public function test_a_chat_ties_to_a_job_the_linker_may_see_and_every_member_sees_the_line(): void
    {
        $dispatch = $this->userWithRole($this->t, 'Dispatcher', ['phone.chat.view', 'jobs.view'], 'dsp@alpha.test');
        $job = $this->inTenant($this->t['org'], fn () => Job::factory()->create([
            'franchise_id' => $this->t['franchise']->id,
            'number' => 'JOB-05112',
            'customer_id' => Customer::factory()->create([
                'owning_franchise_id' => $this->t['franchise']->id, 'city' => 'Hartford',
            ])->id,
        ]));

        // Made from the job, as a group.
        $group = $this->signedInAs($dispatch)->postJson('/api/v1/chat/chats', [
            'name' => 'Elm St chimney', 'user_ids' => [$this->bar->id], 'job_id' => $job->id,
        ])->assertCreated()->json('data.id');
        $this->signedInAs($this->bar)->getJson('/api/v1/chat/chats')
            ->assertJsonPath('data.0.job', ['id' => $job->id, 'number' => 'JOB-05112', 'city' => 'Hartford']);

        // Someone who may not see jobs cannot tie one, and a direct chat starts with none.
        $chat = $this->direct($this->bar, $dispatch);
        $this->signedInAs($this->bar)->patchJson("/api/v1/chat/chats/{$chat}/job", ['job_id' => $job->id])->assertNotFound();
        $this->signedInAs($dispatch)->patchJson("/api/v1/chat/chats/{$chat}/job", ['job_id' => $job->id])
            ->assertOk()->assertJsonPath('data.job.number', 'JOB-05112');
        $this->signedInAs($dispatch)->patchJson("/api/v1/chat/chats/{$chat}/job", ['job_id' => null])
            ->assertOk()->assertJsonPath('data.job', null);
        $this->signedInAs($this->eve)->patchJson("/api/v1/chat/chats/{$group}/job", ['job_id' => null])->assertNotFound();
    }

    /** App Review 1.2 (11-28): Block hides a colleague's messages, calls and counts; Unblock brings them back. */
    public function test_blocking_a_colleague_hides_their_messages_and_calls(): void
    {
        $chat = $this->direct($this->bar, $this->ana);
        $g = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', [
            'name' => 'NJ crew', 'user_ids' => [$this->ana->id, $this->eve->id],
        ])->assertCreated()->json('data.id');

        $this->signedInAs($this->bar)->postJson('/api/v1/chat/blocks', ['user_id' => $this->ana->id])->assertCreated();
        $this->signedInAs($this->bar)->getJson('/api/v1/chat/blocks')->assertJsonPath('data.0.id', $this->ana->id);

        // Ana is not told; her messages simply never reach Bar.
        $this->say($this->ana, $chat, 'You there?');
        $this->say($this->ana, $g, 'Group hello');
        $this->signedInAs($this->bar)->getJson("/api/v1/chat/chats/{$chat}/messages")->assertJsonCount(0, 'data');
        $this->signedInAs($this->bar)->getJson("/api/v1/chat/chats/{$g}/messages")
            ->assertJsonMissing(['body' => 'Group hello']);
        $rows = collect($this->signedInAs($this->bar)->getJson('/api/v1/chat/chats')->json('data'))->keyBy('id');
        $this->assertSame(0, $rows[$chat]['unread']);
        $this->assertSame(0, $rows[$g]['unread']);
        $this->assertTrue($rows[$chat]['blocked']);
        $this->assertTrue(collect($this->signedInAs($this->bar)->getJson('/api/v1/chat/contacts')->json('data'))->firstWhere('id', $this->ana->id)['blocked']);
        // Eve still sees the group line.
        $this->signedInAs($this->eve)->getJson("/api/v1/chat/chats/{$g}/messages")->assertJsonFragment(['body' => 'Group hello']);

        // Bar cannot write to someone he blocked.
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'hi'])->assertForbidden();

        // Her group call rings Eve, not Bar.
        $calls = app(ChatCalls::class);
        app(TenantContext::class)->run($this->t['org'], function () use ($calls, $g) {
            $call = ChatMessage::query()->create([
                'organization_id' => $this->t['org']->id, 'chat_id' => $g, 'sender_id' => $this->ana->id,
                'kind' => 'call', 'meta' => ['status' => 'ringing'],
            ]);
            $calls->ring(Chat::query()->findOrFail($g), $call, $this->ana, false);
        });
        $this->assertSame([], $calls->ringingFor($this->bar->id));
        $this->assertCount(1, $calls->ringingFor($this->eve->id));

        $this->signedInAs($this->bar)->deleteJson("/api/v1/chat/blocks/{$this->ana->id}")->assertOk();
        $this->signedInAs($this->bar)->getJson("/api/v1/chat/chats/{$chat}/messages")->assertJsonCount(1, 'data');
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'hi'])->assertCreated();
    }

    /** App Review 1.2 (11-28): Report reaches the org's administrators and EzBizi, and can block too. */
    public function test_reporting_a_message_tells_the_admins_and_ezbizi(): void
    {
        $chat = $this->direct($this->ana, $this->eve);
        $bad = $this->say($this->ana, $chat, 'Something nasty');
        $mine = $this->say($this->eve, $chat, 'Please stop');

        $this->signedInAs($this->bar)->postJson("/api/v1/chat/messages/{$bad['id']}/report", ['reason' => 'harassment'])->assertNotFound();
        $this->signedInAs($this->eve)->postJson("/api/v1/chat/messages/{$mine['id']}/report", ['reason' => 'spam'])->assertUnprocessable();
        $this->signedInAs($this->eve)->postJson("/api/v1/chat/messages/{$bad['id']}/report", ['reason' => 'nope'])->assertUnprocessable();

        $this->signedInAs($this->eve)->postJson("/api/v1/chat/messages/{$bad['id']}/report", [
            'reason' => 'harassment', 'note' => 'Third time',
        ])->assertCreated();

        $report = ChatReport::query()->withoutGlobalScopes()->sole();
        $this->assertSame('Something nasty', $report->body);
        $this->assertSame($this->ana->id, $report->sender_id);
        $this->assertSame($this->eve->id, $report->reporter_id);

        $note = Notification::query()->withoutGlobalScopes()->where('user_id', $this->t['admin']->id)->sole();
        $this->assertSame(ChatReport::class, $note->subject_type);
        $this->assertStringContainsString('reported a message from '.$this->ana->name, $note->title);
        $this->assertSame(0, Notification::query()->withoutGlobalScopes()->where('user_id', $this->bar->id)->count());

        // Reporting again (now with Block) updates the report, tells the admins
        // only once, and blocks Ana for Eve: her message leaves Eve's chat.
        $this->signedInAs($this->eve)->postJson("/api/v1/chat/messages/{$bad['id']}/report", ['reason' => 'inappropriate', 'block' => true])->assertCreated();
        $this->assertSame('inappropriate', $report->fresh()->reason);
        $this->assertSame(1, Notification::query()->withoutGlobalScopes()->where('user_id', $this->t['admin']->id)->count());
        $this->signedInAs($this->eve)->getJson('/api/v1/chat/blocks')->assertJsonPath('data.0.id', $this->ana->id);
        $this->signedInAs($this->eve)->getJson("/api/v1/chat/chats/{$chat}/messages")->assertJsonMissing(['body' => 'Something nasty']);
    }

    /** Jose's WhatsApp reference (11-28): Favorites, a role line per member, and member changes. */
    public function test_favorites_member_roles_and_member_changes(): void
    {
        $g = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', [
            'name' => 'Crew', 'user_ids' => [$this->ana->id],
        ])->assertCreated()->json('data.id');
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$g}/members", ['user_ids' => [$this->eve->id]])->assertOk();
        $this->signedInAs($this->bar)->deleteJson("/api/v1/chat/chats/{$g}/members/{$this->ana->id}")->assertOk();

        $this->signedInAs($this->bar)->patchJson("/api/v1/chat/chats/{$g}/settings", ['favorite' => true])->assertOk();
        $this->signedInAs($this->bar)->getJson('/api/v1/chat/chats')->assertJsonPath('data.0.favorite', true);
        $this->signedInAs($this->eve)->getJson('/api/v1/chat/chats')->assertJsonPath('data.0.favorite', false);

        $members = collect($this->signedInAs($this->bar)->getJson("/api/v1/chat/chats/{$g}")->json('data.members'))->keyBy('id');
        $this->assertSame('Dispatch', $members[$this->eve->id]['role']);

        $changes = $this->signedInAs($this->eve)->getJson("/api/v1/chat/chats/{$g}/changes")->assertOk()->json('data');
        $this->assertSame(['removed', 'added', 'created'], array_column($changes, 'event'));
        $this->assertSame($this->ana->name, $changes[0]['name']);
        $this->signedInAs($this->ana)->getJson("/api/v1/chat/chats/{$g}/changes")->assertNotFound();
    }

    /** Jose's iPhone, 12-01: a voice note's seconds arrive as multipart text and are stored as a number. */
    public function test_a_voice_note_keeps_its_seconds_as_a_number(): void
    {
        Storage::fake(config('filesystems.default'));
        $chat = $this->direct($this->bar, $this->ana);
        $sent = $this->signedInAs($this->bar)->post("/api/v1/chat/chats/{$chat}/messages", [
            'file' => UploadedFile::fake()->create('voice.m4a', 20, 'audio/x-m4a'),
            'kind' => 'voice',
            'meta' => ['seconds' => '3'],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');

        $this->assertSame('voice', $sent['kind']);
        $this->assertSame(3, $sent['meta']['seconds']);
        $this->assertSame(3, ChatMessage::query()->withoutGlobalScopes()->find($sent['id'])->meta['seconds']);
    }

    /** Jose 12-02: chat text and files are encrypted at rest; people read them as before. */
    public function test_messages_and_files_are_encrypted_at_rest_and_still_searchable(): void
    {
        Storage::fake(config('filesystems.default'));
        $chat = $this->direct($this->bar, $this->ana);
        $sent = $this->say($this->bar, $chat, 'Gate code is 4471 for Hartford');

        $raw = \DB::table('chat_messages')->where('id', $sent['id'])->value('body');
        $this->assertStringNotContainsString('4471', $raw, 'stored as ciphertext');
        $this->assertSame('Gate code is 4471 for Hartford', \Crypt::decryptString($raw));
        $this->signedInAs($this->ana)->getJson("/api/v1/chat/chats/{$chat}/messages")
            ->assertJsonPath('data.0.body', 'Gate code is 4471 for Hartford');

        // Search still finds it, any case, and only for the chat's members.
        $this->signedInAs($this->ana)->getJson('/api/v1/chat/search?q=hartFORD')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $sent['id']);
        $this->signedInAs($this->ana)->getJson('/api/v1/chat/search?q=nothing-like-it')->assertJsonCount(0, 'data');
        $this->signedInAs($this->eve)->getJson('/api/v1/chat/search?q=hartford')->assertJsonCount(0, 'data');

        // A file: encrypted on disk, the same bytes to a member.
        $photo = UploadedFile::fake()->image('van.jpg', 40, 40);
        $original = file_get_contents($photo->getRealPath());
        $file = $this->signedInAs($this->bar)->post("/api/v1/chat/chats/{$chat}/messages", ['file' => $photo],
            ['Accept' => 'application/json'])->assertCreated()->json('data.attachment.id');
        $attachment = Attachment::query()->withoutGlobalScopes()->find($file);
        $this->assertTrue($attachment->encrypted);
        $this->assertNotSame($original, Storage::disk($attachment->disk)->get($attachment->path));
        $this->assertSame($original, $this->signedInAs($this->ana)->get("/api/v1/attachments/{$file}")->assertOk()->streamedContent());
    }

    public function test_the_migration_encrypts_old_plain_bodies_once(): void
    {
        $chat = $this->direct($this->bar, $this->ana);
        $sent = $this->say($this->bar, $chat, 'already encrypted');
        $old = (string) Str::uuid7();
        \DB::table('chat_messages')->insert([
            'id' => $old, 'organization_id' => $this->t['org']->id, 'chat_id' => $chat, 'sender_id' => $this->ana->id,
            'kind' => 'text', 'body' => 'written before encryption', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $before = \DB::table('chat_messages')->where('id', $sent['id'])->value('body');

        (require base_path('database/migrations/2026_12_02_120000_encrypt_chat_message_bodies.php'))->up();

        $this->assertSame('written before encryption', \Crypt::decryptString(\DB::table('chat_messages')->where('id', $old)->value('body')));
        $this->assertSame($before, \DB::table('chat_messages')->where('id', $sent['id'])->value('body'), 'not encrypted twice');
    }
}
