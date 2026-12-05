<?php

declare(strict_types=1);

namespace App\Domain\Pengadaan\Services;

use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\ApiResponse;
use Illuminate\Support\Facades\DB;

/** Matches and reads package RAB lines against same-area, same-year, same-unit reference prices. */
class RabMatcherService
{
    private const FUZZY_MATCH_THRESHOLD = 0.55;

    private const DEFAULT_TOLERANCE_PERCENT = 15.00;

    /** @var list<string> */
    private const ALLOWED_REFERENCE_KINDS = ['shbj_daerah', 'e_katalog'];

    /**
     * Read persisted RAB comparisons in a single read-only query without N+1 or DB writes.
     *
     * @return array{items: list<array<string, mixed>>, matched_count: int, unmatched_count: int}
     */
    public function getPackageComparison(int $paketId): array
    {
        $paket = DB::table('paket')->where('id', $paketId)->first(['id', 'wilayah_id', 'tahun']);
        if ($paket === null) {
            return ['items' => [], 'matched_count' => 0, 'unmatched_count' => 0];
        }

        $rows = DB::table('rab_item as ri')
            ->leftJoin('rab_perbandingan as rp', 'rp.rab_item_id', '=', 'ri.id')
            ->leftJoin('harga_acuan as ha', function ($join) use ($paket): void {
                $join->on('ha.id', '=', 'rp.harga_acuan_id')
                    ->where('ha.wilayah_id', '=', $paket->wilayah_id)
                    ->where('ha.tahun', '=', $paket->tahun)
                    ->whereColumn('ha.satuan', '=', 'ri.satuan')
                    ->whereIn('ha.jenis_acuan', self::ALLOWED_REFERENCE_KINDS);
            })
            ->where('ri.paket_id', $paketId)
            ->orderBy('ri.id')
            ->get([
                'ri.id',
                'ri.kode',
                'ri.uraian',
                'ri.satuan',
                'ri.volume',
                'ri.harga_satuan',
                'ri.jumlah',
                'ri.provenance_label',
                'rp.id as comparison_id',
                'rp.match_method',
                'rp.match_score',
                'rp.selisih_rupiah',
                'rp.selisih_pct',
                'rp.toleransi_pct',
                'rp.di_atas_acuan',
                'ha.id as reference_id',
                'ha.kode as reference_code',
                'ha.uraian as reference_description',
                'ha.satuan as reference_unit',
                'ha.harga as reference_price',
                'ha.jenis_acuan',
                'ha.sumber_url',
                'ha.diambil_pada',
            ]);

        $items = [];
        $matchedCount = 0;

        foreach ($rows as $row) {
            $hasComparison = $row->comparison_id !== null && $row->reference_id !== null;
            if ($hasComparison) {
                $matchedCount++;
            }

            $items[] = [
                'id' => (int) $row->id,
                'kode' => $row->kode !== null ? (string) $row->kode : null,
                'uraian' => (string) $row->uraian,
                'satuan' => (string) $row->satuan,
                'volume' => (string) $row->volume,
                'harga_satuan' => (string) $row->harga_satuan,
                'jumlah' => (string) $row->jumlah,
                'provenance' => ApiResponse::provenance((string) $row->provenance_label),
                'perbandingan' => $hasComparison
                    ? $this->formatComparison($row)
                    : $this->unmatchedComparison(),
            ];
        }

        return [
            'items' => $items,
            'matched_count' => $matchedCount,
            'unmatched_count' => count($items) - $matchedCount,
        ];
    }

    /**
     * Match and persist comparisons for every RAB item in a package (for CLI/pipeline jobs).
     *
     * @return array{items: list<array<string, mixed>>, matched_count: int, unmatched_count: int}
     */
    public function comparePackage(int $paketId): array
    {
        return DB::transaction(function () use ($paketId): array {
            $paket = DB::table('paket')->where('id', $paketId)->first(['id', 'wilayah_id', 'tahun']);
            if ($paket === null) {
                return ['items' => [], 'matched_count' => 0, 'unmatched_count' => 0];
            }

            DB::statement(sprintf('SET LOCAL pg_trgm.similarity_threshold = %.2F', self::FUZZY_MATCH_THRESHOLD));

            $rabItems = DB::table('rab_item')
                ->where('paket_id', $paketId)
                ->orderBy('id')
                ->get(['id', 'kode', 'uraian', 'uraian_normalized', 'satuan', 'volume', 'harga_satuan', 'jumlah', 'provenance_label']);

            $existingByRabId = DB::table('rab_perbandingan as rp')
                ->join('harga_acuan as ha', 'ha.id', '=', 'rp.harga_acuan_id')
                ->whereIn('rp.rab_item_id', $rabItems->pluck('id')->all())
                ->where('ha.wilayah_id', $paket->wilayah_id)
                ->where('ha.tahun', $paket->tahun)
                ->whereIn('ha.jenis_acuan', self::ALLOWED_REFERENCE_KINDS)
                ->get([
                    'rp.rab_item_id', 'rp.id as comparison_id', 'rp.match_method', 'rp.match_score',
                    'rp.selisih_rupiah', 'rp.selisih_pct', 'rp.toleransi_pct', 'rp.di_atas_acuan',
                    'ha.id as reference_id', 'ha.kode as reference_code', 'ha.uraian as reference_description',
                    'ha.satuan as reference_unit', 'ha.harga as reference_price', 'ha.jenis_acuan',
                    'ha.sumber_url', 'ha.diambil_pada',
                ])
                ->keyBy('rab_item_id');

            $items = [];
            $matchedCount = 0;

            foreach ($rabItems as $rab) {
                $comparison = $existingByRabId->get($rab->id);
                if ($comparison !== null && (string) $comparison->reference_unit !== (string) $rab->satuan) {
                    $comparison = null;
                }

                if ($comparison === null && $paket->wilayah_id !== null) {
                    $match = $this->findReference($rab, (int) $paket->wilayah_id, (int) $paket->tahun);
                    if ($match !== null) {
                        $comparison = $this->persistComparison($rab, $match);
                    }
                }

                if ($comparison !== null) {
                    $matchedCount++;
                }

                $items[] = [
                    'id' => (int) $rab->id,
                    'kode' => $rab->kode !== null ? (string) $rab->kode : null,
                    'uraian' => (string) $rab->uraian,
                    'satuan' => (string) $rab->satuan,
                    'volume' => (string) $rab->volume,
                    'harga_satuan' => (string) $rab->harga_satuan,
                    'jumlah' => (string) $rab->jumlah,
                    'provenance' => ApiResponse::provenance((string) $rab->provenance_label),
                    'perbandingan' => $comparison === null
                        ? $this->unmatchedComparison()
                        : $this->formatComparison($comparison),
                ];
            }

            return [
                'items' => $items,
                'matched_count' => $matchedCount,
                'unmatched_count' => count($items) - $matchedCount,
            ];
        });
    }

    private function findReference(object $rab, int $wilayahId, int $tahun): ?object
    {
        $base = DB::table('harga_acuan')
            ->where('wilayah_id', $wilayahId)
            ->where('tahun', $tahun)
            ->where('satuan', $rab->satuan)
            ->whereIn('jenis_acuan', self::ALLOWED_REFERENCE_KINDS);

        if ($rab->kode !== null && trim((string) $rab->kode) !== '') {
            $exact = (clone $base)
                ->where('kode', trim((string) $rab->kode))
                ->orderByRaw("CASE WHEN jenis_acuan = 'shbj_daerah' THEN 0 ELSE 1 END ASC")
                ->orderByDesc('id')
                ->first();
            if ($exact !== null) {
                $exact->match_method = 'kode_eksak';
                $exact->match_score = '1.000';

                return $exact;
            }
        }

        $normalizedDescription = (string) ($rab->uraian_normalized ?? $rab->uraian);
        $fuzzy = (clone $base)
            ->select('*')
            ->selectRaw('similarity(uraian_normalized, ?) AS match_score', [$normalizedDescription])
            ->whereRaw('uraian_normalized % ?', [$normalizedDescription])
            ->whereRaw('similarity(uraian_normalized, ?) >= ?', [$normalizedDescription, self::FUZZY_MATCH_THRESHOLD])
            ->orderByRaw("CASE WHEN jenis_acuan = 'shbj_daerah' THEN 0 ELSE 1 END ASC")
            ->orderByDesc('match_score')
            ->orderBy('id')
            ->first();

        if ($fuzzy !== null) {
            $fuzzy->match_method = 'trigram_auto';
        }

        return $fuzzy;
    }

    private function persistComparison(object $rab, object $reference): object
    {
        $rabPrice = (string) $rab->harga_satuan;
        $referencePrice = (string) $reference->harga;
        $difference = bcsub($rabPrice, $referencePrice, 2);
        $differencePercent = bccomp($referencePrice, '0', 2) > 0
            ? bcdiv(bcmul($difference, '100', 4), $referencePrice, 2)
            : '0.00';
        $tolerance = number_format(self::DEFAULT_TOLERANCE_PERCENT, 2, '.', '');
        $aboveTolerance = bccomp($differencePercent, $tolerance, 2) > 0;

        DB::table('rab_perbandingan')->upsert([[
            'rab_item_id' => $rab->id,
            'harga_acuan_id' => $reference->id,
            'ekatalog_acuan_id' => null,
            'match_method' => $reference->match_method,
            'match_score' => $reference->match_score,
            'selisih_rupiah' => $difference,
            'selisih_pct' => $differencePercent,
            'toleransi_pct' => $tolerance,
            'di_atas_acuan' => $aboveTolerance,
            'dihitung_pada' => now(),
        ]], ['rab_item_id'], [
            'harga_acuan_id', 'ekatalog_acuan_id', 'match_method', 'match_score',
            'selisih_rupiah', 'selisih_pct', 'toleransi_pct', 'di_atas_acuan', 'dihitung_pada',
        ]);

        return DB::table('rab_perbandingan as rp')
            ->join('harga_acuan as ha', 'ha.id', '=', 'rp.harga_acuan_id')
            ->where('rp.rab_item_id', $rab->id)
            ->first([
                'rp.id as comparison_id', 'rp.match_method', 'rp.match_score',
                'rp.selisih_rupiah', 'rp.selisih_pct', 'rp.toleransi_pct', 'rp.di_atas_acuan',
                'ha.id as reference_id', 'ha.kode as reference_code', 'ha.uraian as reference_description',
                'ha.satuan as reference_unit', 'ha.harga as reference_price', 'ha.jenis_acuan',
                'ha.sumber_url', 'ha.diambil_pada',
            ]);
    }

    /** @return array<string, mixed> */
    private function formatComparison(object $comparison): array
    {
        $above = (bool) $comparison->di_atas_acuan;
        $label = $comparison->jenis_acuan === 'shbj_daerah'
            ? ProvenanceLabel::Resmi
            : ProvenanceLabel::Portal;

        return [
            'status' => $above ? 'di_atas_acuan' : 'dalam_toleransi',
            'match_method' => (string) $comparison->match_method,
            'match_score' => $comparison->match_score !== null ? (string) $comparison->match_score : null,
            'harga_acuan' => (string) $comparison->reference_price,
            'jenis_acuan' => (string) $comparison->jenis_acuan,
            'uraian_acuan' => (string) $comparison->reference_description,
            'satuan_acuan' => (string) $comparison->reference_unit,
            'selisih_rupiah' => (string) $comparison->selisih_rupiah,
            'selisih_pct' => (string) $comparison->selisih_pct,
            'toleransi_pct' => (string) $comparison->toleransi_pct,
            'sumber_url' => (string) $comparison->sumber_url,
            'diambil_pada' => (string) $comparison->diambil_pada,
            'provenance' => ApiResponse::provenance($label, (string) $comparison->sumber_url, (string) $comparison->diambil_pada),
        ];
    }

    /** @return array<string, mixed> */
    private function unmatchedComparison(): array
    {
        return [
            'status' => 'belum_ada_acuan',
            'match_method' => null,
            'match_score' => null,
            'harga_acuan' => null,
            'jenis_acuan' => null,
            'uraian_acuan' => null,
            'satuan_acuan' => null,
            'selisih_rupiah' => null,
            'selisih_pct' => null,
            'toleransi_pct' => null,
            'sumber_url' => null,
            'diambil_pada' => null,
            'provenance' => ApiResponse::provenance(ProvenanceLabel::BelumTersedia),
        ];
    }
}
