<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Anggaran\Services\AnggaranQueryService;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use App\Domain\Shared\Support\CacheVersion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PenerimaManfaatIndexRequest;
use App\Http\Resources\V1\PenerimaManfaatResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class PenerimaManfaatController extends Controller
{
    public function __construct(
        private readonly AnggaranQueryService $anggaranQueryService,
    ) {}

    /**
     * List Lapis 6-7 beneficiary allocations (hibah and bansos only) with recursive region filtering.
     */
    public function index(PenerimaManfaatIndexRequest $request): JsonResponse
    {
        $filters = $request->filters();
        $page = $request->page();
        $perPage = $request->perPage();

        $cacheKey = CacheVersion::key(
            'wilayah',
            'penerima:'.sha1((string) json_encode([$filters, $page, $perPage]))
        );

        $payload = Cache::remember(
            $cacheKey,
            now()->addMinutes(10),
            function () use ($filters, $page, $perPage, $request): array {
                $result = $this->anggaranQueryService->paginatePenerimaManfaat($filters, $page, $perPage);

                $paginator = $result['paginator'];
                $filtersApplied = $request->filtersApplied();

                return [
                    'data' => PenerimaManfaatResource::collection($paginator->getCollection())->resolve($request),
                    'meta' => [
                        'pagination' => [
                            'page' => $paginator->currentPage(),
                            'per_page' => $paginator->perPage(),
                            'total' => $paginator->total(),
                            'last_page' => $paginator->lastPage(),
                        ],
                        'ringkasan' => $result['ringkasan'],
                        'filters_applied' => $filtersApplied === [] ? (object) [] : $filtersApplied,
                    ],
                    'provenance' => ApiResponse::provenance(
                        ProvenanceLabel::Sistem,
                        null,
                        $result['latest_diambil_pada'],
                        '/metodologi#penerima-manfaat',
                    ),
                ];
            }
        );

        return ApiResponse::success($payload['data'], $payload['meta'], $payload['provenance']);
    }
}
