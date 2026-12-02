<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Api\Controller;
use App\Models\Customer;
use App\Models\Job;
use App\Support\Memberships\CustomerLinks;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

/**
 * EzClient (Jose, 2026-12-02): a customer's own job, opened by the signed,
 * expiring token their confirmation text carries. No login. The token holds
 * ids only; a wrong, forged or expired one is a plain 404, the same answer.
 * Branded as the company that booked it, never EzBizi.
 */
class ClientJobController extends Controller
{
    public function show(string $token): JsonResponse
    {
        $customerId = CustomerLinks::customerId($token);
        $jobId = CustomerLinks::jobId($token);
        $owner = $customerId && $jobId ? Customer::query()->withoutGlobalScopes()->find($customerId) : null;
        abort_if($owner === null, 404);

        return app(TenantContext::class)->run($owner->organization, function () use ($customerId, $jobId) {
            $job = Job::query()->with('franchise.company')->whereKey($jobId)->where('customer_id', $customerId)->firstOrFail();

            return response()->json(['data' => [
                'brand' => $job->franchise?->company?->name ?? $job->franchise?->name,
                'number' => $job->number,
                'title' => $job->title,
                'status' => Job::labelFor((string) $job->status, $job->franchise ?? $job),
                'scheduled_for' => $job->scheduled_for?->toIso8601String(),
                'all_day' => (bool) $job->all_day,
                // First name only: the customer meets the tech, they need no more.
                'technician' => strtok((string) $job->technician_name, ' ') ?: null,
            ]]);
        });
    }
}
