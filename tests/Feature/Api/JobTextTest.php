<?php

namespace Tests\Feature\Api;

use App\Models\AutomationEvent;
use App\Models\Customer;
use App\Models\Job;
use App\Models\PhoneConnection;
use App\Models\PhoneNumber;
use App\Support\Phone\FakeTwilioGateway;
use App\Support\Phone\TwilioGateway;
use App\Support\Settings\SettingsResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Eve 12-03 (EzAI 01a23ca6): Send Job texts the tech the org's Job text message. */
class JobTextTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_send_job_texts_the_technician_the_edited_template_with_custom_fields(): void
    {
        $twilio = new FakeTwilioGateway;
        $this->app->instance(TwilioGateway::class, $twilio);
        $t = $this->provisionTenant('Alpha');
        $jobId = $this->inTenant($t['org'], function () use ($t) {
            $c = PhoneConnection::factory()->create(['scope_type' => PhoneConnection::SCOPE_ORGANIZATION,
                'scope_id' => $t['org']->id, 'status' => PhoneConnection::STATUS_CONNECTED]);
            PhoneNumber::factory()->create(['connection_id' => $c->id, 'scope_type' => PhoneNumber::SCOPE_ORGANIZATION,
                'scope_id' => $t['org']->id])->forceFill(['sms_outbound_allowed' => true])->save();
            $t['admin']->forceFill(['phone' => '(512) 555-0142'])->save();
            app(SettingsResolver::class)->set('field.job_text_template', $t['org'],
                "New job #{{job_id}}\n{{first_name}} {{last_name}}\n{{system_type}}-{{real_wood_y/n}}\n{{pricing_}}");
            $customer = Customer::create(['owning_franchise_id' => $t['franchise']->id, 'number' => 'C-1', 'name' => 'Lena Park']);

            return Job::create(['franchise_id' => $t['franchise']->id, 'customer_id' => $customer->id, 'number' => '4821',
                'title' => 'Sweep', 'status' => 'scheduled', 'performed_by_user_id' => $t['admin']->id,
                'custom_fields' => ['System Type' => 'Masonry', 'Real Wood Y/N' => 'Y']])->getKey();
        });

        $this->signedInAs($t['admin'])->postJson("/api/v1/jobs/{$jobId}/tech-text")->assertOk();

        $sent = collect($twilio->calls)->where('method', 'sendMessage')->values();
        $this->assertCount(1, $sent);
        $this->assertSame('+15125550142', $sent[0]['args'][2]);
        // Empty {{pricing_}} line is dropped, not sent blank.
        $this->assertStringStartsWith("New job #4821\nLena Park\nMasonry-Y\n\n", $sent[0]['args'][3]);
    }

    public function test_running_late_emits_its_trigger_with_the_minutes(): void
    {
        $t = $this->provisionTenant('Alpha');
        $jobId = $this->inTenant($t['org'], fn () => Job::create(['franchise_id' => $t['franchise']->id,
            'customer_id' => Customer::create(['owning_franchise_id' => $t['franchise']->id, 'number' => 'C-1', 'name' => 'Lena Park'])->id,
            'number' => '1', 'title' => 'x', 'status' => 'scheduled'])->getKey());

        $this->signedInAs($t['admin'])->postJson("/api/v1/jobs/{$jobId}/running-late", ['minutes' => 15])->assertOk();

        $event = $this->inTenant($t['org'], fn () => AutomationEvent::query()->where('event_key', 'job.running_late')->sole());
        $this->assertSame(15, $event->payload['after']['late_value']);
    }
}
