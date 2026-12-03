<?php

namespace App\Console\Commands;

use App\Models\AskThread;
use App\Models\Organization;
use App\Support\Notifications\NotificationDispatcher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** The EzBizi team answers inside an EzAI thread (Jose 12-02): a "team" message, a status, a notification. */
class AskReply extends Command
{
    protected $signature = 'ask:reply {thread} {status : received|building|merged|live|needs_jose} {message} {--release= : 0.0.NNNN, for merged/live} {--file=* : html, png, jpg, gif, webp or pdf: shown in the thread and its Outputs panel}';

    protected $description = 'Post the EzBizi team\'s reply and status to an EzAI thread and notify the asker';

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
        // A preview for the asker (Jose 12-02: "html previews in the chat for how stuff will look").
        $kinds = ['html' => 'text/html', 'htm' => 'text/html', 'png' => 'image/png', 'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'pdf' => 'application/pdf'];
        foreach ((array) $this->option('file') as $f) {
            $ext = strtolower(pathinfo((string) $f, PATHINFO_EXTENSION));
            if (! is_file((string) $f) || ! isset($kinds[$ext]) || filesize((string) $f) > 10 * 1024 * 1024) {
                $this->error("{$f}: an existing html, png, jpg, gif, webp or pdf file of at most 10 MB.");

                return self::INVALID;
            }
        }
        $t = AskThread::relayed()
            ->find($this->argument('thread'));   // only EzBizi's own organization (Jose 12-03, security)
        if ($t === null) {
            $this->error('No such thread.');

            return self::FAILURE;
        }

        app(TenantContext::class)->run(Organization::findOrFail($t->organization_id), function () use ($t, $status, $text, $kinds) {
            $store = app(\App\Support\Files\FileStore::class);
            $disk = $store->defaultDisk();
            $files = array_map(function ($f) use ($store, $disk, $kinds, $t) {
                $ext = strtolower(pathinfo((string) $f, PATHINFO_EXTENSION));

                return ['name' => mb_substr(basename((string) $f), 0, 255), 'mime' => $kinds[$ext], 'size' => (int) filesize((string) $f), 'disk' => $disk,
                    'path' => $store->putContents((string) file_get_contents((string) $f), $store->directoryFor('suggestions', $t->organization_id), $ext, $disk)];
            }, (array) $this->option('file'));
            $messages = $t->messages;
            $messages[] = ['id' => (string) Str::uuid(), 'role' => 'team', 'body' => $text, 'cites' => [], 'files' => $files, 'at' => now()->toIso8601String()];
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
