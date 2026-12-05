<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Shared\Support\ApiResponse;
use App\Domain\Wilayah\Services\CoverageQueryService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CoverageController extends Controller
{
    public function __construct(
        private readonly CoverageQueryService $coverageQueryService,
    ) {}

    public function forWilayah(Request $request, string $kode_bps): JsonResponse
    {
        if (! preg_match('/^[0-9]{1,10}$/', $kode_bps)) {
            return ApiResponse::error('Wilayah tidak ditemukan.', 404, 'WILAYAH_NOT_FOUND');
        }

        // `replace()` only rewrites the request bag, not the query bag, so the
        // parent segment is injected into both to keep validation and lookup in sync.
        $request->query->set('parent', $kode_bps);
        $request->merge(['parent' => $kode_bps]);

        return $this->index($request);
    }

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'parent' => ['nullable', 'regex:/^[0-9]{1,10}$/'],
            'tahun' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        if ($validator->fails()) {
            throw ApiResponse::validationErrorException($validator->errors()->toArray(), 'Parameter cakupan data tidak valid.');
        }

        $validated = $validator->validated();
        $parent = (string) ($validated['parent'] ?? '00');
        $tahun = (int) ($validated['tahun'] ?? date('Y'));
        $payload = $this->coverageQueryService->index($parent, $tahun);

        if ($payload === null) {
            return ApiResponse::error('Wilayah induk tidak ditemukan.', 404, 'WILAYAH_NOT_FOUND');
        }

        return ApiResponse::success($payload['data'], $payload['meta'], $payload['provenance']);
    }
}
