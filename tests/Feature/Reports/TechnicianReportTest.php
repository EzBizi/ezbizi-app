<?php

namespace Tests\Feature\Reports;

use App\Http\Controllers\Api\TechnicianReportController;
use App\Models\Complaint;
use App\Models\Customer;
use App\Models\Franchise;
use App\Models\Job;
use App\Models\Lead;
use App\Models\SchedulingTechnician;
use App\Models\SocialConnection;
use App\Models\WorkizJob;
use App\Support\Social\SocialProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Reports › AI checks and Tech report (Shoval, 2026-11-18): per technician, the four checks, revenue, complaints, redos. */
class TechnicianReportTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    /** Desk re-audit 12-01: a technician's ETA call through RingCentral counts, and checks a branch Workiz has no calls for. */
    public function test_an_eta_call_through_ringcentral_counts(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $this->inTenant($t['org'], function () use ($t, $f) {
            $c = new SocialConnection;
            $c->forceFill(['organization_id' => $t['org']->id, 'scope_type' => SocialConnection::SCOPE_ORGANIZATION, 'scope_id' => $t['org']->id,
                'provider' => SocialProvider::RingCentral->value, 'remote_id' => '1001', 'display_name' => 'Phones']);
            $c->connect(['refresh_token' => 'r', 'server' => 'https://platform.ringcentral.test', 'client_id' => 'id', 'client_secret' => 's', 'jwt' => 'jwt']);
            $c->save();
            $client = Customer::factory()->create(['owning_franchise_id' => $f->id, 'phone' => null]);
            $ron = SchedulingTechnician::create(['franchise_id' => $f->id, 'name' => 'Ron']);
            foreach (['1' => '2125550101', '2' => '2125550102'] as $number => $phone) {
                $j = Job::factory()->create(['franchise_id' => $f->id, 'customer_id' => $client->id, 'number' => $number, 'status' => 'Done',
                    'job_type' => 'Chimney Sweep', 'scheduled_for' => null, 'amount_minor' => 9000]);
                DB::table('job_technicians')->insert(['job_id' => $j->id, 'technician_id' => $ron->id, 'source' => 'workiz', 'created_at' => now(), 'updated_at' => now()]);
                WorkizJob::query()->create(['franchise_id' => $f->id, 'job_id' => $j->id, 'remote_id' => 'W'.$number, 'serial_id' => '90'.$number,
                    'status' => 'Done', 'booked_at' => '2026-11-01 09:00:00', 'scheduled_for' => '2026-11-10 14:00:00', 'closed_at' => '2026-11-10 15:00:00',
                    'payload' => ['Phone' => $phone, 'JobTotalPrice' => 90, 'Attachments' => array_fill(0, 4, ['Name' => 'Mobile upload'])], 'synced_at' => now()]);
            }
        });
        // Ron called job 1's client an hour before its 2 PM start (New York), from the office's RingCentral.
        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/call-log*' => fn (HttpRequest $r) => Http::response(['records' => str_starts_with((string) $r['dateFrom'], '2026-11-10') ? [[
                'id' => 'out-1', 'direction' => 'Outbound', 'result' => 'Call connected', 'startTime' => '2026-11-10T18:00:00Z',
                'from' => ['phoneNumber' => '+18885550100'], 'to' => ['phoneNumber' => '+12125550101'], 'duration' => 60, 'legs' => [],
            ]] : [], 'navigation' => []]),
        ]);

        $ron = collect($this->signedInAs($t['admin'])->getJson('/api/v1/reports/tech-checks?from=2026-11-10&to=2026-11-10')->assertOk()->json('data.rows'))
            ->firstWhere('tech', 'Ron');

        // Job 2's client got no call: one missed, where before no Workiz call left the branch unchecked (null).
        $this->assertSame([2, 1], [$ron['jobs'], $ron['eta_missed']]);
    }

    /** Jose 12-01: an ETA call in the arrival window counts, up to eta_after_hours (a Technician check rule) after the start. */
    public function test_an_eta_call_in_the_arrival_window_counts(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $this->inTenant($t['org'], function () use ($t, $f) {
            $client = Customer::factory()->create(['owning_franchise_id' => $f->id, 'phone' => null]);
            $ron = SchedulingTechnician::create(['franchise_id' => $f->id, 'name' => 'Ron']);
            // Both start at 2 PM; Ron called job 1's client at 4 PM (2 h in) and job 2's at 6 PM (4 h in).
            foreach (['1' => ['2125550101', '16:00:00'], '2' => ['2125550102', '18:00:00']] as $number => [$phone, $called]) {
                $j = Job::factory()->create(['franchise_id' => $f->id, 'customer_id' => $client->id, 'number' => $number, 'status' => 'Done',
                    'job_type' => 'Chimney Sweep', 'scheduled_for' => null, 'amount_minor' => 9000]);
                DB::table('job_technicians')->insert(['job_id' => $j->id, 'technician_id' => $ron->id, 'source' => 'workiz', 'created_at' => now(), 'updated_at' => now()]);
                WorkizJob::query()->create(['franchise_id' => $f->id, 'job_id' => $j->id, 'remote_id' => 'W'.$number, 'serial_id' => '90'.$number,
                    'status' => 'Done', 'booked_at' => '2026-11-01 09:00:00', 'scheduled_for' => '2026-11-10 14:00:00', 'closed_at' => '2026-11-10 19:00:00',
                    'payload' => ['Phone' => $phone, 'JobTotalPrice' => 90, 'Attachments' => array_fill(0, 4, ['Name' => 'Mobile upload'])], 'synced_at' => now()]);
                DB::table('workiz_calls')->insert(['id' => (string) Str::uuid(), 'organization_id' => $t['org']->id, 'franchise_id' => $f->id,
                    'remote_id' => 'CAL-'.$number, 'direction' => 'outgoing', 'from_number' => '+13055550199', 'to_number' => $phone,
                    'called_at' => '2026-11-10 '.$called, 'synced_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        $as = $this->signedInAs($t['admin']);
        $ron = fn () => collect($as->getJson('/api/v1/reports/tech-checks?from=2026-11-10&to=2026-11-10')->assertOk()->json('data'))->pipe(
            fn ($d) => [collect($d['rows'])->firstWhere('tech', 'Ron')['eta_missed'], $d['rules']['eta_after_hours']]);

        // The default 3 h: the 2 h call counts (the old start + 30 min did not), the 4 h one does not.
        $this->assertSame([1, 3], $ron());

        $as->patchJson('/api/v1/settings/lists/'.TechnicianReportController::RULES.'/items/eta_after_hours', ['value' => ['rule' => 'eta_after_hours', 'value' => 5]])->assertSuccessful();
        $this->assertSame([0, 5], $ron());
    }

    public function test_each_technician_checks_and_report(): void
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $this->inTenant($t['org'], function () use ($t, $f) {
            $client = Customer::factory()->create(['owning_franchise_id' => $f->id, 'phone' => null]);
            $ron = SchedulingTechnician::create(['franchise_id' => $f->id, 'name' => 'Ron']);
            $sam = SchedulingTechnician::create(['franchise_id' => $f->id, 'name' => 'Sam']);
            $job = function (string $number, string $status, string $type, ?string $start, array $techs, array $workiz = [], array $more = []) use ($f, $client) {
                $j = Job::factory()->create($more + ['franchise_id' => $f->id, 'customer_id' => $client->id, 'number' => $number, 'status' => $status,
                    'job_type' => $type, 'scheduled_for' => $start, 'amount_minor' => 9000]);
                foreach ($techs as $tech) {
                    DB::table('job_technicians')->insert(['job_id' => $j->id, 'technician_id' => $tech->id, 'source' => 'workiz', 'created_at' => now(), 'updated_at' => now()]);
                }
                if ($workiz !== []) {
                    WorkizJob::query()->create(['franchise_id' => $f->id, 'job_id' => $j->id, 'remote_id' => 'W'.$number, 'serial_id' => '90'.$number,
                        'status' => $status, 'booked_at' => '2026-11-01 09:00:00', 'scheduled_for' => $workiz['start'], 'closed_at' => $workiz['closed'],
                        'payload' => array_filter(['Phone' => $workiz['phone'], 'JobTotalPrice' => $workiz['total'],
                            'Attachments' => $workiz['photos'] === null ? null : array_fill(0, $workiz['photos'], ['Name' => 'Mobile upload'])], fn ($v) => $v !== null), 'synced_at' => now()]);
                }

                return $j;
            };
            // Called 1.5 hours ahead, closed 3 hours after the start, 4 photos.
            $job('1', 'Done', 'Chimney Inspection', null, [$ron], ['start' => '2026-11-10 10:00:00', 'closed' => '2026-11-10 13:00:00',
                'phone' => '(212) 555-0101', 'photos' => 4, 'total' => 300]);
            DB::table('workiz_calls')->insert(['id' => (string) Str::uuid(), 'organization_id' => $t['org']->id, 'franchise_id' => $f->id,
                'remote_id' => 'CAL-1', 'direction' => 'outgoing', 'from_number' => '+13055550199', 'to_number' => '2125550101',
                'called_at' => '2026-11-10 08:30:00', 'synced_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            // No call, closed 19 hours after the start, no photos; both of them on it; a complaint about it.
            $late = $job('2', 'Done', 'Chimney Inspection', null, [$ron, $sam], ['start' => '2026-11-10 14:00:00', 'closed' => '2026-11-11 09:00:00',
                'phone' => '2125550102', 'photos' => 0, 'total' => 200]);
            $lead = Lead::query()->create(['organization_id' => $t['org']->id, 'company_id' => $f->company_id, 'franchise_id' => $f->id,
                'source' => Lead::SOURCE_LOCAL_SERVICES, 'remote_id' => 'L1', 'lead_type' => 'PHONE_CALL', 'status' => Lead::STATUS_NEW, 'received_at' => now()]);
            $lead->forceFill(['job_id' => $late->id])->save();
            Complaint::create(['organization_id' => $t['org']->id, 'company_id' => $f->company_id, 'franchise_id' => $f->id, 'kind' => 'call_complaint',
                'source_type' => 'lead', 'source_id' => $lead->id, 'status' => 'new', 'raised_at' => now()]);
            // EzBizi's own job, no phone, three photos of its own; a redo.
            $redo = $job('3', 'Done', 'Redo', '2026-11-10 20:00:00', [$sam]);
            foreach (range(1, 3) as $i) {
                DB::table('attachments')->insert(['id' => (string) Str::uuid(), 'organization_id' => $t['org']->id, 'attachable_type' => 'jobs',
                    'attachable_id' => $redo->id, 'disk' => 'local', 'path' => "p{$i}.jpg", 'original_name' => "p{$i}.jpg", 'mime' => 'image/jpeg',
                    'size_bytes' => 10, 'checksum' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now()]);
            }
            // Only Workiz's list has read it: no file list, so its photos are not checked.
            $job('6', 'Done', 'Chimney Sweep', null, [$ron], ['start' => '2026-11-10 16:00:00', 'closed' => '2026-11-10 18:00:00',
                'phone' => null, 'photos' => null, 'total' => 100]);
            // A branch none of whose calls are read: calling ahead is not checked there.
            $quiet = Franchise::create(['company_id' => $t['company']->id, 'name' => 'Quiet']);
            $eve = SchedulingTechnician::create(['franchise_id' => $quiet->id, 'name' => 'Eve']);
            $job('7', 'Done', 'Chimney Sweep', null, [$eve], ['start' => '2026-11-10 11:00:00', 'closed' => '2026-11-10 12:00:00',
                'phone' => '2125550107', 'photos' => 3, 'total' => 100], ['franchise_id' => $quiet->id]);
            // Desk audit 11-30: Workiz's Team is who did it, as Period reads it, not EzBizi's own link (Everdoors' techs were "Unassigned").
            $team = $job('8', 'Done', 'Chimney Sweep', null, [$ron]);
            WorkizJob::query()->create(['franchise_id' => $f->id, 'job_id' => $team->id, 'remote_id' => 'W8', 'serial_id' => '908', 'status' => 'Done',
                'booked_at' => '2026-11-01 09:00:00', 'scheduled_for' => '2026-11-10 17:00:00', 'closed_at' => '2026-11-10 18:00:00',
                'payload' => ['JobTotalPrice' => 80, 'Team' => [['id' => 7, 'Name' => 'Dee']]], 'synced_at' => now()]);
            // Not counted: before the dates, and not done.
            $job('4', 'Done', 'Chimney Sweep', '2026-11-01 15:00:00', [$ron]);
            $job('5', 'Canceled', 'Chimney Sweep', '2026-11-10 15:00:00', [$ron]);
        });
        $as = $this->signedInAs($t['admin']);
        $dates = '?from=2026-11-10&to=2026-11-10';

        $checks = collect($as->getJson('/api/v1/reports/tech-checks'.$dates)->assertOk()->json('data.rows'))->keyBy('tech');
        $this->assertSame(['tech' => 'Ron', 'jobs' => 3, 'eta_missed' => 1, 'close_missed' => 1, 'inspection_missed' => null, 'photos_missed' => 1], $checks['Ron']);
        $this->assertSame(['tech' => 'Sam', 'jobs' => 2, 'eta_missed' => 1, 'close_missed' => 1, 'inspection_missed' => null, 'photos_missed' => 1], $checks['Sam']);
        $this->assertSame(['tech' => 'Eve', 'jobs' => 1, 'eta_missed' => null, 'close_missed' => 0, 'inspection_missed' => null, 'photos_missed' => 0], $checks['Eve']);

        $report = collect($as->getJson('/api/v1/reports/technicians'.$dates)->assertOk()->json('data.rows'))->keyBy('tech');
        // The job Ron and Sam shared ($200) is split between them, as Period splits it.
        $this->assertSame([50000, 1, 0], [$report['Ron']['revenue_minor'], $report['Ron']['complaints'], $report['Ron']['redo']]);
        $this->assertSame([19000, 1, 1], [$report['Sam']['revenue_minor'], $report['Sam']['complaints'], $report['Sam']['redo']]);
        $this->assertSame([1, 8000], [$report['Dee']['jobs'], $report['Dee']['revenue_minor']]);

        // The jobs behind one cell.
        $this->assertSame(['2'], collect($as->getJson('/api/v1/reports/tech-checks'.$dates.'&tech=Ron&check=eta')->assertOk()->json('data.rows'))->pluck('number')->all());

        // The business says inspections need a report: neither of Ron's has one.
        $as->postJson('/api/v1/settings/lists/'.TechnicianReportController::INSPECTION_TYPES.'/items', ['value' => ['type' => 'Chimney Inspection']])->assertSuccessful();
        $this->assertSame(2, collect($as->getJson('/api/v1/reports/tech-checks'.$dates)->json('data.rows'))->keyBy('tech')['Ron']['inspection_missed']);
    }

    public function test_each_needs_its_own_tab(): void
    {
        $t = $this->provisionTenant('Alpha');
        $as = $this->signedInAs($this->userWithRole($t, 'Office', ['reports.view']));

        $as->getJson('/api/v1/reports/technicians?from=2026-11-10&to=2026-11-10')->assertForbidden();
        $as->getJson('/api/v1/reports/tech-checks?from=2026-11-10&to=2026-11-10')->assertForbidden();
    }
}
