<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Services\PaketQueryService;
use App\Domain\Pengadaan\Services\RabMatcherService;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use App\Domain\Shared\Support\CacheVersion;
use App\Domain\Shared\Support\DomainValueFormatter;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PaketIndexRequest;
use App\Http\Resources\V1\DokumenResource;
use App\Http\Resources\V1\PaketDetailResource;
use App\Http\Resources\V1\PaketListResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class PaketController extends Controller
{
    public function __construct(
        private readonly PaketQueryService $paketQueryService,
    ) {}

    /**
     * List procurement packages with recursive wilayah filtering, 5 URL filter pills, and pagination.
     */
    public function index(PaketIndexRequest $request): JsonResponse
    {
        $filters = $request->filters();
        $sort = $request->sort();
        $page = $request->page();
        $perPage = $request->perPage();

        $cacheKey = CacheVersion::key(
            'paket',
            'index:'.sha1((string) json_encode([$filters, $sort, $page, $perPage]))
        );

        $payload = Cache::remember(
            $cacheKey,
            now()->addMinutes(10),
            function () use ($filters, $sort, $page, $perPage, $request): array {
                $paginator = $this->paketQueryService->paginate($filters, $sort, $page, $perPage);
                $prioritasTotal = $this->paketQueryService->countPrioritasTemuan($filters);

                /** @var Collection<int, Paket> $collection */
                $collection = $paginator->getCollection();
                $latestTimestamp = $collection->max('terakhir_dilihat');

                return [
                    'data' => PaketListResource::collection($collection)->resolve($request),
                    'meta' => [
                        'pagination' => [
                            'page' => $paginator->currentPage(),
                            'per_page' => $paginator->perPage(),
                            'total' => $paginator->total(),
                            'last_page' => $paginator->lastPage(),
                        ],
                        'ringkasan' => [
                            'temuan_prioritas' => $prioritasTotal,
                        ],
                        'filters_applied' => $request->filtersApplied(),
                    ],
                    'provenance' => ApiResponse::provenance(
                        ProvenanceLabel::Sistem,
                        null,
                        $latestTimestamp,
                        '/metodologi#pengadaan',
                    ),
                ];
            }
        );

        return ApiResponse::success($payload['data'], $payload['meta'], $payload['provenance']);
    }

    /**
     * Show LPSE-style procurement dossier with 4 separated financial blocks and zero raw PII.
     */
    public function show(Request $request, string $public_id): JsonResponse
    {
        $paket = $this->paketQueryService->findDetailByPublicId($public_id);
        if ($paket === null) {
            return ApiResponse::error('Paket pengadaan tidak ditemukan.', 404, 'PAKET_NOT_FOUND');
        }

        $data = (new PaketDetailResource($paket))->resolve($request);

        return ApiResponse::success(
            $data,
            [],
            ApiResponse::provenance(
                $paket->provenance_label,
                $paket->sumber_url !== '' ? $paket->sumber_url : null,
                $paket->terakhir_dilihat,
                '/metodologi#pengadaan',
            ),
            encodingOptions: JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    /**
     * Return RAB items compared with matching same-area SHBJ references.
     */
    public function anggaran(Request $request, string $public_id, RabMatcherService $rabMatcherService): JsonResponse
    {
        if (! DomainValueFormatter::isValidUuid($public_id)) {
            return ApiResponse::error('Paket pengadaan tidak ditemukan.', 404, 'PAKET_NOT_FOUND');
        }

        $paket = Paket::query()->where('public_id', strtolower($public_id))->first();
        if ($paket === null) {
            return ApiResponse::error('Paket pengadaan tidak ditemukan.', 404, 'PAKET_NOT_FOUND');
        }

        $result = $rabMatcherService->getPackageComparison((int) $paket->id);

        return ApiResponse::success(
            $result['items'],
            [
                'paket' => [
                    'public_id' => (string) $paket->public_id,
                    'kode_paket' => (string) $paket->kode_paket,
                ],
                'total' => count($result['items']),
                'matched_count' => $result['matched_count'],
                'unmatched_count' => $result['unmatched_count'],
                'methodology' => [
                    'matching' => 'kode exact atau trigram >= 0.55; wilayah, tahun, dan satuan harus sama (SHBJ daerah / e-Katalog)',
                    'tolerance_pct' => 15,
                    'interpretation' => 'Selisih adalah sinyal pembanding, bukan kesimpulan pelanggaran atau kerugian keuangan negara.',
                ],
            ],
            ApiResponse::provenance(ProvenanceLabel::Sistem, null, now(), '/metodologi#perbandingan-rab'),
            encodingOptions: JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    /**
     * List package documents and append explicit PPID-requestable placeholders for missing kontrak or rab.
     */
    public function dokumen(Request $request, string $public_id): JsonResponse
    {
        $result = $this->paketQueryService->findWithDokumenByPublicId($public_id);
        if ($result === null) {
            return ApiResponse::error('Paket pengadaan tidak ditemukan.', 404, 'PAKET_NOT_FOUND');
        }

        /** @var Paket $paket */
        $paket = $result['paket'];
        $items = DokumenResource::collection($result['items'])->resolve($request);

        return ApiResponse::success(
            $items,
            [
                'paket' => [
                    'public_id' => (string) $paket->public_id,
                    'kode_paket' => (string) $paket->kode_paket,
                    'nama' => (string) $paket->nama,
                ],
                'total' => count($items),
                'tersedia_count' => $result['tersedia_count'],
                'perlu_ppid_count' => $result['perlu_ppid_count'],
            ],
            ApiResponse::provenance(
                $paket->provenance_label,
                $paket->sumber_url !== '' ? $paket->sumber_url : null,
                $result['latest_diambil_pada'],
                '/metodologi#dokumen',
            ),
        );
    }
}
