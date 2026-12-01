<?php

namespace Tests\Feature\Hr;

use App\Models\HrNote;
use App\Models\PayRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** HR > My Info (Jose 12-01): everybody reads their own record and keeps their emergency contacts. */
class HrMyInfoTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_anybody_reads_their_own_record_without_notes_and_with_their_own_pay(): void
    {
        $t = $this->provisionTenant('Alpha');
        $boss = $this->userWithRole($t, 'Manager', [], 'boss@alpha.test');
        $me = $this->userWithRole($t, 'Technician', [], 'me@alpha.test');
        $mine = $this->userWithRole($t, 'Helper', [], 'helper@alpha.test');
        $this->inTenant($t['org'], function () use ($t, $boss, $me, $mine) {
            $me->forceFill(['reports_to_user_id' => $boss->id])->save();
            $mine->forceFill(['reports_to_user_id' => $me->id])->save();
            HrNote::create(['organization_id' => $t['org']->id, 'user_id' => $me->id, 'author_user_id' => $t['admin']->id, 'body' => 'private']);
            PayRate::create(['organization_id' => $t['org']->id, 'user_id' => $me->id, 'basis' => 'hourly', 'amount' => 25, 'period' => PayRate::PERIODS[0], 'effective_on' => '2026-01-01']);
        });

        $data = $this->signedInAs($me)->getJson('/api/v1/hr/me')->assertOk()->json('data');
        $this->assertSame($me->id, $data['id']);
        $this->assertNull($data['notes']);
        $this->assertCount(1, $data['pay_rates']);
        $this->assertSame($boss->id, $data['manager']['id']);
        $this->assertSame([['id' => $mine->id, 'name' => $mine->name]], $data['direct_reports']);
        $this->assertTrue($data['can_edit']['emergency_contacts']);
        // PATCH hr/me is me/profile under My Info's name.
        $this->signedInAs($me)->patchJson('/api/v1/hr/me', ['phone' => '5550111'])->assertOk();
        $this->assertSame('5550111', $this->inTenant($t['org'], fn () => \App\Models\User::find($me->id)->phone));

        // Without HR grants somebody else's record stays shut.
        $this->signedInAs($me)->getJson("/api/v1/hr/people/{$boss->id}")->assertForbidden();
    }

    public function test_emergency_contacts_are_kept_by_the_person_themselves(): void
    {
        $t = $this->provisionTenant('Alpha');
        $me = $this->userWithRole($t, 'Technician', [], 'me@alpha.test');
        $other = $this->userWithRole($t, 'Helper', [], 'other@alpha.test');

        $id = $this->signedInAs($me)->postJson('/api/v1/hr/me/emergency-contacts', ['name' => 'Ana', 'phone' => '5550100', 'relationship' => 'Sister'])
            ->assertCreated()->json('data.id');
        $this->signedInAs($me)->patchJson("/api/v1/hr/me/emergency-contacts/{$id}", ['name' => 'Ana R'])->assertOk();
        $this->signedInAs($other)->deleteJson("/api/v1/hr/me/emergency-contacts/{$id}")->assertNotFound();
        $this->signedInAs($me)->deleteJson("/api/v1/hr/me/emergency-contacts/{$id}")->assertOk();
    }
}
