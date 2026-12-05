<?php

declare(strict_types=1);

namespace App\Domain\Wilayah\Services;

use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CoverageQueryService
{
    /** @var list<string> */
    public const DATA_TYPES = [
        'wilayah', 'apbn', 'apbd', 'program', 'kegiatan', 'paket', 'dokumen',
        'rab', 'kontrak', 'pembayaran', 'realisasi', 'penerima_manfaat',
        'transfer', 'harga_acuan',
    ];

    /**
     * Maximum number of child regions returned for a single parent. Prevents an
     * accidental 84k-row response when the parent is the national node.
     */
    private const MAX_REGIONS = 600;

    public function index(string $parentKode, int $tahun): ?array
    {
        $parent = DB::table('wilayah')->where('kode_bps', $parentKode)->first(['id', 'kode_bps', 'nama', 'tipe']);
        if ($parent === null) {
            return null;
        }

        $regions = DB::table('wilayah')
            ->where(function ($query) use ($parent): void {
                $query->where('parent_id', $parent->id)->orWhere('id', $parent->id);
            })
            ->orderBy('kode_bps')
            ->limit(self::MAX_REGIONS)
            ->get(['id', 'kode_bps', 'nama', 'tipe']);

        $rowsByWilayah = DB::table('coverage_registry')
            ->where('tahun', $tahun)
            ->whereIn('wilayah_id', $regions->pluck('id')->all())
            ->get([
                'wilayah_id', 'jenis_data', 'total_available', 'total_expected',
                'coverage_pct', 'status', 'sumber_url', 'diambil_pada', 'catatan_batasan',
            ])
            ->groupBy('wilayah_id');

        $data = $regions->map(function (object $region) use ($rowsByWilayah): array {
            /** @var Collection<int, object> $regionRows */
            $regionRows = $rowsByWilayah->get($region->id, collect());
            $byType = $regionRows->keyBy('jenis_data');

            $items = [];
            foreach (self::DATA_TYPES as $jenisData) {
                $row = $byType->get($jenisData);
                $items[] = $row === null
                    ? $this->pendingItem($jenisData)
                    : [
                        'jenis_data' => (string) $row->jenis_data,
                        'total_available' => (int) $row->total_available,
                        'total_expected' => $row->total_expected !== null ? (int) $row->total_expected : null,
                        'coverage_pct' => $row->coverage_pct !== null ? (string) $row->coverage_pct : null,
                        'status' => (string) $row->status,
                        'sumber_url' => $row->sumber_url !== null ? (string) $row->sumber_url : null,
                        'diambil_pada' => $row->diambil_pada !== null ? (string) $row->diambil_pada : null,
                        'catatan_batasan' => $row->catatan_batasan !== null ? (string) $row->catatan_batasan : null,
                    ];
            }

            return [
                'wilayah' => [
                    'kode_bps' => (string) $region->kode_bps,
                    'nama' => (string) $region->nama,
                    'tipe' => (string) $region->tipe,
                ],
                'items' => $items,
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
                'regions_with_registry' => $rowsByWilayah->count(),
                'registry_available' => $rowsByWilayah->isNotEmpty(),
                'region_limit' => self::MAX_REGIONS,
            ],
            'provenance' => ApiResponse::provenance(
                ProvenanceLabel::Sistem,
                null,
                $rowsByWilayah->flatten(1)->max('diambil_pada'),
                '/metodologi#cakupan-data',
            ),
        ];
    }

    /**
     * Shape used for regions/data types with no stored registry row. Values stay
     * null or zero-with-explicit-status, never a fabricated percentage.
     *
     * @return array<string, mixed>
     */
    private function pendingItem(string $jenisData): array
    {
        return [
            'jenis_data' => $jenisData,
            'total_available' => 0,
            'total_expected' => null,
            'coverage_pct' => null,
            'status' => 'belum_diproses',
            'sumber_url' => null,
            'diambil_pada' => null,
            'catatan_batasan' => 'Belum ada ingestion terverifikasi untuk wilayah dan jenis data ini.',
        ];
    }
}
