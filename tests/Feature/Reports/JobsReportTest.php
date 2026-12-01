<?php

namespace Tests\Feature\Reports;

use App\Http\Controllers\Api\JobsReportController;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Franchise;
use App\Models\Job;
use App\Models\Lead;
use App\Models\WorkizJob;
use App\Support\Workiz\WorkizClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Reports › Jobs (Jose, 2026-11-11): every job created, by source, number dialed and area, with both ids. */
class JobsReportTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_every_created_job_with_both_ids_the_number_dialed_and_server_side_filters(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $this->inTenant($t['org'], function () use ($f) {
            $ezbizi = Job::factory()->create(['franchise_id' => $f->id, 'customer_id' => Customer::factory()->create(['owning_franchise_id' => $f->id])->id]);
            $job = fn (string $ref, string $source, string $area, string $booked, float $total, array $more = []) => WorkizJob::query()->create([
                'franchise_id' => $f->id, 'remote_id' => $ref, 'serial_id' => '6000'.substr($ref, -2), 'job_source' => $source, 'service_area' => $area,
                'status' => 'Submitted', 'booked_at' => $booked, 'job_type' => 'Chimney Sweep', 'created_by' => 'Dov',
                'payload' => ['FirstName' => 'Ann', 'LastName' => 'Lee', 'Phone' => '(212) 555-0101', 'JobTotalPrice' => $total, 'v2' => ['id' => 'JOB-'.$ref]] + $more,
                'synced_at' => now(),
            ] + ($ref === 'J01' ? ['job_id' => $ezbizi->id] : []));
            $job('J01', 'LS Ads', 'Cleveland', '2026-11-10 09:00:00', 300);
            $job('J02', 'GMB', 'Cleveland', '2026-11-10 10:00:00', 200);
            $job('J03', 'LS Ads', 'DFW', '2026-11-09 10:00:00', 100)->forceFill(['created_at' => now()->subHours(2)])->save();
            $job('J04', 'LS Ads', 'DFW', '2026-11-01 10:00:00', 999);
            DB::table('workiz_calls')->insert(['id' => (string) Str::uuid(), 'organization_id' => $f->organization_id, 'franchise_id' => $f->id,
                'remote_id' => 'CAL-1', 'direction' => 'inbound', 'from_number' => '+12125550101', 'to_number' => '+12165550000',
                'job_remote_id' => 'JOB-J01', 'called_at' => '2026-11-10 08:55:00', 'synced_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        });
        $get = fn (string $query = '') => $this->signedInAs($t['admin'])->getJson('/api/v1/reports/jobs?from=2026-11-09&to=2026-11-10'.$query)->assertOk();

        $all = $get();
        $all->assertJsonPath('data.count', 3)->assertJsonPath('data.total', 600)->assertJsonPath('data.rows.0.workiz_id', 'J02');
        $first = collect($all->json('data.rows'))->firstWhere('workiz_id', 'J01');
        $this->assertSame(['6000'.'01', 'LS Ads', 'Cleveland', '+12165550000', 'Ann Lee', 'Dov'],
            [$first['workiz_number'], $first['source'], $first['service_area'], $first['dialed'], $first['client'], $first['created_by']]);
        $this->assertNotNull($first['ezbizi_number']);
        // Called at: the tied call's start, on Workiz's wall clock like Created (Jose 11-12).
        $this->assertSame('2026-11-10 08:55:00', $first['called_at']);
        $this->assertNull(collect($all->json('data.rows'))->firstWhere('workiz_id', 'J02')['called_at']);
        $this->assertNull(collect($all->json('data.rows'))->firstWhere('workiz_id', 'J02')['ezbizi_number']);
        // No EzBizi job yet: syncing while just in from Workiz; an old one is not, so a stuck copy shows as a dash.
        $this->assertSame([false, true, false], collect(['J01', 'J02', 'J03'])
            ->map(fn (string $id) => collect($all->json('data.rows'))->firstWhere('workiz_id', $id)['ezbizi_syncing'])->all());
        $this->assertSame(['LS Ads' => 2, 'GMB' => 1], collect($all->json('data.sources'))->pluck('count', 'value')->all());

        $get('&source=LS%20Ads')->assertJsonPath('data.count', 2)->assertJsonPath('data.total', 400);
        $get('&area=DFW')->assertJsonPath('data.count', 1)->assertJsonPath('data.rows.0.workiz_id', 'J03');
        $get('&dialed=%2B12165550000')->assertJsonPath('data.count', 1)->assertJsonPath('data.rows.0.workiz_id', 'J01');
        $get('&dialed=none')->assertJsonPath('data.count', 2);
        // Several at once (Jose 11-12: "Multiselect for both numbers dialed and sources"), 'none' among them.
        $get('&source[]=GMB&source[]=none')->assertJsonPath('data.count', 1)->assertJsonPath('data.rows.0.workiz_id', 'J02');
        $get('&source[]=GMB&source[]=LS%20Ads')->assertJsonPath('data.count', 3)->assertJsonPath('data.total', 600);
        $get('&dialed[]=none&dialed[]=%2B12165550000&area=DFW')->assertJsonPath('data.count', 1);
        // The search reads every column, any case (Jose 11-12: "so it gets all columns").
        $get('&q=600003')->assertJsonPath('data.count', 1)->assertJsonPath('data.rows.0.workiz_id', 'J03');
        $get('&q=555-0101')->assertJsonPath('data.count', 3);
        $search = fn (string $q) => collect($get('&q='.urlencode($q))->json('data.rows'))->pluck('workiz_id')->sort()->values()->all();
        $this->assertSame(['J01', 'J02'], $search('CLEVELAND'));
        $this->assertSame(['J02'], $search('gmb'));
        $this->assertSame(['J01'], $search('(216) 555-0000'));
        $this->assertSame(['J03'], $search('11/9/2026'));
        $this->assertSame(['J01'], $search('300.00'));
        $this->assertSame(['J01', 'J02', 'J03'], $search('chimney sweep'));
        $this->assertSame([], $search('nothing like it'));
        // The count and total are the range's; the rows a page of them.
        $get('&limit=1&offset=1')->assertJsonPath('data.count', 3)->assertJsonCount(1, 'data.rows')->assertJsonPath('data.rows.0.workiz_id', 'J01');

        $this->signedInAs($this->userWithRole($t, 'none', ['reports.view']))->getJson('/api/v1/reports/jobs?from=2026-11-09&to=2026-11-10')->assertForbidden();
    }

    /**
     * Jose 11-30: no call found because it was booked online. Number dialed says "Booked online" and
     * the channel, Called at when the lead came in; a job with no call and no online lead keeps a dash.
     */
    public function test_a_job_booked_online_says_so_in_number_dialed_and_when_in_called_at(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $this->inTenant($t['org'], function () use ($t, $f) {
            foreach (['J01' => 'website_booking', 'J02' => 'ringcentral', 'J03' => null] as $ref => $source) {
                $ezbizi = Job::factory()->create(['franchise_id' => $f->id, 'customer_id' => Customer::factory()->create(['owning_franchise_id' => $f->id])->id]);
                WorkizJob::query()->create(['franchise_id' => $f->id, 'remote_id' => $ref, 'serial_id' => '7000'.substr($ref, -2), 'job_source' => 'Website',
                    'status' => 'Submitted', 'booked_at' => '2026-11-10 10:00:00', 'payload' => ['Phone' => '(212) 555-01'.substr($ref, -2)],
                    'synced_at' => now(), 'job_id' => $ezbizi->id]);
                if ($source !== null) {
                    // A call lead is not "online": only a lead that came in online counts.
                    (new Lead)->forceFill(['organization_id' => $t['org']->id, 'company_id' => $t['company']->id, 'franchise_id' => $f->id, 'source' => $source,
                        'remote_id' => 'L-'.$ref, 'status' => 'NEW', 'received_at' => '2026-11-10 14:30:00', 'job_id' => $ezbizi->id])->save();
                }
            }
        });
        $get = fn (string $query = '') => $this->signedInAs($t['admin'])->getJson('/api/v1/reports/jobs?from=2026-11-10&to=2026-11-10'.$query)->assertOk();

        $rows = collect($get()->json('data.rows'))->keyBy('workiz_id');
        $this->assertSame(['website booking', null, null], [$rows['J01']['online'], $rows['J02']['online'], $rows['J03']['online']]);
        // When it came in (UTC), on the job's Workiz clock like Called at.
        $at = CarbonImmutable::parse('2026-11-10 14:30:00', 'UTC')->setTimezone(WorkizClock::zone($f))->format('Y-m-d H:i:s');
        $this->assertSame([$at, null, null], [$rows['J01']['called_at'], $rows['J02']['called_at'], $rows['J03']['called_at']]);
        // A choice of its own in Number dialed, and found by the search.
        $this->assertEquals(['online' => 'Booked online', 'none' => null], collect($get()->json('data.dialed'))->pluck('name', 'value')->all());
        $get('&dialed[]=online')->assertJsonPath('data.count', 1)->assertJsonPath('data.rows.0.workiz_id', 'J01');
        $get('&dialed[]=none')->assertJsonPath('data.count', 2);
        $get('&q=booked%20online')->assertJsonPath('data.count', 1);
    }

    /** With no Workiz call tied to it, the number dialed is the client's last call in before the job was booked. */
    /**
     * Jose, 2026-11-16: "another box that counts the number without the duplicates". A tag the business
     * leaves out, else Workiz's $0 "done pending approval" copy; a copy with money is a real job.
     * Shapes as prod has them (XBE3AK and its copy J84MRI).
     */
    public function test_without_duplicates_leaves_out_the_tagged_and_workiz_copies(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $this->inTenant($t['org'], function () use ($f) {
            $job = fn (string $ref, string $status, float $total, array $tags) => WorkizJob::query()->create([
                'franchise_id' => $f->id, 'remote_id' => $ref, 'serial_id' => '5000'.substr($ref, -2), 'client_id' => 14352, 'job_source' => 'PPC', 'service_area' => 'NJ',
                'status' => $status, 'booked_at' => '2026-11-08 12:41:41', 'job_type' => 'Chimney Inspection', 'created_by' => 'Lucas Snyder',
                'payload' => ['FirstName' => 'Tim', 'LastName' => 'Mallory', 'Phone' => '2015550101', 'ClientId' => 14352, 'JobTotalPrice' => $total, 'Tags' => $tags],
                'synced_at' => now(),
            ]);
            $job('J10', 'Done', 99, []);
            $job('J11', 'done pending approval', 0, [' ⁠🔴 Free – Estimated']);
            $job('J12', 'done pending approval', 0, ['PAID - ESTIMATED']);
            $job('J13', 'done pending approval', 150, []);
            $job('J14', 'Canceled', 40, []);
        });

        $data = $this->signedInAs($t['admin'])->getJson('/api/v1/reports/jobs?from=2026-11-08&to=2026-11-08')->assertOk()->json('data');

        $this->assertSame(5, $data['count']);
        $this->assertSame(3, $data['unique']);
        $this->assertSame(['tagged' => 1, 'copies' => 1], $data['duplicates']);
        // Booked value counts the cancelled job; the second figure leaves it out (Jose 11-30).
        $this->assertEquals(289, $data['total']);
        $this->assertEquals(249, $data['total_not_canceled']);
        $this->assertSame(['J10' => null, 'J11' => 'copy', 'J12' => 'tagged', 'J13' => null, 'J14' => null], collect($data['rows'])->sortBy('workiz_id')->pluck('duplicate', 'workiz_id')->all());
    }

    public function test_the_number_dialed_is_the_clients_last_call_before_the_job(): void
    {
        $job = fn (string $id, string $phone) => (object) ['workiz_id' => $id, 'phone' => $phone, 'created_at' => '2026-11-10 09:00:00', 'timezone' => 'America/New_York'];
        // Newest first, as forPeriod gives them: 9 AM New York is 14:00 UTC.
        $log = [
            ['from' => '+12125550199', 'to_number' => '+14405550000', 'started_at' => '2026-11-10T15:00:00Z'],
            ['from' => '+12125550199', 'to_number' => '+13305550000', 'started_at' => '2026-11-10T13:50:00Z'],
            ['from' => '+12125550199', 'to_number' => '+16145550000', 'started_at' => '2026-11-09T13:50:00Z'],
            ['from' => '+13125550100', 'to_number' => '+16145550000', 'started_at' => '2026-10-20T13:50:00Z'],
        ];

        // When: 13:50 UTC is 8:50 AM in New York, the job's own clock.
        $this->assertSame(['J1' => ['+13305550000', '2026-11-10 08:50:00']],
            JobsReportController::lastCallIn($log, collect([$job('J1', '(212) 555-0199'), $job('J2', '(312) 555-0100'), $job('J3', '')]), 'UTC'));

        // The job's second phone counts, and its Workiz clock wins over the branch's: 9 AM Central is 15:00 UTC.
        $second = $job('J4', '(999) 555-0000');
        $second->phone2 = '212-555-0199';
        $second->clock = 'America/Chicago';
        $this->assertSame(['J4' => ['+14405550000', '2026-11-10 09:00:00']], JobsReportController::lastCallIn($log, collect([$second]), 'UTC'));
    }

    /** Jose 12-01: "an option to hide the without duplicates ... we dont need it for everdoors": per company, in Settings. */
    public function test_without_duplicates_is_hidden_for_a_company_that_turns_it_off(): void
    {
        $t = $this->provisionTenant('Alpha');
        $ever = $this->inTenant($t['org'], fn () => Company::create(['organization_id' => $t['org']->id, 'name' => 'Everdoors']));
        $shown = fn (string $view) => $this->signedInAs($t['admin'])->withHeader('X-EzBizi-View', $view)
            ->getJson('/api/v1/reports/jobs?from=2026-11-09&to=2026-11-10')->assertOk()->json('data.show_unique');
        $set = fn (bool $on) => $this->signedInAs($t['admin'])->patchJson('/api/v1/settings/reports.show_without_duplicates',
            ['scope_type' => 'company', 'scope_id' => $ever->id, 'value' => $on])->assertOk();

        // On by default, everywhere.
        $this->assertSame([true, true, true], [$shown('company:'.$ever->id), $shown('company:'.$t['company']->id), $shown('organization')]);

        $set(false);
        // Off: hidden on that company; the other company and the organization view, which still holds one with it on, keep it.
        $this->assertSame([false, true, true], [$shown('company:'.$ever->id), $shown('company:'.$t['company']->id), $shown('organization')]);

        $set(true);
        $this->assertTrue($shown('company:'.$ever->id));
    }

    /** Jose 12-01: "I also want to have it show how this number is calculated": the rule, and each left-out job beside the one kept. */
    public function test_the_breakdown_groups_add_up_to_without_duplicates(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $this->inTenant($t['org'], function () use ($f) {
            $job = fn (string $ref, int $client, string $booked, string $status, float $total, array $more = []) => WorkizJob::query()->create([
                'franchise_id' => $f->id, 'remote_id' => $ref, 'serial_id' => '7000'.substr($ref, -2), 'client_id' => $client, 'job_source' => 'PPC',
                'status' => $status, 'booked_at' => $booked, 'job_type' => 'Chimney Inspection', 'created_by' => 'Dov',
                'payload' => ['FirstName' => 'Tim', 'LastName' => 'C'.$client, 'Phone' => '2015550101', 'ClientId' => $client, 'JobTotalPrice' => $total] + $more,
                'synced_at' => now(),
            ]);
            // The job a copy copies: booked a week before, outside the dates, ended a minute before the copy.
            $job('J20', 14352, '2026-11-01 09:00:00', 'Done', 99, ['JobEndDateTime' => '2026-11-08 12:40:00']);
            $job('J25', 14352, '2026-10-01 09:00:00', 'Done', 50, ['JobEndDateTime' => '2026-10-01 10:00:00']);
            $job('J21', 14352, '2026-11-08 12:41:41', 'done pending approval', 0);
            // $0 and done pending approval, but nobody else's: a job of its own, counted.
            $job('J22', 777, '2026-11-08 13:00:00', 'done pending approval', 0);
            $job('J23', 888, '2026-11-08 14:00:00', 'Submitted', 120, ['Tags' => ['PAID - ESTIMATED']]);
            $job('J24', 999, '2026-11-08 15:00:00', 'Submitted', 300);
        });
        $get = fn (string $more = '') => $this->signedInAs($t['admin'])->getJson('/api/v1/reports/jobs?from=2026-11-08&to=2026-11-08'.$more)->assertOk()->json('data');

        $this->assertArrayNotHasKey('breakdown', $get());
        $data = $get('&breakdown=1');
        [$count, $unique, $groups] = [$data['count'], $data['unique'], $data['breakdown']['groups']];

        $this->assertSame([4, 2], [$count, $unique]);
        // The groups' left-out jobs are exactly the difference.
        $left = collect($groups)->flatMap(fn (array $g) => collect($g['jobs'])->where('kept', false)->pluck('workiz_id'));
        $this->assertSame($count - $unique, $left->count());
        $this->assertEqualsCanonicalizing(['J21', 'J23'], $left->all());
        // Newest first, as the grid. The copy sits beside the job it copies (the one ending nearest), kept; a tagged job alone.
        $this->assertSame([['tagged', ['J23' => false]], ['copy', ['J20' => true, 'J21' => false]]],
            collect($groups)->map(fn (array $g) => [$g['kind'], collect($g['jobs'])->pluck('kept', 'workiz_id')->all()])->all());
        $this->assertSame('Tim C14352', $groups[1]['jobs'][0]['client']);
        // The rule in words, from the list and status the count reads.
        $this->assertStringContainsString('PAID - ESTIMATED (BY SUB)', $data['breakdown']['rule']['tagged']);
        $this->assertStringContainsString('"done pending approval"', $data['breakdown']['rule']['copy']);
    }

    /** 12-01: EverDoors' $0 Free Estimates had no other job for their client: each is a job, not Workiz's copy. A copy's job can be in another branch. */
    public function test_a_zero_dollar_job_is_a_copy_only_beside_the_clients_other_job(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $this->inTenant($t['org'], function () use ($t, $f) {
            $sister = Franchise::query()->create(['organization_id' => $t['org']->id, 'company_id' => $f->company_id, 'name' => 'Sister',
                'timezone' => 'America/New_York', 'currency' => 'USD', 'is_active' => true]);
            $job = fn (string $ref, string $branch, int $client, string $booked, string $status, float $total) => WorkizJob::query()->create([
                'franchise_id' => $branch, 'remote_id' => $ref, 'serial_id' => '8000'.substr($ref, -2), 'client_id' => $client, 'job_source' => 'SEO',
                'status' => $status, 'booked_at' => $booked, 'job_type' => 'Free Estimate', 'created_by' => 'Dov',
                'payload' => ['FirstName' => 'Ann', 'LastName' => 'Lee', 'ClientId' => $client, 'JobTotalPrice' => $total], 'synced_at' => now(),
            ]);
            $job('J30', $f->id, 501, '2026-11-30 06:40:00', 'done pending approval', 0);      // a Free Estimate, nobody else's
            $job('J31', $f->id, 502, '2026-11-30 07:00:00', 'done pending approval', 0);      // its job is in the sister branch
            $job('J32', $sister->id, 502, '2026-11-20 09:00:00', 'Done', 250);
            $job('J33', $f->id, 503, '2026-11-30 08:00:00', 'done pending approval', 0);      // the client's other job is a copy too
            $job('J34', $f->id, 503, '2026-11-29 08:00:00', 'done pending approval', 0);
        });

        $data = $this->signedInAs($t['admin'])->getJson('/api/v1/reports/jobs?from=2026-11-30&to=2026-11-30')->assertOk()->json('data');

        $this->assertSame(['J30' => null, 'J31' => 'copy', 'J33' => null], collect($data['rows'])->sortBy('workiz_id')->pluck('duplicate', 'workiz_id')->all());
        $this->assertSame([3, 2], [$data['count'], $data['unique']]);
    }
}
