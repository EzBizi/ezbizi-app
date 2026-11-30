<?php

namespace Tests\Feature\Automations;

use App\Jobs\DeliverAutomationEvent;
use App\Models\AutomationEvent;
use App\Support\Automations\EventEmitter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Jose 11-30: "it should be instant" - a rule ran 74 s after its event. */
class InstantDeliveryTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_an_event_is_queued_on_commit_and_the_sweep_skips_it(): void
    {
        $t = $this->provisionTenant('Alpha');
        Queue::fake();
        config(['queue.automations_instant' => true]);

        $event = $this->inTenant($t['org'], fn () => DB::transaction(function () {
            $e = app(EventEmitter::class)->emit('lead.received');
            Queue::assertNothingPushed();   // not inside the transaction

            return $e;
        }));

        Queue::assertPushed(DeliverAutomationEvent::class, 1);
        $this->assertNotNull(AutomationEvent::withoutGlobalScopes()->find($event->id)->queued_at);

        $this->artisan('ezbizi:dispatch-automation-events')->assertSuccessful();
        Queue::assertPushed(DeliverAutomationEvent::class, 1);   // the sweep did not queue it again
    }

    public function test_switched_off_it_only_writes_the_outbox_row(): void
    {
        $t = $this->provisionTenant('Alpha');
        Queue::fake();
        config(['queue.automations_instant' => false]);

        $this->inTenant($t['org'], fn () => app(EventEmitter::class)->emit('lead.received'));

        Queue::assertNothingPushed();
    }

    public function test_a_delayed_event_waits_for_the_sweep(): void
    {
        $t = $this->provisionTenant('Alpha');
        Queue::fake();
        config(['queue.automations_instant' => true]);

        $this->inTenant($t['org'], fn () => app(EventEmitter::class)->emit('lead.received', availableAt: now()->addHour()));

        Queue::assertNothingPushed();
    }
}
