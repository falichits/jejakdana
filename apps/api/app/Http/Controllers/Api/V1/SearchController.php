<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Search\Services\SearchService;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SearchRequest;
use Illuminate\Http\JsonResponse;

class SearchController extends Controller
{
    public function __construct(
        private readonly SearchService $searchService,
    ) {}

    /**
     * Execute grouped search across proyek, penyedia, and wilayah with seamless Postgres fallback.
     */
    public function __invoke(SearchRequest $request): JsonResponse
    {
        $result = $this->searchService->search($request->searchQuery());

        return ApiResponse::success(
            $result['data'],
            $result['meta'],
            ApiResponse::provenance(
                ProvenanceLabel::Sistem,
                null,
                null,
                '/metodologi#pencarian',
            ),
        );
    }
}
