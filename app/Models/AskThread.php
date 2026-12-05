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
 * An EzAI conversation (Jose, 2026-12-01): a staff member asks the AI
 * about the app, then files it as a Suggestion. Private to its author, like
 * the Suggestion it becomes; no audit rows for the same reason.
 *
 * messages: [{id, role: user|assistant|team, body, cites: [{label, path}], files: [{name, mime, size, disk, path}], at}]
 */
class AskThread extends Model implements HoldsPersonalData
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['organization_id', 'user_id', 'title', 'messages', 'suggestion_id', 'status', 'release_version', 'mode', 'pinned_at', 'archived_at', 'section', 'last_read_at', 'parent_id', 'position'];

    /** Assistant = Grok, instant; Build = the EzBizi team, relayed (Jose 12-02: "you for building and grok for the rest"). */
    public const ASSISTANT = 'assistant';

    public const BUILD = 'build';

    /** The EzBizi team's status on the thread (Jose 12-02), set by ask:reply. */
    public const RECEIVED = 'received';

    public const STATUSES = ['received', 'building', 'merged', 'live', 'needs_jose'];

    protected function casts(): array
    {
        return ['messages' => 'array', 'pinned_at' => 'datetime', 'archived_at' => 'datetime', 'last_read_at' => 'datetime'];
    }

    /**
     * The threads EzBizi's team relay sees (ask:pending, ask:reply,
     * ask:attachment): every tenant's scope off, and only EzBizi's own
     * organization (config ezai.build_orgs; Jose 12-03, security).
     */
    public static function relayed(): \Illuminate\Database\Eloquent\Builder
    {
        $orgs = (array) config('ezai.build_orgs', []);

        return static::query()->withoutGlobalScopes()->when(! in_array('*', $orgs, true), fn ($q) => $q->whereIn('organization_id', $orgs));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function suggestion(): BelongsTo
    {
        return $this->belongsTo(Suggestion::class);
    }

    public static function personalDataPurpose(): string
    {
        return 'Your EzAI conversations: what you asked about the app and what it answered. Only you can read them.';
    }

    public static function retention(): RetentionPolicy
    {
        // Kept like the Suggestion it becomes: the conversation is why it was asked.
        return RetentionPolicy::forever('The conversation is the account of why a suggestion was made, '
            .'kept as long as the suggestion is; the author can delete one that never became a suggestion.');
    }

    public static function personalDataHeld(): array
    {
        return [
            new PersonalDataEntry('user_id', PersonalDataEntry::ACTIVITY, 'Who asked, so only they see it.',
                Erasure::drop('A conversation has one author and is read by nobody else.')),
            new PersonalDataEntry('title, messages', PersonalDataEntry::CONTENT,
                'What was asked and answered, and attached files; free text that can name anyone.',
                Erasure::drop('Free text with no schema; it goes with the row.')),
        ];
    }

    public static function personalDataAbout(Model $subject): ?Builder
    {
        return $subject instanceof User ? static::query()->withoutGlobalScopes()->where('user_id', $subject->getKey()) : null;
    }

    /** Counted to the reader only, as Suggestion does: the org must not see that anyone asks. */
    public static function narrowToOrganization($query, string $organizationId)
    {
        $reader = auth()->user();

        return $reader instanceof User ? $query->where('user_id', $reader->getKey()) : $query->whereRaw('0 = 1');
    }

    /** For the purge: attachment bytes go with the row. */
    public function personalDataFiles(): array
    {
        return collect($this->messages ?? [])->flatMap(fn ($m) => $m['files'] ?? [])
            ->map(fn ($f) => ['disk' => $f['disk'] ?? null, 'path' => $f['path'] ?? ''])->values()->all();
    }
}
