<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Services;

use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

class ArchiveStorageService
{
    /**
     * Archive raw payload bytes to MinIO (minio_archives disk) under a deterministic SHA-256 key.
     *
     * @return array{object_key: string, hash_sha256: string, size_bytes: int}
     */
    public function store(string $sourceKode, string $ext, string $rawContent): array
    {
        $cleanSource = trim($sourceKode);
        if ($cleanSource === '' || preg_match('/^[a-zA-Z0-9_-]+$/', $cleanSource) !== 1) {
            throw new InvalidArgumentException("Invalid source code [{$sourceKode}] for archive storage.");
        }

        $cleanExt = ltrim(strtolower(trim($ext)), '.');
        if ($cleanExt === '' || preg_match('/^[a-z0-9]+$/', $cleanExt) !== 1) {
            throw new InvalidArgumentException("Invalid file extension [{$ext}] for archive storage.");
        }

        $hash = hash('sha256', $rawContent);
        $sizeBytes = strlen($rawContent);
        $objectKey = sprintf('%s/%s/%s.%s', $cleanSource, now()->format('Y/m/d'), $hash, $cleanExt);

        $stored = Storage::disk('minio_archives')->put($objectKey, $rawContent);
        if (! $stored) {
            throw new RuntimeException("Failed to write raw archive payload to minio_archives at [{$objectKey}].");
        }

        return [
            'object_key' => $objectKey,
            'hash_sha256' => $hash,
            'size_bytes' => $sizeBytes,
        ];
    }

    public function read(string $objectKey): ?string
    {
        $cleanKey = trim($objectKey);
        if ($cleanKey === '' || str_contains($cleanKey, '..') || str_starts_with($cleanKey, '/')) {
            return null;
        }

        $disk = Storage::disk('minio_archives');
        if (! $disk->exists($cleanKey)) {
            return null;
        }

        $content = $disk->get($cleanKey);

        return is_string($content) ? $content : null;
    }
}
