<?php

namespace App\Console\Commands;

use App\Jobs\PushBoardMembers;
use App\Models\MondayOutboxEntry;
use App\Models\Organization;
use App\Models\SocialConnection;
use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\TaskBoard;
use App\Models\TaskGroup;
use App\Support\Tasks\ColumnConverter;
use App\Support\Tasks\Monday\MondayBoardReader;
use App\Support\Tasks\Monday\MondayClient;
use App\Support\Tasks\Monday\MondayOutbox;
use App\Support\Tasks\Monday\MondaySync;
use App\Support\Tasks\TaskWriter;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Jose 11-18: "it should be full sync, that means everything must be mirrored".
 * Per mirrored board: groups and tasks on one side only, tasks moved here
 * but not there, items gone on Monday. --fix queues ours for Monday (create,
 * move), imports Monday's here, and deletes here what Monday removed.
 * ponytail: compares existence (groups, items, subitems), not every value
 * and owner; add a value diff when a drift in values is seen.
 */
class MondayParity extends Command
{
    protected $signature = 'ezbizi:monday-parity {--fix : queue what Monday lacks, import what we lack} {--groups-only : with --fix, only settle which group an item is in} {--boards= : only these boards, by name, comma separated} {--gone : with --groups-only, also trash what Monday says is archived or deleted} {--max-items= : skip boards holding more Monday items than this (by our own count)} {--values : also compare each column value here with Monday (open tasks); with --fix, queue the ones Monday lacks or differs on} {--done : with --values, finished tasks too}';

    protected $description = 'Compare every Monday-mirrored board with Monday: what exists on one side only';

    public function handle(TenantContext $tenant, MondaySync $sync): int
    {
        $drift = 0;
        $skipped = [];
        foreach (SocialConnection::query()->withoutGlobalScopes()->where('provider', 'monday')
            ->where('status', SocialConnection::STATUS_CONNECTED)->get() as $connection) {
            $org = Organization::query()->withoutGlobalScopes()->findOrFail($connection->organization_id);
            $reader = new MondayBoardReader(MondayClient::for($connection));
            $missingThere = $tenant->run($org, function () use ($reader, $connection, &$drift, &$skipped) {
                $boards = TaskBoard::query()->where('external_ref', 'like', 'monday:%')->whereNull('archived_at')
                    // Names, comma separated; a name with % is a LIKE pattern ("%Project Management%").
                    ->when($this->option('boards'), fn ($q, $names) => $q->where(function ($w) use ($names) {
                        foreach (array_map('trim', explode(',', $names)) as $n) {
                            str_contains($n, '%') ? $w->orWhere('name', 'like', $n) : $w->orWhere('name', $n);
                        }
                    }))
                    ->orderBy('name')->get()
                    // The 30-minute run leaves the big boards (NW, ~24k) to the nightly one, out loud
                    // (desk 12-04: IL at 2,117 was skipped silently). Live tasks only: the trash is not the board.
                    // ponytail: a cap; when a board nears it, page the board instead of raising it again.
                    ->when($this->option('max-items'), function ($c, $max) use (&$skipped) {
                        return $c->filter(function ($b) use ($max, &$skipped) {
                        $n = Task::query()->where('board_id', $b->id)->where('external_ref', 'like', 'monday:%')->count();
                        if ($n <= (int) $max) {
                            return true;
                        }
                        $skipped[] = "{$b->name} ({$n})";

                        return false;
                    });
                    });
                // Every live Monday item, by board: an item here on another board was moved here, one on no board is gone there.
                $where = [];
                $groupOf = [];
                foreach ($boards as $board) {
                    foreach ($reader->itemGroups(substr((string) $board->external_ref, 7)) as $id => $groupTitle) {
                        $where[(string) $id] = $board->id;
                        $groupOf[(string) $id] = mb_strtolower(trim($groupTitle));
                    }
                }
                $queue = [];
                foreach ($boards as $board) {
                    $mondayId = substr((string) $board->external_ref, 7);
                    $meta = $reader->board($mondayId);
                    $mondayGroups = array_map(fn ($g) => mb_strtolower(trim($g['name'])), $meta['groups']);
                    $renamed = trim($meta['name']) !== trim($board->name) ? 1 : 0;
                    // The 30-minute (groups-only) run spends nothing on members.
                    $people = $this->option('groups-only') ? null : PushBoardMembers::diff($board, $reader, $connection);
                    $members = $people === null ? 0 : count($people['add']) + count($people['remove']);
                    $groupsHere = TaskGroup::query()->where('board_id', $board->id)->whereIn('id', Task::query()->where('board_id', $board->id)->select('group_id'))->pluck('name')
                        ->filter(fn ($n) => ! in_array(mb_strtolower(trim($n)), $mondayGroups, true))->values()->all();

                    $ours = Task::query()->withTrashed()->with('group:id,name')->where('board_id', $board->id)->whereNull('parent_task_id')
                        ->where('external_ref', 'like', 'monday:%')->get(['id', 'board_id', 'group_id', 'external_ref', 'deleted_at', 'updated_at', 'external_synced_at']);
                    $known = Task::query()->withTrashed()->where('external_ref', 'like', 'monday:%')->pluck('external_ref')->map(fn ($r) => substr($r, 7))->flip();
                    $onlyMonday = array_keys(array_filter($where, fn ($b, $id) => $b === $board->id && ! $known->has((string) $id), ARRAY_FILTER_USE_BOTH));
                    $live = $ours->whereNull('deleted_at');
                    $moved = $live->filter(fn ($t) => isset($where[substr($t->external_ref, 7)]) && $where[substr($t->external_ref, 7)] !== $board->id)->pluck('id')->all();
                    // Same item, different group: the later side wins (ours newer: pushed; Monday's: re-read).
                    $regroup = $live->filter(fn ($t) => ($where[substr($t->external_ref, 7)] ?? null) === $board->id
                        && $groupOf[substr($t->external_ref, 7)] !== mb_strtolower(trim((string) $t->group?->name)));
                    $pushGroup = $regroup->filter(fn ($t) => $t->external_synced_at === null || $t->updated_at->greaterThan($t->external_synced_at))->pluck('id')->all();
                    $pullGroup = $regroup->reject(fn ($t) => in_array($t->id, $pushGroup, true))->map(fn ($t) => substr($t->external_ref, 7))->values()->all();
                    $gone = $live->filter(fn ($t) => ! isset($where[substr($t->external_ref, 7)]));
                    // Missing from the board listing is not proof (desk 11-18: an active NW item was missed):
                    // only an item Monday itself says is archived or deleted counts as gone.
                    if ($gone->isNotEmpty()) {
                        $states = $reader->statesOf($gone->map(fn ($t) => substr($t->external_ref, 7))->all());
                        $gone = $gone->filter(fn ($t) => in_array($states[substr($t->external_ref, 7)] ?? 'gone', ['archived', 'deleted', 'gone'], true));
                    }
                    $gone = $gone->pluck('id')->all();
                    if ($this->option('fix') && $this->option('gone')) {
                        $this->dropGroupsGoneOnMonday($board, array_column($meta['groups'], 'monday_id'), $gone);
                    }
                    $onlyHere = Task::query()->where('board_id', $board->id)->whereNull('external_ref')->where('sensitive', false)->get();

                    $values = $this->option('values') ? $this->valueDrift($reader, $board, $mondayId, (bool) $this->option('fix')) : 0;
                    $n = $values + count($groupsHere) + count($onlyMonday) + $onlyHere->count() + count($moved) + count($gone) + $regroup->count() + $renamed + $members;
                    $drift += $n;
                    $this->line(sprintf('%s: groups only here %d, tasks only here %d, items only on Monday %d, moved here not there %d, gone on Monday %d, in another group %d, name differs %d, members differ %d'.($this->option('values') ? ', values differ %d' : ''),
                        $board->name, count($groupsHere), $onlyHere->count(), count($onlyMonday), count($moved), count($gone), $regroup->count(), $renamed, $members, $values));
                    $queue[$mondayId] = ['here' => $onlyHere, 'monday' => array_map('strval', $onlyMonday), 'moved' => $this->option('groups-only') ? $pushGroup : [...$moved, ...$pushGroup], 'gone' => $gone, 'pull' => $pullGroup, 'board' => $board->id, 'name' => $renamed ? trim($meta['name']) : null, 'members' => $members];
                }

                return $queue;
            });

            if ($this->option('fix')) {
                foreach ($missingThere as $mondayId => $gap) {
                    if ($this->option('groups-only')) {
                        // Every 30 minutes (desk 11-18): which group, nothing else; Monday's moves first.
                        $gap = ['here' => collect(), 'monday' => [], 'name' => null] + ($this->option('gone') ? [] : ['gone' => []]) + $gap;
                    }
                    if (($gap['members'] ?? 0) > 0 && ! $this->option('groups-only')) {
                        PushBoardMembers::dispatch((string) $gap['board']);
                    }
                    $tenant->run($org, function () use ($gap) {
                        if ($gap['name'] !== null) { // Monday's name wins (desk 11-18)
                            TaskBoard::query()->whereKey($gap['board'])->update(['name' => mb_substr($gap['name'], 0, 255)]);
                        }
                        // Parents first, so a subtask finds its parent's item.
                        foreach ($gap['here']->sortBy(fn (Task $t) => $t->parent_task_id === null ? 0 : 1) as $task) {
                            app(MondayOutbox::class)->record($task, ['create']);
                        }
                        foreach (Task::query()->whereIn('id', $gap['moved'])->get() as $task) {
                            app(MondayOutbox::class)->record($task, ['group']); // the push moves the item to this board
                        }
                        // Archived or deleted on Monday: deleted here too (restorable), never sent back.
                        TaskWriter::bulk(function (TaskWriter $w) use ($gap) { // no events, no outbox
                            foreach (Task::query()->whereIn('id', $gap['gone'])->get() as $task) {
                                $w->delete($task, null);
                                TaskActivity::query()->create(['organization_id' => $task->organization_id, 'task_id' => $task->id, 'user_id' => null,
                                    'field' => 'monday_sync', 'label' => 'Monday sync', 'from' => null, 'to' => 'Moved to trash: no longer on Monday (parity check).']);
                            }
                        });
                    });
                    if ($gap['monday'] !== [] || $gap['pull'] !== []) {
                        $sync->run($connection, only: [(string) $mondayId], items: [...$gap['monday'], ...$gap['pull']], reapply: true);
                    }
                }
            }
        }

        if ($skipped !== []) {
            $line = 'Skipped '.count($skipped).' boards over the cap of '.$this->option('max-items').': '.implode(', ', $skipped);
            $this->warn($line);
            Log::warning('monday-parity: '.$line);
        }
        $this->info("Drift: {$drift}".($this->option('fix') ? ' (queued and imported)' : ''));
        if ($drift > 0) {
            Log::warning('Monday parity: drift', ['count' => $drift]);
        }

        return $drift > 0 && ! $this->option('fix') ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Tasks here whose column value Monday does not show (desk 11-19: Client name and Phone
     * filled here, empty on Monday, and no check could see it). Compared as a person reads
     * them, by column title; a value Monday has no column for is not counted. With --fix,
     * each task gets one deferred outbox row naming the columns that differ.
     */
    /**
     * Desk 11-24 (Eve deleted NW's "Open Tasks" on Monday): a Monday group no
     * longer there is removed here once it holds no live task besides those
     * leaving with it. Its archived and leaving tasks first move to the board's
     * last group, so the delete never cascades them away; the name is kept on
     * the board so nothing makes the group again.
     *
     * @param  list<string>  $mondayGroupIds
     * @param  list<string>  $leaving  tasks this run archives as gone on Monday
     */
    private function dropGroupsGoneOnMonday(TaskBoard $board, array $mondayGroupIds, array $leaving): void
    {
        foreach (TaskGroup::query()->where('board_id', $board->id)->where('external_ref', 'like', 'monday:%')->get() as $group) {
            if (in_array(substr((string) $group->external_ref, 7), $mondayGroupIds, true)
                || Task::query()->where('group_id', $group->id)->whereNotIn('id', $leaving)->exists()) {
                continue;
            }
            $home = TaskGroup::query()->where('board_id', $board->id)->whereKeyNot($group->id)->orderByDesc('position')->first();
            if ($home === null) {
                continue;
            }
            Task::query()->withTrashed()->where('group_id', $group->id)->update(['group_id' => $home->id]);
            $settings = (array) ($board->builtin_columns ?? []);
            $settings['_monday_deleted_groups'] = array_values(array_unique([...($settings['_monday_deleted_groups'] ?? []), mb_strtolower(trim($group->name))]));
            $board->forceFill(['builtin_columns' => $settings])->saveQuietly();
            $group->delete();
            $this->line("  {$board->name}: group \"{$group->name}\" deleted on Monday, removed here");
        }
    }

    private function valueDrift(MondayBoardReader $reader, TaskBoard $board, string $mondayId, bool $fix): int
    {
        $there = $reader->valuesByItem($mondayId);
        // A person with no Monday account (most technicians) cannot be shown there: not drift (desk 11-25: 180 of 181).
        $onMonday = array_flip(array_map(fn ($u) => mb_strtolower(trim((string) $u['name'])), $reader->users()));
        $norm = function (?string $s, string $type): string {
            $s = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $s)));
            if (in_array($type, ['person', 'people', 'tags', 'dropdown'], true)) {
                $parts = array_filter(array_map('trim', explode(',', $s)));
                sort($parts);
                $s = implode(',', $parts);
            }
            if ($type === 'date') {
                $s = substr($s, 0, 10);
            }
            if ($type === 'checkbox') {
                $s = in_array($s, ['v', 'yes', 'true', '1'], true) ? 'yes' : ''; // Monday's text for a ticked box is "v"
            }

            return $s;
        };
        $tasks = Task::query()->where('board_id', $board->id)->whereNull('parent_task_id')->where('external_ref', 'like', 'monday:%')
            ->when(! $this->option('done'), fn ($q) => $q->whereNull('completed_at'))
            // A sensitive task is never sent to Monday, by design (desk 11-25): not drift.
            ->where('sensitive', false)
            ->with(['values.column', 'statusRow'])->get();
        $n = 0;
        foreach ($tasks as $task) {
            $item = $there[substr((string) $task->external_ref, 7)] ?? null;
            if ($item === null) {
                continue; // not on this board there: the item checks above report it
            }
            $kinds = [];
            foreach ($task->values as $v) {
                if ($v->column === null || in_array($v->column->type, ['timeline', 'link'], true)) {
                    continue; // ponytail: Monday writes these as other text ("Nov 17 - 23", the url), not a different value
                }
                $title = mb_strtolower(trim($v->column->name));
                if (! array_key_exists($title, $item)) {
                    continue;
                }
                $words = ColumnConverter::words($v->column, $v);
                if (in_array($v->column->type, ['person', 'people'], true)) {
                    $words = implode(', ', array_filter(array_map('trim', explode(',', (string) $words)), fn ($n) => isset($onMonday[mb_strtolower($n)])));
                }
                $here = $norm($words, $v->column->type);
                if ($here !== '' && $here !== $norm($item[$title], $v->column->type)) {
                    $kinds[] = 'values:'.$v->column_id;
                }
            }
            // The status too (desk 11-20: Monday blank where we hold "Not started").
            if (array_key_exists('status', $item) && $task->statusRow !== null
                && mb_strtolower(trim($item['status'])) !== mb_strtolower(trim((string) $task->statusRow->name))) {
                $kinds[] = 'status';
            }
            if ($kinds === []) {
                continue;
            }
            $n++;
            if ($fix) {
                // Deferred: live rows go first (desk 11-18).
                MondayOutboxEntry::query()->create(['organization_id' => $task->organization_id, 'task_id' => $task->id,
                    'kinds' => $kinds, 'backfill' => true, 'changed_at' => now(), 'available_at' => now()->addMinutes(10)]);
            }
        }

        return $n;
    }
}
