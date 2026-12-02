<?php

namespace App\Support\ProjectBoard;

use App\Models\Job;
use App\Models\JobPart;
use App\Support\Jobs\ProjectCosts;

/**
 * Jose's PM flow (2026-11-23): a Project Management job is set Done only
 * when every step is met: its parts are in, its Project costs are entered,
 * and the PM signed off the quality review and the job's financials. A job
 * not on the board (no deposit tag) is not held by any of this.
 */
final class DoneGate
{
    public const TAG = 'DEPOSIT RECEIVED';

    public const STEPS = ['quality' => 'Quality review', 'financials' => 'Financials review'];

    public static function onBoard(Job $job): bool
    {
        return collect((array) ($job->tags ?? []))->contains(fn ($t) => mb_strtoupper(trim((string) $t)) === self::TAG);
    }

    /** What still stands between the job and Done, in words; empty when nothing does. */
    public static function missing(Job $job): array
    {
        $missing = ProjectCosts::missing($job);
        if (! self::onBoard($job)) {
            return $missing;
        }
        if (JobPart::query()->where('job_id', $job->id)->where('kind', '!=', 'stock')->whereNull('received_at')->exists()) {
            $missing[] = 'every part received';
        }
        foreach (self::STEPS as $step => $words) {
            if (empty(((array) ($job->pm_review ?? []))[$step]['at'] ?? null)) {
                $missing[] = 'the '.mb_strtolower($words);
            }
        }

        return $missing;
    }
}
