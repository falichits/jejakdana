<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Anggaran\Services\AnggaranQueryService;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AnggaranIndexRequest;
use App\Http\Resources\V1\AnggaranKegiatanResource;
use Illuminate\Http\JsonResponse;

class AnggaranController extends Controller
{
    public function __construct(
        private readonly AnggaranQueryService $anggaranQueryService,
    ) {}

    /**
     * List non-project operational spending (operasional, gaji, perjalanan) isolated from proyek/hibah/bansos.
     */
    public function index(AnggaranIndexRequest $request): JsonResponse
    {
        $result = $this->anggaranQueryService->paginateAnggaran(
            $request->filters(),
            $request->page(),
            $request->perPage(),
        );

        $paginator = $result['paginator'];
        $filtersApplied = $request->filtersApplied();

        return ApiResponse::success(
            AnggaranKegiatanResource::collection($paginator->getCollection())->resolve($request),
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
                '/metodologi#anggaran',
            ),
        );
    }
}
