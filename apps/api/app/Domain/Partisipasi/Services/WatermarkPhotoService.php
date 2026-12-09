<?php

declare(strict_types=1);

namespace App\Domain\Partisipasi\Services;

use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

class WatermarkPhotoService
{
    public const MAX_BYTES = 5_242_880; // 5 MB

    /** @var array<string, string> */
    private const ALLOWED_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * Validate magic bytes, strip EXIF via GD re-encode, stamp server-side watermark, and store to minio_reports.
     *
     * @return array{object_key: string, sha256: string, mime_type: string, size_bytes: int, watermarked: bool}
     */
    public function processAndStore(UploadedFile $file, string $paketPublicId): array
    {
        $realPath = $file->getRealPath();
        if ($realPath === false || ! is_file($realPath)) {
            throw new InvalidArgumentException('Berkas foto tidak valid.');
        }

        $rawBytes = file_get_contents($realPath);
        if (! is_string($rawBytes) || $rawBytes === '') {
            throw new InvalidArgumentException('Berkas foto kosong.');
        }

        if (strlen($rawBytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Ukuran foto melebihi batas maksimum 5 MB.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string) $finfo->buffer($rawBytes);
        if (! array_key_exists($detectedMime, self::ALLOWED_MIMES)) {
            throw new InvalidArgumentException('Format foto harus JPEG, PNG, atau WebP yang valid.');
        }

        $rawHash = hash('sha256', $rawBytes);
        $ext = self::ALLOWED_MIMES[$detectedMime];
        $watermarkedBytes = $this->applyWatermark($rawBytes, $detectedMime, $rawHash);
        $finalMime = $watermarkedBytes !== null ? 'image/jpeg' : $detectedMime;
        $finalExt = $watermarkedBytes !== null ? 'jpg' : $ext;
        $payload = $watermarkedBytes ?? $rawBytes;

        $objectKey = sprintf('laporan/%s/%s/%s.%s', $paketPublicId, now()->format('Y/m/d'), $rawHash, $finalExt);
        $stored = Storage::disk('minio_reports')->put($objectKey, $payload);
        if (! $stored) {
            throw new RuntimeException('Gagal menyimpan foto laporan ke penyimpanan objek.');
        }

        return [
            'object_key' => $objectKey,
            'sha256' => $rawHash,
            'mime_type' => $finalMime,
            'size_bytes' => strlen($payload),
            'watermarked' => $watermarkedBytes !== null,
        ];
    }

    private function applyWatermark(string $rawBytes, string $mime, string $sha256): ?string
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }

        $img = @imagecreatefromstring($rawBytes);
        if ($img === false) {
            throw new InvalidArgumentException("Data gambar {$mime} korup atau tidak dapat diproses.");
        }

        $width = imagesx($img);
        $height = imagesy($img);
        $barHeight = max(24, min(42, (int) round($height * 0.08)));

        $bg = imagecolorallocatealpha($img, 15, 23, 42, 40);
        $fg = imagecolorallocate($img, 248, 250, 252);
        if ($bg !== false) {
            imagefilledrectangle($img, 0, $height - $barHeight, $width, $height, $bg);
        }

        $stamp = sprintf(
            'JejakDana | Laporan Warga | %s UTC | %s',
            now('UTC')->format('Y-m-d H:i'),
            substr($sha256, 0, 12),
        );
        if ($fg !== false) {
            imagestring($img, 3, 8, max(4, $height - $barHeight + 6), $stamp, $fg);
        }

        ob_start();
        imagejpeg($img, null, 85);
        $encoded = ob_get_clean();
        imagedestroy($img);

        return is_string($encoded) && $encoded !== '' ? $encoded : null;
    }
}
