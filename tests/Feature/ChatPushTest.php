<?php

namespace Tests\Feature;

use App\Models\AutomationEvent;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\Job;
use App\Models\PhoneConnection;
use App\Models\PhoneDeviceRegistration;
use App\Models\User;
use App\Support\Notifications\NotificationDispatcher;
use App\Support\Settings\SettingsResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * Chat's pushes, as WhatsApp's (Jose, 2026-11-27): tapping one opens the chat,
 * one stack per chat, the icon's count, and calls that ring and say missed.
 */
class ChatPushTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private const FCM = 'https://fcm.googleapis.com/v1/projects/*';

    private array $t;

    private User $bar;

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $path = storage_path('framework/testing/fcm-'.Str::uuid7().'.json');
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, json_encode(['client_email' => 'push@example.iam.gserviceaccount.com', 'private_key' => $pem]));
        config(['services.fcm.project_id' => 'ezbizi-506117', 'services.fcm.credentials' => $path]);
        Http::fake([
            'https://api.push.apple.com/*' => Http::response('', 200),
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            self::FCM => Http::response(['name' => 'projects/ezbizi-506117/messages/1']),
        ]);

        $this->t = $this->provisionTenant();
        $this->bar = $this->userWithRole($this->t, 'Tech', ['phone.chat.view'], 'bar@alpha.test');
        $this->ana = $this->userWithRole($this->t, 'Office', ['phone.chat.view'], 'ana@alpha.test');
        $this->inTenant($this->t['org'], function () {
            app(SettingsResolver::class)->set('notifications.push_enabled', $this->t['org'], true);
            DeviceToken::create([
                'organization_id' => $this->t['org']->id, 'user_id' => $this->ana->id, 'platform' => 'android',
                'app' => 'ezchat', 'token' => 'ana-phone', 'last_registered_at' => now(), 'created_at' => now(),
            ]);
        });
    }

    private function sentTo(string $token): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn ($r) => str_contains($r->url(), 'messages:send') && ($r['message']['token'] ?? null) === $token)
            ->map(fn ($r) => $r['message'])
            // The test app is one container across requests, so an earlier
            // request's after-response push runs again when a later one ends;
            // in production each request is its own. One per distinct push.
            ->unique(fn ($m) => json_encode([$m['notification'], $m['android']['notification']['channel_id']]))
            ->values()->all();
    }

    public function test_a_message_push_opens_its_chat_stacks_per_chat_and_counts_the_unread(): void
    {
        $chat = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', ['user_id' => $this->ana->id])->json('data.id');
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'Van is back'])->assertCreated();
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'Keys on the hook'])->assertCreated();

        $sent = $this->sentTo('ana-phone');
        $this->assertSame(['Van is back', 'Keys on the hook'], array_column(array_column($sent, 'notification'), 'body'));
        $last = end($sent);
        $this->assertSame($this->bar->name, $last['notification']['title']);
        $this->assertSame('Keys on the hook', $last['notification']['body']);
        $this->assertSame("chat:{$chat}", $last['data']['notification_id'], 'a tap opens the chat');
        $this->assertSame("chat-{$chat}", $last['android']['notification']['tag'], 'one stack per chat');
        $this->assertSame(2, $last['android']['notification']['notification_count'], 'the icon counts the unread');
        $this->assertSame('ezbizi_notifications', $last['android']['notification']['channel_id']);
    }

    /**
     * Desk 11-27, 12-03 #4: the phone with the chat on screen stays quiet, in
     * every app on it: reading in EzBizi quiets EzChat on that phone. Another
     * phone still buzzes.
     */
    public function test_the_phone_with_the_chat_open_stays_quiet_in_every_app(): void
    {
        $this->apns();
        $this->inTenant($this->t['org'], function () {
            DeviceToken::create([
                'organization_id' => $this->t['org']->id, 'user_id' => $this->ana->id, 'platform' => 'android',
                'app' => 'ezbizi', 'token' => 'ana-phone-ezbizi', 'last_registered_at' => now(), 'created_at' => now(),
            ]);
            DeviceToken::create([
                'organization_id' => $this->t['org']->id, 'user_id' => $this->ana->id, 'platform' => 'ios',
                'app' => 'ezchat', 'token' => 'ana-iphone', 'last_registered_at' => now(), 'created_at' => now(),
            ]);
        });
        $chat = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', ['user_id' => $this->ana->id])->json('data.id');
        // Reading it in EzBizi on the Android phone.
        $this->signedInAs($this->ana)->getJson("/api/v1/chat/pulse?viewing={$chat}&device=ana-phone-ezbizi")->assertOk();

        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'On my way'])->assertCreated();

        $this->assertCount(0, $this->sentTo('ana-phone'), 'EzChat on the same phone stays quiet');
        $this->assertCount(1, $this->alerts('ana-iphone'), 'another phone still buzzes');
    }

    /** Desk 11-27: an @mention reaches someone who muted the group; a plain message does not. */
    public function test_a_mention_breaks_through_a_muted_group(): void
    {
        $eve = $this->userWithRole($this->t, 'Dispatch', ['phone.chat.view'], 'eve@alpha.test');
        $group = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', [
            'name' => 'Crew', 'user_ids' => [$this->ana->id, $eve->id],
        ])->assertCreated()->json('data.id');
        $this->signedInAs($this->ana)->patchJson("/api/v1/chat/chats/{$group}/settings", ['mute_hours' => -1])->assertOk();

        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$group}/messages", ['body' => 'Lunch?'])->assertCreated();
        $this->assertCount(0, $this->sentTo('ana-phone'), 'muted');

        $sent = $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$group}/messages", [
            'body' => "@{$this->ana->name} the gate code?", 'mentions' => [$this->ana->id, $this->bar->id],
        ])->assertCreated()->json('data');
        $this->assertSame([['id' => $this->ana->id, 'name' => $this->ana->name]], $sent['meta']['mentions'], 'members only, never myself');
        $this->assertCount(1, $this->sentTo('ana-phone'), 'mentioned');
    }

    /** App Review 1.2 (11-28): a blocked colleague's messages never buzz the person who blocked them. */
    public function test_a_blocked_colleague_sends_no_push(): void
    {
        $chat = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', ['user_id' => $this->ana->id])->json('data.id');
        $this->signedInAs($this->ana)->postJson('/api/v1/chat/blocks', ['user_id' => $this->bar->id])->assertCreated();
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'Hello?'])->assertCreated();
        $this->assertCount(0, $this->sentTo('ana-phone'), 'blocked');

        $this->signedInAs($this->ana)->deleteJson("/api/v1/chat/blocks/{$this->bar->id}")->assertOk();
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'Hello again'])->assertCreated();
        $this->assertSame(['Hello again'], array_column(array_column($this->sentTo('ana-phone'), 'notification'), 'body'), 'unblocked');
    }

    /** WhatsApp's "Show preview" off: who wrote, never what. */
    public function test_show_preview_off_hides_the_text_but_not_the_sender(): void
    {
        $this->signedInAs($this->ana)->patchJson('/api/v1/me/preferences', ['preferences' => ['chat.show_preview' => false]])->assertOk();
        $chat = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', ['user_id' => $this->ana->id])->json('data.id');
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'The safe code is 4471'])->assertCreated();

        $sent = $this->sentTo('ana-phone');
        $this->assertCount(1, $sent);
        $this->assertSame($this->bar->name, $sent[0]['notification']['title']);
        $this->assertSame('New message', $sent[0]['notification']['body']);
    }

    /** Android 11-27: a handset that draws Chat itself gets data-only pushes, every value a string. */
    public function test_a_native_handset_gets_data_only_chat_pushes_and_the_notes(): void
    {
        $this->signedInAs($this->ana)->postJson('/api/v1/notifications/devices', [
            'token' => 'ana-native', 'platform' => 'android', 'app' => 'ezchat', 'capabilities' => ['chat_native'],
        ])->assertSuccessful();
        $chat = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', ['user_id' => $this->ana->id])->json('data.id');
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'Van is back'])->assertCreated();

        $data = collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn ($r) => str_contains($r->url(), 'messages:send') && ($r['message']['token'] ?? null) === 'ana-native')
            ->map(fn ($r) => $r['message'])->values();
        $message = $data->first(fn ($m) => ($m['data']['type'] ?? null) === 'chat_message');
        $this->assertNotNull($message);
        $this->assertArrayNotHasKey('notification', $message, 'data-only: the handset draws it');
        $this->assertSame('HIGH', $message['android']['priority']);
        $this->assertSame($chat, $message['data']['chat_id']);
        $this->assertSame('Van is back', $message['data']['body']);
        $this->assertSame('0', $message['data']['is_group']);
        $this->assertSame('1', $message['data']['badge']);
        $this->assertContainsOnly('string', $message['data']);

        // Read here: the handset clears that chat's notification.
        $this->signedInAs($this->ana)->getJson("/api/v1/chat/chats/{$chat}/messages")->assertOk();
        $this->assertTrue(collect(Http::recorded())->contains(fn ($p) => str_contains($p[0]->url(), 'messages:send')
            && ($p[0]['message']['token'] ?? null) === 'ana-native' && ($p[0]['message']['data']['type'] ?? null) === 'chat_read'));

        // Mark read from the notification: POST with the method override reaches the PATCH route.
        $this->signedInAs($this->ana)->postJson("/api/v1/chat/chats/{$chat}/settings", ['marked_unread' => false],
            ['X-HTTP-Method-Override' => 'PATCH'])->assertOk();
    }

    /** Apple 11-27: CallKit by VoIP push, no second alert, a background note to stop it, Reply/Read on messages. */
    public function test_an_iphone_rings_through_callkit_and_messages_carry_the_actions(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $pem);
        $path = storage_path('framework/testing/apns-'.Str::uuid7().'.p8');
        file_put_contents($path, $pem);
        config(['services.apns.key_id' => '8C7774ZGVH', 'services.apns.team_id' => '2CMZQR34RL',
            'services.apns.topic' => 'com.ezbizi.app', 'services.apns.key' => $path, 'services.apns.production' => true]);
        foreach (['ios' => 'ana-iphone', 'ios_voip' => 'ana-voip'] as $platform => $token) {
            $this->signedInAs($this->ana)->postJson('/api/v1/notifications/devices', ['token' => $token, 'platform' => $platform, 'app' => 'ezchat'])
                ->assertSuccessful();
        }
        $this->inTenant($this->t['org'], fn () => PhoneConnection::factory()->create([
            'organization_id' => $this->t['org']->id, 'scope_type' => PhoneConnection::SCOPE_ORGANIZATION,
            'scope_id' => $this->t['org']->id, 'api_key_sid' => 'SK'.str_repeat('a', 32), 'credentials' => 'secret-for-signing',
        ]));
        $apple = fn (string $token) => collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn ($r) => str_contains($r->url(), 'api.push.apple.com/3/device/'.$token))->values();

        $chat = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', ['user_id' => $this->ana->id])->json('data.id');
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'Van is back'])->assertCreated();
        $msg = $apple('ana-iphone')->first();
        $this->assertSame('CHAT_MESSAGE', $msg['aps']['category']);
        $this->assertSame("chat:{$chat}", $msg['notification_id']);
        $this->assertCount(0, $apple('ana-voip'), 'a VoIP token never gets an ordinary push');

        $call = $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/calls", ['video' => true])->assertCreated();
        $ring = $apple('ana-voip')->first();
        $this->assertSame('voip', $ring->header('apns-push-type')[0]);
        $this->assertSame('com.ezbizi.ezchat.voip', $ring->header('apns-topic')[0]);
        $this->assertSame(['type' => 'chat_call', 'call_id' => $call->json('data.call_id'), 'chat_id' => $chat,
            'caller_name' => $this->bar->name, 'video' => true], $ring->data());
        $this->assertFalse($apple('ana-iphone')->contains(fn ($r) => $r->header('apns-push-type')[0] === 'alert'
            && str_contains((string) ($r['aps']['alert']['body'] ?? ''), 'call')), 'CallKit rings; no alert as well');

        $this->signedInAs($this->bar)->postJson('/api/v1/chat/calls/'.$call->json('data.call_id').'/leave', ['alone' => false])->assertOk();
        $end = $apple('ana-iphone')->first(fn ($r) => $r->header('apns-push-type')[0] === 'background' && ($r['type'] ?? null) === 'chat_call_end');
        $this->assertNotNull($end, 'the ring stops');
        $this->assertSame(1, $end['aps']['content-available']);
    }

    public function test_a_call_rings_on_the_urgent_channel_and_a_missed_one_says_so(): void
    {
        $chat = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', ['user_id' => $this->ana->id])->json('data.id');
        $this->inTenant($this->t['org'], fn () => PhoneConnection::factory()->create([
            'organization_id' => $this->t['org']->id,
            'scope_type' => PhoneConnection::SCOPE_ORGANIZATION,
            'scope_id' => $this->t['org']->id,
            'api_key_sid' => 'SK'.str_repeat('a', 32),
            'credentials' => 'secret-for-signing',
        ]));
        $this->signedInAs($this->ana)->postJson('/api/v1/notifications/devices', [
            // A second EzChat handset, drawing Chat itself (PushRouting: chat goes to EzChat).
            'token' => 'ana-native', 'platform' => 'android', 'app' => 'ezchat', 'capabilities' => ['chat_native'],
        ])->assertSuccessful();
        $call = $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/calls", ['video' => false])->assertCreated();
        $ring = $this->sentTo('ana-phone');
        $this->assertCount(1, $ring);
        $native = fn () => collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn ($r) => str_contains($r->url(), 'messages:send') && ($r['message']['token'] ?? null) === 'ana-native')
            ->map(fn ($r) => $r['message'])->values();
        $invite = $native()->first(fn ($m) => ($m['data']['type'] ?? null) === 'chat_call');
        $this->assertSame('30s', $invite['android']['ttl'], 'a stale invite never rings');
        $this->assertSame($call->json('data.call_id'), $invite['data']['call_id']);

        $this->assertSame('ezbizi_urgent', $ring[0]['android']['notification']['channel_id']);

        $this->signedInAs($this->bar)->postJson('/api/v1/chat/calls/'.$call->json('data.call_id').'/leave', ['alone' => false])->assertOk();
        $after = $this->sentTo('ana-phone');
        $this->assertCount(2, $after);
        $this->assertStringContainsString('Missed', $after[1]['notification']['body']);
        $this->assertSame("chat:{$chat}", $after[1]['data']['notification_id']);
        $end = $native()->first(fn ($m) => ($m['data']['type'] ?? null) === 'chat_call_end');
        $this->assertSame('missed', $end['data']['reason'], 'the ring stops on every handset');
    }

    /**
     * Jose 12-03: every push came once per installed app. One chat message to
     * someone with EzBizi, EzChat and EzTech on an iPhone is one push, to
     * EzChat, badged with chat's unread only. A bell notification goes to
     * EzBizi alone, a job's too (EzTech cannot open one yet).
     */
    public function test_one_push_per_platform_to_the_app_that_owns_it(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $pem);
        $path = storage_path('framework/testing/apns-'.Str::uuid7().'.p8');
        file_put_contents($path, $pem);
        config(['services.apns.key_id' => '8C7774ZGVH', 'services.apns.team_id' => '2CMZQR34RL',
            'services.apns.topic' => 'com.ezbizi.app', 'services.apns.key' => $path, 'services.apns.production' => true]);
        foreach (['ezbizi', 'ezchat', 'eztech'] as $app) {
            $this->signedInAs($this->ana)->postJson('/api/v1/notifications/devices',
                ['token' => "ana-iphone-{$app}", 'platform' => 'ios', 'app' => $app])->assertSuccessful();
        }
        $apple = fn () => collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn ($r) => str_contains($r->url(), 'api.push.apple.com/3/device/') && $r->header('apns-push-type')[0] === 'alert')
            // The test app replays after-response pushes per request; one per distinct push.
            ->unique(fn ($r) => $r->url().json_encode($r->data()))->values();

        $chat = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', ['user_id' => $this->ana->id])->json('data.id');
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'Van is back'])->assertCreated();

        $pushes = $apple();
        $this->assertCount(1, $pushes, 'one push on the iPhone, not one per app');
        $this->assertStringEndsWith('/ana-iphone-ezchat', $pushes[0]->url());
        $this->assertSame('com.ezbizi.ezchat', $pushes[0]->header('apns-topic')[0]);
        $this->assertSame($this->bar->name, $pushes[0]['aps']['alert']['title'], 'titled by the sender');
        $this->assertSame(1, $pushes[0]['aps']['badge'], "EzChat's icon counts chat");
        $this->assertCount(1, $this->sentTo('ana-phone'), 'Android: EzChat as well');

        // A bell notification: EzBizi only, badged with its own unread rows.
        $this->inTenant($this->t['org'], fn () => app(NotificationDispatcher::class)->dispatch(
            title: 'Timesheet approved', onlyTo: $this->ana));
        $bell = $apple()->filter(fn ($r) => ($r['aps']['alert']['subtitle'] ?? null) === 'Timesheet approved')->values();
        $this->assertCount(1, $bell);
        $this->assertStringEndsWith('/ana-iphone-ezbizi', $bell[0]->url());
        $this->assertSame(1, $bell[0]['aps']['badge'], "EzBizi's icon counts its bell, not chat");

        // A job's notification: EzTech, where it is installed.
        $job = $this->inTenant($this->t['org'], fn () => Job::factory()->create([
            'franchise_id' => $this->t['franchise']->id,
            'customer_id' => Customer::factory()->create(['owning_franchise_id' => $this->t['franchise']->id])->id,
        ]));
        $this->inTenant($this->t['org'], fn () => app(NotificationDispatcher::class)->dispatch(
            title: 'You are on a job', subject: $job, onlyTo: $this->ana));
        $field = $apple()->filter(fn ($r) => ($r['aps']['alert']['subtitle'] ?? null) === 'You are on a job')->values();
        $this->assertCount(1, $field);
        // EzBizi first: EzTech cannot open a job yet (desk 12-03 #2).
        $this->assertStringEndsWith('/ana-iphone-ezbizi', $field[0]->url());

        // An inbound customer text: EzCall's Messages tab (Phone, 12-03).
        $this->signedInAs($this->ana)->postJson('/api/v1/notifications/devices',
            ['token' => 'ana-iphone-ezcall', 'platform' => 'ios', 'app' => 'ezcall'])->assertSuccessful();
        $text = $this->inTenant($this->t['org'], fn () => AutomationEvent::create([
            'organization_id' => $this->t['org']->id, 'event_key' => 'phone.sms.received',
            'payload' => [], 'occurred_at' => now(), 'available_at' => now(),
        ]));
        $this->inTenant($this->t['org'], fn () => app(NotificationDispatcher::class)->dispatch(
            title: 'New text from a customer', onlyTo: $this->ana, eventId: $text->id));
        $call = $apple()->filter(fn ($r) => ($r['aps']['alert']['subtitle'] ?? null) === 'New text from a customer')->values();
        $this->assertCount(1, $call);
        $this->assertStringEndsWith('/ana-iphone-ezcall', $call[0]->url());
        $this->assertSame(1, $call[0]['aps']['badge'], "EzCall's icon counts its texts, not the whole bell (desk 12-03 #11)");
    }

    /**
     * Jose 12-03: a chat must still notify when EzChat was deleted. Apple
     * answers 410 for the old token: it is removed and the same push goes to
     * EzBizi at once. A token not re-registered for 30 days loses to a fresh one.
     */
    public function test_an_uninstalled_or_stale_ezchat_hands_the_push_to_ezbizi(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $pem);
        $path = storage_path('framework/testing/apns-'.Str::uuid7().'.p8');
        file_put_contents($path, $pem);
        config(['services.apns.key_id' => '8C7774ZGVH', 'services.apns.team_id' => '2CMZQR34RL',
            'services.apns.topic' => 'com.ezbizi.app', 'services.apns.key' => $path, 'services.apns.production' => true]);
        Http::swap(new HttpFactory);
        Http::fake([
            'https://api.push.apple.com/3/device/ana-gone-ezchat' => Http::response(['reason' => 'Unregistered'], 410),
            'https://api.push.apple.com/*' => Http::response('', 200),
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            self::FCM => Http::response(['name' => 'projects/ezbizi-506117/messages/1']),
        ]);
        foreach (['ana-gone-ezchat' => 'ezchat', 'ana-ezbizi' => 'ezbizi'] as $token => $app) {
            $this->signedInAs($this->ana)->postJson('/api/v1/notifications/devices',
                ['token' => $token, 'platform' => 'ios', 'app' => $app])->assertSuccessful();
        }
        $alerts = fn (string $token) => collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn ($r) => str_ends_with($r->url(), '/3/device/'.$token) && $r->header('apns-push-type')[0] === 'alert')
            ->unique(fn ($r) => json_encode($r->data()))->values();

        $chat = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', ['user_id' => $this->ana->id])->json('data.id');
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'Van is back'])->assertCreated();

        $this->assertNull(DeviceToken::query()->withoutGlobalScopes()->where('token', 'ana-gone-ezchat')->first(), 'the dead token goes');
        $this->assertSame(['Van is back'], $alerts('ana-ezbizi')->map(fn ($r) => $r['aps']['alert']['body'])->all(),
            'the same push reached EzBizi');

        // Stale: an EzChat token not re-registered for 40 days loses to a fresh EzBizi.
        $this->signedInAs($this->ana)->postJson('/api/v1/notifications/devices',
            ['token' => 'ana-stale-ezchat', 'platform' => 'ios', 'app' => 'ezchat'])->assertSuccessful();
        DeviceToken::query()->withoutGlobalScopes()->where('token', 'ana-stale-ezchat')->update(['last_registered_at' => now()->subDays(40)]);
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'Keys on the hook'])->assertCreated();
        // (The test app replays the first message's push once per request; only this one counts.)
        $this->assertNotContains('Keys on the hook', $alerts('ana-stale-ezchat')->map(fn ($r) => $r['aps']['alert']['body'])->all());
        $this->assertContains('Keys on the hook', $alerts('ana-ezbizi')->map(fn ($r) => $r['aps']['alert']['body'])->all());
    }

    private function apns(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $pem);
        $path = storage_path('framework/testing/apns-'.Str::uuid7().'.p8');
        file_put_contents($path, $pem);
        config(['services.apns.key_id' => '8C7774ZGVH', 'services.apns.team_id' => '2CMZQR34RL',
            'services.apns.topic' => 'com.ezbizi.app', 'services.apns.key' => $path, 'services.apns.production' => true]);
    }

    /** Distinct pushes of $type to an Apple token (the test app replays after-response pushes per request). */
    private function alerts(string $token, string $type = 'alert')
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn ($r) => str_ends_with($r->url(), '/3/device/'.$token) && $r->header('apns-push-type')[0] === $type)
            ->unique(fn ($r) => json_encode($r->data()))->values();
    }

    /** Desk 12-03 #3: a deactivated person's phones are forgotten and hear nothing. */
    public function test_a_deactivated_person_gets_no_chat_push(): void
    {
        $chat = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', ['user_id' => $this->ana->id])->json('data.id');
        $this->inTenant($this->t['org'], function () {
            $line = PhoneConnection::factory()->create([
                'organization_id' => $this->t['org']->id, 'scope_type' => PhoneConnection::SCOPE_ORGANIZATION,
                'scope_id' => $this->t['org']->id,
            ]);
            PhoneDeviceRegistration::create([
                'organization_id' => $this->t['org']->id, 'connection_id' => $line->id, 'user_id' => $this->ana->id,
                'device_id' => 'ana-softphone', 'label' => 'Phone', 'platform' => 'android', 'last_seen_at' => now(),
            ]);
        });
        $this->inTenant($this->t['org'], fn () => $this->ana->forceFill(['is_active' => false])->save());
        $this->assertSame(0, DeviceToken::query()->withoutGlobalScopes()->where('user_id', $this->ana->id)->count(), 'their push tokens go');
        $this->assertSame(0, PhoneDeviceRegistration::query()->withoutGlobalScopes()->where('user_id', $this->ana->id)->count(),
            'and every softphone the dial plan rings');

        // A token that slipped in anyway still hears nothing.
        $this->inTenant($this->t['org'], fn () => DeviceToken::create([
            'organization_id' => $this->t['org']->id, 'user_id' => $this->ana->id, 'platform' => 'android',
            'app' => 'ezchat', 'token' => 'ana-late', 'last_registered_at' => now(), 'created_at' => now(),
        ]));
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/messages", ['body' => 'Still there?'])->assertCreated();
        $this->assertCount(0, $this->sentTo('ana-late'));
    }

    /**
     * Desk 12-03 #15 and #9: an iPhone's alert and VoIP tokens route together,
     * so EzBizi's VoIP token never rings beside EzChat's alert; and somebody
     * with only EzCall still gets a bell push.
     */
    public function test_one_phone_rings_in_one_app_and_a_companion_only_user_still_hears(): void
    {
        $this->apns();
        $this->inTenant($this->t['org'], fn () => PhoneConnection::factory()->create([
            'organization_id' => $this->t['org']->id, 'scope_type' => PhoneConnection::SCOPE_ORGANIZATION,
            'scope_id' => $this->t['org']->id, 'api_key_sid' => 'SK'.str_repeat('a', 32), 'credentials' => 'secret-for-signing',
        ]));
        foreach ([['ana-voip-ezbizi', 'ios_voip', 'ezbizi'], ['ana-iphone-ezchat', 'ios', 'ezchat']] as [$token, $platform, $app]) {
            $this->signedInAs($this->ana)->postJson('/api/v1/notifications/devices',
                ['token' => $token, 'platform' => $platform, 'app' => $app])->assertSuccessful();
        }
        $chat = $this->signedInAs($this->bar)->postJson('/api/v1/chat/chats', ['user_id' => $this->ana->id])->json('data.id');
        $this->signedInAs($this->bar)->postJson("/api/v1/chat/chats/{$chat}/calls", ['video' => false])->assertCreated();
        $this->assertCount(0, $this->alerts('ana-voip-ezbizi', 'voip'), "EzBizi's CallKit stays quiet");
        $this->assertCount(1, $this->alerts('ana-iphone-ezchat'), 'EzChat shows the call');

        // Only EzCall on the phone: a general bell push still reaches it.
        $this->inTenant($this->t['org'], function () {
            DeviceToken::query()->withoutGlobalScopes()->where('user_id', $this->ana->id)->delete();
            DeviceToken::create([
                'organization_id' => $this->t['org']->id, 'user_id' => $this->ana->id, 'platform' => 'ios',
                'app' => 'ezcall', 'token' => 'ana-iphone-ezcall', 'last_registered_at' => now(), 'created_at' => now(),
            ]);
            app(NotificationDispatcher::class)->dispatch(title: 'Timesheet approved', onlyTo: $this->ana);
        });
        $this->assertCount(1, $this->alerts('ana-iphone-ezcall')->filter(fn ($r) => ($r['aps']['alert']['subtitle'] ?? null) === 'Timesheet approved'));
    }

    /** Desk 12-03: registration names the phone's chat app, so only that one rings in-app. */
    public function test_registration_names_the_app_that_owns_chat_on_this_phone(): void
    {
        $owner = fn (string $token, string $platform, string $app) => $this->signedInAs($this->ana)
            ->postJson('/api/v1/notifications/devices', ['token' => $token, 'platform' => $platform, 'app' => $app])
            ->assertSuccessful()->json('data.chat_push_app');

        $this->assertSame('ezbizi', $owner('ana-iphone-ezbizi', 'ios', 'ezbizi'), 'EzBizi alone carries chat');
        $this->assertSame('ezchat', $owner('ana-iphone-ezchat', 'ios', 'ezchat'));
        $this->assertSame('ezchat', $owner('ana-voip-ezbizi', 'ios_voip', 'ezbizi'), 'the VoIP token is the same phone');
        // Android already has EzChat (setUp).
        $this->assertSame('ezchat', $owner('ana-android-ezbizi', 'android', 'ezbizi'));
    }
}
