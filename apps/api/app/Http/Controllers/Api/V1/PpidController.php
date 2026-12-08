<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Partisipasi\Models\PermintaanInformasi;
use App\Domain\Partisipasi\Services\HariKerjaCalculator;
use App\Domain\Partisipasi\Services\PpidPdfService;
use App\Domain\Pengadaan\Models\Dokumen;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use App\Domain\Shared\Enums\StatusPpid;
use App\Domain\Shared\Support\ApiResponse;
use App\Domain\Shared\Support\DomainValueFormatter;
use App\Domain\Wilayah\Models\Instansi;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class PpidController extends Controller
{
    public function store(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'paket_public_id' => ['nullable', 'string'],
            'instansi_id' => ['nullable', 'integer', 'exists:instansi,id'],
            'dokumen_diminta' => ['required', 'array', 'min:1', 'max:10'],
            'dokumen_diminta.*' => ['required', 'string', 'max:120'],
            'isi_permintaan' => ['required', 'string', 'min:20', 'max:2000'],
        ]);

        $paket = null;
        if (! empty($validated['paket_public_id'])) {
            $pubId = trim((string) $validated['paket_public_id']);
            if (! DomainValueFormatter::isValidUuid($pubId)) {
                return ApiResponse::error('Format paket_public_id tidak valid.', 422, 'VALIDATION_ERROR');
            }
            $paket = Paket::query()->where('public_id', strtolower($pubId))->first(['id', 'public_id', 'instansi_id']);
            if ($paket === null) {
                return ApiResponse::error('Paket tidak ditemukan.', 404, 'NOT_FOUND');
            }
        }

        $instansiId = $validated['instansi_id'] ?? $paket?->instansi_id;
        if ($instansiId === null || ! Instansi::query()->where('id', $instansiId)->exists()) {
            return ApiResponse::error('instansi_id wajib diisi apabila paket tidak memiliki instansi.', 422, 'VALIDATION_ERROR');
        }

        $rawToken = Str::random(40);
        $tokenHash = hash('sha256', $rawToken);
        $dokumenDiminta = array_values(array_map(static fn (string $v): string => trim($v), $validated['dokumen_diminta']));
        $isi = trim((string) $validated['isi_permintaan']);
        $hashBukti = hash('sha256', json_encode([
            'paket_id' => $paket?->id,
            'instansi_id' => (int) $instansiId,
            'dokumen_diminta' => $dokumenDiminta,
            'isi_permintaan' => $isi,
        ], JSON_THROW_ON_ERROR));

        $ppid = PermintaanInformasi::query()->create([
            'paket_id' => $paket?->id,
            'instansi_id' => (int) $instansiId,
            'dokumen_diminta' => $dokumenDiminta,
            'isi_permintaan' => $isi,
            'token_hash' => $tokenHash,
            'status' => StatusPpid::Draft,
            'hash_bukti' => $hashBukti,
        ]);

        $auditLogger->record('warga', substr($tokenHash, 0, 16), 'create_ppid', 'permintaan_informasi', (string) $ppid->public_id, [
            'instansi_id' => (int) $instansiId,
            'paket_id' => $paket?->id,
            'dokumen_count' => count($dokumenDiminta),
        ]);

        return ApiResponse::success(
            [
                'public_id' => (string) $ppid->public_id,
                'token' => $rawToken,
                'status' => $ppid->status->value,
                'dokumen_diminta' => $dokumenDiminta,
                'hash_bukti' => $hashBukti,
                'pdf_url' => "/api/v1/ppid/{$rawToken}/pdf",
                'keberatan_pdf_url' => "/api/v1/ppid/{$rawToken}/keberatan-pdf",
            ],
            ['catatan_token' => 'Simpan token ini secara aman; token hanya ditampilkan satu kali.'],
            ApiResponse::provenance(ProvenanceLabel::Warga),
            201,
        );
    }

    public function show(string $token): JsonResponse
    {
        $ppid = $this->findByToken($token);
        if ($ppid === null) {
            return ApiResponse::error('Permohonan PPID tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $ppid->loadMissing(['instansi', 'paket', 'jawabanDokumen']);

        return ApiResponse::success(
            $this->serializePpid($ppid),
            [],
            ApiResponse::provenance(ProvenanceLabel::Warga),
        );
    }

    public function markSent(
        string $token,
        Request $request,
        HariKerjaCalculator $calculator,
        AuditLogger $auditLogger,
    ): JsonResponse {
        $ppid = $this->findByToken($token);
        if ($ppid === null) {
            return ApiResponse::error('Permohonan PPID tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $validated = $request->validate([
            'tanggal_kirim' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $tanggalKirim = isset($validated['tanggal_kirim'])
            ? CarbonImmutable::createFromFormat('Y-m-d', (string) $validated['tanggal_kirim'], 'Asia/Jakarta')->startOfDay()
            : CarbonImmutable::now('Asia/Jakarta')->startOfDay();

        $deadlines = $calculator->calculatePpidDeadlines($tanggalKirim);

        $ppid->update([
            'tanggal_kirim' => $tanggalKirim->toDateString(),
            'tenggat_awal' => $deadlines['tenggat_awal']->toDateString(),
            'tenggat_perpanjangan' => $deadlines['tenggat_perpanjangan']->toDateString(),
            'status' => StatusPpid::Terkirim,
        ]);

        $auditLogger->record('warga', substr($ppid->token_hash, 0, 16), 'kirim_ppid', 'permintaan_informasi', (string) $ppid->public_id, [
            'tanggal_kirim' => $tanggalKirim->toDateString(),
            'tenggat_awal' => $deadlines['tenggat_awal']->toDateString(),
            'tenggat_perpanjangan' => $deadlines['tenggat_perpanjangan']->toDateString(),
        ]);

        $ppid->loadMissing(['instansi', 'paket', 'jawabanDokumen']);

        return ApiResponse::success(
            $this->serializePpid($ppid),
            ['dasar_hukum' => 'Pasal 22 ayat (7) UU No. 14 Tahun 2008 tentang Keterbukaan Informasi Publik (10 + 7 hari kerja).'],
            ApiResponse::provenance(ProvenanceLabel::Warga),
        );
    }

    public function pdf(string $token, PpidPdfService $pdfService): Response|JsonResponse
    {
        $ppid = $this->findByToken($token);
        if ($ppid === null) {
            return ApiResponse::error('Permohonan PPID tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $bytes = $pdfService->renderPermohonanPdf($ppid);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="surat-ppid-'.$ppid->public_id.'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function keberatanPdf(string $token, PpidPdfService $pdfService): Response|JsonResponse
    {
        $ppid = $this->findByToken($token);
        if ($ppid === null) {
            return ApiResponse::error('Permohonan PPID tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $bytes = $pdfService->renderKeberatanPdf($ppid);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="surat-keberatan-ppid-'.$ppid->public_id.'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function recordAnswer(string $token, Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $ppid = $this->findByToken($token);
        if ($ppid === null) {
            return ApiResponse::error('Permohonan PPID tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:dijawab,ditolak'],
            'judul_dokumen' => ['required', 'string', 'max:250'],
            'url_dokumen' => ['nullable', 'url', 'max:1000'],
        ]);

        $dokumenId = $ppid->jawaban_dokumen_id;
        if ($ppid->paket_id !== null) {
            $doc = Dokumen::query()->create([
                'paket_id' => $ppid->paket_id,
                'tipe' => 'jawaban_ppid',
                'judul' => trim((string) $validated['judul_dokumen']),
                'url_asli' => $validated['url_dokumen'] ?? null,
                'mime_type' => 'application/pdf',
                'status_akses' => StatusAksesDokumen::Terbuka,
                'provenance_label' => ProvenanceLabel::Resmi,
                'diambil_pada' => now('UTC'),
            ]);
            $dokumenId = $doc->id;
        }

        $nextStatus = ($validated['status'] ?? 'dijawab') === 'ditolak'
            ? StatusPpid::Ditolak
            : StatusPpid::Dijawab;

        $ppid->update([
            'status' => $nextStatus,
            'jawaban_dokumen_id' => $dokumenId,
        ]);

        $auditLogger->record('warga', substr($ppid->token_hash, 0, 16), 'jawaban_ppid', 'permintaan_informasi', (string) $ppid->public_id, [
            'status' => $nextStatus->value,
            'jawaban_dokumen_id' => $dokumenId,
        ]);

        $ppid->loadMissing(['instansi', 'paket', 'jawabanDokumen']);

        return ApiResponse::success(
            $this->serializePpid($ppid),
            [],
            ApiResponse::provenance(ProvenanceLabel::Resmi),
        );
    }

    private function findByToken(string $token): ?PermintaanInformasi
    {
        $clean = trim($token);
        if ($clean === '' || strlen($clean) < 16) {
            return null;
        }

        return PermintaanInformasi::query()
            ->where('token_hash', hash('sha256', $clean))
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePpid(PermintaanInformasi $ppid): array
    {
        return [
            'public_id' => (string) $ppid->public_id,
            'status' => $ppid->status->value,
            'dokumen_diminta' => is_array($ppid->dokumen_diminta) ? $ppid->dokumen_diminta : [],
            'isi_permintaan' => (string) $ppid->isi_permintaan,
            'tanggal_kirim' => $ppid->tanggal_kirim?->toDateString(),
            'tenggat_awal' => $ppid->tenggat_awal?->toDateString(),
            'tenggat_perpanjangan' => $ppid->tenggat_perpanjangan?->toDateString(),
            'hash_bukti' => (string) $ppid->hash_bukti,
            'instansi' => $ppid->instansi !== null ? [
                'id' => (int) $ppid->instansi->id,
                'nama' => (string) $ppid->instansi->nama,
                'ppid_email' => $ppid->instansi->ppid_email,
                'ppid_url' => $ppid->instansi->ppid_url,
            ] : null,
            'paket' => $ppid->paket !== null ? [
                'public_id' => (string) $ppid->paket->public_id,
                'kode_paket' => (string) $ppid->paket->kode_paket,
                'nama' => (string) $ppid->paket->nama,
            ] : null,
            'jawaban_dokumen' => $ppid->jawabanDokumen !== null ? [
                'id' => (int) $ppid->jawabanDokumen->id,
                'judul' => (string) $ppid->jawabanDokumen->judul,
                'url_asli' => $ppid->jawabanDokumen->url_asli,
            ] : null,
        ];
    }
}
