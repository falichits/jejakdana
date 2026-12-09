<?php

declare(strict_types=1);

namespace App\Http\Resources\V1;

use App\Domain\Pengadaan\Models\Dokumen;
use App\Domain\Pengadaan\Models\JadwalTahap;
use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Models\Pembayaran;
use App\Domain\Pengadaan\Models\Peserta;
use App\Domain\Pengadaan\Services\PaketQueryService;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Shared\Support\DomainValueFormatter;
use App\Domain\Temuan\Models\Temuan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PaketDetailResource extends JsonResource
{
    /**
     * Transform a Paket dossier into 4 separated financial blocks, winner info without PII, and active findings.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Paket $paket */
        $paket = $this->resource;

        $sumberUrl = $paket->sumber_url !== '' ? $paket->sumber_url : null;
        $terakhirDilihatIso = $paket->terakhir_dilihat?->toIso8601String();
        $sumberDana = PaketQueryService::resolveSumberDana($paket);

        $paguBlock = $this->financialBlock(
            DomainValueFormatter::formatDecimal($paket->pagu),
            $paket->provenance_label,
            $sumberUrl,
            $terakhirDilihatIso,
        );

        $hpsBlock = $this->financialBlock(
            DomainValueFormatter::formatDecimal($paket->hps),
            $paket->provenance_label,
            $sumberUrl,
            $terakhirDilihatIso,
        );

        $openKontrakDoc = $paket->dokumen->first(
            static fn (Dokumen $doc): bool => strtolower((string) $doc->tipe) === 'kontrak'
                && $doc->status_akses === StatusAksesDokumen::Terbuka
        );

        $kontrakLabel = $openKontrakDoc !== null ? ProvenanceLabel::Resmi : $paket->provenance_label;
        $kontrakUrl = ($openKontrakDoc?->url_asli !== null && $openKontrakDoc->url_asli !== '')
            ? $openKontrakDoc->url_asli
            : $sumberUrl;
        $kontrakTimestamp = ($openKontrakDoc?->diambil_pada ?? $paket->terakhir_dilihat)?->toIso8601String();

        $nilaiKontrakBlock = $this->financialBlock(
            DomainValueFormatter::formatDecimal($paket->nilai_kontrak),
            $kontrakLabel,
            $kontrakUrl,
            $kontrakTimestamp,
        );

        [$realisasiBlock, $progresFisikPct] = $this->buildRealisasiAndProgress($paket, $sumberUrl);

        $sisaKontrak = ($nilaiKontrakBlock['nilai'] !== null && $realisasiBlock['nilai'] !== null)
            ? bcsub($nilaiKontrakBlock['nilai'], $realisasiBlock['nilai'], 2)
            : null;

        $latestKontrak = $paket->kontrak->first();
        $winningPeserta = $paket->peserta->firstWhere('menang', true);
        $winner = $latestKontrak?->penyedia ?? $winningPeserta?->penyedia;

        $activeTemuan = $paket->temuan->where('is_active', true)->values();
        $prioritasCount = $activeTemuan->where('tingkat', TingkatTemuan::Prioritas)->count();
        $perhatianCount = $activeTemuan->where('tingkat', TingkatTemuan::Perhatian)->count();
        $infoCount = $activeTemuan->where('tingkat', TingkatTemuan::Info)->count();

        $dokumenSummary = PaketQueryService::buildDokumenEntries($paket->dokumen);

        $tanggapanResmi = DB::table('tanggapan_resmi as tr')
            ->join('instansi as i', 'i.id', '=', 'tr.instansi_id')
            ->where('tr.objek_tipe', 'paket')
            ->where('tr.objek_id', $paket->id)
            ->whereIn('tr.verifikasi', ['domain', 'surat'])
            ->orderByDesc('tr.tanggal_tanggapan')
            ->limit(20)
            ->get([
                'tr.id',
                'i.nama as instansi_nama',
                'tr.isi',
                'tr.verifikasi',
                'tr.tanggal_tanggapan',
            ])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'instansi_nama' => (string) $row->instansi_nama,
                'isi' => (string) $row->isi,
                'verifikasi' => (string) $row->verifikasi,
                'tanggal_tanggapan' => (string) $row->tanggal_tanggapan,
                'dokumen' => null,
            ])
            ->values()
            ->all();

        return [
            'public_id' => (string) $paket->public_id,
            'kode_paket' => (string) $paket->kode_paket,
            'kode_rup' => $paket->kode_rup !== null && $paket->kode_rup !== '' ? (string) $paket->kode_rup : null,
            'lpse_kode' => (string) $paket->lpse_kode,
            'tahun' => (int) $paket->tahun,
            'nama' => (string) $paket->nama,
            'jenis' => $paket->jenis->value,
            'metode' => $paket->metode->value,
            'status' => $paket->status->value,
            'satker' => $paket->satker,
            'ppk_inisial' => $paket->ppk_inisial,
            'lokasi_text' => $paket->lokasi_text,
            'presisi_lokasi' => $paket->presisi_lokasi->value,
            'jadwal_mulai' => $paket->jadwal_mulai?->toDateString(),
            'jadwal_selesai' => $paket->jadwal_selesai?->toDateString(),
            'pertama_dilihat' => $paket->pertama_dilihat?->toIso8601String(),
            'terakhir_dilihat' => $terakhirDilihatIso,
            'wilayah' => DomainValueFormatter::formatWilayah($paket->wilayah),
            'instansi' => $paket->instansi !== null ? [
                'id' => (int) $paket->instansi->id,
                'nama' => (string) $paket->instansi->nama,
                'tipe' => (string) $paket->instansi->tipe,
                'ppid_email' => $paket->instansi->ppid_email,
                'ppid_url' => $paket->instansi->ppid_url,
            ] : null,
            'sumber_dana' => $sumberDana !== null ? [
                'kode' => (string) $sumberDana->kode,
                'nama' => (string) $sumberDana->nama,
            ] : null,
            'kegiatan' => $paket->kegiatan !== null ? [
                'kode' => (string) $paket->kegiatan->kode,
                'nama' => (string) $paket->kegiatan->nama,
                'jenis' => $paket->kegiatan->jenis->value,
                'program' => $paket->kegiatan->program !== null ? [
                    'kode' => (string) $paket->kegiatan->program->kode,
                    'nama' => (string) $paket->kegiatan->program->nama,
                    'tahun' => (int) $paket->kegiatan->program->tahun,
                    'level_pembelanjaan' => $paket->kegiatan->program->level_pembelanjaan->value,
                ] : null,
            ] : null,
            'anggaran' => [
                'pagu' => $paguBlock,
                'hps' => $hpsBlock,
                'nilai_kontrak' => $nilaiKontrakBlock,
                'realisasi_pembayaran' => $realisasiBlock,
                'sisa_kontrak' => $sisaKontrak,
                'progres_fisik_pct' => $progresFisikPct,
            ],
            'penyedia_pemenang' => $winner !== null ? [
                'public_id' => (string) $winner->public_id,
                'nama' => (string) $winner->nama,
                'bentuk_usaha' => $winner->bentuk_usaha,
                'wilayah' => DomainValueFormatter::formatWilayah($winner->wilayah),
            ] : null,
            'peserta' => $paket->peserta->map(static fn (Peserta $peserta): array => [
                'penyedia_public_id' => $peserta->penyedia !== null ? (string) $peserta->penyedia->public_id : null,
                'nama' => $peserta->penyedia !== null ? (string) $peserta->penyedia->nama : 'Penyedia tidak tercatat',
                'bentuk_usaha' => $peserta->penyedia?->bentuk_usaha,
                'harga_penawaran' => DomainValueFormatter::formatDecimal($peserta->harga_penawaran),
                'harga_terkoreksi' => DomainValueFormatter::formatDecimal($peserta->harga_terkoreksi),
                'hasil_kualifikasi' => $peserta->hasil_kualifikasi,
                'menang' => (bool) $peserta->menang,
            ])->values()->all(),
            'jadwal_tahap' => $paket->jadwalTahap->map(static fn (JadwalTahap $tahap): array => [
                'urutan' => (int) $tahap->urutan,
                'tahap' => (string) $tahap->tahap,
                'mulai' => $tahap->mulai?->toIso8601String(),
                'selesai' => $tahap->selesai?->toIso8601String(),
                'perubahan_count' => (int) $tahap->perubahan_count,
            ])->values()->all(),
            'temuan' => $activeTemuan->map(static fn (Temuan $item): array => [
                'jenis' => $item->jenis->value,
                'tingkat' => $item->tingkat->value,
                'judul_netral' => (string) $item->judul_netral,
                'detail' => $item->detail,
                'versi_algoritma' => (string) $item->versi_algoritma,
                'dihitung_pada' => $item->dihitung_pada?->toIso8601String(),
            ])->all(),
            'temuan_summary' => PaketQueryService::buildTemuanSummary($prioritasCount, $perhatianCount, $infoCount),
            'dokumen_summary' => [
                'total' => count($dokumenSummary['items']),
                'tersedia_count' => $dokumenSummary['tersedia_count'],
                'perlu_ppid_count' => $dokumenSummary['perlu_ppid_count'],
            ],
            'tanggapan_resmi' => $tanggapanResmi,
            'metadata_spse' => is_array($paket->metadata_spse) ? $paket->metadata_spse : null,
            'provenance' => [
                'label' => $paket->provenance_label->value,
                'sumber_url' => $sumberUrl,
                'diambil_pada' => $terakhirDilihatIso,
            ],
        ];
    }

    /**
     * @return array{0: array<string, mixed>, 1: ?float}
     */
    private function buildRealisasiAndProgress(Paket $paket, ?string $fallbackUrl): array
    {
        /** @var Collection<int, Pembayaran> $payments */
        $payments = $paket->kontrak
            ->flatMap(static fn (Kontrak $kontrak): Collection => $kontrak->pembayaran)
            ->sort(static function (Pembayaran $a, Pembayaran $b): int {
                $dateCompare = ($b->tanggal?->getTimestamp() ?? 0) <=> ($a->tanggal?->getTimestamp() ?? 0);
                if ($dateCompare !== 0) {
                    return $dateCompare;
                }

                return $b->id <=> $a->id;
            })
            ->values();

        if ($payments->isEmpty()) {
            return [
                $this->financialBlock(null, ProvenanceLabel::BelumTersedia, null, null),
                null,
            ];
        }

        $totalRealisasi = '0.00';
        foreach ($payments as $payment) {
            $totalRealisasi = bcadd($totalRealisasi, (string) $payment->nilai, 2);
        }

        /** @var Pembayaran $latestPayment */
        $latestPayment = $payments->first();
        $latestContract = $paket->kontrak->firstWhere('id', $latestPayment->kontrak_id);

        $paymentUrl = ($latestPayment->sumberDokumen?->url_asli !== null && $latestPayment->sumberDokumen->url_asli !== '')
            ? $latestPayment->sumberDokumen->url_asli
            : (($latestContract?->sumberDokumen?->url_asli !== null && $latestContract->sumberDokumen->url_asli !== '')
                ? $latestContract->sumberDokumen->url_asli
                : $fallbackUrl);

        $paymentTimestamp = (
            $latestPayment->sumberDokumen?->diambil_pada
            ?? $latestPayment->updated_at
            ?? $paket->terakhir_dilihat
        )?->toIso8601String();

        $latestWithProgress = $payments->first(
            static fn (Pembayaran $payment): bool => $payment->progres_fisik_pct !== null
        );

        return [
            $this->financialBlock($totalRealisasi, $latestPayment->provenance_label, $paymentUrl, $paymentTimestamp),
            $latestWithProgress !== null ? (float) $latestWithProgress->progres_fisik_pct : null,
        ];
    }

    /**
     * Build one financial value block ensuring missing figures emit null and belum_tersedia rather than Rp 0.
     *
     * @return array{
     *     nilai: ?string,
     *     provenance: array{label: string, sumber_url: ?string, diambil_pada: ?string},
     *     can_request_ppid: bool,
     * }
     */
    private function financialBlock(
        ?string $nilai,
        ProvenanceLabel|string $label,
        ?string $sumberUrl,
        ?string $diambilPada,
    ): array {
        if ($nilai === null) {
            return [
                'nilai' => null,
                'provenance' => [
                    'label' => ProvenanceLabel::BelumTersedia->value,
                    'sumber_url' => null,
                    'diambil_pada' => null,
                ],
                'can_request_ppid' => true,
            ];
        }

        return [
            'nilai' => $nilai,
            'provenance' => [
                'label' => $label instanceof ProvenanceLabel ? $label->value : $label,
                'sumber_url' => $sumberUrl !== '' ? $sumberUrl : null,
                'diambil_pada' => $diambilPada,
            ],
            'can_request_ppid' => false,
        ];
    }
}
