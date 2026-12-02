<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Support\Automations\EventEmitter;
use App\Support\Notifications\LeadNotificationText;
use App\Support\Reports\Experimental\RingCentralCallLog;
use App\Support\Settings\SettingsResolver;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Raises reports.call.missed for each new call the call report counts as
 * missed (Bar, 2026-10-07: a notification "whenever we're receiving a missed
 * call from the report"). Jose: "Yes, include voicemail"; blocked and rejected
 * calls, and spam that sat in the menu, are not missed calls.
 *
 * Who hears about it, and in what words, is the automation rule's
 * (Notifications); this only says that it happened, once per call.
 */
class WatchMissedCalls extends Command
{
    protected $signature = 'ezbizi:watch-missed-calls
        {--organization= : whose calls; defaults to the one organization with Workiz connected}';

    protected $description = 'Raise reports.call.missed for each new missed call in RingCentral';

    /** Brands by the start of the line the call reached (setting phone.ringcentral_companies). Anything else is no company. */
    private array $companies = [];

    public function handle(RingCentralCallLog $log, EventEmitter $events, TenantContext $tenant): int
    {
        $organization = TranscribeReportCalls::reportOrganization($this->option('organization'));

        if ($organization === null) {
            $this->warn('Which organization? Pass --organization.');

            return self::FAILURE;
        }

        // Inside the tenant, every account of it (audit 2026-11-27): read outside
        // one, only the first account's calls raised anything, and another
        // organization fell back to the env account's log.
        $raised = $tenant->run($organization, function () use ($log, $events, $organization) {
            $settings = app(SettingsResolver::class);
            // A call older than this is history, not news: no burst of the whole day after a deploy or an outage.
            $fresh = (int) $settings->get('phone.missed_call_fresh_minutes', $organization);
            $this->companies = (array) $settings->get('phone.ringcentral_companies', $organization);
            $now = CarbonImmutable::now((string) config('app.timezone'));
            $raised = 0;

            foreach ($log->accounts() as $account) {
                $log->only($account);
                if (! $log->configured()) {
                    continue;
                }
                // Cooling after a 429 (someone else's read, 12-02 01:27Z: the Leaderboard): left for
                // the next run, which still reads from phone.missed_call_fresh_minutes ago. It used to
                // throw, exit 1 and stop the other accounts' calls too (health sweep 12-02).
                if (($until = $log->coolingUntil()) !== null) {
                    $this->line("RingCentral is limiting account {$account} until {$until} UTC; its calls are read on the next run.");

                    continue;
                }
                // Every call on this account is its company's.
                $companyId = $log->companyId();
                $companyName = $companyId === null ? null : Company::query()->withoutGlobalScopes()->whereKey($companyId)->value('name');
                $names = null;

                // From phone.missed_call_fresh_minutes ago, not from midnight: a call at 23:59 is still
                // read by the run at 00:01. Yesterday then comes from its day cache.
                foreach ($log->forPeriod($now->subMinutes($fresh), $now) as $call) {
                    if ($call['answered_by'] !== null
                        || ! in_array($call['result'], ['Missed', 'Voicemail'], true)
                        || $call['id'] === null
                        || CarbonImmutable::parse((string) $call['started_at'])->lt($now->subMinutes($fresh))
                        // Atomic: the first run to see the call claims it.
                        || ! Cache::add('missed-call-raised:'.$call['id'], 1, now()->addDays(2))) {
                        continue;
                    }

                    $company = $this->company($call['queue']) ?? $companyName;
                    // RingCentral's label for the number they dialled; the queue when it has none.
                    $names ??= $log->numberNames();
                    $line = $names[$call['to_number']] ?? $call['queue'];

                    $events->emit('reports.call.missed', null, [
                        'headline' => LeadNotificationText::missedCallHeadline($company),
                        'details' => LeadNotificationText::missedCallDetails($call['from'], $line, voicemail: $call['result'] === 'Voicemail'),
                        'call_id' => $call['id'],
                        'started_at' => $call['started_at'],
                        'from' => $call['from'],
                        'to_number' => $call['to_number'],
                        'to_name' => $line,
                        // The task's title: who to call back, or, with no number, enough to find the call (desk, 11-18).
                        'task_title' => self::taskTitle($call['from'] ?? null, (string) $line, (string) $call['started_at']),
                        'queue' => $call['queue'],
                        'company' => $company,
                        // Which company's line it was, for a per-person company filter (2026-10-23).
                        'company_id' => $companyId,
                        // The branch the line belongs to: its number's place (Leads › Manage › Phone lines), else its market code.
                        'branch' => self::branchOf((string) $call['to_number'], (string) $line) ?? self::callersBranch((string) $call['from']),
                        'result' => $call['result'],
                    ]);

                    $raised++;
                }
            }
            $log->only(null);

            return $raised;
        });

        $this->info("Raised {$raised} missed call(s).");

        return self::SUCCESS;
    }

    private function company(?string $line): ?string
    {
        foreach ($this->companies as $prefix => $company) {
            if ($line !== null && $prefix !== '' && str_starts_with($line, (string) $prefix)) {
                return (string) $company;
            }
        }

        return null;
    }

    /** The branch name a dialed line belongs to, or null. */
    public static function branchOf(string $number, string $line): ?string
    {
        $settings = \App\Support\Settings\SettingsResolver::class;
        $branches = \App\Models\Franchise::query()->get(['id', 'name', 'company_id']);
        [, $franchiseId] = \App\Support\Leads\RingCentralLeadCalls::placeOf((string) (((array) $settings::forOrganization('leads.line_numbers'))[$number] ?? ''), $branches);
        if ($franchiseId !== null) {
            return $branches->firstWhere('id', $franchiseId)?->name;
        }
        $markets = array_change_key_case((array) $settings::forOrganization('leads.line_markets'), CASE_UPPER);
        $brands = array_change_key_case((array) $settings::forOrganization('leads.line_brands'), CASE_UPPER);

        return $markets[\App\Support\Leads\RingCentralLeadCalls::market($line, $brands)] ?? null;
    }

    /**
     * When the line names no branch (a person's extension, a brand line): the
     * caller's own record, by phone. Their newest open lead's branch, else
     * their customer's branch; null when neither says (desk for Jose, 2026-11-17).
     */
    public static function callersBranch(string $from): ?string
    {
        $ten = substr((string) preg_replace('/\D+/', '', $from), -10);
        if (strlen($ten) !== 10) {
            return null;
        }
        $lead = \App\Models\Lead::query()->where('phone', 'like', '%'.$ten)->whereNotNull('franchise_id')
            ->whereNotIn('status', [\App\Models\Lead::STATUS_NOT_A_LEAD, \App\Models\Lead::STATUS_LOST, \App\Models\Lead::STATUS_ARCHIVED])
            ->latest('received_at')->value('franchise_id');
        $place = $lead ?? \App\Models\Customer::query()->tap(fn ($q) => \App\Models\Customer::phoneLike($q, $ten))
            ->whereNotNull('owning_franchise_id')->latest()->value('owning_franchise_id');

        return $place === null ? null : \App\Models\Franchise::query()->whereKey($place)->value('name');
    }

    public static function taskTitle(?string $from, string $line, string $startedAt): string
    {
        if (filled($from)) {
            return trim($line.' '.$from);
        }
        $zone = (string) (\App\Support\Settings\SettingsResolver::forOrganization('timezone') ?: 'America/New_York');

        return 'Unknown caller (no number) · '.$line.' · '.\Carbon\CarbonImmutable::parse($startedAt)->setTimezone($zone)->format('M j g:i A');
    }
}
