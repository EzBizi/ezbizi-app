<?php

namespace Tests\Feature\Automations;

use App\Models\AutomationEvent;
use App\Models\Complaint;
use App\Models\Customer;
use App\Models\Job;
use App\Models\Lead;
use App\Support\Automations\ActionRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Jose, 2026-12-01: a complaint tags its job "Complaint" in EzBizi and Workiz. */
class ComplaintTagJobTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_a_call_complaint_tags_its_leads_job_once_and_records_when_no_job(): void
    {
        $t = $this->provisionTenant('Alpha');
        $this->inTenant($t['org'], function () use ($t) {
            $customer = Customer::factory()->create(['owning_franchise_id' => $t['franchise']->id]);
            $job = Job::factory()->create(['franchise_id' => $t['franchise']->id, 'customer_id' => $customer->id, 'tags' => ['VIP']]);
            $lead = fn (?string $jobId) => Lead::create(['organization_id' => $t['org']->id, 'source' => Lead::SOURCE_LOCAL_SERVICES,
                'remote_id' => uniqid(), 'contact_name' => 'Pat', 'lead_type' => 'PHONE_CALL', 'status' => Lead::STATUS_NEW,
                'received_at' => now(), 'phone' => '+15085550101', 'franchise_id' => $t['franchise']->id, 'job_id' => $jobId]);
            $complaint = fn (Lead $l) => Complaint::query()->create(['organization_id' => $t['org']->id, 'franchise_id' => $t['franchise']->id,
                'kind' => 'call_complaint', 'source_type' => 'lead', 'source_id' => $l->id, 'status' => 'new', 'raised_at' => now()]);
            $event = AutomationEvent::create(['organization_id' => $t['org']->id, 'event_key' => 'complaint.opened', 'payload' => [],
                'occurred_at' => now(), 'available_at' => now()]);
            $run = fn (Complaint $c) => app(ActionRunner::class)->run(['type' => 'complaint.tag_job', 'tag' => 'Complaint'], $event, $c);

            $c = $complaint($lead($job->id));
            $done = $run($c);
            $this->assertTrue($done['ok'], $done['detail']);
            $this->assertSame(['VIP', 'Complaint'], $job->fresh()->tags, 'added, VIP kept');

            $again = $run($c);
            $this->assertTrue($again['skipped'] ?? false, 'already tagged');
            $this->assertSame(['VIP', 'Complaint'], $job->fresh()->tags);

            $orphan = $complaint($lead(null));
            $none = $run($orphan);
            $this->assertTrue($none['skipped'] ?? false);
            $this->assertSame(1, $orphan->notes()->where('body', 'like', 'No job is linked%')->count());
            $run($orphan);
            $this->assertSame(1, $orphan->notes()->count(), 'the note is written once');
        });
    }
}
