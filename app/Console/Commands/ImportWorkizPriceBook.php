<?php

namespace App\Console\Commands;

use App\Support\Social\SocialProvider;
use App\Models\Franchise;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServiceGroup;
use App\Models\SocialConnection;
use App\Models\User;
use App\Support\Automations\EventEmitter;
use App\Support\Files\AttachmentUploader;
use App\Support\Numbering\RecordNumberGenerator;
use App\Support\Tenancy\TenantContext;
use App\Support\Workiz\WorkizV2;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Workiz price book -> Services (the Price book), one branch per connection.
 *
 * Each Workiz account is one branch, and the same item is priced differently
 * per branch (DMV's Level 1 sweep is not CT's), so an item lands on its
 * branch: company = the branch's company, franchise = the branch. Rows are
 * keyed by (connection, ITM- id): a re-run updates, never duplicates.
 *
 * The /items LIST carries no description or image (measured 2026-10-09), so
 * each item is read once by id, paced, for description and imageUrl. The
 * image is centre-cropped square and stored through AttachmentUploader, only
 * when the row has no photo yet: a photo somebody chose is never replaced.
 *
 * Workiz `category` becomes the branch's service group (the catalogue's kind).
 * A name already used by a different row in the same branch is skipped and
 * listed, because names are unique per place.
 *
 * Dry run unless --write.
 */
class ImportWorkizPriceBook extends Command
{
    protected $signature = 'ezbizi:import-workiz-price-book
        {--connection= : One Workiz connection id}
        {--write : Write; without it nothing changes}
        {--no-photos : Skip image downloads}';

    protected $description = 'Import every Workiz price-book item into Services, per branch.';

    public function handle(TenantContext $tenant, RecordNumberGenerator $numbers, EventEmitter $events, AttachmentUploader $uploader): int
    {
        $write = (bool) $this->option('write');
        $this->line($write ? 'WRITING' : 'DRY RUN (add --write)');

        $connections = SocialConnection::query()->withoutGlobalScopes()
            ->where('provider', SocialProvider::Workiz->value)
            ->when($this->option('connection'), fn ($q, $id) => $q->whereKey($id))
            ->get()
            ->filter(fn (SocialConnection $c) => WorkizV2::uses($c));

        $totals = ['made' => 0, 'updated' => 0, 'skipped' => 0, 'photos' => 0, 'failed' => 0];

        foreach ($connections as $connection) {
            $organization = Organization::query()->withoutGlobalScopes()->find($connection->organization_id);
            if ($organization === null) {
                continue;
            }

            $tenant->run($organization, function () use ($connection, $write, $numbers, $events, $uploader, &$totals) {
                $franchise = Franchise::query()->find($connection->scope_id);
                if ($franchise === null) {
                    $this->warn("connection {$connection->id}: no branch, skipped");

                    return;
                }
                $actor = $this->actor();
                $this->line("== {$franchise->name}");

                foreach ($this->items($connection) as $row) {
                    $result = $this->land($connection, $franchise, $row, $write, $numbers, $events, $uploader, $actor);
                    $totals[$result]++;
                    if ($result === 'photos') {
                        $totals['updated']++;
                    }
                }
            });
        }

        $this->line(json_encode($totals));

        return self::SUCCESS;
    }

    /** @return iterable<array<string, mixed>> */
    private function items(SocialConnection $connection): iterable
    {
        for ($page = 1; ; $page++) {
            $list = WorkizV2::send($connection, 'GET', '/items', ['page' => $page, 'pageSize' => 300]);
            $data = $list['data']['data'] ?? [];
            foreach ($data as $item) {
                yield $item;
            }
            if (! ($list['data']['hasMore'] ?? false) || $data === []) {
                return;
            }
        }
    }

    private function land(SocialConnection $connection, Franchise $franchise, array $item, bool $write, RecordNumberGenerator $numbers, EventEmitter $events, AttachmentUploader $uploader, ?User $actor): string
    {
        $name = trim((string) ($item['name'] ?? ''));
        $id = (string) ($item['id'] ?? '');
        if ($name === '' || $id === '') {
            return 'skipped';
        }

        usleep(300_000); // Workiz bursts ~40 calls then 429s; single reads are paced.
        $one = WorkizV2::send($connection, 'GET', '/items/'.$id)['data'] ?? [];
        $one = $one['data'] ?? $one;
        $one = isset($one[0]) ? $one[0] : $one;

        $service = Service::query()->where('workiz_connection_id', $connection->id)->where('workiz_id', $id)->first();
        $clash = Service::query()
            ->where('company_id', $franchise->company_id)->where('franchise_id', $franchise->id)
            ->where('name', $name)
            ->when($service, fn ($q) => $q->whereKeyNot($service->id))
            ->exists();
        if ($clash) {
            $this->line("  SKIP name taken in this branch | {$name}");

            return 'skipped';
        }

        $fields = [
            'name' => $name,
            'description' => filled($one['description'] ?? null) ? trim((string) $one['description']) : null,
            'type' => ($item['type'] ?? '') === 'product' ? 'product' : 'service',
            'price_minor' => isset($item['price']) && (float) $item['price'] > 0 ? (int) round((float) $item['price'] * 100) : null,
            'cost_minor' => isset($item['cost']) && (float) $item['cost'] > 0 ? (int) round((float) $item['cost'] * 100) : null,
            'model' => filled($item['model'] ?? null) ? (string) $item['model'] : null,
            'brand' => filled($one['brand'] ?? null) ? (string) $one['brand'] : null,
            'taxable' => (bool) ($item['taxable'] ?? false),
            'bookable' => (bool) ($item['booking'] ?? false),
            'active' => (bool) ($item['active'] ?? true),
        ];

        if (! $write) {
            $this->line(sprintf('  %s %s | %s', $service ? 'WOULD UPDATE' : 'WOULD MAKE  ', filled($one['imageUrl'] ?? null) ? '+img' : '    ', $name));

            return $service ? 'updated' : 'made';
        }

        $made = $service === null;
        $service = DB::transaction(function () use ($service, $fields, $franchise, $connection, $id, $item, $numbers, $events) {
            $group = filled($item['category'] ?? null)
                ? ServiceGroup::query()->firstOrCreate([
                    'company_id' => $franchise->company_id,
                    'franchise_id' => $franchise->id,
                    'name' => trim((string) $item['category']),
                ])
                : null;

            if ($service === null) {
                $service = Service::create($fields + [
                    'company_id' => $franchise->company_id,
                    'franchise_id' => $franchise->id,
                    'number' => $numbers->next(RecordNumberGenerator::SERVICES, $franchise),
                    'group_id' => $group?->id,
                    'workiz_connection_id' => $connection->id,
                    'workiz_id' => $id,
                ]);
                $events->emit('service.created', $service, ['after' => $service->only(array_keys($fields))]);
            } else {
                $before = $service->only(array_keys($fields));
                $service->fill($fields + ['group_id' => $group?->id ?? $service->group_id])->save();
                $events->emit('service.updated', $service, ['before' => $before, 'after' => $service->only(array_keys($fields))]);
            }

            return $service;
        });

        $this->line(sprintf('  %s | %s', $made ? 'MADE   ' : 'UPDATED', $name));

        if (! $this->option('no-photos') && $actor && filled($one['imageUrl'] ?? null) && ! $service->attachments()->exists()) {
            $file = $this->squareImage((string) $one['imageUrl']);
            if ($file !== null) {
                $uploader->upload($actor, $service, $file, 'services');

                return $made ? 'made' : 'photos';
            }
        }

        return $made ? 'made' : 'updated';
    }

    private function squareImage(string $url): ?UploadedFile
    {
        $bytes = @file_get_contents($url);
        $src = $bytes === false ? false : @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $side = min($w, $h);
        $out = min($side, 1024);
        $dst = imagecreatetruecolor($out, $out);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), $out, $out, $side, $side);
        $tmp = tempnam(sys_get_temp_dir(), 'wzpb');
        imagejpeg($dst, $tmp, 88);

        return new UploadedFile($tmp, 'service.jpg', 'image/jpeg', null, true);
    }

    /** Who the photos are recorded as uploaded by: the organization's first administrator. */
    private function actor(): ?User
    {
        return User::query()
            ->whereIn('role_id', Role::query()->where('name', 'Administrator')->pluck('id'))
            ->orderBy('created_at')
            ->first();
    }
}
