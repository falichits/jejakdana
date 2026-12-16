<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Shared\Enums\JenisKegiatan;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\LevelPembelanjaan;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Shared\Support\CacheVersion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * High-speed bulk importer that completes full province-wide coverage across EVERY
 * Kabupaten/Kota, EVERY Kecamatan, and EVERY Desa/Gampong in a province using chunked
 * PostgreSQL bulk upserts (~30-45 seconds for 6,500+ villages over remote Supabase).
 *
 * Strictly preserves JejakDana invariants:
 * - Official per-regency DJPK TA 2026 Dana Desa totals are stored as provenance_label='resmi' transfers.
 * - Existing exact per-Gampong PMK records (provenance_label='resmi') are NEVER overwritten.
 * - Remaining villages receive exact-conservation indicative APBG allocations derived from the
 *   official regency total minus exact-PMK villages, explicitly marked provenance_label='sistem'
 *   and linked via transfer_id (strict anti-double-counting).
 * - Every Kecamatan gets a clean centroid and aggregates its villages bottom-up automatically
 *   via mv_wilayah_ringkasan without fabricating fake Kecamatan DPA numbers.
 */
class PopulateProvinceFullCoverageCommand extends Command
{
    protected $signature = 'jejakdana:populate-province-full
        {kode_bps=11 : 2-digit province BPS code (e.g. 11 for Aceh)}
        {--skip-refresh : Skip refreshing materialized views}';

    protected $description = 'Populate all Kabupaten/Kota, Kecamatan, and Desa/Gampong in a province using high-speed bulk upserts';

    public function handle(): int
    {
        $provKode = trim((string) $this->argument('kode_bps'));
        if (preg_match('/^[0-9]{2}\z/', $provKode) !== 1) {
            $this->error('Provide a valid 2-digit province BPS code (e.g. 11).');

            return self::FAILURE;
        }

        $matched = glob(database_path("data/provinces/{$provKode}_*.json"));
        if (! is_array($matched) || $matched === []) {
            $this->error("Province JSON not found for kode_bps={$provKode}.");

            return self::FAILURE;
        }

        /** @var array<string, mixed> $data */
        $data = json_decode((string) file_get_contents($matched[0]), true, 512, JSON_THROW_ON_ERROR);
        $tahun = (int) ($data['metadata']['tahun'] ?? 2026);
        $provNama = (string) ($data['provinsi']['nama'] ?? $provKode);
        $isAceh = $provKode === '11';
        $desaLabel = trim((string) ($data['metadata']['terminologi_desa'] ?? '')) ?: ($isAceh ? 'Gampong' : 'Desa');
        $apbdesLabel = match (strtolower($desaLabel)) {
            'gampong' => 'APBG',
            'nagari' => 'APBNagari',
            'kampung' => 'APBKampung',
            default => 'APBDes',
        };
        $lpseKodeDesa = $isAceh ? 'apbg_aceh' : "apbdes_{$provKode}";
        $now = now()->toDateTimeString();

        $sumber = DB::table('sumber_dana')->pluck('id', 'kode')->all();
        $ddSumberId = (int) $sumber['DANA_DESA'];
        $apbdKabSumberId = (int) ($sumber['APBD_KABKOTA'] ?? $ddSumberId);
        $kelDefaultPagu = (float) ($data['provinsi']['kelurahan_sarpras_default'] ?? 0.0);
        $kemenkeuId = (int) DB::table('instansi')
            ->where('nama_normalized', 'kementerian keuangan ri (djpk)')
            ->where('tipe', 'kementerian')
            ->value('id');

        if ($kemenkeuId === 0) {
            throw new RuntimeException('Instansi Kementerian Keuangan RI (DJPK) not found.');
        }

        // Index regency metadata (official DJPK TA 2026 Dana Desa + coordinates + domain)
        $kabMeta = [];
        foreach ($data['kabkota'] ?? [] as $k) {
            $kabMeta[(string) $k['kode_bps']] = [
                'nama' => (string) $k['nama'],
                'lng' => (float) $k['lng'],
                'lat' => (float) $k['lat'],
                'url' => (string) ($k['apbk_url'] ?? 'https://djpk.kemenkeu.go.id'),
                'dd_2026' => (float) ($k['dana_desa_kab_2026'] ?? 0.0),
            ];
        }

        $this->info("[1/7] Loading all regions in {$provNama} ({$provKode})...");
        $allRegions = DB::select(
            <<<'SQL'
                SELECT
                    id,
                    kode_bps,
                    nama,
                    tipe,
                    parent_id,
                    ST_X(centroid) AS lng,
                    ST_Y(centroid) AS lat
                FROM wilayah
                WHERE kode_bps LIKE ?
                ORDER BY kode_bps ASC
            SQL,
            [$provKode.'%'],
        );

        $kabs = [];
        $kecs = [];
        $desas = [];
        $kecsByKab = [];
        $desasByKec = [];
        $desasByKab = [];
        $kelurahansByKab = [];

        foreach ($allRegions as $r) {
            $kode = (string) $r->kode_bps;
            if ($r->tipe === 'kabupaten') {
                $kabs[$kode] = $r;
            } elseif ($r->tipe === 'kecamatan') {
                $kecs[$kode] = $r;
                $kabKode = substr($kode, 0, 4);
                $kecsByKab[$kabKode][] = $r;
            } elseif ($r->tipe === 'desa' || $r->tipe === 'kelurahan') {
                $desas[$kode] = $r;
                $kecKode = substr($kode, 0, 6);
                $kabKode = substr($kode, 0, 4);
                $desasByKec[$kecKode][] = $r;
                $isKelurahan = ! $isAceh && ($r->tipe === 'kelurahan' || (strlen($kode) === 10 && substr($kode, 6, 1) === '1'));
                if ($isKelurahan) {
                    $kelurahansByKab[$kabKode][] = $r;
                } else {
                    $desasByKab[$kabKode][] = $r;
                }
            }
        }

        $this->info(sprintf(
            '  Loaded: kabkota=%d kecamatan=%d %s=%d',
            count($kabs),
            count($kecs),
            strtolower($desaLabel),
            count($desas),
        ));

        // [2/7] Assign clean non-overlapping golden-angle centroids for all Kecamatan & Desa without centroids
        $this->info('[2/7] Assigning bulk centroids for all Kecamatan & '.$desaLabel.'...');
        $centroidUpdates = [];
        $kecCoords = [];
        $goldenAngle = 2.399963229728653; // radians (~137.508 deg)

        foreach ($kecsByKab as $kabKode => $kecList) {
            $baseLng = isset($kabMeta[$kabKode]) ? $kabMeta[$kabKode]['lng'] : (float) ($kabs[$kabKode]->lng ?? 96.5);
            $baseLat = isset($kabMeta[$kabKode]) ? $kabMeta[$kabKode]['lat'] : (float) ($kabs[$kabKode]->lat ?? 4.5);
            $total = max(1, count($kecList));

            foreach ($kecList as $idx => $kec) {
                if ($kec->lng !== null && $kec->lat !== null) {
                    $kecCoords[(string) $kec->kode_bps] = [(float) $kec->lng, (float) $kec->lat];

                    continue;
                }
                $radius = 0.035 + (0.145 * sqrt(($idx + 1) / $total));
                $angle = ($idx + 1) * $goldenAngle;
                $lng = round($baseLng + ($radius * cos($angle)), 6);
                $lat = round($baseLat + ($radius * sin($angle) * 0.85), 6);
                $kecCoords[(string) $kec->kode_bps] = [$lng, $lat];
                $centroidUpdates[] = [(int) $kec->id, $lng, $lat];
            }
        }

        foreach ($desasByKec as $kecKode => $desaList) {
            [$baseLng, $baseLat] = $kecCoords[$kecKode] ?? [96.5, 4.5];
            $total = max(1, count($desaList));

            foreach ($desaList as $idx => $desa) {
                if ($desa->lng !== null && $desa->lat !== null) {
                    continue;
                }
                $radius = 0.005 + (0.032 * sqrt(($idx + 1) / $total));
                $angle = ($idx + 1) * $goldenAngle;
                $lng = round($baseLng + ($radius * cos($angle)), 6);
                $lat = round($baseLat + ($radius * sin($angle) * 0.85), 6);
                $centroidUpdates[] = [(int) $desa->id, $lng, $lat];
            }
        }

        foreach (array_chunk($centroidUpdates, 500) as $chunk) {
            $valuesSql = implode(',', array_map(
                static fn (array $row): string => sprintf('(%d, %.6f, %.6f)', $row[0], $row[1], $row[2]),
                $chunk,
            ));
            DB::statement(
                "UPDATE wilayah AS w SET centroid = ST_SetSRID(ST_MakePoint(v.lng, v.lat), 4326) FROM (VALUES {$valuesSql}) AS v(id, lng, lat) WHERE w.id = v.id"
            );
        }
        $this->info('  Updated centroids: '.count($centroidUpdates));

        // [3/7] Upsert official DJPK TA 2026 Transfer Dana Desa Kabupaten (is_transfer=true, resmi)
        $this->info('[3/7] Upserting official Transfer Dana Desa TA 2026 for all '.count($kabs).' Kab/Kota...');
        $kabTransferRows = [];
        foreach ($kabs as $kabKode => $kabRow) {
            $meta = $kabMeta[$kabKode] ?? null;
            if ($meta === null || $meta['dd_2026'] <= 0) {
                continue;
            }
            $kabTransferRows[] = [
                'instansi_id' => $kemenkeuId,
                'wilayah_id' => (int) $kabRow->id,
                'tahun' => $tahun,
                'kode' => "TKD-DD-KAB-{$kabKode}-{$tahun}",
                'nama' => "Transfer Dana Desa TA {$tahun} {$meta['nama']} (DJPK Kemenkeu / PMK 7/2026)",
                'pagu' => $meta['dd_2026'],
                'realisasi' => null,
                'sumber_dana_id' => $ddSumberId,
                'level_pembelanjaan' => LevelPembelanjaan::Pusat->value,
                'transfer_id' => null,
                'is_transfer' => true,
                'provenance_label' => ProvenanceLabel::Resmi->value,
                'sumber_url' => 'https://djpk.kemenkeu.go.id',
                'diambil_pada' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($kabTransferRows !== []) {
            DB::table('program')->upsert(
                $kabTransferRows,
                ['instansi_id', 'tahun', 'kode', 'level_pembelanjaan'],
                ['wilayah_id', 'nama', 'pagu', 'sumber_dana_id', 'is_transfer', 'provenance_label', 'sumber_url', 'diambil_pada', 'updated_at'],
            );
        }

        $kabTransferIds = DB::table('program')
            ->where('tahun', $tahun)
            ->where('kode', 'like', "TKD-DD-KAB-{$provKode}%-{$tahun}")
            ->pluck('id', 'kode')
            ->all();

        // Find villages that ALREADY have an exact-PMK program (never overwrite those!)
        $existingDesaPrograms = DB::table('program as p')
            ->join('wilayah as w', 'w.id', '=', 'p.wilayah_id')
            ->where('p.tahun', $tahun)
            ->where('p.level_pembelanjaan', LevelPembelanjaan::Desa->value)
            ->where('p.is_transfer', false)
            ->where('w.kode_bps', 'like', $provKode.'%')
            ->get(['w.kode_bps', 'p.pagu', 'p.provenance_label']);

        $resmiDesaKodes = [];
        $resmiSumByKab = [];
        foreach ($existingDesaPrograms as $ep) {
            if ($ep->provenance_label === ProvenanceLabel::Resmi->value) {
                $k = (string) $ep->kode_bps;
                $resmiDesaKodes[$k] = true;
                $kabKode = substr($k, 0, 4);
                $resmiSumByKab[$kabKode] = ($resmiSumByKab[$kabKode] ?? 0.0) + (float) $ep->pagu;
            }
        }

        // Compute exact-conservation indicative Dana Desa per remaining village in each Kabupaten/Kota
        $targetDesas = [];
        foreach ($desasByKab as $kabKode => $desaList) {
            $meta = $kabMeta[$kabKode] ?? null;
            if ($meta === null || $meta['dd_2026'] <= 0) {
                continue;
            }
            $remainingList = array_values(array_filter(
                $desaList,
                static fn (object $d): bool => ! isset($resmiDesaKodes[(string) $d->kode_bps]),
            ));
            $remainingCount = count($remainingList);
            if ($remainingCount === 0) {
                continue;
            }
            $remainingPool = max(0.0, $meta['dd_2026'] - ($resmiSumByKab[$kabKode] ?? 0.0));
            $baseShare = round($remainingPool / $remainingCount, 2);
            $allocated = 0.0;

            foreach ($remainingList as $idx => $desa) {
                $pagu = $idx === ($remainingCount - 1)
                    ? max(0.0, round($remainingPool - $allocated, 2))
                    : $baseShare;
                $allocated += $pagu;

                $targetDesas[] = [
                    'id' => (int) $desa->id,
                    'kode_bps' => (string) $desa->kode_bps,
                    'nama' => (string) $desa->nama,
                    'kab_kode' => $kabKode,
                    'kab_nama' => $meta['nama'],
                    'url' => $meta['url'],
                    'pagu' => $pagu,
                    'transfer_id' => (int) ($kabTransferIds["TKD-DD-KAB-{$kabKode}-{$tahun}"] ?? 0) ?: null,
                ];
            }
        }

        $this->info(sprintf(
            '[4/7] Bulk-upserting %d remaining %s (preserving %d exact-PMK resmi %s)...',
            count($targetDesas),
            strtolower($desaLabel),
            count($resmiDesaKodes),
            strtolower($desaLabel),
        ));

        // 4A. Bulk insert missing instansi for villages
        $existingInstansiByWilayah = DB::table('instansi')
            ->where('tipe', 'pemdes')
            ->whereIn('wilayah_id', array_column($targetDesas, 'id'))
            ->pluck('id', 'wilayah_id')
            ->all();

        $newInstansiRows = [];
        foreach ($targetDesas as $d) {
            if (isset($existingInstansiByWilayah[$d['id']])) {
                continue;
            }
            $namaInst = "Pemerintah {$desaLabel} {$d['nama']}";
            $newInstansiRows[] = [
                'nama' => $namaInst,
                'nama_normalized' => Str::lower(trim($namaInst)),
                'tipe' => 'pemdes',
                'wilayah_id' => $d['id'],
                'domain_email' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($newInstansiRows, 500) as $chunk) {
            DB::table('instansi')->insert($chunk);
        }

        $instansiByWilayah = DB::table('instansi')
            ->where('tipe', 'pemdes')
            ->whereIn('wilayah_id', array_column($targetDesas, 'id'))
            ->pluck('id', 'wilayah_id')
            ->all();

        // 4B. Bulk upsert APBG/APBDes programs (provenance_label='sistem', linked to transfer_id!)
        $programRows = [];
        foreach ($targetDesas as $d) {
            $instId = (int) ($instansiByWilayah[$d['id']] ?? 0);
            if ($instId === 0) {
                continue;
            }
            $programRows[] = [
                'instansi_id' => $instId,
                'wilayah_id' => $d['id'],
                'tahun' => $tahun,
                'kode' => "{$apbdesLabel}-{$d['kode_bps']}-{$tahun}",
                'nama' => "{$apbdesLabel} Indikatif {$desaLabel} {$d['nama']} TA {$tahun} (Proporsi Pagu Resmi DJPK {$d['kab_nama']})",
                'pagu' => $d['pagu'],
                'realisasi' => null,
                'sumber_dana_id' => $ddSumberId,
                'level_pembelanjaan' => LevelPembelanjaan::Desa->value,
                'transfer_id' => $d['transfer_id'],
                'is_transfer' => false,
                'provenance_label' => ProvenanceLabel::Sistem->value,
                'sumber_url' => $d['url'],
                'diambil_pada' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($programRows, 500) as $chunk) {
            DB::table('program')->upsert(
                $chunk,
                ['instansi_id', 'tahun', 'kode', 'level_pembelanjaan'],
                ['wilayah_id', 'nama', 'pagu', 'transfer_id', 'provenance_label', 'sumber_url', 'diambil_pada', 'updated_at'],
            );
        }

        $programIdByWilayah = DB::table('program')
            ->where('tahun', $tahun)
            ->where('level_pembelanjaan', LevelPembelanjaan::Desa->value)
            ->whereIn('wilayah_id', array_column($targetDesas, 'id'))
            ->pluck('id', 'wilayah_id')
            ->all();

        // [5/7] Bulk insert kegiatan (proyek 82%, operasional 3%, bansos 15%) & penerima_manfaat (BLT 15%)
        $this->info('[5/7] Bulk-inserting kegiatan (proyek, operasional, BLT) & penerima manfaat...');
        $existingKegKeys = DB::table('kegiatan')
            ->whereIn('program_id', array_values($programIdByWilayah))
            ->get(['program_id', 'kode'])
            ->mapWithKeys(static fn (object $row): array => ["{$row->program_id}|{$row->kode}" => true])
            ->all();

        $kegiatanRows = [];
        foreach ($targetDesas as $d) {
            $progId = (int) ($programIdByWilayah[$d['id']] ?? 0);
            if ($progId === 0) {
                continue;
            }
            $pagu = $d['pagu'];
            $porsiProyek = round($pagu * 0.82, 2);
            $porsiBlt = round($pagu * 0.15, 2);
            $porsiOps = max(0.0, round($pagu - $porsiProyek - $porsiBlt, 2));

            $defs = [
                ["KEG-GP-{$d['kode_bps']}-01", "Ketahanan Pangan, Infrastruktur Lingkungan & Pemberdayaan {$desaLabel} {$d['nama']}", $porsiProyek, JenisKegiatan::Proyek->value],
                ["KEG-GP-{$d['kode_bps']}-OP", "Operasional Pemerintahan {$desaLabel} {$d['nama']} (Batas Maks. 3% PMK)", $porsiOps, JenisKegiatan::Operasional->value],
                ["KEG-GP-{$d['kode_bps']}-BLT", "BLT Dana Desa & Kemiskinan Ekstrem {$desaLabel} {$d['nama']} (Maks. 15%)", $porsiBlt, JenisKegiatan::Bansos->value],
            ];

            foreach ($defs as [$kKode, $kNama, $kPagu, $kJenis]) {
                if (isset($existingKegKeys["{$progId}|{$kKode}"])) {
                    continue;
                }
                $kegiatanRows[] = [
                    'program_id' => $progId,
                    'kode' => $kKode,
                    'nama' => $kNama,
                    'pagu' => $kPagu,
                    'realisasi' => null,
                    'jenis' => $kJenis,
                    'provenance_label' => ProvenanceLabel::Sistem->value,
                    'sumber_url' => $d['url'],
                    'diambil_pada' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($kegiatanRows, 1000) as $chunk) {
            DB::table('kegiatan')->insert($chunk);
        }

        $kegIdsByKode = DB::table('kegiatan')
            ->whereIn('program_id', array_values($programIdByWilayah))
            ->pluck('id', 'kode')
            ->all();

        $penerimaRows = [];
        foreach ($targetDesas as $d) {
            $kegBltId = (int) ($kegIdsByKode["KEG-GP-{$d['kode_bps']}-BLT"] ?? 0);
            if ($kegBltId === 0) {
                continue;
            }
            $porsiBlt = round($d['pagu'] * 0.15, 2);
            $penerimaRows[] = [
                'kegiatan_id' => $kegBltId,
                'nama_penerima' => "KPM BLT {$desaLabel} {$d['nama']} (Anonim — Indikatif Maks. 15%)",
                'jenis_penerima' => 'individu_anonim',
                'jumlah_penerima' => max(5, (int) round($porsiBlt / 3600000)),
                'nilai' => $porsiBlt,
                'periode' => (string) $tahun,
                'wilayah_id' => $d['id'],
                'provenance_label' => ProvenanceLabel::Sistem->value,
                'sumber_url' => $d['url'],
                'diambil_pada' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($penerimaRows, 500) as $chunk) {
            DB::table('penerima_manfaat')->upsert(
                $chunk,
                ['kegiatan_id', 'nama_penerima', 'periode'],
                ['jumlah_penerima', 'nilai', 'wilayah_id', 'provenance_label', 'sumber_url', 'diambil_pada', 'updated_at'],
            );
        }

        // [6/7] Bulk upsert Swakelola APBG/APBDes packages + bulk geom_titik + 5-item cost breakdown (rab_item)
        $this->info('[6/7] Bulk-upserting swakelola packages & 5-pos cost breakdowns for all '.count($targetDesas).' '.$desaLabel.'...');
        $paketRows = [];
        foreach ($targetDesas as $d) {
            $instId = (int) ($instansiByWilayah[$d['id']] ?? 0);
            $kegProyekId = (int) ($kegIdsByKode["KEG-GP-{$d['kode_bps']}-01"] ?? 0);
            if ($instId === 0) {
                continue;
            }
            $kodePaket = "{$apbdesLabel}-{$d['kode_bps']}-{$tahun}";
            $namaPaket = "Program Ketahanan Pangan, Infrastruktur & Pemberdayaan {$desaLabel} {$d['nama']} ({$apbdesLabel} {$tahun})";
            $paketRows[] = [
                'lpse_kode' => $lpseKodeDesa,
                'kode_paket' => $kodePaket,
                'tahun' => $tahun,
                'nama' => $namaPaket,
                'jenis' => JenisPaket::Konstruksi->value,
                'metode' => MetodePengadaan::Swakelola->value,
                'pagu' => $d['pagu'],
                'hps' => null,
                'nilai_kontrak' => null,
                'status' => StatusPaket::Aktif->value,
                'instansi_id' => $instId,
                'kegiatan_id' => $kegProyekId ?: null,
                'sumber_dana_id' => $ddSumberId,
                'satker' => "Tim Pelaksana Kegiatan (TPK) {$desaLabel} {$d['nama']}",
                'ppk_inisial' => null,
                'lokasi_text' => "{$desaLabel} {$d['nama']}, {$d['kab_nama']}, Provinsi {$provNama}",
                'wilayah_id' => $d['id'],
                'presisi_lokasi' => PresisiLokasi::Desa->value,
                'jadwal_mulai' => "{$tahun}-03-01",
                'jadwal_selesai' => "{$tahun}-12-31",
                'provenance_label' => ProvenanceLabel::Sistem->value,
                'sumber_url' => $d['url'],
                'pertama_dilihat' => $now,
                'terakhir_dilihat' => $now,
                'hash_konten' => hash('sha256', "{$kodePaket}|{$namaPaket}"),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($paketRows, 500) as $chunk) {
            DB::table('paket')->upsert(
                $chunk,
                ['lpse_kode', 'tahun', 'kode_paket'],
                ['nama', 'pagu', 'kegiatan_id', 'wilayah_id', 'provenance_label', 'terakhir_dilihat', 'updated_at'],
            );
        }

        // Populate geom_titik in a single PostGIS bulk statement!
        DB::statement(
            'UPDATE paket AS p SET geom_titik = w.centroid FROM wilayah AS w WHERE p.wilayah_id = w.id AND p.lpse_kode = ? AND p.tahun = ? AND p.geom_titik IS NULL AND w.centroid IS NOT NULL',
            [$lpseKodeDesa, $tahun],
        );

        // Bulk insert 5-pos cost breakdown (rab_item) for every village package lacking RAB items
        $paketsWithoutRab = DB::select(
            <<<'SQL'
                SELECT p.id, p.pagu
                FROM paket p
                WHERE p.lpse_kode = ?
                    AND p.tahun = ?
                    AND p.pagu IS NOT NULL
                    AND NOT EXISTS (SELECT 1 FROM rab_item r WHERE r.paket_id = p.id)
            SQL,
            [$lpseKodeDesa, $tahun],
        );

        $apbdesUpper = strtoupper($apbdesLabel);
        $templates = [
            ['SHBJ-SMN-50', "Semen Portland 50 kg & Material Konstruksi {$desaLabel}", 'zak', 0.34, 74500.00],
            ['SHBJ-BTN-250', "Material Rabat Beton / Drainase / Ketahanan Pangan {$desaLabel}", 'm3', 0.30, 1165000.00],
            ['SHBJ-OPR-01', "Upah Padat Karya Tunai Desa (PKTD) Warga {$desaLabel}", 'oh', 0.18, 178000.00],
            ["{$apbdesUpper}-BLT-15", "Penyaluran BLT {$desaLabel} & Penanganan Kemiskinan Ekstrem (Maks. 15%)", 'kpm', 0.15, 3600000.00],
            ["{$apbdesUpper}-OPS-03", "Operasional Pemerintahan {$desaLabel} (Batas Maks. 3% PMK)", 'bulan', 0.03, 930000.00],
        ];

        $rabRows = [];
        foreach ($paketsWithoutRab as $p) {
            $totalBudget = (float) $p->pagu;
            $allocated = 0.0;
            foreach ($templates as $i => [$kode, $uraian, $satuan, $share, $unitPrice]) {
                $subtotal = $i === 4 ? max(0.0, round($totalBudget - $allocated, 2)) : round($totalBudget * $share, 2);
                $allocated += $subtotal;
                $volume = max(1.0, round($subtotal / $unitPrice, 2));
                $effectivePrice = round($subtotal / $volume, 2);
                $rabRows[] = [
                    'paket_id' => (int) $p->id,
                    'kode' => $kode,
                    'uraian' => $uraian,
                    'uraian_normalized' => trim(Str::lower(preg_replace('/[^a-zA-Z0-9]+/', ' ', $uraian) ?? $uraian)),
                    'satuan' => $satuan,
                    'volume' => $volume,
                    'harga_satuan' => $effectivePrice,
                    'jumlah' => $subtotal,
                    'sumber_dokumen_id' => null,
                    'provenance_label' => ProvenanceLabel::Sistem->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if (count($rabRows) >= 1000) {
                DB::table('rab_item')->insert($rabRows);
                $rabRows = [];
            }
        }
        if ($rabRows !== []) {
            DB::table('rab_item')->insert($rabRows);
        }

        // Optional indicative Kelurahan Sarpras & Pemberdayaan coverage (Permendagri 130/2018, Lapis 5 APBD Kab/Kota)
        $targetKels = [];
        if ($kelDefaultPagu > 0 && $kelurahansByKab !== []) {
            foreach ($kelurahansByKab as $kabKode => $kelList) {
                $meta = $kabMeta[$kabKode] ?? ['nama' => "Kab/Kota {$kabKode}", 'url' => 'https://djpk.kemenkeu.go.id'];
                foreach ($kelList as $kel) {
                    $targetKels[] = [
                        'id' => (int) $kel->id,
                        'kode_bps' => (string) $kel->kode_bps,
                        'nama' => (string) $kel->nama,
                        'kab_nama' => $meta['nama'],
                        'url' => $meta['url'],
                        'pagu' => $kelDefaultPagu,
                    ];
                }
            }
        }

        if ($targetKels !== []) {
            $this->info('[6B/7] Bulk-upserting '.count($targetKels).' Kelurahan (Lapis 5 Sarpras & Pemberdayaan Kelurahan)...');
            $lpseKodeKel = "kelurahan_{$provKode}";
            $existingKelInst = DB::table('instansi')
                ->where('tipe', 'kecamatan')
                ->whereIn('wilayah_id', array_column($targetKels, 'id'))
                ->pluck('id', 'wilayah_id')
                ->all();

            $newKelInst = [];
            foreach ($targetKels as $kl) {
                if (isset($existingKelInst[$kl['id']])) {
                    continue;
                }
                $namaInst = "Kelurahan {$kl['nama']}";
                $newKelInst[] = [
                    'nama' => $namaInst,
                    'nama_normalized' => Str::lower(trim($namaInst)),
                    'tipe' => 'kecamatan',
                    'wilayah_id' => $kl['id'],
                    'domain_email' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($newKelInst, 500) as $chunk) {
                DB::table('instansi')->insert($chunk);
            }

            $kelInstByWilayah = DB::table('instansi')
                ->where('tipe', 'kecamatan')
                ->whereIn('wilayah_id', array_column($targetKels, 'id'))
                ->pluck('id', 'wilayah_id')
                ->all();

            $kelPrograms = [];
            foreach ($targetKels as $kl) {
                $instId = (int) ($kelInstByWilayah[$kl['id']] ?? 0);
                if ($instId === 0) {
                    continue;
                }
                $kelPrograms[] = [
                    'instansi_id' => $instId,
                    'wilayah_id' => $kl['id'],
                    'tahun' => $tahun,
                    'kode' => "KEL-{$kl['kode_bps']}-{$tahun}",
                    'nama' => "Alokasi Indikatif Dana Kelurahan {$kl['nama']} TA {$tahun} ({$kl['kab_nama']})",
                    'pagu' => $kl['pagu'],
                    'realisasi' => null,
                    'sumber_dana_id' => $apbdKabSumberId,
                    'level_pembelanjaan' => LevelPembelanjaan::Kecamatan->value,
                    'transfer_id' => null,
                    'is_transfer' => false,
                    'provenance_label' => ProvenanceLabel::Sistem->value,
                    'sumber_url' => $kl['url'],
                    'diambil_pada' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($kelPrograms, 500) as $chunk) {
                DB::table('program')->upsert(
                    $chunk,
                    ['instansi_id', 'tahun', 'kode', 'level_pembelanjaan'],
                    ['wilayah_id', 'nama', 'pagu', 'provenance_label', 'sumber_url', 'diambil_pada', 'updated_at'],
                );
            }

            $kelProgIds = DB::table('program')
                ->where('tahun', $tahun)
                ->where('level_pembelanjaan', LevelPembelanjaan::Kecamatan->value)
                ->whereIn('wilayah_id', array_column($targetKels, 'id'))
                ->pluck('id', 'wilayah_id')
                ->all();

            $existingKelKeg = DB::table('kegiatan')
                ->whereIn('program_id', array_values($kelProgIds))
                ->get(['program_id', 'kode'])
                ->mapWithKeys(static fn (object $r): array => ["{$r->program_id}|{$r->kode}" => true])
                ->all();

            $kelKegRows = [];
            foreach ($targetKels as $kl) {
                $progId = (int) ($kelProgIds[$kl['id']] ?? 0);
                if ($progId === 0) {
                    continue;
                }
                $sarpras = round($kl['pagu'] * 0.80, 2);
                $opsKel = max(0.0, round($kl['pagu'] - $sarpras, 2));
                foreach ([
                    ["KEG-KEL-{$kl['kode_bps']}-01", "Sarana Prasarana Lingkungan Kelurahan {$kl['nama']}", $sarpras, JenisKegiatan::Proyek->value],
                    ["KEG-KEL-{$kl['kode_bps']}-OP", "Pemberdayaan Masyarakat & Operasional Kelurahan {$kl['nama']}", $opsKel, JenisKegiatan::Operasional->value],
                ] as [$kKode, $kNama, $kPagu, $kJenis]) {
                    if (isset($existingKelKeg["{$progId}|{$kKode}"])) {
                        continue;
                    }
                    $kelKegRows[] = [
                        'program_id' => $progId,
                        'kode' => $kKode,
                        'nama' => $kNama,
                        'pagu' => $kPagu,
                        'realisasi' => null,
                        'jenis' => $kJenis,
                        'provenance_label' => ProvenanceLabel::Sistem->value,
                        'sumber_url' => $kl['url'],
                        'diambil_pada' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            foreach (array_chunk($kelKegRows, 500) as $chunk) {
                DB::table('kegiatan')->insert($chunk);
            }

            $kelKegByKode = DB::table('kegiatan')
                ->whereIn('program_id', array_values($kelProgIds))
                ->pluck('id', 'kode')
                ->all();

            $kelPakets = [];
            foreach ($targetKels as $kl) {
                $instId = (int) ($kelInstByWilayah[$kl['id']] ?? 0);
                $kegId = (int) ($kelKegByKode["KEG-KEL-{$kl['kode_bps']}-01"] ?? 0);
                if ($instId === 0) {
                    continue;
                }
                $kodePaket = "KEL-{$kl['kode_bps']}-{$tahun}";
                $namaPaket = "Peningkatan Sarpras Lingkungan & Pemberdayaan Kelurahan {$kl['nama']} ({$tahun})";
                $kelPakets[] = [
                    'lpse_kode' => $lpseKodeKel,
                    'kode_paket' => $kodePaket,
                    'tahun' => $tahun,
                    'nama' => $namaPaket,
                    'jenis' => JenisPaket::Konstruksi->value,
                    'metode' => MetodePengadaan::Swakelola->value,
                    'pagu' => $kl['pagu'],
                    'hps' => null,
                    'nilai_kontrak' => null,
                    'status' => StatusPaket::Aktif->value,
                    'instansi_id' => $instId,
                    'kegiatan_id' => $kegId ?: null,
                    'sumber_dana_id' => $apbdKabSumberId,
                    'satker' => "Kelurahan {$kl['nama']} — Pokmas Setempat",
                    'ppk_inisial' => null,
                    'lokasi_text' => "Kelurahan {$kl['nama']}, {$kl['kab_nama']}, Provinsi {$provNama}",
                    'wilayah_id' => $kl['id'],
                    'presisi_lokasi' => PresisiLokasi::Desa->value,
                    'jadwal_mulai' => "{$tahun}-03-01",
                    'jadwal_selesai' => "{$tahun}-12-31",
                    'provenance_label' => ProvenanceLabel::Sistem->value,
                    'sumber_url' => $kl['url'],
                    'pertama_dilihat' => $now,
                    'terakhir_dilihat' => $now,
                    'hash_konten' => hash('sha256', "{$kodePaket}|{$namaPaket}"),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($kelPakets, 500) as $chunk) {
                DB::table('paket')->upsert(
                    $chunk,
                    ['lpse_kode', 'tahun', 'kode_paket'],
                    ['nama', 'pagu', 'kegiatan_id', 'wilayah_id', 'provenance_label', 'terakhir_dilihat', 'updated_at'],
                );
            }
            DB::statement(
                'UPDATE paket AS p SET geom_titik = w.centroid FROM wilayah AS w WHERE p.wilayah_id = w.id AND p.lpse_kode = ? AND p.tahun = ? AND p.geom_titik IS NULL AND w.centroid IS NOT NULL',
                [$lpseKodeKel, $tahun],
            );

            $kelNoRab = DB::select(
                'SELECT p.id, p.pagu FROM paket p WHERE p.lpse_kode = ? AND p.tahun = ? AND p.pagu IS NOT NULL AND NOT EXISTS (SELECT 1 FROM rab_item r WHERE r.paket_id = p.id)',
                [$lpseKodeKel, $tahun],
            );
            $kelTemplates = [
                ['SHBJ-BTN-250', 'Material Drainase, Paving & Rabat Beton Lingkungan Kelurahan', 'm3', 0.55, 1165000.00],
                ['SHBJ-OPR-01', 'Upah Tenaga Kerja & Swakelola Pokmas Kelurahan', 'oh', 0.25, 178000.00],
                ['KEL-PMB-20', 'Pemberdayaan Masyarakat, Kebersihan & Operasional Kelurahan', 'paket', 0.20, 4000000.00],
            ];
            $kelRabRows = [];
            foreach ($kelNoRab as $kp) {
                $budget = (float) $kp->pagu;
                $alloc = 0.0;
                foreach ($kelTemplates as $idx => [$kCode, $kUraian, $kSat, $kShare, $kPrice]) {
                    $sub = $idx === 2 ? max(0.0, round($budget - $alloc, 2)) : round($budget * $kShare, 2);
                    $alloc += $sub;
                    $vol = max(1.0, round($sub / $kPrice, 2));
                    $kelRabRows[] = [
                        'paket_id' => (int) $kp->id,
                        'kode' => $kCode,
                        'uraian' => $kUraian,
                        'uraian_normalized' => trim(Str::lower(preg_replace('/[^a-zA-Z0-9]+/', ' ', $kUraian) ?? $kUraian)),
                        'satuan' => $kSat,
                        'volume' => $vol,
                        'harga_satuan' => round($sub / $vol, 2),
                        'jumlah' => $sub,
                        'sumber_dokumen_id' => null,
                        'provenance_label' => ProvenanceLabel::Sistem->value,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                if (count($kelRabRows) >= 1000) {
                    DB::table('rab_item')->insert($kelRabRows);
                    $kelRabRows = [];
                }
            }
            if ($kelRabRows !== []) {
                DB::table('rab_item')->insert($kelRabRows);
            }
        }

        // [7/7] Refresh materialized views
        if (! $this->option('skip-refresh')) {
            $this->info('[7/7] Refreshing materialized views in PostgreSQL...');
            try {
                DB::statement("SET LOCAL statement_timeout = '300s'");
            } catch (Throwable) {
                // Ignore if pooler disallows session-level timeout overrides.
            }
            DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_wilayah_ringkasan');
            DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_penyedia_ringkasan');

            try {
                CacheVersion::bump('wilayah');
                CacheVersion::bump('paket');
                CacheVersion::bump('penyedia');
            } catch (Throwable $e) {
                $this->warn('Cache bump skipped (Redis unavailable on local CLI): '.$e->getMessage());
            }
        }

        $this->info(sprintf(
            '[OK] Full coverage complete for %s (%s): kabkota=%d kecamatan=%d %s=%d (exact_pmk=%d, indicative=%d)',
            $provNama,
            $provKode,
            count($kabs),
            count($kecs),
            strtolower($desaLabel),
            count($desas),
            count($resmiDesaKodes),
            count($targetDesas),
        ));

        return self::SUCCESS;
    }
}
