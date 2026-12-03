<?php

declare(strict_types=1);

namespace App\Http\Resources\V1;

use App\Domain\Pengadaan\Models\Dokumen;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DokumenResource extends JsonResource
{
    /**
     * Transform a persisted Dokumen model or a virtual missing-document placeholder into an API array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        if (is_array($this->resource)) {
            return $this->resource;
        }

        /** @var Dokumen $dokumen */
        $dokumen = $this->resource;
        $statusAkses = $dokumen->status_akses;

        return [
            'id' => (int) $dokumen->id,
            'tipe' => (string) $dokumen->tipe,
            'judul' => (string) $dokumen->judul,
            'status_akses' => $statusAkses->value,
            'provenance_label' => $dokumen->provenance_label->value,
            'url_asli' => $dokumen->url_asli !== null && $dokumen->url_asli !== '' ? $dokumen->url_asli : null,
            'mime_type' => $dokumen->mime_type,
            'ukuran_bytes' => $dokumen->ukuran_bytes !== null ? (int) $dokumen->ukuran_bytes : null,
            'diambil_pada' => $dokumen->diambil_pada?->toIso8601String(),
            'can_request_ppid' => $statusAkses !== StatusAksesDokumen::Terbuka,
        ];
    }
}
