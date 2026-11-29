<?php

namespace Tests\Feature\Tasks;

use App\Models\Attachment;
use App\Models\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Files on task updates: upload, list, open in place, download (Jose, 2026-10-27). */
class TaskUpdateAttachmentsTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private array $tenant;

    private string $taskId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        $this->tenant = $this->provisionTenant('Alpha');
        $board = $this->inTenant($this->tenant['org'], fn () => TaskBoard::query()
            ->where('franchise_id', $this->tenant['franchise']->id)->first());
        $this->taskId = $this->signedInAs($this->tenant['admin'])
            ->postJson('/api/v1/tasks', ['board_id' => $board->id, 'title' => 'Chimney photos'])
            ->assertCreated()->json('data.id');
    }

    private function postUpdate(array $data)
    {
        return $this->signedInAs($this->tenant['admin'])->post("/api/v1/tasks/{$this->taskId}/updates", $data, ['Accept' => 'application/json']);
    }

    public function test_an_update_carries_files_and_lists_them(): void
    {
        $created = $this->postUpdate([
            'body' => 'Before and after',
            'files' => [UploadedFile::fake()->image('before.jpg'), UploadedFile::fake()->create('quote.pdf', 100, 'application/pdf')],
        ])->assertCreated()->json('data');

        $this->assertSame('Before and after', $created['body']);
        $this->assertCount(2, $created['attachments']);

        $update = $this->signedInAs($this->tenant['admin'])->getJson("/api/v1/tasks/{$this->taskId}")
            ->assertOk()->json('data.updates.0');
        $this->assertSame(['before.jpg', 'quote.pdf'], array_column($update['attachments'], 'name'));
        $image = $update['attachments'][0];
        $this->assertSame('image/jpeg', $image['mime']);
        $this->assertGreaterThan(0, $image['size']);
        $this->assertStringEndsWith("/api/v1/attachments/{$image['id']}", $image['url']);
        $this->assertSame($image['url'].'?inline=1', $image['thumbnail_url']);
        $this->assertNull($update['attachments'][1]['thumbnail_url']);
        $this->assertSame($update['attachments'][1]['url'].'?inline=1', $update['attachments'][1]['inline_url']);

        $row = $this->inTenant($this->tenant['org'], fn () => Attachment::query()->findOrFail($image['id']));
        $this->assertSame('task_updates', $row->attachable_type);
        Storage::disk($row->disk)->assertExists($row->path);
    }

    public function test_download_is_for_board_viewers_and_opens_inline_only_when_asked(): void
    {
        $id = $this->postUpdate(['files' => [UploadedFile::fake()->image('roof.png')]])->assertCreated()->json('data.attachments.0.id');

        $viewer = $this->userWithRole($this->tenant, 'Viewer', ['tasks.view']);
        $download = $this->signedInAs($viewer)->get("/api/v1/attachments/{$id}")->assertOk();
        $this->assertStringStartsWith('attachment', $download->headers->get('Content-Disposition'));
        $inline = $this->signedInAs($viewer)->get("/api/v1/attachments/{$id}?inline=1")->assertOk();
        $this->assertStringStartsWith('inline', $inline->headers->get('Content-Disposition'));

        $outsider = $this->userWithRole($this->tenant, 'Nobody', []);
        $this->signedInAs($outsider)->getJson("/api/v1/attachments/{$id}")->assertNotFound(); // the board hides itself

        // A viewer cannot add files.
        $this->signedInAs($viewer)->post("/api/v1/tasks/{$this->taskId}/updates",
            ['files' => [UploadedFile::fake()->image('x.png')]], ['Accept' => 'application/json'])->assertForbidden();
    }

    /** Audit 11-27: another editor of the board may not delete the files on somebody's update; the author may. */
    public function test_only_the_author_or_an_administrator_removes_an_updates_file(): void
    {
        $file = $this->postUpdate(['body' => 'Quote', 'files' => [UploadedFile::fake()->create('quote.pdf', 10, 'application/pdf')]])
            ->assertCreated()->json('data.attachments.0.id');
        $editor = $this->userWithRole($this->tenant, 'Editor', ['tasks.view', 'tasks.edit', 'tasks.create']);
        $this->signedInAs($editor)->deleteJson("/api/v1/attachments/{$file}")->assertForbidden();
        $this->signedInAs($this->tenant['admin'])->deleteJson("/api/v1/attachments/{$file}")->assertSuccessful();
    }

    /** Audit 11-27: a Files cell takes only files on this board's updates, not any attachment id. */
    public function test_a_files_cell_refuses_a_file_from_elsewhere(): void
    {
        $board = $this->inTenant($this->tenant['org'], fn () => TaskBoard::query()->where('franchise_id', $this->tenant['franchise']->id)->first());
        $other = $this->signedInAs($this->tenant['admin'])->postJson('/api/v1/task-boards', ['name' => 'Elsewhere', 'visibility' => 'main'])->assertCreated()->json('data.id');
        $there = $this->signedInAs($this->tenant['admin'])->postJson('/api/v1/tasks', ['board_id' => $other, 'title' => 'Far'])->assertCreated()->json('data.id');
        $foreign = $this->signedInAs($this->tenant['admin'])->post("/api/v1/tasks/{$there}/updates",
            ['files' => [UploadedFile::fake()->create('far.pdf', 10, 'application/pdf')]], ['Accept' => 'application/json'])->json('data.attachments.0.id');
        $mine = $this->postUpdate(['files' => [UploadedFile::fake()->create('near.pdf', 10, 'application/pdf')]])->json('data.attachments.0.id');
        $col = $this->inTenant($this->tenant['org'], fn () => \App\Models\TaskColumn::query()->create(['board_id' => $board->id, 'name' => 'Docs', 'type' => 'files', 'position' => 5]));

        $this->signedInAs($this->tenant['admin'])->patchJson("/api/v1/tasks/{$this->taskId}", ['values' => [$col->id => [$foreign]]])->assertUnprocessable();
        $this->signedInAs($this->tenant['admin'])->patchJson("/api/v1/tasks/{$this->taskId}", ['values' => [$col->id => [$mine]]])->assertOk();
    }

    /** Row 72 (Merav 11-29): a duplicate carries its files, as copies of its own. */
    public function test_a_duplicated_task_gets_its_own_copies_of_the_files(): void
    {
        $this->postUpdate(['body' => 'Quote', 'files' => [UploadedFile::fake()->createWithContent('quote.pdf', 'QUOTE-BYTES')]])->assertCreated();
        $copyId = $this->signedInAs($this->tenant['admin'])->postJson("/api/v1/tasks/{$this->taskId}/copy", [])->assertCreated()->json('data.id');

        [$mine, $theirs] = $this->inTenant($this->tenant['org'], fn () => [
            Attachment::query()->whereIn('attachable_id', \App\Models\TaskUpdate::query()->where('task_id', $this->taskId)->select('id'))->sole(),
            Attachment::query()->whereIn('attachable_id', \App\Models\TaskUpdate::query()->where('task_id', $copyId)->select('id'))->sole(),
        ]);
        $this->assertSame('quote.pdf', $theirs->original_name);
        $this->assertNotSame($mine->path, $theirs->path, 'its own bytes, not a shared row');
        $this->assertSame('QUOTE-BYTES', Storage::disk($theirs->disk)->get($theirs->path));

        // Deleting the copy's file leaves the original's in place.
        $this->signedInAs($this->tenant['admin'])->deleteJson("/api/v1/attachments/{$theirs->id}")->assertSuccessful();
        Storage::disk($mine->disk)->assertExists($mine->path);
        $this->assertNotNull($this->inTenant($this->tenant['org'], fn () => Attachment::query()->find($mine->id)));
    }

    /** Row 72: "Duplicate this group" with its tasks copies their files too. */
    public function test_a_duplicated_group_copies_its_tasks_files(): void
    {
        $this->postUpdate(['files' => [UploadedFile::fake()->createWithContent('photo.jpg', 'PHOTO')]])->assertCreated();
        $task = $this->inTenant($this->tenant['org'], fn () => \App\Models\Task::query()->findOrFail($this->taskId));
        $this->signedInAs($this->tenant['admin'])->postJson("/api/v1/task-boards/{$task->board_id}/groups/{$task->group_id}/duplicate", ['with_items' => true])->assertCreated();

        $this->assertSame(2, $this->inTenant($this->tenant['org'], fn () => Attachment::query()->where('original_name', 'photo.jpg')->distinct()->count('path')));
    }

    public function test_a_text_file_never_opens_inline(): void
    {
        $id = $this->postUpdate(['files' => [UploadedFile::fake()->createWithContent('notes.txt', 'hello')]])
            ->assertCreated()->json('data.attachments.0.id');
        $res = $this->signedInAs($this->tenant['admin'])->get("/api/v1/attachments/{$id}?inline=1")->assertOk();
        $this->assertStringStartsWith('attachment', $res->headers->get('Content-Disposition'));
    }

    public function test_a_body_less_update_needs_a_file(): void
    {
        $this->postUpdate(['files' => [UploadedFile::fake()->image('a.jpg')]])->assertCreated()->assertJsonPath('data.body', '');
        $this->postUpdate([])->assertStatus(422)->assertJsonValidationErrors('body');
        $this->postUpdate(['body' => '   '])->assertStatus(422)->assertJsonValidationErrors('body');
    }

    public function test_too_big_too_many_and_wrong_type_are_refused(): void
    {
        $this->postUpdate(['files' => [UploadedFile::fake()->create('big.pdf', 25601, 'application/pdf')]])
            ->assertStatus(422)->assertJsonValidationErrors('files.0');
        $this->postUpdate(['files' => array_map(fn ($i) => UploadedFile::fake()->image("p$i.jpg"), range(1, 11))])
            ->assertStatus(422)->assertJsonValidationErrors('files');
        $this->postUpdate(['files' => [UploadedFile::fake()->createWithContent('x.html', '<script>1</script>')]])
            ->assertStatus(422)->assertJsonValidationErrors('files.0');
        $this->assertSame(0, $this->inTenant($this->tenant['org'], fn () => Attachment::query()->count()));
    }

    public function test_deleting_the_task_keeps_its_files(): void
    {
        $id = $this->postUpdate(['files' => [UploadedFile::fake()->image('keep.jpg')]])->assertCreated()->json('data.attachments.0.id');
        $this->signedInAs($this->tenant['admin'])->deleteJson("/api/v1/tasks/{$this->taskId}")->assertNoContent();
        $row = $this->inTenant($this->tenant['org'], fn () => Attachment::query()->find($id));
        $this->assertNotNull($row);
        Storage::disk($row->disk)->assertExists($row->path);
    }
}
