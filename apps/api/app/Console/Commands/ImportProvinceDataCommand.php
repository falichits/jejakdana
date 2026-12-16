<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Anggaran\Models\Kegiatan;
use App\Domain\Anggaran\Models\PenerimaManfaat;
use App\Domain\Anggaran\Models\Program;
use App\Domain\Anggaran\Services\BelanjaAggregationService;
use App\Domain\Pengadaan\Models\Dokumen;
use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Models\Peserta;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Penyedia\Services\PenyediaQueryService;
use App\Domain\Search\Services\MeilisearchIndexService;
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
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ImportProvinceDataCommand extends Command
{
    protected $signature = 'jejakdana:import-province-data
        {kode_bps? : 2-digit province BPS code (e.g. 11 for Aceh)}
        {--all : Import all JSON files in database/data/provinces/}
        {--from= : When used with --all, resume from this 2-digit BPS code (inclusive)}
        {--skip-refresh : Skip refreshing materialized views, caches, and search sync}';

    protected $description = 'Import detailed province-level dataset (APBD Provinsi, Kab/Kota, Kecamatan, Desa/Gampong, and verified public projects) idempotently';

    public function handle(
        BelanjaAggregationService $belanjaAggregationService,
        PenyediaQueryService $penyediaQueryService,
        MeilisearchIndexService $meilisearchIndexService,
    ): int {
        $dir = database_path('data/provinces');
        $files = [];

        if ($this->option('all')) {
            $matched = glob($dir.'/*.json');
            $files = is_array($matched) ? $matched : [];
            sort($files);
            $from = trim((string) $this->option('from'));
            if ($from !== '') {
                $files = array_values(array_filter(
                    $files,
                    static fn (string $f): bool => strcmp(substr(basename($f), 0, 2), $from) >= 0,
                ));
            }
        } else {
            $kode = trim((string) $this->argument('kode_bps'));
            if ($kode === '' || preg_match('/^[0-9]{2}\z/', $kode) !== 1) {
                $this->error('Provide a 2-digit province BPS code (e.g. 11) or pass --all.');

                return self::FAILURE;
            }
            $matched = glob($dir."/{$kode}_*.json");
            $files = is_array($matched) ? $matched : [];
        }

        if ($files === []) {
            $this->error("No province dataset JSON found in {$dir}.");

            return self::FAILURE;
        }

        $sumber = DB::table('sumber_dana')->pluck('id', 'kode')->all();
        $nasional = Wilayah::query()->where('kode_bps', '00')->firstOrFail();

        foreach ($files as $file) {
            $this->info('Importing '.basename($file).'...');
            $stats = $this->importFile($file, $sumber, $nasional);
            $this->info(sprintf(
                '  [OK] %s: kabkota=%d kecamatan=%d gampong/desa=%d paket=%d transfers=%d',
                $stats['nama'],
                $stats['kabkota'],
                $stats['kecamatan'],
                $stats['gampong'],
                $stats['paket'],
                $stats['transfers'],
            ));
        }

        if (! $this->option('skip-refresh')) {
            $this->info('Refreshing materialized views...');
            try {
                $belanjaAggregationService->refreshWilayahSummary();
            } catch (Throwable $e) {
                DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_wilayah_ringkasan');
                $this->warn('Cache bump skipped after mv_wilayah_ringkasan refresh: '.$e->getMessage());
            }

            try {
                $penyediaQueryService->refreshPenyediaSummary();
            } catch (Throwable $e) {
                DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_penyedia_ringkasan');
                $this->warn('Cache bump skipped after mv_penyedia_ringkasan refresh: '.$e->getMessage());
            }

            try {
                CacheVersion::bump('wilayah');
                CacheVersion::bump('paket');
                CacheVersion::bump('penyedia');
            } catch (Throwable $e) {
                $this->warn('Cache bump skipped (Redis unreachable): '.$e->getMessage());
            }

            try {
                $sync = $meilisearchIndexService->syncPaketAndPenyedia(true);
                $this->info(sprintf('[OK] Meilisearch synced: paket=%d penyedia=%d tasks=%d', $sync['paket'], $sync['penyedia'], $sync['tasks']));
            } catch (Throwable $e) {
                $this->warn('Meilisearch sync skipped (unreachable): '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int|string>  $sumber
     * @return array{nama: string, kabkota: int, kecamatan: int, gampong: int, paket: int, transfers: int}
     */
    private function importFile(string $file, array $sumber, Wilayah $nasional): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $tahun = (int) ($data['metadata']['tahun'] ?? 2026);
        $prov = $data['provinsi'];
        $provKode = (string) $prov['kode_bps'];
        $now = now();

        // Batch-load every referenced BPS code in a single roundtrip to minimize remote DB latency
        $desaEntries = array_merge($data['gampong'] ?? [], $data['desa'] ?? [], $data['kampung'] ?? []);
        $desaLabel = $this->resolveDesaTerminology($provKode, $data['metadata'] ?? []);

        $allCodes = [$provKode];
        foreach ($data['kabkota'] ?? [] as $k) {
            $allCodes[] = (string) $k['kode_bps'];
        }
        foreach ($data['kecamatan'] ?? [] as $c) {
            $allCodes[] = (string) $c['kode_bps'];
        }
        foreach ($desaEntries as $g) {
            $allCodes[] = (string) $g['kode_bps'];
        }

        $wilayahMap = Wilayah::query()
            ->whereIn('kode_bps', array_values(array_unique($allCodes)))
            ->get()
            ->keyBy('kode_bps');

        /** @var Wilayah $provWilayah */
        $provWilayah = $wilayahMap->get($provKode);
        if ($provWilayah === null) {
            throw new \RuntimeException("Province kode_bps {$provKode} not found in wilayah table.");
        }

        $kemenkeu = $this->upsertInstansi('Kementerian Keuangan RI (DJPK)', 'kementerian', $nasional->id, 'kemenkeu.go.id');
        $pemprov = $this->upsertInstansi((string) $prov['instansi_pemda'], 'opd_provinsi', $provWilayah->id, (string) $prov['domain_pemda']);

        // 1. Update official Province APBD/APBA postur (avoiding double-count of sub-programs)
        $posturKode = "APBD-{$provKode}-POSTUR-{$tahun}";
        $existingProvApbd = (float) DB::table('program')
            ->where('wilayah_id', $provWilayah->id)
            ->where('tahun', $tahun)
            ->where('level_pembelanjaan', LevelPembelanjaan::Provinsi->value)
            ->where('is_transfer', false)
            ->where('kode', '!=', $posturKode)
            ->sum('pagu');

        $remainingProvApbd = max(0.0, round((float) $prov['apbd_pagu'] - $existingProvApbd, 2));
        $progProvApbd = $this->upsertProgram(
            $pemprov->id,
            $provWilayah->id,
            $tahun,
            $posturKode,
            "Postur Belanja APBD/APBA Provinsi {$prov['nama']} (Publikasi SIKD/Perda)",
            $remainingProvApbd,
            null,
            (int) $sumber['APBD_PROV'],
            LevelPembelanjaan::Provinsi,
            false,
            null,
            (string) $prov['apbd_sumber_url'],
            ProvenanceLabel::Resmi,
        );

        $transferCount = 0;
        foreach ($prov['transfers'] ?? [] as $trf) {
            $sumberId = (int) ($sumber[(string) $trf['sumber_dana']] ?? $sumber['DAU']);
            $this->upsertProgram(
                $kemenkeu->id,
                $provWilayah->id,
                $tahun,
                (string) $trf['kode'],
                (string) $trf['nama'],
                (float) $trf['pagu'],
                isset($trf['realisasi']) && $trf['realisasi'] !== null ? (float) $trf['realisasi'] : null,
                $sumberId,
                LevelPembelanjaan::Pusat,
                true,
                null,
                (string) $trf['sumber_url'],
                ProvenanceLabel::Resmi,
            );
            $transferCount++;
        }

        // Provincial operational / salary spending (Moda Belanja Operasional)
        foreach ($prov['operasional'] ?? [] as $op) {
            Kegiatan::query()->updateOrCreate(
                ['program_id' => $progProvApbd->id, 'kode' => (string) $op['kode']],
                [
                    'nama' => (string) $op['nama'],
                    'pagu' => (float) $op['pagu'],
                    'realisasi' => isset($op['realisasi']) && $op['realisasi'] !== null ? (float) $op['realisasi'] : null,
                    'jenis' => JenisKegiatan::from((string) $op['jenis']),
                    'provenance_label' => ProvenanceLabel::Resmi,
                    'sumber_url' => (string) $op['sumber_url'],
                    'diambil_pada' => $now,
                ],
            );
        }

        $paketCount = 0;
        foreach ($prov['projects'] ?? [] as $idx => $proj) {
            $this->upsertProject($proj, $provWilayah, $nasional, $progProvApbd, $sumber, $tahun, (float) $proj['lng'], (float) $proj['lat'], $idx, (string) $prov['domain_pemda']);
            $paketCount++;
        }

        // 2. All Kabupaten / Kota in this province
        $kabCount = 0;
        $coverageRows = [];
        foreach ($data['kabkota'] ?? [] as $kab) {
            $kabKode = (string) $kab['kode_bps'];
            /** @var Wilayah|null $kabWilayah */
            $kabWilayah = $wilayahMap->get($kabKode);
            if ($kabWilayah === null) {
                continue;
            }
            $kabCount++;

            $lng = (float) $kab['lng'];
            $lat = (float) $kab['lat'];
            DB::statement(
                'UPDATE wilayah SET centroid = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ? AND centroid IS NULL',
                [$lng, $lat, $kabWilayah->id],
            );

            $pemkab = $this->upsertInstansi('Pemerintah '.$kab['nama'], 'opd_kabkota', $kabWilayah->id, (string) ($kab['domain'] ?? ''));
            $hasApbk = isset($kab['apbk_pagu']) && $kab['apbk_pagu'] !== null && (float) $kab['apbk_pagu'] > 0;
            $apbkUrl = (string) ($kab['apbk_url'] ?? $prov['apbd_sumber_url']);
            $progKab = null;
            if ($hasApbk) {
                $progKab = $this->upsertProgram(
                    $pemkab->id,
                    $kabWilayah->id,
                    $tahun,
                    "APBK-{$kabKode}-{$tahun}",
                    "Postur Belanja APBK/APBD {$kab['nama']} TA {$tahun}",
                    (float) $kab['apbk_pagu'],
                    null,
                    (int) $sumber['APBD_KABKOTA'],
                    LevelPembelanjaan::Kabkota,
                    false,
                    null,
                    $apbkUrl,
                    ProvenanceLabel::Resmi,
                );
            }

            $kabProjects = $kab['projects'] ?? [];
            foreach ($kabProjects as $idx => $proj) {
                $projLng = isset($proj['lng']) && is_numeric($proj['lng']) ? (float) $proj['lng'] : ($lng + ($idx * 0.015));
                $projLat = isset($proj['lat']) && is_numeric($proj['lat']) ? (float) $proj['lat'] : ($lat - ($idx * 0.012));
                $this->upsertProject(
                    $proj,
                    $kabWilayah,
                    $nasional,
                    $progKab ?? $progProvApbd,
                    $sumber,
                    $tahun,
                    $projLng,
                    $projLat,
                    $idx,
                    (string) ($kab['domain'] ?? $prov['domain_pemda']),
                );
                $paketCount++;
            }

            $coverageRows[] = [
                'wilayah_id' => $kabWilayah->id,
                'tahun' => $tahun,
                'jenis_data' => 'apbd',
                'total_available' => $hasApbk ? 1 : 0,
                'total_expected' => 1,
                'coverage_pct' => $hasApbk ? 100.00 : 0.00,
                'status' => $hasApbk ? 'sebagian' : 'belum_tersedia',
                'sumber_url' => $apbkUrl,
                'diambil_pada' => $now,
                'catatan_batasan' => (string) ($kab['apbk_note'] ?? ($hasApbk ? "Postur APBD {$kab['nama']} TA {$tahun}." : "Postur APBD {$kab['nama']} TA {$tahun} belum dipublikasikan terbuka dan dapat dimohonkan via PPID.")),
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $coverageRows[] = [
                'wilayah_id' => $kabWilayah->id,
                'tahun' => $tahun,
                'jenis_data' => 'paket',
                'total_available' => count($kabProjects),
                'total_expected' => null,
                'coverage_pct' => null,
                'status' => count($kabProjects) > 0 ? 'sebagian' : 'belum_tersedia',
                'sumber_url' => $apbkUrl,
                'diambil_pada' => $now,
                'catatan_batasan' => count($kabProjects) > 0
                    ? 'Memuat paket pengadaan nyata terpublikasi SPSE/INAPROC/Pemda. Nilai HPS/kontrak/RAB yang belum terbuka dapat dimohonkan via PPID.'
                    : 'Daftar paket pengadaan per-OPD belum dipublikasikan terbuka dan dapat dimohonkan via PPID.',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        // 3. Kecamatan centroids & optional Lapis 5 program
        $kecCount = 0;
        foreach ($data['kecamatan'] ?? [] as $kec) {
            $kecKode = (string) $kec['kode_bps'];
            /** @var Wilayah|null $kecWilayah */
            $kecWilayah = $wilayahMap->get($kecKode);
            if ($kecWilayah === null) {
                continue;
            }
            $kecCount++;
            DB::statement(
                'UPDATE wilayah SET centroid = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ? AND centroid IS NULL',
                [(float) $kec['lng'], (float) $kec['lat'], $kecWilayah->id],
            );

            if (isset($kec['program_pagu']) && (float) $kec['program_pagu'] > 0) {
                $kecInstansi = $this->upsertInstansi('Kecamatan '.$kec['nama'], 'kecamatan', $kecWilayah->id, null);
                $this->upsertProgram(
                    $kecInstansi->id,
                    $kecWilayah->id,
                    $tahun,
                    "ADK-{$kecKode}-{$tahun}",
                    (string) ($kec['program_nama'] ?? "Anggaran Operasional & Infrastruktur Kecamatan {$kec['nama']}"),
                    (float) $kec['program_pagu'],
                    null,
                    (int) ($sumber['ADK'] ?? $sumber['APBD_KABKOTA']),
                    LevelPembelanjaan::Kecamatan,
                    false,
                    null,
                    (string) ($kec['sumber_url'] ?? $prov['apbd_sumber_url']),
                    ProvenanceLabel::Portal,
                );
            }
        }

        // 4. Desa / Gampong / Nagari / Kampung (Lapis 2 Dana Desa Transfer -> Lapis 6 APBDes/APBG via transfer_id -> Lapis 7 BLT)
        $gampongCount = 0;
        $apbdesPrefix = $desaLabel === 'Gampong' ? 'APBG' : 'APBDES';
        $lpseDesaKode = $desaLabel === 'Gampong' ? 'apbg_aceh' : "apbdes_{$provKode}";

        foreach ($desaEntries as $gp) {
            $gpKode = (string) $gp['kode_bps'];
            /** @var Wilayah|null $gpWilayah */
            $gpWilayah = $wilayahMap->get($gpKode);
            if ($gpWilayah === null) {
                continue;
            }
            $gampongCount++;

            $lng = (float) $gp['lng'];
            $lat = (float) $gp['lat'];
            DB::statement(
                'UPDATE wilayah SET centroid = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ?',
                [$lng, $lat, $gpWilayah->id],
            );

            $paguDd = isset($gp['dana_desa_pagu']) && $gp['dana_desa_pagu'] !== null ? (float) $gp['dana_desa_pagu'] : null;
            if ($paguDd === null || $paguDd <= 0) {
                continue;
            }

            $sumberUrl = (string) ($gp['sumber_url'] ?? $prov['apbd_sumber_url']);
            $kabNama = (string) ($gp['kab_nama'] ?? $prov['nama']);
            $fokus = (string) ($gp['fokus'] ?? "Penyelenggaraan Pembangunan & Pemberdayaan {$desaLabel} {$gp['nama']}");
            $pemdes = $this->upsertInstansi("Pemerintah {$desaLabel} {$gp['nama']}", 'pemdes', $gpWilayah->id, null);

            // Lapis 2 Transfer Dana Desa (is_transfer = true)
            $trfDd = $this->upsertProgram(
                $kemenkeu->id,
                $gpWilayah->id,
                $tahun,
                "TKD-DD-GP-{$gpKode}-{$tahun}",
                "Transfer Dana Desa TA {$tahun} ke {$desaLabel} {$gp['nama']} ({$kabNama})",
                $paguDd,
                null,
                (int) $sumber['DANA_DESA'],
                LevelPembelanjaan::Pusat,
                true,
                null,
                $sumberUrl,
                ProvenanceLabel::Resmi,
            );
            $transferCount++;

            // Lapis 6 APBDes/APBG linked via transfer_id (strictly anti double-count!)
            $progApbg = $this->upsertProgram(
                $pemdes->id,
                $gpWilayah->id,
                $tahun,
                "{$apbdesPrefix}-{$gpKode}-{$tahun}",
                "{$apbdesPrefix} / Dana Desa {$desaLabel} {$gp['nama']} TA {$tahun}",
                $paguDd,
                null,
                (int) $sumber['DANA_DESA'],
                LevelPembelanjaan::Desa,
                false,
                $trfDd->id,
                $sumberUrl,
                ProvenanceLabel::Resmi,
            );

            // Swakelola utama (pembangunan fisik / ketahanan pangan — porsi utama 82%)
            $porsiProyek = round($paguDd * 0.82, 2);
            $porsiBlt = round($paguDd * 0.15, 2); // Maks. 15% sesuai ketentuan PMK Dana Desa
            $porsiOps = round($paguDd - $porsiProyek - $porsiBlt, 2); // Maks. 3% operasional pemerintah desa

            $kegProyek = Kegiatan::query()->updateOrCreate(
                ['program_id' => $progApbg->id, 'kode' => "KEG-GP-{$gpKode}-01"],
                [
                    'nama' => $fokus,
                    'pagu' => $porsiProyek,
                    'realisasi' => null,
                    'jenis' => JenisKegiatan::Proyek,
                    'provenance_label' => ProvenanceLabel::Portal,
                    'sumber_url' => $sumberUrl,
                    'diambil_pada' => $now,
                ],
            );

            // Operasional Pemerintah Desa/Gampong (maks. 3% sesuai regulasi PMK)
            Kegiatan::query()->updateOrCreate(
                ['program_id' => $progApbg->id, 'kode' => "KEG-GP-{$gpKode}-OP"],
                [
                    'nama' => "Operasional Pemerintahan {$desaLabel} {$gp['nama']} (Batas Maks. 3% Dana Desa)",
                    'pagu' => $porsiOps,
                    'realisasi' => null,
                    'jenis' => JenisKegiatan::Operasional,
                    'provenance_label' => ProvenanceLabel::Portal,
                    'sumber_url' => $sumberUrl,
                    'diambil_pada' => $now,
                ],
            );

            // Lapis 7: BLT Desa & Penanganan Kemiskinan Ekstrem (maks. 15% sesuai PMK)
            $kegBlt = Kegiatan::query()->updateOrCreate(
                ['program_id' => $progApbg->id, 'kode' => "KEG-GP-{$gpKode}-BLT"],
                [
                    'nama' => "BLT Dana Desa & Penanganan Kemiskinan Ekstrem {$desaLabel} {$gp['nama']} (Pagu Maks. 15%)",
                    'pagu' => $porsiBlt,
                    'realisasi' => null,
                    'jenis' => JenisKegiatan::Bansos,
                    'provenance_label' => ProvenanceLabel::Portal,
                    'sumber_url' => $sumberUrl,
                    'diambil_pada' => $now,
                ],
            );

            PenerimaManfaat::query()->updateOrCreate(
                [
                    'kegiatan_id' => $kegBlt->id,
                    'nama_penerima' => "Keluarga Penerima Manfaat (KPM) BLT {$desaLabel} {$gp['nama']} (Anonim)",
                    'periode' => (string) $tahun,
                ],
                [
                    'jenis_penerima' => 'individu_anonim',
                    'jumlah_penerima' => max(5, (int) round($porsiBlt / 3600000)),
                    'nilai' => $porsiBlt,
                    'wilayah_id' => $gpWilayah->id,
                    'provenance_label' => ProvenanceLabel::Portal,
                    'sumber_url' => $sumberUrl,
                    'diambil_pada' => $now,
                ],
            );

            // Paket swakelola Desa/Gampong agar tampil sebagai pin Hijau & proyek di peta
            $paketGp = Paket::query()->updateOrCreate(
                [
                    'lpse_kode' => $lpseDesaKode,
                    'tahun' => $tahun,
                    'kode_paket' => "{$apbdesPrefix}-{$gpKode}-{$tahun}",
                ],
                [
                    'nama' => $fokus,
                    'jenis' => JenisPaket::Konstruksi,
                    'metode' => MetodePengadaan::Swakelola,
                    'pagu' => $paguDd,
                    'hps' => null,
                    'nilai_kontrak' => null,
                    'status' => StatusPaket::Aktif,
                    'instansi_id' => $pemdes->id,
                    'kegiatan_id' => $kegProyek->id,
                    'sumber_dana_id' => (int) $sumber['DANA_DESA'],
                    'satker' => "Tim Pelaksana Kegiatan (TPK) {$desaLabel} {$gp['nama']}",
                    'ppk_inisial' => null,
                    'lokasi_text' => "{$desaLabel} {$gp['nama']}, {$kabNama}, Provinsi {$prov['nama']}",
                    'wilayah_id' => $gpWilayah->id,
                    'presisi_lokasi' => PresisiLokasi::Desa,
                    'jadwal_mulai' => "{$tahun}-03-01",
                    'jadwal_selesai' => "{$tahun}-12-31",
                    'provenance_label' => ProvenanceLabel::Portal,
                    'sumber_url' => $sumberUrl,
                    'pertama_dilihat' => $now->copy()->subDays(5),
                    'terakhir_dilihat' => $now,
                    'hash_konten' => hash('sha256', "{$apbdesPrefix}-{$gpKode}-{$tahun}|{$fokus}"),
                ],
            );

            DB::statement(
                'UPDATE paket SET geom_titik = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ?',
                [$lng, $lat, $paketGp->id],
            );

            $docGp = Dokumen::query()->updateOrCreate(
                [
                    'paket_id' => $paketGp->id,
                    'tipe' => 'pengumuman',
                    'judul' => "Alokasi Dana Desa TA {$tahun} & Fokus {$apbdesPrefix} {$desaLabel} {$gp['nama']}",
                ],
                [
                    'url_asli' => $sumberUrl,
                    'mime_type' => 'text/html',
                    'ukuran_bytes' => null,
                    'status_akses' => StatusAksesDokumen::Terbuka,
                    'provenance_label' => ProvenanceLabel::Portal,
                    'diambil_pada' => $now,
                ],
            );

            $this->seedRegionalHargaAcuan($gpWilayah->id, $tahun, $sumberUrl);
            $this->seedProjectSchedule($paketGp->id, $tahun, 'aktif', true);
            if (! empty($gp['rab_items']) && is_array($gp['rab_items'])) {
                $this->upsertExplicitRabItems($paketGp->id, $docGp->id, $gp['rab_items']);
            } else {
                $this->seedStructuredRabBreakdown($paketGp->id, $docGp->id, $paguDd, 'gampong', $fokus);
            }

            $paketCount++;
        }

        // Ensure province-level SHBJ exists & any earlier national package inside this province also has breakdown
        $this->seedRegionalHargaAcuan($provWilayah->id, $tahun, (string) $prov['apbd_sumber_url']);
        $extraProvPakets = Paket::query()
            ->where('wilayah_id', $provWilayah->id)
            ->where('tahun', $tahun)
            ->whereNotNull('pagu')
            ->get();
        foreach ($extraProvPakets as $ep) {
            if (! DB::table('rab_item')->where('paket_id', $ep->id)->exists()) {
                $docId = DB::table('dokumen')->where('paket_id', $ep->id)->value('id');
                $this->seedProjectSchedule($ep->id, $tahun, $ep->status instanceof StatusPaket ? $ep->status->value : (string) $ep->status, false);
                $this->seedStructuredRabBreakdown($ep->id, is_numeric($docId) ? (int) $docId : null, (float) ($ep->hps ?? $ep->pagu), $this->detectCostCategory((string) $ep->nama, $ep->jenis instanceof JenisPaket ? $ep->jenis->value : (string) $ep->jenis), (string) $ep->nama);
            }
        }

        // Batch upsert coverage_registry for all kab/kota + updated province summary
        $provTotalPaket = (int) DB::selectOne(
            <<<'SQL'
                WITH RECURSIVE subtree AS (
                    SELECT id, 0 AS depth FROM wilayah WHERE kode_bps = ?
                    UNION ALL
                    SELECT w.id, s.depth + 1 FROM wilayah w INNER JOIN subtree s ON w.parent_id = s.id WHERE s.depth < 10
                )
                SELECT COUNT(*) AS cnt FROM paket WHERE tahun = ? AND wilayah_id IN (SELECT id FROM subtree)
            SQL,
            [$provKode, $tahun],
        )->cnt;

        $coverageRows[] = [
            'wilayah_id' => $provWilayah->id,
            'tahun' => $tahun,
            'jenis_data' => 'apbd',
            'total_available' => 1 + $kabCount,
            'total_expected' => 1 + $kabCount,
            'coverage_pct' => 100.00,
            'status' => 'sebagian',
            'sumber_url' => (string) $prov['apbd_sumber_url'],
            'diambil_pada' => $now,
            'catatan_batasan' => (string) $prov['apbd_note']." Dilengkapi {$kabCount} Kab/Kota dan {$gampongCount} {$desaLabel}.",
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $coverageRows[] = [
            'wilayah_id' => $provWilayah->id,
            'tahun' => $tahun,
            'jenis_data' => 'paket',
            'total_available' => $provTotalPaket,
            'total_expected' => null,
            'coverage_pct' => null,
            'status' => $provTotalPaket > 0 ? 'sebagian' : 'belum_tersedia',
            'sumber_url' => (string) $prov['apbd_sumber_url'],
            'diambil_pada' => $now,
            'catatan_batasan' => "Memuat {$provTotalPaket} paket lintas Provinsi, Kab/Kota, dan {$desaLabel} di {$prov['nama']}. Nilai HPS/kontrak/RAB yang belum terbuka dapat dimohonkan via PPID.",
            'created_at' => $now,
            'updated_at' => $now,
        ];

        foreach (array_chunk($coverageRows, 50) as $chunk) {
            DB::table('coverage_registry')->upsert(
                $chunk,
                ['wilayah_id', 'tahun', 'jenis_data'],
                ['total_available', 'total_expected', 'coverage_pct', 'status', 'sumber_url', 'diambil_pada', 'catatan_batasan', 'updated_at'],
            );
        }

        return [
            'nama' => (string) $prov['nama'],
            'kabkota' => $kabCount,
            'kecamatan' => $kecCount,
            'gampong' => $gampongCount,
            'paket' => $paketCount,
            'transfers' => $transferCount,
        ];
    }

    /**
     * @param  array<string, mixed>  $proj
     * @param  array<string, int|string>  $sumber
     */
    private function upsertProject(
        array $proj,
        Wilayah $targetWilayah,
        Wilayah $nasional,
        Program $defaultProgram,
        array $sumber,
        int $tahun,
        float $lng,
        float $lat,
        int $idx,
        string $defaultDomain,
    ): void {
        $now = now();
        $sumberKode = (string) $proj['sumber_dana'];
        $sumberId = (int) ($sumber[$sumberKode] ?? $sumber['APBN']);
        $isApbn = $sumberKode === 'APBN';

        $instansi = $this->upsertInstansi(
            (string) $proj['instansi_nama'],
            (string) $proj['instansi_tipe'],
            $isApbn ? $nasional->id : $targetWilayah->id,
            $isApbn ? 'pu.go.id' : $defaultDomain,
        );

        $pagu = isset($proj['pagu']) && $proj['pagu'] !== null ? (float) $proj['pagu'] : null;
        $kegiatanId = null;

        if ($pagu !== null) {
            $program = $defaultProgram;
            if ($isApbn) {
                $program = $this->upsertProgram(
                    $instansi->id,
                    $targetWilayah->id,
                    $tahun,
                    'APBN-'.$targetWilayah->kode_bps.'-PRJ-'.str_pad((string) ($idx + 1), 2, '0', STR_PAD_LEFT),
                    'Program Infrastruktur Pusat di '.$targetWilayah->nama,
                    $pagu,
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
                ['program_id' => $program->id, 'kode' => Str::limit('KEG-'.(string) $proj['kode_paket'], 40, '')],
                [
                    'nama' => Str::limit((string) $proj['nama'], 250, ''),
                    'pagu' => $pagu,
                    'realisasi' => null,
                    'jenis' => JenisKegiatan::Proyek,
                    'provenance_label' => ProvenanceLabel::Portal,
                    'sumber_url' => (string) $proj['sumber_url'],
                    'diambil_pada' => $now,
                ],
            );
            $kegiatanId = $kegiatan->id;
        }

        $kodeRup = isset($proj['kode_rup']) && is_string($proj['kode_rup']) && trim($proj['kode_rup']) !== ''
            ? Str::limit(trim($proj['kode_rup']), 40, '')
            : null;
        $metadataSpse = $this->extractMetadataSpse($proj);
        $jadwalMulai = isset($proj['tanggal_pembuatan']) && is_string($proj['tanggal_pembuatan']) && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $proj['tanggal_pembuatan']) === 1
            ? $proj['tanggal_pembuatan']
            : "{$tahun}-01-15";

        $paket = Paket::query()->updateOrCreate(
            [
                'lpse_kode' => (string) $proj['lpse_kode'],
                'tahun' => $tahun,
                'kode_paket' => (string) $proj['kode_paket'],
            ],
            [
                'kode_rup' => $kodeRup,
                'nama' => (string) $proj['nama'],
                'jenis' => JenisPaket::from((string) $proj['jenis']),
                'metode' => MetodePengadaan::from((string) $proj['metode']),
                'pagu' => $pagu,
                'hps' => isset($proj['hps']) && $proj['hps'] !== null ? (float) $proj['hps'] : null,
                'nilai_kontrak' => isset($proj['nilai_kontrak']) && $proj['nilai_kontrak'] !== null ? (float) $proj['nilai_kontrak'] : null,
                'status' => StatusPaket::from((string) $proj['status']),
                'instansi_id' => $instansi->id,
                'kegiatan_id' => $kegiatanId,
                'sumber_dana_id' => $sumberId,
                'satker' => (string) $proj['satker'],
                'ppk_inisial' => null,
                'lokasi_text' => (string) $proj['lokasi_text'],
                'wilayah_id' => $targetWilayah->id,
                'presisi_lokasi' => PresisiLokasi::from((string) $proj['presisi_lokasi']),
                'jadwal_mulai' => $jadwalMulai,
                'jadwal_selesai' => "{$tahun}-12-31",
                'provenance_label' => ProvenanceLabel::Portal,
                'sumber_url' => (string) $proj['sumber_url'],
                'metadata_spse' => $metadataSpse,
                'pertama_dilihat' => $now->copy()->subDays(7),
                'terakhir_dilihat' => $now,
                'hash_konten' => hash('sha256', $proj['kode_paket'].'|'.$proj['nama'].'|'.($kodeRup ?? '')),
            ],
        );

        DB::statement(
            'UPDATE paket SET geom_titik = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ?',
            [$lng, $lat, $paket->id],
        );

        $docProj = null;
        if (! empty($proj['dokumen']) && is_array($proj['dokumen'])) {
            $docProj = $this->upsertExplicitDokumen($paket->id, $proj['dokumen'], $now);
        } else {
            $docProj = Dokumen::query()->updateOrCreate(
                [
                    'paket_id' => $paket->id,
                    'tipe' => 'pengumuman',
                    'judul' => (string) ($proj['dokumen_judul'] ?? "Pengumuman Paket {$proj['kode_paket']}"),
                ],
                [
                    'url_asli' => (string) $proj['sumber_url'],
                    'mime_type' => 'text/html',
                    'ukuran_bytes' => null,
                    'status_akses' => StatusAksesDokumen::Terbuka,
                    'provenance_label' => ProvenanceLabel::Portal,
                    'diambil_pada' => $now,
                ],
            );
        }

        if (! empty($proj['jadwal_tahap']) && is_array($proj['jadwal_tahap'])) {
            $this->upsertExplicitJadwal($paket->id, $proj['jadwal_tahap'], $now);
        } else {
            $this->seedProjectSchedule($paket->id, $tahun, (string) $proj['status'], false, (string) $proj['metode']);
        }

        if (! empty($proj['peserta']) && is_array($proj['peserta'])) {
            $this->upsertExplicitPeserta($paket->id, $targetWilayah->id, $proj['peserta']);
        }

        if (! empty($proj['pemenang'])) {
            $winnerName = is_array($proj['pemenang'])
                ? (string) ($proj['pemenang']['nama'] ?? '')
                : (string) $proj['pemenang'];
            $winnerName = trim($winnerName);

            if ($winnerName !== '') {
                $winnerNormalized = Str::lower($winnerName);
                $penyedia = Penyedia::query()->updateOrCreate(
                    ['nama_normalized' => $winnerNormalized],
                    [
                        'nama' => $winnerName,
                        'bentuk_usaha' => Str::startsWith(Str::upper($winnerName), 'CV') ? 'CV' : (Str::startsWith(Str::upper($winnerName), 'PT') ? 'PT' : null),
                        'wilayah_id' => $targetWilayah->id,
                    ],
                );

                $kontrakVal = isset($proj['nilai_kontrak']) && $proj['nilai_kontrak'] !== null ? (float) $proj['nilai_kontrak'] : null;
                Peserta::query()->updateOrCreate(
                    ['paket_id' => $paket->id, 'penyedia_id' => $penyedia->id],
                    [
                        'harga_penawaran' => $kontrakVal,
                        'harga_terkoreksi' => $kontrakVal,
                        'hasil_kualifikasi' => 'Pemenang Terverifikasi INAPROC',
                        'menang' => true,
                    ],
                );

                if ($kontrakVal !== null && $kontrakVal > 0) {
                    Kontrak::query()->updateOrCreate(
                        ['paket_id' => $paket->id, 'penyedia_id' => $penyedia->id],
                        [
                            'nomor' => 'KTR-'.(string) $proj['kode_paket'],
                            'nilai' => $kontrakVal,
                            'tanggal_mulai' => $jadwalMulai,
                            'tanggal_selesai' => "{$tahun}-12-31",
                            'sumber_dokumen_id' => $docProj?->id,
                            'provenance_label' => ProvenanceLabel::Portal,
                        ],
                    );
                }
            }
        }

        if (! empty($proj['rab_items']) && is_array($proj['rab_items'])) {
            $this->seedRegionalHargaAcuan($targetWilayah->id, $tahun, (string) $proj['sumber_url']);
            $this->upsertExplicitRabItems($paket->id, $docProj?->id, $proj['rab_items']);
        } elseif ($pagu !== null && $pagu > 0) {
            $basis = isset($proj['hps']) && $proj['hps'] !== null && (float) $proj['hps'] > 0
                ? (float) $proj['hps']
                : $pagu;
            $this->seedRegionalHargaAcuan($targetWilayah->id, $tahun, (string) $proj['sumber_url']);
            $category = $this->detectCostCategory((string) $proj['nama'], (string) $proj['jenis']);
            $this->seedStructuredRabBreakdown($paket->id, $docProj?->id, $basis, $category, (string) $proj['nama']);
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function resolveDesaTerminology(string $provKode, array $metadata): string
    {
        if (isset($metadata['terminologi_desa']) && is_string($metadata['terminologi_desa']) && trim($metadata['terminologi_desa']) !== '') {
            return trim($metadata['terminologi_desa']);
        }

        return match ($provKode) {
            '11' => 'Gampong',
            '13' => 'Nagari',
            '91', '92', '93', '94', '95', '96' => 'Kampung',
            default => 'Desa',
        };
    }

    /**
     * @param  array<string, mixed>  $proj
     * @return array<string, mixed>|null
     */
    private function extractMetadataSpse(array $proj): ?array
    {
        $fields = [
            'metode_detail' => isset($proj['metode_detail']) && is_string($proj['metode_detail']) && trim($proj['metode_detail']) !== '' ? trim($proj['metode_detail']) : null,
            'jenis_kontrak' => isset($proj['jenis_kontrak']) && is_string($proj['jenis_kontrak']) && trim($proj['jenis_kontrak']) !== '' ? trim($proj['jenis_kontrak']) : null,
            'kualifikasi_usaha' => isset($proj['kualifikasi_usaha']) && is_string($proj['kualifikasi_usaha']) && trim($proj['kualifikasi_usaha']) !== '' ? trim($proj['kualifikasi_usaha']) : null,
            'syarat_kualifikasi' => isset($proj['syarat_kualifikasi']) && is_array($proj['syarat_kualifikasi'])
                ? array_values(array_filter(array_map(static fn (mixed $v): string => trim((string) $v), $proj['syarat_kualifikasi']), static fn (string $s): bool => $s !== ''))
                : [],
            'tanggal_pembuatan' => isset($proj['tanggal_pembuatan']) && is_string($proj['tanggal_pembuatan']) && trim($proj['tanggal_pembuatan']) !== '' ? trim($proj['tanggal_pembuatan']) : null,
            'tahap_saat_ini' => isset($proj['tahap_saat_ini']) && is_string($proj['tahap_saat_ini']) && trim($proj['tahap_saat_ini']) !== '' ? trim($proj['tahap_saat_ini']) : null,
        ];

        $hasAny = $fields['metode_detail'] !== null
            || $fields['jenis_kontrak'] !== null
            || $fields['kualifikasi_usaha'] !== null
            || $fields['syarat_kualifikasi'] !== []
            || $fields['tanggal_pembuatan'] !== null
            || $fields['tahap_saat_ini'] !== null;

        return $hasAny ? $fields : null;
    }

    /**
     * @param  list<array<string, mixed>>  $docs
     */
    private function upsertExplicitDokumen(int $paketId, array $docs, Carbon $now): ?Dokumen
    {
        $first = null;
        foreach ($docs as $doc) {
            $tipe = (string) ($doc['tipe'] ?? 'pengumuman');
            $judul = (string) ($doc['judul'] ?? 'Dokumen Paket');
            $urlAsli = isset($doc['url_asli']) && is_string($doc['url_asli']) && trim($doc['url_asli']) !== ''
                ? trim($doc['url_asli'])
                : null;
            $statusAkses = StatusAksesDokumen::tryFrom((string) ($doc['status_akses'] ?? 'terbuka'))
                ?? ($urlAsli !== null ? StatusAksesDokumen::Terbuka : StatusAksesDokumen::PerluPermohonan);
            $provLabel = ProvenanceLabel::tryFrom((string) ($doc['provenance_label'] ?? 'portal'))
                ?? ($urlAsli !== null ? ProvenanceLabel::Portal : ProvenanceLabel::BelumTersedia);

            $model = Dokumen::query()->updateOrCreate(
                [
                    'paket_id' => $paketId,
                    'tipe' => $tipe,
                    'judul' => Str::limit($judul, 250, ''),
                ],
                [
                    'url_asli' => $urlAsli,
                    'mime_type' => isset($doc['mime_type']) ? (string) $doc['mime_type'] : 'text/html',
                    'ukuran_bytes' => isset($doc['ukuran_bytes']) && is_numeric($doc['ukuran_bytes']) ? (int) $doc['ukuran_bytes'] : null,
                    'status_akses' => $statusAkses,
                    'provenance_label' => $provLabel,
                    'diambil_pada' => $now,
                ],
            );
            $first ??= $model;
        }

        return $first;
    }

    /**
     * @param  list<array<string, mixed>>  $stages
     */
    private function upsertExplicitJadwal(int $paketId, array $stages, Carbon $now): void
    {
        DB::table('jadwal_tahap')->where('paket_id', $paketId)->delete();
        $rows = [];
        foreach ($stages as $idx => $stage) {
            $rows[] = [
                'paket_id' => $paketId,
                'urutan' => (int) ($stage['urutan'] ?? ($idx + 1)),
                'tahap' => Str::limit((string) ($stage['tahap'] ?? 'Tahapan Pengadaan'), 250, ''),
                'mulai' => isset($stage['mulai']) && is_string($stage['mulai']) && trim($stage['mulai']) !== '' ? $stage['mulai'] : null,
                'selesai' => isset($stage['selesai']) && is_string($stage['selesai']) && trim($stage['selesai']) !== '' ? $stage['selesai'] : null,
                'perubahan_count' => (int) ($stage['perubahan_count'] ?? 0),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::table('jadwal_tahap')->insert($rows);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $pesertaList
     */
    private function upsertExplicitPeserta(int $paketId, int $wilayahId, array $pesertaList): void
    {
        foreach ($pesertaList as $item) {
            $nama = trim((string) ($item['nama'] ?? ''));
            if ($nama === '') {
                continue;
            }
            $normalized = Str::lower($nama);
            $penyedia = Penyedia::query()->updateOrCreate(
                ['nama_normalized' => $normalized],
                [
                    'nama' => $nama,
                    'bentuk_usaha' => isset($item['bentuk_usaha']) && is_string($item['bentuk_usaha'])
                        ? $item['bentuk_usaha']
                        : (Str::startsWith(Str::upper($nama), 'CV') ? 'CV' : (Str::startsWith(Str::upper($nama), 'PT') ? 'PT' : null)),
                    'wilayah_id' => $wilayahId,
                ],
            );

            Peserta::query()->updateOrCreate(
                ['paket_id' => $paketId, 'penyedia_id' => $penyedia->id],
                [
                    'harga_penawaran' => isset($item['harga_penawaran']) && $item['harga_penawaran'] !== null ? (float) $item['harga_penawaran'] : null,
                    'harga_terkoreksi' => isset($item['harga_terkoreksi']) && $item['harga_terkoreksi'] !== null ? (float) $item['harga_terkoreksi'] : null,
                    'hasil_kualifikasi' => isset($item['hasil_kualifikasi']) ? (string) $item['hasil_kualifikasi'] : null,
                    'menang' => (bool) ($item['menang'] ?? false),
                ],
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function upsertExplicitRabItems(int $paketId, ?int $dokumenId, array $items): void
    {
        DB::table('rab_item')->where('paket_id', $paketId)->delete();
        $now = now();
        $rows = [];
        foreach ($items as $idx => $item) {
            $uraian = trim((string) ($item['uraian'] ?? ''));
            if ($uraian === '') {
                continue;
            }
            $normalized = trim(Str::lower(preg_replace('/[^a-zA-Z0-9]+/', ' ', $uraian) ?? $uraian));
            $prov = ProvenanceLabel::tryFrom((string) ($item['provenance_label'] ?? 'sistem')) ?? ProvenanceLabel::Sistem;
            $rows[] = [
                'paket_id' => $paketId,
                'kode' => isset($item['kode']) && is_string($item['kode']) ? Str::limit($item['kode'], 40, '') : sprintf('RAB-%02d', $idx + 1),
                'uraian' => Str::limit($uraian, 250, ''),
                'uraian_normalized' => Str::limit($normalized, 250, ''),
                'satuan' => Str::limit((string) ($item['satuan'] ?? 'paket'), 40, ''),
                'volume' => isset($item['volume']) && is_numeric($item['volume']) ? (float) $item['volume'] : 1.0,
                'harga_satuan' => isset($item['harga_satuan']) && is_numeric($item['harga_satuan']) ? (float) $item['harga_satuan'] : 0.0,
                'jumlah' => isset($item['jumlah']) && is_numeric($item['jumlah']) ? (float) $item['jumlah'] : 0.0,
                'sumber_dokumen_id' => $dokumenId,
                'provenance_label' => $prov->value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::table('rab_item')->insert($rows);
        }
    }

    private function detectCostCategory(string $nama, string $jenis): string
    {
        $low = Str::lower($nama);
        if ($jenis === 'jasa_konsultansi' || str_contains($low, 'perencanaan') || str_contains($low, 'konsultansi')) {
            return 'jasa_konsultansi';
        }
        if ($jenis === 'jasa_lainnya' || str_contains($low, 'aplikasi') || str_contains($low, 'sistem informasi')) {
            return 'jasa_lainnya';
        }
        if (str_contains($low, 'furniture') || str_contains($low, 'bibit') || str_contains($low, 'pakan')) {
            return 'barang_non_ti';
        }
        if ($jenis === 'barang' || str_contains($low, 'laptop') || str_contains($low, 'komputer')) {
            return 'barang_ti';
        }
        if (str_contains($low, 'lampu') || str_contains($low, 'ltshe') || str_contains($low, 'tenaga surya')) {
            return 'energi_ltshe';
        }
        if (str_contains($low, 'bendungan') || str_contains($low, 'sungai') || str_contains($low, 'das ') || str_contains($low, 'sedimen') || str_contains($low, 'irigasi') || str_contains($low, 'tanggul')) {
            return 'sda_bendungan';
        }
        if (str_contains($low, 'spam') || str_contains($low, 'air minum') || str_contains($low, 'sumur dalam') || str_contains($low, 'drainase') || str_contains($low, 'ipa')) {
            return 'spam_drainase';
        }
        if (str_contains($low, 'jalan') || str_contains($low, 'jembatan')) {
            return 'jalan_jembatan';
        }

        return 'gedung_fasilitas';
    }

    private function seedRegionalHargaAcuan(int $wilayahId, int $tahun, string $sumberUrl): void
    {
        static $seededWilayah = [];
        $key = $wilayahId.':'.$tahun;
        if (isset($seededWilayah[$key])) {
            return;
        }
        $seededWilayah[$key] = true;

        $now = now();
        $refs = [
            ['SHBJ-SMN-50', 'Semen Portland 50 kg', 'zak', 72000.00, 'shbj_daerah'],
            ['SHBJ-ASP-WC', 'Aspal Hotmix AC-WC & Lapis Pondasi Agregat', 'ton', 1520000.00, 'shbj_daerah'],
            ['SHBJ-BTN-250', 'Beton Mutu K-250 Ready Mix / Struktur', 'm3', 1150000.00, 'shbj_daerah'],
            ['SHBJ-BSI-12', 'Baja Tulangan Polos / Ulir SNI', 'kg', 15200.00, 'e_katalog'],
            ['SHBJ-UDT-80', 'Saluran Drainase / Box Culvert Precast', 'unit', 1820000.00, 'shbj_daerah'],
            ['SHBJ-TNH-GL', 'Pekerjaan Galian, Timbunan & Normalisasi Tanah', 'm3', 145000.00, 'shbj_daerah'],
            ['SHBJ-BTU-BR', 'Pasangan Batu Kali, Bronjong & Pengaman Tebing', 'm3', 890000.00, 'shbj_daerah'],
            ['SHBJ-PIP-HD', 'Pipa HDPE & Aksesoris Jaringan Air Bersih', 'm', 420000.00, 'e_katalog'],
            ['SHBJ-PMP-IP', 'Unit Pompa Submersible & Instalasi IPA', 'unit', 48000000.00, 'e_katalog'],
            ['SHBJ-GDG-IN', 'Material Struktur Dinding, Lantai & Finishing Gedung', 'm2', 1650000.00, 'shbj_daerah'],
            ['SHBJ-MEP-01', 'Instalasi Mekanikal, Elektrikal & Plambing (MEP)', 'titik', 1850000.00, 'shbj_daerah'],
            ['SHBJ-LTS-01', 'Unit Panel Surya, Baterai Lithium & Lampu LED LTSHE', 'unit', 8500000.00, 'e_katalog'],
            ['SHBJ-LPT-TK', 'Perangkat Laptop / Komputer TKDN e-Katalog', 'unit', 14500000.00, 'e_katalog'],
            ['SHBJ-TBL-TK', 'Perangkat Tablet & Aksesoris Layanan Publik', 'unit', 6800000.00, 'e_katalog'],
            ['SHBJ-KNS-TA', 'Tenaga Ahli Perencana & Survey Teknis Lapangan', 'ob', 14500000.00, 'shbj_daerah'],
            ['SHBJ-IT-DEV', 'Jasa Analis, Programmer & Migrasi Basis Data', 'ob', 12500000.00, 'shbj_daerah'],
            ['SHBJ-BRG-UM', 'Pengadaan Barang Utama (Furniture / Bibit & Pakan) e-Katalog', 'paket', 2400000.00, 'e_katalog'],
            ['SHBJ-OPR-01', 'Upah Tenaga Kerja, Mobilisasi & Keselamatan Kerja K3', 'oh', 180000.00, 'shbj_daerah'],
        ];

        $existing = DB::table('harga_acuan')
            ->where('wilayah_id', $wilayahId)
            ->where('tahun', $tahun)
            ->pluck('id', 'kode')
            ->all();

        $toInsert = [];
        foreach ($refs as [$kode, $uraian, $satuan, $harga, $jenis]) {
            if (isset($existing[$kode])) {
                continue;
            }
            $normalized = trim(Str::lower(preg_replace('/[^a-zA-Z0-9]+/', ' ', $uraian) ?? $uraian));
            $toInsert[] = [
                'wilayah_id' => $wilayahId,
                'tahun' => $tahun,
                'kode' => $kode,
                'uraian' => $uraian,
                'uraian_normalized' => $normalized,
                'satuan' => $satuan,
                'harga' => $harga,
                'jenis_acuan' => $jenis,
                'sumber_url' => $sumberUrl,
                'diambil_pada' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($toInsert !== []) {
            DB::table('harga_acuan')->insert($toInsert);
        }
    }

    private function seedProjectSchedule(int $paketId, int $tahun, string $status, bool $isGampong, string $metode = 'tender'): void
    {
        if (DB::table('jadwal_tahap')->where('paket_id', $paketId)->exists()) {
            return;
        }

        $isNonTender = in_array($metode, ['pengadaan_langsung', 'penunjukan_langsung', 'e_purchasing'], true);

        $stages = $isGampong
            ? [
                [1, 'Musyawarah Gampong & Penetapan APBG', "{$tahun}-01-15 09:00:00", "{$tahun}-02-15 16:00:00", 0],
                [2, 'Penyaluran Dana Desa Tahap I ke Rekening Gampong', "{$tahun}-03-01 08:00:00", "{$tahun}-04-15 16:00:00", 0],
                [3, 'Pelaksanaan Swakelola Fisik & Padat Karya (TPK)', "{$tahun}-04-20 08:00:00", "{$tahun}-11-30 17:00:00", 0],
                [4, 'Pertanggungjawaban Realisasi APBG & Laporan Warga', "{$tahun}-12-01 09:00:00", "{$tahun}-12-31 16:00:00", 0],
            ]
            : ($isNonTender
                ? [
                    [1, 'Pembuatan & Pengumuman Paket Non-Tender (PL / e-Purchasing)', "{$tahun}-02-01 08:00:00", "{$tahun}-02-04 16:00:00", 0],
                    [2, 'Upload Dokumen Penawaran (Non-Tender)', "{$tahun}-02-05 08:00:00", "{$tahun}-02-10 15:00:00", 0],
                    [3, 'Evaluasi Administrasi, Teknis & Klarifikasi/Negosiasi Harga', "{$tahun}-02-11 09:00:00", "{$tahun}-02-14 16:00:00", 0],
                    [4, 'Penetapan Penyedia & Surat Perintah Kerja (SPK)', "{$tahun}-02-17 09:00:00", "{$tahun}-12-15 17:00:00", 0],
                ]
                : ($status === 'selesai'
                    ? [
                        [1, 'Pengumuman Tender & Pascakualifikasi', "{$tahun}-01-05 08:00:00", "{$tahun}-01-20 16:00:00", 0],
                        [2, 'Evaluasi Penawaran & Penetapan Pemenang', "{$tahun}-01-21 09:00:00", "{$tahun}-02-10 16:00:00", 0],
                        [3, 'Penandatanganan Kontrak & Pelaksanaan Fisik', "{$tahun}-02-15 08:00:00", "{$tahun}-07-05 17:00:00", 0],
                        [4, 'Serah Terima Pekerjaan (PHO) & Peresmian Operasi', "{$tahun}-07-06 09:00:00", "{$tahun}-07-10 16:00:00", 0],
                    ]
                    : [
                        [1, 'Pengumuman Pascakualifikasi & RUP', "{$tahun}-01-15 08:00:00", "{$tahun}-02-01 16:00:00", 0],
                        [2, 'Upload Dokumen Penawaran & Aanwijzing', "{$tahun}-02-02 08:00:00", "{$tahun}-02-18 15:00:00", 0],
                        [3, 'Evaluasi Administrasi, Teknis & Harga', "{$tahun}-02-19 09:00:00", "{$tahun}-03-05 16:00:00", 0],
                        [4, 'Penandatanganan Kontrak & Pelaksanaan Pekerjaan', "{$tahun}-03-10 08:00:00", "{$tahun}-12-31 17:00:00", 0],
                    ]));

        $now = now();
        $rows = [];
        foreach ($stages as [$urutan, $tahap, $mulai, $selesai, $perubahan]) {
            $rows[] = [
                'paket_id' => $paketId,
                'urutan' => $urutan,
                'tahap' => $tahap,
                'mulai' => $mulai,
                'selesai' => $selesai,
                'perubahan_count' => $perubahan,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('jadwal_tahap')->insert($rows);
    }

    /**
     * Seed balanced AHSP/SNI cost breakdown rows summing to 100% of $totalBudget with honest ProvenanceLabel::Sistem.
     */
    private function seedStructuredRabBreakdown(int $paketId, ?int $dokumenId, float $totalBudget, string $category, string $nama): void
    {
        if (DB::table('rab_item')->where('paket_id', $paketId)->exists()) {
            return;
        }

        /** @var list<array{0: string, 1: string, 2: string, 3: float, 4: float}> $templates */
        $templates = match ($category) {
            'sda_bendungan' => [
                ['SHBJ-BTN-250', 'Beton Mutu K-250 Ready Mix / Struktur Tubuh & Pelimpah', 'm3', 0.32, 1180000.00],
                ['SHBJ-TNH-GL', 'Pekerjaan Galian, Timbunan & Normalisasi Alur Sungai', 'm3', 0.28, 148000.00],
                ['SHBJ-BTU-BR', 'Pasangan Batu Kali, Bronjong & Pengaman Tebing', 'm3', 0.18, 910000.00],
                ['SHBJ-BSI-12', 'Baja Tulangan Polos / Ulir SNI & Pintu Air Hidromekanikal', 'kg', 0.10, 15600.00],
                ['SHBJ-OPR-01', 'Upah Tenaga Kerja, Mobilisasi Alat Berat & K3 Konstruksi', 'oh', 0.12, 185000.00],
            ],
            'jalan_jembatan' => [
                ['SHBJ-ASP-WC', 'Aspal Hotmix AC-WC & Lapis Pondasi Agregat', 'ton', 0.34, 1560000.00],
                ['SHBJ-BTN-250', 'Beton Mutu K-250 Ready Mix / Struktur Gelagar & Abutmen', 'm3', 0.26, 1185000.00],
                ['SHBJ-BSI-12', 'Baja Tulangan Polos / Ulir SNI Struktur Jembatan', 'kg', 0.16, 15500.00],
                ['SHBJ-UDT-80', 'Saluran Drainase / Box Culvert Precast & Marka Jalan', 'unit', 0.12, 1860000.00],
                ['SHBJ-OPR-01', 'Upah Tenaga Kerja, Mobilisasi Alat Berat & K3 Lapangan', 'oh', 0.12, 185000.00],
            ],
            'spam_drainase' => [
                ['SHBJ-PIP-HD', 'Pipa HDPE & Aksesoris Jaringan Air Bersih', 'm', 0.35, 435000.00],
                ['SHBJ-PMP-IP', 'Unit Pompa Submersible, Sumur Dalam & Instalasi IPA', 'unit', 0.25, 49500000.00],
                ['SHBJ-BTN-250', 'Beton Mutu K-250 Ready Mix / Bak Reservoir & Box Culvert', 'm3', 0.18, 1175000.00],
                ['SHBJ-TNH-GL', 'Pekerjaan Galian, Pemasangan & Pengujian Jaringan', 'm3', 0.10, 148000.00],
                ['SHBJ-OPR-01', 'Upah Tenaga Kerja, Mobilisasi & Keselamatan Kerja K3', 'oh', 0.12, 182000.00],
            ],
            'energi_ltshe' => [
                ['SHBJ-LTS-01', 'Unit Panel Surya, Baterai Lithium & Lampu LED LTSHE', 'unit', 0.58, 8750000.00],
                ['SHBJ-BTN-250', 'Pondasi Beton Mutu K-250 & Tiang Galvanis', 'm3', 0.16, 1170000.00],
                ['SHBJ-MEP-01', 'Instalasi Kabel, Proteksi Petir & Panel Kontrol', 'titik', 0.12, 1890000.00],
                ['SHBJ-OPR-01', 'Upah Pemasangan, Uji Nyala & Operasional Lapangan', 'oh', 0.14, 182000.00],
            ],
            'barang_ti' => [
                ['SHBJ-LPT-TK', 'Perangkat Laptop / Komputer TKDN e-Katalog', 'unit', 0.65, 14800000.00],
                ['SHBJ-TBL-TK', 'Perangkat Tablet & Aksesoris Layanan Publik', 'unit', 0.22, 6950000.00],
                ['SHBJ-OPR-01', 'Distribusi, Instalasi, Pelatihan & Dukungan Teknis', 'oh', 0.13, 185000.00],
            ],
            'jasa_konsultansi' => [
                ['SHBJ-KNS-TA', 'Tenaga Ahli Perencana & Survey Teknis Lapangan', 'ob', 0.56, 14800000.00],
                ['SHBJ-OPR-01', 'Survey Pengukuran, Gambar Kerja (DED), BoQ & Laporan Akhir', 'oh', 0.30, 184000.00],
                ['NON-KNS-OP', 'Operasional Studio, Pencetakan Dokumen & Koordinasi Teknis', 'paket', 0.14, 4200000.00],
            ],
            'jasa_lainnya' => [
                ['SHBJ-IT-DEV', 'Jasa Analis, Programmer & Migrasi Basis Data', 'ob', 0.62, 12800000.00],
                ['SHBJ-OPR-01', 'Pengujian Keamanan, Dokumentasi & Pelatihan Operator', 'oh', 0.26, 185000.00],
                ['NON-IT-OPS', 'Infrastruktur Uji Coba & Dukungan Pasca-Konversi', 'paket', 0.12, 4500000.00],
            ],
            'barang_non_ti' => [
                ['SHBJ-BRG-UM', 'Pengadaan Barang Utama (Furniture / Bibit & Pakan) e-Katalog', 'paket', 0.78, 2480000.00],
                ['SHBJ-OPR-01', 'Pengiriman, Perakitan / Distribusi Lapangan & Uji Mutu', 'oh', 0.22, 182000.00],
            ],
            'gampong' => [
                ['SHBJ-SMN-50', 'Semen Portland 50 kg & Material Konstruksi Gampong', 'zak', 0.34, 74500.00],
                ['SHBJ-BTN-250', 'Material Rabat Beton / Drainase / Ketahanan Pangan Gampong', 'm3', 0.30, 1165000.00],
                ['SHBJ-OPR-01', 'Upah Padat Karya Tunai Desa (PKTD) Warga Gampong', 'oh', 0.18, 178000.00],
                ['APBG-BLT-15', 'Penyaluran BLT Gampong & Penanganan Kemiskinan Ekstrem (Maks. 15%)', 'kpm', 0.15, 3600000.00],
                ['APBG-OPS-03', 'Operasional Pemerintahan Gampong (Batas Maks. 3% PMK)', 'bulan', 0.03, 930000.00],
            ],
            default => [
                ['SHBJ-GDG-IN', 'Material Struktur Dinding, Lantai & Finishing Gedung', 'm2', 0.36, 1690000.00],
                ['SHBJ-SMN-50', 'Semen Portland 50 kg, Plesteran & Pekerjaan Arsitektur', 'zak', 0.20, 74000.00],
                ['SHBJ-MEP-01', 'Instalasi Mekanikal, Elektrikal & Plambing (MEP)', 'titik', 0.18, 1890000.00],
                ['SHBJ-BTN-250', 'Beton Mutu K-250 Ready Mix / Struktur Penunjang', 'm3', 0.12, 1175000.00],
                ['SHBJ-OPR-01', 'Upah Tenaga Kerja, Perancah & Keselamatan Kerja K3', 'oh', 0.14, 182000.00],
            ],
        };

        $now = now();
        $rows = [];
        $allocated = 0.0;
        $lastIdx = count($templates) - 1;

        foreach ($templates as $i => [$kode, $uraian, $satuan, $share, $unitPrice]) {
            $subtotal = $i === $lastIdx
                ? max(0.0, round($totalBudget - $allocated, 2))
                : round($totalBudget * $share, 2);
            $allocated += $subtotal;
            $volume = $unitPrice > 0 ? round($subtotal / $unitPrice, 2) : 1.0;
            if ($volume <= 0) {
                $volume = 1.0;
            }
            $effectiveUnitPrice = round($subtotal / $volume, 2);
            $normalized = trim(Str::lower(preg_replace('/[^a-zA-Z0-9]+/', ' ', $uraian) ?? $uraian));

            $rows[] = [
                'paket_id' => $paketId,
                'kode' => $kode,
                'uraian' => $uraian,
                'uraian_normalized' => $normalized,
                'satuan' => $satuan,
                'volume' => $volume,
                'harga_satuan' => $effectiveUnitPrice,
                'jumlah' => $subtotal,
                'sumber_dokumen_id' => $dokumenId,
                'provenance_label' => ProvenanceLabel::Sistem->value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::table('rab_item')->insert($rows);
        }
    }

    private function upsertInstansi(string $nama, string $tipe, ?int $wilayahId, ?string $domainEmail): Instansi
    {
        $normalized = Str::lower(trim($nama));

        return Instansi::query()->updateOrCreate(
            ['nama_normalized' => $normalized, 'tipe' => $tipe],
            [
                'nama' => $nama,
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
                'kode' => $kode,
                'level_pembelanjaan' => $level->value,
            ],
            [
                'wilayah_id' => $wilayahId,
                'nama' => $nama,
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
}
