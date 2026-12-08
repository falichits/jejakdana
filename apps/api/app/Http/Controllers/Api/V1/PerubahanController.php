<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pipeline\Models\Snapshot;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use App\Domain\Shared\Support\DomainValueFormatter;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PerubahanController extends Controller
{
    public function forPaket(string $publicId): JsonResponse
    {
        if (! DomainValueFormatter::isValidUuid($publicId)) {
            return ApiResponse::error('Paket tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $paket = Paket::query()
            ->where('public_id', strtolower($publicId))
            ->first(['id', 'public_id', 'kode_paket', 'nama', 'sumber_url', 'terakhir_dilihat']);

        if ($paket === null) {
            return ApiResponse::error('Paket tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $snapshots = Snapshot::query()
            ->where('paket_id', $paket->id)
            ->orderByDesc('diambil_pada')
            ->orderByDesc('id')
            ->get();

        $items = $snapshots->map(static fn (Snapshot $snap): array => [
            'snapshot_id' => (int) $snap->id,
            'hash_konten' => (string) $snap->hash_konten,
            'changed_fields' => $snap->changed_fields ?? [],
            'diff' => $snap->diff,
            'diambil_pada' => $snap->diambil_pada?->toIso8601String(),
            'arsip_url' => "/api/v1/arsip/{$snap->id}",
        ])->values()->all();

        return ApiResponse::success(
            $items,
            [
                'paket' => [
                    'public_id' => (string) $paket->public_id,
                    'kode_paket' => (string) $paket->kode_paket,
                    'nama' => (string) $paket->nama,
                ],
                'total' => count($items),
            ],
            ApiResponse::provenance(
                ProvenanceLabel::Portal,
                $paket->sumber_url,
                $paket->terakhir_dilihat?->toIso8601String(),
            ),
        );
    }

    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(50, (int) $request->query('per_page', 20)));
        $page = max(1, (int) $request->query('page', 1));
        $wilayahKode = trim((string) $request->query('wilayah', ''));
        $field = trim((string) $request->query('field', ''));
        $tahun = $request->query('tahun');

        $query = DB::table('snapshot as s')
            ->join('paket as p', 'p.id', '=', 's.paket_id')
            ->leftJoin('wilayah as w', 'w.id', '=', 'p.wilayah_id')
            ->whereNotNull('s.diff')
            ->orderByDesc('s.diambil_pada')
            ->orderByDesc('s.id');

        if ($wilayahKode !== '') {
            if (preg_match('/^[0-9]{2,10}\z/', $wilayahKode) !== 1) {
                return ApiResponse::error('Format kode_bps wilayah tidak valid.', 422, 'VALIDATION_ERROR');
            }
            $query->where('w.kode_bps', 'like', $wilayahKode.'%');
        }

        if ($tahun !== null && $tahun !== '' && ctype_digit((string) $tahun)) {
            $query->where('p.tahun', (int) $tahun);
        }

        if ($field !== '' && preg_match('/^[a-z0-9_]{1,40}\z/', $field) === 1) {
            $query->whereRaw('? = ANY(s.changed_fields)', [$field]);
        }

        $total = (int) (clone $query)->count('s.id');
        $rows = $query
            ->forPage($page, $perPage)
            ->get([
                's.id as snapshot_id',
                's.hash_konten',
                's.diff',
                's.changed_fields',
                's.diambil_pada',
                'p.public_id as paket_public_id',
                'p.kode_paket',
                'p.nama as paket_nama',
                'p.tahun',
                'w.kode_bps as wilayah_kode',
                'w.nama as wilayah_nama',
            ]);

        $items = $rows->map(static function (object $row): array {
            $changedFields = [];
            if (is_string($row->changed_fields) && $row->changed_fields !== '{}') {
                $trimmed = trim($row->changed_fields, '{}');
                $changedFields = $trimmed !== '' ? array_map(static fn (string $v): string => trim($v, '"'), explode(',', $trimmed)) : [];
            }

            return [
                'snapshot_id' => (int) $row->snapshot_id,
                'paket_public_id' => (string) $row->paket_public_id,
                'kode_paket' => (string) $row->kode_paket,
                'paket_nama' => (string) $row->paket_nama,
                'tahun' => (int) $row->tahun,
                'wilayah_kode' => $row->wilayah_kode !== null ? (string) $row->wilayah_kode : null,
                'wilayah_nama' => $row->wilayah_nama !== null ? (string) $row->wilayah_nama : null,
                'hash_konten' => (string) $row->hash_konten,
                'changed_fields' => $changedFields,
                'diff' => is_string($row->diff) ? json_decode($row->diff, true) : $row->diff,
                'diambil_pada' => (string) $row->diambil_pada,
                'arsip_url' => "/api/v1/arsip/{$row->snapshot_id}",
            ];
        })->values()->all();

        return ApiResponse::success(
            $items,
            [
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'last_page' => max(1, (int) ceil($total / $perPage)),
                ],
                'filters_applied' => array_filter([
                    'wilayah' => $wilayahKode !== '' ? $wilayahKode : null,
                    'field' => $field !== '' ? $field : null,
                    'tahun' => $tahun !== null && $tahun !== '' ? (int) $tahun : null,
                ], static fn (mixed $v): bool => $v !== null),
            ],
            ApiResponse::provenance(ProvenanceLabel::Portal),
        );
    }
}
