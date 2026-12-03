<?php

declare(strict_types=1);

namespace App\Domain\Penyedia\Services;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Shared\Support\CacheVersion;
use App\Domain\Shared\Support\DomainValueFormatter;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PenyediaQueryService
{
    /**
     * Fetch a provider's deduplicated 3-year/all-time portfolio summary, won packages, and verified responses.
     *
     * @return array{
     *     penyedia: Penyedia,
     *     ringkasan: array{
     *         total_paket_3_tahun: int,
     *         total_paket_semua: int,
     *         jumlah_opd: int,
     *         lewat_tenggat_count: int,
     *         avg_rasio_kontrak_pagu: ?float,
     *         total_nilai_kontrak: ?string,
     *     },
     *     paket_paginator: LengthAwarePaginator,
     *     tanggapan_resmi: list<array<string, mixed>>,
     *     latest_diambil_pada: ?CarbonInterface,
     * }|null
     */
    public function findDetailByPublicId(string $publicId, int $page = 1, int $perPage = 10): ?array
    {
        if (! DomainValueFormatter::isValidUuid($publicId)) {
            return null;
        }

        $penyedia = Penyedia::query()
            ->select([
                'id',
                'public_id',
                'nama',
                'bentuk_usaha',
                'alamat',
                'wilayah_id',
                'tanggal_berdiri',
                'updated_at',
            ])
            ->with(['wilayah:id,kode_bps,nama,tipe'])
            ->where('public_id', strtolower($publicId))
            ->first();

        if ($penyedia === null) {
            return null;
        }

        $penyediaId = (int) $penyedia->id;

        $summaryRow = DB::table('mv_penyedia_ringkasan')
            ->where('penyedia_id', $penyediaId)
            ->first();

        $ringkasan = [
            'total_paket_3_tahun' => (int) ($summaryRow->total_paket_3_tahun ?? 0),
            'total_paket_semua' => (int) ($summaryRow->total_paket_semua ?? 0),
            'jumlah_opd' => (int) ($summaryRow->jumlah_opd ?? 0),
            'lewat_tenggat_count' => (int) ($summaryRow->lewat_tenggat_count ?? 0),
            'avg_rasio_kontrak_pagu' => $summaryRow?->avg_rasio_kontrak_pagu !== null
                ? (float) $summaryRow->avg_rasio_kontrak_pagu
                : null,
            'total_nilai_kontrak' => DomainValueFormatter::formatDecimal($summaryRow?->total_nilai_kontrak),
        ];

        $paketPaginator = $this->wonPackagesQuery($penyediaId)
            ->select([
                'id',
                'public_id',
                'kode_paket',
                'tahun',
                'nama',
                'pagu',
                'nilai_kontrak',
                'status',
                'instansi_id',
                'wilayah_id',
                'sumber_url',
                'terakhir_dilihat',
            ])
            ->with([
                'instansi:id,nama',
                'wilayah:id,nama',
            ])
            ->withCount([
                'temuan as prioritas_temuan_count' => static fn (Builder $q): Builder => $q
                    ->where('is_active', true)
                    ->where('tingkat', TingkatTemuan::Prioritas->value),
            ])
            ->orderByRaw('paket.tahun DESC, paket.pagu DESC NULLS LAST, paket.id DESC')
            ->paginate(perPage: $perPage, page: $page);

        $latestRawTimestamp = $this->wonPackagesQuery($penyediaId)->max('terakhir_dilihat');
        $latestDiambilPada = $latestRawTimestamp !== null
            ? CarbonImmutable::parse((string) $latestRawTimestamp)
            : $penyedia->updated_at;

        return [
            'penyedia' => $penyedia,
            'ringkasan' => $ringkasan,
            'paket_paginator' => $paketPaginator,
            'tanggapan_resmi' => $this->fetchVerifiedTanggapanResmi($penyediaId),
            'latest_diambil_pada' => $latestDiambilPada,
        ];
    }

    /**
     * Refresh the provider summary materialized view concurrently once populated.
     */
    public function refreshPenyediaSummary(): void
    {
        $matview = DB::selectOne(
            "SELECT ispopulated FROM pg_matviews WHERE schemaname = current_schema() AND matviewname = 'mv_penyedia_ringkasan'"
        );

        if ($matview !== null && (bool) $matview->ispopulated) {
            DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_penyedia_ringkasan');
        } else {
            DB::statement('REFRESH MATERIALIZED VIEW mv_penyedia_ringkasan');
        }

        CacheVersion::bump('penyedia');
    }

    /**
     * Build a fan-out-free query matching packages won via winning peserta or kontrak rows.
     */
    private function wonPackagesQuery(int $penyediaId): Builder
    {
        return Paket::query()->where(static function (Builder $query) use ($penyediaId): void {
            $query->whereExists(static function ($subQuery) use ($penyediaId): void {
                $subQuery->selectRaw('1')
                    ->from('peserta')
                    ->whereColumn('peserta.paket_id', 'paket.id')
                    ->where('peserta.penyedia_id', $penyediaId)
                    ->where('peserta.menang', true);
            })->orWhereExists(static function ($subQuery) use ($penyediaId): void {
                $subQuery->selectRaw('1')
                    ->from('kontrak')
                    ->whereColumn('kontrak.paket_id', 'paket.id')
                    ->where('kontrak.penyedia_id', $penyediaId);
            });
        });
    }

    /**
     * Fetch verified official responses (domain or surat) targeting a penyedia without exposing hashes.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchVerifiedTanggapanResmi(int $penyediaId): array
    {
        return DB::table('tanggapan_resmi AS tr')
            ->join('instansi AS i', 'i.id', '=', 'tr.instansi_id')
            ->leftJoin('dokumen AS d', 'd.id', '=', 'tr.dokumen_id')
            ->select([
                'tr.id',
                'i.nama AS instansi_nama',
                'tr.isi',
                'tr.verifikasi',
                'tr.tanggal_tanggapan',
                'tr.dokumen_id',
                'd.judul AS dokumen_judul',
                'd.url_asli AS dokumen_url_asli',
                'd.status_akses AS dokumen_status_akses',
            ])
            ->where('tr.objek_tipe', 'penyedia')
            ->where('tr.objek_id', $penyediaId)
            ->whereIn('tr.verifikasi', ['domain', 'surat'])
            ->orderBy('tr.tanggal_tanggapan', 'desc')
            ->orderBy('tr.id', 'desc')
            ->get()
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'instansi_nama' => (string) $row->instansi_nama,
                'isi' => (string) $row->isi,
                'verifikasi' => (string) $row->verifikasi,
                'tanggal_tanggapan' => CarbonImmutable::parse((string) $row->tanggal_tanggapan)->toIso8601String(),
                'dokumen' => $row->dokumen_id !== null ? [
                    'judul' => (string) $row->dokumen_judul,
                    'url_asli' => $row->dokumen_url_asli !== null && $row->dokumen_url_asli !== ''
                        ? (string) $row->dokumen_url_asli
                        : null,
                    'status_akses' => (string) $row->dokumen_status_akses,
                ] : null,
            ])
            ->values()
            ->all();
    }
}
