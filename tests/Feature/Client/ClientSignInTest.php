<?php

namespace Tests\Feature\Client;

use App\Models\Customer;
use App\Models\Job;
use App\Support\Phone\TwilioGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class ClientSignInTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_a_texted_code_signs_in_and_shows_every_branch_the_phone_owns_and_nothing_else(): void
    {
        $sent = [];
        $twilio = Mockery::mock(TwilioGateway::class);
        $twilio->shouldReceive('sendMessage')->andReturnUsing(function ($c, $from, $to, $body) use (&$sent) {
            $sent[] = [$to, $body];

            return ['sid' => 'SM1'];
        });
        $this->app->instance(TwilioGateway::class, $twilio);

        foreach (['Alpha', 'Beta'] as $name) {
            $t = $this->provisionTenant($name);
            $this->inTenant($t['org'], function () use ($t, $name) {
                $c = \App\Models\PhoneConnection::factory()->create(['scope_type' => 'organization', 'scope_id' => $t['org']->id]);
                \App\Models\PhoneNumber::factory()->create(['connection_id' => $c->id, 'scope_type' => 'organization', 'scope_id' => $t['org']->id,
                    'e164' => '+12035551004', 'sms_outbound_allowed' => true]);
                $cu = Customer::create(['owning_franchise_id' => $t['franchise']->id, 'number' => 'C-1', 'name' => 'Marta Quill', 'phone' => '(555) 201-3344']);
                Customer::create(['owning_franchise_id' => $t['franchise']->id, 'number' => 'C-2', 'name' => 'Someone Else', 'phone' => '555 201 9999']);
                Job::create(['franchise_id' => $t['franchise']->id, 'customer_id' => $cu->id, 'number' => "J-$name", 'title' => 'Sweep', 'status' => 'scheduled', 'currency' => 'USD']);
            });
        }

        // Unknown number: same answer, no text.
        $this->postJson('/api/v1/client/code', ['phone' => '555-000-0000'])->assertStatus(202);
        $this->assertSame([], $sent);

        $this->postJson('/api/v1/client/code', ['phone' => '+1 (555) 201-3344'])->assertStatus(202);
        $this->assertCount(1, $sent);
        $this->assertSame('+15552013344', $sent[0][0]);
        preg_match('/\b(\d{6})\b/', $sent[0][1], $m);

        $this->postJson('/api/v1/client/verify', ['phone' => '5552013344', 'code' => $m[1] === '000000' ? '111111' : '000000'])->assertStatus(422);
        $token = $this->postJson('/api/v1/client/verify', ['phone' => '5552013344', 'code' => $m[1]])->assertOk()->json('data.token');
        // A code works once.
        $this->postJson('/api/v1/client/verify', ['phone' => '5552013344', 'code' => $m[1]])->assertStatus(422);

        $me = $this->withToken($token)->getJson('/api/v1/client/me')->assertOk()->json('data');
        $this->assertCount(2, $me);
        $this->assertEqualsCanonicalizing(['J-Alpha', 'J-Beta'], array_map(fn ($c) => $c['jobs'][0]['number'], $me));
        $this->assertStringNotContainsString('Someone', json_encode($me));

        $this->withToken($token.'0')->getJson('/api/v1/client/me')->assertUnauthorized();
    }
}
