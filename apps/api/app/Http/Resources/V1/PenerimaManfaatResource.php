<?php

declare(strict_types=1);

namespace App\Http\Resources\V1;

use App\Domain\Anggaran\Models\PenerimaManfaat;
use App\Domain\Anggaran\Services\AnggaranQueryService;
use App\Domain\Shared\Support\DomainValueFormatter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PenerimaManfaatResource extends JsonResource
{
    /**
     * Transform a Lapis 6-7 beneficiary record without exposing internal sequential IDs.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PenerimaManfaat $penerima */
        $penerima = $this->resource;
        $kegiatan = $penerima->kegiatan;
        $program = $kegiatan?->program;
        $instansi = $program?->instansi;

        return [
            'nama_penerima' => (string) $penerima->nama_penerima,
            'jenis_penerima' => (string) $penerima->jenis_penerima,
            'jumlah_penerima' => (int) $penerima->jumlah_penerima,
            'nilai' => DomainValueFormatter::formatDecimal($penerima->nilai),
            'periode' => (string) $penerima->periode,
            'wilayah' => DomainValueFormatter::formatWilayah($penerima->wilayah),
            'kegiatan' => $kegiatan !== null ? [
                'kode' => (string) $kegiatan->kode,
                'nama' => (string) $kegiatan->nama,
                'jenis' => $kegiatan->jenis->value,
            ] : null,
            'program' => AnggaranQueryService::formatProgram($program),
            'instansi' => $instansi !== null ? [
                'nama' => (string) $instansi->nama,
            ] : null,
            'provenance' => AnggaranQueryService::formatItemProvenance(
                $penerima->provenance_label,
                (string) $penerima->sumber_url,
                $penerima->diambil_pada,
            ),
        ];
    }
}
