<?php

namespace App\Support\Workiz;

use App\Models\Company;
use App\Models\Franchise;
use App\Models\Organization;
use App\Models\SocialConnection;
use App\Support\Social\MetaAdInsights;
use App\Support\Social\SocialProvider;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * A signed-in Workiz web session, kept on the box and used for the reports
 * Workiz's API does not carry (Jose, 2026-10-20: "a worker on the app box").
 *
 * Workiz's login sits behind a Cloudflare CAPTCHA, so EzBizi never signs in:
 * a person signs in in their own browser and sends the session here
 * (WorkizWebSessionController). Its cookies alone answer "Session Expired";
 * the calls also need Origin, Referer, X-Requested-With, User-Id and
 * Account-Id (A1 Tools' notes, 2026-08-03). The franchise a call reads is
 * chosen server-side by `sajFranchise`, which franchiseLogin moves, so every
 * franchise read runs under one lock per login.
 */
final class WorkizWebSession
{
    public const ORIGIN = 'https://app.workiz.com';

    public const COOKIES = ['sendajob_sessid', 'sendajob_user', 'sajFranchise'];

    public const UNMATCHED = 'No branch matches this account. Choose one.';

    public const BUSY = 'Another Workiz read was using this login; it is read next time.';

    public const EXPIRED = 'Workiz signed this session out. Sign in to Workiz and send the session to EzBizi again.';

    /**
     * Run $read inside the organization of every connected Workiz web login,
     * and add up what each returns. $read is handed the login and the total so
     * far (the job-companies read spends one limit across all of them).
     *
     * @param  callable(SocialConnection, int): int  $read
     */
    public static function eachConnection(TenantContext $tenant, callable $read): int
    {
        $total = 0;

        $connections = SocialConnection::query()->withoutGlobalScopes()
            ->where('provider', SocialProvider::WorkizWeb->value)->where('status', 'connected')->get();

        foreach ($connections as $connection) {
            $organization = Organization::query()->withoutGlobalScopes()->find($connection->organization_id);

            if ($organization !== null) {
                $total += $tenant->run($organization, fn () => $read($connection, $total));
            }
        }

        return $total;
    }

    /**
     * Keep the cookies a person sent, after one call proves them. Answers the
     * refusal, or null.
     *
     * @param  array<string, string>  $cookies
     */
    public static function adopt(SocialConnection $connection, array $cookies): ?string
    {
        $cookies = array_intersect_key(array_map('strval', $cookies), array_flip(self::COOKIES));
        $user = preg_match('/^userid_(\d+)$/', (string) base64_decode(rawurldecode($cookies['sendajob_user'] ?? ''), true), $m) ? $m[1] : null;

        if (! isset($cookies['sendajob_sessid']) || $user === null) {
            return 'That is not a signed-in Workiz session. Sign in at app.workiz.com first, then send it.';
        }

        // A different Workiz person than this company's login is another company's
        // session (Desk 11-30: an Everdoors capture must never replace A-1's).
        $held = (string) (($connection->credentials ?? [])['user_id'] ?? '');
        if ($held !== '' && $held !== $user) {
            return 'This is a different Workiz login than the one this company uses. Send it from the Integrations page of the company it belongs to.';
        }

        // A signed-out session is sent to /login; never followed.
        $home = Http::withoutRedirecting()->withHeaders(['Cookie' => self::cookieHeader($cookies)])->timeout(30)->get(self::ORIGIN.'/root/home');
        $account = preg_match('/accountId["\']?\s*[:=]\s*["\']?(\d+)/', $home->body(), $a) ? $a[1] : null;

        if (! $home->ok() || $account === null) {
            return self::EXPIRED;
        }

        $connection->connect(['cookies' => $cookies, 'user_id' => $user, 'account_id' => $account]
            + array_intersect_key((array) ($connection->credentials ?? []), ['accounts' => 1]));
        $connection->forceFill(['status' => 'connected', 'status_reason' => null, 'last_reached_at' => now()])->save();

        return null;
    }

    /**
     * One internal call. JSON in and out; the cookie jar follows Set-Cookie,
     * so a franchise switch carries into the next call. A $file
     * ['name', 'bytes', 'mime'] goes as Workiz's own `the_file` multipart
     * field, with $json as the other form fields. $headers adds to Workiz's
     * own (the reporting service also wants React and Cache: Reports' open jobs).
     *
     * @return array{data: mixed, refused: ?string}
     */
    public static function call(SocialConnection $connection, string $path, ?array $json = null, string $form = '', ?array $file = null, array $headers = []): array
    {
        $cred = (array) $connection->credentials;
        $request = Http::withoutRedirecting()->withHeaders([
            'Cookie' => self::cookieHeader((array) ($cred['cookies'] ?? [])),
            'Origin' => self::ORIGIN, 'Referer' => self::ORIGIN.'/root/home', 'X-Requested-With' => 'XMLHttpRequest',
            'User-Id' => (string) ($cred['user_id'] ?? ''), 'Account-Id' => (string) ($cred['account_id'] ?? ''), 'Accept' => 'application/json',
        ] + $headers)->timeout(60);

        $response = match (true) {
            $file !== null => $request->attach('the_file', $file['bytes'], $file['name'], ['Content-Type' => $file['mime']])
                ->post(self::ORIGIN.$path, $json ?? []),
            $json !== null => $request->post(self::ORIGIN.$path, $json),
            $form !== '' => $request->withBody($form, 'application/x-www-form-urlencoded; charset=UTF-8')->post(self::ORIGIN.$path),
            default => $request->get(self::ORIGIN.$path),
        };

        if (trim($response->body()) === 'Session Expired' || $response->status() === 401 || $response->redirect()) {
            $was = $connection->getOriginal('status');
            $connection->forceFill(['status' => 'expired', 'status_reason' => self::EXPIRED])->save();

            // Told once, on the way into expired (11-20..11-30 it lapsed silently for 10 days).
            if ($was !== 'expired') {
                self::tellAdmins($connection);
            }

            return ['data' => null, 'refused' => self::EXPIRED];
        }

        // Not the URL in a message: only the status.
        if (! $response->successful()) {
            return ['data' => null, 'refused' => 'Workiz answered '.$response->status().'.'];
        }

        $jar = (array) ($cred['cookies'] ?? []);
        foreach ($response->cookies() as $cookie) {
            if (in_array($cookie->getName(), self::COOKIES, true)) {
                $jar[$cookie->getName()] = (string) $cookie->getValue();
            }
        }

        if ($jar !== ($cred['cookies'] ?? [])) {
            $connection->connect(['cookies' => $jar] + $cred);
            $connection->save();
        }

        return ['data' => $response->json() ?? $response->body(), 'refused' => null];
    }

    private static function tellAdmins(SocialConnection $connection): void
    {
        $org = \App\Models\Organization::query()->withoutGlobalScopes()->find($connection->organization_id);

        if ($org === null) {
            return;
        }

        app(\App\Support\Tenancy\TenantContext::class)->run($org, fn () => app(\App\Support\Notifications\NotificationDispatcher::class)->dispatch(
            title: 'Workiz web login expired',
            body: 'EzBizi can no longer read Workiz reports (profit, costs, payments). Sign in to Workiz in Chrome, then press Sign in again on the Workiz web login card in Integrations.',
            subject: $connection, source: 'workiz_web_expired', urgent: true,
            roleIds: \App\Models\Role::query()->where('name', \App\Models\Role::ADMINISTRATOR)->pluck('id')->all(),
        ));
    }

    /**
     * The accounts this login reaches: 'main' plus each sub-account by its
     * Workiz id, with its name.
     *
     * @return array<string, string>
     */
    public static function accounts(SocialConnection $connection): array
    {
        // Under the login's own lock (audit 11-27: switching to master unlocked let a
        // concurrent sub-account read land master data under a branch).
        try {
            return Cache::lock('workiz-web:'.$connection->getKey(), 300)->block(120, fn () => self::listAccounts($connection));
        } catch (LockTimeoutException) {
            // Busy: the caller's own inAccount() then meets the same lock and says BUSY.
            return ['main' => 'Main account'];
        }
    }

    /** @return array<string, string> */
    private static function listAccounts(SocialConnection $connection): array
    {
        // Back to the master first: a session left inside a sub-account (a read
        // cut short, or the person's own switching) lists no accounts at all
        // and calls the sub-account "main" (measured on A-1, 2026-10-29: NJ).
        self::call($connection, '/ajaxc/franchise/goToMaster/');

        // The account switcher's own list (main.js getSubAccounts), measured 2026-10-21: A-1's nine.
        $read = self::call($connection, '/ajaxc/franchise/');
        // The signed-in account by its own name ("A1 Chimney - Nationwide"), which is what files it to a branch.
        $info = self::call($connection, '/ajaxc/account/getInfo/');
        $accounts = ['main' => trim((string) ($info['data']['data']['account_name'] ?? $info['data']['account_name'] ?? '')) ?: 'Main account'];

        foreach ((array) ($read['data']['data'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['invite_status'] ?? '') === '1' && (string) ($row['status'] ?? '') !== '0'
                && ! in_array(strtolower((string) ($row['account_status'] ?? '')), ['canceled', 'expired'], true)) {
                $accounts[(string) $row['fid']] = trim((string) ($row['account_custom_name'] ?? ''));
            }
        }

        return $accounts;
    }

    /**
     * Run $read inside one Workiz account, one account at a time per login,
     * and come back to the main account after.
     */
    public static function inAccount(SocialConnection $connection, string $account, callable $read): mixed
    {
        // Another reader holds the login (payments, estimate links and lists share it): this account waits for the next run.
        try {
            return self::locked($connection, $account, $read);
        } catch (LockTimeoutException) {
            return ['data' => null, 'refused' => self::BUSY];
        }
    }

    private static function locked(SocialConnection $connection, string $account, callable $read): mixed
    {
        return Cache::lock('workiz-web:'.$connection->getKey(), 300)->block(120, function () use ($connection, $account, $read) {
            // A reader killed mid-account skips its finally and parks the login there (OH, 12-02: every read saw 4 of 9 accounts).
            self::call($connection, '/ajaxc/franchise/goToMaster/');

            if ($account !== 'main') {
                $in = self::call($connection, '/ajaxc/franchise/franchiseLogin/', ['acid' => $account, 'loginToRelated' => false]);

                if ($in['refused'] !== null || ($in['data']['flag'] ?? null) !== true) {
                    return ['data' => null, 'refused' => $in['refused'] ?? 'Workiz would not switch to this account, so it was not read.'];
                }
            }

            try {
                return $read();
            } finally {
                if ($account !== 'main') {
                    self::call($connection, '/ajaxc/franchise/goToMaster/');
                }
            }
        });
    }

    /**
     * Which EzBizi branch an account's books belong to (Jose, 2026-10-21: "can't
     * it be just assigned to the company?"). The branch of the login's company
     * whose name the Workiz account carries ("A1 Chimney - Nationwide" is
     * Nationwide), the longest such name if several; the tenant's own mapping
     * (`credentials.accounts`) overrides it. Null when neither names one.
     */
    /** The login's account whose books are this branch's, or null. */
    public static function accountFor(SocialConnection $connection, string $franchiseId): ?string
    {
        $account = collect(self::accounts($connection))
            ->search(fn ($name, $a) => self::franchiseFor($connection, (string) $a, (string) $name)?->getKey() === $franchiseId);

        return $account === false ? null : (string) $account;
    }

    /**
     * Take tags off a job in Workiz. v2's PUT {tags} only ever adds (measured
     * 2026-11-10 on NY Y7TCXI, and {tags: []} changes nothing); the job page's
     * own POST /ajaxc/jobTags/remove/ {id, objectId, context: job} does it
     * (measured on NY 900018655: removed, then added back).
     *
     * @param  list<string>  $names
     * @return array{removed: list<string>, refused: ?string}
     */
    public static function removeJobTags(string $franchiseId, string $uuid, array $names): array
    {
        $login = SocialConnection::query()->where('provider', SocialProvider::WorkizWeb->value)->where('status', 'connected')->first();
        $account = $login === null ? null : self::accountFor($login, $franchiseId);

        if ($account === null) {
            return ['removed' => [], 'refused' => 'No Workiz web login reaches this branch, so tags can only be added in Workiz, not removed.'];
        }

        return self::inAccount($login, $account, function () use ($login, $uuid, $names) {
            $all = self::call($login, '/ajaxc/jobTags/getAll/');
            $job = self::call($login, '/ajaxc/job/get/'.rawurlencode($uuid).'/');
            $objectId = ((array) ($job['data']['data'] ?? $job['data'] ?? []))['id'] ?? null;

            if ($all['refused'] !== null || $job['refused'] !== null || ! is_numeric($objectId)) {
                return ['removed' => [], 'refused' => $all['refused'] ?? $job['refused'] ?? 'Workiz did not find this job.'];
            }

            $ids = collect((array) ($all['data']['data'] ?? $all['data']))->filter(fn ($t) => is_array($t))
                ->mapWithKeys(fn ($t) => [mb_strtolower(trim((string) ($t['name'] ?? ''))) => (string) ($t['id'] ?? '')]);
            $removed = [];

            foreach ($names as $name) {
                $id = $ids[mb_strtolower(trim($name))] ?? null;

                if ($id !== null && (self::call($login, '/ajaxc/jobTags/remove/', ['id' => $id, 'objectId' => (string) $objectId, 'context' => 'job'])['data']['flag'] ?? false) === true) {
                    $removed[] = $name;
                }
            }

            return ['removed' => $removed, 'refused' => null];
        });
    }

    public static function franchiseFor(SocialConnection $connection, string $account, string $name = ''): ?Franchise
    {
        $id = ((array) ($connection->credentials['accounts'] ?? []))[$account] ?? null;

        if ($id !== null) {
            return Franchise::query()->find($id);
        }

        $branches = Franchise::query()
            ->when($connection->scope_type === SocialConnection::SCOPE_COMPANY,
                fn ($q) => $q->whereIn('company_id', Company::find($connection->scope_id)?->subtreeCompanyIds() ?? []))
            ->get();

        // "A1 Chimney - CT": Workiz names A-1's accounts by state code.
        $tail = trim((string) strrchr('-'.$name, '-'), '- 	');
        $names = array_filter([$name, MetaAdInsights::STATES[strtoupper($tail)] ?? null]);

        return $branches->filter(fn (Franchise $f) => trim($f->name) !== ''
            && collect($names)->contains(fn (string $n) => stripos($n, trim($f->name)) !== false))
            ->sortByDesc(fn (Franchise $f) => mb_strlen($f->name))->first();
    }

    /**
     * The card's per-account line: when each account was last read and why
     * it was not, kept beside the session (Jose, 2026-10-21).
     */
    public static function note(SocialConnection $connection, string $account, string $what, ?string $refused): void
    {
        // Fresh: a call may just have marked the session expired, which a stale copy would undo.
        $connection = $connection->fresh();
        $cred = (array) $connection->credentials;
        $reads = (array) ($cred['reads'] ?? []);
        $reads[$account] = array_filter([
            $what.'_at' => $refused === null ? now()->toIso8601String() : ($reads[$account][$what.'_at'] ?? null),
            'error' => $refused,
        ] + ($reads[$account] ?? []), fn ($v, $k) => $k !== 'error' || $refused !== null, ARRAY_FILTER_USE_BOTH);
        // Credentials only: connect() would also mark an expired session connected.
        $connection->forceFill(['credentials' => ['reads' => $reads] + $cred])->save();
    }

    /** @param  array<string, string>  $cookies */
    private static function cookieHeader(array $cookies): string
    {
        return implode('; ', array_map(fn ($k, $v) => $k.'='.$v, array_keys($cookies), $cookies));
    }
}
