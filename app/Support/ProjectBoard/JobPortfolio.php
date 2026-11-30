<?php

namespace App\Support\ProjectBoard;

use App\Models\Attachment;
use App\Models\Job;

/**
 * Jose's PM flow (2026-11-23): photos taken while a board job is In Progress
 * become its before/after portfolio. The first one is the Before and each
 * later one an After, until someone relabels them. Pairs are in order: the
 * first Before with the first After, and so on. A pair reaches the website
 * only once a person confirms it shows no faces and no house numbers (the
 * inspection rule, Jose 2026-11-03), stamped on the After.
 */
final class JobPortfolio
{
    /** Labels a photo just added to [job] while it is In Progress on the board. */
    public static function label(Job $job, Attachment $photo): void
    {
        if (! DoneGate::onBoard($job) || ! str_contains(mb_strtolower((string) $job->status), 'progress')
            || ! str_starts_with((string) $photo->mime, 'image/')) {
            return;
        }
        $hasBefore = $job->attachments()->where('label', 'before')->whereKeyNot($photo->getKey())->exists();
        $photo->update(['label' => $hasBefore ? 'after' : 'before']);
    }

    /** @return list<array{label: string, before: Attachment, after: Attachment}> */
    public static function pairs(Job $job): array
    {
        $photos = $job->attachments()->whereIn('label', ['before', 'after'])->orderBy('created_at')->orderBy('id')->get();
        $before = $photos->where('label', 'before')->values();
        $after = $photos->where('label', 'after')->values();
        $pairs = [];
        foreach ($after as $i => $a) {
            if (($b = $before->get($i)) !== null) {
                $pairs[] = ['label' => ($job->job_type ?: 'Job').' '.($i + 1), 'before' => $b, 'after' => $a];
            }
        }

        return $pairs;
    }
}
