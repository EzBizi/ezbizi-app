<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\SocialConnection;
use App\Models\TaskUpdate;
use App\Models\User;
use App\Support\Social\SocialProvider;
use App\Support\Tasks\Monday\MondayClient;
use App\Support\Tasks\Monday\MondayImport;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Row 77 (Jose 11-30): Monday-imported updates with no author read "Somebody".
 * Each one's Monday creator is read back (100 a query; MondayClient waits out
 * Monday's budget) and set as the person here, by name then email, else kept
 * as the update's sender name. The rows are dumped before anything is written.
 */
class MondayUpdateAuthors extends Command
{
    protected $signature = 'ezbizi:monday-update-authors {--dry-run}';

    protected $description = 'Give Monday-imported updates with no author their Monday creator (row 77)';

    public function handle(TenantContext $tenant): int
    {
        $counts = ['mapped to users' => 0, 'labelled' => 0, 'still unknown' => 0];
        foreach (SocialConnection::query()->withoutGlobalScopes()->where('provider', SocialProvider::Monday->value)
            ->where('status', SocialConnection::STATUS_CONNECTED)->get() as $connection) {
            $api = MondayClient::for($connection);
            $org = Organization::query()->withoutGlobalScopes()->findOrFail($connection->organization_id);
            $tenant->run($org, function () use ($api, $org, &$counts) {
                $blank = fn () => TaskUpdate::query()->withTrashed()->where('organization_id', $org->id)
                    ->whereNull('user_id')->whereNull('sender_label')->where('external_ref', 'like', 'monday:%');
                if (! $this->option('dry-run')) {
                    $path = 'backups/row77-update-authors-'.$org->id.'-'.now()->format('Ymd-His').'.json';
                    Storage::disk('local')->put($path, $blank()->get(['id', 'user_id', 'sender_label', 'external_ref'])->toJson());
                    $this->line("Dumped to storage/app/{$path}");
                }
                $words = fn (?string $n) => implode(' ', array_filter(preg_split('/\s+/u', mb_strtolower(trim((string) $n))) ?: []));
                $users = User::query()->withoutGlobalScopes()->where('organization_id', $org->id)->get();
                $byName = $users->groupBy(fn (User $u) => $words($u->name));
                $byEmail = $users->keyBy(fn (User $u) => mb_strtolower((string) $u->email));
                $blank()->select(['id', 'external_ref'])->chunkById(100, function ($rows) use ($api, $words, $byName, $byEmail, &$counts) {
                    $ids = $files = $replies = [];
                    foreach ($rows as $r) {
                        $ref = substr((string) $r->external_ref, 7);
                        $parts = explode('.', $ref);
                        if (str_starts_with($ref, 'files.')) {
                            $files[$r->id] = $parts[1];
                        } elseif (count($parts) === 2) {
                            // A reply: "parent.replyId", or (the 11-03 run) "parent.position" by time.
                            $replies[$r->id] = $parts;
                        } else {
                            $ids[$r->id] = $ref;
                        }
                    }
                    $who = [];
                    if ($ids !== []) {
                        foreach ($api->query('query($i:[ID!]){ updates(ids:$i, limit:100) { id creator { name email } } }', ['i' => array_values(array_unique($ids))])['updates'] ?? [] as $u) {
                            $who['u'.$u['id']] = $u['creator'] ?? null;
                        }
                    }
                    if ($files !== []) {
                        foreach ($api->query('query($i:[ID!]){ items(ids:$i, limit:100) { id creator { name email } } }', ['i' => array_values(array_unique($files))])['items'] ?? [] as $it) {
                            $who['f'.$it['id']] = $it['creator'] ?? null;
                        }
                    }
                    if ($replies !== []) {
                        $parents = array_values(array_unique(array_column($replies, 0)));
                        foreach ($api->query('query($i:[ID!]){ updates(ids:$i, limit:100) { id replies { id created_at creator { name email } } } }', ['i' => $parents])['updates'] ?? [] as $u) {
                            $list = $u['replies'] ?? [];
                            usort($list, fn ($a, $b) => strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? '')));
                            foreach ($list as $i => $rep) {
                                $who['r'.$u['id'].'.'.$rep['id']] = $rep['creator'] ?? null;
                                $who['r'.$u['id'].'.'.$i] = $rep['creator'] ?? null;
                            }
                        }
                    }
                    foreach ($rows as $r) {
                        $c = match (true) {
                            isset($files[$r->id]) => $who['f'.$files[$r->id]] ?? null,
                            isset($replies[$r->id]) => $who['r'.implode('.', $replies[$r->id])] ?? null,
                            default => $who['u'.$ids[$r->id]] ?? null,
                        };
                        $named = $byName[$words($c['name'] ?? null)] ?? collect();
                        $user = ($named->count() === 1 ? $named->first() : null) ?? $byEmail[mb_strtolower(trim((string) ($c['email'] ?? '')))] ?? null;
                        $label = $user === null ? MondayImport::mondaySender($c['name'] ?? null, $c['email'] ?? null) : null;
                        $counts[$user !== null ? 'mapped to users' : ($label !== null ? 'labelled' : 'still unknown')]++;
                        if (! $this->option('dry-run') && ($user !== null || $label !== null)) {
                            TaskUpdate::query()->withTrashed()->whereKey($r->id)->update(['user_id' => $user?->id, 'sender_label' => $label]);
                        }
                    }
                });
            });
        }
        foreach ($counts as $k => $n) {
            $this->line("{$k}: {$n}");
        }

        return self::SUCCESS;
    }
}
