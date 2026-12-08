<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Pipeline\Models\Snapshot;
use App\Domain\Pipeline\Services\ArchiveStorageService;
use App\Domain\Shared\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class ArsipController extends Controller
{
    public function show(string $snapshotId, ArchiveStorageService $archiveStorage): Response|JsonResponse
    {
        if (! ctype_digit($snapshotId)) {
            return ApiResponse::error('Arsip snapshot tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $snapshot = Snapshot::query()->find((int) $snapshotId);
        if ($snapshot === null) {
            return ApiResponse::error('Arsip snapshot tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $raw = $archiveStorage->read((string) $snapshot->raw_archive_key);
        if ($raw === null) {
            return ApiResponse::error('Payload arsip tidak tersedia di penyimpanan.', 404, 'NOT_FOUND');
        }

        $contentType = str_ends_with(strtolower((string) $snapshot->raw_archive_key), '.json')
            ? 'application/json; charset=UTF-8'
            : 'text/html; charset=UTF-8';

        return response($raw, 200, [
            'Content-Type' => $contentType,
            'Content-Security-Policy' => 'sandbox',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Archive-Sha256' => (string) $snapshot->hash_konten,
        ]);
    }
}
