<?php

namespace App\Http\Controllers\Api\Phone;

use App\Http\Controllers\Api\Controller;
use App\Models\Job;
use App\Support\Phone\CallMasking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/jobs/{job}/masked-call (Eve, EzAI 01a23ca9, 12-03).
 *
 * "Call client" for a masked technician: the masking line and the job's
 * extension, never the customer's number. 404 when this person is not
 * masked, so the screen shows the ordinary number instead.
 */
class MaskedCallController extends Controller
{
    public function __invoke(Request $request, Job $job): JsonResponse
    {
        $this->authorize('view', $job);

        $line = CallMasking::lineFor($request->user());
        abort_if($line === null, 404, 'Call masking is not on for you.');

        $ext = CallMasking::extensionFor($job);

        return response()->json(['data' => [
            'line' => $line->e164,
            'extension' => $ext,
            // tel: with two pauses, then the digits the line asks for.
            'dial' => $line->e164.',,'.$ext,
        ]]);
    }
}
