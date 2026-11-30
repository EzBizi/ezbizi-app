<?php

namespace Tests\Feature\Automations;

use App\Models\Automation;
use App\Models\AutomationEvent;
use App\Models\Lead;
use App\Models\PhoneConnection;
use App\Models\PhoneNumber;
use App\Support\Automations\ActionRunner;
use App\Support\Automations\AutomationEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Desk 11-30: org-wide rules texted nobody; "not booked" texted menu-only calls. */
class OrgRuleTextsTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_an_org_wide_rule_texts_from_the_records_company_number(): void
    {
        Http::fake();
        $t = $this->provisionTenant('Alpha');

        $this->inTenant($t['org'], function () use ($t) {
            $c = new PhoneConnection(['organization_id' => $t['org']->id, 'scope_type' => PhoneConnection::SCOPE_COMPANY,
                'scope_id' => $t['company']->id, 'kind' => PhoneConnection::KIND_SUBACCOUNT,
                'account_sid' => 'AC'.str_repeat('e', 30), 'api_key_sid' => 'SK'.str_repeat('e', 30), 'status' => PhoneConnection::STATUS_CONNECTED]);
            $c->writeSecrets('s', 't');
            $c->save();
            PhoneNumber::query()->create(['organization_id' => $t['org']->id, 'connection_id' => $c->id,
                'scope_type' => PhoneNumber::SCOPE_COMPANY, 'scope_id' => $t['company']->id, 'twilio_sid' => 'PN'.str_repeat('a', 32),
                'e164' => '+12035550222', 'label' => 'Main', 'after_hours' => 'voicemail', 'sms_outbound_allowed' => true]);
            $rule = Automation::create(['name' => 'Sad review', 'trigger_key' => 'lead.received', 'is_active' => false, 'created_by' => $t['admin']->id]);
            $event = new AutomationEvent(['event_key' => 'lead.received', 'payload' => ['after' => ['phone' => '+15550001111']],
                'scope_snapshot' => ['type' => 'franchise', 'id' => $t['franchise']->id, 'company_chain' => [$t['company']->id]]]);

            $r = app(ActionRunner::class)->run(['type' => 'sms.send', 'to' => '+15550001111', 'message' => 'Sorry'], $event, null, automation: $rule);

            $this->assertStringNotContainsString('Not connected', (string) ($r['detail'] ?? ''));
        });
    }

    public function test_not_booked_is_only_for_a_new_enquiry(): void
    {
        $t = $this->provisionTenant('Alpha');

        $this->inTenant($t['org'], function () use ($t) {
            $lead = fn (array $a) => new Lead($a + ['status' => Lead::STATUS_NEW, 'phone' => '+15550009999']);

            $this->assertNull(AutomationEngine::notAnEnquiry($lead(['classification' => 'BOOK'])));
            $this->assertNotNull(AutomationEngine::notAnEnquiry($lead(['classification' => 'ARCHIVE'])));
            $this->assertNotNull(AutomationEngine::notAnEnquiry($lead(['classification' => 'SUPPORT'])));
            $this->assertNotNull(AutomationEngine::notAnEnquiry($lead(['status' => Lead::STATUS_NOT_A_LEAD])));
        });
    }
}
