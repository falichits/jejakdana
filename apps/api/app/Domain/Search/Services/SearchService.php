<?php

declare(strict_types=1);

namespace App\Domain\Search\Services;

use App\Domain\Pipeline\Services\PiiSanitizer;
use App\Domain\Shared\Support\DomainValueFormatter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Meilisearch\Contracts\SearchQuery;
use RuntimeException;
use Throwable;

class SearchService
{
    private const MAX_TOTAL_RESULTS = 8;

    private const SEARCH_TIMEOUT_SECONDS = 2.5;

    private const MIN_TRIGRAM_QUERY_LENGTH = 4;

    private const SIMILARITY_THRESHOLD = 0.3;

    private const WORD_SIMILARITY_THRESHOLD = 0.4;

    /**
     * Soft per-bucket caps summing to MAX_TOTAL_RESULTS before redistributing unused slots.
     *
     * @var array{proyek: int, penyedia: int, wilayah: int}
     */
    private const BUCKET_QUOTAS = [
        'proyek' => 4,
        'penyedia' => 2,
        'wilayah' => 2,
    ];

    public function __construct(
        private readonly MeilisearchIndexService $indexService,
    ) {}

    /**
     * Execute grouped search across proyek, penyedia, and wilayah (capped at 8 items total)
     * with transparent PostgreSQL ILIKE / pg_trgm fallback when Meilisearch fails.
     *
     * @return array{
     *     data: array{
     *         proyek: list<array<string, mixed>>,
     *         penyedia: list<array<string, mixed>>,
     *         wilayah: list<array<string, mixed>>,
     *     },
     *     meta: array{
     *         query: string,
     *         total: int,
     *         engine: string,
     *     },
     * }
     */
    public function search(string $query): array
    {
        $normalizedQuery = trim($query);
        if ($normalizedQuery === '' || preg_match('/[\x00-\x1F\x7F]/', $normalizedQuery) === 1) {
            throw new InvalidArgumentException('Query pencarian tidak valid.');
        }

        try {
            $buckets = $this->searchMeilisearch($normalizedQuery);
            $engine = 'meilisearch';
        } catch (Throwable $e) {
            Log::warning('Meilisearch query failed; falling back to PostgreSQL search.', [
                'exception' => $e::class,
                'error' => PiiSanitizer::sanitizeErrorMessage($e),
            ]);

            $buckets = $this->searchPostgresFallback($normalizedQuery);
            $engine = 'postgres_fallback';
        }

        $distributed = $this->distributeBuckets(
            $buckets['proyek'],
            $buckets['penyedia'],
            $buckets['wilayah'],
        );

        $total = count($distributed['proyek']) + count($distributed['penyedia']) + count($distributed['wilayah']);

        return [
            'data' => $distributed,
            'meta' => [
                'query' => $normalizedQuery,
                'total' => $total,
                'engine' => $engine,
            ],
        ];
    }

    /**
     * @return array{
     *     proyek: list<array<string, mixed>>,
     *     penyedia: list<array<string, mixed>>,
     *     wilayah: list<array<string, mixed>>,
     * }
     */
    private function searchMeilisearch(string $query): array
    {
        $client = $this->indexService->makeClient(self::SEARCH_TIMEOUT_SECONDS);
        $paketUid = $this->indexService->indexName(MeilisearchIndexService::INDEX_PAKET);
        $penyediaUid = $this->indexService->indexName(MeilisearchIndexService::INDEX_PENYEDIA);
        $wilayahUid = $this->indexService->indexName(MeilisearchIndexService::INDEX_WILAYAH);

        $queries = [
            (new SearchQuery)
                ->setIndexUid($paketUid)
                ->setQuery($query)
                ->setLimit(self::MAX_TOTAL_RESULTS),
            (new SearchQuery)
                ->setIndexUid($penyediaUid)
                ->setQuery($query)
                ->setLimit(self::MAX_TOTAL_RESULTS),
            (new SearchQuery)
                ->setIndexUid($wilayahUid)
                ->setQuery($query)
                ->setLimit(self::MAX_TOTAL_RESULTS),
        ];

        $response = $client->multiSearch($queries);
        if (! is_array($response) || ! isset($response['results']) || ! is_array($response['results'])) {
            throw new RuntimeException('Unexpected Meilisearch multi-search response.');
        }

        $hitsByIndex = [];
        foreach ($response['results'] as $entry) {
            if (! is_array($entry) || ! isset($entry['indexUid'])) {
                continue;
            }
            $hitsByIndex[(string) $entry['indexUid']] = is_array($entry['hits'] ?? null) ? $entry['hits'] : [];
        }

        return [
            'proyek' => array_values(array_map(
                fn (array $hit): array => $this->formatProyekItem($hit),
                $hitsByIndex[$paketUid] ?? []
            )),
            'penyedia' => array_values(array_map(
                fn (array $hit): array => $this->formatPenyediaItem($hit),
                $hitsByIndex[$penyediaUid] ?? []
            )),
            'wilayah' => array_values(array_map(
                fn (array $hit): array => $this->formatWilayahItem($hit),
                $hitsByIndex[$wilayahUid] ?? []
            )),
        ];
    }

    /**
     * @return array{
     *     proyek: list<array<string, mixed>>,
     *     penyedia: list<array<string, mixed>>,
     *     wilayah: list<array<string, mixed>>,
     * }
     */
    private function searchPostgresFallback(string $query): array
    {
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query).'%';
        $useTrigram = mb_strlen($query, 'UTF-8') >= self::MIN_TRIGRAM_QUERY_LENGTH;

        $paketRows = $this->runFallbackQuery(
            <<<'SQL'
                SELECT
                    pk.public_id,
                    pk.kode_paket,
                    pk.nama,
                    pk.tahun,
                    w.nama AS wilayah_nama,
                    pk.pagu,
                    pk.status
                FROM paket pk
                LEFT JOIN wilayah w ON w.id = pk.wilayah_id
            SQL,
            ['pk.nama', 'pk.kode_paket', "COALESCE(pk.lokasi_text, '')", "COALESCE(pk.satker, '')", "COALESCE(w.nama, '')"],
            ['pk.nama', 'pk.kode_paket', "COALESCE(pk.lokasi_text, '')", "COALESCE(pk.satker, '')", "COALESCE(w.nama, '')"],
            'pk.pagu DESC NULLS LAST, pk.terakhir_dilihat DESC, pk.id DESC',
            $query,
            $like,
            $useTrigram,
        );

        $penyediaRows = $this->runFallbackQuery(
            <<<'SQL'
                SELECT
                    p.public_id,
                    p.nama,
                    p.bentuk_usaha,
                    w.nama AS wilayah_nama
                FROM penyedia p
                LEFT JOIN wilayah w ON w.id = p.wilayah_id
            SQL,
            ['p.nama', "COALESCE(p.bentuk_usaha, '')", "COALESCE(w.nama, '')"],
            ['p.nama', "COALESCE(w.nama, '')"],
            'p.nama ASC, p.id ASC',
            $query,
            $like,
            $useTrigram,
        );

        $wilayahRows = $this->runFallbackQuery(
            <<<'SQL'
                SELECT
                    w.kode_bps,
                    w.nama,
                    w.tipe
                FROM wilayah w
            SQL,
            ['w.nama', 'w.kode_bps', 'w.tipe'],
            ['w.nama'],
            'w.kode_bps ASC',
            $query,
            $like,
            $useTrigram,
        );

        return [
            'proyek' => array_map(fn (object $row): array => $this->formatProyekItem((array) $row), $paketRows),
            'penyedia' => array_map(fn (object $row): array => $this->formatPenyediaItem((array) $row), $penyediaRows),
            'wilayah' => array_map(fn (object $row): array => $this->formatWilayahItem((array) $row), $wilayahRows),
        ];
    }

    /**
     * Execute a parameterized PostgreSQL ILIKE + optional pg_trgm similarity query.
     *
     * @param  non-empty-list<string>  $ilikeExpressions
     * @param  non-empty-list<string>  $trigramExpressions
     * @return list<object>
     */
    private function runFallbackQuery(
        string $selectFromSql,
        array $ilikeExpressions,
        array $trigramExpressions,
        string $tieBreakerOrderSql,
        string $query,
        string $like,
        bool $useTrigram,
    ): array {
        $bindings = [];
        $ilikeParts = [];

        foreach ($ilikeExpressions as $expr) {
            $ilikeParts[] = "{$expr} ILIKE ? ESCAPE '!'";
            $bindings[] = $like;
        }

        $whereParts = $ilikeParts;
        if ($useTrigram) {
            foreach ($trigramExpressions as $expr) {
                $whereParts[] = "similarity({$expr}, ?) >= ?";
                $bindings[] = $query;
                $bindings[] = self::SIMILARITY_THRESHOLD;

                $whereParts[] = "word_similarity(?, {$expr}) >= ?";
                $bindings[] = $query;
                $bindings[] = self::WORD_SIMILARITY_THRESHOLD;
            }
        }

        foreach ($ilikeExpressions as $_expr) {
            $bindings[] = $like;
        }

        $scoreTerms = [];
        foreach ($trigramExpressions as $expr) {
            $scoreTerms[] = "similarity({$expr}, ?)";
            $bindings[] = $query;

            $scoreTerms[] = "word_similarity(?, {$expr})";
            $bindings[] = $query;
        }

        $bindings[] = self::MAX_TOTAL_RESULTS;

        $whereSql = implode(' OR ', $whereParts);
        $ilikeBoostSql = implode(' OR ', $ilikeParts);
        $greatestSql = count($scoreTerms) > 1
            ? 'GREATEST('.implode(', ', $scoreTerms).')'
            : $scoreTerms[0];

        return DB::select(
            <<<SQL
                {$selectFromSql}
                WHERE ({$whereSql})
                ORDER BY
                    CASE WHEN ({$ilikeBoostSql}) THEN 1 ELSE 0 END DESC,
                    {$greatestSql} DESC,
                    {$tieBreakerOrderSql}
                LIMIT ?
            SQL,
            $bindings,
        );
    }

    /**
     * Allocate up to 4 proyek, 2 penyedia, and 2 wilayah, then redistribute unused slots up to 8 total.
     *
     * @param  list<array<string, mixed>>  $proyek
     * @param  list<array<string, mixed>>  $penyedia
     * @param  list<array<string, mixed>>  $wilayah
     * @return array{
     *     proyek: list<array<string, mixed>>,
     *     penyedia: list<array<string, mixed>>,
     *     wilayah: list<array<string, mixed>>,
     * }
     */
    private function distributeBuckets(array $proyek, array $penyedia, array $wilayah): array
    {
        $candidates = [
            'proyek' => array_slice($proyek, 0, self::MAX_TOTAL_RESULTS),
            'penyedia' => array_slice($penyedia, 0, self::MAX_TOTAL_RESULTS),
            'wilayah' => array_slice($wilayah, 0, self::MAX_TOTAL_RESULTS),
        ];

        $selected = [];
        $leftovers = [];

        foreach (self::BUCKET_QUOTAS as $bucket => $quota) {
            $selected[$bucket] = array_slice($candidates[$bucket], 0, $quota);
            $leftovers[$bucket] = array_slice($candidates[$bucket], $quota);
        }

        $total = count($selected['proyek']) + count($selected['penyedia']) + count($selected['wilayah']);
        $remaining = self::MAX_TOTAL_RESULTS - $total;

        if ($remaining > 0) {
            foreach (array_keys(self::BUCKET_QUOTAS) as $bucket) {
                if ($remaining <= 0) {
                    break;
                }
                if ($leftovers[$bucket] === []) {
                    continue;
                }

                $extra = array_slice($leftovers[$bucket], 0, $remaining);
                $selected[$bucket] = array_merge($selected[$bucket], $extra);
                $remaining -= count($extra);
            }
        }

        return [
            'proyek' => $selected['proyek'],
            'penyedia' => $selected['penyedia'],
            'wilayah' => $selected['wilayah'],
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function formatProyekItem(array $item): array
    {
        $wilayahNama = $item['wilayah_nama'] ?? null;

        return [
            'public_id' => (string) ($item['public_id'] ?? ''),
            'kode_paket' => (string) ($item['kode_paket'] ?? ''),
            'nama' => (string) ($item['nama'] ?? ''),
            'tahun' => (int) ($item['tahun'] ?? 0),
            'wilayah_nama' => is_string($wilayahNama) && $wilayahNama !== '' ? $wilayahNama : null,
            'pagu' => DomainValueFormatter::formatDecimal($item['pagu'] ?? null),
            'status' => (string) ($item['status'] ?? ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function formatPenyediaItem(array $item): array
    {
        $bentukUsaha = $item['bentuk_usaha'] ?? null;
        $wilayahNama = $item['wilayah_nama'] ?? null;

        return [
            'public_id' => (string) ($item['public_id'] ?? ''),
            'nama' => (string) ($item['nama'] ?? ''),
            'bentuk_usaha' => is_string($bentukUsaha) && $bentukUsaha !== '' ? $bentukUsaha : null,
            'wilayah_nama' => is_string($wilayahNama) && $wilayahNama !== '' ? $wilayahNama : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function formatWilayahItem(array $item): array
    {
        return [
            'kode_bps' => (string) ($item['kode_bps'] ?? ''),
            'nama' => (string) ($item['nama'] ?? ''),
            'tipe' => (string) ($item['tipe'] ?? ''),
        ];
    }
}
