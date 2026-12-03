<?php

namespace Tests\Feature\Phone;

use App\Models\PhoneConnection;
use App\Models\PhoneDeviceRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Multi-app coexistence (12-03): EzBizi + EzCall on one phone ring once; sign-out stops ringing. */
class PhoneOnePhoneOneRingTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_ezcall_on_a_platform_takes_the_ring_from_ezbizi_on_that_platform(): void
    {
        $t = $this->provisionTenant();
        $user = $this->userWithRole($t, 'Desk', ['phone.view']);

        $live = $this->inTenant($t['org'], function () use ($t, $user) {
            $c = PhoneConnection::factory()->create(['scope_type' => PhoneConnection::SCOPE_ORGANIZATION, 'scope_id' => $t['org']->id]);
            foreach ([['dev-ezbizi', 'ios', 'ezbizi'], ['dev-ezcall', 'ios', 'ezcall'], ['dev-desk', null, 'ezbizi']] as [$id, $platform, $app]) {
                PhoneDeviceRegistration::query()->create([
                    'organization_id' => $t['org']->id, 'connection_id' => $c->id, 'user_id' => $user->id,
                    'device_id' => $id, 'platform' => $platform, 'app' => $app, 'last_seen_at' => now(),
                ]);
            }

            return PhoneDeviceRegistration::liveFor($c->id, [$user->id])->pluck('device_id')->sort()->values()->all();
        });

        // The iPhone rings through EzCall only; the desk browser still rings.
        $this->assertSame(['dev-desk', 'dev-ezcall'], $live);
    }

    public function test_signing_out_withdraws_this_devices_registration(): void
    {
        $t = $this->provisionTenant();
        $user = $this->userWithRole($t, 'Desk', ['phone.view']);
        $this->inTenant($t['org'], function () use ($t, $user) {
            $c = PhoneConnection::factory()->create(['scope_type' => PhoneConnection::SCOPE_ORGANIZATION, 'scope_id' => $t['org']->id]);
            foreach (['dev-phone', 'dev-other'] as $id) {
                PhoneDeviceRegistration::query()->create([
                    'organization_id' => $t['org']->id, 'connection_id' => $c->id, 'user_id' => $user->id,
                    'device_id' => $id, 'platform' => 'ios', 'last_seen_at' => now(),
                ]);
            }
        });

        $this->signedInAs($user)->deleteJson('/api/v1/phone/registrations/dev-phone')->assertOk();

        $left = $this->inTenant($t['org'], fn () => PhoneDeviceRegistration::query()->pluck('device_id')->all());
        $this->assertSame(['dev-other'], $left);
    }

    public function test_a_deactivated_person_is_never_rung(): void
    {
        $t = $this->provisionTenant();
        $user = $this->userWithRole($t, 'Desk', ['phone.view']);

        $batches = $this->inTenant($t['org'], function () use ($t, $user) {
            $c = PhoneConnection::factory()->create(['scope_type' => PhoneConnection::SCOPE_ORGANIZATION, 'scope_id' => $t['org']->id]);
            \App\Models\PhonePresence::query()->create(['connection_id' => $c->id, 'user_id' => $user->id, 'state' => \App\Models\PhonePresence::STATE_REGISTERED]);
            $group = \App\Models\PhoneRingGroup::query()->create([
                'connection_id' => $c->id, 'name' => 'Desk', 'mode' => 'simultaneous', 'timeout_seconds' => 30,
                'member_user_ids' => [$user->id], 'member_role_ids' => [], 'overflow' => 'voicemail',
            ]);
            $user->forceFill(['is_active' => false])->save();

            return \App\Support\Phone\DialPlan::batches($group, $c);
        });

        $this->assertSame([], $batches);
    }
}
