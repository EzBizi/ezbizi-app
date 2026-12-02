<?php

namespace App\Console\Commands;

use App\Models\AskThread;
use App\Models\Organization;
use App\Support\Notifications\NotificationDispatcher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** The EzBizi team answers inside an Ez AI thread (Jose 12-02): a "team" message, a status, a notification. */
class AskReply extends Command
{
    protected $signature = 'ask:reply {thread} {status : received|building|merged|live|needs_jose} {message} {--release= : 0.0.NNNN, for merged/live}';

    protected $description = 'Post the EzBizi team\'s reply and status to an Ez AI thread and notify the asker';

    public function handle(): int
    {
        $status = (string) $this->argument('status');
        if (! in_array($status, AskThread::STATUSES, true)) {
            $this->error('Status must be one of: '.implode(', ', AskThread::STATUSES));

            return self::INVALID;
        }
        $text = trim((string) $this->argument('message'));
        if ($text === '') {
            $this->error('Write the message.');

            return self::INVALID;
        }
        $t = AskThread::query()->withoutGlobalScopes()->find($this->argument('thread'));
        if ($t === null) {
            $this->error('No such thread.');

            return self::FAILURE;
        }

        app(TenantContext::class)->run(Organization::findOrFail($t->organization_id), function () use ($t, $status, $text) {
            $messages = $t->messages;
            $messages[] = ['id' => (string) Str::uuid(), 'role' => 'team', 'body' => $text, 'cites' => [], 'files' => [], 'at' => now()->toIso8601String()];
            $t->update(['messages' => $messages, 'status' => $status,
                'release_version' => $this->option('release') ?: ($status === 'received' ? null : $t->release_version)]);

            app(NotificationDispatcher::class)->dispatch(
                title: 'EzBizi team replied: '.Str::limit($t->title, 60),
                body: Str::limit($text, 200),
                subject: $t,
                source: 'ask_ezbizi',
                userIds: [(string) $t->user_id],
            );
        });
        $this->info("Replied on {$t->id} ({$status}).");

        return self::SUCCESS;
    }
}
