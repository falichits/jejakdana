<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use App\Domain\Wilayah\Models\Wilayah;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EksporController extends Controller
{
    private const MAX_EXPORT_ROWS = 5000;

    public function export(string $kodeBps, string $tahun, string $format): StreamedResponse|JsonResponse
    {
        if (preg_match('/^[0-9]{2,10}\z/', $kodeBps) !== 1) {
            return ApiResponse::error('Wilayah tidak ditemukan.', 404, 'NOT_FOUND');
        }

        if (! ctype_digit($tahun) || (int) $tahun < 2000 || (int) $tahun > 2100) {
            return ApiResponse::error('Tahun anggaran tidak valid.', 422, 'VALIDATION_ERROR');
        }

        $format = strtolower($format);
        if (! in_array($format, ['csv', 'json'], true)) {
            return ApiResponse::error('Format ekspor hanya mendukung csv atau json.', 422, 'VALIDATION_ERROR');
        }

        $wilayah = Wilayah::query()->where('kode_bps', $kodeBps)->first(['id', 'kode_bps', 'nama', 'tipe']);
        if ($wilayah === null) {
            return ApiResponse::error('Wilayah tidak ditemukan.', 404, 'NOT_FOUND');
        }

        $tahunInt = (int) $tahun;
        $rows = DB::select(
            <<<'SQL'
                WITH RECURSIVE subtree AS (
                    SELECT id, 0 AS depth FROM wilayah WHERE kode_bps = ?
                    UNION ALL
                    SELECT w.id, s.depth + 1 FROM wilayah w INNER JOIN subtree s ON w.parent_id = s.id WHERE s.depth < 10
                )
                SELECT
                    p.public_id,
                    p.kode_paket,
                    p.kode_rup,
                    p.lpse_kode,
                    p.tahun,
                    p.nama,
                    p.jenis,
                    p.metode,
                    p.status,
                    p.pagu,
                    p.hps,
                    p.nilai_kontrak,
                    p.satker,
                    p.lokasi_text,
                    p.presisi_lokasi,
                    p.provenance_label,
                    p.sumber_url,
                    w.kode_bps AS wilayah_kode,
                    w.nama AS wilayah_nama,
                    i.nama AS instansi_nama,
                    sd.kode AS sumber_dana_kode
                FROM paket p
                LEFT JOIN wilayah w ON w.id = p.wilayah_id
                LEFT JOIN instansi i ON i.id = p.instansi_id
                LEFT JOIN sumber_dana sd ON sd.id = p.sumber_dana_id
                WHERE p.tahun = ? AND p.wilayah_id IN (SELECT id FROM subtree)
                ORDER BY p.pagu DESC NULLS LAST, p.id ASC
                LIMIT ?
            SQL,
            [$kodeBps, $tahunInt, self::MAX_EXPORT_ROWS],
        );

        $filename = "jejakdana-{$kodeBps}-{$tahunInt}.{$format}";

        if ($format === 'json') {
            $data = array_map(static fn (object $r): array => [
                'public_id' => (string) $r->public_id,
                'kode_paket' => (string) $r->kode_paket,
                'kode_rup' => $r->kode_rup !== null ? (string) $r->kode_rup : null,
                'lpse_kode' => (string) $r->lpse_kode,
                'tahun' => (int) $r->tahun,
                'nama' => (string) $r->nama,
                'jenis' => (string) $r->jenis,
                'metode' => (string) $r->metode,
                'status' => (string) $r->status,
                'pagu' => $r->pagu !== null ? (string) $r->pagu : null,
                'hps' => $r->hps !== null ? (string) $r->hps : null,
                'nilai_kontrak' => $r->nilai_kontrak !== null ? (string) $r->nilai_kontrak : null,
                'satker' => $r->satker !== null ? (string) $r->satker : null,
                'lokasi_text' => $r->lokasi_text !== null ? (string) $r->lokasi_text : null,
                'presisi_lokasi' => (string) $r->presisi_lokasi,
                'wilayah_kode' => $r->wilayah_kode !== null ? (string) $r->wilayah_kode : null,
                'wilayah_nama' => $r->wilayah_nama !== null ? (string) $r->wilayah_nama : null,
                'instansi_nama' => $r->instansi_nama !== null ? (string) $r->instansi_nama : null,
                'sumber_dana' => $r->sumber_dana_kode !== null ? (string) $r->sumber_dana_kode : null,
                'provenance_label' => (string) $r->provenance_label,
                'sumber_url' => $r->sumber_url !== null ? (string) $r->sumber_url : null,
            ], $rows);

            return ApiResponse::success(
                $data,
                [
                    'wilayah' => [
                        'kode_bps' => (string) $wilayah->kode_bps,
                        'nama' => (string) $wilayah->nama,
                        'tipe' => (string) $wilayah->tipe,
                    ],
                    'tahun' => $tahunInt,
                    'total' => count($data),
                    'max_rows' => self::MAX_EXPORT_ROWS,
                ],
                ApiResponse::provenance(ProvenanceLabel::Portal),
            )->header('Content-Disposition', "attachment; filename=\"{$filename}\"");
        }

        return response()->streamDownload(static function () use ($rows): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fputcsv($out, [
                'public_id', 'kode_paket', 'kode_rup', 'lpse_kode', 'tahun', 'nama', 'jenis', 'metode', 'status',
                'pagu', 'hps', 'nilai_kontrak', 'satker', 'lokasi_text', 'wilayah_kode', 'wilayah_nama',
                'instansi_nama', 'sumber_dana', 'provenance_label', 'sumber_url',
            ]);
            foreach ($rows as $r) {
                fputcsv($out, array_map(static fn (mixed $v): string => self::neutralizeCsvCell($v), [
                    $r->public_id,
                    $r->kode_paket,
                    $r->kode_rup ?? '',
                    $r->lpse_kode,
                    $r->tahun,
                    $r->nama,
                    $r->jenis,
                    $r->metode,
                    $r->status,
                    $r->pagu ?? '',
                    $r->hps ?? '',
                    $r->nilai_kontrak ?? '',
                    $r->satker ?? '',
                    $r->lokasi_text ?? '',
                    $r->wilayah_kode ?? '',
                    $r->wilayah_nama ?? '',
                    $r->instansi_nama ?? '',
                    $r->sumber_dana_kode ?? '',
                    $r->provenance_label,
                    $r->sumber_url ?? '',
                ]));
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private static function neutralizeCsvCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$str;
        }

        return $str;
    }
}
