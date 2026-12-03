<?php

declare(strict_types=1);

namespace App\Domain\Wilayah\Services;

use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use Illuminate\Support\Facades\DB;

class CoverageQueryService
{
    /** @var list<string> */
    public const DATA_TYPES = [
        'wilayah', 'apbn', 'apbd', 'program', 'kegiatan', 'paket', 'dokumen',
        'rab', 'kontrak', 'pembayaran', 'realisasi', 'penerima_manfaat',
        'transfer', 'harga_acuan',
    ];

    public function index(string $parentKode, int $tahun): ?array
    {
        $parent = DB::table('wilayah')->where('kode_bps', $parentKode)->first(['id', 'kode_bps', 'nama', 'tipe']);
        if ($parent === null) {
            return null;
        }

        $rows = DB::table('coverage_registry as c')
            ->join('wilayah as w', 'w.id', '=', 'c.wilayah_id')
            ->where('c.tahun', $tahun)
            ->where(function ($query) use ($parent): void {
                $query->where('w.parent_id', $parent->id)->orWhere('w.id', $parent->id);
            })
            ->orderBy('w.kode_bps')
            ->orderBy('c.jenis_data')
            ->get([
                'w.kode_bps', 'w.nama', 'w.tipe', 'c.jenis_data',
                'c.total_available', 'c.total_expected', 'c.coverage_pct',
                'c.status', 'c.sumber_url', 'c.diambil_pada', 'c.catatan_batasan',
            ]);

        $data = $rows->groupBy('kode_bps')->map(static function ($regionRows): array {
            $first = $regionRows->first();
            return [
                'wilayah' => [
                    'kode_bps' => (string) $first->kode_bps,
                    'nama' => (string) $first->nama,
                    'tipe' => (string) $first->tipe,
                ],
                'items' => $regionRows->map(static fn (object $row): array => [
                    'jenis_data' => (string) $row->jenis_data,
                    'total_available' => (int) $row->total_available,
                    'total_expected' => $row->total_expected !== null ? (int) $row->total_expected : null,
                    'coverage_pct' => $row->coverage_pct !== null ? (string) $row->coverage_pct : null,
                    'status' => (string) $row->status,
                    'sumber_url' => $row->sumber_url !== null ? (string) $row->sumber_url : null,
                    'diambil_pada' => $row->diambil_pada !== null ? (string) $row->diambil_pada : null,
                    'catatan_batasan' => $row->catatan_batasan !== null ? (string) $row->catatan_batasan : null,
                ])->values()->all(),
            ];
        })->values()->all();

        return [
            'data' => $data,
            'meta' => [
                'parent' => [
                    'kode_bps' => (string) $parent->kode_bps,
                    'nama' => (string) $parent->nama,
                    'tipe' => (string) $parent->tipe,
                ],
                'tahun' => $tahun,
                'data_types' => self::DATA_TYPES,
                'regions_with_registry' => count($data),
                'registry_available' => $rows->isNotEmpty(),
            ],
            'provenance' => ApiResponse::provenance(
                ProvenanceLabel::Sistem,
                null,
                $rows->max('diambil_pada'),
                '/metodologi#cakupan-data',
            ),
        ];
    }
}
