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
        $this->signedInAs($viewer)->putJson('/api/v1/roles/hierarchy', ['links' => ['x' => null]])->assertForbidden();
        $this->signedInAs($viewer)->postJson("/api/v1/roles/{$viewer->role_id}/titles", ['name' => 'CEO'])->assertForbidden();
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

    public function test_any_member_reads_names_and_avatars_of_active_people_only(): void
    {
        $t = $this->provisionTenant('Alpha');
        $nobody = $this->userWithRole($t, 'Nobody', []);
        $gone = $this->userWithRole($t, 'Gone', []);
        $this->inTenant($t['org'], fn () => $gone->forceFill(['is_active' => false])->save());

        $res = $this->signedInAs($nobody)->getJson('/api/v1/roles/hierarchy')->assertOk();
        $people = collect($res->json('people'));
        $this->assertTrue($people->contains('id', $nobody->id));
        $this->assertFalse($people->contains('id', $gone->id));
        $this->assertSame(['id', 'name', 'role_id', 'title_id', 'has_avatar', 'avatar_version'], array_keys($people->first()));
        $this->assertStringNotContainsString($nobody->email, $res->getContent());
    }

    public function test_titles_live_under_a_role_and_a_role_can_report_to_one(): void
    {
        $t = $this->provisionTenant('Alpha');
        [$admin, $coo] = $this->inTenant($t['org'], fn () => [
            Role::create(['organization_id' => $t['org']->id, 'name' => 'Owner']),
            Role::create(['organization_id' => $t['org']->id, 'name' => 'COO']),
        ]);
        $this->signedInAs($t['admin']);
        $ceo = collect($this->postJson("/api/v1/roles/{$admin->id}/titles", ['name' => 'CEO'])->assertCreated()->json('titles'))
            ->firstWhere('name', 'CEO')['id'];
        $this->postJson("/api/v1/roles/{$admin->id}/titles", ['name' => 'CEO'])->assertUnprocessable();

        $this->putJson('/api/v1/roles/hierarchy', ['title_links' => [$coo->id => $ceo]])->assertOk()
            ->assertJsonFragment(['id' => $coo->id, 'reports_to' => $admin->id, 'reports_to_title' => $ceo]);

        // Administrator under COO would loop through the title.
        $this->putJson('/api/v1/roles/hierarchy', ['links' => [$admin->id => $coo->id]])->assertUnprocessable();

        $this->deleteJson("/api/v1/role-titles/{$ceo}")->assertOk()
            ->assertJsonFragment(['id' => $coo->id, 'reports_to' => $admin->id, 'reports_to_title' => null]);
    }

    public function test_a_person_title_must_be_of_their_role_and_is_dropped_on_role_change(): void
    {
        $t = $this->provisionTenant('Alpha');
        $person = $this->userWithRole($t, 'Tech', []);
        $other = $this->inTenant($t['org'], fn () => Role::create(['organization_id' => $t['org']->id, 'name' => 'Office']));
        [$lead, $foreign] = $this->inTenant($t['org'], fn () => [
            \App\Models\RoleTitle::create(['organization_id' => $t['org']->id, 'role_id' => $person->role_id, 'name' => 'Lead Tech']),
            \App\Models\RoleTitle::create(['organization_id' => $t['org']->id, 'role_id' => $other->id, 'name' => 'Front Desk']),
        ]);

        $this->signedInAs($t['admin']);
        $this->patchJson("/api/v1/hr/people/{$person->id}", ['role_title_id' => $foreign->id])->assertUnprocessable();
        $this->patchJson("/api/v1/hr/people/{$person->id}", ['role_title_id' => $lead->id])->assertOk()
            ->assertJsonPath('data.role.title', 'Lead Tech');
        $this->patchJson("/api/v1/hr/people/{$person->id}", ['role_id' => $other->id])->assertOk()
            ->assertJsonPath('data.role.title', null);
        $this->assertNull($person->fresh()->role_title_id);
    }

    /** No permission check ever reads a title (Jose 2026-12-04). */
    public function test_a_title_changes_no_permission(): void
    {
        $t = $this->provisionTenant('Alpha');
        $person = $this->userWithRole($t, 'Tech', ['jobs.view']);
        $title = $this->inTenant($t['org'], fn () => \App\Models\RoleTitle::create(['organization_id' => $t['org']->id, 'role_id' => $person->role_id, 'name' => 'Lead Tech']));
        $perms = \App\Models\Permission::query()->pluck('key');
        $grants = fn () => $this->inTenant($t['org'], fn () => $perms->filter(fn ($k) => $person->fresh()->hasPermission($k))->values());
        $before = $grants();

        $this->inTenant($t['org'], fn () => $person->forceFill(['role_title_id' => $title->id])->save());
        $after = $grants();

        $this->assertNotEmpty($before);
        $this->assertSame($before->all(), $after->all());
        $this->assertSame([], array_values(array_filter(
            array_map('file_get_contents', glob(app_path('{Policies,Support/Access,Http/Middleware}/*.php'), GLOB_BRACE)),
            fn ($src) => str_contains($src, 'role_title') || str_contains($src, 'roleTitle'),
        )));
    }
}
