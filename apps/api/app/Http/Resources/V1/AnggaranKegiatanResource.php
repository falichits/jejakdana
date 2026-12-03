<?php

declare(strict_types=1);

namespace App\Http\Resources\V1;

use App\Domain\Anggaran\Models\Kegiatan;
use App\Domain\Anggaran\Services\AnggaranQueryService;
use App\Domain\Shared\Support\DomainValueFormatter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AnggaranKegiatanResource extends JsonResource
{
    /**
     * Transform a non-project operational kegiatan row while preserving null realisasi.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Kegiatan $kegiatan */
        $kegiatan = $this->resource;
        $program = $kegiatan->program;
        $instansi = $program?->instansi;
        $wilayah = $program?->wilayah ?? $instansi?->wilayah;

        return [
            'kode' => (string) $kegiatan->kode,
            'nama' => (string) $kegiatan->nama,
            'jenis' => $kegiatan->jenis->value,
            'pagu' => DomainValueFormatter::formatDecimal($kegiatan->pagu),
            'realisasi' => DomainValueFormatter::formatDecimal($kegiatan->realisasi),
            'program' => AnggaranQueryService::formatProgram($program),
            'instansi' => $instansi !== null ? [
                'id' => (int) $instansi->id,
                'nama' => (string) $instansi->nama,
                'tipe' => (string) $instansi->tipe,
            ] : null,
            'wilayah' => DomainValueFormatter::formatWilayah($wilayah),
            'provenance' => AnggaranQueryService::formatItemProvenance(
                $kegiatan->provenance_label,
                (string) $kegiatan->sumber_url,
                $kegiatan->diambil_pada,
            ),
        ];
    }
}
