<?php

namespace Tests\Feature\CustomerExperience;

use App\Models\AutomationEvent;
use App\Models\Complaint;
use App\Models\Franchise;
use App\Models\Lead;
use App\Models\Review;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * Customer Experience › Complaints (Jose, 2026-10-20): bad reviews, Bad
 * Ratings and complaint calls in one list, worked to Solved.
 */
class ComplaintsTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private array $t;

    private Franchise $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('A1-Group');
        $this->other = $this->inTenant($this->t['org'], fn () => Franchise::create(['organization_id' => $this->t['org']->id,
            'company_id' => $this->t['franchise']->company_id, 'name' => 'Other', 'is_active' => true]));
    }

    private function event(string $key, $subject, array $after = []): void
    {
        $this->inTenant($this->t['org'], fn () => AutomationEvent::create(['organization_id' => $this->t['org']->id,
            'event_key' => $key, 'subject_type' => $subject::class, 'subject_id' => $subject->id,
            'payload' => ['after' => $after], 'occurred_at' => now()->subMinute(), 'available_at' => now()]));
    }

    private function review(int $stars, ?string $franchise = null, array $more = []): Review
    {
        return $this->inTenant($this->t['org'], fn () => Review::create(['organization_id' => $this->t['org']->id,
            'franchise_id' => $franchise ?? $this->t['franchise']->id,
            'remote_name' => 'accounts/1/locations/1/reviews/'.bin2hex(random_bytes(4)), 'location_name' => 'accounts/1/locations/1',
            'reviewer_name' => 'Dana Whitfield', 'rating' => $stars, 'comment' => 'Soot on the carpet.', 'reviewed_at' => now(), ...$more]));
    }

    private function lead(?string $type, string $name): Lead
    {
        return $this->inTenant($this->t['org'], fn () => Lead::create(['organization_id' => $this->t['org']->id,
            'company_id' => $this->t['company']->id, 'franchise_id' => $this->t['franchise']->id, 'source' => 'website_form',
            'remote_id' => bin2hex(random_bytes(4)), 'status' => 'NEW', 'received_at' => now(),
            'lead_type' => $type, 'contact_name' => $name, 'summary' => "{$name} is unhappy."]));
    }

    private function intake(): void
    {
        $this->artisan('ezbizi:complaints-intake')->assertSuccessful();
    }

    public function test_bad_reviews_bad_ratings_and_complaint_calls_open_once_each(): void
    {
        $bad = $this->review(2);
        $good = $this->review(5);
        $rating = $this->lead('BAD_RATING', 'Sam');
        $enquiry = $this->lead(null, 'Pat');
        $caller = $this->lead(null, 'Lee');
        $this->event('review.received', $bad);
        $this->event('review.received', $good);
        $this->event('lead.received', $rating);
        $this->event('lead.received', $enquiry);
        $this->event('lead.call_complaint', $caller, ['summary' => 'Wants a manager.']);

        $this->intake();
        $this->intake(); // the cursor moved on; and the same source never opens twice

        $this->assertEqualsCanonicalizing(['bad_review', 'bad_rating', 'call_complaint'],
            Complaint::withoutGlobalScopes()->pluck('kind')->all());
        $this->assertSame(3, AutomationEvent::withoutGlobalScopes()->where('event_key', 'complaint.opened')->count());
    }

    /** A profile's first import raises nothing, so the backfill reads reviews too, and tells no rule. */
    public function test_the_backfill_reads_old_bad_reviews_and_raises_nothing(): void
    {
        $this->review(1, null, ['reviewed_at' => now()->subDays(20)]);
        $this->review(4, null, ['reviewed_at' => now()->subDays(20)]);

        $this->artisan('ezbizi:complaints-intake', ['--since' => now()->subDays(90)->toDateString()])->assertSuccessful();

        $this->assertSame(1, Complaint::withoutGlobalScopes()->count());
        $this->assertSame(0, AutomationEvent::withoutGlobalScopes()->where('event_key', 'complaint.opened')->count());
    }

    public function test_the_list_counts_filters_and_searches_and_names_the_people(): void
    {
        $this->event('review.received', $this->review(1));
        $this->event('lead.received', $this->lead('BAD_RATING', 'Sam Rivers'));
        $this->intake();
        $solved = Complaint::withoutGlobalScopes()->where('kind', 'bad_rating')->first();
        $this->inTenant($this->t['org'], fn () => $solved->forceFill(['status' => 'solved'])->save());

        $as = $this->signedInAs($this->t['admin']);
        $open = $as->getJson('/api/v1/complaints')->assertOk()->json();
        $this->assertSame(['bad_review'], array_column($open['data'], 'kind'), 'Open by default');
        $this->assertSame('Dana Whitfield', $open['data'][0]['title'], 'read from the review, not copied');
        $this->assertSame(['new' => 1, 'in_progress' => 0, 'solved' => 1, 'not_solvable' => 0, 'open' => 1, 'all' => 2], $open['meta']['counts']);
        $this->assertNotEmpty($open['meta']['people']);

        $this->assertSame(['Sam Rivers'], array_column($as->getJson('/api/v1/complaints?status=all&q=rivers')->json('data'), 'title'));
        $this->assertSame(['bad_rating'], array_column($as->getJson('/api/v1/complaints?status=all&kind=bad_rating')->json('data'), 'kind'));
    }

    public function test_working_one_moves_its_status_owner_and_notes_and_tells_rules(): void
    {
        $this->event('review.received', $this->review(1));
        $this->intake();
        $id = Complaint::withoutGlobalScopes()->value('id');
        $as = $this->signedInAs($this->t['admin']);

        $as->patchJson("/api/v1/complaints/{$id}", ['status' => 'in_progress', 'owner_user_id' => $this->t['admin']->id])->assertOk()
            ->assertJsonPath('data.owner.id', $this->t['admin']->id);
        $as->postJson("/api/v1/complaints/{$id}/notes", ['text' => 'Called, booked a re-clean.'])->assertOk()
            ->assertJsonPath('data.notes.0.text', 'Called, booked a re-clean.');
        $done = $as->patchJson("/api/v1/complaints/{$id}", ['status' => 'solved'])->assertOk()->json('data');
        $this->assertNotNull($done['solved_at']);
        $as->patchJson("/api/v1/complaints/{$id}", ['status' => 'closed'])->assertUnprocessable();

        $this->assertSame([['new', 'in_progress'], ['in_progress', 'solved']],
            AutomationEvent::withoutGlobalScopes()->where('event_key', 'complaint.status_changed')->orderBy('occurred_at')->get()
                ->map(fn ($e) => [$e->payload['before']['status'], $e->payload['after']['status']])->all());
    }

    public function test_the_ticks_and_the_branch_are_respected(): void
    {
        $this->event('review.received', $this->review(1));
        $this->event('review.received', $this->review(2, $this->other->id));
        $this->intake();
        $theirs = Complaint::withoutGlobalScopes()->where('franchise_id', $this->other->id)->value('id');

        $this->signedInAs($this->userWithRole($this->t, 'Nobody', ['customers.view']))->getJson('/api/v1/complaints')->assertForbidden();

        $viewer = $this->userWithRole($this->t, 'Viewer', ['customer_experience.complaints.view'], null, $this->t['franchise']);
        $list = $this->signedInAs($viewer)->getJson('/api/v1/complaints');
        $this->assertCount(1, $list->assertOk()->json('data'), 'its own branch only');
        $this->signedInAs($viewer)->getJson("/api/v1/complaints/{$theirs}")->assertNotFound();
        $mine = Complaint::withoutGlobalScopes()->where('franchise_id', $this->t['franchise']->id)->value('id');
        $this->signedInAs($viewer)->patchJson("/api/v1/complaints/{$mine}", ['status' => 'solved'])->assertForbidden();
        $this->assertSame([], $this->signedInAs($viewer)->getJson('/api/v1/complaints')->json('meta.people'));
    }

    /** Desk, 2026-10-20: a nameless caller is not "removed"; only a gone source is. */
    /** Automations 12-01: the "Complaint" job tag needs the job; a call finds it by the customer's phone, a review by its customer. */
    public function test_a_complaint_finds_the_customers_latest_job_before_it(): void
    {
        [$customer, $recent] = $this->inTenant($this->t['org'], function () {
            $c = \App\Models\Customer::create(['owning_franchise_id' => $this->t['franchise']->id, 'number' => 'C-9', 'name' => 'Dana', 'phone' => '(414) 555-0101']);
            $job = fn (string $n, $at) => \App\Models\Job::create(['franchise_id' => $this->t['franchise']->id, 'customer_id' => $c->id,
                'number' => $n, 'title' => 'Sweep', 'status' => 'done', 'currency' => 'USD', 'scheduled_for' => $at]);
            $job('J-old', now()->subDays(200));
            $recent = $job('J-recent', now()->subDays(5));
            $job('J-later', now()->addDays(20));

            return [$c, $recent];
        });
        $caller = $this->inTenant($this->t['org'], fn () => Lead::create(['organization_id' => $this->t['org']->id,
            'company_id' => $this->t['company']->id, 'franchise_id' => $this->t['franchise']->id, 'source' => 'phone',
            'remote_id' => 'call-9', 'status' => 'NEW', 'received_at' => now(), 'phone' => '+14145550101']));
        $review = $this->review(1, null, ['customer_id' => $customer->id]);
        $this->event('lead.call_complaint', $caller);
        $this->event('review.received', $review);

        $this->intake();

        $lead = Lead::withoutGlobalScopes()->find($caller->id);
        $this->assertSame([$recent->id, 'complaint'], [$lead->job_id, $lead->job_matched_by]);
        $this->assertSame($recent->id, Review::withoutGlobalScopes()->find($review->id)->job_id);
    }

    /** Desk 12-01: the inferred job says so; staff change or unlink it and the Complaint tag moves with it. */
    public function test_an_inferred_job_is_shown_as_auto_and_relinking_moves_the_tag(): void
    {
        [$a, $b] = $this->inTenant($this->t['org'], function () {
            $c = \App\Models\Customer::create(['owning_franchise_id' => $this->t['franchise']->id, 'number' => 'C-8', 'name' => 'Dana', 'phone' => '4145550102']);
            $job = fn (string $n) => \App\Models\Job::create(['franchise_id' => $this->t['franchise']->id, 'customer_id' => $c->id,
                'number' => $n, 'title' => 'Sweep', 'status' => 'done', 'currency' => 'USD', 'scheduled_for' => now()->subDays(3)]);

            return [$job('J-A'), $job('J-B')];
        });
        $caller = $this->inTenant($this->t['org'], fn () => Lead::create(['organization_id' => $this->t['org']->id,
            'company_id' => $this->t['company']->id, 'franchise_id' => $this->t['franchise']->id, 'source' => 'phone',
            'remote_id' => 'call-8', 'status' => 'NEW', 'received_at' => now(), 'phone' => '+14145550102']));
        $this->event('lead.call_complaint', $caller);
        $this->intake();
        $linked = Lead::withoutGlobalScopes()->find($caller->id)->job_id;
        $other = $linked === $a->id ? $b : $a;
        $this->inTenant($this->t['org'], fn () => \App\Models\Job::query()->find($linked)->forceFill(['tags' => ['Complaint']])->save());
        $id = $this->inTenant($this->t['org'], fn () => \App\Models\Complaint::query()->value('id'));

        $this->signedInAs($this->t['admin'])->getJson("/api/v1/complaints/{$id}")->assertOk()->assertJsonPath('data.job.inferred', true);
        $this->patchJson("/api/v1/complaints/{$id}", ['job_id' => $other->id])->assertOk()
            ->assertJsonPath('data.job.id', $other->id)->assertJsonPath('data.job.inferred', false);

        $tags = fn (string $j) => (array) $this->inTenant($this->t['org'], fn () => \App\Models\Job::query()->find($j)->tags);
        $this->assertSame([], $tags($linked));
        $this->assertSame(['Complaint'], $tags($other->id));

        $this->patchJson("/api/v1/complaints/{$id}", ['job_id' => null])->assertOk()->assertJsonPath('data.job', null);
        $this->assertSame([], $tags($other->id));
    }

    public function test_a_nameless_caller_carries_the_number_and_only_a_gone_source_is_missing(): void
    {
        $caller = $this->inTenant($this->t['org'], fn () => Lead::create(['organization_id' => $this->t['org']->id,
            'company_id' => $this->t['company']->id, 'franchise_id' => $this->t['franchise']->id, 'source' => 'phone',
            'remote_id' => 'call-1', 'status' => 'NEW', 'received_at' => now(), 'phone' => '+14145550101']));
        $this->event('lead.call_complaint', $caller);
        $review = $this->review(1);
        $this->event('review.received', $review);
        $this->intake();
        $this->inTenant($this->t['org'], fn () => $review->delete());

        $rows = collect($this->signedInAs($this->t['admin'])->getJson('/api/v1/complaints?status=all')->assertOk()->json('data'))->keyBy('kind');

        $this->assertNull($rows['call_complaint']['title']);
        $this->assertSame('+14145550101', $rows['call_complaint']['phone']);
        $this->assertFalse($rows['call_complaint']['source_missing']);
        $this->assertTrue($rows['bad_review']['source_missing']);
    }

    /** UI audit 2026-11-04: the queue showed each lead's first call (the booking), so it read as bookings. */
    public function test_a_complaint_call_shows_what_was_said_on_that_call_not_the_booking(): void
    {
        $caller = $this->inTenant($this->t['org'], fn () => Lead::create(['organization_id' => $this->t['org']->id,
            'company_id' => $this->t['company']->id, 'franchise_id' => $this->t['franchise']->id, 'source' => 'phone',
            'remote_id' => 'call-9', 'status' => 'NEW', 'received_at' => now(), 'phone' => '+14145550102',
            'summary' => 'Dana booked a chimney sweep for Tuesday.']));
        $this->event('lead.call_complaint', $caller, ['summary' => 'Dana says nobody showed for Tuesday.']);
        $this->intake();

        $this->signedInAs($this->t['admin'])->getJson('/api/v1/complaints?status=all')->assertOk()
            ->assertJsonPath('data.0.summary', 'Dana says nobody showed for Tuesday.');
    }

    /** Shoval 2026-11-20: a review from a client is "client", from a stranger "not_client" with a Google report ready. */
    public function test_reviews_are_triaged_client_or_not_and_strangers_carry_the_google_report(): void
    {
        $this->inTenant($this->t['org'], fn () => \App\Models\Customer::create(['owning_franchise_id' => $this->t['franchise']->id,
            'number' => 'C-1', 'name' => 'Dana Whitfield']));
        $client = $this->review(1);
        $stranger = $this->review(2, null, ['reviewer_name' => 'Pat Nobody', 'comment' => 'Never again.']);
        $this->event('review.received', $client);
        $this->event('review.received', $stranger);
        $this->intake();

        $rows = collect($this->signedInAs($this->t['admin'])->getJson('/api/v1/complaints?status=all')->assertOk()->json('data'))->keyBy('title');
        $this->assertSame('client', $rows['Dana Whitfield']['client_status']);
        $this->assertNull($rows['Dana Whitfield']['google_report']);
        $this->assertSame('not_client', $rows['Pat Nobody']['client_status']);
        $this->assertStringContainsString('support.google.com/business/workflow', $rows['Pat Nobody']['google_report']['url']);
        $opened = AutomationEvent::withoutGlobalScopes()->where('event_key', 'complaint.opened')->get()->pluck('payload.after.client_status')->sort()->values()->all();
        $this->assertSame(['client', 'not_client'], $opened);
        $titles = AutomationEvent::withoutGlobalScopes()->where('event_key', 'complaint.opened')->get()->pluck('payload.after.title')->all();
        $this->assertContains('Google review: Dana Whitfield · 1★', $titles, 'rules show who complained');
    }

    /** BBB / Attorney General mail opens a Priority complaint due in 24 h; ordinary mail opens nothing. */
    public function test_bbb_and_attorney_general_mail_open_priority_complaints(): void
    {
        $mailbox = $this->inTenant($this->t['org'], fn () => tap(new \App\Models\Mailbox, fn ($m) => $m->forceFill([
            'organization_id' => $this->t['org']->id, 'address' => 'office@example.test', 'display_name' => 'Office', 'provider' => 'imap',
            'scope_type' => 'organization', 'scope_id' => $this->t['org']->id])->save()));
        $this->event('email.received', $mailbox, ['from' => 'complaints@bbb.org', 'from_domain' => 'bbb.org', 'subject' => 'BBB Complaint #123']);
        $this->event('email.received', $mailbox, ['from' => 'x@ag.ny.gov', 'from_domain' => 'ag.ny.gov', 'subject' => 'Consumer Complaint from the Attorney General']);
        $this->event('email.received', $mailbox, ['from' => 'bob@gmail.com', 'from_domain' => 'gmail.com', 'subject' => 'Quote please']);
        $this->intake();

        $rows = Complaint::withoutGlobalScopes()->orderBy('kind')->get();
        $this->assertSame(['attorney_general', 'bbb'], $rows->pluck('kind')->all());
        $this->assertTrue($rows->every(fn ($c) => $c->priority && $c->due_at !== null));
        $this->assertSame('BBB Complaint #123', $rows->firstWhere('kind', 'bbb')->title);
    }

    /** A lawsuit entered by hand is Priority; the alerts step halfway, due and last call, once each. */
    public function test_a_hand_entered_lawsuit_is_priority_and_alerts_escalate_once_per_step(): void
    {
        $this->signedInAs($this->t['admin'])->postJson('/api/v1/complaints', ['kind' => 'lawsuit', 'title' => 'Served papers',
            'franchise_id' => $this->t['franchise']->id])->assertCreated()->assertJsonPath('data.priority', true);
        $c = Complaint::withoutGlobalScopes()->firstOrFail();

        $this->travel(13)->hours();
        $this->artisan('ezbizi:complaint-due-alerts')->assertSuccessful();
        $this->artisan('ezbizi:complaint-due-alerts')->assertSuccessful();
        $this->travel(28)->hours();
        $this->artisan('ezbizi:complaint-due-alerts')->assertSuccessful();

        $steps = AutomationEvent::withoutGlobalScopes()->where('event_key', 'complaint.due_alert')->get()->pluck('payload.after.step')->all();
        $this->assertSame([1, 3], $steps, 'halfway once; at 41 h straight to last call');
        $this->assertSame(3, $c->fresh()->alerted_level);
    }

    public function test_the_list_carries_every_open_priority_complaint_whatever_status_is_shown(): void
    {
        $admin = $this->signedInAs($this->t['admin']);
        $admin->postJson('/api/v1/complaints', ['kind' => 'bbb', 'title' => 'BBB #1182'])->assertCreated();
        $admin->postJson('/api/v1/complaints', ['kind' => 'other', 'title' => 'Yelp: rude'])->assertCreated();
        $done = $admin->postJson('/api/v1/complaints', ['kind' => 'lawsuit', 'title' => 'Settled'])->assertCreated()->json('data.id');
        $admin->patchJson("/api/v1/complaints/{$done}", ['status' => 'solved'])->assertOk();

        // Design 202's strip: open and priority only, on the Solved list too.
        $due = $admin->getJson('/api/v1/complaints?status=solved')->assertOk()->json('meta.due');
        $this->assertSame(['BBB #1182'], array_column($due, 'title'));
        $this->assertNotNull($due[0]['due_at']);
    }
}
