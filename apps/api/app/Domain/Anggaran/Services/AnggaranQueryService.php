<?php

declare(strict_types=1);

namespace App\Domain\Anggaran\Services;

use App\Domain\Anggaran\Models\Kegiatan;
use App\Domain\Anggaran\Models\PenerimaManfaat;
use App\Domain\Anggaran\Models\Program;
use App\Domain\Shared\Enums\JenisKegiatan;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Support\DomainValueFormatter;
use App\Domain\Wilayah\Services\WilayahQueryService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class AnggaranQueryService
{
    /**
     * Allowed activity types for Moda Anggaran (strictly excluding proyek, hibah, and bansos).
     *
     * @var list<string>
     */
    public const ANGGARAN_JENIS = [
        JenisKegiatan::Operasional->value,
        JenisKegiatan::Gaji->value,
        JenisKegiatan::Perjalanan->value,
    ];

    /**
     * Allowed activity types for Moda Penerima Manfaat (Lapis 6-7 only).
     *
     * @var list<string>
     */
    public const PENERIMA_KEGIATAN_JENIS = [
        JenisKegiatan::Hibah->value,
        JenisKegiatan::Bansos->value,
    ];

    /**
     * Allowed recipient categories matching chk_penerima_manfaat_jenis.
     *
     * @var list<string>
     */
    public const JENIS_PENERIMA = [
        'rt',
        'rw',
        'kelompok',
        'individu_anonim',
        'lembaga',
    ];

    public const CATATAN_MODA_PENERIMA = 'Bantuan operasional RT/RW, hibah, dan bansos ditampilkan di Moda Penerima Manfaat, bukan di peta proyek.';

    public function __construct(
        private readonly WilayahQueryService $wilayahQueryService,
    ) {}

    /**
     * Format parent program block shared by Moda Anggaran and Moda Penerima Manfaat rows.
     *
     * @return array{
     *     kode: string,
     *     nama: string,
     *     tahun: int,
     *     level_pembelanjaan: string,
     *     sumber_dana: ?array{kode: string, nama: string},
     * }|null
     */
    public static function formatProgram(?Program $program): ?array
    {
        if ($program === null) {
            return null;
        }

        return [
            'kode' => (string) $program->kode,
            'nama' => (string) $program->nama,
            'tahun' => (int) $program->tahun,
            'level_pembelanjaan' => $program->level_pembelanjaan->value,
            'sumber_dana' => $program->sumberDana !== null ? [
                'kode' => (string) $program->sumberDana->kode,
                'nama' => (string) $program->sumberDana->nama,
            ] : null,
        ];
    }

    /**
     * Format row-level provenance metadata consistently.
     *
     * @return array{label: string, sumber_url: ?string, diambil_pada: ?string}
     */
    public static function formatItemProvenance(
        ProvenanceLabel $label,
        string $sumberUrl,
        ?CarbonInterface $diambilPada,
    ): array {
        return [
            'label' => $label->value,
            'sumber_url' => $sumberUrl !== '' ? $sumberUrl : null,
            'diambil_pada' => $diambilPada?->toIso8601String(),
        ];
    }

    /**
     * Paginate non-project operational spending (operasional, gaji, perjalanan) and compute per-jenis summary.
     *
     * @param  array{
     *     wilayah?: ?string,
     *     tahun?: ?int,
     *     jenis?: ?string,
     *     instansi_id?: ?int,
     *     dana?: ?string,
     * }  $filters
     * @return array{
     *     paginator: LengthAwarePaginator,
     *     ringkasan: array{
     *         total_kegiatan: int,
     *         total_pagu: string,
     *         total_realisasi: ?string,
     *         per_jenis: array<string, array{total_kegiatan: int, total_pagu: string, total_realisasi: ?string}>,
     *     },
     *     latest_diambil_pada: ?CarbonImmutable,
     * }
     */
    public function paginateAnggaran(array $filters, int $page = 1, int $perPage = 20): array
    {
        $summaryQuery = DB::table('kegiatan');
        $this->applyAnggaranFilters($summaryQuery, $filters);

        $groupedRows = $summaryQuery
            ->selectRaw('kegiatan.jenis, COUNT(*) AS total_kegiatan, COALESCE(SUM(kegiatan.pagu), 0) AS total_pagu, SUM(kegiatan.realisasi) AS total_realisasi, MAX(kegiatan.diambil_pada) AS latest_diambil_pada')
            ->groupBy('kegiatan.jenis')
            ->get();

        $perJenis = [];
        foreach (self::ANGGARAN_JENIS as $allowedJenis) {
            $perJenis[$allowedJenis] = [
                'total_kegiatan' => 0,
                'total_pagu' => '0.00',
                'total_realisasi' => null,
            ];
        }

        $totalKegiatan = 0;
        $totalPagu = '0.00';
        $totalRealisasi = null;
        $latestTimestamp = null;

        foreach ($groupedRows as $row) {
            $jenisKey = (string) $row->jenis;
            if (! array_key_exists($jenisKey, $perJenis)) {
                continue;
            }

            $count = (int) $row->total_kegiatan;
            $pagu = DomainValueFormatter::formatDecimal($row->total_pagu) ?? '0.00';
            $realisasi = DomainValueFormatter::formatDecimal($row->total_realisasi);

            $perJenis[$jenisKey] = [
                'total_kegiatan' => $count,
                'total_pagu' => $pagu,
                'total_realisasi' => $realisasi,
            ];

            $totalKegiatan += $count;
            $totalPagu = bcadd($totalPagu, $pagu, 2);

            if ($realisasi !== null) {
                $totalRealisasi = $totalRealisasi === null
                    ? $realisasi
                    : bcadd($totalRealisasi, $realisasi, 2);
            }

            if (is_string($row->latest_diambil_pada) && $row->latest_diambil_pada !== '') {
                $parsed = CarbonImmutable::parse($row->latest_diambil_pada);
                if ($latestTimestamp === null || $parsed->greaterThan($latestTimestamp)) {
                    $latestTimestamp = $parsed;
                }
            }
        }

        $eloquentQuery = Kegiatan::query();
        $this->applyAnggaranFilters($eloquentQuery->getQuery(), $filters);

        $paginator = $eloquentQuery
            ->select('kegiatan.*')
            ->with([
                'program:id,instansi_id,wilayah_id,tahun,kode,nama,sumber_dana_id,level_pembelanjaan',
                'program.instansi:id,nama,tipe,wilayah_id',
                'program.instansi.wilayah:id,kode_bps,nama,tipe',
                'program.sumberDana:id,kode,nama',
                'program.wilayah:id,kode_bps,nama,tipe',
            ])
            ->orderByDesc('kegiatan.pagu')
            ->orderBy('kegiatan.id')
            ->paginate(perPage: $perPage, page: $page);

        return [
            'paginator' => $paginator,
            'ringkasan' => [
                'total_kegiatan' => $totalKegiatan,
                'total_pagu' => $totalPagu,
                'total_realisasi' => $totalRealisasi,
                'per_jenis' => $perJenis,
            ],
            'latest_diambil_pada' => $latestTimestamp,
        ];
    }

    /**
     * Paginate Lapis 6-7 beneficiary records strictly linked to hibah/bansos activities.
     *
     * @param  array{
     *     wilayah?: ?string,
     *     tahun?: ?int,
     *     jenis_penerima?: ?string,
     *     periode?: ?string,
     * }  $filters
     * @return array{
     *     paginator: LengthAwarePaginator,
     *     ringkasan: array{
     *         total_penerima_rows: int,
     *         total_jumlah_penerima: int,
     *         total_nilai: string,
     *         catatan_moda: string,
     *     },
     *     latest_diambil_pada: ?CarbonImmutable,
     * }
     */
    public function paginatePenerimaManfaat(array $filters, int $page = 1, int $perPage = 20): array
    {
        $summaryQuery = DB::table('penerima_manfaat');
        $this->applyPenerimaManfaatFilters($summaryQuery, $filters);

        $summaryRow = $summaryQuery
            ->selectRaw('COUNT(*) AS total_penerima_rows, COALESCE(SUM(penerima_manfaat.jumlah_penerima), 0) AS total_jumlah_penerima, COALESCE(SUM(penerima_manfaat.nilai), 0) AS total_nilai, MAX(penerima_manfaat.diambil_pada) AS latest_diambil_pada')
            ->first();

        $latestTimestamp = null;
        if ($summaryRow !== null && is_string($summaryRow->latest_diambil_pada) && $summaryRow->latest_diambil_pada !== '') {
            $latestTimestamp = CarbonImmutable::parse($summaryRow->latest_diambil_pada);
        }

        $eloquentQuery = PenerimaManfaat::query();
        $this->applyPenerimaManfaatFilters($eloquentQuery->getQuery(), $filters);

        $paginator = $eloquentQuery
            ->select('penerima_manfaat.*')
            ->with([
                'wilayah:id,kode_bps,nama,tipe',
                'kegiatan:id,program_id,kode,nama,jenis',
                'kegiatan.program:id,instansi_id,sumber_dana_id,kode,nama,tahun,level_pembelanjaan',
                'kegiatan.program.sumberDana:id,kode,nama',
                'kegiatan.program.instansi:id,nama',
            ])
            ->orderByDesc('penerima_manfaat.nilai')
            ->orderBy('penerima_manfaat.id')
            ->paginate(perPage: $perPage, page: $page);

        return [
            'paginator' => $paginator,
            'ringkasan' => [
                'total_penerima_rows' => (int) ($summaryRow->total_penerima_rows ?? 0),
                'total_jumlah_penerima' => (int) ($summaryRow->total_jumlah_penerima ?? 0),
                'total_nilai' => DomainValueFormatter::formatDecimal($summaryRow->total_nilai ?? '0') ?? '0.00',
                'catatan_moda' => self::CATATAN_MODA_PENERIMA,
            ],
            'latest_diambil_pada' => $latestTimestamp,
        ];
    }

    /**
     * @param  array{
     *     wilayah?: ?string,
     *     tahun?: ?int,
     *     jenis?: ?string,
     *     instansi_id?: ?int,
     *     dana?: ?string,
     * }  $filters
     */
    private function applyAnggaranFilters(QueryBuilder $query, array $filters): void
    {
        $query
            ->join('program', 'program.id', '=', 'kegiatan.program_id')
            ->join('instansi', 'instansi.id', '=', 'program.instansi_id')
            ->join('sumber_dana', 'sumber_dana.id', '=', 'program.sumber_dana_id')
            ->leftJoin('wilayah', 'wilayah.id', '=', 'program.wilayah_id')
            ->whereIn('kegiatan.jenis', self::ANGGARAN_JENIS);

        $wilayahKode = $filters['wilayah'] ?? null;
        $scopeMode = $filters['scope'] ?? 'subtree';
        if ($wilayahKode !== null && $wilayahKode !== '') {
            if (! WilayahQueryService::isValidKodeBps($wilayahKode)) {
                $query->whereRaw('1 = 0');
            } elseif ($scopeMode === 'direct') {
                $query->where(static function (QueryBuilder $scope) use ($wilayahKode): void {
                    $scope->whereRaw('program.wilayah_id = (SELECT id FROM wilayah WHERE kode_bps = ? LIMIT 1)', [$wilayahKode])
                        ->orWhere(static function (QueryBuilder $fallback) use ($wilayahKode): void {
                            $fallback->whereNull('program.wilayah_id')
                                ->whereRaw('instansi.wilayah_id = (SELECT id FROM wilayah WHERE kode_bps = ? LIMIT 1)', [$wilayahKode]);
                        });
                    if ($wilayahKode === '00') {
                        $scope->orWhere('program.level_pembelanjaan', 'pusat');
                    }
                });
            } elseif ($wilayahKode !== '00') {
                $subtreeSql = <<<'SQL'
                    WITH RECURSIVE descendants AS (
                        SELECT id, 0 AS depth FROM wilayah WHERE kode_bps = ?
                        UNION ALL
                        SELECT w.id, d.depth + 1 FROM wilayah w INNER JOIN descendants d ON w.parent_id = d.id WHERE d.depth < 10
                    )
                    SELECT id FROM descendants
                SQL;

                $query->where(static function (QueryBuilder $scope) use ($subtreeSql, $wilayahKode): void {
                    $scope->whereRaw("program.wilayah_id IN ({$subtreeSql})", [$wilayahKode])
                        ->orWhere(static function (QueryBuilder $fallback) use ($subtreeSql, $wilayahKode): void {
                            $fallback->whereNull('program.wilayah_id')
                                ->whereRaw("instansi.wilayah_id IN ({$subtreeSql})", [$wilayahKode]);
                        });
                });
            }
        }

        if (isset($filters['tahun'])) {
            $query->where('program.tahun', $filters['tahun']);
        }

        if (! empty($filters['jenis'])) {
            $query->where('kegiatan.jenis', $filters['jenis']);
        }

        if (isset($filters['instansi_id'])) {
            $query->where('program.instansi_id', $filters['instansi_id']);
        }

        $dana = $filters['dana'] ?? null;
        if ($dana !== null && $dana !== '') {
            $query->whereRaw('UPPER(sumber_dana.kode) = ?', [strtoupper($dana)]);
        }
    }

    /**
     * @param  array{
     *     wilayah?: ?string,
     *     tahun?: ?int,
     *     jenis_penerima?: ?string,
     *     periode?: ?string,
     * }  $filters
     */
    private function applyPenerimaManfaatFilters(QueryBuilder $query, array $filters): void
    {
        $query
            ->join('kegiatan', 'kegiatan.id', '=', 'penerima_manfaat.kegiatan_id')
            ->join('program', 'program.id', '=', 'kegiatan.program_id')
            ->join('instansi', 'instansi.id', '=', 'program.instansi_id')
            ->join('sumber_dana', 'sumber_dana.id', '=', 'program.sumber_dana_id')
            ->join('wilayah', 'wilayah.id', '=', 'penerima_manfaat.wilayah_id')
            ->whereIn('kegiatan.jenis', self::PENERIMA_KEGIATAN_JENIS);

        $wilayahKode = $filters['wilayah'] ?? null;
        $scopeMode = $filters['scope'] ?? 'subtree';
        if ($wilayahKode !== null && $wilayahKode !== '') {
            if (! WilayahQueryService::isValidKodeBps($wilayahKode)) {
                $query->whereRaw('1 = 0');
            } elseif ($scopeMode === 'direct') {
                $query->whereRaw(
                    'penerima_manfaat.wilayah_id = (SELECT id FROM wilayah WHERE kode_bps = ? LIMIT 1)',
                    [$wilayahKode]
                );
            } elseif ($wilayahKode !== '00') {
                $query->whereRaw(
                    <<<'SQL'
                        penerima_manfaat.wilayah_id IN (
                            WITH RECURSIVE descendants AS (
                                SELECT id, 0 AS depth FROM wilayah WHERE kode_bps = ?
                                UNION ALL
                                SELECT w.id, d.depth + 1 FROM wilayah w INNER JOIN descendants d ON w.parent_id = d.id WHERE d.depth < 10
                            )
                            SELECT id FROM descendants
                        )
                    SQL,
                    [$wilayahKode]
                );
            }
        }

        if (isset($filters['tahun'])) {
            $query->where('program.tahun', $filters['tahun']);
        }

        if (! empty($filters['jenis_penerima'])) {
            $query->where('penerima_manfaat.jenis_penerima', $filters['jenis_penerima']);
        }

        $periode = $filters['periode'] ?? null;
        if ($periode !== null && $periode !== '') {
            $query->where('penerima_manfaat.periode', $periode);
        }
    }
}
