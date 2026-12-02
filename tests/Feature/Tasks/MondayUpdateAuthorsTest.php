<?php

namespace Tests\Feature\Tasks;

use App\Models\SocialConnection;
use App\Models\TaskBoard;
use App\Models\TaskUpdate;
use App\Support\Tasks\TaskWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Row 77 (Jose 11-30): "Somebody" on Monday-imported updates, backfilled from Monday's creator. */
class MondayUpdateAuthorsTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    public function test_blank_authors_get_their_person_by_name_or_their_monday_name(): void
    {
        Storage::fake('local');
        $t = $this->provisionTenant('Alpha');
        $merav = $this->userWithRole($t, 'Dispatcher', ['tasks.view'], 'merav@other.test');
        $this->inTenant($t['org'], fn () => $merav->forceFill(['name' => 'Merav Perez'])->save());

        $ids = $this->inTenant($t['org'], function () use ($t) {
            $board = TaskBoard::query()->where('franchise_id', $t['franchise']->id)->firstOrFail();
            $task = app(TaskWriter::class)->create($board, ['title' => 'KPI'], $t['admin']);
            $make = fn (string $ref) => tap(TaskUpdate::query()->create(['organization_id' => $t['org']->id, 'task_id' => $task->id, 'body' => 'x']),
                fn ($u) => $u->forceFill(['external_ref' => $ref])->saveQuietly())->id;
            $c = new SocialConnection;
            $c->forceFill(['organization_id' => $t['org']->id, 'scope_type' => SocialConnection::SCOPE_ORGANIZATION, 'scope_id' => $t['org']->id,
                'provider' => 'monday', 'remote_id' => 'acc1', 'display_name' => 'A-1']);
            $c->connect(['access_token' => 'tok', 'refresh_token' => null, 'scopes' => []]);
            $c->save();

            return ['name' => $make('monday:501'), 'label' => $make('monday:500.502'), 'old' => $make('monday:500.0'), 'unknown' => $make('monday:503')];
        });

        Http::fake(['api.monday.com/*' => fn (Request $r) => Http::response(['data' => ['updates' => str_contains((string) $r->data()['query'], 'replies')
            // Replies: by id, or by position in time (the 11-03 keys).
            ? [['id' => '500', 'replies' => [
                ['id' => '502', 'created_at' => '2026-11-02T10:00:00Z', 'creator' => ['name' => 'Ana Ruiz', 'email' => 'ana@monday.test']],
                ['id' => '499', 'created_at' => '2026-11-01T10:00:00Z', 'creator' => ['name' => 'Bo Lee', 'email' => 'bo@monday.test']],
            ]]]
            : [
                // Same person, different email: matched by name.
                ['id' => '501', 'creator' => ['name' => 'merav  perez', 'email' => 'merav@a-1chimney.com']],
                ['id' => '503', 'creator' => null],
            ]]])]);

        $this->artisan('ezbizi:monday-update-authors')
            ->expectsOutputToContain('mapped to users: 1')->expectsOutputToContain('labelled: 2')->expectsOutputToContain('still unknown: 1')
            ->assertSuccessful();

        $this->inTenant($t['org'], function () use ($ids, $merav) {
            $this->assertSame($merav->id, TaskUpdate::query()->find($ids['name'])->user_id);
            $this->assertSame('Ana Ruiz', TaskUpdate::query()->find($ids['label'])->sender_label);
            $this->assertSame('Bo Lee', TaskUpdate::query()->find($ids['old'])->sender_label, 'position 0 = the earliest reply');
            $this->assertNull(TaskUpdate::query()->find($ids['unknown'])->sender_label);
        });
        $this->assertCount(1, Storage::disk('local')->files('backups'), 'dumped first');
    }
}
