<?php

declare(strict_types=1);

namespace App\Http\Resources\V1;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Services\PaketQueryService;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Shared\Support\DomainValueFormatter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaketListResource extends JsonResource
{
    /**
     * Transform a Paket model into a list item without exposing sequential internal IDs.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Paket $paket */
        $paket = $this->resource;

        $sumberDana = PaketQueryService::resolveSumberDana($paket);

        if (isset($paket->prioritas_temuan_count)) {
            $prioritasCount = (int) $paket->prioritas_temuan_count;
            $perhatianCount = (int) ($paket->perhatian_temuan_count ?? 0);
            $infoCount = (int) ($paket->info_temuan_count ?? 0);
        } elseif ($paket->relationLoaded('temuan')) {
            $active = $paket->temuan->where('is_active', true);
            $prioritasCount = $active->where('tingkat', TingkatTemuan::Prioritas)->count();
            $perhatianCount = $active->where('tingkat', TingkatTemuan::Perhatian)->count();
            $infoCount = $active->where('tingkat', TingkatTemuan::Info)->count();
        } else {
            $prioritasCount = 0;
            $perhatianCount = 0;
            $infoCount = 0;
        }

        return [
            'public_id' => (string) $paket->public_id,
            'kode_paket' => (string) $paket->kode_paket,
            'lpse_kode' => (string) $paket->lpse_kode,
            'tahun' => (int) $paket->tahun,
            'nama' => (string) $paket->nama,
            'jenis' => $paket->jenis->value,
            'metode' => $paket->metode->value,
            'status' => $paket->status->value,
            'pagu' => DomainValueFormatter::formatDecimal($paket->pagu),
            'hps' => DomainValueFormatter::formatDecimal($paket->hps),
            'nilai_kontrak' => DomainValueFormatter::formatDecimal($paket->nilai_kontrak),
            'jadwal_mulai' => $paket->jadwal_mulai?->toDateString(),
            'jadwal_selesai' => $paket->jadwal_selesai?->toDateString(),
            'wilayah' => DomainValueFormatter::formatWilayah($paket->wilayah),
            'koordinat' => ($paket->pin_lat !== null && $paket->pin_lng !== null) ? [
                'lat' => (float) $paket->pin_lat,
                'lng' => (float) $paket->pin_lng,
            ] : null,
            'level_pembelanjaan' => $paket->kegiatan?->program?->level_pembelanjaan?->value,
            'instansi' => $paket->instansi !== null ? [
                'id' => (int) $paket->instansi->id,
                'nama' => (string) $paket->instansi->nama,
                'tipe' => (string) $paket->instansi->tipe,
            ] : null,
            'sumber_dana' => $sumberDana !== null ? [
                'kode' => (string) $sumberDana->kode,
                'nama' => (string) $sumberDana->nama,
            ] : null,
            'temuan_summary' => PaketQueryService::buildTemuanSummary($prioritasCount, $perhatianCount, $infoCount),
            'provenance' => [
                'label' => $paket->provenance_label->value,
                'sumber_url' => $paket->sumber_url !== '' ? $paket->sumber_url : null,
                'diambil_pada' => $paket->terakhir_dilihat?->toIso8601String(),
            ],
        ];
    }
}
