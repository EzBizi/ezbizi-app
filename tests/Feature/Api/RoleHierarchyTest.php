<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Settings › Roles › Hierarchy (Jose, 2026-12-04): display only. */
class RoleHierarchyTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_it_starts_empty_saves_links_and_refuses_a_cycle(): void
    {
        $t = $this->provisionTenant('Alpha');
        $gm = $this->inTenant($t['org'], fn () => Role::create(['organization_id' => $t['org']->id, 'name' => 'GM']));
        $tech = $this->inTenant($t['org'], fn () => Role::create(['organization_id' => $t['org']->id, 'name' => 'Tech']));

        $this->signedInAs($t['admin']);
        $rows = collect($this->getJson('/api/v1/roles/hierarchy')->assertOk()->json('data'));
        $this->assertTrue($rows->every(fn ($r) => $r['reports_to'] === null));

        $this->putJson('/api/v1/roles/hierarchy', ['links' => [$tech->id => $gm->id]])->assertOk()
            ->assertJsonFragment(['id' => $tech->id, 'reports_to' => $gm->id]);

        // GM under Tech would make each the other's manager.
        $this->putJson('/api/v1/roles/hierarchy', ['links' => [$gm->id => $tech->id]])->assertUnprocessable();
        $this->putJson('/api/v1/roles/hierarchy', ['links' => [$gm->id => $gm->id]])->assertUnprocessable();
    }

    public function test_another_organizations_role_is_not_a_manager(): void
    {
        $a = $this->provisionTenant('Alpha');
        $b = $this->provisionTenant('Bravo');
        $mine = $this->inTenant($a['org'], fn () => Role::create(['organization_id' => $a['org']->id, 'name' => 'Mine']));
        $theirs = $this->inTenant($b['org'], fn () => Role::create(['organization_id' => $b['org']->id, 'name' => 'Theirs']));

        $this->signedInAs($a['admin'])
            ->putJson('/api/v1/roles/hierarchy', ['links' => [$mine->id => $theirs->id]])
            ->assertUnprocessable();
    }

    public function test_it_needs_roles_edit_to_change(): void
    {
        $t = $this->provisionTenant('Alpha');
        $viewer = $this->userWithRole($t, 'Viewer', ['roles.view']);

        $this->signedInAs($viewer)->getJson('/api/v1/roles/hierarchy')->assertOk();
        $this->signedInAs($viewer)->putJson('/api/v1/roles/hierarchy', ['links' => []])->assertForbidden();
    }

    public function test_deleting_a_role_moves_its_reports_up_to_its_manager(): void
    {
        $t = $this->provisionTenant('Alpha');
        [$top, $mid, $low] = $this->inTenant($t['org'], fn () => [
            Role::create(['organization_id' => $t['org']->id, 'name' => 'Top']),
            Role::create(['organization_id' => $t['org']->id, 'name' => 'Mid']),
            Role::create(['organization_id' => $t['org']->id, 'name' => 'Low']),
        ]);
        $this->signedInAs($t['admin'])
            ->putJson('/api/v1/roles/hierarchy', ['links' => [$mid->id => $top->id, $low->id => $mid->id]])
            ->assertOk();

        $this->deleteJson("/api/v1/roles/{$mid->id}")->assertOk();

        $this->getJson('/api/v1/roles/hierarchy')
            ->assertJsonFragment(['id' => $low->id, 'reports_to' => $top->id]);
    }
}
