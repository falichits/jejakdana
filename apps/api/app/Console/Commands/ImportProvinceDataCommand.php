<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Anggaran\Models\Kegiatan;
use App\Domain\Anggaran\Models\Program;
use App\Domain\Anggaran\Services\BelanjaAggregationService;
use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Pengadaan\Models\Dokumen;
use App\Domain\Pengadaan\Models\JadwalTahap;
use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Models\Peserta;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Shared\Enums\JenisKegiatan;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\LevelPembelanjaan;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Shared\Support\CacheVersion;
use App\Domain\Wilayah\Models\Instansi;
use App\Domain\Wilayah\Models\Wilayah;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ImportProvinceDataCommand extends Command
{
    protected $signature = 'jejakdana:import-province-data
        {kode : 2-digit BPS province code (e.g. 91)}
        {--file= : Optional explicit path to province JSON dataset}';

    protected $description = 'Import multi-layer provincial budget, administrative regions, SPSE/INAPROC procurement dossiers, and RAB items from verified JSON';

    /** @var array<string, int> */
    private array $sumberDanaIds = [];

    private int $importedPaketCount = 0;

    private int $paketWithOpenRabCount = 0;

    private int $paketNeedsPpidRabCount = 0;

    private int $importedRabItemCount = 0;

    private int $importedHargaAcuanCount = 0;

    public function handle(
        BelanjaAggregationService $aggregationService,
        AuditLogger $auditLogger,
    ): int {
        $kode = trim((string) $this->argument('kode'));
        if (! preg_match('/^\d{2}$/', $kode)) {
            $this->error('[FAIL] Kode provinsi harus berupa 2 digit kode BPS (contoh: 91).');

            return self::FAILURE;
        }

        $path = $this->resolveDatasetPath($kode);
        if ($path === null || ! is_file($path)) {
            $this->error("[FAIL] File dataset provinsi untuk kode {$kode} tidak ditemukan di database/data/provinces/.");

            return self::FAILURE;
        }

        try {
            /** @var array<string, mixed> $dataset */
            $dataset = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->error('[FAIL] Gagal membaca JSON dataset: '.$e->getMessage());

            return self::FAILURE;
        }

        $csvLookup = $this->loadCsvMasterLookup();
        $validationErrors = $this->validateDataset($dataset, $kode, $csvLookup);
        if ($validationErrors !== []) {
            foreach ($validationErrors as $err) {
                $this->error('[VALIDASI GAGAL] '.$err);
            }

            return self::FAILURE;
        }

        $tahun = (int) ($dataset['metadata']['tahun'] ?? 2026);
        $terminologiDesa = trim((string) ($dataset['metadata']['terminologi_desa'] ?? 'Desa'));
        $now = CarbonImmutable::now('UTC');

        $this->sumberDanaIds = DB::table('sumber_dana')->pluck('id', 'kode')->map(static fn ($v): int => (int) $v)->all();
        if ($this->sumberDanaIds === []) {
            $this->error('[FAIL] Tabel sumber_dana kosong. Jalankan SumberDanaSeeder terlebih dahulu.');

            return self::FAILURE;
        }

        $this->importedPaketCount = 0;
        $this->paketWithOpenRabCount = 0;
        $this->paketNeedsPpidRabCount = 0;
        $this->importedRabItemCount = 0;
        $this->importedHargaAcuanCount = 0;

        /** @var array<string, mixed> $provData */
        $provData = $dataset['provinsi'];
        /** @var list<array<string, mixed>> $kabkotaList */
        $kabkotaList = $dataset['kabkota'] ?? [];
        /** @var list<array<string, mixed>> $kecamatanList */
        $kecamatanList = $dataset['kecamatan'] ?? [];
        /** @var list<array<string, mixed>> $desaList */
        $desaList = $this->extractVillageEntries($dataset);
        /** @var list<array<string, mixed>> $hargaAcuanList */
        $hargaAcuanList = $dataset['harga_acuan'] ?? [];

        DB::transaction(function () use (
            $provData,
            $kabkotaList,
            $kecamatanList,
            $desaList,
            $hargaAcuanList,
            $csvLookup,
            $tahun,
            $terminologiDesa,
            $now,
        ): void {
            $nasional = $this->ensureNasionalWilayah($now);
            $provKode = (string) $provData['kode_bps'];
            $provWilayah = $this->ensureWilayah(
                $provKode,
                $csvLookup['provinces'][$provKode],
                'provinsi',
                $nasional->id,
                isset($provData['lng']) ? (float) $provData['lng'] : null,
                isset($provData['lat']) ? (float) $provData['lat'] : null,
                $now,
            );

            // 1. Provinsi instansi, APBD, transfers (anti double-counting), operasional, dan projects
            $provInstansi = $this->upsertInstansi(
                (string) ($provData['instansi_pemda'] ?? 'Pemerintah Provinsi '.$provWilayah->nama),
                'opd_provinsi',
                $provWilayah->id,
                isset($provData['domain']) ? (string) $provData['domain'] : null,
            );

            $kemenkeu = $this->upsertInstansi('Kementerian Keuangan RI (DJPK)', 'kementerian', $nasional->id, 'kemenkeu.go.id');

            $danaDesaTransferId = null;
            foreach (($provData['transfers'] ?? []) as $idx => $transfer) {
                $sumberKode = (string) ($transfer['sumber_dana'] ?? 'DAU');
                $sumberId = $this->resolveSumberDanaId($sumberKode);
                $level = LevelPembelanjaan::from((string) ($transfer['level_pembelanjaan'] ?? 'pusat'));
                $transferProg = $this->upsertProgram(
                    $kemenkeu->id,
                    $provWilayah->id,
                    $tahun,
                    (string) ($transfer['kode'] ?? sprintf('TKD-%s-%d-%02d', $provKode, $tahun, $idx + 1)),
                    (string) $transfer['nama'],
                    (float) $transfer['pagu'],
                    isset($transfer['realisasi']) && $transfer['realisasi'] !== null ? (float) $transfer['realisasi'] : null,
                    $sumberId,
                    $level,
                    (bool) ($transfer['is_transfer'] ?? true),
                    null,
                    (string) ($transfer['sumber_url'] ?? $provData['apbd_sumber_url']),
                    ProvenanceLabel::from((string) ($transfer['provenance_label'] ?? 'resmi')),
                );

                if ($sumberKode === 'DANA_DESA' && $danaDesaTransferId === null) {
                    $danaDesaTransferId = $transferProg->id;
                }
            }

            $posturKode = "APBD-{$provKode}-POSTUR-{$tahun}";
            $existingProvApbd = (float) DB::table('program')
                ->where('wilayah_id', $provWilayah->id)
                ->where('tahun', $tahun)
                ->where('level_pembelanjaan', LevelPembelanjaan::Provinsi->value)
                ->where('is_transfer', false)
                ->where('kode', '!=', $posturKode)
                ->sum('pagu');

            $officialApbd = (float) $provData['apbd_pagu'];
            $remainingApbd = max(0.0, round($officialApbd - $existingProvApbd, 2));
            $posturNama = $existingProvApbd > 0
                ? "Postur Belanja APBD Provinsi {$provWilayah->nama} Lainnya (Total Resmi SIKD/Perda)"
                : "Postur Belanja APBD Provinsi {$provWilayah->nama} (Publikasi SIKD/Perda)";

            $provApbdProgram = $this->upsertProgram(
                $provInstansi->id,
                $provWilayah->id,
                $tahun,
                $posturKode,
                $posturNama,
                $remainingApbd,
                isset($provData['apbd_realisasi']) && $provData['apbd_realisasi'] !== null ? (float) $provData['apbd_realisasi'] : null,
                $this->resolveSumberDanaId('APBD_PROV'),
                LevelPembelanjaan::Provinsi,
                false,
                null,
                (string) $provData['apbd_sumber_url'],
                ProvenanceLabel::Resmi,
            );

            foreach (($provData['operasional'] ?? []) as $idx => $op) {
                $opInstansi = $this->upsertInstansi(
                    (string) ($op['instansi_nama'] ?? $provInstansi->nama),
                    (string) ($op['instansi_tipe'] ?? 'opd_provinsi'),
                    $provWilayah->id,
                    isset($provData['domain']) ? (string) $provData['domain'] : null,
                );
                $opProgram = $opInstansi->id === $provInstansi->id
                    ? $provApbdProgram
                    : $this->upsertProgram(
                        $opInstansi->id,
                        $provWilayah->id,
                        $tahun,
                        (string) ($op['program_kode'] ?? sprintf('OPR-%s-%d-%02d', $provKode, $tahun, $idx + 1)),
                        (string) ($op['program_nama'] ?? $op['nama']),
                        0.00,
                        null,
                        $this->resolveSumberDanaId('APBD_PROV'),
                        LevelPembelanjaan::Provinsi,
                        false,
                        null,
                        (string) ($op['sumber_url'] ?? $provData['apbd_sumber_url']),
                        ProvenanceLabel::from((string) ($op['provenance_label'] ?? 'resmi')),
                    );

                Kegiatan::query()->updateOrCreate(
                    [
                        'program_id' => $opProgram->id,
                        'kode' => (string) ($op['kode'] ?? sprintf('KEG-OPR-%s-%02d', $provKode, $idx + 1)),
                    ],
                    [
                        'nama' => Str::limit((string) $op['nama'], 250, ''),
                        'pagu' => (float) $op['pagu'],
                        'realisasi' => isset($op['realisasi']) && $op['realisasi'] !== null ? (float) $op['realisasi'] : null,
                        'jenis' => JenisKegiatan::from((string) ($op['jenis'] ?? 'operasional')),
                        'provenance_label' => ProvenanceLabel::from((string) ($op['provenance_label'] ?? 'resmi')),
                        'sumber_url' => (string) ($op['sumber_url'] ?? $provData['apbd_sumber_url']),
                        'diambil_pada' => $now,
                    ],
                );
            }

            foreach (($provData['projects'] ?? []) as $proj) {
                $this->importProject($proj, $provWilayah, $nasional, $provApbdProgram, $tahun, $now);
            }

            // 2. Seluruh Kab/Kota di Provinsi
            /** @var array<string, Wilayah> $kabMap */
            $kabMap = [];
            foreach ($kabkotaList as $kab) {
                $kabKode = (string) $kab['kode_bps'];
                $kabWilayah = $this->ensureWilayah(
                    $kabKode,
                    $csvLookup['regencies'][$kabKode]['name'],
                    'kabupaten',
                    $provWilayah->id,
                    isset($kab['lng']) ? (float) $kab['lng'] : null,
                    isset($kab['lat']) ? (float) $kab['lat'] : null,
                    $now,
                );
                $kabMap[$kabKode] = $kabWilayah;

                $kabInstansi = $this->upsertInstansi(
                    'Pemerintah '.$kabWilayah->nama,
                    'opd_kabkota',
                    $kabWilayah->id,
                    isset($kab['domain']) ? (string) $kab['domain'] : null,
                );

                $kabProgram = $this->upsertProgram(
                    $kabInstansi->id,
                    $kabWilayah->id,
                    $tahun,
                    "APBD-{$kabKode}-POSTUR-{$tahun}",
                    "Postur Belanja APBD {$kabWilayah->nama} TA {$tahun}",
                    (float) $kab['apbk_pagu'],
                    isset($kab['apbk_realisasi']) && $kab['apbk_realisasi'] !== null ? (float) $kab['apbk_realisasi'] : null,
                    $this->resolveSumberDanaId('APBD_KABKOTA'),
                    LevelPembelanjaan::Kabkota,
                    false,
                    null,
                    (string) $kab['apbk_url'],
                    ProvenanceLabel::Resmi,
                );

                foreach (($kab['projects'] ?? []) as $proj) {
                    $this->importProject($proj, $kabWilayah, $nasional, $kabProgram, $tahun, $now);
                }

                $kabPaketCount = $this->countSubtreePaket($kabKode, $tahun);
                $this->upsertCoverage($kabWilayah->id, $tahun, 'apbd', 1, 1, 100.00, 'sebagian', (string) $kab['apbk_url'], (string) ($kab['apbk_note'] ?? ''), $now);
                $this->upsertCoverage($kabWilayah->id, $tahun, 'paket', $kabPaketCount, null, null, $kabPaketCount > 0 ? 'sebagian' : 'belum_tersedia', (string) $kab['apbk_url'], 'Paket pengadaan nyata TA '.$tahun.' dari SPSE/INAPROC dan portal resmi daerah.', $now);
            }

            // 3. Distrik / Kecamatan prioritas
            /** @var array<string, Wilayah> $kecMap */
            $kecMap = [];
            foreach ($kecamatanList as $kec) {
                $kecKode = (string) $kec['kode_bps'];
                $kabKode = (string) ($kec['kab_kode'] ?? $csvLookup['districts'][$kecKode]['regency_id']);
                $parentKab = $kabMap[$kabKode] ?? Wilayah::query()->where('kode_bps', $kabKode)->firstOrFail();

                $kecWilayah = $this->ensureWilayah(
                    $kecKode,
                    $csvLookup['districts'][$kecKode]['name'],
                    'kecamatan',
                    $parentKab->id,
                    isset($kec['lng']) ? (float) $kec['lng'] : null,
                    isset($kec['lat']) ? (float) $kec['lat'] : null,
                    $now,
                );
                $kecMap[$kecKode] = $kecWilayah;

                if (isset($kec['program_pagu']) && $kec['program_pagu'] !== null) {
                    $kecInstansi = $this->upsertInstansi(
                        'Distrik/Kecamatan '.$kecWilayah->nama.' '.$parentKab->nama,
                        'kecamatan',
                        $kecWilayah->id,
                        null,
                    );
                    $kecSumber = $this->resolveSumberDanaId((string) ($kec['sumber_dana'] ?? 'ADK'));
                    $kecProg = $this->upsertProgram(
                        $kecInstansi->id,
                        $kecWilayah->id,
                        $tahun,
                        "KEC-{$kecKode}-{$tahun}",
                        (string) ($kec['program_nama'] ?? "Program Pelayanan & Pemberdayaan Distrik {$kecWilayah->nama}"),
                        (float) $kec['program_pagu'],
                        null,
                        $kecSumber,
                        LevelPembelanjaan::Kecamatan,
                        false,
                        null,
                        (string) ($kec['sumber_url'] ?? $provData['apbd_sumber_url']),
                        ProvenanceLabel::Portal,
                    );

                    Kegiatan::query()->updateOrCreate(
                        ['program_id' => $kecProg->id, 'kode' => "KEG-KEC-{$kecKode}-{$tahun}"],
                        [
                            'nama' => Str::limit((string) ($kec['program_nama'] ?? "Operasional & Pemberdayaan Distrik {$kecWilayah->nama}"), 250, ''),
                            'pagu' => (float) $kec['program_pagu'],
                            'realisasi' => null,
                            'jenis' => JenisKegiatan::Operasional,
                            'provenance_label' => ProvenanceLabel::Portal,
                            'sumber_url' => (string) ($kec['sumber_url'] ?? $provData['apbd_sumber_url']),
                            'diambil_pada' => $now,
                        ],
                    );
                }
            }

            // 4. Kampung / Desa / Gampong / Nagari
            foreach ($desaList as $desa) {
                $desaKode = (string) $desa['kode_bps'];
                $kecKode = (string) ($desa['kec_kode'] ?? $csvLookup['villages'][$desaKode]['district_id']);
                $parentKec = $kecMap[$kecKode] ?? Wilayah::query()->where('kode_bps', $kecKode)->first();
                if ($parentKec === null) {
                    $regKode = $csvLookup['districts'][$kecKode]['regency_id'];
                    $parentKab = $kabMap[$regKode] ?? Wilayah::query()->where('kode_bps', $regKode)->firstOrFail();
                    $parentKec = $this->ensureWilayah(
                        $kecKode,
                        $csvLookup['districts'][$kecKode]['name'],
                        'kecamatan',
                        $parentKab->id,
                        null,
                        null,
                        $now,
                    );
                    $kecMap[$kecKode] = $parentKec;
                }

                $desaNama = $csvLookup['villages'][$desaKode]['name'];
                $desaWilayah = $this->ensureWilayah(
                    $desaKode,
                    $desaNama,
                    'desa',
                    $parentKec->id,
                    isset($desa['lng']) ? (float) $desa['lng'] : null,
                    isset($desa['lat']) ? (float) $desa['lat'] : null,
                    $now,
                );

                $pemdes = $this->upsertInstansi(
                    "Pemerintah {$terminologiDesa} {$desaNama}",
                    'pemdes',
                    $desaWilayah->id,
                    null,
                );

                $danaDesaPagu = (float) ($desa['dana_desa_pagu'] ?? 0.0);
                $desaUrl = (string) ($desa['sumber_url'] ?? $provData['apbd_sumber_url']);
                $fokus = (string) ($desa['fokus'] ?? "Penyelenggaraan Pemerintahan, BLT, Ketahanan Pangan & Infrastruktur {$terminologiDesa} {$desaNama}");

                $desaProg = $this->upsertProgram(
                    $pemdes->id,
                    $desaWilayah->id,
                    $tahun,
                    "APB{$terminologiDesa}-{$desaKode}-{$tahun}",
                    Str::limit("APB{$terminologiDesa} {$terminologiDesa} {$desaNama} TA {$tahun}", 250, ''),
                    $danaDesaPagu,
                    null,
                    $this->resolveSumberDanaId('DANA_DESA'),
                    LevelPembelanjaan::Desa,
                    false,
                    $danaDesaTransferId,
                    $desaUrl,
                    ProvenanceLabel::Portal,
                );

                $desaKeg = Kegiatan::query()->updateOrCreate(
                    ['program_id' => $desaProg->id, 'kode' => "KEG-DD-{$desaKode}-{$tahun}"],
                    [
                        'nama' => Str::limit($fokus, 250, ''),
                        'pagu' => $danaDesaPagu,
                        'realisasi' => null,
                        'jenis' => JenisKegiatan::Proyek,
                        'provenance_label' => ProvenanceLabel::Portal,
                        'sumber_url' => $desaUrl,
                        'diambil_pada' => $now,
                    ],
                );

                if (isset($desa['rab_items']) && is_array($desa['rab_items']) && $desa['rab_items'] !== []) {
                    $desaProj = [
                        'kode_paket' => "DD-{$desaKode}-{$tahun}",
                        'kode_rup' => null,
                        'lpse_kode' => "apbdes_{$provKode}",
                        'nama' => "Pengelolaan Dana {$terminologiDesa} {$desaNama}: {$fokus}",
                        'jenis' => 'konstruksi',
                        'metode' => 'swakelola',
                        'status' => 'aktif',
                        'pagu' => $danaDesaPagu > 0 ? $danaDesaPagu : null,
                        'hps' => null,
                        'nilai_kontrak' => null,
                        'sumber_dana' => 'DANA_DESA',
                        'instansi_nama' => $pemdes->nama,
                        'instansi_tipe' => 'pemdes',
                        'satker' => "Tim Pelaksana Kegiatan (TPK) {$terminologiDesa} {$desaNama}",
                        'lokasi_text' => "{$terminologiDesa} {$desaNama}, Distrik {$parentKec->nama}, ".(string) ($desa['kab_nama'] ?? ''),
                        'presisi_lokasi' => 'desa',
                        'lng' => $desa['lng'] ?? null,
                        'lat' => $desa['lat'] ?? null,
                        'sumber_url' => $desaUrl,
                        'dokumen' => $desa['dokumen'] ?? [
                            [
                                'tipe' => 'pengumuman',
                                'judul' => "Pagu Dana {$terminologiDesa} {$desaNama} TA {$tahun} (PMK No. 7/2026)",
                                'url_asli' => $desaUrl,
                                'mime_type' => 'text/html',
                                'status_akses' => 'terbuka',
                                'provenance_label' => 'portal',
                            ],
                            [
                                'tipe' => 'rab',
                                'judul' => "Rincian APB{$terminologiDesa} / RAB {$terminologiDesa} {$desaNama} TA {$tahun}",
                                'url_asli' => null,
                                'mime_type' => 'application/pdf',
                                'status_akses' => 'perlu_permohonan',
                                'provenance_label' => 'belum_tersedia',
                            ],
                        ],
                        'jadwal_tahap' => [],
                        'peserta' => [],
                        'pemenang' => null,
                        'rab_items' => $desa['rab_items'],
                    ];
                    $this->importProject($desaProj, $desaWilayah, $nasional, $desaProg, $tahun, $now, $desaKeg);
                }
            }

            // 5. Harga Acuan (SHBJ / e-Katalog) untuk Provinsi + seluruh Kab/Kota
            if ($hargaAcuanList !== []) {
                $targetWilayahIds = array_values(array_unique(array_merge(
                    [$provWilayah->id],
                    array_map(static fn (Wilayah $w): int => (int) $w->id, array_values($kabMap)),
                    array_map(static fn (Wilayah $w): int => (int) $w->id, array_values($kecMap)),
                )));
                $this->seedHargaAcuanList($hargaAcuanList, $targetWilayahIds, $tahun, $now);
            }

            // 6. Perbarui coverage_registry tingkat Provinsi
            $provPaketCount = $this->countSubtreePaket($provKode, $tahun);
            $this->upsertCoverage(
                $provWilayah->id,
                $tahun,
                'apbd',
                1,
                1,
                100.00,
                'sebagian',
                (string) $provData['apbd_sumber_url'],
                (string) ($provData['apbd_note'] ?? ''),
                $now,
            );
            $this->upsertCoverage(
                $provWilayah->id,
                $tahun,
                'paket',
                $provPaketCount,
                null,
                null,
                $provPaketCount > 0 ? 'sebagian' : 'belum_tersedia',
                (string) $provData['apbd_sumber_url'],
                'Dataset multi-lapis Provinsi '.$provWilayah->nama.' TA '.$tahun.' (Provinsi, Kab/Kota, Distrik, '.$terminologiDesa.').',
                $now,
            );
        });

        $aggregationService->refreshWilayahSummary();
        DB::statement('REFRESH MATERIALIZED VIEW mv_penyedia_ringkasan');

        CacheVersion::bump('wilayah');
        CacheVersion::bump('paket');
        CacheVersion::bump('anggaran');
        CacheVersion::bump('penyedia');

        $auditLogger->record(
            'system',
            'province_import',
            'import_province_data',
            'wilayah',
            $kode,
            [
                'kode_bps' => $kode,
                'tahun' => $tahun,
                'file' => basename($path),
                'kabkota_count' => count($kabkotaList),
                'kecamatan_count' => count($kecamatanList),
                'desa_count' => count($desaList),
                'paket_imported' => $this->importedPaketCount,
                'paket_with_open_rab' => $this->paketWithOpenRabCount,
                'paket_needs_ppid_rab' => $this->paketNeedsPpidRabCount,
                'rab_items_imported' => $this->importedRabItemCount,
                'harga_acuan_imported' => $this->importedHargaAcuanCount,
            ],
        );

        $this->info(sprintf(
            '[OK] Import provinsi %s selesai: kabkota=%d kecamatan=%d %s=%d paket=%d (rab_terbuka=%d, rab_perlu_ppid=%d) rab_items=%d harga_acuan=%d',
            $kode,
            count($kabkotaList),
            count($kecamatanList),
            strtolower($terminologiDesa),
            count($desaList),
            $this->importedPaketCount,
            $this->paketWithOpenRabCount,
            $this->paketNeedsPpidRabCount,
            $this->importedRabItemCount,
            $this->importedHargaAcuanCount,
        ));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $proj
     */
    private function importProject(
        array $proj,
        Wilayah $wilayah,
        Wilayah $nasional,
        Program $fallbackProgram,
        int $tahun,
        CarbonImmutable $now,
        ?Kegiatan $existingKegiatan = null,
    ): Paket {
        $sumberKode = (string) ($proj['sumber_dana'] ?? 'APBD_PROV');
        $sumberId = $this->resolveSumberDanaId($sumberKode);
        $isApbn = $sumberKode === 'APBN';

        $instansiTipe = (string) ($proj['instansi_tipe'] ?? ($isApbn ? 'kementerian' : 'opd_provinsi'));
        $instansiWilayahId = in_array($instansiTipe, ['kementerian', 'lembaga'], true) ? $nasional->id : $wilayah->id;
        $instansi = $this->upsertInstansi(
            (string) $proj['instansi_nama'],
            $instansiTipe,
            $instansiWilayahId,
            isset($proj['domain_email']) ? (string) $proj['domain_email'] : null,
        );

        if ($existingKegiatan !== null) {
            $kegiatan = $existingKegiatan;
        } else {
            $program = $fallbackProgram;
            if ($isApbn) {
                $program = $this->upsertProgram(
                    $instansi->id,
                    $wilayah->id,
                    $tahun,
                    'APBN-'.strtoupper(Str::slug((string) $proj['kode_paket'], '-')),
                    Str::limit('Program APBN: '.(string) $proj['nama'], 250, ''),
                    isset($proj['pagu']) && $proj['pagu'] !== null ? (float) $proj['pagu'] : 0.0,
                    null,
                    $sumberId,
                    LevelPembelanjaan::Pusat,
                    false,
                    null,
                    (string) $proj['sumber_url'],
                    ProvenanceLabel::Portal,
                );
            }

            $kegiatan = Kegiatan::query()->updateOrCreate(
                ['program_id' => $program->id, 'kode' => 'KEG-'.Str::limit((string) $proj['kode_paket'], 35, '')],
                [
                    'nama' => Str::limit((string) $proj['nama'], 250, ''),
                    'pagu' => isset($proj['pagu']) && $proj['pagu'] !== null ? (float) $proj['pagu'] : 0.0,
                    'realisasi' => null,
                    'jenis' => JenisKegiatan::Proyek,
                    'provenance_label' => ProvenanceLabel::Portal,
                    'sumber_url' => (string) $proj['sumber_url'],
                    'diambil_pada' => $now,
                ],
            );
        }

        $metadataSpse = $this->extractSpseMetadata($proj);
        $jadwalMulai = isset($proj['jadwal_mulai']) && $proj['jadwal_mulai'] !== null
            ? (string) $proj['jadwal_mulai']
            : (isset($proj['tanggal_pembuatan']) && $proj['tanggal_pembuatan'] !== null ? (string) $proj['tanggal_pembuatan'] : null);
        $jadwalSelesai = isset($proj['jadwal_selesai']) && $proj['jadwal_selesai'] !== null
            ? (string) $proj['jadwal_selesai']
            : null;

        /** @var list<array<string, mixed>> $jadwalTahap */
        $jadwalTahap = is_array($proj['jadwal_tahap'] ?? null) ? $proj['jadwal_tahap'] : [];
        if ($jadwalMulai === null && $jadwalTahap !== [] && ! empty($jadwalTahap[0]['mulai'])) {
            $jadwalMulai = CarbonImmutable::parse((string) $jadwalTahap[0]['mulai'])->toDateString();
        }
        if ($jadwalSelesai === null && $jadwalTahap !== []) {
            $lastStage = $jadwalTahap[count($jadwalTahap) - 1];
            if (! empty($lastStage['selesai'])) {
                $jadwalSelesai = CarbonImmutable::parse((string) $lastStage['selesai'])->toDateString();
            }
        }

        $paket = Paket::query()->updateOrCreate(
            [
                'lpse_kode' => (string) $proj['lpse_kode'],
                'tahun' => $tahun,
                'kode_paket' => (string) $proj['kode_paket'],
            ],
            [
                'kode_rup' => isset($proj['kode_rup']) && $proj['kode_rup'] !== '' ? (string) $proj['kode_rup'] : null,
                'nama' => (string) $proj['nama'],
                'jenis' => JenisPaket::from((string) $proj['jenis']),
                'metode' => MetodePengadaan::from((string) $proj['metode']),
                'pagu' => isset($proj['pagu']) && $proj['pagu'] !== null ? (float) $proj['pagu'] : null,
                'hps' => isset($proj['hps']) && $proj['hps'] !== null ? (float) $proj['hps'] : null,
                'nilai_kontrak' => isset($proj['nilai_kontrak']) && $proj['nilai_kontrak'] !== null ? (float) $proj['nilai_kontrak'] : null,
                'status' => StatusPaket::from((string) $proj['status']),
                'instansi_id' => $instansi->id,
                'kegiatan_id' => $kegiatan->id,
                'sumber_dana_id' => $sumberId,
                'satker' => isset($proj['satker']) ? Str::limit((string) $proj['satker'], 255, '') : null,
                'ppk_inisial' => isset($proj['ppk_inisial']) && $proj['ppk_inisial'] !== '' ? (string) $proj['ppk_inisial'] : null,
                'lokasi_text' => isset($proj['lokasi_text']) ? (string) $proj['lokasi_text'] : null,
                'wilayah_id' => $wilayah->id,
                'presisi_lokasi' => PresisiLokasi::from((string) ($proj['presisi_lokasi'] ?? 'kabkota')),
                'jadwal_mulai' => $jadwalMulai,
                'jadwal_selesai' => $jadwalSelesai,
                'provenance_label' => ProvenanceLabel::from((string) ($proj['provenance_label'] ?? 'portal')),
                'sumber_url' => (string) $proj['sumber_url'],
                'pertama_dilihat' => $now->subDays(7),
                'terakhir_dilihat' => $now,
                'hash_konten' => hash('sha256', (string) $proj['kode_paket'].'|'.(string) $proj['nama'].'|'.json_encode($metadataSpse)),
                'metadata_spse' => $metadataSpse !== [] ? $metadataSpse : null,
            ],
        );

        if (isset($proj['lng'], $proj['lat']) && $proj['lng'] !== null && $proj['lat'] !== null) {
            DB::statement(
                'UPDATE paket SET geom_titik = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ?',
                [(float) $proj['lng'], (float) $proj['lat'], $paket->id],
            );
        }

        // Dokumen: prioritaskan dokumen[] nyata dari JSON, fallback ke pengumuman minimal jika kosong
        /** @var list<array<string, mixed>> $dokumenList */
        $dokumenList = is_array($proj['dokumen'] ?? null) ? $proj['dokumen'] : [];
        if ($dokumenList === []) {
            $dokumenList = [[
                'tipe' => 'pengumuman',
                'judul' => 'Pengumuman Paket '.(string) $proj['kode_paket'],
                'url_asli' => (string) $proj['sumber_url'],
                'mime_type' => 'text/html',
                'status_akses' => 'terbuka',
                'provenance_label' => 'portal',
            ]];
        }

        $rabDocId = null;
        $hasOpenRabDoc = false;
        foreach ($dokumenList as $doc) {
            $docTipe = (string) $doc['tipe'];
            $docStatus = StatusAksesDokumen::from((string) ($doc['status_akses'] ?? 'terbuka'));
            $savedDoc = Dokumen::query()->updateOrCreate(
                [
                    'paket_id' => $paket->id,
                    'tipe' => $docTipe,
                    'judul' => Str::limit((string) $doc['judul'], 255, ''),
                ],
                [
                    'url_asli' => isset($doc['url_asli']) && $doc['url_asli'] !== '' ? (string) $doc['url_asli'] : null,
                    'mime_type' => isset($doc['mime_type']) ? (string) $doc['mime_type'] : null,
                    'ukuran_bytes' => isset($doc['ukuran_bytes']) ? (int) $doc['ukuran_bytes'] : null,
                    'status_akses' => $docStatus,
                    'provenance_label' => ProvenanceLabel::from((string) ($doc['provenance_label'] ?? 'portal')),
                    'diambil_pada' => $now,
                ],
            );

            if (in_array($docTipe, ['rab', 'boq'], true)) {
                $rabDocId = $savedDoc->id;
                if ($docStatus === StatusAksesDokumen::Terbuka) {
                    $hasOpenRabDoc = true;
                }
            } elseif ($docTipe === 'dokumen_pemilihan' && $rabDocId === null) {
                $rabDocId = $savedDoc->id;
            }
        }

        // Jadwal tahap nyata dari JSON
        foreach ($jadwalTahap as $idx => $stage) {
            JadwalTahap::query()->updateOrCreate(
                [
                    'paket_id' => $paket->id,
                    'urutan' => (int) ($stage['urutan'] ?? ($idx + 1)),
                ],
                [
                    'tahap' => Str::limit((string) $stage['tahap'], 100, ''),
                    'mulai' => isset($stage['mulai']) && $stage['mulai'] !== '' ? CarbonImmutable::parse((string) $stage['mulai']) : null,
                    'selesai' => isset($stage['selesai']) && $stage['selesai'] !== '' ? CarbonImmutable::parse((string) $stage['selesai']) : null,
                    'perubahan_count' => (int) ($stage['perubahan_count'] ?? 0),
                ],
            );
        }

        // Peserta & Pemenang nyata dari JSON (tanpa NPWP mentah)
        /** @var list<array<string, mixed>> $pesertaList */
        $pesertaList = is_array($proj['peserta'] ?? null) ? $proj['peserta'] : [];
        $winnerPenyedia = null;

        foreach ($pesertaList as $p) {
            if (empty($p['nama'])) {
                continue;
            }
            $penyedia = $this->upsertPenyediaByName(
                (string) $p['nama'],
                isset($p['bentuk_usaha']) ? (string) $p['bentuk_usaha'] : null,
                isset($p['alamat']) ? (string) $p['alamat'] : null,
                $wilayah->id,
            );
            $menang = (bool) ($p['menang'] ?? false);
            Peserta::query()->updateOrCreate(
                ['paket_id' => $paket->id, 'penyedia_id' => $penyedia->id],
                [
                    'harga_penawaran' => isset($p['harga_penawaran']) && $p['harga_penawaran'] !== null ? (float) $p['harga_penawaran'] : null,
                    'harga_terkoreksi' => isset($p['harga_terkoreksi']) && $p['harga_terkoreksi'] !== null ? (float) $p['harga_terkoreksi'] : null,
                    'hasil_kualifikasi' => isset($p['hasil_kualifikasi']) ? Str::limit((string) $p['hasil_kualifikasi'], 60, '') : null,
                    'menang' => $menang,
                ],
            );
            if ($menang) {
                $winnerPenyedia = $penyedia;
            }
        }

        if (is_array($proj['pemenang'] ?? null) && ! empty($proj['pemenang']['nama'])) {
            $pm = $proj['pemenang'];
            $winnerPenyedia = $this->upsertPenyediaByName(
                (string) $pm['nama'],
                isset($pm['bentuk_usaha']) ? (string) $pm['bentuk_usaha'] : null,
                isset($pm['alamat']) ? (string) $pm['alamat'] : null,
                $wilayah->id,
            );
            Peserta::query()->updateOrCreate(
                ['paket_id' => $paket->id, 'penyedia_id' => $winnerPenyedia->id],
                [
                    'harga_penawaran' => isset($pm['harga_penawaran']) && $pm['harga_penawaran'] !== null ? (float) $pm['harga_penawaran'] : ($paket->nilai_kontrak !== null ? (float) $paket->nilai_kontrak : null),
                    'harga_terkoreksi' => isset($pm['harga_terkoreksi']) && $pm['harga_terkoreksi'] !== null ? (float) $pm['harga_terkoreksi'] : ($paket->nilai_kontrak !== null ? (float) $paket->nilai_kontrak : null),
                    'hasil_kualifikasi' => (string) ($pm['hasil_kualifikasi'] ?? 'Pemenang Berkontrak'),
                    'menang' => true,
                ],
            );
        }

        if ($winnerPenyedia !== null && $paket->nilai_kontrak !== null) {
            Kontrak::query()->updateOrCreate(
                ['paket_id' => $paket->id, 'penyedia_id' => $winnerPenyedia->id],
                [
                    'nomor' => isset($proj['nomor_kontrak']) ? (string) $proj['nomor_kontrak'] : null,
                    'nilai' => (float) $paket->nilai_kontrak,
                    'tanggal_ttd' => $jadwalMulai,
                    'tanggal_mulai' => $jadwalMulai,
                    'tanggal_selesai' => $jadwalSelesai,
                    'provenance_label' => ProvenanceLabel::Portal,
                ],
            );
        }

        // RAB items nyata dari JSON
        /** @var list<array<string, mixed>> $rabItems */
        $rabItems = is_array($proj['rab_items'] ?? null) ? $proj['rab_items'] : [];
        foreach ($rabItems as $idx => $item) {
            $kodeItem = isset($item['kode']) && $item['kode'] !== '' ? (string) $item['kode'] : sprintf('RAB-%02d', $idx + 1);
            $uraian = (string) $item['uraian'];
            $normalized = trim(Str::lower(preg_replace('/[^a-zA-Z0-9]+/', ' ', $uraian) ?? $uraian));
            $volume = (float) $item['volume'];
            $hargaSatuan = (float) $item['harga_satuan'];
            $jumlah = isset($item['jumlah']) && $item['jumlah'] !== null ? (float) $item['jumlah'] : round($volume * $hargaSatuan, 2);
            $rabProvenance = ProvenanceLabel::from((string) ($item['provenance_label'] ?? ($hasOpenRabDoc ? 'portal' : 'sistem')));

            $exists = DB::table('rab_item')
                ->where('paket_id', $paket->id)
                ->where('kode', $kodeItem)
                ->first(['id']);

            if ($exists !== null) {
                DB::table('rab_item')->where('id', $exists->id)->update([
                    'uraian' => $uraian,
                    'uraian_normalized' => $normalized,
                    'satuan' => (string) $item['satuan'],
                    'volume' => $volume,
                    'harga_satuan' => $hargaSatuan,
                    'jumlah' => $jumlah,
                    'sumber_dokumen_id' => $rabDocId,
                    'provenance_label' => $rabProvenance->value,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('rab_item')->insert([
                    'paket_id' => $paket->id,
                    'kode' => $kodeItem,
                    'uraian' => $uraian,
                    'uraian_normalized' => $normalized,
                    'satuan' => (string) $item['satuan'],
                    'volume' => $volume,
                    'harga_satuan' => $hargaSatuan,
                    'jumlah' => $jumlah,
                    'sumber_dokumen_id' => $rabDocId,
                    'provenance_label' => $rabProvenance->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $this->importedRabItemCount++;
        }

        $this->importedPaketCount++;
        if ($hasOpenRabDoc) {
            $this->paketWithOpenRabCount++;
        } else {
            $this->paketNeedsPpidRabCount++;
        }

        return $paket;
    }

    /**
     * @param  array<string, mixed>  $proj
     * @return array<string, mixed>
     */
    private function extractSpseMetadata(array $proj): array
    {
        $fields = [
            'metode_detail',
            'jenis_kontrak',
            'kualifikasi_usaha',
            'syarat_kualifikasi',
            'tanggal_pembuatan',
            'tahap_saat_ini',
        ];
        $meta = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $proj) && $proj[$field] !== null) {
                $meta[$field] = $proj[$field];
            }
        }

        return $meta;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<int>  $wilayahIds
     */
    private function seedHargaAcuanList(array $items, array $wilayahIds, int $tahun, CarbonImmutable $now): void
    {
        foreach ($wilayahIds as $wilayahId) {
            foreach ($items as $ref) {
                $kode = isset($ref['kode']) ? (string) $ref['kode'] : null;
                $uraian = (string) $ref['uraian'];
                $normalized = trim(Str::lower(preg_replace('/[^a-zA-Z0-9]+/', ' ', $uraian) ?? $uraian));
                $satuan = (string) $ref['satuan'];
                $harga = (float) $ref['harga'];
                $jenisAcuan = (string) ($ref['jenis_acuan'] ?? 'shbj_daerah');
                $sumberUrl = (string) $ref['sumber_url'];

                $exists = DB::table('harga_acuan')
                    ->where('wilayah_id', $wilayahId)
                    ->where('tahun', $tahun)
                    ->where('kode', $kode)
                    ->where('satuan', $satuan)
                    ->first(['id']);

                if ($exists !== null) {
                    DB::table('harga_acuan')->where('id', $exists->id)->update([
                        'uraian' => $uraian,
                        'uraian_normalized' => $normalized,
                        'harga' => $harga,
                        'jenis_acuan' => $jenisAcuan,
                        'sumber_url' => $sumberUrl,
                        'diambil_pada' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    DB::table('harga_acuan')->insert([
                        'wilayah_id' => $wilayahId,
                        'tahun' => $tahun,
                        'kode' => $kode,
                        'uraian' => $uraian,
                        'uraian_normalized' => $normalized,
                        'satuan' => $satuan,
                        'harga' => $harga,
                        'jenis_acuan' => $jenisAcuan,
                        'sumber_url' => $sumberUrl,
                        'diambil_pada' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
                $this->importedHargaAcuanCount++;
            }
        }
    }

    private function resolveDatasetPath(string $kode): ?string
    {
        $explicit = trim((string) $this->option('file'));
        if ($explicit !== '') {
            return $explicit;
        }

        $matches = glob(database_path("data/provinces/{$kode}_*.json"));
        if (! is_array($matches) || $matches === []) {
            return null;
        }

        sort($matches);

        return $matches[0];
    }

    /**
     * @param  array<string, mixed>  $dataset
     * @return list<array<string, mixed>>
     */
    private function extractVillageEntries(array $dataset): array
    {
        foreach (['kampung', 'desa', 'gampong', 'nagari'] as $key) {
            if (isset($dataset[$key]) && is_array($dataset[$key])) {
                return $dataset[$key];
            }
        }

        return [];
    }

    /**
     * @return array{
     *     provinces: array<string, string>,
     *     regencies: array<string, array{province_id: string, name: string}>,
     *     districts: array<string, array{regency_id: string, name: string}>,
     *     villages: array<string, array{district_id: string, name: string}>
     * }
     */
    private function loadCsvMasterLookup(): array
    {
        $provinces = [];
        foreach ($this->readCsv('provinces.csv') as [$id, $name]) {
            $provinces[$id] = $name;
        }

        $regencies = [];
        foreach ($this->readCsv('regencies.csv') as [$id, $provId, $name]) {
            $regencies[$id] = ['province_id' => $provId, 'name' => $name];
        }

        $districts = [];
        foreach ($this->readCsv('districts.csv') as [$id, $regId, $name]) {
            $districts[$id] = ['regency_id' => $regId, 'name' => $name];
        }

        $villages = [];
        foreach ($this->readCsv('villages.csv') as [$id, $distId, $name]) {
            $villages[$id] = ['district_id' => $distId, 'name' => $name];
        }

        return [
            'provinces' => $provinces,
            'regencies' => $regencies,
            'districts' => $districts,
            'villages' => $villages,
        ];
    }

    /**
     * @return iterable<list<string>>
     */
    private function readCsv(string $filename): iterable
    {
        $path = database_path("data/wilayah/{$filename}");
        if (! is_readable($path)) {
            throw new RuntimeException("Master CSV wilayah tidak ditemukan: {$path}");
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Gagal membuka CSV wilayah: {$path}");
        }

        try {
            fgetcsv($handle);
            while (($row = fgetcsv($handle)) !== false) {
                if ($row === [null] || count($row) < 2) {
                    continue;
                }
                yield array_map(static fn (string $v): string => trim($v), $row);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<string, mixed>  $dataset
     * @param  array{
     *     provinces: array<string, string>,
     *     regencies: array<string, array{province_id: string, name: string}>,
     *     districts: array<string, array{regency_id: string, name: string}>,
     *     villages: array<string, array{district_id: string, name: string}>
     * }  $csv
     * @return list<string>
     */
    private function validateDataset(array $dataset, string $expectedKode, array $csv): array
    {
        $errors = [];

        $provKode = (string) ($dataset['provinsi']['kode_bps'] ?? '');
        if ($provKode !== $expectedKode) {
            $errors[] = "provinsi.kode_bps ({$provKode}) tidak cocok dengan argumen kode ({$expectedKode}).";
        }
        if (! isset($csv['provinces'][$provKode])) {
            $errors[] = "provinsi.kode_bps ({$provKode}) tidak terdaftar di provinces.csv.";
        }

        $seenPaketKeys = [];
        $checkProject = static function (array $proj, string $ctx) use (&$errors, &$seenPaketKeys): void {
            $kodePaket = (string) ($proj['kode_paket'] ?? '');
            $lpseKode = (string) ($proj['lpse_kode'] ?? '');
            if ($kodePaket === '' || $lpseKode === '') {
                $errors[] = "{$ctx}: kode_paket dan lpse_kode wajib diisi.";

                return;
            }
            $compositeKey = $lpseKode.'|'.$kodePaket;
            if (isset($seenPaketKeys[$compositeKey])) {
                $errors[] = "{$ctx}: duplikasi kode_paket {$compositeKey}.";
            }
            $seenPaketKeys[$compositeKey] = true;
        };

        foreach (($dataset['provinsi']['projects'] ?? []) as $i => $proj) {
            $checkProject($proj, "provinsi.projects[{$i}]");
        }

        foreach (($dataset['kabkota'] ?? []) as $i => $kab) {
            $kabKode = (string) ($kab['kode_bps'] ?? '');
            if (! isset($csv['regencies'][$kabKode])) {
                $errors[] = "kabkota[{$i}].kode_bps ({$kabKode}) tidak terdaftar di regencies.csv.";
            } elseif ($csv['regencies'][$kabKode]['province_id'] !== $provKode) {
                $errors[] = "kabkota[{$i}].kode_bps ({$kabKode}) bukan bagian dari provinsi {$provKode}.";
            }
            foreach (($kab['projects'] ?? []) as $j => $proj) {
                $checkProject($proj, "kabkota[{$kabKode}].projects[{$j}]");
            }
        }

        foreach (($dataset['kecamatan'] ?? []) as $i => $kec) {
            $kecKode = (string) ($kec['kode_bps'] ?? '');
            if (! isset($csv['districts'][$kecKode])) {
                $errors[] = "kecamatan[{$i}].kode_bps ({$kecKode}) tidak terdaftar di districts.csv.";
            } elseif (! str_starts_with($csv['districts'][$kecKode]['regency_id'], $provKode)) {
                $errors[] = "kecamatan[{$i}].kode_bps ({$kecKode}) bukan bagian dari provinsi {$provKode}.";
            }
        }

        foreach ($this->extractVillageEntries($dataset) as $i => $desa) {
            $desaKode = (string) ($desa['kode_bps'] ?? '');
            if (! isset($csv['villages'][$desaKode])) {
                $errors[] = "kampung/desa[{$i}].kode_bps ({$desaKode}) tidak terdaftar di villages.csv.";
            } elseif (! str_starts_with($csv['villages'][$desaKode]['district_id'], $provKode)) {
                $errors[] = "kampung/desa[{$i}].kode_bps ({$desaKode}) bukan bagian dari provinsi {$provKode}.";
            }
        }

        return $errors;
    }

    private function ensureNasionalWilayah(CarbonImmutable $now): Wilayah
    {
        $nasional = Wilayah::query()->where('kode_bps', '00')->first();
        if ($nasional !== null) {
            return $nasional;
        }

        DB::table('wilayah')->insert([
            'kode_bps' => '00',
            'nama' => 'Indonesia',
            'tipe' => 'nasional',
            'parent_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return Wilayah::query()->where('kode_bps', '00')->firstOrFail();
    }

    private function ensureWilayah(
        string $kodeBps,
        string $nama,
        string $tipe,
        ?int $parentId,
        ?float $lng,
        ?float $lat,
        CarbonImmutable $now,
    ): Wilayah {
        DB::table('wilayah')->upsert([
            [
                'kode_bps' => $kodeBps,
                'nama' => $nama,
                'tipe' => $tipe,
                'parent_id' => $parentId,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ], ['kode_bps'], ['nama', 'tipe', 'parent_id', 'updated_at']);

        $wilayah = Wilayah::query()->where('kode_bps', $kodeBps)->firstOrFail();

        if ($lng !== null && $lat !== null) {
            DB::statement(
                'UPDATE wilayah SET centroid = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ?',
                [$lng, $lat, $wilayah->id],
            );
        }

        return $wilayah;
    }

    private function upsertInstansi(string $nama, string $tipe, ?int $wilayahId, ?string $domainEmail): Instansi
    {
        $normalized = Str::lower(trim($nama));

        return Instansi::query()->updateOrCreate(
            ['nama_normalized' => $normalized, 'tipe' => $tipe],
            [
                'nama' => Str::limit($nama, 255, ''),
                'wilayah_id' => $wilayahId,
                'domain_email' => $domainEmail,
            ],
        );
    }

    private function upsertProgram(
        int $instansiId,
        ?int $wilayahId,
        int $tahun,
        string $kode,
        string $nama,
        float $pagu,
        ?float $realisasi,
        int $sumberDanaId,
        LevelPembelanjaan $level,
        bool $isTransfer,
        ?int $transferId,
        string $sumberUrl,
        ProvenanceLabel $provenance,
    ): Program {
        return Program::query()->updateOrCreate(
            [
                'instansi_id' => $instansiId,
                'tahun' => $tahun,
                'kode' => Str::limit($kode, 40, ''),
                'level_pembelanjaan' => $level->value,
            ],
            [
                'wilayah_id' => $wilayahId,
                'nama' => Str::limit($nama, 255, ''),
                'pagu' => $pagu,
                'realisasi' => $realisasi,
                'sumber_dana_id' => $sumberDanaId,
                'is_transfer' => $isTransfer,
                'transfer_id' => $transferId,
                'provenance_label' => $provenance,
                'sumber_url' => $sumberUrl,
                'diambil_pada' => now(),
            ],
        );
    }

    private function upsertPenyediaByName(string $nama, ?string $bentukUsaha, ?string $alamat, int $wilayahId): Penyedia
    {
        $normalized = Str::lower(trim($nama));
        $existing = Penyedia::query()->where('nama_normalized', $normalized)->first();
        if ($existing !== null) {
            return $existing;
        }

        return Penyedia::query()->create([
            'nama' => Str::limit(trim($nama), 255, ''),
            'nama_normalized' => $normalized,
            'npwp_hmac' => null,
            'bentuk_usaha' => $bentukUsaha ?? $this->inferBentukUsaha($nama),
            'alamat' => $alamat,
            'wilayah_id' => $wilayahId,
        ]);
    }

    private function inferBentukUsaha(string $nama): ?string
    {
        $upper = strtoupper(trim($nama));
        if (str_starts_with($upper, 'PT.') || str_starts_with($upper, 'PT ')) {
            return 'PT';
        }
        if (str_starts_with($upper, 'CV.') || str_starts_with($upper, 'CV ')) {
            return 'CV';
        }

        return null;
    }

    private function resolveSumberDanaId(string $kode): int
    {
        if (! isset($this->sumberDanaIds[$kode])) {
            throw new RuntimeException("Kode sumber_dana tidak dikenal: {$kode}");
        }

        return $this->sumberDanaIds[$kode];
    }

    private function upsertCoverage(
        int $wilayahId,
        int $tahun,
        string $jenisData,
        int $totalAvailable,
        ?int $totalExpected,
        ?float $coveragePct,
        string $status,
        string $sumberUrl,
        string $catatan,
        CarbonImmutable $now,
    ): void {
        DB::table('coverage_registry')->upsert([
            [
                'wilayah_id' => $wilayahId,
                'tahun' => $tahun,
                'jenis_data' => $jenisData,
                'total_available' => $totalAvailable,
                'total_expected' => $totalExpected,
                'coverage_pct' => $coveragePct,
                'status' => $status,
                'sumber_url' => $sumberUrl,
                'diambil_pada' => $now,
                'catatan_batasan' => $catatan !== '' ? $catatan : 'Data terverifikasi dari publikasi resmi pemerintah.',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ], ['wilayah_id', 'tahun', 'jenis_data'], [
            'total_available',
            'total_expected',
            'coverage_pct',
            'status',
            'sumber_url',
            'diambil_pada',
            'catatan_batasan',
            'updated_at',
        ]);
    }

    private function countSubtreePaket(string $kodeBps, int $tahun): int
    {
        $row = DB::selectOne(
            <<<'SQL'
                WITH RECURSIVE subtree AS (
                    SELECT id, 0 AS depth FROM wilayah WHERE kode_bps = ?
                    UNION ALL
                    SELECT w.id, s.depth + 1 FROM wilayah w INNER JOIN subtree s ON w.parent_id = s.id WHERE s.depth < 10
                )
                SELECT COUNT(*) AS cnt
                FROM paket
                WHERE tahun = ? AND wilayah_id IN (SELECT id FROM subtree)
            SQL,
            [$kodeBps, $tahun],
        );

        return (int) ($row->cnt ?? 0);
    }
}
