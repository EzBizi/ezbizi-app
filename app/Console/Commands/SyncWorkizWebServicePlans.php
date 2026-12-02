<?php

namespace App\Console\Commands;

use App\Models\SocialConnection;
use App\Support\Tenancy\TenantContext;
use App\Support\Workiz\WorkizRecords;
use App\Support\Workiz\WorkizWebSession;
use Illuminate\Console\Command;

/**
 * Workiz's Service Plans (Membership, 2026-12-02): no API has them, so each
 * account's plan templates (GET core-service servicePlans) and its clients'
 * plans (POST clientsPlans/plansByAccountId, the Service Plans page's own
 * table read) land whole as workiz_records 'service_plan' and 'client_plan'.
 * Read-only on Workiz; Memberships builds its plans from these rows.
 */
class SyncWorkizWebServicePlans extends Command
{
    protected $signature = 'ezbizi:workiz-web-service-plans';

    protected $description = 'Read Workiz service plan templates and client plans through the web session';

    private const PAGE = 100;

    public function handle(TenantContext $tenant): int
    {
        $read = WorkizWebSession::eachConnection($tenant, fn (SocialConnection $connection) => $this->connection($connection));
        $this->info($read.' Workiz service plan row(s) read.');

        return self::SUCCESS;
    }

    private function connection(SocialConnection $connection): int
    {
        $count = 0;

        foreach (WorkizWebSession::accounts($connection) as $account => $name) {
            $franchise = WorkizWebSession::franchiseFor($connection, (string) $account, $name);

            if ($franchise === null) {
                continue;
            }

            $result = WorkizWebSession::inAccount($connection, (string) $account, function () use ($connection) {
                $plans = WorkizWebSession::call($connection, '/core-service/api/servicePlans');

                if ($plans['refused'] !== null) {
                    return ['refused' => $plans['refused']];
                }

                $templates = (array) ($plans['data']['data'] ?? []);
                $accountId = (string) ($templates[0]['accountId'] ?? '');
                $clients = [];

                // Only an account with templates can have client plans; its id is the one Workiz files them under.
                for ($page = 0; $accountId !== ''; $page++) {
                    $got = WorkizWebSession::call($connection, '/core-service/api/clientsPlans/plansByAccountId',
                        ['accountId' => $accountId, 'page' => $page, 'pageSize' => self::PAGE, 'filters' => (object) []]);

                    if ($got['refused'] !== null) {
                        return ['refused' => $got['refused']];
                    }

                    $rows = (array) ($got['data']['aaData'] ?? []);
                    array_push($clients, ...$rows);

                    if (count($rows) < self::PAGE || $page + 1 >= (int) ($got['data']['pages'] ?? 1)) {
                        break;
                    }
                }

                return ['refused' => null, 'templates' => $templates, 'clients' => $clients];
            });

            if (($result['refused'] ?? null) !== null) {
                $this->warn($name.': '.$result['refused']);

                if (in_array($result['refused'], [WorkizWebSession::EXPIRED, WorkizWebSession::BUSY], true)) {
                    break;
                }

                continue;
            }

            $count += WorkizRecords::landRows($connection, $franchise->getKey(), 'service_plan', array_map(fn (array $t) => [
                'remote_id' => (string) $t['_id'], 'amount' => $t['price'] ?? null, 'status' => ! empty($t['archived']) ? 'archived' : 'active',
                'starts_at' => isset($t['createdAt']) ? \Illuminate\Support\Carbon::parse($t['createdAt'])->utc() : null, 'payload' => $t,
            ], array_filter($result['templates'], fn ($t) => is_array($t) && isset($t['_id']))));

            $count += WorkizRecords::landRows($connection, $franchise->getKey(), 'client_plan', array_map(fn (array $p) => [
                'remote_id' => (string) $p['_id'], 'amount' => $p['amount'] ?? null, 'status' => isset($p['status']) ? (string) $p['status'] : null,
                'starts_at' => isset($p['startDate']) ? \Illuminate\Support\Carbon::parse($p['startDate'])->utc() : null, 'payload' => $p,
            ], array_filter($result['clients'], fn ($p) => is_array($p) && isset($p['_id']))));
        }

        return $count;
    }
}
