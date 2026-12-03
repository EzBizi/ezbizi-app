<?php

namespace Tests\Feature\Reports;

use App\Models\WorkizJob;
use App\Models\WorkizRecord;
use App\Support\Reports\ReportJobs;
use App\Support\Reports\Texts\PeriodReport;
use App\Support\Settings\SettingsResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * Workiz › Sales definition in EzBizi (Eve, 2026-12-03): jobs.sales_definition on the
 * company decides each job's sold_at, and every sales figure reads it.
 */
class SalesDefinitionTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private array $t;

    /** @var array<string, string> name => ref */
    private array $jobs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Alpha');
        $f = $this->t['franchise'];

        $this->inTenant($this->t['org'], function () use ($f) {
            // Open, $300: estimate won Sep 20, deposit $100 Sep 22, invoiced Sep 23, $200 Sep 25 (paid in full).
            $this->jobs['open'] = $this->job($f, 'V2-OPEN', ['status' => 'In progress', 'booked_at' => '2026-09-19 09:00:00', 'payload' => ['JobTotalPrice' => 300]]);
            $this->record($f, 'estimate', 'V2-OPEN', ['status' => 'Declined', 'starts_at' => '2026-09-18 08:00:00', 'payload' => ['statusUpdatedAt' => '2026-09-18 09:00:00']]);
            $this->record($f, 'estimate', 'V2-OPEN', ['status' => 'Won', 'starts_at' => '2026-09-19 08:00:00', 'payload' => ['statusUpdatedAt' => '2026-09-20 11:15:00']]);
            $this->record($f, 'payment', 'V2-OPEN', ['amount' => 100, 'starts_at' => '2026-09-22 12:00:00', 'status' => 'succeeded']);
            $this->record($f, 'payment', 'V2-OPEN', ['amount' => 50, 'starts_at' => '2026-09-21 12:00:00', 'status' => 'deleted']);
            $this->record($f, 'invoice', 'V2-OPEN', ['starts_at' => '2026-09-23 09:47:00']);
            $this->record($f, 'payment', 'V2-OPEN', ['amount' => 200, 'starts_at' => '2026-09-25 10:00:00', 'status' => 'succeeded']);
            // Done Sep 24, nothing paid.
            $this->jobs['done'] = $this->job($f, 'V2-DONE', ['status' => 'Done', 'booked_at' => '2026-09-10 09:00:00',
                'closed_at' => '2026-09-24 10:00:00', 'payload' => ['JobTotalPrice' => 500]]);
            // Canceled after a deposit: never a sale.
            $this->jobs['canceled'] = $this->job($f, 'V2-CANC', ['status' => 'Canceled', 'booked_at' => '2026-09-19 09:00:00',
                'closed_at' => '2026-09-26 10:00:00', 'payload' => ['JobTotalPrice' => 200]]);
            $this->record($f, 'payment', 'V2-CANC', ['amount' => 80, 'starts_at' => '2026-09-22 15:00:00']);
            // Only a refund: not a first payment.
            $this->jobs['refund'] = $this->job($f, 'V2-REF', ['status' => 'Pending', 'booked_at' => '2026-09-19 09:00:00', 'payload' => ['JobTotalPrice' => 90]]);
            $this->record($f, 'payment', 'V2-REF', ['amount' => -40, 'starts_at' => '2026-09-23 15:00:00']);
        });
    }

    public function test_by_default_a_job_is_sold_when_it_is_done_exactly_as_before(): void
    {
        $this->assertSame(['open' => null, 'done' => '2026-09-24 10:00:00', 'canceled' => null, 'refund' => null], $this->soldAt());
    }

    public function test_each_moment_dates_the_sale_and_a_canceled_job_never_counts(): void
    {
        $cases = [
            'first_payment' => ['open' => '2026-09-22 12:00:00', 'done' => null, 'canceled' => null, 'refund' => null],
            'invoiced' => ['open' => '2026-09-23 09:47:00', 'done' => null, 'canceled' => null, 'refund' => null],
            'estimate_approved' => ['open' => '2026-09-20 11:15:00', 'done' => null, 'canceled' => null, 'refund' => null],
            'paid_in_full' => ['open' => '2026-09-25 10:00:00', 'done' => null, 'canceled' => null, 'refund' => null],
            'done' => ['open' => null, 'done' => '2026-09-24 10:00:00', 'canceled' => null, 'refund' => null],
        ];
        foreach ($cases as $moment => $expected) {
            $this->define([$moment]);
            $this->assertSame($expected, $this->soldAt(), $moment);
        }
    }

    public function test_with_several_ticked_the_first_one_reached_counts(): void
    {
        $this->define(['invoiced', 'done', 'first_payment']);

        $this->assertSame(['open' => '2026-09-22 12:00:00', 'done' => '2026-09-24 10:00:00', 'canceled' => null, 'refund' => null], $this->soldAt());
    }

    public function test_the_weekly_report_counts_a_deposit_as_the_sale_and_says_sold(): void
    {
        $this->define(['first_payment']);

        $f = app(PeriodReport::class)->figures($this->t['franchise'], '2026-09-21', '2026-09-27');
        // The open job's deposit makes it a $300 sale this week; the Done job without a payment is not one.
        $this->assertSame(300.0, (float) array_sum(array_column($f['closed'], 'gross')));
        $this->assertSame(1, array_sum(array_column($f['closed'], 'done')));
        $this->assertSame(1, array_sum(array_column($f['closed'], 'canceled')));
        $this->assertSame('Sold', $f['sold_word']);
        $this->assertStringContainsString('<td>Sold</td>', preg_replace('#<th[^>]*>#', '<td>', str_replace('</th>', '</td>', app(PeriodReport::class)->html($this->t['franchise'], '2026-09-21', '2026-09-27'))));
    }

    public function test_only_the_five_moments_can_be_saved(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->define(['when_it_feels_right']);
    }

    private function define(array $moments): void
    {
        $this->inTenant($this->t['org'], fn () => app(SettingsResolver::class)->set('jobs.sales_definition', $this->t['company'], $moments));
    }

    /** @return array<string, ?string> */
    private function soldAt(): array
    {
        $rows = $this->inTenant($this->t['org'], fn () => ReportJobs::jobs((string) $this->t['franchise']->id)->get()->pluck('sold_at', 'ref'));

        return array_map(fn (string $ref) => $rows[$ref] === null ? null : substr((string) $rows[$ref], 0, 19), $this->jobs);
    }

    private function job($franchise, string $v2, array $attributes): string
    {
        // v2_id is generated from payload.v2.id (2026_10_06_120000), the id records name their job by.
        $attributes['payload'] = ($attributes['payload'] ?? []) + ['v2' => ['id' => $v2]];

        return WorkizJob::query()->create($attributes + [
            'franchise_id' => $franchise->id, 'remote_id' => 'JOB-'.bin2hex(random_bytes(4)), 'synced_at' => now(),
        ])->remote_id;
    }

    private function record($franchise, string $type, string $job, array $attributes): void
    {
        WorkizRecord::query()->create($attributes + [
            'franchise_id' => $franchise->id, 'type' => $type, 'remote_id' => strtoupper($type).'-'.bin2hex(random_bytes(4)),
            'job_remote_id' => $job, 'payload' => [], 'synced_at' => now(),
        ]);
    }
}
