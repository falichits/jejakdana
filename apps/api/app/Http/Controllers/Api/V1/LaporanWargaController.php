<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Partisipasi\Models\LaporanWarga;
use App\Domain\Partisipasi\Services\WatermarkPhotoService;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusModerasi;
use App\Domain\Shared\Support\ApiResponse;
use App\Domain\Shared\Support\DomainValueFormatter;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class LaporanWargaController extends Controller
{
    public const UNVERIFIED_LABEL = 'Laporan warga — belum diverifikasi';

    public function index(string $publicId): JsonResponse
    {
        if (! DomainValueFormatter::isValidUuid($publicId)) {
            return ApiResponse::error('Paket tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $paket = Paket::query()->where('public_id', strtolower($publicId))->first(['id', 'public_id', 'kode_paket', 'nama']);
        if ($paket === null) {
            return ApiResponse::error('Paket tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $rows = LaporanWarga::query()
            ->where('paket_id', $paket->id)
            ->whereIn('status_moderasi', [StatusModerasi::Tampil->value, StatusModerasi::Menunggu->value])
            ->orderByDesc('waktu_server')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $items = $rows->map(static fn (LaporanWarga $row): array => [
            'public_id' => (string) $row->public_id,
            'jenis' => (string) $row->jenis,
            'status_lapangan' => $row->status_lapangan,
            'kategori_ketidaksesuaian' => $row->kategori_ketidaksesuaian,
            'catatan' => (string) $row->catatan,
            'lat' => $row->lat !== null ? (float) $row->lat : null,
            'lng' => $row->lng !== null ? (float) $row->lng : null,
            'foto' => is_array($row->foto_json) ? $row->foto_json : [],
            'status_moderasi' => $row->status_moderasi->value,
            'label_verifikasi' => $row->status_moderasi === StatusModerasi::Tampil
                ? 'Laporan warga — telah ditinjau moderasi'
                : self::UNVERIFIED_LABEL,
            'waktu_server' => $row->waktu_server?->toIso8601String(),
        ])->values()->all();

        return ApiResponse::success(
            $items,
            [
                'paket' => [
                    'public_id' => (string) $paket->public_id,
                    'kode_paket' => (string) $paket->kode_paket,
                    'nama' => (string) $paket->nama,
                ],
                'total' => count($items),
                'catatan_verifikasi' => self::UNVERIFIED_LABEL,
            ],
            ApiResponse::provenance(ProvenanceLabel::Warga),
        );
    }

    public function store(
        string $publicId,
        Request $request,
        WatermarkPhotoService $photoService,
        AuditLogger $auditLogger,
    ): JsonResponse {
        if (! DomainValueFormatter::isValidUuid($publicId)) {
            return ApiResponse::error('Paket tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $paket = Paket::query()->where('public_id', strtolower($publicId))->first(['id', 'public_id', 'kode_paket']);
        if ($paket === null) {
            return ApiResponse::error('Paket tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $validated = $request->validate([
            'jenis' => ['required', 'string', 'in:kondisi_lapangan,ketidaksesuaian,pertanyaan'],
            'status_lapangan' => ['nullable', 'string', 'in:belum_dikerjakan,berjalan,selesai,rusak_lagi'],
            'kategori_ketidaksesuaian' => ['nullable', 'string', 'max:25'],
            'catatan' => ['required', 'string', 'min:10', 'max:300'],
            'lat' => ['nullable', 'numeric', 'between:-11,6.5'],
            'lng' => ['nullable', 'numeric', 'between:95,141.5'],
            'foto' => ['nullable', 'array', 'max:3'],
            'foto.*' => ['file', 'max:5120'],
        ]);

        // Collect existing photo SHA-256 hashes for this package to prevent duplicate photo uploads
        $existingHashes = [];
        $existingFotoLists = LaporanWarga::query()->where('paket_id', $paket->id)->pluck('foto_json');
        foreach ($existingFotoLists as $list) {
            if (! is_array($list)) {
                continue;
            }
            foreach ($list as $entry) {
                if (is_array($entry) && isset($entry['sha256'])) {
                    $existingHashes[(string) $entry['sha256']] = true;
                }
            }
        }

        $storedPhotos = [];
        $uploadedFiles = $request->file('foto', []);
        if (! is_array($uploadedFiles)) {
            $uploadedFiles = $uploadedFiles !== null ? [$uploadedFiles] : [];
        }

        try {
            foreach ($uploadedFiles as $file) {
                $rawBytes = file_get_contents((string) $file->getRealPath());
                $candidateHash = is_string($rawBytes) ? hash('sha256', $rawBytes) : null;
                if ($candidateHash !== null && isset($existingHashes[$candidateHash])) {
                    return ApiResponse::error('Foto yang sama sudah pernah dikirim pada paket ini.', 409, 'DUPLICATE_PHOTO');
                }
                $meta = $photoService->processAndStore($file, (string) $paket->public_id);
                $existingHashes[$meta['sha256']] = true;
                $storedPhotos[] = $meta;
            }
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422, 'INVALID_PHOTO');
        }

        $pepper = (string) (config('app.key') ?: 'jejakdana-fingerprint');
        $fingerprint = hash_hmac('sha256', ((string) $request->ip()).'|'.((string) $request->userAgent()), $pepper);
        $now = now('UTC');

        $laporan = LaporanWarga::query()->create([
            'paket_id' => $paket->id,
            'jenis' => $validated['jenis'],
            'status_lapangan' => $validated['status_lapangan'] ?? null,
            'kategori_ketidaksesuaian' => $validated['kategori_ketidaksesuaian'] ?? null,
            'catatan' => trim((string) $validated['catatan']),
            'lat' => isset($validated['lat']) ? (float) $validated['lat'] : null,
            'lng' => isset($validated['lng']) ? (float) $validated['lng'] : null,
            'waktu_server' => $now,
            'foto_json' => $storedPhotos,
            'pelapor_fingerprint_hash' => $fingerprint,
            'status_moderasi' => StatusModerasi::Menunggu,
            'anonimisasi_pada' => $now->copy()->addDays(90),
        ]);

        if (isset($validated['lat'], $validated['lng'])) {
            DB::statement(
                'UPDATE laporan_warga SET geom_titik = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ?',
                [(float) $validated['lng'], (float) $validated['lat'], $laporan->id],
            );
        }

        $auditLogger->record(
            'warga',
            substr($fingerprint, 0, 16),
            'create_laporan_warga',
            'laporan_warga',
            (string) $laporan->public_id,
            [
                'paket_public_id' => (string) $paket->public_id,
                'jenis' => $laporan->jenis,
                'foto_count' => count($storedPhotos),
            ],
        );

        return ApiResponse::success(
            [
                'public_id' => (string) $laporan->public_id,
                'jenis' => (string) $laporan->jenis,
                'status_lapangan' => $laporan->status_lapangan,
                'catatan' => (string) $laporan->catatan,
                'foto' => $storedPhotos,
                'status_moderasi' => $laporan->status_moderasi->value,
                'label_verifikasi' => self::UNVERIFIED_LABEL,
                'waktu_server' => $laporan->waktu_server?->toIso8601String(),
            ],
            ['paket_public_id' => (string) $paket->public_id],
            ApiResponse::provenance(ProvenanceLabel::Warga),
            201,
        );
    }
}
