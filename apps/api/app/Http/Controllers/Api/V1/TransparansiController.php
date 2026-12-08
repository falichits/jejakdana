<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TransparansiController extends Controller
{
    public function batasanData(Request $request): JsonResponse
    {
        $tahun = (int) $request->query('tahun', 2026);

        $sources = DB::table('pipeline_sources')
            ->orderBy('kode')
            ->get(['kode', 'nama', 'base_url', 'robots_allowed', 'status', 'last_success_at', 'catatan_batasan']);

        $coverageSummary = DB::table('coverage_registry')
            ->where('tahun', $tahun)
            ->selectRaw('jenis_data, status, COUNT(*) as jumlah_wilayah')
            ->groupBy('jenis_data', 'status')
            ->orderBy('jenis_data')
            ->get();

        $totalPaket = (int) DB::table('paket')->where('tahun', $tahun)->count();
        $paketWithoutHps = (int) DB::table('paket')->where('tahun', $tahun)->whereNull('hps')->count();
        $paketWithoutKontrak = (int) DB::table('paket')->where('tahun', $tahun)->whereNull('nilai_kontrak')->count();
        $dokRabPerluPpid = (int) DB::table('dokumen')->where('tipe', 'rab')->where('status_akses', 'perlu_permohonan')->count();

        return ApiResponse::success(
            [
                'tahun' => $tahun,
                'prinsip_kejujuran' => [
                    'Nilai keuangan yang tidak dipublikasikan secara terbuka dibiarkan null (ditampilkan sebagai tanda hubung), bukan Rp 0.',
                    'Indikator otomatis bersifat deskriptif-netral dan bukan kesimpulan hukum maupun tuduhan pelanggaran.',
                    'Dokumen RAB/kontrak yang belum terbuka di portal dapat dimohonkan secara resmi melalui kanal PPID berdasarkan UU No. 14 Tahun 2008.',
                ],
                'ringkasan_kelengkapan' => [
                    'total_paket' => $totalPaket,
                    'paket_tanpa_hps_terbuka' => $paketWithoutHps,
                    'paket_tanpa_nilai_kontrak_terbuka' => $paketWithoutKontrak,
                    'dokumen_rab_perlu_ppid' => $dokRabPerluPpid,
                ],
                'sumber_pipeline' => $sources->map(static fn (object $s): array => [
                    'kode' => (string) $s->kode,
                    'nama' => (string) $s->nama,
                    'base_url' => (string) $s->base_url,
                    'robots_allowed' => (bool) $s->robots_allowed,
                    'status' => (string) $s->status,
                    'last_success_at' => $s->last_success_at !== null ? (string) $s->last_success_at : null,
                    'catatan_batasan' => $s->catatan_batasan !== null ? (string) $s->catatan_batasan : null,
                ])->values()->all(),
                'ringkasan_cakupan' => $coverageSummary->map(static fn (object $c): array => [
                    'jenis_data' => (string) $c->jenis_data,
                    'status' => (string) $c->status,
                    'jumlah_wilayah' => (int) $c->jumlah_wilayah,
                ])->values()->all(),
            ],
            ['tahun' => $tahun],
            ApiResponse::provenance(ProvenanceLabel::Sistem),
        );
    }

    public function papanKeterbukaan(Request $request): JsonResponse
    {
        $tahun = (int) $request->query('tahun', 2026);

        $rows = DB::table('wilayah as w')
            ->leftJoin('mv_wilayah_ringkasan as mv', function ($join) use ($tahun): void {
                $join->on('mv.wilayah_id', '=', 'w.id')
                    ->where('mv.tahun', '=', $tahun);
            })
            ->where('w.tipe', 'provinsi')
            ->orderByDesc(DB::raw('COALESCE(mv.pct_dokumen_lengkap, -1)'))
            ->orderByDesc(DB::raw('COALESCE(mv.total_paket, 0)'))
            ->orderBy('w.kode_bps')
            ->get([
                'w.kode_bps',
                'w.nama',
                'mv.has_data',
                'mv.total_paket',
                'mv.total_pagu',
                'mv.temuan_prioritas',
                'mv.pct_dokumen_lengkap',
            ]);

        $ppidStats = DB::table('permintaan_informasi')
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $peringkat = $rows->values()->map(static fn (object $r, int $idx): array => [
            'peringkat' => $idx + 1,
            'kode_bps' => (string) $r->kode_bps,
            'nama' => (string) $r->nama,
            'has_data' => (bool) ($r->has_data ?? false),
            'total_paket' => (int) ($r->total_paket ?? 0),
            'total_pagu' => $r->total_pagu !== null ? number_format((float) $r->total_pagu, 2, '.', '') : '0.00',
            'temuan_prioritas' => (int) ($r->temuan_prioritas ?? 0),
            'pct_dokumen_lengkap' => $r->pct_dokumen_lengkap !== null ? (float) $r->pct_dokumen_lengkap : null,
        ])->all();

        return ApiResponse::success(
            [
                'tahun' => $tahun,
                'provinsi' => $peringkat,
                'statistik_ppid' => $ppidStats,
            ],
            [
                'tahun' => $tahun,
                'total_provinsi' => count($peringkat),
            ],
            ApiResponse::provenance(ProvenanceLabel::Sistem),
        );
    }
}
