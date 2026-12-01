<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\SocialConnection;
use App\Models\TaskBoard;
use App\Support\Social\SocialProvider;
use App\Support\Tasks\Monday\MondayClient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Desk 11-24 (Jose: "watch for any new stuff"): every active Monday board the
 * connection can see has a Task Board mirror. One without (DMV NEW, made by
 * Shoval and found by hand) is reported each hour until it is imported with
 * ezbizi:monday-import-boards; the report reaches the error log the desk reads.
 */
class MondayUnmirrored extends Command
{
    protected $signature = 'ezbizi:monday-unmirrored';

    protected $description = 'Import active Monday boards that have no Task Board mirror';

    public function handle(TenantContext $tenant): int
    {
        $missing = [];
        $ids = [];
        $kinds = [];
        foreach (SocialConnection::query()->withoutGlobalScopes()->where('provider', SocialProvider::Monday->value)
            ->where('status', SocialConnection::STATUS_CONNECTED)->get() as $connection) {
            $api = MondayClient::for($connection);
            $there = [];
            for ($page = 1; ; $page++) {
                $boards = $api->query('query($p:Int!){ boards(limit:100, page:$p, state:active) { id name type board_kind } }', ['p' => $page])['boards'] ?? [];
                foreach ($boards as $b) {
                    // Subitem boards are part of their parent's mirror.
                    if (($b['type'] ?? 'board') === 'board') {
                        $there[(string) $b['id']] = (string) $b['name'];
                        $kinds[(string) $b['id']] = (string) ($b['board_kind'] ?? 'public');
                    }
                }
                if (count($boards) < 100) {
                    break;
                }
            }
            $here = $tenant->run(Organization::query()->withoutGlobalScopes()->findOrFail($connection->organization_id),
                fn () => TaskBoard::query()->withTrashed()->where('external_ref', 'like', 'monday:%')->pluck('external_ref')
                    ->map(fn ($r) => substr((string) $r, 7))->flip()->all());
            foreach (array_diff_key($there, $here) as $id => $name) {
                $missing[] = "{$name} ({$id})";
                $ids[$id] = $connection->id;
            }
        }

        if ($missing === []) {
            $this->line('Every active Monday board is mirrored.');

            return self::SUCCESS;
        }
        // Desk 12-01 (Jose added to 11 boards, none imported): a new board is imported, not just reported,
        // as a private custom board with Monday's owners and subscribers; webhooks follow.
        $map = storage_path('app/monday-unmirrored-'.now()->format('YmdHis').'.json');
        file_put_contents($map, json_encode(array_map(fn ($id) => self::target($kinds[$id] ?? 'public', $there[$id] ?? ''), array_combine(array_keys($ids), array_keys($ids)))));
        $code = $this->call('ezbizi:monday-import-boards', ['--map' => $map]);
        @unlink($map);
        $this->call('ezbizi:monday-webhooks');
        if ($code !== self::SUCCESS) {
            report(new \RuntimeException('Monday boards not imported: '.implode(', ', $missing)));
        }

        return $code;
    }

    /**
     * Desk 12-01 (Jose: "link the boards to their owners"): private on Monday is private here, and a
     * " - CT" style suffix puts the board on that A-1 Chimney branch.
     */
    public static function target(string $kind, string $name): array
    {
        $branches = ['CT' => 'Connecticut', 'DMV' => 'DMV', 'NJ' => 'New Jersey', 'TX' => 'Texas', 'IL' => 'Illinois',
            'OH' => 'Ohio', 'GA' => 'Georgia', 'NY' => 'New York', 'MA' => 'Massachusetts'];
        $t = ['target' => 'custom', 'visibility' => $kind === 'private' ? 'private' : 'main'];
        if (preg_match('/(CT|DMV|NJ|TX|IL|OH|GA|NY|MA)\s*$/', trim($name), $m)) {
            $t['scope'] = ['company' => 'A-1 Chimney', 'franchise' => $branches[$m[1]]];
        }

        return $t;
    }
}
