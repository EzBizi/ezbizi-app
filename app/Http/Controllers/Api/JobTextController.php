<?php

namespace App\Http\Controllers\Api;

use App\Models\Job;
use App\Support\Automations\EventEmitter;
use App\Support\Field\JobText;
use App\Support\Phone\PhoneTexts;
use App\Support\Phone\TextingLine;
use App\Support\Phone\TextRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Field › Text templates on a job (Eve, 2026-12-03, EzAI 01a23ca6). */
class JobTextController extends Controller
{
    /** What Send Job would text, without sending: the button's preview. */
    public function preview(Job $job): JsonResponse
    {
        $this->authorize('update', $job);

        return response()->json(['data' => [
            'body' => JobText::render($job),
            'tech' => $job->tech_assigned,
            'to' => JobText::techPhone($job),
        ]]);
    }

    /** Send Job: the work order to the job's technician by text. */
    public function send(Job $job, PhoneTexts $texts): JsonResponse
    {
        $this->authorize('update', $job);

        if ($job->technician_user_id === null) {
            return response()->json(['message' => 'Nobody is assigned to this job yet, so nothing was sent.'], 422);
        }
        $to = JobText::techPhone($job);
        if ($to === null) {
            return response()->json(['message' => "{$job->tech_assigned} has no mobile number on their profile, so nothing was sent."], 422);
        }
        $line = TextingLine::for($job->franchise_id, $job->franchise?->company_id);
        if ($line === null) {
            return response()->json(['message' => TextingLine::UNSET], 422);
        }
        $body = JobText::render($job);

        try {
            $texts->send($line, $to, $body);
        } catch (TextRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => ['sent_to' => $job->tech_assigned, 'body' => $body]]);
    }

    /** Running late: the customer's Running late text (Customer messages), via its trigger. */
    public function runningLate(Request $request, Job $job, EventEmitter $events): JsonResponse
    {
        $this->authorize('update', $job);
        $minutes = (int) $request->validate(['minutes' => ['required', 'integer', 'min:1', 'max:600']])['minutes'];

        $events->emit('job.running_late', $job, ['after' => ['late_value' => $minutes]]);

        return response()->json(['data' => ['late_value' => $minutes]]);
    }
}
