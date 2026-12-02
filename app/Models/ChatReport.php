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

/**
 * A chat message someone reported (App Review 1.2, 11-28). It reaches the
 * organization's administrators (a pop-up) and EzBizi (Development › Chat
 * reports), with the text as it was when reported.
 */
class ChatReport extends Model implements HoldsPersonalData
{
    use BelongsToTenant;
    use HasUuids;

    public const REASONS = ['spam', 'harassment', 'inappropriate', 'other'];

    protected $fillable = [
        'organization_id', 'chat_message_id', 'reporter_id', 'sender_id',
        'reason', 'note', 'body', 'reviewed_at', 'reviewed_by',
    ];

    protected function casts(): array
    {
        // The reported message's text, encrypted as the message is (Jose 12-02).
        return ['reviewed_at' => 'datetime', 'body' => 'encrypted'];
    }

    public static function retention(): RetentionPolicy
    {
        return RetentionPolicy::withParent(
            'Goes with the reported message (its foreign key cascades), which chat keeps for two years.');
    }

    public static function personalDataPurpose(): string
    {
        return 'A chat message a colleague reported as spam, harassment or inappropriate, '
            .'kept so the organization and EzBizi can review it.';
    }

    /** @return PersonalDataEntry[] */
    public static function personalDataHeld(): array
    {
        return [
            new PersonalDataEntry('body, note', PersonalDataEntry::CONTENT,
                'The reported message as it was, and what the reporter added.',
                Erasure::erase('Removed')),
            new PersonalDataEntry('reporter_id, sender_id', PersonalDataEntry::IDENTITY,
                'Who reported the message and who wrote it.',
                Erasure::keep('Staff records; the keys are nulled when the person goes.')),
        ];
    }

    public static function personalDataAbout(Model $subject): ?Builder
    {
        return $subject instanceof User
            ? static::query()->where(fn ($q) => $q->where('reporter_id', $subject->getKey())->orWhere('sender_id', $subject->getKey()))
            : null;
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, 'chat_message_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
