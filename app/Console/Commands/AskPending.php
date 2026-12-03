<?php

namespace App\Console\Commands;

use App\Models\AskThread;
use Illuminate\Console\Command;

/** EzAI Build threads waiting on the EzBizi team (Jose 12-02): a user message newer than the last team reply. */
class AskPending extends Command
{
    protected $signature = 'ask:pending {--json}';

    protected $description = 'EzAI threads with user messages the EzBizi team has not answered';

    public function handle(): int
    {
        // Only EzBizi's own organization reaches the team (AskThread::relayed; Jose 12-03, security).
        $rows = AskThread::relayed()->where('mode', AskThread::BUILD)
            ->with(['user' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'name')])->oldest('updated_at')->get()
            ->map(function (AskThread $t) {
                $msgs = collect($t->messages);
                $lastTeam = $msgs->keys()->filter(fn ($i) => $msgs[$i]['role'] === 'team')->last() ?? -1;
                $new = $msgs->slice($lastTeam + 1)->where('role', 'user')->values();
                if ($new->isEmpty()) {
                    return null;
                }

                return [
                    'thread' => $t->id,
                    'asker' => $t->user?->name,
                    'org' => $t->organization_id,
                    'status' => $t->status,
                    'messages' => $new->map(fn ($m) => [
                        'id' => $m['id'],
                        'text' => $m['body'],
                        'attachments' => array_map(fn ($f, $i) => ['id' => "{$t->id}:{$m['id']}:{$i}", 'name' => $f['name'], 'path' => $f['path']],
                            $m['files'] ?? [], array_keys($m['files'] ?? [])),
                        'created_at' => $m['at'],
                    ])->all(),
                ];
            })->filter()->values();

        if ($this->option('json')) {
            $this->line(json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        foreach ($rows as $r) {
            $this->line("{$r['thread']}  {$r['asker']}  [".($r['status'] ?? '-').']');
            foreach ($r['messages'] as $m) {
                $this->line("  {$m['created_at']}  {$m['text']}".($m['attachments'] ? '  +'.count($m['attachments']).' file(s)' : ''));
            }
        }
        $this->info($rows->count().' waiting.');

        return self::SUCCESS;
    }
}
