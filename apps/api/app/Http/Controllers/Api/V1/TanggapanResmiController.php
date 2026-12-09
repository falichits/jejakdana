<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use App\Domain\Shared\Support\CacheVersion;
use App\Domain\Shared\Support\DomainValueFormatter;
use App\Domain\Wilayah\Models\Instansi;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TanggapanResmiController extends Controller
{
    public function requestVerify(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email:rfc', 'max:180'],
            'instansi_id' => ['required', 'integer', 'exists:instansi,id'],
            'objek_tipe' => ['required', 'string', 'in:paket,penyedia,instansi'],
            'objek_id' => ['required', 'string', 'max:64'],
        ]);

        $email = strtolower(trim((string) $validated['email']));
        $domain = substr(strrchr($email, '@') ?: '', 1);
        if (! str_ends_with($domain, '.go.id')) {
            return ApiResponse::error('Verifikasi tanggapan resmi hanya menerima email berdomain .go.id.', 422, 'INVALID_DOMAIN');
        }

        $instansi = Instansi::query()->find((int) $validated['instansi_id']);
        if ($instansi === null) {
            return ApiResponse::error('Instansi tidak ditemukan.', 404, 'NOT_FOUND');
        }

        if ($instansi->domain_email !== null && $instansi->domain_email !== '') {
            $expected = strtolower(trim((string) $instansi->domain_email));
            if ($domain !== $expected && ! str_ends_with($domain, '.'.$expected)) {
                return ApiResponse::error('Domain email tidak sesuai dengan domain resmi instansi.', 422, 'DOMAIN_MISMATCH');
            }
        }

        $resolvedObjekId = $this->resolveObjekId((string) $validated['objek_tipe'], (string) $validated['objek_id']);
        if ($resolvedObjekId === null) {
            return ApiResponse::error('Objek tanggapan tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $rawToken = Str::random(40);
        $tokenHash = hash('sha256', $rawToken);
        $emailHash = hash('sha256', $email);

        Cache::put("tanggapan_verify:{$tokenHash}", [
            'email_hash' => $emailHash,
            'instansi_id' => (int) $instansi->id,
            'objek_tipe' => (string) $validated['objek_tipe'],
            'objek_id' => $resolvedObjekId,
        ], now()->addMinutes(30));

        $auditLogger->record('opd', substr($emailHash, 0, 16), 'request_verify_tanggapan', 'instansi', (string) $instansi->id, [
            'objek_tipe' => $validated['objek_tipe'],
            'objek_id' => $resolvedObjekId,
            'domain' => $domain,
        ]);

        $meta = ['expires_in_minutes' => 30];
        if (app()->environment(['local', 'testing'])) {
            $meta['verify_token'] = $rawToken;
        }

        return ApiResponse::success(
            [
                'status' => 'verification_sent',
                'instansi_nama' => (string) $instansi->nama,
                'domain_terverifikasi' => $domain,
            ],
            $meta,
            ApiResponse::provenance(ProvenanceLabel::Resmi),
            202,
        );
    }

    public function store(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'verify_token' => ['required', 'string', 'min:16', 'max:120'],
            'isi' => ['required', 'string', 'min:20', 'max:3000'],
        ]);

        $tokenHash = hash('sha256', trim((string) $validated['verify_token']));
        $payload = Cache::pull("tanggapan_verify:{$tokenHash}");

        if (! is_array($payload)) {
            return ApiResponse::error('Token verifikasi tidak valid atau sudah kedaluwarsa.', 422, 'INVALID_TOKEN');
        }

        $now = now('UTC');
        $id = DB::table('tanggapan_resmi')->insertGetId([
            'objek_tipe' => (string) $payload['objek_tipe'],
            'objek_id' => (int) $payload['objek_id'],
            'instansi_id' => (int) $payload['instansi_id'],
            'isi' => trim((string) $validated['isi']),
            'email_pengirim_hash' => (string) $payload['email_hash'],
            'verifikasi' => 'domain',
            'verify_token_hash' => $tokenHash,
            'dokumen_id' => null,
            'tanggal_tanggapan' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $auditLogger->record('opd', substr((string) $payload['email_hash'], 0, 16), 'create_tanggapan_resmi', 'tanggapan_resmi', (string) $id, [
            'instansi_id' => (int) $payload['instansi_id'],
            'objek_tipe' => (string) $payload['objek_tipe'],
            'objek_id' => (int) $payload['objek_id'],
        ]);

        CacheVersion::bump('paket');
        CacheVersion::bump('penyedia');

        return ApiResponse::success(
            [
                'id' => (int) $id,
                'objek_tipe' => (string) $payload['objek_tipe'],
                'objek_id' => (int) $payload['objek_id'],
                'instansi_id' => (int) $payload['instansi_id'],
                'isi' => trim((string) $validated['isi']),
                'verifikasi' => 'domain',
                'tanggal_tanggapan' => $now->toIso8601String(),
            ],
            [],
            ApiResponse::provenance(ProvenanceLabel::Resmi),
            201,
        );
    }

    private function resolveObjekId(string $tipe, string $rawId): ?int
    {
        if ($tipe === 'instansi') {
            if (! ctype_digit($rawId)) {
                return null;
            }
            $row = Instansi::query()->find((int) $rawId);

            return $row !== null ? (int) $row->id : null;
        }

        if (! DomainValueFormatter::isValidUuid($rawId)) {
            return null;
        }

        if ($tipe === 'paket') {
            $row = Paket::query()->where('public_id', strtolower($rawId))->first(['id']);

            return $row !== null ? (int) $row->id : null;
        }

        if ($tipe === 'penyedia') {
            $row = Penyedia::query()->where('public_id', strtolower($rawId))->first(['id']);

            return $row !== null ? (int) $row->id : null;
        }

        return null;
    }
}
