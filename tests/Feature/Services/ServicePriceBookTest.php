<?php

namespace Tests\Feature\Services;

use App\Models\InventoryItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * The Services catalogue as the Price book (Eve, 2026-12-03): type, cost,
 * brand/model, taxable/bookable/active, and a product's stock link.
 */
class ServicePriceBookTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // services.financials is a new permission row; the registry writes it.
        $this->artisan('ezbizi:sync-permissions')->assertSuccessful();
    }

    private function create(array $tenant, $user, array $extra = [])
    {
        return $this->signedInAs($user)->postJson('/api/v1/services', $extra + [
            'company_id' => $tenant['company']->id,
            'name' => 'Rain Cap',
            'price_minor' => 15000,
        ]);
    }

    public function test_price_book_fields_round_trip_for_someone_who_sees_costs(): void
    {
        $tenant = $this->provisionTenant('Alpha');

        $this->create($tenant, $tenant['admin'], [
            'type' => 'product', 'cost_minor' => 6200, 'brand' => 'Chimney King',
            'model' => 'RC-13', 'taxable' => true, 'bookable' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'product')
            ->assertJsonPath('data.cost_minor', 6200)
            ->assertJsonPath('data.brand', 'Chimney King')
            ->assertJsonPath('data.model', 'RC-13')
            ->assertJsonPath('data.taxable', true)
            ->assertJsonPath('data.bookable', true)
            ->assertJsonPath('data.active', true);
    }

    public function test_cost_is_absent_and_unwritable_without_financials(): void
    {
        $tenant = $this->provisionTenant('Alpha');
        $clerk = $this->userWithRole($tenant, 'Clerk', [
            'services.view', 'services.create', 'services.edit', 'services.catalogue.view',
        ]);
        $id = $this->create($tenant, $tenant['admin'], ['cost_minor' => 6200])->assertCreated()->json('data.id');

        // Positive control: the admin is sent the cost.
        $this->signedInAs($tenant['admin'])->getJson("/api/v1/services/{$id}")
            ->assertJsonPath('data.cost_minor', 6200);

        $this->signedInAs($clerk)->getJson("/api/v1/services/{$id}")
            ->assertOk()->assertJsonMissingPath('data.cost_minor');

        $this->signedInAs($clerk)->patchJson("/api/v1/services/{$id}", ['cost_minor' => 1])
            ->assertForbidden();
    }

    public function test_retired_rows_leave_pickers_but_stay_in_the_catalogue(): void
    {
        $tenant = $this->provisionTenant('Alpha');
        $this->create($tenant, $tenant['admin'], ['name' => 'Old Cap', 'active' => false])->assertCreated();
        $this->create($tenant, $tenant['admin'], ['name' => 'New Cap'])->assertCreated();

        $this->signedInAs($tenant['admin'])->getJson('/api/v1/services')
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'New Cap');

        $this->signedInAs($tenant['admin'])->getJson('/api/v1/services?include_inactive=1')
            ->assertJsonCount(2, 'data');
    }

    public function test_only_a_product_can_link_a_stocked_item(): void
    {
        $tenant = $this->provisionTenant('Alpha');
        $item = $this->inTenant($tenant['org'], fn () => InventoryItem::factory()->create([
            'company_id' => $tenant['company']->id,
        ]));

        $this->create($tenant, $tenant['admin'], ['inventory_item_id' => $item->id])
            ->assertStatus(422)->assertJsonValidationErrors('inventory_item_id');

        $this->create($tenant, $tenant['admin'], ['type' => 'product', 'inventory_item_id' => $item->id])
            ->assertCreated()->assertJsonPath('data.inventory_item_id', $item->id);
    }
}
