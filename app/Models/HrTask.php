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
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A step of somebody's onboarding or offboarding, with who does it and by when. */
class HrTask extends Model implements HoldsPersonalData
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = [
        'organization_id', 'user_id', 'template_id', 'kind', 'name', 'description',
        'assignee_user_id', 'due_on', 'completed_at', 'completed_by_user_id', 'overdue_announced_at',
    ];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'completed_at' => 'datetime', 'overdue_announced_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_user_id');
    }

    public static function personalDataPurpose(): string
    {
        return 'The onboarding and offboarding steps for an employee: what has to be done, by whom, '
            .'by when, and who finished it.';
    }

    public static function retention(): RetentionPolicy
    {
        return RetentionPolicy::forever('Kept while the account exists, like the rest of the employment record.');
    }

    public static function personalDataHeld(): array
    {
        return [
            new PersonalDataEntry('user_id', PersonalDataEntry::IDENTITY,
                'The employee joining or leaving whom the step is about.',
                Erasure::drop('The steps are about that one person, so they go with them.')),
            new PersonalDataEntry('assignee_user_id, completed_by_user_id', PersonalDataEntry::IDENTITY,
                'Who the step was given to and who finished it.',
                Erasure::erase()),
        ];
    }

    /** `[]` drops a step about them; on someone else's step only their name as assignee or finisher is blanked. */
    public function personalDataToErase(Model $subject): array
    {
        if ($this->user_id === $subject->getKey()) {
            return [];
        }

        return array_values(array_filter(['assignee_user_id', 'completed_by_user_id'],
            fn ($c) => $this->{$c} === $subject->getKey()));
    }

    public static function personalDataAbout(Model $subject): ?Builder
    {
        return $subject instanceof User
            ? static::query()->where(fn ($q) => $q->where('user_id', $subject->getKey())
                ->orWhere('assignee_user_id', $subject->getKey())
                ->orWhere('completed_by_user_id', $subject->getKey()))
            : null;
    }
}
