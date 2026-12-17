<?php

declare(strict_types=1);

namespace App\Domain\Search\Services;

use App\Domain\Pipeline\Services\PiiSanitizer;
use App\Domain\Shared\Support\DomainValueFormatter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Meilisearch\Contracts\SearchQuery;
use RuntimeException;
use Throwable;

class SearchService
{
    private const MAX_TOTAL_RESULTS = 8;

    private const SEARCH_TIMEOUT_SECONDS = 0.9;

    private const MIN_TRIGRAM_QUERY_LENGTH = 4;

    private const MEILI_CIRCUIT_CACHE_KEY = 'search:meilisearch_unavailable';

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

        $skipMeili = false;
        if (! app()->runningUnitTests()) {
            try {
                $skipMeili = (bool) Cache::get(self::MEILI_CIRCUIT_CACHE_KEY, false);
            } catch (Throwable) {
                $skipMeili = false;
            }
        }

        if ($skipMeili) {
            $buckets = $this->searchPostgresFallback($normalizedQuery);
            $engine = 'postgres_fallback';
        } else {
            try {
                $buckets = $this->searchMeilisearch($normalizedQuery);
                $engine = 'meilisearch';
            } catch (Throwable $e) {
                Log::warning('Meilisearch query failed; falling back to PostgreSQL search.', [
                    'exception' => $e::class,
                    'error' => PiiSanitizer::sanitizeErrorMessage($e),
                ]);

                if (! app()->runningUnitTests()) {
                    try {
                        Cache::put(self::MEILI_CIRCUIT_CACHE_KEY, true, now()->addSeconds(30));
                    } catch (Throwable) {
                        // ignore cache store errors
                    }
                }

                $buckets = $this->searchPostgresFallback($normalizedQuery);
                $engine = 'postgres_fallback';
            }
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
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query);
        $like = '%'.$escaped.'%';
        $prefixLike = $escaped.'%';
        $useTrigram = mb_strlen($query, 'UTF-8') >= self::MIN_TRIGRAM_QUERY_LENGTH;

        $wilayahRows = $this->searchWilayahPostgres($query, $like, $prefixLike, $useTrigram);
        $penyediaRows = $this->searchPenyediaPostgres($query, $like, $prefixLike, $useTrigram);
        $paketRows = $this->searchPaketPostgres($query, $like, $prefixLike, $wilayahRows, $useTrigram);

        return [
            'proyek' => array_map(fn (object $row): array => $this->formatProyekItem((array) $row), $paketRows),
            'penyedia' => array_map(fn (object $row): array => $this->formatPenyediaItem((array) $row), $penyediaRows),
            'wilayah' => array_map(fn (object $row): array => $this->formatWilayahItem((array) $row), $wilayahRows),
        ];
    }

    /**
     * Search wilayah via trigram-indexed ILIKE first, falling back to pg_trgm typo operators if sparse.
     *
     * @return list<object>
     */
    private function searchWilayahPostgres(string $query, string $like, string $prefixLike, bool $useTrigram): array
    {
        $limit = self::MAX_TOTAL_RESULTS;

        $rows = DB::select(
            <<<'SQL'
                SELECT
                    w.kode_bps,
                    w.nama,
                    w.tipe
                FROM wilayah w
                WHERE w.nama ILIKE ? ESCAPE '!' OR w.kode_bps = ?
                ORDER BY
                    CASE
                        WHEN LOWER(w.nama) = LOWER(?) THEN 0
                        WHEN w.nama ILIKE ? ESCAPE '!' THEN 1
                        ELSE 2
                    END ASC,
                    LENGTH(w.kode_bps) ASC,
                    w.kode_bps ASC
                LIMIT ?
            SQL,
            [$like, $query, $query, $prefixLike, $limit],
        );

        if (! $useTrigram || count($rows) >= $limit) {
            return $rows;
        }

        $seenCodes = array_values(array_unique(array_map(
            static fn (object $row): string => (string) ($row->kode_bps ?? ''),
            $rows,
        )));

        $fuzzyRows = DB::transaction(function () use ($query, $seenCodes, $limit, $rows): array {
            DB::statement("SELECT set_config('pg_trgm.similarity_threshold', ?, true)", [(string) self::SIMILARITY_THRESHOLD]);
            DB::statement("SELECT set_config('pg_trgm.word_similarity_threshold', ?, true)", [(string) self::WORD_SIMILARITY_THRESHOLD]);

            $excludeSql = '';
            $bindings = [$query, $query];
            if ($seenCodes !== []) {
                $placeholders = implode(', ', array_fill(0, count($seenCodes), '?'));
                $excludeSql = "AND w.kode_bps NOT IN ({$placeholders})";
                $bindings = array_merge($bindings, $seenCodes);
            }

            $bindings[] = $query;
            $bindings[] = $query;
            $bindings[] = $limit - count($rows);

            return DB::select(
                <<<SQL
                    SELECT
                        w.kode_bps,
                        w.nama,
                        w.tipe
                    FROM wilayah w
                    WHERE (w.nama % ? OR w.nama %> ?)
                    {$excludeSql}
                    ORDER BY
                        GREATEST(similarity(w.nama, ?), word_similarity(?, w.nama)) DESC,
                        LENGTH(w.kode_bps) ASC,
                        w.kode_bps ASC
                    LIMIT ?
                SQL,
                $bindings,
            );
        });

        return array_slice(array_merge($rows, $fuzzyRows), 0, $limit);
    }

    /**
     * Search penyedia via trigram-indexed ILIKE first, then pg_trgm typo operators when needed.
     *
     * @return list<object>
     */
    private function searchPenyediaPostgres(string $query, string $like, string $prefixLike, bool $useTrigram): array
    {
        $limit = self::MAX_TOTAL_RESULTS;

        $rows = DB::select(
            <<<'SQL'
                SELECT
                    p.public_id,
                    p.nama,
                    p.bentuk_usaha,
                    w.nama AS wilayah_nama
                FROM penyedia p
                LEFT JOIN wilayah w ON w.id = p.wilayah_id
                WHERE p.nama ILIKE ? ESCAPE '!'
                ORDER BY
                    CASE WHEN p.nama ILIKE ? ESCAPE '!' THEN 0 ELSE 1 END ASC,
                    p.nama ASC,
                    p.id ASC
                LIMIT ?
            SQL,
            [$like, $prefixLike, $limit],
        );

        if (! $useTrigram || count($rows) >= self::BUCKET_QUOTAS['penyedia']) {
            return $rows;
        }

        $seenIds = array_values(array_unique(array_map(
            static fn (object $row): string => (string) ($row->public_id ?? ''),
            $rows,
        )));

        $fuzzyRows = DB::transaction(function () use ($query, $seenIds, $limit, $rows): array {
            DB::statement("SELECT set_config('pg_trgm.similarity_threshold', ?, true)", [(string) self::SIMILARITY_THRESHOLD]);
            DB::statement("SELECT set_config('pg_trgm.word_similarity_threshold', ?, true)", [(string) self::WORD_SIMILARITY_THRESHOLD]);

            $excludeSql = '';
            $bindings = [$query, $query];
            if ($seenIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($seenIds), '?'));
                $excludeSql = "AND p.public_id NOT IN ({$placeholders})";
                $bindings = array_merge($bindings, $seenIds);
            }

            $bindings[] = $query;
            $bindings[] = $query;
            $bindings[] = $limit - count($rows);

            return DB::select(
                <<<SQL
                    SELECT
                        p.public_id,
                        p.nama,
                        p.bentuk_usaha,
                        w.nama AS wilayah_nama
                    FROM penyedia p
                    LEFT JOIN wilayah w ON w.id = p.wilayah_id
                    WHERE (p.nama % ? OR p.nama %> ?)
                    {$excludeSql}
                    ORDER BY
                        GREATEST(similarity(p.nama, ?), word_similarity(?, p.nama)) DESC,
                        p.nama ASC,
                        p.id ASC
                    LIMIT ?
                SQL,
                $bindings,
            );
        });

        return array_slice(array_merge($rows, $fuzzyRows), 0, $limit);
    }

    /**
     * Search paket using trigram-indexed nama/kode_paket ILIKE, supplemented by matching wilayah and pg_trgm typos.
     *
     * @param  list<object>  $wilayahRows
     * @return list<object>
     */
    private function searchPaketPostgres(
        string $query,
        string $like,
        string $prefixLike,
        array $wilayahRows,
        bool $useTrigram,
    ): array {
        $limit = self::MAX_TOTAL_RESULTS;

        $rows = DB::select(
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
                WHERE pk.nama ILIKE ? ESCAPE '!' OR pk.kode_paket ILIKE ? ESCAPE '!'
                ORDER BY
                    CASE WHEN pk.kode_paket = ? OR pk.nama ILIKE ? ESCAPE '!' THEN 0 ELSE 1 END ASC,
                    pk.pagu DESC NULLS LAST,
                    pk.terakhir_dilihat DESC,
                    pk.id DESC
                LIMIT ?
            SQL,
            [$like, $like, $query, $prefixLike, $limit],
        );

        if (count($rows) >= $limit) {
            return $rows;
        }

        $seenIds = array_values(array_unique(array_map(
            static fn (object $row): string => (string) ($row->public_id ?? ''),
            $rows,
        )));

        // If matching regions exist and direct paket name hits are fewer than 4, include top projects in those regions.
        $wilayahCodes = array_slice(array_values(array_unique(array_filter(array_map(
            static fn (object $row): string => (string) ($row->kode_bps ?? ''),
            $wilayahRows,
        )))), 0, 3);

        if (count($rows) < self::BUCKET_QUOTAS['proyek'] && $wilayahCodes !== []) {
            $wPlaceholders = implode(', ', array_fill(0, count($wilayahCodes), '?'));
            $excludeSql = '';
            $bindings = $wilayahCodes;
            if ($seenIds !== []) {
                $idPlaceholders = implode(', ', array_fill(0, count($seenIds), '?'));
                $excludeSql = "AND pk.public_id NOT IN ({$idPlaceholders})";
                $bindings = array_merge($bindings, $seenIds);
            }
            $bindings[] = $limit - count($rows);

            $regionRows = DB::select(
                <<<SQL
                    SELECT
                        pk.public_id,
                        pk.kode_paket,
                        pk.nama,
                        pk.tahun,
                        w.nama AS wilayah_nama,
                        pk.pagu,
                        pk.status
                    FROM paket pk
                    INNER JOIN wilayah w ON w.id = pk.wilayah_id
                    WHERE w.kode_bps IN ({$wPlaceholders})
                    {$excludeSql}
                    ORDER BY pk.pagu DESC NULLS LAST, pk.terakhir_dilihat DESC, pk.id DESC
                    LIMIT ?
                SQL,
                $bindings,
            );

            $rows = array_merge($rows, $regionRows);
            $seenIds = array_values(array_unique(array_map(
                static fn (object $row): string => (string) ($row->public_id ?? ''),
                $rows,
            )));
        }

        if (! $useTrigram || count($rows) >= self::BUCKET_QUOTAS['proyek']) {
            return array_slice($rows, 0, $limit);
        }

        $fuzzyRows = DB::transaction(function () use ($query, $seenIds, $limit, $rows): array {
            DB::statement("SELECT set_config('pg_trgm.similarity_threshold', ?, true)", [(string) self::SIMILARITY_THRESHOLD]);
            DB::statement("SELECT set_config('pg_trgm.word_similarity_threshold', ?, true)", [(string) self::WORD_SIMILARITY_THRESHOLD]);

            $excludeSql = '';
            $bindings = [$query, $query, $query];
            if ($seenIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($seenIds), '?'));
                $excludeSql = "AND pk.public_id NOT IN ({$placeholders})";
                $bindings = array_merge($bindings, $seenIds);
            }

            $bindings[] = $query;
            $bindings[] = $query;
            $bindings[] = $query;
            $bindings[] = $limit - count($rows);

            return DB::select(
                <<<SQL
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
                    WHERE (pk.nama % ? OR pk.nama %> ? OR pk.kode_paket % ?)
                    {$excludeSql}
                    ORDER BY
                        GREATEST(similarity(pk.nama, ?), word_similarity(?, pk.nama), similarity(pk.kode_paket, ?)) DESC,
                        pk.pagu DESC NULLS LAST,
                        pk.id DESC
                    LIMIT ?
                SQL,
                $bindings,
            );
        });

        return array_slice(array_merge($rows, $fuzzyRows), 0, $limit);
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
