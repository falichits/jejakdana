<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Pengadaan\Services\PaketQueryService;
use App\Domain\Penyedia\Services\PenyediaQueryService;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use App\Domain\Shared\Support\CacheVersion;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\PenyediaDetailResource;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

class PenyediaController extends Controller
{
    public function __construct(
        private readonly PenyediaQueryService $penyediaQueryService,
    ) {}

    /**
     * Show a neutral provider portfolio summary, paginated won packages, and verified official responses.
     */
    public function show(Request $request, string $public_id): JsonResponse
    {
        [$page, $perPage] = $this->validatedPagination($request);

        if (! PaketQueryService::isValidUuid($public_id)) {
            return ApiResponse::error('Penyedia tidak ditemukan.', 404, 'PENYEDIA_NOT_FOUND');
        }

        $cacheKey = CacheVersion::key(
            'penyedia',
            sprintf('show:%s:%d:%d', strtolower($public_id), $page, $perPage)
        );
        $payload = Cache::get($cacheKey);

        if (! is_array($payload)) {
            $result = $this->penyediaQueryService->findDetailByPublicId($public_id, $page, $perPage);
            if ($result === null) {
                return ApiResponse::error('Penyedia tidak ditemukan.', 404, 'PENYEDIA_NOT_FOUND');
            }

            /** @var LengthAwarePaginator $paginator */
            $paginator = $result['paket_paginator'];

            $payload = [
                'data' => (new PenyediaDetailResource($result))->resolve($request),
                'meta' => [
                    'pagination' => [
                        'page' => $paginator->currentPage(),
                        'per_page' => $paginator->perPage(),
                        'total' => $paginator->total(),
                        'last_page' => $paginator->lastPage(),
                    ],
                ],
                'provenance' => ApiResponse::provenance(
                    ProvenanceLabel::Sistem,
                    null,
                    $result['latest_diambil_pada'],
                    '/metodologi#penyedia',
                ),
            ];

            Cache::put($cacheKey, $payload, now()->addMinutes(10));
        }

        $response = ApiResponse::success(
            $payload['data'],
            $payload['meta'],
            $payload['provenance'],
        );

        $envelope = $response->getData();
        $envelope->data = $payload['data'];
        $response->setEncodingOptions($response->getEncodingOptions() | JSON_PRESERVE_ZERO_FRACTION);
        $response->setData($envelope);

        return $response;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function validatedPagination(Request $request): array
    {
        $validator = Validator::make(
            [
                'page' => $request->query('page'),
                'per_page' => $request->query('per_page'),
            ],
            [
                'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
                'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            ],
        );

        if ($validator->fails()) {
            throw ApiResponse::validationErrorException($validator->errors()->toArray());
        }

        $validated = $validator->validated();

        return [
            isset($validated['page']) ? (int) $validated['page'] : 1,
            isset($validated['per_page']) ? (int) $validated['per_page'] : 10,
        ];
    }
}
