<?php

namespace App\Support\Field;

use App\Models\Customer;
use App\Models\Job;
use App\Models\User;
use App\Support\Settings\SettingsResolver;

/**
 * The work-order text a technician gets when the office presses Send Job
 * (Eve, 2026-12-03, EzAI 01a23ca6: Workiz's "Job Text Message"). The wording
 * is the org's field.job_text_template; {{fields}} are the job's, and any other
 * {{name}} is read from the job's custom fields by name ("Real Wood Y/N" is
 * {{real_wood_y_n}} or {{real_wood_y/n}}).
 */
final class JobText
{
    public const SETTING = 'field.job_text_template';

    public const DEFAULT = "{{company}}\nNew job #{{job_id}}\n{{first_name}} {{last_name}}\n{{phone_number}}\n{{full_address}}\n"
        ."{{system_type}}-{{real_wood_y/n}}\n{{pricing}}\n{{description}}\n{{time_frames}}\n{{appointment_time}}\n{{referral_company_name}}";

    public static function render(Job $job, ?string $template = null): string
    {
        $template ??= (string) app(SettingsResolver::class)->get(self::SETTING, $job->franchise ?? $job->organization);
        $fields = self::fields($job);

        $text = preg_replace_callback('/\{\{\s*([^}]+?)\s*\}\}/', fn ($m) => $fields[self::key($m[1])] ?? '', $template);

        // A line that was only an empty field (or "-" between two) is dropped, not sent blank.
        $lines = array_filter(explode("\n", (string) $text), fn ($l) => trim($l, " -\t") !== '');

        return trim(implode("\n", $lines));
    }

    /** @return array<string, string> */
    public static function fields(Job $job): array
    {
        $customer = Customer::query()->find($job->customer_id);
        $name = trim((string) $customer?->name);
        [$first, $last] = array_pad(explode(' ', $name, 2), 2, '');
        $start = $job->scheduled_for;
        $end = $start && $job->duration_minutes ? $start->copy()->addMinutes($job->duration_minutes) : null;

        $fields = [];
        foreach ((array) $job->custom_fields as $k => $v) {
            $fields[self::key((string) $k)] = is_scalar($v) ? (string) $v : implode(', ', array_filter((array) $v, 'is_scalar'));
        }

        return array_merge($fields, array_map('strval', [
            'job_id' => $job->number ?? '',
            'full_name' => $name,
            'first_name' => $first,
            'last_name' => $last,
            'company' => $job->company_name,
            'phone' => $customer?->phone ?? '',
            'phone_number' => $customer?->phone ?? '',
            'client_email' => $customer?->email ?? '',
            'job_type' => $job->job_type ?? '',
            'job_date' => $job->job_date,
            'appointment_time' => $job->arrival_window,
            'job_end_time' => $end?->format('g:i A') ?? '',
            'full_address' => $job->customer_address ?? '',
            'address' => $customer?->address_line1 ?? '',
            'city' => $customer?->city ?? '',
            'state' => $customer?->state ?? '',
            'zip' => $customer?->postal_code ?? '',
            'tech_assigned' => $job->tech_assigned,
            'description' => $job->description ?? '',
        ]));
    }

    /** "Real Wood Y/N", "real_wood_y/n" and "pricing_" all name one field. */
    public static function key(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_');
    }

    /** The technician's mobile, or null with nobody (or no number) to text. */
    public static function techPhone(Job $job): ?string
    {
        $id = $job->technician_user_id;
        $phone = $id ? User::query()->whereKey($id)->value('phone') : null;

        return $phone ? \App\Models\Lead::e164((string) $phone) : null;
    }
}
