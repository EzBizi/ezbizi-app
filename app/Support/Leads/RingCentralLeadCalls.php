<?php

namespace App\Support\Leads;

use App\Models\CallReportTranscript;
use App\Models\Company;
use App\Models\Franchise;
use App\Models\Lead;
use App\Models\LeadConversation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use App\Support\Settings\SettingsResolver;

/**
 * Calls straight to the business's own lines, in Leads beside the Local
 * Services calls (Jose, 2026-10-15: "some people call our number directly if
 * they find it on website or ads, so we are missing a portion of the calls").
 *
 * ── One call, shown once ─────────────────────────────────────────
 *
 * A Local Services call is a RingCentral call too: Google forwards to the same
 * lines. Measured on production 2026-10-15 over three days: 625 of 626 LS
 * calls had a RingCentral call from the same number within 60 seconds, 627 within
 * 180 (TranscribeReportCalls uses the same 180). Such a call is LEFT OUT here,
 * and one written before Google's copy arrived is withdrawn by withdrawDuplicates().
 *
 * ── Which calls are leads ────────────────────────────────────────
 *
 * Inbound, from a 10-digit number, and not:
 *   - (not the existing-customer queue any more: every inbound call on a
 *     lead line shows, tagged Existing client - Jose, 2026-10-16, "some of the
 *     calls from ring central are not showing up");
 *   - a queue that is a person (a direct line), the people being everyone the
 *     day's calls rang.
 * 1,973 inbound calls in those three days: 859 New Client, 514 Existing Client,
 * 441 no queue (ended in the IVR or voicemail - a missed lead is still a lead).
 *
 * ── Whose ────────────────────────────────────────────────────────
 *
 * The line's name says the market and source ("NJ - GMB", "CHI - LS Ads",
 * "SEO - Main") or a brand ("AngiSweep", "Ace Fireplace"). A brand line goes to
 * the company of that name; every other line is A-1 Chimney's, placed in the
 * branch its market code maps to (Settings: leads.line_markets; A-1's came from which branch the matching
 * LS leads were in, same measurement). A market without one stays at company
 * level, as most LS leads do.
 *
 * ── One person, one lead ─────────────────────────────────────────
 *
 * A caller with an inbox lead in the last 30 days gets the call on that
 * lead's thread; otherwise a lead of its own. Never a second lead per call.
 */
final class RingCentralLeadCalls
{
    public const MATCH_SECONDS = 180;

    /*
     * An unanswered call, by what happened (Jose, 2026-10-16: "Menu Hang ups
     * should be excluded and also tagged appropiately as Possible Spam / 2
     * should be tagged as well as Missed Call / 3 should show a voicemail
     * tag"; corrected the same day: "not excluded from leads ... but excluded
     * from the missed call alerts"). Kept in the lead's source_status, as
     * Google's status is on LS.
     * Measured 2026-10-15: 131 hang-ups in the menu, 43 missed, 7 voicemails.
     */
    public const POSSIBLE_SPAM = 'POSSIBLE_SPAM';

    public const MISSED = 'MISSED_CALL';

    /** How long after a call ends its unanswered result counts as final. */
    public const SETTLE_MINUTES = 3;

    public const VOICEMAIL = 'VOICEMAIL';

    /*
     * Still on the phone. RingCentral lists a call while it is live, result
     * "In Progress", with nobody connected yet on the log: it was read as
     * Missed (Jose, 2026-10-19: "calls which are in progress still also get
     * tagged as missed calls"). Re-read on every sync until it ends.
     */
    public const IN_PROGRESS = 'IN_PROGRESS';

    /**
     * Answered, and RingCentral has not sent the recording yet (Jose,
     * 2026-10-19: "a new tag, for when an RC Call is still waiting for Ring
     * Central to send over a recording"). Re-read every run until it comes,
     * for FETCH_HOURS; not every call is recorded, so after that it is just
     * an answered call with no recording.
     */
    public const FETCHING = 'FETCHING';

    private const FETCH_HOURS = 2;

    /** A lead that began with our call out to a number nobody had (Jose, 2026-10-16). */
    public const OUTBOUND = 'OUTBOUND';

    /** Answered in the business's existing-customer queue (Settings: leads.existing_client_queue). */
    public const EXISTING_CLIENT = 'EXISTING_CLIENT';

    private const WORDS = [self::POSSIBLE_SPAM => 'Possible spam', self::MISSED => 'Missed call', self::VOICEMAIL => 'Voicemail', self::IN_PROGRESS => 'In progress', self::FETCHING => 'Fetching recording'];

    public function __construct(
        private readonly LeadThread $thread,
        private readonly \App\Support\Automations\EventEmitter $events,
    ) {}

    /**
     * Lead calls from one batch of RingCentral call-log rows (RingCentralCallLog
     * shape), with the account's line names. Returns how many calls were filed.
     *
     * @param  list<array<string, mixed>>  $calls
     * @param  array<string, string>  $lineNames  E.164 => name
     */
    public function file(array $calls, array $lineNames, string $defaultCompanyId): int
    {
        // Every call with a customer on the other end, in or out, any queue or
        // direct line (Jose, 2026-10-16: "all calls should show up, inbound -
        // outbound - direct, etc."); never one of our own lines calling another.
        $own = array_flip(array_filter(array_map(fn ($n) => self::ten((string) $n), array_keys($lineNames))));
        $calls = array_values(array_filter($calls, fn (array $c) => self::isLeadCall($c, $own)));
        if ($calls === []) {
            return 0;
        }

        $times = array_map(fn ($c) => CarbonImmutable::parse((string) $c['started_at']), $calls);
        // A leg of the same caller's call that somebody answered, within a
        // minute either side; every read covers 3 hours, so both legs are in it (desk 12-01).
        foreach ($calls as $i => $c) {
            foreach ($calls as $j => $o) {
                if ($i !== $j && ! self::outbound($o) && self::ten(self::customerNumber($o)) === self::ten(self::customerNumber($c))
                    && ((int) ($o['talk_seconds'] ?? 0) > 0 || ($o['answered_by'] ?? null) !== null) && abs($times[$i]->diffInSeconds($times[$j])) <= 60) {
                    $calls[$i]['answered_leg'] = true;
                }
            }
        }
        $ls = $this->lsCalls(min($times), max($times));
        $have = LeadConversation::query()
            ->whereIn('remote_id', array_map(fn ($c) => 'rc_'.$c['id'], $calls))
            ->with('lead')->get()->keyBy('remote_id');
        $companies = Company::query()->pluck('name', 'id');
        // Per business, never written into the code (Jose, 2026-10-16).
        $org = \App\Models\Organization::query()->find(app(\App\Support\Tenancy\TenantContext::class)->idOrFail());
        $settings = app(\App\Support\Settings\SettingsResolver::class);
        $markets = array_change_key_case((array) $settings->get('leads.line_markets', $org), CASE_UPPER);
        $brands = array_change_key_case((array) $settings->get('leads.line_brands', $org), CASE_UPPER);
        // Jose, 2026-11-17: whose call it is comes from the number it came in
        // on, assigned in Leads › Manage › Phone lines. Names are the fallback.
        $assigned = (array) $settings->get('leads.line_numbers', $org);
        $existingQueue = (string) $settings->get('leads.existing_client_queue', $org) ?: null;
        // The map holds a branch id (Settings' place picker) or, for values
        // migrated before it existed, a branch name: both resolve.
        $franchises = Franchise::query()->where('company_id', $defaultCompanyId)->get(['id', 'name'])
            ->flatMap(fn ($f) => [$f->name => $f->id, (string) $f->id => $f->id]);
        // A brand line's market lands in that brand's branch of the same name
        // ("ED - CT - GBP": A-1's CT branch is Connecticut, so Everdoors' Connecticut).
        $branchNames = Franchise::query()->get(['id', 'name', 'company_id']);

        $filed = 0;
        foreach ($calls as $i => $call) {
            $out = self::outbound($call);
            $digits = self::ten(self::customerNumber($call));
            if (isset($have['rc_'.$call['id']])) {
                $this->update($have['rc_'.$call['id']], $call, $out, $existingQueue, $times[$i], $lineNames);

                continue;
            }
            // Google's copy of this call: shown there, but RingCentral knows
            // who picked it up, which Google does not.
            if (! $out && ($lsLead = self::matches($ls[$digits] ?? [], $times[$i])) !== null) {
                if ($call['answered_by'] !== null) {
                    self::fillDispatcher(Lead::query()->whereKey($lsLead), (string) $call['answered_by']);
                }

                continue;
            }

            $dialed = (string) ($out ? $call['from'] : $call['to_number']);
            $line = (string) ($lineNames[$dialed] ?? '');
            [$companyId, $franchiseId] = self::placeOf($assigned[$dialed] ?? null, $branchNames);
            if ($companyId === null) {
                // ponytail: one warning per number a day; a screen list if Jose wants one.
                if ($dialed !== '' && \Illuminate\Support\Facades\Cache::add('rc-unassigned:'.$dialed, 1, now()->addDay())) {
                    \Illuminate\Support\Facades\Log::warning("RingCentral number {$dialed} ({$line}) has no company in Leads › Manage › Phone lines; filed by its name and account.");
                }
                $companyId = self::companyFor($line, $companies->all(), $markets, $brands) ?? $defaultCompanyId;
                $branch = $franchises[$markets[self::market($line, $brands)] ?? ''] ?? null;
                $franchiseId = $companyId === $defaultCompanyId ? $branch : ($branch === null ? null
                    : $branchNames->first(fn ($f) => $f->company_id === $companyId && $f->name === $branchNames->firstWhere('id', $branch)?->name)?->id);
            }

            $customer = KnownCustomer::is(self::customerNumber($call));
            $outcome = $out ? self::OUTBOUND : self::outcome($call, $existingQueue, $customer);
            // Our call to a customer with no lead belongs on the customer, not
            // in Leads as a new enquiry.
            if ($out && $customer && $this->leadFor($digits, $times[$i]) === null) {
                continue;
            }
            DB::transaction(function () use ($call, $out, $digits, $line, $companyId, $franchiseId, $times, $i, $outcome, $lineNames) {
                $lead = $this->leadFor($digits, $times[$i]);
                $created = $lead === null;
                $lead ??= Lead::create([
                    'organization_id' => app(\App\Support\Tenancy\TenantContext::class)->idOrFail(),
                    'company_id' => $companyId,
                    'franchise_id' => $franchiseId,
                    'source' => Lead::SOURCE_RINGCENTRAL,
                    'remote_id' => 'rc_'.$call['id'],
                    'lead_type' => 'PHONE_CALL',
                    'category' => $line !== '' ? mb_substr($line, 0, 191) : null,
                    'phone' => Lead::e164(self::customerNumber($call)),
                    'phone_digits' => Lead::digits(self::customerNumber($call)),
                    // The carrier's caller name, where it names a person (design 159, 2026-10-29).
                    'contact_name' => $out ? null : self::callerName($call['caller_label'] ?? null),
                    'status' => Lead::STATUS_NEW,
                    'received_at' => $times[$i],
                    'source_status' => $outcome,
                ]);
                if (! $out && $outcome !== self::POSSIBLE_SPAM) {
                    CallerLead::reopen($lead);
                }
                // A caller who got through (or left word) is no longer a menu
                // hang-up; a later hang-up never relabels a real call.
                if (! $out && $lead->source === Lead::SOURCE_RINGCENTRAL && $lead->source_status !== $outcome && $outcome !== self::POSSIBLE_SPAM) {
                    $lead->forceFill(['source_status' => $outcome])->save();
                }

                $this->thread->store($lead, 'rc_'.$call['id'], $out ? [
                    // Ours: "<staff> called", never the customer writing in.
                    'channel' => LeadConversation::CHANNEL_PHONE_CALL,
                    'participant' => LeadConversation::FROM_ADVERTISER,
                    'occurred_at' => $times[$i],
                    'duration_ms' => ($call['result'] ?? null) === 'Call connected' && ($call['duration'] ?? null) !== null ? (int) $call['duration'] * 1000 : null,
                    'recording_url' => $call['recording_id'] !== null ? 'ringcentral:'.$call['recording_id'] : null,
                    'text' => $call['caller_label'] !== null ? mb_substr((string) $call['caller_label'], 0, 120) : null,
                ] + self::line($call, $lineNames) : self::line($call, $lineNames) + [
                    'channel' => LeadConversation::CHANNEL_PHONE_CALL,
                    'participant' => LeadConversation::FROM_CONSUMER,
                    'occurred_at' => $times[$i],
                    // Null when nobody picked up: "rang out", as on a Google call.
                    'duration_ms' => $call['talk_seconds'] === null ? null : (int) $call['talk_seconds'] * 1000,
                    'recording_url' => $call['recording_id'] !== null ? 'ringcentral:'.$call['recording_id'] : null,
                    // What happened, said on the card instead of "0:00".
                    'text' => self::words($outcome, $call),
                ]);
                $this->thread->refresh($lead);
                if ($call['answered_by'] !== null) {
                    self::fillDispatcher(Lead::query()->whereKey($lead->getKey()), (string) $call['answered_by']);
                }

                // The only RingCentral calls anybody is told about (Jose,
                // 2026-10-15: "just report the Missed Calls instead from now on";
                // 2026-10-16: menu hang-ups excluded, voicemails included).
                $this->announce($lead, $call, $outcome, $times[$i], $lineNames, fresh: true);
                // A new caller is a new lead like any other source's (UI-UX
                // parity audit, 2026-11-06): never a repeat call, a menu
                // hang-up, an existing client or a catch-up run. Its kind,
                // ringcentral, keeps it out of every text auto-reply.
                if ($created && ! $out && ! in_array($outcome, [self::POSSIBLE_SPAM, self::EXISTING_CLIENT], true)
                    && $times[$i]->gte(CarbonImmutable::now()->subMinutes((int) SettingsResolver::forOrganization('leads.announce_minutes', $lead->organization_id)))) {
                    $this->events->emitAfterCommit('lead.received', $lead, [
                        'after' => $lead->only(['source', 'contact_name', 'phone', 'category', 'received_at']) + ['kind' => $lead->kind()],
                    ]);
                }
            });
            $filed++;
        }

        return $filed;
    }

    /**
     * A call filed while it was still live, or before its recording existed:
     * what RingCentral says now. Filed once and never read again, an answered
     * call stayed "Missed call" with no recording (Jose, 2026-10-19).
     *
     * @param  array<string, mixed>  $call
     */
    private function update(LeadConversation $row, array $call, bool $out, ?string $existingQueue, CarbonImmutable $at, array $lineNames = []): void
    {
        $recording = $call['recording_id'] !== null ? 'ringcentral:'.$call['recording_id'] : null;
        $fields = ['recording_url' => $recording ?? $row->recording_url] + self::line($call, $lineNames);
        $outcome = null;
        if ($out) {
            $fields['duration_ms'] = ($call['result'] ?? null) === 'Call connected' && ($call['duration'] ?? null) !== null ? (int) $call['duration'] * 1000 : null;
        } else {
            $outcome = self::outcome($call, $existingQueue, KnownCustomer::is(self::customerNumber($call)));
            $fields['duration_ms'] = $call['talk_seconds'] === null ? null : (int) $call['talk_seconds'] * 1000;
            $fields['text'] = self::words($outcome, $call);
        }
        $row->fill($fields);
        $lead = $row->lead;
        if (! $out && $lead !== null) {
            $this->announce($lead, $call, $outcome, $at, $lineNames, fresh: false);
        }
        if (! $row->isDirty()) {
            return;
        }
        $row->save();

        if ($lead === null) {
            return;
        }
        // The lead's tag is its latest INBOUND RingCentral call's: only that call
        // may change it. Not the latest conversation - a later answered call,
        // our outbound call or a message would freeze an In progress tag the
        // call that set it could then never clear (desk, 2026-10-19: 23 leads).
        $latest = $lead->conversations()->where('remote_id', 'like', 'rc\_%')
            ->where('participant', LeadConversation::FROM_CONSUMER)
            ->orderByDesc('occurred_at')->value('remote_id') === $row->remote_id;
        if (! $out && $latest && $lead->source === Lead::SOURCE_RINGCENTRAL && $lead->source_status !== $outcome) {
            $lead->forceFill(['source_status' => $outcome])->save();
        }
        $this->thread->refresh($lead);
        if ($call['answered_by'] !== null) {
            self::fillDispatcher(Lead::query()->whereKey($lead->getKey()), (string) $call['answered_by']);
        }
    }

    /**
     * lead.missed_call only from a SETTLED read: off RingCentral's active list
     * and ended SETTLE_MINUTES ago, still with no answered leg. A first read
     * while the call is live, or before RingCentral fills in its legs, is
     * provisional: it is held and decided on a later read. Desk, 2026-11-30:
     * 684 of 1,615 "Sorry we missed your call" texts in 7 days went to callers
     * we had answered - every one read 40-150 s into the call.
     *
     * ponytail: the hold is a cache key; lost with the cache, the text is not sent (the safe side).
     *
     * @param  array<string, mixed>  $call
     */
    private function announce(Lead $lead, array $call, ?string $outcome, CarbonImmutable $at, array $lineNames, bool $fresh): void
    {
        $key = 'rc-missed-held:'.$call['id'];
        if (! $fresh && ! \Illuminate\Support\Facades\Cache::has($key)) {
            return;
        }
        $window = CarbonImmutable::now()->subMinutes((int) SettingsResolver::forOrganization('leads.announce_minutes', $lead->organization_id));
        $unanswered = $outcome === self::MISSED || $outcome === self::VOICEMAIL;
        if ($at->lt($window) || ! ($unanswered || $outcome === self::IN_PROGRESS)) {
            \Illuminate\Support\Facades\Cache::forget($key);

            return;
        }
        $ended = $at->addSeconds((int) ($call['duration'] ?? 0));
        if (! $unanswered || ! empty($call['listed']) || $ended->gt(CarbonImmutable::now()->subMinutes(self::SETTLE_MINUTES))) {
            \Illuminate\Support\Facades\Cache::put($key, true, now()->addHours(2));

            return;
        }
        \Illuminate\Support\Facades\Cache::forget($key);
        // file() marks a caller's answered leg within a minute either side (desk 12-01).
        empty($call['answered_leg']) && RingCentralLeadCalls::firstMissedThisHour($lead) && $this->events->emitAfterCommit('lead.missed_call', $lead, ['after' => self::missed($lead, self::line($call, $lineNames), $at)]);
    }

    /**
     * Calls filed before Google's copy of the same call arrived: withdrawn, and
     * a lead left with no conversation goes with them.
     */
    public function withdrawDuplicates(CarbonImmutable $since): int
    {
        // Inbound only (audit 11-27): Google has no copy of our callback, and
        // withdrawing it made the next sync file it again, every sync.
        $rows = LeadConversation::query()->where('remote_id', 'like', 'rc\_%')
            ->where('participant', LeadConversation::FROM_CONSUMER)
            ->where('occurred_at', '>=', $since)->with('lead')->get();
        if ($rows->isEmpty()) {
            return 0;
        }
        $ls = $this->lsCalls($since, CarbonImmutable::now());

        $withdrawn = 0;
        foreach ($rows as $row) {
            if (($twin = self::matches($ls[self::ten($row->lead?->phone)] ?? [], CarbonImmutable::parse($row->occurred_at))) === null) {
                continue;
            }
            $lead = $row->lead;
            $row->delete();
            if ($lead !== null && $lead->getKey() !== $twin) {
                self::mergeIntoTwin($lead, $twin);
            }
            if ($lead !== null && $lead->source === Lead::SOURCE_RINGCENTRAL && ! $lead->conversations()->exists()) {
                $lead->delete();
            } elseif ($lead !== null) {
                $this->thread->refresh($lead);
            }
            $withdrawn++;
        }

        return $withdrawn;
    }

    /**
     * A RingCentral lead whose only call was Google's: what is left on it (the
     * missed-call text, the caller's replies) moves to Google's lead, so the
     * reply lands where the call is (desk, 2026-11-30: 924 such leads, 460 new,
     * a cancellation and 4 STOPs on them). A lead with another call of its own
     * keeps everything. STOP is the phone number's (sms_opt_outs), not the
     * lead's, so it holds on the twin already.
     */
    public static function mergeIntoTwin(Lead $lead, string $twinId): int
    {
        if ($lead->source !== Lead::SOURCE_RINGCENTRAL
            || $lead->conversations()->where('channel', LeadConversation::CHANNEL_PHONE_CALL)->exists()
            || ($twin = Lead::query()->find($twinId)) === null) {
            return 0;
        }
        $moved = $lead->conversations()->update(['lead_id' => $twin->getKey()]);
        $moved > 0 && app(LeadThread::class)->refresh($twin);

        return $moved;
    }

    /**
     * The words Reports already has for these calls (TranscribeReportCalls,
     * Whisper or the matching LS call), so a call is never transcribed twice.
     */
    public function fillTranscripts(): int
    {
        // Only rows Reports has words for, newest first (desk, 11-30: the first
        // 500 waiting were the same wordless 11-12..17 calls every run, so 0 of
        // 310 recorded calls that day got a transcript).
        $rows = LeadConversation::query()->where('remote_id', 'like', 'rc\_%')
            ->whereNotNull('recording_url')->whereNull('transcript')
            ->whereIn(\Illuminate\Support\Facades\DB::raw('substring(remote_id, 4)'), CallReportTranscript::query()->whereNotNull('transcript')->select('call_id'))
            ->orderByDesc('occurred_at')->limit(500)->get();
        $words = CallReportTranscript::query()
            ->whereIn('call_id', $rows->map(fn ($r) => substr((string) $r->remote_id, 3)))
            ->whereNotNull('transcript')->get()->keyBy('call_id');

        $filled = 0;
        foreach ($rows as $row) {
            $found = $words[substr((string) $row->remote_id, 3)] ?? null;
            if ($found === null) {
                continue;
            }
            $row->forceFill([
                'transcript' => $found->transcript,
                'transcript_labelled' => $found->transcript_labelled,
                'transcribed_at' => now(),
            ])->save();
            $filled++;
        }

        return $filled;
    }

    /**
     * Null when somebody picked up. A call that never left the phone menu (no
     * queue, nobody's phone rang, and RingCentral says Accepted) is a hang-up:
     * robocalls, mostly. "Missed" with no queue is a caller who waited: missed.
     *
     * @param  array<string, mixed>  $call
     */
    public static function outcome(array $call, ?string $existingQueue = null, bool $customer = false): ?string
    {
        return match (true) {
            // On RingCentral's active-calls list right now (the call log says
            // "Accepted" for a live call, never "In Progress").
            ! empty($call['live']) || ($call['result'] ?? null) === 'In Progress' => self::IN_PROGRESS,
            // Answered, recording not here yet, and still worth waiting for.
            $call['answered_by'] !== null && ($call['recording_id'] ?? null) === null
                && CarbonImmutable::parse((string) $call['started_at'])->gte(CarbonImmutable::now()->subHours(self::FETCH_HOURS)) => self::FETCHING,
            // A customer's number outranks the key pressed and the hang-up rule
            // (Jose, 2026-10-16: a known customer is never Possible spam).
            $call['answered_by'] !== null => $customer || ($existingQueue !== null && ($call['queue'] ?? null) === $existingQueue) ? self::EXISTING_CLIENT : null,
            $customer && ($call['result'] ?? null) === 'Accepted' && $call['queue'] === null && ($call['rang'] ?? []) === [] => self::EXISTING_CLIENT,
            ($call['result'] ?? null) === 'Voicemail' => self::VOICEMAIL,
            ($call['result'] ?? null) === 'Accepted' && $call['queue'] === null && ($call['rang'] ?? []) === [] => self::POSSIBLE_SPAM,
            default => self::MISSED,
        };
    }

    /**
     * The card's words for an unanswered call, with RingCentral's length of
     * the whole call when it has one (Jose, 2026-10-19: "think we can also get
     * the lenght of the call") - "Possible spam · 0:01". Talk time is the
     * answered leg's and stays in duration_ms; this is the record's, menu and
     * wait included. None while it is live.
     *
     * @param  array<string, mixed>  $call
     */
    private static function words(?string $outcome, array $call): ?string
    {
        $word = self::WORDS[$outcome] ?? null;
        $seconds = (int) ($call['duration'] ?? 0);
        if ($word === null || $outcome === self::IN_PROGRESS || $outcome === self::FETCHING || $seconds <= 0) {
            return $word;
        }

        return $word.' · '.intdiv($seconds, 60).':'.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Our number on the call - the one they dialled, or the one we called from -
     * and its name (Jose, 2026-10-20: "can we show What number they called").
     *
     * @param  array<string, mixed>  $call
     * @param  array<string, string>  $lineNames
     * @return array{line_number: ?string, line_name: ?string, answered_by: ?string, rang: ?string}
     */
    private static function line(array $call, array $lineNames): array
    {
        $ours = (string) (self::outbound($call) ? ($call['from'] ?? '') : ($call['to_number'] ?? ''));
        // Who picked up, or whose phones rang when nobody did (Jose,
        // 2026-10-20: "show who picked up as well? like Sasha - Adeline").
        $inbound = ! self::outbound($call);
        $answered = $inbound ? trim((string) ($call['answered_by'] ?? '')) : '';
        $rang = $inbound && $answered === '' ? implode(', ', array_filter(array_map('strval', (array) ($call['rang'] ?? [])))) : '';

        return [
            'line_number' => $ours !== '' ? mb_substr($ours, 0, 20) : null,
            'line_name' => isset($lineNames[$ours]) && $lineNames[$ours] !== '' ? mb_substr($lineNames[$ours], 0, 120) : null,
            'answered_by' => $answered !== '' ? mb_substr($answered, 0, 120) : null,
            'rang' => $rang !== '' ? mb_substr($rang, 0, 255) : null,
        ];
    }

    /**
     * What a missed-call alert says: the line they dialled by its name (its
     * number when it has none) and who called, when the business knows them
     * (Automations, 2026-10-20: "Missed Call: (219) 555-0101 · NJ - GMB").
     *
     * @param  array{line_number: ?string, line_name: ?string}  $line
     * @return array<string, ?string>
     */
    private static function missed(Lead $lead, array $line, CarbonImmutable $at): array
    {
        $name = $lead->contact_name;
        if (($name === null || $name === '') && $lead->phone !== null) {
            $name = app(\App\Support\Phone\NumberNames::class)->for([$lead->phone])[$lead->phone]['name'] ?? null;
        }

        return [
            'phone' => $lead->phone,
            'contact_name' => $name !== '' ? $name : null,
            'line' => (string) ($line['line_name'] ?? $line['line_number'] ?? $lead->category ?? ''),
            'occurred_at' => $at->toIso8601String(),
            'source' => $lead->source,
        ];
    }

    /**
     * Caller ID's name when it is a person's: "SMITH JOHN" → "Smith John".
     * Carriers also send a place ("BROOKLYN NY"), a line kind ("WIRELESS
     * CALLER") or a number; those name nobody.
     * ponytail: a word list, not a CNAM service; misses a business name that looks like a person.
     */
    public static function callerName(?string $label): ?string
    {
        // CNAM pads with spaces and writes "SMITH,JOHN".
        $label = trim((string) preg_replace('/\s+/', ' ', str_replace(',', ' ', (string) $label)));
        if ($label === '' || preg_match('/\d|^(wireless|unknown|unavailable|private|anonymous|restricted|toll free|cell phone|blocked)\b|\bcaller\b|\s[A-Z]{2}$|\s-\s/i', $label) === 1
            || preg_match('/^[\p{L}\'.-]+(?:,?\s+[\p{L}\'.-]+){1,3}$/u', $label) !== 1) {
            return null;
        }

        return mb_convert_case(mb_strtolower($label), MB_CASE_TITLE);
    }

    /** @param  array<string, mixed>  $own  our own lines' ten digits, as keys */
    public static function isLeadCall(array $call, array $own): bool
    {
        $them = self::ten(self::customerNumber($call));

        return in_array($call['direction'] ?? 'Inbound', ['Inbound', 'Outbound'], true)
            && ($call['id'] ?? null) !== null
            && ($call['started_at'] ?? null) !== null
            && $them !== null
            && ! isset($own[$them]);
    }

    /** @param  array<string, mixed>  $call */
    public static function outbound(array $call): bool
    {
        return ($call['direction'] ?? 'Inbound') === 'Outbound';
    }

    /**
     * The customer's end of the call: who called in, or whom we called.
     *
     * @param  array<string, mixed>  $call
     */
    public static function customerNumber(array $call): string
    {
        return (string) (self::outbound($call) ? ($call['to_number'] ?? '') : ($call['from'] ?? ''));
    }

    /** "NJ - GMB" => "NJ"; "AngiSweep" => "ANGISWEEP". */
    /**
     * [company id, branch id] for an assignment "company:<id>" or
     * "franchise:<id>"; [null, null] when unassigned or the place is gone.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function placeOf(?string $place, \Illuminate\Support\Collection $branches): array
    {
        [$type, $id] = array_pad(explode(':', (string) $place, 2), 2, '');
        if ($type === 'franchise' && ($f = $branches->firstWhere('id', $id)) !== null) {
            return [(string) $f->company_id, (string) $f->id];
        }
        if ($type === 'company' && \App\Models\Company::query()->whereKey($id)->exists()) {
            return [$id, null];
        }

        return [null, null];
    }

    public static function market(string $line, array $brands = []): string
    {
        $parts = array_map(fn ($p) => strtoupper(trim($p)), explode(' - ', $line));

        // "ED - MA - GBP": the brand first, then its market.
        return isset($brands[$parts[0]]) ? ($parts[1] ?? '') : $parts[0];
    }

    /**
     * A brand line's company: the company whose name starts with the line's
     * name, or the other way round ("Crestline" / "Crestline Home"). Null for a
     * market-coded line, which is the calls company's.
     *
     * @param  array<string, string>  $companies  id => name
     * @param  array<string, string>  $markets  code => branch name
     * @param  array<string, string>  $brands  code => company id or name (leads.line_brands: "ED" for Everdoors)
     */
    public static function companyFor(string $line, array $companies, array $markets = [], array $brands = []): ?string
    {
        $key = fn (string $s) => preg_replace('/[^a-z0-9]/', '', strtolower($s)) ?? '';
        $brand = $brands[strtoupper(trim(explode(' - ', $line)[0]))] ?? null;
        if ($brand !== null) {
            return isset($companies[$brand]) ? (string) $brand
                : (($id = array_search($key((string) $brand), array_map($key, $companies), true)) === false ? null : (string) $id);
        }
        $name = $key(preg_replace('/^\d+\s+/', '', trim(explode(' - ', $line)[0])) ?? '');
        if (strlen($name) < 4 || isset($markets[self::market($line)])) {
            return null;
        }
        foreach ($companies as $id => $company) {
            $c = $key($company);
            if ($c !== '' && (str_starts_with($c, $name) || str_starts_with($name, $c))) {
                return (string) $id;
            }
        }

        return null;
    }

    private static function ten(mixed $phone): ?string
    {
        $d = preg_replace('/\D/', '', (string) $phone) ?? '';

        return strlen($d) >= 10 ? substr($d, -10) : null;
    }

    /** @param  list<int>  $stamps */
    /**
     * The LS lead whose call this is, or null.
     *
     * @param  list<array{0: int, 1: string}>  $stamps
     */
    private static function matches(array $stamps, CarbonImmutable $at): ?string
    {
        foreach ($stamps as [$t, $leadId]) {
            if (abs($t - $at->getTimestamp()) <= self::MATCH_SECONDS) {
                return $leadId;
            }
        }

        return null;
    }

    /** The person who answered, unless somebody already said who, or a person set it. */
    private static function fillDispatcher($query, string $name): void
    {
        $query->whereNull('dispatcher')->whereNull('dispatcher_by_user_id')
            ->toBase()->update(['dispatcher' => mb_substr($name, 0, 120)]);
    }

    /** @return array<string, list<array{0: int, 1: string}>> Local Services calls by the caller's ten digits */
    private function lsCalls(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $by = [];
        foreach (LeadConversation::query()
            ->join('leads', 'leads.id', '=', 'lead_conversations.lead_id')
            ->where('leads.source', Lead::SOURCE_LOCAL_SERVICES)
            ->where('lead_conversations.channel', LeadConversation::CHANNEL_PHONE_CALL)
            ->where('lead_conversations.participant', LeadConversation::FROM_CONSUMER)
            // Google's calls only: a RingCentral call filed on the caller's LS
            // lead is not one, and counting it matched every such call to
            // itself (0.0.0441's first run withdrew 50 that way).
            ->where('lead_conversations.remote_id', 'not like', 'rc\_%')
            ->whereBetween('lead_conversations.occurred_at', [$from->subHour(), $to->addHour()])
            ->get(['leads.phone_digits', 'lead_conversations.occurred_at', 'lead_conversations.lead_id']) as $row) {
            if (($d = self::ten($row->phone_digits)) !== null) {
                $by[$d][] = [CarbonImmutable::parse($row->occurred_at)->getTimestamp(), (string) $row->lead_id];
            }
        }

        return $by;
    }

    /** The caller's inbox lead from the last 30 days, newest first. */
    private function leadFor(string $digits, CarbonImmutable $at): ?Lead
    {
        return CallerLead::find($digits, $at);
    }

    /**
     * One missed-call event per caller per hour (Jose, 2026-11-17: a caller
     * who rang five times in two minutes got five texts and every admin five
     * bells). Atomic, so calls in one sync and parallel runs share it.
     */
    public static function firstMissedThisHour(Lead $lead): bool
    {
        return \Illuminate\Support\Facades\Cache::add('lead-missed-call:'.$lead->getKey(), 1, now()->addHour());
    }
}
