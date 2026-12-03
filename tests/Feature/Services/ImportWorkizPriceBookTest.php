<?php

namespace Tests\Feature\Services;

use App\Models\Service;
use App\Models\SocialConnection;
use App\Support\Social\SocialProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * ezbizi:import-workiz-price-book. The item shapes are the ones measured live
 * on 2026-10-09: the LIST has no description or imageUrl; the single read has both.
 */
class ImportWorkizPriceBookTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_items_land_on_their_branch_and_a_rerun_updates_instead_of_duplicating(): void
    {
        $tenant = $this->provisionTenant('Alpha');
        $connection = $this->inTenant($tenant['org'], function () use ($tenant) {
            $c = new SocialConnection;
            $c->forceFill([
                'organization_id' => $tenant['org']->id,
                'scope_type' => SocialConnection::SCOPE_FRANCHISE,
                'scope_id' => $tenant['franchise']->id,
                'provider' => SocialProvider::Workiz->value,
                'remote_id' => $tenant['franchise']->id,
                'display_name' => 'Branch',
            ]);
            $c->connect(['api_token' => 'k', 'refresh_token' => 'k', 'api_version' => 'v2']);
            $c->save();

            return $c;
        });

        $price = 149;
        Http::fake(function ($request) use (&$price) {
            if (str_contains($request->url(), '/items/ITM-1')) {
                return Http::response(['data' => [['id' => 'ITM-1', 'description' => 'Full sweep.', 'imageUrl' => null]]]);
            }

            return Http::response(['hasMore' => false, 'data' => [[
                'id' => 'ITM-1', 'name' => 'Chimney Sweep', 'type' => 'service', 'price' => $price,
                'cost' => 20, 'model' => '', 'category' => 'Sweep', 'active' => true,
                'booking' => true, 'taxable' => false,
            ]]]);
        });

        // Dry run writes nothing.
        $this->artisan('ezbizi:import-workiz-price-book')->assertSuccessful();
        $this->inTenant($tenant['org'], fn () => $this->assertSame(0, Service::query()->count()));

        $this->artisan('ezbizi:import-workiz-price-book', ['--write' => true, '--no-photos' => true])->assertSuccessful();

        $price = 199;
        $this->artisan('ezbizi:import-workiz-price-book', ['--write' => true, '--no-photos' => true])->assertSuccessful();

        $this->inTenant($tenant['org'], function () use ($tenant, $connection) {
            $rows = Service::query()->with('group')->get();
            $this->assertCount(1, $rows);
            $s = $rows->first();
            $this->assertSame($tenant['franchise']->id, $s->franchise_id);
            $this->assertSame($connection->id, $s->workiz_connection_id);
            $this->assertSame(19900, $s->price_minor); // updated by the re-run
            $this->assertSame(2000, $s->cost_minor);
            $this->assertSame('Full sweep.', $s->description); // from the single read
            $this->assertSame('Sweep', $s->group?->name);
            $this->assertTrue($s->bookable);
        });
    }
}
