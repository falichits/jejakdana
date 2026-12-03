<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Anggaran\Services\AnggaranQueryService;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PenerimaManfaatIndexRequest;
use App\Http\Resources\V1\PenerimaManfaatResource;
use Illuminate\Http\JsonResponse;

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
        $result = $this->anggaranQueryService->paginatePenerimaManfaat(
            $request->filters(),
            $request->page(),
            $request->perPage(),
        );

        $paginator = $result['paginator'];
        $filtersApplied = $request->filtersApplied();

        return ApiResponse::success(
            PenerimaManfaatResource::collection($paginator->getCollection())->resolve($request),
            [
                'pagination' => [
                    'page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                ],
                'ringkasan' => $result['ringkasan'],
                'filters_applied' => $filtersApplied === [] ? (object) [] : $filtersApplied,
            ],
            ApiResponse::provenance(
                ProvenanceLabel::Sistem,
                null,
                $result['latest_diambil_pada'],
                '/metodologi#penerima-manfaat',
            ),
        );
    }
}
