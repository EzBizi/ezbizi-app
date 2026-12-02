<?php

namespace Tests\Feature\Reports;

use App\Models\Customer;
use App\Models\Franchise;
use App\Models\Job;
use App\Models\ReportGoal;
use App\Models\Review;
use App\Models\SocialConnection;
use App\Models\WorkizJob;
use App\Models\WorkizRecord;
use App\Support\Reports\ReportJobs;
use App\Support\Reports\Texts\PeriodReport;
use App\Support\Reports\Xlsx;
use App\Support\Settings\OrgTimezone;
use App\Support\Social\SocialProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\Concerns\MapsAirtableTables;
use Tests\TestCase;

/** Rodrigo's weekly and monthly PDF, core sections (Jose: "Ship core, switch now"). */
class PeriodReportTest extends TestCase
{
    use BuildsTenants;
    use MapsAirtableTables;
    use RefreshDatabase;

    public function test_a_week_reads_sources_techs_deposits_and_the_pnl(): void
    {
        [$t, $f] = $this->connecticut();

        $this->inTenant($t['org'], function () use ($f) {
            // Created in the week: two LS Ads (one done for 400, one open).
            $this->job($f, ['job_source' => 'LS Ads', 'status' => 'Submitted', 'booked_at' => '2026-09-22 09:00:00']);
            $this->job($f, ['job_source' => 'LS Ads', 'status' => 'Done', 'booked_at' => '2026-09-23 09:00:00',
                'last_status_update' => '2026-09-24 10:00:00', 'payload' => ['Team' => [['id' => 'USR-ann', 'Name' => 'Ann']], 'JobTotalPrice' => 400]]);
            // Booked before, canceled in the week: closed, not created.
            $this->job($f, ['job_source' => 'GMB', 'status' => 'Canceled', 'sub_status' => 'Tech No Call No Show', 'booked_at' => '2026-09-01 09:00:00',
                'service_area' => 'Hartford', 'last_status_update' => '2026-09-25 10:00:00',
                'payload' => ['SerialId' => 3301, 'Team' => [['id' => 'USR-ann', 'Name' => 'Ann']]]]);

            // Two people Workiz's API cannot name collect money: each shown by id.
            $this->payment($f, 'USR-x', 100, '2026-09-26 12:00:00');
            $this->payment($f, 'USR-y', 50, '2026-09-27 12:00:00');
            $this->payment($f, 'USR-ann', 400, '2026-09-24 12:00:00');
        });

        $this->airtableTable($t, (string) $f->id, 'pnl', [
            ['Week' => '21 Sep - 27 Sep', 'Income' => 'Cash', 'Income Amount' => 1000],
            ['Week' => '21 Sep - 27 Sep', 'Marketing' => 'Ads', 'Marketing Amount' => 250],
        ]);

        // Goals are Settings (2026-10-16): Connecticut's average sale and every company's cancel rate.
        $this->inTenant($t['org'], function () use ($f) {
            ReportGoal::query()->create(['franchise_id' => $f->id, 'key' => 'avg_sale', 'value' => 2500]);
            ReportGoal::query()->create(['franchise_id' => null, 'key' => 'cancel_rate', 'value' => 0.20]);
        });
        $marked = app(PeriodReport::class)->html($f, '2026-09-21', '2026-09-27');

        // Goal colours (2026-10-16): Connecticut's average sale goal is $2,500 and
        // a cancel rate over 20% is red, so these three cells are marked.
        $red = '<span style="color:#DC2626;font-weight:700">';
        $this->assertStringContainsString('<td>'.$red.'$400.00</span></td>', $marked);
        $this->assertStringContainsString('<td>'.$red.'100.0%</span></td>', $marked);
        $this->assertStringContainsString('<td>'.$red.'50.0%</span></td>', $marked);
        $this->assertStringContainsString('<td>0.0%</td>', $marked, 'under the goal is not marked');
        $html = preg_replace('#</?span[^>]*>#', '', $marked);

        $this->assertStringContainsString('Alpha Co · Weekly Report · Sep 21 – Sep 27, 2026', $html);
        $this->assertStringContainsString($this->row('LS Ads', '2', '1', '1', '0', '0.0%', '$400.00', '$400.00'), $html);
        // Workiz's Sales report has no row for the done LS Ads job: its profit is unknown, not $0.
        $this->assertStringContainsString($this->row('LS Ads', '1', '0', '0.0%', '$400.00', '$400.00', '—', '—'), $html);
        $this->assertStringContainsString($this->row('GMB', '0', '1', '100.0%', '$0.00', '—', '$0.00', '—'), $html);
        // Jose's list, 2026-11-03: tech KPIs - the cancel Ann caused, her share of gross.
        $this->assertStringContainsString($this->row('Ann', '1', '1', '50.0%', '1', '$400.00', '100.0%', '$400.00', '—', '$400.00'), $html);
        $this->assertStringContainsString($this->row("Not in Workiz's API (USR-x)", '0', '0', '—', '0', '$0.00', '0.0%', '—', '$0.00', '$100.00'), $html);
        $this->assertStringContainsString($this->row("Not in Workiz's API (USR-y)", '0', '0', '—', '0', '$0.00', '0.0%', '—', '$0.00', '$50.00'), $html);
        // KPIs: 2 created, 1 done (50%); 1 done + 1 canceled closed; $550 deposits; 75% margin.
        $this->assertStringContainsString($this->row('2', '50.0%', '1', '1', '50.0%', '$400.00', '$400.00', '$550.00', '75.0%'), $html);
        // The cancellation breakdown, by Workiz's reason.
        $this->assertStringContainsString($this->row('Tech No Call No Show', '1', '100.0%', 'Hartford (1)', '3301'), $html);
        $this->assertStringContainsString($this->row('Income', '$1,000.00', '100.0%'), $html);
        $this->assertStringContainsString($this->row('$1,000.00', '$250.00', '$750.00', '75.0%'), $html);

        $this->assertStringStartsWith('%PDF', app(PeriodReport::class)->forFranchise($f, '2026-09-21', '2026-09-27'));
    }

    /**
     * What A1 Leads' weekly HQ book added (Nov 18-27) that EzBizi reads itself: Workiz's own
     * profit per job, money taken on open jobs, reviews by who did the job, when Workiz was
     * last read, and across companies the technician ranking, what lost money and the office
     * cost per job.
     */
    public function test_profit_open_deposits_reviews_and_the_company_pages(): void
    {
        [$t, $f] = $this->connecticut();
        $bob = $this->userWithRole($t, 'Technician', []);

        $this->inTenant($t['org'], function () use ($t, $f, $bob) {
            $done = fn (string $source, string $who, float $price) => $this->job($f, ['job_source' => $source, 'status' => 'Done',
                'booked_at' => '2026-09-21 09:00:00', 'last_status_update' => '2026-09-22 10:00:00',
                'payload' => ['Team' => [['id' => 'USR-'.$who, 'Name' => $who]], 'JobTotalPrice' => $price]]);
            $sale = fn (string $ref, float $profit, float $total, string $status = 'Done') => WorkizRecord::query()->create(['franchise_id' => $f->id,
                'type' => 'web_sale', 'remote_id' => 'WS-'.$ref, 'starts_at' => '2026-09-22 10:00:00',
                'payload' => ['job_uuid' => $ref, 'profit' => $profit, 'status' => $status, 'total_price' => (string) $total], 'synced_at' => now()]);
            $sale($done('PPC', 'Cy', 500), 300, 500);
            $sale($done('PPC', 'Cy', 100), 80, 100);
            // The Sales row read before the job was finished: In progress, another total (IL 400594440).
            $sale($done('GMB', 'Cy', 200), 190, 350, 'In progress');
            $sale($done('GMB', 'Dee', 900), 850, 900);

            // Money in on a job not done yet; and an overpaid done job, which is no open balance.
            $this->job($f, ['status' => 'Submitted', 'booked_at' => '2026-09-21 09:00:00',
                'payload' => ['v2' => ['id' => 'V2-open'], 'Team' => [['id' => 'USR-Dee', 'Name' => 'Dee']], 'JobTotalPrice' => 1000, 'JobAmountDue' => 600]]);
            $this->job($f, ['status' => 'Done', 'booked_at' => '2026-09-01 09:00:00', 'last_status_update' => '2026-09-02 10:00:00',
                'payload' => ['v2' => ['id' => 'V2-paid'], 'Team' => [['id' => 'USR-Dee', 'Name' => 'Dee']], 'JobTotalPrice' => 300, 'JobAmountDue' => -50]]);
            foreach (['V2-open' => 400, 'V2-paid' => 350] as $job => $amount) {
                WorkizRecord::query()->create(['franchise_id' => $f->id, 'type' => 'payment', 'remote_id' => 'PAY-'.$job, 'job_remote_id' => $job,
                    'user_remote_id' => 'USR-Dee', 'amount' => $amount, 'starts_at' => '2026-09-23 12:00:00', 'payload' => [], 'synced_at' => now()]);
            }

            // Three reviews in the week: two about Bob's job, one matched to no job; one the week before.
            $customer = Customer::factory()->create(['owning_franchise_id' => $f->id]);
            $job = Job::factory()->create(['customer_id' => $customer->id, 'franchise_id' => $f->id, 'performed_by_user_id' => $bob->id]);
            foreach ([[5, $job->id, '2026-09-22 15:00:00'], [2, $job->id, '2026-09-23 15:00:00'], [4, null, '2026-09-24 15:00:00'], [1, null, '2026-09-14 15:00:00']] as $n => [$stars, $about, $at]) {
                Review::create(['organization_id' => $t['org']->id, 'company_id' => $t['company']->id, 'franchise_id' => $f->id,
                    'remote_name' => "accounts/a/locations/l/reviews/r-{$n}", 'location_name' => 'accounts/a/locations/l', 'reviewer_name' => "Reviewer {$n}",
                    'rating' => $stars, 'reviewed_at' => $at, 'job_id' => $about]);
            }
        });

        $html = $this->inTenant($t['org'], fn () => app(PeriodReport::class)->html($f, '2026-09-21', '2026-09-27'));

        // Profit is Workiz's, per job: PPC's two jobs; GMB has a done job whose Sales row is out of date, so a dash.
        $this->assertStringContainsString($this->row('PPC', '2', '0', '0.0%', '$600.00', '$300.00', '$380.00', '$190.00'), $html);
        $this->assertStringContainsString($this->row('GMB', '2', '0', '0.0%', '$1,100.00', '$550.00', '—', '—'), $html);
        $this->assertStringContainsString('<td>Dee</td><td>1</td><td>0</td><td>0.0%</td><td>0</td><td>$900.00</td><td>52.9%</td><td>$900.00</td><td>$850.00</td>', $html);
        $this->assertStringContainsString('<td>Cy</td><td>3</td><td>0</td><td>0.0%</td><td>0</td><td>$800.00</td><td>47.1%</td><td>$266.67</td><td>—</td>', $html);

        $this->assertStringContainsString($this->row('Dee', '1', '$1,000.00', '$400.00', '$600.00'), $html);
        $this->assertStringContainsString($this->row('Total', '', '$1,000.00', '$400.00', '$600.00'), $html);

        $this->assertStringContainsString($this->row('All', '3', '2', '1', '3.67'), $html);
        $this->assertStringContainsString($this->row($bob->name, '2', '1', '1', '3.50'), $html);
        $this->assertStringContainsString($this->row('No technician match', '1', '1', '0', '4.00'), $html);
        $this->assertStringContainsString('the Sales report (profit) '.now(OrgTimezone::of())->format('M j'), $html);

        // Across companies: the technician ranking, and the office cost per job over four weeks.
        $this->airtableTable($t, null, 'hq_expenses', [
            ['Date' => '2026-09-01', 'Category Name' => 'Rent', 'Cost' => 1000],
            ['Date' => '2026-09-25', 'Category Name' => 'Phones', 'Cost' => 200],
        ]);
        $company = $this->inTenant($t['org'], fn () => app(PeriodReport::class)->consolidatedHtml($t['org'], '2026-09-21', '2026-09-27'));
        $this->assertStringContainsString($this->row('Alpha Co', 'Dee', '1', '$900.00', '$850.00', '$900.00'), $company);
        $this->assertStringContainsString($this->row('', 'Cy', '3', '$800.00', '—', '$266.67'), $company);
        $this->assertStringContainsString('No source with an ad cost made less than it cost.', $company);
        // $1,200 of office expenses in Aug 31 - Sep 27 over the 6 jobs created in it.
        $this->assertStringContainsString('<b>$200.00</b> ($1,200.00 over 6 jobs, Aug 31 – Sep 27)', $company);
    }

    /** Losing money: under its ad cost; an ad cost with no profit is not judged, never an all-clear. */
    public function test_what_lost_money_and_what_cannot_be_judged(): void
    {
        $row = fn (string $source, ?int $cost, ?int $net) => ['branch' => 'Ohio', 'source' => $source, 'cost_minor' => $cost, 'net_profit_minor' => $net];

        [$lost, $unknown] = PeriodReport::losing([
            $row('LS Ads', 50000, -12000), $row('PPC', 30000, 4000), $row('Angi Sweep', 20000, null), $row('GMB', null, null), $row('Referral', 0, null),
        ]);

        $this->assertSame(['LS Ads'], array_column($lost, 'source'));
        $this->assertSame(['Ohio Angi Sweep'], $unknown);
    }

    /** Workiz (2026-10-29): a sub-contracted job is credited to its external company, as Workiz's Sources report does. */
    public function test_a_subcontracted_job_reports_its_external_company_as_the_source(): void
    {
        [$t, $f] = $this->connecticut();
        $sources = $this->inTenant($t['org'], function () use ($f) {
            $this->job($f, ['job_source' => 'GMB', 'external_company_id' => '7', 'status' => 'Submitted', 'booked_at' => '2026-09-22 09:00:00']);
            $this->job($f, ['job_source' => 'LS Ads', 'external_company_id' => '9', 'status' => 'Submitted', 'booked_at' => '2026-09-22 09:00:00']);
            WorkizRecord::query()->create(['franchise_id' => $f->id, 'type' => 'external_company', 'remote_id' => 'EC-7',
                'payload' => ['company_name' => ' MS Chimney '], 'synced_at' => now()]);

            return ReportJobs::jobs((string) $f->id)->pluck('job_source')->sort()->values()->all();
        });

        $this->assertSame(['LS Ads', 'MS Chimney'], $sources, 'no record for EC-9 yet: falls back to job_source');
    }

    /** Everdoors, 11-30: no Workiz payments are read for it. Deposits are a dash and say why, never $0. */
    public function test_a_branch_with_no_payments_read_shows_deposits_unavailable_not_zero(): void
    {
        [$t, $f] = $this->connecticut();
        $this->inTenant($t['org'], fn () => $this->job($f, ['job_source' => 'PPC', 'status' => 'Done', 'booked_at' => '2026-09-22 09:00:00',
            'closed_at' => '2026-09-23 10:00:00', 'payload' => ['JobTotalPrice' => 400, 'Team' => [['id' => 1, 'Name' => 'Ann']]]]));

        $html = preg_replace('#</?span[^>]*>#', '', $this->inTenant($t['org'], fn () => app(PeriodReport::class)->html($f, '2026-09-21', '2026-09-27')));

        $this->assertStringContainsString($this->row('Ann', '1', '0', '0.0%', '0', '$400.00', '100.0%', '$400.00', '—', '—'), $html);
        $this->assertStringContainsString('Unavailable: no Workiz payments are read for this branch yet', $html);
        $this->assertStringNotContainsString('No money was taken on a job still open', $html);

        // The preview and Excel leave it blank too (desk re-audit 12-01: they said 0).
        $sheets = $this->signedInAs($t['admin'])->getJson("/api/v1/reports/period?franchise_id={$f->id}&from=2026-09-21&to=2026-09-27&format=json")
            ->assertOk()->json('data.sheets');
        $this->assertNull($sheets['Key figures'][1][8]);
        $this->assertSame(['Ann', null], [$sheets['Technicians'][1][1], $sheets['Technicians'][1][7]]);
    }

    /** 2026-10-16: one table stood for the branch until a date, another from it. */
    public function test_a_branch_reads_each_pnl_table_only_for_its_own_dates(): void
    {
        [$t, $f] = $this->connecticut();
        $week = fn (int $income, string $date) => [
            ['Date' => $date, 'Week' => '28 Sep - 4 Oct', 'Income' => 'Cash', 'Income Amount' => $income],
        ];
        // The old table still has rows after it stopped standing for the branch.
        $this->airtableTable($t, (string) $f->id, 'pnl', $week(999, '2026-10-04'), ['table_id' => 'tblOld00000000001', 'valid_until' => '2026-09-20']);
        $this->airtableTable($t, (string) $f->id, 'pnl', $week(1000, '2026-10-04'), ['table_id' => 'tblNew00000000001', 'valid_from' => '2026-09-21']);

        $html = app(PeriodReport::class)->html($f, '2026-09-28', '2026-10-04');

        // An income-only week is incomplete, so it carries no percentage.
        $this->assertStringContainsString($this->row('Income', '$1,000.00', '—'), $html);
        $this->assertStringNotContainsString('999', $html);
    }

    public function test_a_month_with_a_week_not_entered_has_no_totals(): void
    {
        [$t, $f] = $this->connecticut();

        $this->airtableTable($t, (string) $f->id, 'pnl', [
            ['Week' => '7 Sep - 13 Sep', 'Income' => 'Cash', 'Income Amount' => 1000],
            ['Week' => '7 Sep - 13 Sep', 'Marketing' => 'Ads', 'Marketing Amount' => 250],
        ]);

        $html = app(PeriodReport::class)->html($f, '2026-09-01', '2026-09-30');

        $this->assertStringContainsString('Alpha Co · Monthly Report · September 2026', $html);
        $this->assertStringContainsString($this->row('7 Sep - 13 Sep', '$1,000.00', '$250.00', '$750.00'), $html);
        $this->assertStringContainsString($this->row('—', '—', '—', '—'), $html);
        $this->assertStringContainsString('Week 14 Sep - 20 Sep is not in the Airtable P&amp;L yet.', $html);
    }

    /** @return array{0: array, 1: Franchise} */
    /** Takeover rows 35 and 50: any dates or a year, as PDF or Excel, inside the reader's view. */
    public function test_the_report_on_request_as_pdf_or_excel_and_yearly(): void
    {
        [$t, $f] = $this->connecticut();
        $this->inTenant($t['org'], fn () => $this->job($f, ['job_source' => 'LS Ads', 'status' => 'Done', 'booked_at' => '2026-03-02 09:00:00',
            'last_status_update' => '2026-03-03 10:00:00', 'payload' => ['Team' => [['id' => 'USR-ann', 'Name' => 'Ann']], 'JobTotalPrice' => 400]]));
        $as = $this->signedInAs($t['admin']);

        $pdf = $as->get("/api/v1/reports/period?franchise_id={$f->id}&from=2026-03-01&to=2026-03-31")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringStartsWith('%PDF', $as->get('/api/v1/reports/period?year=2026')->assertOk()->getContent(), 'the company, for the year');

        $xlsx = $as->get("/api/v1/reports/period?franchise_id={$f->id}&year=2026&format=xlsx")->assertOk()->getContent();
        $this->assertSame(['Alpha Co', 'LS Ads', 1.0, 1.0, 0.0, 0.0, 400.0], Xlsx::read($xlsx, 'Created')[1]);
        $this->assertSame('Ann', Xlsx::read($xlsx, 'Technicians')[1][1]);

        $sibling = $this->extraFranchise($t, 'Sibling');
        $manager = $this->userWithRole($t, 'Branch Manager', ['reports.view'], onlyAt: $f);
        $this->signedInAs($manager)->get("/api/v1/reports/period?franchise_id={$sibling->id}&year=2026")->assertForbidden();
        $this->signedInAs($manager)->get("/api/v1/reports/period?franchise_id={$f->id}&year=2026&format=xlsx")->assertForbidden();
    }

    private function connecticut(): array
    {
        $t = $this->provisionTenant('Alpha');
        $f = $t['franchise'];
        $this->inTenant($t['org'], function () use ($t, $f) {
            $f->update(['name' => 'Connecticut']);

            $c = new SocialConnection;
            $c->forceFill([
                'organization_id' => $t['org']->id, 'scope_type' => SocialConnection::SCOPE_ORGANIZATION,
                'scope_id' => (string) $t['org']->id, 'provider' => SocialProvider::Airtable->value,
                'remote_id' => 'appPNL', 'display_name' => 'Profit And Loss', 'handle' => 'appPNL',
            ]);
            $c->connect(['refresh_token' => 'pat', 'api_token' => 'pat', 'base_id' => 'appPNL']);
            $c->save();
        });

        return [$t, $f->fresh()];
    }

    private function row(string ...$cells): string
    {
        return '<tr>'.implode('', array_map(fn ($c) => '<td>'.e($c).'</td>', $cells)).'</tr>';
    }

    /** @return string the job's remote id (its UUID) */
    private function job($franchise, array $attributes): string
    {
        return WorkizJob::query()->create($attributes + [
            'franchise_id' => $franchise->id,
            'remote_id' => 'JOB-'.bin2hex(random_bytes(4)),
            'payload' => [],
            'synced_at' => now(),
        ])->remote_id;
    }

    private function payment($franchise, string $by, float $amount, string $at): void
    {
        WorkizRecord::query()->create([
            'franchise_id' => $franchise->id, 'type' => 'payment', 'remote_id' => 'PAY-'.bin2hex(random_bytes(4)),
            'user_remote_id' => $by, 'amount' => $amount, 'starts_at' => $at, 'payload' => [], 'synced_at' => now(),
        ]);
    }
}
