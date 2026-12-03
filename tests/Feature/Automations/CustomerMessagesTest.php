<?php

namespace Tests\Feature\Automations;

use App\Models\AutomationEvent;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Customer messages (Eve; Jose picked B, 2026-12-03): the reminder trigger and the words a message uses. */
class CustomerMessagesTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_a_job_is_reminded_once_at_24_hours_again_at_2_and_again_after_a_reschedule(): void
    {
        $t = $this->provisionTenant('Alpha');
        $count = fn (int $lead) => $this->inTenant($t['org'], fn () => AutomationEvent::query()->where('event_key', 'job.starting_soon')
            ->where('payload->after->hours_before', $lead)->count());
        $job = $this->inTenant($t['org'], function () use ($t) {
            $customer = Customer::factory()->create(['owning_franchise_id' => $t['franchise']->id, 'name' => 'Ann Lee']);
            $tz = $t['franchise']->timezone ?: 'UTC';
            Job::factory()->create(['franchise_id' => $t['franchise']->id, 'customer_id' => $customer->id, 'status' => 'Done', 'scheduled_for' => now($tz)->addHours(20)]);

            return Job::factory()->create(['franchise_id' => $t['franchise']->id, 'customer_id' => $customer->id,
                'status' => 'Submitted', 'scheduled_for' => now($tz)->addHours(20), 'duration_minutes' => 120]);
        });

        $this->artisan('jobs:emit-starting-soon')->assertSuccessful();
        $this->artisan('jobs:emit-starting-soon')->assertSuccessful();
        $this->assertSame(1, $count(24), 'once, and never for the done job');
        $this->assertSame(0, $count(2));

        $this->travel(19)->hours();
        $this->artisan('jobs:emit-starting-soon')->assertSuccessful();
        $this->assertSame(1, $count(2), 'the 2-hour reminder');

        $this->inTenant($t['org'], fn () => $job->fresh()->update(['scheduled_for' => now($t['franchise']->timezone ?: 'UTC')->addHours(10)]));
        $this->artisan('jobs:emit-starting-soon')->assertSuccessful();
        $this->assertSame(2, $count(24), 'the new time is reminded again');

        $this->inTenant($t['org'], function () use ($job) {
            $job = $job->fresh();
            $this->assertSame('Ann', $job->first_name);
            $this->assertSame($job->scheduled_for->format('D M j'), $job->job_date);
            $this->assertStringContainsString('–', $job->arrival_window);
        });
    }

    public function test_an_invoice_reminder_reaches_the_billed_customer(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->inTenant($t['org'], function () use ($t) {
            $invoice = Invoice::create(['franchise_id' => $t['franchise']->id, 'number' => 'INV-7', 'issued_on' => '2026-11-01',
                'due_on' => '2026-11-15', 'status' => 'sent', 'currency' => 'USD', 'bill_to_type' => 'customer',
                'bill_to_name' => 'Ann Lee', 'bill_to_emails' => ['ann@example.test'], 'total_cents' => 125000]);
            $resolve = new \ReflectionMethod(\App\Support\Automations\ActionRunner::class, 'contactFromStored');
            $event = AutomationEvent::create(['organization_id' => $t['org']->id, 'event_key' => 'invoice.overdue', 'payload' => [],
                'occurred_at' => now(), 'available_at' => now()]);

            $this->assertSame('ann@example.test', $resolve->invoke(app(\App\Support\Automations\ActionRunner::class), 'customer:', $event, 'email', $invoice));
            $this->assertSame(['Ann', '$1,250.00'], [$invoice->first_name, $invoice->amount]);
        });
    }

    public function test_the_screen_saves_each_kind_of_preset_as_an_org_rule(): void
    {
        $t = $this->provisionTenant('Alpha');
        $number = $this->inTenant($t['org'], function () use ($t) {
            $c = new \App\Models\PhoneConnection(['organization_id' => $t['org']->id, 'scope_type' => \App\Models\PhoneConnection::SCOPE_COMPANY,
                'scope_id' => $t['company']->id, 'kind' => \App\Models\PhoneConnection::KIND_SUBACCOUNT,
                'account_sid' => 'AC'.str_repeat('e', 30), 'api_key_sid' => 'SK'.str_repeat('e', 30), 'status' => \App\Models\PhoneConnection::STATUS_CONNECTED]);
            $c->writeSecrets('s', 't');
            $c->save();

            return \App\Models\PhoneNumber::query()->create(['organization_id' => $t['org']->id, 'connection_id' => $c->id,
                'scope_type' => \App\Models\PhoneNumber::SCOPE_COMPANY, 'scope_id' => $t['company']->id, 'twilio_sid' => 'PN'.str_repeat('a', 32),
                'e164' => '+12035550222', 'label' => 'Main', 'after_hours' => 'voicemail', 'sms_outbound_allowed' => true]);
        });
        $as = $this->signedInAs($t['admin']);

        // Exactly what customer_messages_screen.dart sends.
        $text = $as->postJson('/api/v1/automations', ['name' => 'Customer message: Appointment reminder', 'preset' => 'appointment_reminder',
            'trigger_key' => 'job.starting_soon', 'scope_type' => null, 'scope_id' => null, 'is_active' => true, 'confirm_no_conditions' => true,
            'conditions' => ['all' => [['field' => 'hours_before', 'op' => 'eq', 'value' => 24]]], 'delay_minutes' => null,
            'actions' => [['type' => 'sms.send', 'number_id' => $number->id, 'to' => 'customer:', 'body' => 'Reminder: {{job_date}}']]]);
        $text->assertCreated()->assertJsonPath('data.preset', 'appointment_reminder')->assertJsonPath('data.scope.type', null);

        $mail = $as->postJson('/api/v1/automations', ['name' => 'Customer message: Invoice reminder', 'preset' => 'invoice_reminder',
            'trigger_key' => 'invoice.overdue', 'scope_type' => null, 'scope_id' => null, 'is_active' => true, 'confirm_no_conditions' => true,
            'conditions' => ['all' => []], 'delay_minutes' => null,
            'actions' => [['type' => 'email.send', 'to_field' => 'customer:', 'subject' => 'Invoice {{number}}', 'body' => 'Hi {{first_name}}']]]);
        $mail->assertCreated();

        $as->postJson('/api/v1/automations', ['name' => 'x', 'preset' => 'made_up', 'trigger_key' => 'job.completed',
            'actions' => [['type' => 'email.send', 'to_field' => 'customer:', 'subject' => 's', 'body' => 'b']]])->assertUnprocessable();

        $list = collect($as->getJson('/api/v1/automations')->json('data'))->pluck('preset')->filter()->sort()->values()->all();
        $this->assertSame(['appointment_reminder', 'invoice_reminder'], $list);
    }
}
