<?php

namespace Tests\Feature\Hr;

use App\Models\AuditEvent;
use App\Models\EmergencyContact;
use App\Models\HrChangeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Self-service change requests and the approvals inbox (UI spec 2026-12-01 §6-§7). */
class HrChangeRequestsTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_the_manager_approves_and_the_value_lands_on_the_record(): void
    {
        $t = $this->provisionTenant('Alpha');
        $boss = $this->userWithRole($t, 'Manager', [], 'boss@alpha.test');
        $me = $this->userWithRole($t, 'Technician', [], 'me@alpha.test');
        $stranger = $this->userWithRole($t, 'Helper', [], 'helper@alpha.test');
        $this->inTenant($t['org'], fn () => $me->forceFill(['reports_to_user_id' => $boss->id])->save());

        $this->signedInAs($me)->postJson('/api/v1/me/hr-changes', ['kind' => 'legal_name', 'value' => ['first_name' => 'Ana']])
            ->assertUnprocessable();
        $id = $this->signedInAs($me)->postJson('/api/v1/me/hr-changes', [
            'kind' => 'legal_name', 'value' => ['first_name' => 'Ana', 'last_name' => 'Reyes'],
        ])->assertCreated()->assertJsonPath('data.approver.id', $boss->id)->json('data.id');
        $contact = $this->signedInAs($me)->postJson('/api/v1/me/hr-changes', [
            'kind' => 'emergency_contact', 'value' => ['name' => 'Luis', 'phone' => '5550100'],
        ])->assertCreated()->json('data.id');

        // Somebody who is neither their manager nor HR sees nothing and decides nothing.
        $this->assertSame([], $this->signedInAs($stranger)->getJson('/api/v1/hr/approvals/mine')->assertOk()->json('data'));
        $this->signedInAs($stranger)->postJson("/api/v1/hr/approvals/{$id}/approve")->assertForbidden();
        // Nobody decides their own.
        $this->signedInAs($me)->postJson("/api/v1/hr/approvals/{$id}/approve")->assertForbidden();

        $inbox = $this->signedInAs($boss)->getJson('/api/v1/hr/approvals/mine?q=name')->assertOk()->json('data');
        $this->assertCount(1, $inbox);
        $this->assertSame($me->first_name, $inbox[0]['current']['first_name']);

        $this->signedInAs($boss)->postJson("/api/v1/hr/approvals/{$id}/approve")->assertOk();
        $this->signedInAs($boss)->postJson("/api/v1/hr/approvals/{$id}/approve")->assertForbidden(); // only while waiting
        $this->signedInAs($boss)->postJson("/api/v1/hr/approvals/{$contact}/deny", ['reason' => 'Wrong number'])->assertOk();

        $this->inTenant($t['org'], function () use ($me) {
            $this->assertSame('Ana Reyes', User::find($me->id)->name);
            $this->assertSame(0, EmergencyContact::where('user_id', $me->id)->count(), 'A refused contact is not written.');
            $this->assertSame(1, AuditEvent::where('action', 'hr.change_approved')->count());
        });
        $mine = collect($this->signedInAs($me)->getJson('/api/v1/me/hr-changes')->json('data'))->keyBy('kind');
        $this->assertSame('approved', $mine['legal_name']['status']);
        $this->assertSame('Wrong number', $mine['emergency_contact']['deny_reason']);
    }

    public function test_without_a_manager_hr_decides_and_bank_numbers_stay_masked(): void
    {
        $t = $this->provisionTenant('Alpha');
        $me = $this->userWithRole($t, 'Technician', [], 'me@alpha.test');
        $this->signedInAs($me)->postJson('/api/v1/me/hr-changes', [
            'kind' => 'bank_account', 'value' => ['routing' => '021000021', 'account' => '123456789'],
        ])->assertCreated()->assertJsonPath('data.approver', null);

        $row = $this->signedInAs($t['admin'])->getJson('/api/v1/hr/approvals/mine')->assertOk()->json('data.0');
        $this->assertSame("\u{2022}\u{2022}\u{2022}\u{2022}6789", $row['value']['account']);
        $this->assertStringNotContainsString('123456789', (string) $this->inTenant($t['org'],
            fn () => HrChangeRequest::query()->toBase()->value('value')), 'Stored encrypted.');
    }
}
