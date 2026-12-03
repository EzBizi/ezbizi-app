<?php

namespace App\Console\Commands;

use App\Models\AskThread;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Where an EzAI attachment lives, so the team can copy it and look (id from ask:pending: thread:message:index). */
class AskAttachment extends Command
{
    protected $signature = 'ask:attachment {id}';

    protected $description = 'Print the storage path of an EzAI attachment';

    public function handle(): int
    {
        [$thread, $message, $index] = array_pad(explode(':', (string) $this->argument('id')), 3, null);
        $t = AskThread::relayed()
            ->find($thread);   // only EzBizi's own organization (Jose 12-03, security)
        $f = $t ? (collect($t->messages)->firstWhere('id', $message)['files'][(int) $index] ?? null) : null;
        if ($f === null) {
            $this->error('No such attachment.');

            return self::FAILURE;
        }
        $disk = Storage::disk($f['disk']);
        $this->line(method_exists($disk, 'path') && config("filesystems.disks.{$f['disk']}.driver") === 'local' ? $disk->path($f['path']) : "{$f['disk']}:{$f['path']}");

        return self::SUCCESS;
    }
}
