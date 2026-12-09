<?php

declare(strict_types=1);

namespace App\Domain\Search\Services;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Shared\Support\DomainValueFormatter;
use App\Domain\Wilayah\Models\Wilayah;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Meilisearch\Client;
use Meilisearch\Exceptions\ApiException;
use RuntimeException;

class MeilisearchIndexService
{
    public const INDEX_PAKET = 'paket';

    public const INDEX_PENYEDIA = 'penyedia';

    public const INDEX_WILAYAH = 'wilayah';

    private const CHUNK_SIZE = 500;

    private const CONNECT_TIMEOUT_SECONDS = 1.5;

    private const SYNC_TIMEOUT_SECONDS = 15.0;

    private const TASK_TIMEOUT_MS = 30000;

    private const TASK_INTERVAL_MS = 50;

    /**
     * Build a Meilisearch client from current configuration so runtime config overrides take effect immediately.
     */
    public function makeClient(?float $timeoutSeconds = null): Client
    {
        $host = trim((string) config('jejakdana.meilisearch_host', ''));
        if ($host === '') {
            throw new RuntimeException('MEILISEARCH_HOST is not configured.');
        }

        $key = trim((string) config('jejakdana.meilisearch_key', ''));
        $httpClient = new GuzzleClient([
            'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
            'timeout' => $timeoutSeconds ?? self::SYNC_TIMEOUT_SECONDS,
        ]);

        return new Client(
            $host,
            $key !== '' ? $key : null,
            $httpClient,
        );
    }

    /**
     * Resolve the prefixed Meilisearch index UID for a logical entity bucket.
     */
    public function indexName(string $suffix): string
    {
        $prefix = trim((string) config('jejakdana.meilisearch_prefix', 'jejakdana_')) ?: 'jejakdana_';

        return $prefix.$suffix;
    }

    /**
     * @return array<string, string>
     */
    public function indexNames(): array
    {
        return [
            self::INDEX_PAKET => $this->indexName(self::INDEX_PAKET),
            self::INDEX_PENYEDIA => $this->indexName(self::INDEX_PENYEDIA),
            self::INDEX_WILAYAH => $this->indexName(self::INDEX_WILAYAH),
        ];
    }

    /**
     * Index all paket, penyedia, and wilayah records in 500-row chunks without exposing PII fields.
     *
     * @return array{paket: int, penyedia: int, wilayah: int, tasks: int}
     */
    public function syncAll(bool $wait = true): array
    {
        $client = $this->makeClient(self::SYNC_TIMEOUT_SECONDS);
        $taskUids = [];

        $paketQuery = Paket::query()
            ->select([
                'id',
                'public_id',
                'kode_paket',
                'nama',
                'tahun',
                'pagu',
                'status',
                'lokasi_text',
                'satker',
                'wilayah_id',
            ])
            ->with('wilayah:id,nama');

        $penyediaQuery = Penyedia::query()
            ->select([
                'id',
                'public_id',
                'nama',
                'bentuk_usaha',
                'wilayah_id',
            ])
            ->with('wilayah:id,nama');

        $wilayahQuery = Wilayah::query()
            ->select([
                'id',
                'kode_bps',
                'nama',
                'tipe',
            ]);

        $paketCount = $this->syncIndex(
            $client,
            $this->indexName(self::INDEX_PAKET),
            'public_id',
            ['nama', 'kode_paket', 'lokasi_text', 'satker', 'wilayah_nama'],
            $paketQuery,
            static fn (Paket $paket): array => [
                'public_id' => (string) $paket->public_id,
                'kode_paket' => (string) $paket->kode_paket,
                'nama' => (string) $paket->nama,
                'tahun' => (int) $paket->tahun,
                'wilayah_nama' => $paket->wilayah?->nama !== null ? (string) $paket->wilayah->nama : null,
                'pagu' => DomainValueFormatter::formatDecimal($paket->pagu),
                'status' => $paket->status instanceof StatusPaket ? $paket->status->value : (string) $paket->status,
                'lokasi_text' => $paket->lokasi_text !== null ? (string) $paket->lokasi_text : null,
                'satker' => $paket->satker !== null ? (string) $paket->satker : null,
            ],
            $taskUids,
        );

        $penyediaCount = $this->syncIndex(
            $client,
            $this->indexName(self::INDEX_PENYEDIA),
            'public_id',
            ['nama', 'bentuk_usaha', 'wilayah_nama'],
            $penyediaQuery,
            static fn (Penyedia $penyedia): array => [
                'public_id' => (string) $penyedia->public_id,
                'nama' => (string) $penyedia->nama,
                'bentuk_usaha' => $penyedia->bentuk_usaha !== null ? (string) $penyedia->bentuk_usaha : null,
                'wilayah_nama' => $penyedia->wilayah?->nama !== null ? (string) $penyedia->wilayah->nama : null,
            ],
            $taskUids,
        );

        $wilayahCount = $this->syncIndex(
            $client,
            $this->indexName(self::INDEX_WILAYAH),
            'kode_bps',
            ['nama', 'kode_bps', 'tipe'],
            $wilayahQuery,
            static fn (Wilayah $wilayah): array => [
                'kode_bps' => (string) $wilayah->kode_bps,
                'nama' => (string) $wilayah->nama,
                'tipe' => (string) $wilayah->tipe,
            ],
            $taskUids,
        );

        if ($wait && $taskUids !== []) {
            $tasks = $client->waitForTasks($taskUids, self::TASK_TIMEOUT_MS, self::TASK_INTERVAL_MS);
            foreach ($tasks as $task) {
                if (($task['status'] ?? null) === 'failed') {
                    $errorMessage = (string) ($task['error']['message'] ?? 'unknown Meilisearch task failure');
                    throw new RuntimeException('Meilisearch indexing task failed: '.$errorMessage);
                }
            }
        }

        return [
            'paket' => $paketCount,
            'penyedia' => $penyediaCount,
            'wilayah' => $wilayahCount,
            'tasks' => count($taskUids),
        ];
    }

    /**
     * Sync only paket and penyedia indexes (fast path after province dataset imports when 91k wilayah rows are already indexed).
     *
     * @return array{paket: int, penyedia: int, tasks: int}
     */
    public function syncPaketAndPenyedia(bool $wait = true): array
    {
        $client = $this->makeClient(self::SYNC_TIMEOUT_SECONDS);
        $taskUids = [];

        $paketQuery = Paket::query()
            ->select([
                'id',
                'public_id',
                'kode_paket',
                'nama',
                'tahun',
                'pagu',
                'status',
                'lokasi_text',
                'satker',
                'wilayah_id',
            ])
            ->with('wilayah:id,nama');

        $penyediaQuery = Penyedia::query()
            ->select([
                'id',
                'public_id',
                'nama',
                'bentuk_usaha',
                'wilayah_id',
            ])
            ->with('wilayah:id,nama');

        $paketCount = $this->syncIndex(
            $client,
            $this->indexName(self::INDEX_PAKET),
            'public_id',
            ['nama', 'kode_paket', 'lokasi_text', 'satker', 'wilayah_nama'],
            $paketQuery,
            static fn (Paket $paket): array => [
                'public_id' => (string) $paket->public_id,
                'kode_paket' => (string) $paket->kode_paket,
                'nama' => (string) $paket->nama,
                'tahun' => (int) $paket->tahun,
                'wilayah_nama' => $paket->wilayah?->nama !== null ? (string) $paket->wilayah->nama : null,
                'pagu' => DomainValueFormatter::formatDecimal($paket->pagu),
                'status' => $paket->status instanceof StatusPaket ? $paket->status->value : (string) $paket->status,
                'lokasi_text' => $paket->lokasi_text !== null ? (string) $paket->lokasi_text : null,
                'satker' => $paket->satker !== null ? (string) $paket->satker : null,
            ],
            $taskUids,
        );

        $penyediaCount = $this->syncIndex(
            $client,
            $this->indexName(self::INDEX_PENYEDIA),
            'public_id',
            ['nama', 'bentuk_usaha', 'wilayah_nama'],
            $penyediaQuery,
            static fn (Penyedia $penyedia): array => [
                'public_id' => (string) $penyedia->public_id,
                'nama' => (string) $penyedia->nama,
                'bentuk_usaha' => $penyedia->bentuk_usaha !== null ? (string) $penyedia->bentuk_usaha : null,
                'wilayah_nama' => $penyedia->wilayah?->nama !== null ? (string) $penyedia->wilayah->nama : null,
            ],
            $taskUids,
        );

        if ($wait && $taskUids !== []) {
            $tasks = $client->waitForTasks($taskUids, self::TASK_TIMEOUT_MS, self::TASK_INTERVAL_MS);
            foreach ($tasks as $task) {
                if (($task['status'] ?? null) === 'failed') {
                    $errorMessage = (string) ($task['error']['message'] ?? 'unknown Meilisearch task failure');
                    throw new RuntimeException('Meilisearch indexing task failed: '.$errorMessage);
                }
            }
        }

        return [
            'paket' => $paketCount,
            'penyedia' => $penyediaCount,
            'tasks' => count($taskUids),
        ];
    }

    /**
     * Ensure index schema exists, clear stale documents, update searchable attributes, and upload chunks of 500.
     *
     * @param  list<string>  $searchableAttributes
     * @param  callable(mixed): array<string, mixed>  $mapper
     * @param  list<int>  $taskUids
     */
    private function syncIndex(
        Client $client,
        string $uid,
        string $primaryKey,
        array $searchableAttributes,
        Builder $query,
        callable $mapper,
        array &$taskUids,
    ): int {
        $this->ensureIndexExists($client, $uid, $primaryKey, $taskUids);

        $index = $client->index($uid);

        $clearTask = $index->deleteAllDocuments();
        if (isset($clearTask['taskUid'])) {
            $taskUids[] = (int) $clearTask['taskUid'];
        }

        $settingsTask = $index->updateSearchableAttributes($searchableAttributes);
        if (isset($settingsTask['taskUid'])) {
            $taskUids[] = (int) $settingsTask['taskUid'];
        }

        $indexedCount = 0;
        $query->chunkById(self::CHUNK_SIZE, static function (Collection $rows) use ($index, $primaryKey, $mapper, &$indexedCount, &$taskUids): void {
            $documents = [];
            foreach ($rows as $row) {
                $documents[] = $mapper($row);
            }

            if ($documents === []) {
                return;
            }

            $task = $index->addDocuments($documents, $primaryKey);
            if (isset($task['taskUid'])) {
                $taskUids[] = (int) $task['taskUid'];
            }
            $indexedCount += count($documents);
        });

        return $indexedCount;
    }

    /**
     * @param  list<int>  $taskUids
     */
    private function ensureIndexExists(Client $client, string $uid, string $primaryKey, array &$taskUids): void
    {
        try {
            $client->getRawIndex($uid);
        } catch (ApiException $e) {
            if ($e->errorCode !== 'index_not_found' && $e->httpStatus !== 404) {
                throw $e;
            }

            $createTask = $client->createIndex($uid, ['primaryKey' => $primaryKey]);
            if (isset($createTask['taskUid'])) {
                $taskUids[] = (int) $createTask['taskUid'];
            }
        }
    }
}
