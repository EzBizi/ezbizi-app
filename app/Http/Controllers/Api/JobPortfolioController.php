<?php

namespace App\Http\Controllers\Api;

use App\Models\Attachment;
use App\Models\Job;
use App\Support\Audit\AuditLogger;
use App\Support\ProjectBoard\JobPortfolio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A job's before/after photos (Jose's PM flow, 2026-11-23): relabel one, and
 * put a pair on the website or take it off, as the inspection pairs do.
 */
class JobPortfolioController extends Controller
{
    /** GET /api/v1/jobs/{job}/portfolio */
    public function index(Job $job): JsonResponse
    {
        $this->authorize('view', $job);

        return response()->json(['data' => array_map(fn (array $p) => [
            'label' => $p['label'], 'before_id' => $p['before']->id, 'after_id' => $p['after']->id,
            'approved_at' => $p['after']->web_approved_at,
        ], JobPortfolio::pairs($job))]);
    }

    /** PATCH /api/v1/jobs/{job}/photos/{attachment} {label: before|after|null} */
    public function label(Request $request, Job $job, Attachment $attachment, AuditLogger $audit): JsonResponse
    {
        $this->authorize('update', $job);
        $this->own($job, $attachment);
        $in = $request->validate(['label' => ['present', 'nullable', 'in:before,after']]);
        $attachment->update(['label' => $in['label']]);
        if ($in['label'] !== 'after') {
            $attachment->forceFill(['web_approved_at' => null])->save();
        }
        $audit->log('job.photo_labelled', $job, metadata: ['photo' => $attachment->id, 'label' => $in['label']]);

        return response()->json(['data' => $attachment->fresh()->present()]);
    }

    /** POST /api/v1/jobs/{job}/photos/{attachment}/web {privacy_checked}: the pair this After closes goes on the website. */
    public function approve(Request $request, Job $job, Attachment $attachment, AuditLogger $audit): JsonResponse
    {
        $this->authorize('update', $job);
        $this->own($job, $attachment);
        $request->validate(['privacy_checked' => ['accepted']], [
            'privacy_checked.accepted' => 'Confirm the photos show no faces and no house numbers.',
        ]);

        return $this->stamp($job, $attachment, now(), $audit, 'job.before_after.approved');
    }

    /** DELETE /api/v1/jobs/{job}/photos/{attachment}/web */
    public function withdraw(Job $job, Attachment $attachment, AuditLogger $audit): JsonResponse
    {
        $this->authorize('update', $job);
        $this->own($job, $attachment);

        return $this->stamp($job, $attachment, null, $audit, 'job.before_after.withdrawn');
    }

    private function own(Job $job, Attachment $attachment): void
    {
        abort_unless($attachment->attachable_type === $job->getMorphClass() && $attachment->attachable_id === $job->id, 404);
    }

    private function stamp(Job $job, Attachment $after, $at, AuditLogger $audit, string $action): JsonResponse
    {
        $pair = collect(JobPortfolio::pairs($job))->first(fn (array $p) => $p['after']->id === $after->id);
        abort_if($pair === null, 422, 'Only an After photo with a Before to pair with goes on the website.');
        $after->forceFill(['web_approved_at' => $at])->save();
        $audit->log($action, $job, metadata: ['after' => $after->id, 'before' => $pair['before']->id]);

        return response()->json(['data' => ['id' => $after->id, 'approved_at' => $after->web_approved_at]]);
    }
}
