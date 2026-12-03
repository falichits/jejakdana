<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Services\PaketQueryService;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PaketIndexRequest;
use App\Http\Resources\V1\DokumenResource;
use App\Http\Resources\V1\PaketDetailResource;
use App\Http\Resources\V1\PaketListResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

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
        $paginator = $this->paketQueryService->paginate(
            $request->filters(),
            $request->sort(),
            $request->page(),
            $request->perPage(),
        );

        /** @var Collection<int, Paket> $collection */
        $collection = $paginator->getCollection();
        $latestTimestamp = $collection->max('terakhir_dilihat');

        return ApiResponse::success(
            PaketListResource::collection($collection)->resolve($request),
            [
                'pagination' => [
                    'page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                ],
                'filters_applied' => $request->filtersApplied(),
            ],
            ApiResponse::provenance(
                ProvenanceLabel::Sistem,
                null,
                $latestTimestamp,
                '/metodologi#pengadaan',
            ),
        );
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

        $response = ApiResponse::success(
            $data,
            [],
            ApiResponse::provenance(
                $paket->provenance_label,
                $paket->sumber_url !== '' ? $paket->sumber_url : null,
                $paket->terakhir_dilihat,
                '/metodologi#pengadaan',
            ),
        );

        // Keep trailing .0 on float percentages (e.g. 68.0) while preserving {} for empty meta object.
        $envelope = $response->getData();
        $envelope->data = $data;
        $response->setEncodingOptions($response->getEncodingOptions() | JSON_PRESERVE_ZERO_FRACTION);
        $response->setData($envelope);

        return $response;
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
