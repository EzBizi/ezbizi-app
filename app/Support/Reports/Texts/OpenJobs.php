<?php

namespace App\Support\Reports\Texts;

use App\Models\Franchise;
use App\Models\SocialConnection;
use App\Support\Social\SocialProvider;
use App\Support\Tenancy\TenantContext;
use App\Support\Workiz\WorkizWebSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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
        $connection = SocialConnection::query()->where('provider', SocialProvider::WorkizWeb->value)->where('status', 'connected')->first();
        $live = $connection === null ? ['rows' => null, 'refused' => 'no Workiz web login is connected'] : self::live($connection);
        if ($live['rows'] !== null) {
            return ['rows' => $live['rows'], 'note' => null, 'at' => $at];
        }
        $copy = self::fromMirror();
        $synced = DB::table('workiz_jobs')->where('organization_id', app(TenantContext::class)->idOrFail())->max('synced_at');
        $when = $synced === null ? 'never' : CarbonImmutable::parse($synced, 'UTC')->setTimezone($at->getTimezone())->format('g:i A');

        return ['rows' => $copy, 'at' => $at,
            'note' => "\u{26A0}\u{FE0F} Workiz could not be read just now (".rtrim((string) $live['refused'], '.')."). This list is EzBizi's copy of Workiz, last updated {$when}."];
    }

    /** @return array{rows: ?list<array<string, ?string>>, refused: ?string} */
    private static function live(SocialConnection $connection): array
    {
        $read = WorkizWebSession::inAccount($connection, 'main', function () use ($connection) {
            // From the main account, whatever a cut-short read left it in: its view covers every sub-account.
            WorkizWebSession::call($connection, '/ajaxc/franchise/goToMaster/');
            $rows = [];
            for ($page = 0; $page < 20; $page++) {
                $got = WorkizWebSession::call($connection, sprintf(self::VIEW, $page), ['query' => self::QUERY, 'crudLoads' => new \stdClass,
                    'customFields' => [], 'settings' => ['jobByUUID' => false, 'showSubAccounts' => true]], headers: ['Cache' => 'no-cache', 'React' => 'true']);
                if ($got['refused'] !== null || ! is_array($got['data']['data'] ?? null)) {
                    return ['data' => null, 'refused' => $got['refused'] ?? 'Workiz did not send the list'];
                }
                $rows = [...$rows, ...$got['data']['data']];
                if ($got['data']['data'] === [] || count($rows) >= (int) ($got['data']['total'] ?? 0)) {
                    return ['data' => $rows, 'refused' => null];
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
            $rows[] = ['account' => $account, 'franchise_id' => $branch, 'serial' => $serial, 'crew' => $crew,
                'client' => trim(($r['firstName'] ?? '').' '.($r['lastName'] ?? '')) ?: (string) ($r['clientCompanyName'] ?? '')];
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
