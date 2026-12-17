<?php

declare(strict_types=1);

namespace App\Domain\Pengadaan\Services;

use App\Domain\Anggaran\Models\SumberDana;
use App\Domain\Pengadaan\Models\Dokumen;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use App\Domain\Shared\Enums\TingkatTemuan;
use App\Domain\Shared\Support\DomainValueFormatter;
use App\Domain\Wilayah\Services\WilayahQueryService;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class PaketQueryService
{
    /**
     * @var list<string>
     */
    public const VALID_SORTS = [
        'pagu_desc',
        'pagu_asc',
        'terbaru',
        'tenggat_asc',
    ];

    /**
     * @var array<string, string>
     */
    private const REQUIRED_DOKUMEN_PLACEHOLDERS = [
        'kontrak' => 'Dokumen Kontrak',
        'rab' => 'Rincian Anggaran Biaya (RAB)',
    ];

    public function __construct(
        private readonly WilayahQueryService $wilayahQueryService,
    ) {}

    /**
     * Resolve effective funding source from direct assignment or parent program fallback.
     */
    public static function resolveSumberDana(Paket $paket): ?SumberDana
    {
        return $paket->sumberDana ?? $paket->kegiatan?->program?->sumberDana;
    }

    /**
     * Build a consistent active-findings summary block from severity counts.
     *
     * @return array{
     *     total_active: int,
     *     highest_tingkat: ?string,
     *     prioritas_count: int,
     *     perhatian_count: int,
     *     info_count: int,
     * }
     */
    public static function buildTemuanSummary(int $prioritasCount, int $perhatianCount, int $infoCount): array
    {
        $highestTingkat = match (true) {
            $prioritasCount > 0 => TingkatTemuan::Prioritas->value,
            $perhatianCount > 0 => TingkatTemuan::Perhatian->value,
            $infoCount > 0 => TingkatTemuan::Info->value,
            default => null,
        };

        return [
            'total_active' => $prioritasCount + $perhatianCount + $infoCount,
            'highest_tingkat' => $highestTingkat,
            'prioritas_count' => $prioritasCount,
            'perhatian_count' => $perhatianCount,
            'info_count' => $infoCount,
        ];
    }

    /**
     * Merge persisted documents with explicit PPID-requestable placeholders for missing kontrak or rab.
     *
     * @param  Collection<int, Dokumen>  $persisted
     * @return array{
     *     items: list<Dokumen|array<string, mixed>>,
     *     tersedia_count: int,
     *     perlu_ppid_count: int,
     * }
     */
    public static function buildDokumenEntries(Collection $persisted): array
    {
        $items = $persisted->values()->all();
        $existingTypes = $persisted
            ->pluck('tipe')
            ->map(static fn (mixed $tipe): string => strtolower((string) $tipe))
            ->all();

        foreach (self::REQUIRED_DOKUMEN_PLACEHOLDERS as $tipe => $judul) {
            if (! in_array($tipe, $existingTypes, true)) {
                $items[] = self::buildMissingDokumenPlaceholder($tipe, $judul);
            }
        }

        $tersediaCount = 0;
        $perluPpidCount = 0;

        foreach ($items as $item) {
            $statusAkses = $item instanceof Dokumen
                ? $item->status_akses
                : StatusAksesDokumen::from((string) $item['status_akses']);

            if ($statusAkses === StatusAksesDokumen::Terbuka) {
                $tersediaCount++;
            } else {
                $perluPpidCount++;
            }
        }

        return [
            'items' => $items,
            'tersedia_count' => $tersediaCount,
            'perlu_ppid_count' => $perluPpidCount,
        ];
    }

    /**
     * Paginate procurement packages using recursive wilayah filtering, 5 URL filter pills, and deterministic sorting.
     *
     * @param  array{
     *     wilayah?: ?string,
     *     tahun?: ?int,
     *     dana?: ?string,
     *     jenis?: ?string,
     *     status?: ?string,
     *     tingkat_temuan?: ?string,
     *     metode?: ?string,
     *     min_pagu?: ?string,
     * }  $filters
     */
    public function paginate(
        array $filters,
        string $sort = 'pagu_desc',
        int $page = 1,
        int $perPage = 20,
    ): LengthAwarePaginator {
        $query = $this->buildFilteredQuery($filters)
            ->select('paket.*')
            ->selectRaw('ST_Y(COALESCE(paket.geom_titik, (SELECT COALESCE(w.centroid, ST_Centroid(w.geom)) FROM wilayah w WHERE w.id = paket.wilayah_id))) AS pin_lat')
            ->selectRaw('ST_X(COALESCE(paket.geom_titik, (SELECT COALESCE(w.centroid, ST_Centroid(w.geom)) FROM wilayah w WHERE w.id = paket.wilayah_id))) AS pin_lng')
            ->with([
                'wilayah:id,kode_bps,nama,tipe',
                'instansi:id,nama,tipe',
                'sumberDana:id,kode,nama',
                'kegiatan:id,program_id,kode,nama',
                'kegiatan.program:id,sumber_dana_id,level_pembelanjaan',
                'kegiatan.program.sumberDana:id,kode,nama',
            ])
            ->withCount([
                'temuan as prioritas_temuan_count' => static fn (Builder $q): Builder => $q
                    ->where('is_active', true)
                    ->where('tingkat', TingkatTemuan::Prioritas->value),
                'temuan as perhatian_temuan_count' => static fn (Builder $q): Builder => $q
                    ->where('is_active', true)
                    ->where('tingkat', TingkatTemuan::Perhatian->value),
                'temuan as info_temuan_count' => static fn (Builder $q): Builder => $q
                    ->where('is_active', true)
                    ->where('tingkat', TingkatTemuan::Info->value),
            ]);

        match ($sort) {
            'pagu_asc' => $query->orderByRaw('paket.pagu ASC NULLS LAST, paket.terakhir_dilihat DESC, paket.id ASC'),
            'terbaru' => $query->orderByRaw('paket.terakhir_dilihat DESC NULLS LAST, paket.id DESC'),
            'tenggat_asc' => $query->orderByRaw('paket.jadwal_selesai ASC NULLS LAST, paket.id ASC'),
            default => $query->orderByRaw('paket.pagu DESC NULLS LAST, paket.terakhir_dilihat DESC, paket.id ASC'),
        };

        return $query->paginate(perPage: $perPage, page: $page);
    }

    /**
     * Count active priority findings across the full filtered package set (all pages).
     *
     * @param  array<string, mixed>  $filters
     */
    public function countPrioritasTemuan(array $filters): int
    {
        return (int) $this->buildFilteredQuery($filters)
            ->join('temuan as t_prio', 't_prio.paket_id', '=', 'paket.id')
            ->where('t_prio.is_active', true)
            ->where('t_prio.tingkat', TingkatTemuan::Prioritas->value)
            ->count('t_prio.id');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildFilteredQuery(array $filters): Builder
    {
        $query = Paket::query();

        $wilayahKode = $filters['wilayah'] ?? null;
        $wilayahListRaw = $filters['wilayah_list'] ?? null;
        $scope = $filters['scope'] ?? 'subtree';
        if ($wilayahListRaw !== null && $wilayahListRaw !== '' && ($wilayahKode === null || $wilayahKode === '' || $wilayahKode === '00')) {
            $provCodes = array_values(array_filter(
                explode(',', $wilayahListRaw),
                static fn (string $code): bool => preg_match('/^[0-9]{2}\z/', $code) === 1,
            ));
            if ($provCodes === []) {
                $query->whereRaw('1 = 0');
            } else {
                $placeholders = implode(',', array_fill(0, count($provCodes), '?'));
                $query->whereRaw(
                    "paket.wilayah_id IN (SELECT id FROM wilayah WHERE LEFT(kode_bps, 2) IN ({$placeholders}))",
                    $provCodes
                );
            }
        } elseif ($wilayahKode !== null && $wilayahKode !== '') {
            if (! WilayahQueryService::isValidKodeBps($wilayahKode)) {
                $query->whereRaw('1 = 0');
            } elseif ($scope === 'direct') {
                $query->whereRaw(
                    'paket.wilayah_id = (SELECT id FROM wilayah WHERE kode_bps = ? LIMIT 1)',
                    [$wilayahKode]
                );
            } elseif ($scope === 'pusat') {
                $query->where(static function (Builder $q): void {
                    $q->whereRaw(
                        'paket.wilayah_id = (SELECT id FROM wilayah WHERE kode_bps = ? LIMIT 1)',
                        ['00']
                    )->orWhereHas('sumberDana', static function (Builder $sd): void {
                        $sd->whereRaw('UPPER(kode) = ?', ['APBN']);
                    })->orWhereHas('kegiatan.program', static function (Builder $pr): void {
                        $pr->where('level_pembelanjaan', 'pusat');
                    });
                });
            } elseif ($wilayahKode !== '00') {
                $query->whereRaw(
                    <<<'SQL'
                        paket.wilayah_id IN (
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
            $query->where('paket.tahun', $filters['tahun']);
        }

        $dana = $filters['dana'] ?? null;
        if ($dana !== null && $dana !== '') {
            $normalizedDana = strtoupper($dana);
            $query->where(static function (Builder $q) use ($normalizedDana): void {
                $q->whereHas('sumberDana', static function (Builder $sd) use ($normalizedDana): void {
                    $sd->whereRaw('UPPER(kode) = ?', [$normalizedDana]);
                })->orWhere(static function (Builder $fallback) use ($normalizedDana): void {
                    $fallback->whereNull('paket.sumber_dana_id')
                        ->whereHas('kegiatan.program.sumberDana', static function (Builder $sd) use ($normalizedDana): void {
                            $sd->whereRaw('UPPER(kode) = ?', [$normalizedDana]);
                        });
                });
            });
        }

        if (! empty($filters['jenis'])) {
            $query->where('paket.jenis', $filters['jenis']);
        }

        if (! empty($filters['status'])) {
            $query->where('paket.status', $filters['status']);
        }

        if (! empty($filters['tingkat_temuan'])) {
            $tingkat = $filters['tingkat_temuan'];
            $query->whereHas('temuan', static function (Builder $q) use ($tingkat): void {
                $q->where('is_active', true)
                    ->where('tingkat', $tingkat);
            });
        }

        if (! empty($filters['metode'])) {
            $query->where('paket.metode', $filters['metode']);
        }

        if (! empty($filters['kategori_pengadaan'])) {
            if ($filters['kategori_pengadaan'] === 'tender') {
                $query->whereIn('paket.metode', ['tender', 'tender_cepat', 'seleksi']);
            } elseif ($filters['kategori_pengadaan'] === 'non_tender') {
                $query->whereIn('paket.metode', ['pengadaan_langsung', 'penunjukan_langsung', 'e_purchasing', 'swakelola']);
            }
        }

        if (! empty($filters['active_only'])) {
            $query->whereNotIn('paket.status', ['dibatalkan', 'gagal'])
                ->whereNotNull('paket.pagu')
                ->where('paket.pagu', '>', 0);
        }

        if (! empty($filters['has_rab'])) {
            $query->whereExists(static function (\Illuminate\Database\Query\Builder $sub): void {
                $sub->selectRaw('1')
                    ->from('rab_item')
                    ->whereColumn('rab_item.paket_id', 'paket.id');
            });
        }

        if (isset($filters['min_pagu']) && $filters['min_pagu'] !== '') {
            $query->where('paket.pagu', '>=', $filters['min_pagu']);
        }

        return $query;
    }

    /**
     * Fetch a single procurement package dossier with financial, contractor, timeline, and active finding relations.
     */
    public function findDetailByPublicId(string $publicId): ?Paket
    {
        if (! DomainValueFormatter::isValidUuid($publicId)) {
            return null;
        }

        return Paket::query()
            ->where('public_id', strtolower($publicId))
            ->with([
                'wilayah:id,kode_bps,nama,tipe',
                'instansi:id,nama,tipe,ppid_email,ppid_url',
                'sumberDana:id,kode,nama',
                'kegiatan:id,program_id,kode,nama,jenis',
                'kegiatan.program:id,sumber_dana_id,kode,nama,tahun,level_pembelanjaan',
                'kegiatan.program.sumberDana:id,kode,nama',
                'kontrak' => static fn ($q) => $q->orderByRaw('tanggal_ttd DESC NULLS LAST, id DESC'),
                'kontrak.sumberDokumen:id,url_asli,diambil_pada,status_akses,provenance_label',
                'kontrak.penyedia:id,public_id,nama,bentuk_usaha,wilayah_id',
                'kontrak.penyedia.wilayah:id,kode_bps,nama,tipe',
                'kontrak.pembayaran' => static fn ($q) => $q->orderByRaw('tanggal DESC NULLS LAST, id DESC'),
                'kontrak.pembayaran.sumberDokumen:id,url_asli,diambil_pada,status_akses,provenance_label',
                'peserta' => static fn ($q) => $q->orderByDesc('menang')->orderByRaw('harga_penawaran ASC NULLS LAST')->orderBy('id', 'asc'),
                'peserta.penyedia:id,public_id,nama,bentuk_usaha,wilayah_id',
                'peserta.penyedia.wilayah:id,kode_bps,nama,tipe',
                'dokumen' => static fn ($q) => $q->select([
                    'id',
                    'paket_id',
                    'tipe',
                    'judul',
                    'url_asli',
                    'mime_type',
                    'ukuran_bytes',
                    'status_akses',
                    'provenance_label',
                    'diambil_pada',
                ])->orderBy('id', 'asc'),
                'jadwalTahap' => static fn ($q) => $q->orderBy('urutan', 'asc')->orderBy('id', 'asc'),
                'temuan' => static fn ($q) => $q->where('is_active', true)->orderByRaw(
                    "CASE tingkat WHEN 'prioritas' THEN 1 WHEN 'perhatian' THEN 2 ELSE 3 END ASC, dihitung_pada DESC, id DESC"
                ),
            ])
            ->first();
    }

    /**
     * Fetch a package and its document list including virtual placeholders for missing kontrak or rab.
     *
     * @return array{
     *     paket: Paket,
     *     items: list<Dokumen|array<string, mixed>>,
     *     tersedia_count: int,
     *     perlu_ppid_count: int,
     *     latest_diambil_pada: ?CarbonInterface,
     * }|null
     */
    public function findWithDokumenByPublicId(string $publicId): ?array
    {
        if (! DomainValueFormatter::isValidUuid($publicId)) {
            return null;
        }

        $paket = Paket::query()
            ->where('public_id', strtolower($publicId))
            ->with([
                'dokumen' => static fn ($q) => $q->select([
                    'id',
                    'paket_id',
                    'tipe',
                    'judul',
                    'url_asli',
                    'mime_type',
                    'ukuran_bytes',
                    'status_akses',
                    'provenance_label',
                    'diambil_pada',
                ])->orderBy('id', 'asc'),
            ])
            ->first();

        if ($paket === null) {
            return null;
        }

        /** @var Collection<int, Dokumen> $persisted */
        $persisted = $paket->dokumen;
        $entries = self::buildDokumenEntries($persisted);

        /** @var CarbonInterface|null $latestDocTimestamp */
        $latestDocTimestamp = $persisted->max('diambil_pada');

        return [
            'paket' => $paket,
            'items' => $entries['items'],
            'tersedia_count' => $entries['tersedia_count'],
            'perlu_ppid_count' => $entries['perlu_ppid_count'],
            'latest_diambil_pada' => $latestDocTimestamp ?? $paket->terakhir_dilihat,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildMissingDokumenPlaceholder(string $tipe, string $judul): array
    {
        return [
            'id' => null,
            'tipe' => $tipe,
            'judul' => $judul,
            'status_akses' => StatusAksesDokumen::TidakTersedia->value,
            'provenance_label' => ProvenanceLabel::BelumTersedia->value,
            'url_asli' => null,
            'mime_type' => null,
            'ukuran_bytes' => null,
            'diambil_pada' => null,
            'can_request_ppid' => true,
        ];
    }
}
