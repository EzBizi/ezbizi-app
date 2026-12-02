<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\Privacy\Erasure;
use App\Support\Privacy\HoldsPersonalData;
use App\Support\Privacy\PersonalDataEntry;
use App\Support\Privacy\RetentionPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One step of an onboarding or offboarding list, before it lands on a person (BambooHR review #1). */
class HrTaskTemplate extends Model implements HoldsPersonalData
{
    use BelongsToTenant;
    use HasUuids;

    public const KINDS = ['onboarding', 'offboarding'];

    /** person = the new hire or leaver; manager = who they report to. */
    public const ASSIGNEES = ['person', 'manager', 'role', 'user'];

    protected $fillable = [
        'organization_id', 'company_id', 'kind', 'name', 'description', 'assignee_type',
        'assignee_role_id', 'assignee_user_id', 'due_offset_days', 'filter_role_id',
        'filter_franchise_id', 'filter_hours_type', 'position', 'is_active',
    ];

    protected function casts(): array
    {
        return ['due_offset_days' => 'integer', 'position' => 'integer', 'is_active' => 'boolean'];
    }

    public static function personalDataPurpose(): string
    {
        return 'Which named employee a step of an onboarding or offboarding list is always given to.';
    }

    public static function retention(): RetentionPolicy
    {
        return RetentionPolicy::forever('Kept while the company keeps the list; it is configuration, not history.');
    }

    public static function personalDataHeld(): array
    {
        return [
            new PersonalDataEntry('assignee_user_id', PersonalDataEntry::IDENTITY,
                'The employee a step is always given to, when the list names one.',
                Erasure::erase()),
        ];
    }

    public static function personalDataAbout(Model $subject): ?Builder
    {
        return $subject instanceof User ? static::query()->where('assignee_user_id', $subject->getKey()) : null;
    }
}
