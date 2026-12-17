<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Shared\Support\ApiResponse;
use App\Domain\Shared\Support\CacheVersion;
use App\Domain\Wilayah\Services\WilayahQueryService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\WilayahGeoJsonRequest;
use App\Http\Requests\Api\V1\WilayahIndexRequest;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

class WilayahController extends Controller
{
    public function __construct(
        private readonly WilayahQueryService $wilayahQueryService,
    ) {}

    /**
     * List child administrative regions with choropleth metrics and 6-class breaks.
     */
    public function index(WilayahIndexRequest $request): JsonResponse
    {
        $parentKode = $request->parentKode();
        $tahun = $request->tahun();
        $metric = $request->metric();

        $cacheKey = CacheVersion::key('wilayah', sprintf('index:%s:%d:%s', $parentKode, $tahun, $metric));
        $payload = $this->rememberNonNull(
            $cacheKey,
            now()->addMinutes(15),
            fn (): ?array => $this->wilayahQueryService->listChildren($parentKode, $tahun, $metric),
        );

        if ($payload === null) {
            return ApiResponse::error('Wilayah induk tidak ditemukan.', 404, 'WILAYAH_NOT_FOUND');
        }

        return ApiResponse::success($payload['data'], $payload['meta'], $payload['provenance']);
    }

    /**
     * List map-ready region pins either by hierarchical context (`wilayah`) or by zoom-level & viewport `bbox`.
     */
    public function pins(Request $request): JsonResponse
    {
        $tahun = $this->validatedTahun($request);
        $rawLevel = strtolower(trim((string) $request->query('level', '')));
        $validLevels = ['nasional', 'provinsi', 'kabupaten', 'kecamatan', 'desa'];

        if ($rawLevel !== '' && in_array($rawLevel, $validLevels, true)) {
            $bbox = $this->parseBbox((string) $request->query('bbox', ''));
            $bboxKey = $bbox !== null
                ? sprintf('%.2f,%.2f,%.2f,%.2f', $bbox[0], $bbox[1], $bbox[2], $bbox[3])
                : 'all';
            $cacheKey = CacheVersion::key('wilayah', sprintf('pins-zoom-v2:%d:%s:%s', $tahun, $rawLevel, $bboxKey));

            $payload = $this->rememberNonNull(
                $cacheKey,
                now()->addMinutes(10),
                fn (): array => $this->wilayahQueryService->listPinsByLevel($tahun, $rawLevel, $bbox),
            );

            return ApiResponse::success($payload['data'], $payload['meta'], $payload['provenance']);
        }

        $rawWilayah = trim((string) $request->query('wilayah', '00'));
        $contextKode = WilayahQueryService::isValidKodeBps($rawWilayah) ? $rawWilayah : '00';
        $cacheKey = CacheVersion::key('wilayah', sprintf('pins:%d:%s', $tahun, $contextKode));

        $payload = $this->rememberNonNull(
            $cacheKey,
            now()->addMinutes(15),
            fn (): array => $this->wilayahQueryService->listPins($tahun, $contextKode),
        );

        return ApiResponse::success($payload['data'], $payload['meta'], $payload['provenance']);
    }

    /**
     * Parse and clamp `west,south,east,north` viewport bounding box for spatial pin queries.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    private function parseBbox(string $raw): ?array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $parts = explode(',', $trimmed);
        if (count($parts) !== 4) {
            return null;
        }

        $nums = [];
        foreach ($parts as $part) {
            if (! is_numeric(trim($part))) {
                return null;
            }
            $nums[] = (float) trim($part);
        }

        [$west, $south, $east, $north] = $nums;
        if ($west >= $east || $south >= $north) {
            return null;
        }

        return [
            max(90.0, min(145.0, $west)),
            max(-15.0, min(10.0, $south)),
            max(90.0, min(145.0, $east)),
            max(-15.0, min(10.0, $north)),
        ];
    }

    /**
     * Show region details, ordered root-to-self breadcrumbs, and summary metrics.
     */
    public function show(Request $request, string $kode_bps): JsonResponse
    {
        $tahun = $this->validatedTahun($request);
        if (! WilayahQueryService::isValidKodeBps($kode_bps)) {
            return ApiResponse::error('Wilayah tidak ditemukan.', 404, 'WILAYAH_NOT_FOUND');
        }

        $cacheKey = CacheVersion::key('wilayah', sprintf('show:%s:%d', $kode_bps, $tahun));
        $payload = $this->rememberNonNull(
            $cacheKey,
            now()->addMinutes(15),
            fn (): ?array => $this->wilayahQueryService->show($kode_bps, $tahun),
        );

        if ($payload === null) {
            return ApiResponse::error('Wilayah tidak ditemukan.', 404, 'WILAYAH_NOT_FOUND');
        }

        return ApiResponse::success($payload['data'], $payload['meta'], $payload['provenance']);
    }

    /**
     * Return simplified RFC 7946 GeoJSON boundaries with strong ETag and 304 Not Modified support.
     */
    public function geojson(WilayahGeoJsonRequest $request, string $kode_bps): Response|JsonResponse
    {
        if (! WilayahQueryService::isValidKodeBps($kode_bps)) {
            return ApiResponse::error('Wilayah tidak ditemukan.', 404, 'WILAYAH_NOT_FOUND');
        }

        $zoom = $request->zoom();
        $tahun = $request->tahun();
        $cacheKey = CacheVersion::key('wilayah', sprintf('geojson:%s:%s:%d', $kode_bps, $zoom, $tahun));
        $payload = $this->rememberNonNull(
            $cacheKey,
            now()->addHours(24),
            fn (): ?array => $this->wilayahQueryService->geoJson($kode_bps, $zoom, $tahun),
        );

        if ($payload === null) {
            return ApiResponse::error('Wilayah tidak ditemukan.', 404, 'WILAYAH_NOT_FOUND');
        }

        $response = response($payload['json'], 200, [
            'Content-Type' => 'application/json; charset=utf-8',
        ]);
        $response->setPublic();
        $response->setMaxAge(86400);
        $response->setEtag($payload['etag']);

        if ($response->isNotModified($request)) {
            return $response;
        }

        return $response;
    }

    /**
     * Return spending per administrative layer separated strictly from transfers via v_belanja_unik.
     */
    public function lapisDana(Request $request, string $kode_bps): JsonResponse
    {
        $tahun = $this->validatedTahun($request);
        if (! WilayahQueryService::isValidKodeBps($kode_bps)) {
            return ApiResponse::error('Wilayah tidak ditemukan.', 404, 'WILAYAH_NOT_FOUND');
        }

        $cacheKey = CacheVersion::key('wilayah', sprintf('lapis-dana:%s:%d', $kode_bps, $tahun));
        $payload = $this->rememberNonNull(
            $cacheKey,
            now()->addMinutes(15),
            fn (): ?array => $this->wilayahQueryService->lapisDana($kode_bps, $tahun),
        );

        if ($payload === null) {
            return ApiResponse::error('Wilayah tidak ditemukan.', 404, 'WILAYAH_NOT_FOUND');
        }

        return ApiResponse::success($payload['data'], $payload['meta'], $payload['provenance']);
    }

    private function validatedTahun(Request $request): int
    {
        $validator = Validator::make(
            ['tahun' => $request->query('tahun')],
            ['tahun' => ['nullable', 'integer', 'min:2000', 'max:2100']]
        );

        if ($validator->fails()) {
            throw ApiResponse::validationErrorException($validator->errors()->toArray(), 'Parameter tahun tidak valid.');
        }

        $validated = $validator->validated();

        return isset($validated['tahun']) ? (int) $validated['tahun'] : (int) date('Y');
    }

    /**
     * @param  callable(): ?array<string, mixed>  $resolver
     * @return array<string, mixed>|null
     */
    private function rememberNonNull(string $cacheKey, DateTimeInterface $ttl, callable $resolver): ?array
    {
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $resolved = $resolver();
        if ($resolved !== null) {
            Cache::put($cacheKey, $resolved, $ttl);
        }

        return $resolved;
    }
}
