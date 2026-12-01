<?php

namespace App\Support\CustomerExperience;

use App\Models\Customer;
use App\Models\Job;
use App\Models\Lead;
use App\Models\Review;
use Illuminate\Support\Carbon;

/**
 * The job a complaint is about, found when it opens (Automations, 2026-12-01: the
 * "Complaint" job tag reads the lead's or review's job_id). The customer's most recent
 * job scheduled in the 90 days before the complaint (or the day after): a call by the
 * customer's phone, a review by the customer already matched to it. Only an empty
 * job_id is filled; a lead's link says `job_matched_by = complaint`.
 */
final class ComplaintJobMatch
{
    private const BEFORE_DAYS = 90;

    public static function fill(Lead|Review $subject, Carbon $at): void
    {
        if ($subject->job_id !== null) {
            return;
        }
        $customers = $subject instanceof Review
            ? array_filter([$subject->customer_id])
            : self::byPhone((string) ($subject->phone_digits ?? $subject->phone));
        if ($customers === []) {
            return;
        }
        $job = Job::query()->whereIn('customer_id', $customers)
            ->whereRaw('COALESCE(scheduled_for, created_at) BETWEEN ? AND ?', [$at->copy()->subDays(self::BEFORE_DAYS), $at->copy()->addDay()])
            ->orderByRaw('COALESCE(scheduled_for, created_at) DESC')->value('id');
        if ($job === null) {
            return;
        }
        $subject->forceFill(['job_id' => $job] + ($subject instanceof Lead ? ['job_matched_by' => 'complaint'] : []))->save();
    }

    /** @return list<string> */
    private static function byPhone(string $digits): array
    {
        $digits = substr(preg_replace('/\D/', '', $digits), -10);
        if (strlen($digits) < 10) {
            return [];
        }

        // ponytail: digit-strip in SQL scans the tenant's customers; a phone_digits column if it gets slow.
        return Customer::query()->whereNotNull('phone')
            ->whereRaw("RIGHT(REGEXP_REPLACE(phone, '[^0-9]', ''), 10) = ?", [$digits])->pluck('id')->all();
    }
}
