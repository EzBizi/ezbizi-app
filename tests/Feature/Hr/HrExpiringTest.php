<?php

namespace Tests\Feature\Hr;

use App\Models\AutomationEvent;
use App\Models\PersonCertification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Expiry reminders (UI spec 2026-12-01 §3). */
class HrExpiringTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_the_list_takes_a_window_and_a_search_and_needs_records_view(): void
    {
        $t = $this->provisionTenant('Alpha');
        $tech = $this->userWithRole($t, 'Technician', [], 'tech@alpha.test');
        $this->inTenant($t['org'], function () use ($t, $tech) {
            foreach (['CSIA' => 10, 'Forklift' => 45, 'Driver licence' => -3] as $name => $days) {
                PersonCertification::create(['organization_id' => $t['org']->id, 'user_id' => $tech->id, 'name' => $name,
                    'expires_on' => now()->addDays($days)->toDateString()]);
            }
        });

        $rows = collect($this->signedInAs($t['admin'])->getJson('/api/v1/hr/expiring?days=30')->assertOk()->json('data'));
        $this->assertEqualsCanonicalizing(['CSIA', 'Driver licence'], $rows->pluck('certification')->all());
        $this->assertSame(10, $rows->firstWhere('certification', 'CSIA')['days_left']);
        $this->assertSame('lapsed', $rows->firstWhere('certification', 'Driver licence')['state']);
        $this->assertCount(3, $this->signedInAs($t['admin'])->getJson('/api/v1/hr/expiring?days=60')->json('data'));
        $this->assertCount(1, $this->signedInAs($t['admin'])->getJson('/api/v1/hr/expiring?days=60&q=fork')->json('data'));

        $this->signedInAs($tech)->getJson('/api/v1/hr/expiring')->assertForbidden();
    }

    public function test_the_trigger_fires_once_on_each_reminder_day(): void
    {
        $t = $this->provisionTenant('Alpha');
        $tech = $this->userWithRole($t, 'Technician', [], 'tech@alpha.test');
        $this->inTenant($t['org'], fn () => PersonCertification::create(['organization_id' => $t['org']->id,
            'user_id' => $tech->id, 'name' => 'CSIA', 'expires_on' => now()->addDays(7)->toDateString()]));

        $this->artisan('ezbizi:hr-documents-expiring')->assertSuccessful();
        $this->artisan('ezbizi:hr-documents-expiring')->assertSuccessful();
        $this->travel(1)->days(); // 6 days before: not a reminder day
        $this->artisan('ezbizi:hr-documents-expiring')->assertSuccessful();

        $events = $this->inTenant($t['org'], fn () => AutomationEvent::where('event_key', 'hr.document_expiring')->get());
        $this->assertCount(1, $events);
        $this->assertSame(7, $events[0]->payload['after']['days_before']);
        $this->assertSame('CSIA', $events[0]->payload['after']['document']);
    }
}
