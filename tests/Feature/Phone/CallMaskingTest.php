<?php

namespace Tests\Feature\Phone;

use App\Models\Customer;
use App\Models\Job;
use App\Models\PhoneConnection;
use App\Models\PhoneNumber;
use App\Support\Phone\CallMasking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Call masking (Eve, EzAI 01a23ca9, 12-03). */
class CallMaskingTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private function setUpMasking(bool $record = false): array
    {
        $t = $this->provisionTenant();
        $tech = $this->userWithRole($t, 'Technician', ['jobs.view']);
        $this->inTenant($t['org'], fn () => $tech->forceFill(['phone' => '(305) 555-0177'])->save());

        [$line, $job] = $this->inTenant($t['org'], function () use ($t, $tech, $record) {
            $connection = PhoneConnection::factory()->create([
                'scope_type' => PhoneConnection::SCOPE_ORGANIZATION, 'scope_id' => $t['org']->id,
            ]);
            $line = PhoneNumber::factory()->create([
                'connection_id' => $connection->id, 'e164' => '+15615550100',
                'scope_type' => PhoneNumber::SCOPE_ORGANIZATION, 'scope_id' => $t['org']->id,
            ]);
            $connection->forceFill([
                'masking_number_id' => $line->id, 'masking_user_ids' => [$tech->id], 'masking_record' => $record,
            ])->save();
            $customer = Customer::create([
                'owning_franchise_id' => $t['franchise']->id, 'number' => 'C-1', 'name' => 'Pat', 'phone' => '203-555-0142',
            ]);
            $job = Job::factory()->create([
                'franchise_id' => $t['franchise']->id, 'customer_id' => $customer->id, 'performed_by_user_id' => $tech->id,
            ]);

            return [$line, $job];
        });

        return [$t, $tech, $line, $job];
    }

    public function test_a_masked_tech_keys_the_extension_and_reaches_the_customer_under_our_number(): void
    {
        [$t, , $line, $job] = $this->setUpMasking();

        $this->inTenant($t['org'], function () use ($line, $job) {
            $ext = CallMasking::extensionFor($job->fresh());
            $this->assertMatchesRegularExpression('/^\d{3}$/', $ext);

            $ask = CallMasking::inbound($line, '+13055550177', null, false, 'https://x/voice?mask=1');
            $this->assertStringContainsString('<Gather', $ask);

            $xml = CallMasking::inbound($line, '+13055550177', $ext, true, 'https://x/voice?mask=1');
            $this->assertStringContainsString('+12035550142', $xml);
            $this->assertStringContainsString('callerId="+15615550100"', $xml);
            $this->assertStringNotContainsString('record=', $xml, 'recording is off unless the account turns it on');
        });
    }

    public function test_the_customer_calling_back_reaches_the_tech(): void
    {
        [$t, , $line, $job] = $this->setUpMasking(record: true);

        $this->inTenant($t['org'], function () use ($line, $job) {
            CallMasking::extensionFor($job->fresh());
            $xml = CallMasking::inbound($line, '+12035550142', null, false, 'https://x');
            $this->assertStringContainsString('+13055550177', $xml);
            $this->assertStringContainsString('record="record-from-answer-dual"', $xml);
        });
    }

    public function test_a_line_that_is_not_the_masking_line_is_left_alone(): void
    {
        [$t, , , ] = $this->setUpMasking();

        $this->inTenant($t['org'], function () {
            $other = PhoneNumber::factory()->create(['e164' => '+15615550199']);
            $this->assertNull(CallMasking::inbound($other, '+13055550177', null, false, 'https://x'));
        });
    }

    public function test_call_client_gives_the_line_and_extension_never_the_customer_number(): void
    {
        [, $tech, , $job] = $this->setUpMasking();

        $data = $this->signedInAs($tech)->getJson('/api/v1/jobs/'.$job->id.'/masked-call')->assertOk()->json('data');
        $this->assertSame('+15615550100', $data['line']);
        $this->assertMatchesRegularExpression('/^\+15615550100,,\d{3}$/', $data['dial']);
        $this->assertStringNotContainsString('5550142', json_encode($data));
    }

    public function test_a_masked_techs_job_carries_no_customer_number(): void
    {
        [, $tech, , $job] = $this->setUpMasking();

        $body = $this->signedInAs($tech)->getJson('/api/v1/jobs/'.$job->id)->assertOk();
        $this->assertSame('+15615550100', $body->json('data.masking.line'));
        $this->assertArrayNotHasKey('phone', (array) $body->json('data.customer'));
        $this->assertStringNotContainsString('555-0142', $body->getContent());
    }

    public function test_settings_round_trip(): void
    {
        [$t, $tech, $line] = $this->setUpMasking();
        $admin = $t['admin'];

        $this->signedInAs($admin)->putJson('/api/v1/phone/masking', [
            'line_id' => $line->id, 'people' => [$tech->id], 'client_sees' => 'area', 'leads' => true, 'record' => true, 'disclaimer' => 'This call is recorded.',
        ])->assertOk();
        $data = $this->signedInAs($admin)->getJson('/api/v1/phone/masking')->assertOk()->json('data');
        $this->assertSame($line->id, $data['line_id']);
        $this->assertSame('area', $data['client_sees']);
        $this->assertTrue($data['record']);
        $this->assertSame('This call is recorded.', $data['disclaimer']);
        $this->assertTrue(collect($data['people'])->firstWhere('id', $tech->id)['masked']);
    }
}
