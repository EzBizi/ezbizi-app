<?php

namespace Tests\Feature\Reports;

use App\Models\CallReportScore;
use App\Models\CallReportTranscript;
use App\Models\Company;
use App\Models\SocialConnection;
use App\Support\Settings\SettingsResolver;
use App\Support\Social\SocialProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * Desk re-audit 12-01: Performance read only the first phone account (A-1's
 * 2,655 calls; EverDoors' 414 missing), a cooling account answered 500, and a
 * branch view read the whole company's calls against its own jobs.
 */
class PerformanceEveryAccountTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_the_organization_view_reads_every_phone_account(): void
    {
        $t = $this->twoAccounts();

        $this->assertSame(['a1', 'ed'], $this->callIds($t, 'organization'));
    }

    public function test_an_account_that_is_cooling_leaves_its_days_out_and_says_so(): void
    {
        $t = $this->twoAccounts();
        Cache::put('ringcentral-cooling:1002', '23:59:59', 600);

        $body = $this->signedInAs($t['admin'])->withHeader('X-EzBizi-View', 'organization')
            ->getJson('/api/v1/reports/experimental/calls?day=2026-09-14&timezone=UTC')->assertOk()->json();

        $this->assertSame(['a1'], array_column($body['calls'], 'id'));
        $this->assertSame(['2026-09-14'], $body['calls_unread']);
    }

    public function test_a_branch_view_reads_only_the_calls_on_its_own_lines(): void
    {
        $t = $this->twoAccounts();
        $this->inTenant($t['org'], fn () => app(SettingsResolver::class)->set('leads.line_numbers', $t['org'], [
            '+18885550101' => 'franchise:'.$t['franchise']->id,
            '+18885550102' => 'company:'.$t['company']->id,
        ]));

        $this->assertSame(['a1'], $this->callIds($t, 'franchise:'.$t['franchise']->id));
        $this->assertSame(['a1', 'ed'], $this->callIds($t, 'company:'.$t['company']->id));
    }

    /** Scoring listed the same 27 people in A-1's view and EverDoors'. */
    public function test_scoring_in_a_company_view_scores_only_that_companys_calls(): void
    {
        $t = $this->twoAccounts();
        config(['services.grok_cli.since' => '2026-09-01']);
        $doors = $this->inTenant($t['org'], function () use ($t) {
            $doors = Company::create(['organization_id' => $t['org']->id, 'name' => 'Everdoors']);
            // Each account its company's, as A-1's and EverDoors' are on prod.
            SocialConnection::query()->where('remote_id', '1001')->update(['scope_type' => SocialConnection::SCOPE_COMPANY, 'scope_id' => $t['company']->id]);
            SocialConnection::query()->where('remote_id', '1002')->update(['scope_type' => SocialConnection::SCOPE_COMPANY, 'scope_id' => $doors->id]);
            foreach (['a1' => 'Trey Brannan', 'ed' => 'Ana Doors'] as $id => $person) {
                CallReportTranscript::query()->create(['organization_id' => $t['org']->id, 'call_id' => $id, 'transcript' => 'x',
                    'source' => 'whisper', 'answered_by' => $person, 'call_started_at' => '2026-09-14 15:00:00']);
                CallReportScore::query()->create(['organization_id' => $t['org']->id, 'call_id' => $id, 'score' => 8, 'checks' => []]);
            }

            return $doors;
        });
        $people = fn (string $view) => array_column($this->signedInAs($t['admin'])->withHeader('X-EzBizi-View', $view)
            ->getJson('/api/v1/reports/scoring?from=2026-09-14&to=2026-09-14')->assertOk()->json('data.people'), 'person');

        $this->assertSame(['Trey Brannan'], $people('company:'.$t['company']->id));
        $this->assertSame(['Ana Doors'], $people('company:'.$doors->id));
    }

    /** @return list<string> */
    private function callIds(array $t, string $view): array
    {
        $ids = array_column($this->signedInAs($t['admin'])->withHeader('X-EzBizi-View', $view)
            ->getJson('/api/v1/reports/experimental/calls?day=2026-09-14&timezone=UTC')->assertOk()->json('calls'), 'id');
        sort($ids);

        return $ids;
    }

    /** Two connected accounts, each with one answered call on its own line, told apart by the sign-in. */
    private function twoAccounts(): array
    {
        $t = $this->provisionTenant('Alpha');
        $this->inTenant($t['org'], function () use ($t) {
            foreach (['first' => '1001', 'second' => '1002'] as $jwt => $account) {
                $c = new SocialConnection;
                $c->forceFill(['organization_id' => $t['org']->id, 'scope_type' => SocialConnection::SCOPE_ORGANIZATION, 'scope_id' => $t['org']->id,
                    'provider' => SocialProvider::RingCentral->value, 'remote_id' => $account, 'display_name' => $jwt]);
                $c->connect(['refresh_token' => $jwt, 'server' => 'https://platform.ringcentral.test', 'client_id' => 'id', 'client_secret' => 's', 'jwt' => $jwt.'-jwt']);
                $c->save();
            }
        });
        $call = fn (string $id, string $line, string $person) => ['id' => $id, 'direction' => 'Inbound', 'result' => 'Accepted',
            'startTime' => '2026-09-14T15:00:00Z', 'from' => ['phoneNumber' => '+12125550100'], 'to' => ['phoneNumber' => $line], 'duration' => 60,
            'legs' => [['legType' => 'PstnToSip', 'result' => 'Call connected', 'duration' => 50, 'from' => ['name' => $person], 'to' => ['extensionNumber' => '7']]]];
        Http::fake(function (HttpRequest $r) use ($call) {
            if (str_contains($r->url(), 'oauth/token')) {
                return Http::response(['access_token' => str_contains($r->body(), 'second-jwt') ? 'at-2' : 'at-1', 'expires_in' => 3600]);
            }
            if (str_contains($r->url(), 'call-log')) {
                return Http::response(['records' => [$r->header('Authorization') === ['Bearer at-2']
                    ? $call('ed', '+18885550102', 'Ana Doors') : $call('a1', '+18885550101', 'Trey Brannan')], 'navigation' => []]);
            }

            return Http::response(['records' => [], 'navigation' => []]);
        });

        return $t;
    }
}
