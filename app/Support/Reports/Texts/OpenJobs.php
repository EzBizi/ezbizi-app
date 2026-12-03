<?php

namespace App\Support\Reports\Texts;

use App\Models\Franchise;
use App\Models\SocialConnection;
use App\Support\Social\SocialProvider;
use App\Support\Tenancy\TenantContext;
use App\Support\Workiz\WorkizWebSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Merav's Workiz custom report "Open Jobs" (2026-12-02): sold jobs over $1, under $1 still due
 * (paid, so they should be closed), not Done or Canceled, not tagged PAID IN FULL, across every
 * A-1 account. "You need to update the list by yourself from workiz": each run reads it live
 * through the Workiz web login; when it cannot, EzBizi's copy of Workiz stands in and the
 * message says so.
 */
final class OpenJobs
{
    /**
     * Her view's own query (custom view 3959), as the page asks for it (Workiz session, 12-02).
     * The tag ids are PAID IN FULL in each A-1 account.
     */
    public const QUERY = [
        'isSold' => ['is yes' => true],
        'status' => ['is none of' => ['Done', 'Canceled']],
        'jobTotalPrice' => ['greater than' => 1],
        'jobAmountDue' => ['less than' => 1],
        'tags' => ['is none of' => ['589449', '798510', '831895', '838865', '848839', '866136', '869945', '882223', '943609', '985172']],
    ];

    private const VIEW = '/reporting-service/custom-job-view/get-view?pageSize=100&page=%d&sortId=&sortDesc=&groupedSortId=&groupedSortDesc=';

    /**
     * The open jobs now, inside the tenant: each with its Workiz account's name ("A1 Chimney - NJ"),
     * its branch, number, crew and client. `note` says why they are not live, when they are not.
     *
     * @return array{rows: list<array{account: string, franchise_id: ?string, serial: string, crew: string, client: string}>, note: ?string, at: CarbonImmutable}
     */
    public static function read(CarbonImmutable $at): array
    {
        $live = self::live(self::QUERY);
        if ($live['rows'] === null) {
            return ['rows' => self::fromMirror(), 'at' => $at, 'note' => self::stale($at, $live['refused'])];
        }

        // Merav 12-03: "exclude the subcontractors from the list". A job stays when anyone on it is not one (or nobody is).
        $subs = self::subcontractors();
        $rows = array_values(array_filter($live['rows'], fn (array $r) => $r['tech_ids'] === [] || array_diff($r['tech_ids'], $subs) !== []));

        return ['rows' => self::unreached($rows, self::fromMirror(), $at), 'note' => null, 'at' => $at];
    }

    /**
     * Workiz users of type Subcontractor, by id, from each account's Team list (Settings › Team).
     * Workiz's type is `is_login`: "0" is a Subcontractor ("Can not login, can take jobs and get
     * messages"), "1" a User (its user form, measured 12-03: 66 across A-1's ten accounts).
     *
     * @return list<string>
     */
    private static function subcontractors(): array
    {
        $connection = SocialConnection::query()->where('provider', SocialProvider::WorkizWeb->value)->where('status', 'connected')->first();
        $ids = [];
        foreach ($connection === null ? [] : WorkizWebSession::accounts($connection) as $acid => $name) {
            $got = WorkizWebSession::inAccount($connection, (string) $acid, fn () => WorkizWebSession::call($connection, '/ajaxc/team/'));
            if (($got['refused'] ?? null) !== null) {
                // ponytail: an account whose team cannot be read keeps its subcontractors' jobs on the list; logged, not noted.
                Log::warning('open jobs: Workiz team not read', ['account' => $name, 'refused' => $got['refused']]);

                continue;
            }
            foreach ((array) ($got['data']['data'] ?? []) as $u) {
                if (is_array($u) && (string) ($u['is_login'] ?? '1') === '0') {
                    $ids[] = (string) ($u['id'] ?? '');
                }
            }
        }

        return $ids;
    }

    /**
     * The live rows, and EzBizi's copy for a branch the Workiz login does not reach (12-02: an OH-based
     * login's view covered NJ, CT, OH and TX only), each such row saying so in `copy`. Not silently
     * absent: a branch Workiz did not send is not a branch with nothing open.
     *
     * @param  list<array<string, mixed>>  $live
     * @param  list<array<string, mixed>>  $copy
     * @return list<array<string, mixed>>
     */
    private static function unreached(array $live, array $copy, CarbonImmutable $at): array
    {
        $reached = array_flip(array_filter(array_column($live, 'franchise_id')));
        $note = "\u{26A0}\u{FE0F} EzBizi's Workiz login does not reach this account, so this list is EzBizi's copy of Workiz, last updated ".self::syncedAt($at).'.';

        return [...$live, ...array_map(fn (array $r) => ['copy' => $note] + $r,
            array_values(array_filter($copy, fn (array $r) => $r['franchise_id'] !== null && ! isset($reached[$r['franchise_id']]))))];
    }

    /**
     * Merav's second list (2026-12-02), for each branch's area managers: clients waiting on a reply,
     * Submitted jobs scheduled up to today ("all time by today include": move them to In Progress and
     * assign a tech), and Pending jobs with no tag. Read live from Workiz once a run for every branch's
     * rule; EzBizi's copy of the jobs when Workiz cannot be read, saying so.
     *
     * @return array{rows: list<array{section: string, account: string, franchise_id: ?string, serial: string, crew: string, client: string, date: ?string, text?: string}>, note: ?string, at: CarbonImmutable}
     */
    public static function followUps(CarbonImmutable $at): array
    {
        // ponytail: one read per run shared by the nine branch rules; a re-read within the hour reuses it.
        // Rows and note only: prod's cache unserializes no objects (serializable_classes false), so `at` stays out.
        $read = Cache::remember('workiz-followups:'.app(TenantContext::class)->idOrFail().':'.$at->format('Y-m-d\TH'), 1200,
            fn () => array_diff_key(self::readFollowUps($at), ['at' => true]));

        return $read + ['at' => $at];
    }

    private static function readFollowUps(CarbonImmutable $at): array
    {
        $end = $at->endOfDay();
        $submitted = self::live(['status' => ['is any of' => ['Submitted']], 'jobDate' => ['before' => $at->addDay()->toDateString()]]);
        $pending = $submitted['rows'] === null ? $submitted : self::live(['status' => ['is any of' => ['Pending']]]);
        if ($pending['rows'] === null) {
            [$rows, $note] = [self::waitingFromMirror(), self::stale($at, $pending['refused'])];
        } else {
            [$rows, $note] = [self::unreached([...$submitted['rows'], ...$pending['rows']], self::waitingFromMirror(), $at), null];
        }

        $unanswered = $note === null ? self::unanswered($rows) : ['rows' => [], 'refused' => null];
        if ($unanswered['refused'] !== null) {
            $note = "\u{26A0}\u{FE0F} Workiz's messages could not be read just now (".rtrim($unanswered['refused'], '.').').';
        }

        $out = $unanswered['rows'];
        foreach ($rows as $row) {
            $section = match (strtolower($row['status'])) {
                // Scheduled, and not after today: a Submitted job with no date is not one of these.
                'submitted' => $row['date'] !== null && CarbonImmutable::parse($row['date'])->lte($end) ? 'submitted' : null,
                'pending' => $row['tagged'] ? null : 'untagged',
                default => null,
            };
            if ($section !== null) {
                $out[] = ['section' => $section] + $row;
            }
        }

        return ['rows' => $out, 'note' => $note, 'at' => $at];
    }

    /** Submitted and Pending jobs from EzBizi's copy of Workiz, as the live rows. */
    private static function waitingFromMirror(): array
    {
        $copy = DB::table('workiz_jobs')->where('organization_id', app(TenantContext::class)->idOrFail())->whereIn(DB::raw('lower(status)'), ['submitted', 'pending'])
            ->get(['serial_id', 'franchise_id', 'status', 'scheduled_for', DB::raw("json_unquote(json_extract(payload, '$.FirstName')) as first_name"),
                DB::raw("json_unquote(json_extract(payload, '$.LastName')) as last_name"), DB::raw("json_extract(payload, '$.Team') as team"), DB::raw("json_extract(payload, '$.Tags') as tags")]);
        $branches = Franchise::query()->get()->keyBy('id');

        return $copy->map(fn ($j) => ['account' => isset($branches[$j->franchise_id]) ? BranchName::of($branches[$j->franchise_id]) : '', 'franchise_id' => $j->franchise_id,
            'serial' => (string) $j->serial_id, 'crew' => self::crew($j->team), 'client' => trim($j->first_name.' '.$j->last_name), 'status' => (string) $j->status,
            'date' => $j->scheduled_for === null ? null : CarbonImmutable::parse($j->scheduled_for, 'UTC')->toIso8601String(),
            'tagged' => (array) (json_decode((string) $j->tags, true) ?: []) !== []])->all();
    }

    /**
     * Client conversations whose last message is the client's, with no reply after it (Merav: "each
     * message with no reply"): Workiz › Messages, in each account the job rows came from. A sub-account
     * is opened by its id; the master (A-1: Nationwide) is "main", never switched into (Workiz refuses,
     * 12-03), and the login's own account_id is only where it signed in (A-1: OH, a sub-account).
     * Workiz's job texts go out as ours, so are never the last word; team chats and STOP are left out.
     *
     * @param  list<array<string, mixed>>  $jobs
     * @return array{rows: list<array<string, mixed>>, refused: ?string}
     */
    private static function unanswered(array $jobs): array
    {
        $connection = SocialConnection::query()->where('provider', SocialProvider::WorkizWeb->value)->where('status', 'connected')->first();
        if ($connection === null) {
            return ['rows' => [], 'refused' => 'no Workiz web login is connected'];
        }
        $subs = WorkizWebSession::accounts($connection);
        // ponytail: the master is known by its name (getInfo's = the view's, measured 12-03); id it if names drift.
        $accounts = collect($jobs)->filter(fn (array $r) => ($r['acid'] ?? '') !== '')->unique('acid')
            ->map(fn (array $r) => ['as' => isset($subs[$r['acid']]) ? (string) $r['acid'] : ($r['account'] === $subs['main'] ? 'main' : null)] + $r);
        if (count($subs) === 1 && $accounts->contains('as', null)) {
            // accounts() lists only "main" while another reader holds the login.
            return ['rows' => [], 'refused' => WorkizWebSession::BUSY];
        }
        [$rows, $refused] = [[], []];
        foreach ($accounts as $account) {
            // ponytail: the first page of each inbox (Workiz's newest); has_more's paging is not captured yet.
            $got = $account['as'] === null ? ['refused' => 'not among the accounts this login reaches']
                : WorkizWebSession::inAccount($connection, $account['as'], fn () => WorkizWebSession::call($connection, '/ajaxc/messaging/headers/'));
            if (($got['refused'] ?? null) !== null) {
                // One account Workiz will not open leaves the others read (12-03: Nationwide's refusal blanked all nine).
                $refused[] = $account['account'].': '.rtrim((string) $got['refused'], '.');

                continue;
            }
            [$name, $branch] = [$account['account'], $account['franchise_id']];
            foreach ((array) ($got['data']['data'] ?? []) as $h) {
                $text = trim((string) preg_replace('/\s+/', ' ', (string) ($h['message_plain'] ?? '')));
                if (! is_array($h) || ($h['last_message_direction'] ?? '') === 'outgoing' || ($h['menu_type'] ?? '') === 'Tech'
                    || ! empty($h['is_archived']) || $text === '' || preg_match('/^(stop|stopall|unsubscribe|cancel|end|quit|opt[\s-]?out)\W*$/i', $text) === 1
                    // Merav 12-03: Workiz Payments' dispute notices land in the client's thread; a client's own words stay.
                    || preg_match('/cardholder disputed this charge|the following dispute was|dispute was (not )?resolved in your business/i', $text) === 1) {
                    continue;
                }
                preg_match('/#\s?(\d{6,})/', $text, $job);
                $rows[] = ['section' => 'unanswered', 'account' => (string) $name, 'franchise_id' => $branch, 'serial' => $job[1] ?? '', 'crew' => '',
                    'client' => trim((string) ($h['name'] ?? '')) ?: (string) ($h['phone'] ?? ''), 'date' => (string) ($h['timestamp'] ?? ''),
                    'text' => mb_strimwidth($text, 0, 160, '…')];
            }
        }

        return ['rows' => $rows, 'refused' => $refused === [] ? null : implode('; ', $refused)];
    }

    private static function stale(CarbonImmutable $at, ?string $refused): string
    {
        return "\u{26A0}\u{FE0F} Workiz could not be read just now (".rtrim((string) $refused, '.')."). This list is EzBizi's copy of Workiz, last updated ".self::syncedAt($at).'.';
    }

    private static function syncedAt(CarbonImmutable $at): string
    {
        $synced = DB::table('workiz_jobs')->where('organization_id', app(TenantContext::class)->idOrFail())->max('synced_at');

        return $synced === null ? 'never' : CarbonImmutable::parse($synced, 'UTC')->setTimezone($at->getTimezone())->format('g:i A');
    }

    /**
     * A Workiz job view's rows now, read from the main account across every sub-account.
     *
     * @return array{rows: ?list<array{account: string, franchise_id: ?string, serial: string, crew: string, client: string, status: string, date: ?string, tagged: bool}>, refused: ?string}
     */
    private static function live(array $query): array
    {
        $connection = SocialConnection::query()->where('provider', SocialProvider::WorkizWeb->value)->where('status', 'connected')->first();
        if ($connection === null) {
            return ['rows' => null, 'refused' => 'no Workiz web login is connected'];
        }
        $read = WorkizWebSession::inAccount($connection, 'main', function () use ($connection, $query) {
            // From the main account, whatever a cut-short read left it in: its view covers every sub-account.
            WorkizWebSession::call($connection, '/ajaxc/franchise/goToMaster/');
            $rows = [];
            // Pages count from 1: page 0 is page 1 again (measured 12-02: 189 jobs read as 100 + the same 100 + 89).
            for ($page = 1; $page <= 20; $page++) {
                $got = WorkizWebSession::call($connection, sprintf(self::VIEW, $page), ['query' => $query, 'crudLoads' => new \stdClass,
                    'customFields' => [], 'settings' => ['jobByUUID' => false, 'showSubAccounts' => true]], headers: ['Cache' => 'no-cache', 'React' => 'true']);
                if ($got['refused'] !== null || ! is_array($got['data']['data'] ?? null)) {
                    return ['data' => null, 'refused' => $got['refused'] ?? 'Workiz did not send the list'];
                }
                foreach ($got['data']['data'] as $row) {
                    $rows[($row['accountId'] ?? '').':'.($row['jobSerial'] ?? '')] = $row;
                }
                if ($got['data']['data'] === [] || count($rows) >= (int) ($got['data']['total'] ?? 0)) {
                    return ['data' => array_values($rows), 'refused' => null];
                }
            }

            return ['data' => null, 'refused' => 'the list ran past 2,000 jobs'];
        });
        if (($read['refused'] ?? null) !== null) {
            return ['rows' => null, 'refused' => $read['refused']];
        }

        // The crew by name from EzBizi's copy of the job (Workiz sends ids; all 100 of a 12-02 page matched).
        $branches = [];
        $org = app(TenantContext::class)->idOrFail();
        $copies = DB::table('workiz_jobs')->where('organization_id', $org)->whereIn('serial_id', array_map(fn ($r) => (string) ($r['jobSerial'] ?? ''), $read['data']))
            ->get(['serial_id', 'franchise_id', DB::raw("json_extract(payload, '$.Team') as team")]);
        $names = DB::table('workiz_team_members')->where('organization_id', $org)->pluck('name', 'remote_id');
        $rows = [];
        foreach ($read['data'] as $r) {
            $account = (string) ($r['subAccount'] ?? '');
            $branch = $branches[(string) ($r['accountId'] ?? '')] ??= WorkizWebSession::franchiseFor($connection, (string) ($r['accountId'] ?? ''), $account)?->getKey();
            $serial = (string) ($r['jobSerial'] ?? '');
            $copy = $copies->where('serial_id', $serial)->sortByDesc(fn ($c) => $c->franchise_id === $branch)->first();
            $crew = self::crew($copy?->team);
            if ($crew === 'Unassigned') {
                $crew = collect((array) json_decode((string) ($r['techIds'] ?? '[]'), true))->map(fn ($id) => $names[(string) $id] ?? "Tech {$id}")->implode(', ') ?: 'Unassigned';
            }
            $rows[] = ['acid' => (string) ($r['accountId'] ?? ''), 'account' => $account, 'franchise_id' => $branch, 'serial' => $serial, 'crew' => $crew,
                'tech_ids' => array_map('strval', (array) json_decode((string) ($r['techIds'] ?? '[]'), true)),
                'client' => trim(($r['firstName'] ?? '').' '.($r['lastName'] ?? '')) ?: (string) ($r['clientCompanyName'] ?? ''),
                'status' => (string) ($r['status'] ?? ''), 'date' => ($r['jobDate'] ?? null) ?: null,
                'tagged' => (array) (json_decode((string) ($r['tags'] ?? '[]'), true) ?: []) !== []];
        }

        return ['rows' => $rows, 'refused' => null];
    }

    /**
     * The same list from EzBizi's copy of Workiz, when Workiz cannot be read: Is Sold is not in the copy.
     *
     * @return list<array{account: string, franchise_id: ?string, serial: string, crew: string, client: string}>
     */
    public static function fromMirror(): array
    {
        $num = fn (string $key) => "cast(coalesce(nullif(json_unquote(json_extract(w.payload, '$.{$key}')), ''), 0) as decimal(12,2))";
        $branches = Franchise::query()->get()->keyBy('id');

        return DB::table('workiz_jobs as w')->where('w.organization_id', app(TenantContext::class)->idOrFail())->whereNotIn(DB::raw('lower(w.status)'), ['done', 'canceled'])
            ->whereRaw($num('JobTotalPrice').' > 1')->whereRaw($num('JobAmountDue').' < 1')
            ->get(['w.serial_id', 'w.franchise_id', DB::raw("json_unquote(json_extract(w.payload, '$.FirstName')) as first_name"),
                DB::raw("json_unquote(json_extract(w.payload, '$.LastName')) as last_name"), DB::raw("json_extract(w.payload, '$.Team') as team"),
                DB::raw("json_extract(w.payload, '$.Tags') as tags")])
            ->reject(fn ($j) => in_array('paid in full', array_map(fn ($t) => mb_strtolower(trim((string) $t)), (array) (json_decode((string) $j->tags, true) ?: [])), true))
            ->map(fn ($j) => ['account' => isset($branches[$j->franchise_id]) ? BranchName::of($branches[$j->franchise_id]) : '', 'franchise_id' => $j->franchise_id,
                'serial' => (string) $j->serial_id, 'crew' => self::crew($j->team), 'client' => trim($j->first_name.' '.$j->last_name)])
            ->values()->all();
    }

    /** A job's Team as Workiz lists it, names joined; Unassigned when nobody. */
    private static function crew(?string $team): string
    {
        return collect((array) (json_decode((string) $team, true) ?: []))
            ->map(fn ($t) => trim((string) (is_array($t) ? ($t['Name'] ?? $t['name'] ?? '') : $t)))->filter()->implode(', ') ?: 'Unassigned';
    }
}
