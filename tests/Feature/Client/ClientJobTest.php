<?php

namespace Tests\Feature\Client;

use App\Models\Customer;
use App\Models\Job;
use App\Support\Memberships\CustomerLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class ClientJobTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_the_texted_link_opens_that_job_only_and_a_forged_or_other_one_is_404(): void
    {
        $t = $this->provisionTenant('Alpha');
        [$token, $other] = $this->inTenant($t['org'], function () use ($t) {
            $c = Customer::create(['owning_franchise_id' => $t['franchise']->id, 'number' => 'C-1', 'name' => 'Marta Quill', 'phone' => '5552013344']);
            $d = Customer::create(['owning_franchise_id' => $t['franchise']->id, 'number' => 'C-2', 'name' => 'Other', 'phone' => '5552019999']);
            $job = Job::create(['franchise_id' => $t['franchise']->id, 'customer_id' => $c->id, 'number' => 'J-7', 'title' => 'Sweep', 'status' => 'scheduled', 'currency' => 'USD']);

            // A token for customer D naming C's job must not open it.
            return [CustomerLinks::jobToken($c, $job), CustomerLinks::jobToken($d, $job)];
        });

        $this->getJson('/api/v1/client/job/'.rawurlencode($token))->assertOk()
            ->assertJsonPath('data.number', 'J-7')->assertJsonMissingPath('data.phone');
        $this->getJson('/api/v1/client/job/'.rawurlencode($other))->assertNotFound();
        $this->getJson('/api/v1/client/job/'.rawurlencode($token.'x'))->assertNotFound();
        $this->getJson('/api/v1/client/job/'.rawurlencode(explode('.', $token)[0]))->assertNotFound();
    }

    public function test_the_client_host_serves_the_app_without_the_word_ezbizi(): void
    {
        $html = $this->get('http://client.ezbizi.com/j/abc')->assertOk()->getContent();
        $this->assertStringContainsString('/api/v1/client', $html);
        $this->assertStringNotContainsStringIgnoringCase('ezbizi', preg_replace('/ezclient[-\w]*|EZCLIENT/i', '', $html));
    }
}
