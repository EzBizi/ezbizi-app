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

/** A change somebody asked for on their own HR record, waiting on an approver (UI spec §7). */
class HrChangeRequest extends Model implements HoldsPersonalData
{
    use BelongsToTenant;
    use HasUuids;

    public const KINDS = ['address', 'bank_account', 'emergency_contact', 'legal_name', 'other'];

    protected $fillable = [
        'organization_id', 'user_id', 'kind', 'value', 'note', 'status',
        'approver_user_id', 'decided_by_user_id', 'decided_at', 'deny_reason',
    ];

    protected function casts(): array
    {
        return ['value' => 'encrypted:array', 'decided_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_user_id');
    }

    public static function personalDataPurpose(): string
    {
        return 'Changes an employee asked for on their own record (address, legal name, bank account, '
            .'emergency contact), and who approved or refused them.';
    }

    public static function retention(): RetentionPolicy
    {
        return RetentionPolicy::forever('Kept while the account exists: the approval is the record of why a value changed.');
    }

    public static function personalDataHeld(): array
    {
        return [
            new PersonalDataEntry('user_id', PersonalDataEntry::IDENTITY,
                'The employee who asked for the change to their own record.',
                Erasure::drop('The request is about that one person, so it goes with them.')),
            new PersonalDataEntry('value, note', PersonalDataEntry::FINANCIAL,
                'The new value they asked for: an address, a name, a contact or bank details (encrypted).',
                Erasure::drop('The new value is removed together with the request it belongs to.')),
            new PersonalDataEntry('approver_user_id, decided_by_user_id', PersonalDataEntry::IDENTITY,
                'Who was asked to approve it and who decided.',
                Erasure::erase()),
        ];
    }

    /** `[]` drops their own request; on somebody else's only their name as approver is blanked. */
    public function personalDataToErase(Model $subject): array
    {
        if ($this->user_id === $subject->getKey()) {
            return [];
        }

        return array_values(array_filter(['approver_user_id', 'decided_by_user_id'],
            fn ($c) => $this->{$c} === $subject->getKey()));
    }

    public static function personalDataAbout(Model $subject): ?Builder
    {
        return $subject instanceof User
            ? static::query()->where(fn ($q) => $q->where('user_id', $subject->getKey())
                ->orWhere('approver_user_id', $subject->getKey())
                ->orWhere('decided_by_user_id', $subject->getKey()))
            : null;
    }
}
