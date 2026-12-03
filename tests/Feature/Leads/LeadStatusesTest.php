<?php

namespace Tests\Feature\Leads;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** A business's own lead statuses, Workiz-style (Eve 12-03, EzAI 01a23c59). */
class LeadStatusesTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('A1-Group');
        $this->signedInAs($this->t['admin']);
    }

    private function lead(string $status = Lead::STATUS_NEW): Lead
    {
        return $this->inTenant($this->t['org'], fn () => Lead::create([
            'organization_id' => $this->t['org']->id, 'source' => Lead::SOURCE_WEBSITE_FORM,
            'remote_id' => uniqid(), 'status' => $status, 'received_at' => now(), 'contact_name' => uniqid('n'),
        ]));
    }

    private function row(string $key): array
    {
        return collect($this->getJson('/api/v1/leads')->assertOk()->json('data'))->firstWhere('id', $key) ?? [];
    }

    public function test_an_added_status_names_its_leads_and_works_like_its_builtin_one(): void
    {
        $lead = $this->lead();
        $this->postJson('/api/v1/settings/lists/leads.statuses/items', ['value' => ['name' => 'Estimated', 'works_like' => 'follow_up']])
            ->assertCreated()->assertJsonPath('data.key', 'Estimated');
        $this->postJson('/api/v1/settings/lists/leads.statuses/items', ['value' => ['name' => 'Estimated', 'works_like' => 'follow_up']])
            ->assertCreated()->assertJsonPath('data.key', 'Estimated (2)');

        $this->patchJson("/api/v1/leads/{$lead->id}", ['status' => 'Estimated'])->assertOk()
            ->assertJsonPath('data.status', 'follow_up')->assertJsonPath('data.status_key', 'Estimated')
            ->assertJsonPath('data.status_name', 'Estimated');

        // Renamed: the lead follows, no write to it.
        $this->patchJson('/api/v1/settings/lists/leads.statuses/items/Estimated', ['value' => ['name' => 'Quoted']])->assertOk();
        $this->assertSame('Quoted', $this->row($lead->id)['status_name']);
        $this->assertSame([$lead->id], array_column($this->getJson('/api/v1/leads?status=Estimated')->json('data'), 'id'));
        $this->assertSame([], array_column($this->getJson('/api/v1/leads?status=Estimated (2)')->json('data'), 'id'));

        $this->patchJson("/api/v1/leads/{$lead->id}", ['status' => 'Nope'])->assertUnprocessable();
        $this->assertContains('Quoted', array_column($this->getJson('/api/v1/leads')->json('meta.statuses'), 'name'));
    }

    public function test_renaming_a_builtin_status_renames_its_leads_and_booking_takes_a_lead_off_its_own_row(): void
    {
        $booked = $this->lead(Lead::STATUS_BOOKED);
        $this->patchJson('/api/v1/settings/lists/leads.statuses/items/booked', ['value' => ['name' => 'Scheduled']])->assertOk();
        $this->assertSame('Scheduled', $this->row($booked->id)['status_name']);

        $this->postJson('/api/v1/settings/lists/leads.statuses/items', ['value' => ['name' => 'Followup 2', 'works_like' => 'follow_up']]);
        $lead = $this->lead();
        $this->patchJson("/api/v1/leads/{$lead->id}", ['status' => 'Followup 2'])->assertOk();

        // Any other path that moves the built-in status (a booking, the customer writing) clears the row.
        $this->inTenant($this->t['org'], fn () => $lead->fresh()->forceFill(['status' => Lead::STATUS_NEW])->save());
        $this->assertNull($lead->fresh()->status_key);
        $this->assertSame('New', $this->row($lead->id)['status_name']);
    }

    public function test_removing_a_status_moves_its_leads_to_the_one_picked_and_works_like_must_be_builtin(): void
    {
        $this->postJson('/api/v1/settings/lists/leads.statuses/items', ['value' => ['name' => 'Estimated', 'works_like' => 'follow_up']]);
        $this->postJson('/api/v1/settings/lists/leads.statuses/items', ['value' => ['name' => 'Approved', 'works_like' => 'booked']]);
        $lead = $this->lead();
        $other = $this->lead();
        $this->patchJson("/api/v1/leads/{$lead->id}", ['status' => 'Estimated'])->assertOk();

        $this->deleteJson('/api/v1/settings/lists/leads.statuses/items/Estimated', ['move_to' => 'Approved'])->assertOk();

        $this->assertSame(['booked', 'Approved'], [$lead->fresh()->status, $lead->fresh()->status_key]);
        $this->assertSame(['new', null], [$other->fresh()->status, $other->fresh()->status_key]);

        $this->postJson('/api/v1/settings/lists/leads.statuses/items', ['value' => ['name' => 'X', 'works_like' => 'paid']])
            ->assertUnprocessable();
    }
}
