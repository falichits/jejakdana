<?php

declare(strict_types=1);

namespace App\Http\Resources\V1;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Shared\Support\DomainValueFormatter;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PenyediaDetailResource extends JsonResource
{
    /**
     * Transform a provider portfolio payload while excluding npwp_hmac, npwp, and sequential IDs.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array{
         *     penyedia: Penyedia,
         *     ringkasan: array<string, mixed>,
         *     paket_paginator: LengthAwarePaginator,
         *     tanggapan_resmi: list<array<string, mixed>>,
         * } $payload
         */
        $payload = $this->resource;

        /** @var Penyedia $penyedia */
        $penyedia = $payload['penyedia'];

        /** @var LengthAwarePaginator $paketPaginator */
        $paketPaginator = $payload['paket_paginator'];

        $wonPackages = collect($paketPaginator->items())
            ->map(static fn (Paket $paket): array => [
                'public_id' => (string) $paket->public_id,
                'kode_paket' => (string) $paket->kode_paket,
                'tahun' => (int) $paket->tahun,
                'nama' => (string) $paket->nama,
                'pagu' => DomainValueFormatter::formatDecimal($paket->pagu),
                'nilai_kontrak' => DomainValueFormatter::formatDecimal($paket->nilai_kontrak),
                'status' => $paket->status->value,
                'instansi_nama' => $paket->instansi !== null ? (string) $paket->instansi->nama : null,
                'wilayah_nama' => $paket->wilayah !== null ? (string) $paket->wilayah->nama : null,
                'temuan_prioritas_count' => (int) ($paket->prioritas_temuan_count ?? 0),
                'sumber_url' => $paket->sumber_url !== '' ? (string) $paket->sumber_url : null,
            ])
            ->values()
            ->all();

        return [
            'penyedia' => [
                'public_id' => (string) $penyedia->public_id,
                'nama' => (string) $penyedia->nama,
                'bentuk_usaha' => $penyedia->bentuk_usaha,
                'alamat' => $penyedia->alamat,
                'wilayah' => DomainValueFormatter::formatWilayah($penyedia->wilayah),
                'tanggal_berdiri' => $penyedia->tanggal_berdiri?->toDateString(),
            ],
            'ringkasan' => $payload['ringkasan'],
            'paket_dimenangkan' => $wonPackages,
            'tanggapan_resmi' => $payload['tanggapan_resmi'],
        ];
    }
}
