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
 * A call's client or booking set by hand on the call report (Jose,
 * 2026-11-03, for Trey). Wins over what the phones, Leads and Workiz say;
 * deleting it reverts. A mark (Spam, Not a customer: Trey, 2026-11-04) keeps
 * the call listed but out of every client count and booking rate. Excluded
 * from rating, with a reason (Jose, 2026-12-02: Rayna's headset broke
 * mid-call), keeps the call and its AI score but out of every score average:
 * Scoring, the Leaderboard and the AI reviews (rated()).
 */
class CallReportOverride extends Model implements HoldsPersonalData
{
    use BelongsToTenant;
    use HasUuids;

    public const VALUES = ['client' => ['new', 'existing'], 'booking' => ['booked', 'not_booked'], 'mark' => ['spam', 'not_a_customer'], 'rating' => ['excluded']];

    protected $fillable = ['organization_id', 'call_id', 'field', 'value', 'reason', 'set_by'];

    /**
     * Only the calls that count towards a rating; every reader of
     * call_report_scores goes through here. The exclusion is a row of its
     * own, so a call scored again (a new transcript) stays out.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     */
    public static function rated($query, string $organizationColumn, string $callColumn)
    {
        return $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('call_report_overrides as x')
            ->whereColumn('x.organization_id', $organizationColumn)->whereColumn('x.call_id', $callColumn)
            ->where('x.field', 'rating')->where('x.value', 'excluded'));
    }

    public function setter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'set_by');
    }

    /**
     * call id => field => [value, by], for the calls that have one.
     *
     * @param  list<string>  $callIds
     * @return array<string, array<string, array{value: string, by: ?string}>>
     */
    public static function forCalls(array $callIds): array
    {
        $out = [];
        foreach (static::query()->with('setter:id,name')->whereIn('call_id', $callIds)->get() as $o) {
            $out[$o->call_id][$o->field] = ['value' => $o->value, 'by' => $o->setter?->name];
        }

        return $out;
    }

    public static function personalDataPurpose(): string
    {
        return 'Which member of staff set a phone call\'s client type, booking, Spam / Not a customer mark or exclusion from rating (and why) by hand on the call report, and when.';
    }

    public static function retention(): RetentionPolicy
    {
        return RetentionPolicy::window(24, 'created_at',
            'The corrections behind the call report. RingCentral keeps a year of calls, '
            .'so a mark older than two years points at a call nobody can open.'
        );
    }

    public static function personalDataHeld(): array
    {
        return [
            new PersonalDataEntry('set_by', PersonalDataEntry::ACTIVITY,
                'Which member of staff set the call\'s client, booking, mark or exclusion from rating.',
                Erasure::erase()),
            new PersonalDataEntry('reason', PersonalDataEntry::CONTENT,
                'Why the call was left out of its staff member\'s rating, in the words of whoever left it out.',
                Erasure::erase()),
        ];
    }

    public static function personalDataAbout(Model $subject): ?Builder
    {
        return $subject instanceof User
            ? static::query()->where('set_by', $subject->getKey())
            : null;
    }
}
