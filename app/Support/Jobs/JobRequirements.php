<?php

namespace App\Support\Jobs;

use App\Models\Franchise;
use App\Support\Settings\Lists\BusinessLists;
use App\Support\Settings\SettingsResolver;

/**
 * What a new job must have before it is created (Eve, 2026-12-03, Workiz's
 * required-field switches and Custom Fields): Settings › Jobs › Required
 * fields for new jobs, and Settings › Lists › Job custom fields with their
 * job types and a Required switch. Checked on Book and in the API.
 */
final class JobRequirements
{
    public const CUSTOM_FIELDS = 'jobs.custom_fields';

    /** setting key => [label, A-1's value] */
    public const FIELDS = [
        'first_name' => ['First name', true],
        'last_name' => ['Last name', true],
        'company' => ['Client company name', false],
        'phone' => ['Primary phone', true],
        'secondary_phone' => ['Secondary phone', false],
        'email' => ['Email', true],
        'ad_group' => ['External company or ad group', true],
        'parts' => ['Parts', false],
        'total' => ['Total', false],
        'client_address' => ['Client address', true],
    ];

    /** @return list<string> the switched-on fields at the branch's company */
    public static function required(Franchise $franchise): array
    {
        $settings = app(SettingsResolver::class);
        $place = $franchise->company ?? $franchise->organization;

        // Written out, so the settings readership scan sees each one read.
        $keys = ['first_name' => 'jobs.require.first_name', 'last_name' => 'jobs.require.last_name', 'company' => 'jobs.require.company',
            'phone' => 'jobs.require.phone', 'secondary_phone' => 'jobs.require.secondary_phone', 'email' => 'jobs.require.email',
            'ad_group' => 'jobs.require.ad_group', 'parts' => 'jobs.require.parts', 'total' => 'jobs.require.total',
            'client_address' => 'jobs.require.client_address'];

        return array_values(array_filter(array_keys(self::FIELDS), fn (string $f) => (bool) $settings->get($keys[$f], $place)));
    }

    /**
     * The custom fields a job of [type] takes, in list order: each {name,
     * type (text, dropdown, files), options, required}.
     *
     * @return list<array{name: string, type: string, options: list<string>, required: bool}>
     */
    public static function customFields(?string $type): array
    {
        $key = fn (?string $s) => mb_strtolower(trim((string) $s));
        $split = fn ($v) => array_values(array_filter(array_map('trim', explode('|', (string) $v)), fn ($s) => $s !== ''));

        return collect(app(BusinessLists::class)->rows(self::CUSTOM_FIELDS))->sortBy('sort')
            ->map(fn (array $r) => ['name' => trim((string) ($r['value']['name'] ?? $r['key'])), 'type' => (string) ($r['value']['type'] ?? 'text'),
                'options' => $split($r['value']['options'] ?? ''), 'types' => $split($r['value']['job_types'] ?? ''),
                'required' => (bool) ($r['value']['required'] ?? false)])
            ->filter(fn (array $f) => $f['name'] !== '' && ($f['types'] === [] || in_array($key($type), array_map($key, $f['types']), true)))
            ->map(fn (array $f) => array_diff_key($f, ['types' => 0]))->values()->all();
    }

    /**
     * Field => what to say, for each requirement the booking leaves empty.
     *
     * @param  array<string, mixed>  $in  the booking as POST /jobs/book takes it
     * @return array<string, string>
     */
    public static function missing(Franchise $franchise, array $in): array
    {
        $out = [];
        $new = empty($in['customer_id']);
        $c = (array) ($in['customer'] ?? []);
        $words = preg_split('/\s+/', trim((string) ($c['name'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $filled = fn ($v) => trim((string) $v) !== '';
        $lines = (array) ($in['line_items'] ?? []);
        foreach (self::required($franchise) as $f) {
            $empty = match ($f) {
                'first_name' => $new && count($words) < 1,
                'last_name' => $new && count($words) < 2,
                'company' => $new && ! $filled($c['company'] ?? ''),
                'phone' => $new && ! $filled($c['phone'] ?? ''),
                'secondary_phone' => $new && ! $filled(((array) ($c['more_phones'] ?? []))[0] ?? ''),
                'email' => $new && ! $filled($c['email'] ?? ''),
                'ad_group' => ! $filled($in['external_company'] ?? '') && ! $filled($in['job_source'] ?? ''),
                'parts' => $lines === [],
                'total' => collect($lines)->sum(fn ($l) => (int) ($l['price_minor'] ?? 0) * (int) ($l['qty'] ?? 1)) <= 0,
                'client_address' => ! $filled($in['location']['address_line1'] ?? ''),
                default => false,
            };
            if ($empty) {
                $out[$f] = self::FIELDS[$f][0].' is required.';
            }
        }
        foreach (self::customFields($in['job_type'] ?? null) as $field) {
            if ($field['required'] && $field['type'] !== 'files' && ! $filled(((array) ($in['custom_fields'] ?? []))[$field['name']] ?? '')) {
                $out['custom_fields.'.$field['name']] = $field['name'].' is required.';
            }
        }

        return $out;
    }
}
