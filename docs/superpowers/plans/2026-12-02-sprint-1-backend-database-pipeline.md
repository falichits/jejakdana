# JejakDana Sprint 1 (Backend, Database & Pipeline) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun fondasi monorepo Dockerized (Laravel 11 + PostgreSQL 16/PostGIS + Redis/Horizon + Meilisearch + MinIO + Caddy), skema penuh 24 tabel + view anti *double-counting*, pipeline pengambilan/impor data LPSE beretika, dan 5 aturan temuan deterministik pertama hingga lulus Gerbang Sprint 1 (≥ 40 paket ternormalisasi).

**Architecture:** Modular Monolith Laravel 11 (PHP 8.3) yang dipisahkan per domain (`Wilayah`, `Anggaran`, `Pengadaan`, `Penyedia`, `Harga`, `Pipeline`, `Temuan`, `Partisipasi`, `Notifikasi`, `Audit`). Semua perintah PHP/Composer/Artisan dijalankan di dalam kontainer Docker (`docker compose exec api ...`) karena host Windows tidak memiliki PHP/Composer lokal.

**Tech Stack:** Laravel 11, PHP 8.3, PostgreSQL 16 + PostGIS 3.4, Redis 7 + Laravel Horizon, Meilisearch v1.11, MinIO, Caddy 2, Symfony DomCrawler, PHPUnit/Pest.

**Spec:** [backend_database_design.md](file:///C:/Users/Lenovo/.gemini/antigravity/brain/f1cba133-943c-4842-a629-325baaea9ae0/backend_database_design.md)

**Scope Roadmap (4 Rencana Terpisah per Sprint):**
- **Plan 1 (Dokumen ini — Sprint 1, Hari 1–5):** Docker stack, 24 tabel + PostGIS + `v_belanja_unik` + `mv_wilayah_ringkasan`, Audit Log hash-chain, Ethical Fetcher + MinIO Archive, Parser/Normalizer + CSV fallback, 5 aturan temuan pertama, probe LPSE Surabaya.
- **Plan 2 (Sprint 2, Hari 6–10):** Core Read API v1 (Wilayah/GeoJSON, 3 Moda terpisah, Penyedia, Meilisearch `/cari`, Redis caching, `packages/shared-types`).
- **Plan 3 (Sprint 3, Hari 11–15):** RAB vs SHBJ/e-Katalog matcher, Snapshot Diff + 5 aturan temuan tersisa, Laporan Warga (watermark server-side), Generator PDF PPID + Web Push, Tanggapan Resmi OPD, endpoint Transparansi.
- **Plan 4 (Sprint 4, Hari 16–20):** VibeSec audit, `EXPLAIN ANALYZE` tuning, demo cache freeze, gladi resik 5 menit.

## Global Constraints

- **Prasyarat lingkungan host (Windows):** Docker Desktop **harus aktif** sebelum menjalankan Task 1. Host hanya punya `git`, `docker`, `node` — **semua perintah `composer` dan `php artisan` wajib via `docker compose exec api`** (atau `docker run`).
- **Database:** PostgreSQL 16 + PostGIS 3.4 (`postgis`, `pg_trgm`, `pgcrypto`). Gunakan `VARCHAR` + `CHECK` constraint (bukan Postgres native `CREATE TYPE ENUM`) berpasangan dengan PHP 8.3 Backed Enum.
- **Dual Identifier:** `id BIGSERIAL PK` untuk join internal + `public_id UUID DEFAULT gen_random_uuid()` pada entitas publik/sensitif (`paket`, `penyedia`, `permintaan_informasi`, `laporan_warga`).
- **Provenance Wajib:** Setiap data finansial/pengadaan wajib menyimpan `provenance_label`, `sumber_url NOT NULL`, dan `diambil_pada NOT NULL`.
- **Anti Double-Counting:** Agregasi belanja wajib membaca dari view `v_belanja_unik` dengan `GROUP BY level_pembelanjaan`, tidak pernah menjumlahkan lintas level atau mencampur baris `is_transfer = TRUE`.
- **Bahasa Netral (Aturan Keras):** Dilarang keras memunculkan kata `korupsi`, `fiktif`, `curang`, `mark-up`, `mangkrak`, `korup` di judul temuan maupun teks API.
- **Privasi UU PDP (UU 27/2022):** NPWP tidak pernah disimpan mentah — wajib `npwp_hmac` (`HMAC-SHA256` dengan `APP_NPWP_PEPPER`). Nama PPK hanya disimpan sebagai inisial (`ppk_inisial`).
- **Keamanan Pipeline (VibeSec):** SSRF guard allowlist `*.go.id`, tolak IP privat/loopback/link-local (`127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `169.254.169.254`) di setiap hop redirect; patuhi `robots.txt`; rate limit `1 req / 2–3s ±40% jitter`; circuit breaker `3 gagal → cooldown 1 jam`; tanpa login/bypass CAPTCHA.
- **Zero Template / Lisensi Terbuka:** Semua kode ditulis manual, tanpa aset atau logo instansi pemerintah.
- **Keselarasan Desain Frontend (*Civic Split-Screen*):** Data kosong **wajib `null`** (tidak pernah `0`, agar UI merender `—` + `Belum tersedia`), `mv_wilayah_ringkasan` wajib memuat `has_data` (pola hatch lubang data di peta) dan `lewat_tenggat_count`, `paket` memuat `sumber_dana_id` opsional (untuk filter pill `?dana=`), dan Caddy mendukung HTTP `Range` untuk file self-host `/tiles/*.pmtiles` Protomaps.

## Review Focus

1. **Double-counting lintas rantai transfer anggaran** (APBN → Dana Desa Rp900 juta → 3 kegiatan APBDes): `v_belanja_unik` harus menghitung total belanja akhir Rp900 juta (bukan Rp1,8 miliar) dan memisahkan total transfer secara tegas — **dipasang di Task 3 (`AntiDoubleCountingTest`)**.
2. **SSRF & redirect bypass pada HTTP fetcher** (`http://169.254.169.254/...`, `http://127.0.0.1`, atau URL `.go.id` yang me-redirect 302 ke IP internal): `SafeHttpClient` harus melempar `UnsafeUrlException` sebelum request dan di setiap redirect hop — **dipasang di Task 5 (`SafeHttpClientSecurityTest`)**.
3. **Kebocoran bahasa menuduh pada mesin temuan** (kata terlarang `korupsi`, `fiktif`, `curang`, `mark-up`, `mangkrak`, `korup` di `judul_netral` atau `detail`): seluruh 5 aturan Sprint 1 wajib lulus filter kata terlarang — **dipasang di Task 8 (`TemuanLanguageGuardTest`)**.
4. **Kebocoran PII saat normalisasi data LPSE** (NPWP 15/16 digit mentah & nama lengkap pejabat seperti `Dr. Ir. Budi Santoso, M.T.`): normalizer wajib menghasilkan `npwp_hmac` deterministik dan `ppk_inisial = "B.S."` tanpa menyimpan string asli — **dipasang di Task 6 (`NormalizerAndSnapshotTest`)**.
5. **Input LPSE/CSV tidak rapi & impor berulang** (format rupiah `Rp 4.950.000.000,00`, field opsional kosong harus `NULL` bukan `0`, dan impor ulang `kode_paket` yang sama): parser dan persistence service wajib idempoten (0 duplikat `paket` dan 0 duplikat `snapshot` saat `hash_konten` sama) — **dipasang di Task 6 & Task 7 (`NormalizerAndSnapshotTest`, `CsvImportPipelineTest`)**.

---

## File Structure (Sprint 1)

```text
jejakdana/
├── docker-compose.yml
├── docker/
│   ├── api/Dockerfile
│   └── caddy/Caddyfile
├── docs/
│   ├── DATA-SOURCES.md
│   └── superpowers/plans/2026-12-02-sprint-1-backend-database-pipeline.md
└── apps/api/
    ├── config/jejakdana.php
    ├── database/
    │   ├── migrations/
    │   │   ├── 2026_12_02_000001_enable_postgres_extensions.php
    │   │   ├── 2026_12_02_000002_create_wilayah_and_instansi_tables.php
    │   │   ├── 2026_12_02_000003_create_anggaran_tables.php
    │   │   ├── 2026_12_02_000004_create_pengadaan_and_penyedia_tables.php
    │   │   ├── 2026_12_02_000005_create_dokumen_and_rab_tables.php
    │   │   ├── 2026_12_02_000006_create_riwayat_temuan_pipeline_tables.php
    │   │   ├── 2026_12_02_000007_create_partisipasi_notifikasi_audit_tables.php
    │   │   └── 2026_12_02_000008_create_views_and_indexes.php
    │   └── seeders/
    │       ├── DatabaseSeeder.php
    │       ├── SumberDanaSeeder.php
    │       ├── WilayahSeeder.php
    │       ├── HariLiburSeeder.php
    │       └── PipelineSourceSeeder.php
    ├── app/
    │   ├── Domain/
    │   │   ├── Shared/
    │   │   │   ├── Enums/ (13 Backed Enums)
    │   │   │   └── Traits/HasPublicId.php
    │   │   ├── Wilayah/Models/Wilayah.php
    │   │   ├── Wilayah/Models/Instansi.php
    │   │   ├── Anggaran/Models/{SumberDana,Program,Kegiatan,PenerimaManfaat}.php
    │   │   ├── Anggaran/Services/BelanjaAggregationService.php
    │   │   ├── Pengadaan/Models/{Paket,Peserta,JadwalTahap,Kontrak,Pembayaran,Dokumen}.php
    │   │   ├── Penyedia/Models/Penyedia.php
    │   │   ├── Audit/Models/AuditLog.php
    │   │   ├── Audit/Services/AuditLogger.php
    │   │   ├── Pipeline/
    │   │   │   ├── Exceptions/{UnsafeUrlException,CircuitOpenException,RobotsDisallowedException}.php
    │   │   │   ├── Models/{PipelineSource,PipelineRun,Snapshot}.php
    │   │   │   └── Services/{SafeHttpClient,RobotsChecker,HostRateLimiter,CircuitBreaker,ArchiveStorageService,RupiahParser,PiiSanitizer,LpseHtmlParser,PaketNormalizer,PaketPersistenceService}.php
    │   │   └── Temuan/
    │   │       ├── Contracts/TemuanRuleInterface.php
    │   │       ├── DTOs/TemuanResult.php
    │   │       ├── Models/Temuan.php
    │   │       ├── Rules/{TenggatTerlampauiRule,KontrakMendekatiPaguRule,PenyediaBerulangRule,PenunjukanLangsungTinggiRule,DokumenTidakTersediaRule}.php
    │   │       └── Services/TemuanEngine.php
    │   ├── Jobs/Pipeline/{DiscoverSourceJob,FetchArchiveJob,ParseNormalizeJob}.php
    │   ├── Console/Commands/{AuditVerifyCommand,ProbeLpseCommand,ImportCsvCommand,RunFindingsCommand,ExportSprint1CheckCommand}.php
    │   └── Http/Controllers/Api/V1/HealthController.php
    └── tests/
        ├── Fixtures/{lpse_surabaya_sample.html,lpse_surabaya_sample.csv}
        ├── Feature/HealthEndpointTest.php
        ├── Feature/DatabaseSchemaContractTest.php
        ├── Feature/AntiDoubleCountingTest.php
        ├── Feature/AuditLogChainTest.php
        ├── Feature/CsvImportPipelineTest.php
        └── Unit/{SafeHttpClientSecurityTest,NormalizerAndSnapshotTest,FindingsEngineSprint1Test,TemuanLanguageGuardTest}.php
```

---

### Task 1: Monorepo Init, Docker Compose Stack & Laravel 11 Scaffolding

**Files:**
- Create: `jejakdana/.gitignore`
- Create: `jejakdana/docker-compose.yml`
- Create: `jejakdana/docker/api/Dockerfile`
- Create: `jejakdana/docker/caddy/Caddyfile`
- Create: `jejakdana/apps/api/` (Laravel 11 scaffold + packages)
- Create: `jejakdana/apps/api/config/jejakdana.php`
- Create: `jejakdana/apps/api/app/Http/Controllers/Api/V1/HealthController.php`
- Modify: `jejakdana/apps/api/routes/api.php`
- Test: `jejakdana/apps/api/tests/Feature/HealthEndpointTest.php`

**Interfaces:**
- Produces:
  - Docker services: `postgres` (PostGIS 16-3.4, DB `jejakdana` & `jejakdana_test`), `redis`, `meilisearch`, `minio` (buckets `jejakdana-archives`, `jejakdana-docs`, `jejakdana-reports`), `api`, `horizon`, `caddy`.
  - `config('jejakdana.*')`: keys `npwp_pepper`, `allowed_crawl_domains`, `rate_limit_min_ms`, `rate_limit_max_ms`, `circuit_failure_threshold`, `circuit_cooldown_seconds`, `findings_version`.
  - `GET /api/v1/health` → HTTP 200 `{ "status": "ok", "services": { "postgres": true, "postgis": true, "redis": true, "meilisearch": true, "minio": true } }`.

- [ ] **Step 1: Verifikasi Docker Desktop aktif & inisialisasi repo Git**

Run: `docker info --format '{{.ServerVersion}}'`
Expected: Output versi Docker Engine (mis. `27.x.x`), exit code 0.

Run di workspace root (`heketon`):
```powershell
mkdir jejakdana; cd jejakdana; git init
```

- [ ] **Step 2: Buat `docker/api/Dockerfile`, `docker/caddy/Caddyfile`, `docker-compose.yml`, dan `.gitignore`**

Ketentuan spesifik yang wajib terpasang:
- `docker/api/Dockerfile`: base `php:8.3-fpm-alpine`, install ekstensi `pdo_pgsql`, `pgsql`, `gd` (dengan freetype/jpeg/webp untuk watermark Sprint 3), `bcmath`, `zip`, `pcntl` (wajib untuk Horizon), `redis` via pecl, plus `composer:2` binary.
- `docker-compose.yml`: 7 service (`postgres` image `postgis/postgis:16-3.4-alpine`, `redis:7-alpine`, `getmeili/meilisearch:v1.11`, `minio/minio:latest` + init container `minio-init` pembuat 3 bucket `jejakdana-archives`, `jejakdana-docs`, `jejakdana-reports`, `api`, `horizon`, `caddy:2-alpine`). Sertakan init script Postgres yang juga membuat database `jejakdana_test` dengan ekstensi `postgis`.
- `docker/caddy/Caddyfile`: reverse proxy `/api/*` ke `api:8000` (atau `php-fpm` via `php_fastcgi api:9000`), sajikan file statis `/tiles/*.pmtiles` dengan dukungan HTTP `Range` (`Accept-Ranges: bytes` + header CORS) untuk Protomaps MapLibre, dan pasang security headers (`X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: strict-origin-when-cross-origin`). Simpan juga token warna/tipografi di `docs/design-tokens.css` agar siap dipakai Sprint 2.

- [ ] **Step 3: Scaffold Laravel 11 ke `apps/api` via Docker & pasang dependensi**

Run dari `jejakdana/`:
```powershell
docker run --rm -v "${PWD}/apps:/app" -w /app composer:2 create-project laravel/laravel:^11.0 api --prefer-dist --no-interaction
docker compose up -d --build postgres redis meilisearch minio api
docker compose exec api composer require laravel/horizon predis/predis meilisearch/meilisearch-php barryvdh/laravel-dompdf minishlink/web-push league/flysystem-aws-s3-v3 symfony/dom-crawler symfony/css-selector
docker compose exec api php artisan install:api --no-interaction
docker compose exec api php artisan horizon:install
```
Expected: Semua container running (`docker compose ps` menunjukkan status `Up`), `apps/api/routes/api.php` terbuat.

- [ ] **Step 4: Konfigurasi `apps/api/.env`, `apps/api/.env.testing`, `config/filesystems.php` (disk `minio_archives`, `minio_docs`, `minio_reports`), dan `config/jejakdana.php`**

`config/jejakdana.php` memetakan:
- `npwp_pepper` ← `env('APP_NPWP_PEPPER', 'dev-pepper-change-in-prod')`
- `allowed_crawl_domains` ← `['.go.id']`
- `rate_limit_min_ms` ← `2000`, `rate_limit_max_ms` ← `3000`, `rate_limit_jitter_pct` ← `40`
- `circuit_failure_threshold` ← `3`, `circuit_cooldown_seconds` ← `3600`
- `findings_version` ← `'v1.0'`
- `user_agent` ← `'JejakDana/1.0 (+https://jejakdana.id/bot; kontak@jejakdana.id)'`

- [ ] **Step 5: Tulis failing test `HealthEndpointTest.php`**

```php
<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthEndpointTest extends TestCase
{
    public function test_health_endpoint_reports_all_core_services_ready(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertOk()
            ->assertJson([
                'status' => 'ok',
                'services' => [
                    'postgres' => true,
                    'postgis' => true,
                    'redis' => true,
                    'meilisearch' => true,
                    'minio' => true,
                ],
            ]);
    }
}
```

- [ ] **Step 6: Jalankan test untuk memastikan gagal**

Run: `docker compose exec api php artisan test --filter=HealthEndpointTest`
Expected: FAIL (404 Not Found pada `/api/v1/health`).

- [ ] **Step 7: Implementasikan `HealthController::__invoke(): JsonResponse` dan daftarkan route `GET /api/v1/health`**

`HealthController` mengecek: `DB::selectOne('SELECT 1')`, `DB::selectOne('SELECT PostGIS_Version()')`, `Redis::ping()`, HTTP GET ke `config('scout.meilisearch.host') . '/health'` (atau `env('MEILISEARCH_HOST')`), dan `Storage::disk('minio_archives')->exists('.health')` (atau `bucketExists` check). Kembalikan HTTP 200 jika semua `true`, HTTP 503 jika ada yang `false`.

- [ ] **Step 8: Jalankan test untuk memastikan lulus**

Run: `docker compose exec api php artisan test --filter=HealthEndpointTest`
Expected: PASS (1 passed).

- [ ] **Step 9: Commit**

```powershell
git add .
git commit -m "chore: bootstrap jejakdana monorepo, docker stack, laravel 11 api, and health endpoint"
```

---

### Task 2: Domain Backed Enums & Complete 24-Table PostgreSQL + PostGIS Migrations

**Files:**
- Create: `apps/api/app/Domain/Shared/Enums/ProvenanceLabel.php`
- Create: `apps/api/app/Domain/Shared/Enums/LevelPembelanjaan.php`
- Create: `apps/api/app/Domain/Shared/Enums/JenisKegiatan.php`
- Create: `apps/api/app/Domain/Shared/Enums/JenisPaket.php`
- Create: `apps/api/app/Domain/Shared/Enums/MetodePengadaan.php`
- Create: `apps/api/app/Domain/Shared/Enums/StatusPaket.php`
- Create: `apps/api/app/Domain/Shared/Enums/PresisiLokasi.php`
- Create: `apps/api/app/Domain/Shared/Enums/StatusAksesDokumen.php`
- Create: `apps/api/app/Domain/Shared/Enums/JenisTemuan.php`
- Create: `apps/api/app/Domain/Shared/Enums/TingkatTemuan.php`
- Create: `apps/api/app/Domain/Shared/Enums/StatusSumberPipeline.php`
- Create: `apps/api/app/Domain/Shared/Enums/StatusModerasi.php`
- Create: `apps/api/app/Domain/Shared/Enums/StatusPpid.php`
- Create: `apps/api/database/migrations/2026_12_02_000001_enable_postgres_extensions.php`
- Create: `apps/api/database/migrations/2026_12_02_000002_create_wilayah_and_instansi_tables.php`
- Create: `apps/api/database/migrations/2026_12_02_000003_create_anggaran_tables.php`
- Create: `apps/api/database/migrations/2026_12_02_000004_create_pengadaan_and_penyedia_tables.php`
- Create: `apps/api/database/migrations/2026_12_02_000005_create_dokumen_and_rab_tables.php`
- Create: `apps/api/database/migrations/2026_12_02_000006_create_riwayat_temuan_pipeline_tables.php`
- Create: `apps/api/database/migrations/2026_12_02_000007_create_partisipasi_notifikasi_audit_tables.php`
- Test: `apps/api/tests/Feature/DatabaseSchemaContractTest.php`

**Interfaces:**
- Produces:
  - 13 string-backed PHP Enums (masing-masing punya `public static function values(): array`).
  - Semua 24 tabel dari Spec Bagian 2.3 (plus `hari_libur` sebagai tabel referensi hari kerja UU KIP, total 25 tabel domain): `wilayah`, `instansi`, `sumber_dana`, `program`, `kegiatan`, `penerima_manfaat`, `paket`, `penyedia`, `peserta`, `jadwal_tahap`, `dokumen`, `kontrak`, `pembayaran`, `rab_item`, `harga_acuan`, `rab_perbandingan`, `snapshot`, `temuan`, `pipeline_sources`, `pipeline_runs`, `permintaan_informasi`, `hari_libur`, `laporan_warga`, `tanggapan_resmi`, `langganan`, `pengingat`, `audit_log`.
  - Catatan urutan FK: buat `dokumen` sebelum `kontrak` dan `pembayaran` (atau tambah FK `sumber_dokumen_id` setelah `dokumen` dibuat) agar migrasi bebas error urutan dependensi.

- [ ] **Step 1: Tulis failing test `DatabaseSchemaContractTest.php`**

```php
<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseSchemaContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_domain_tables_exist(): void
    {
        $expected = [
            'wilayah', 'instansi', 'sumber_dana', 'program', 'kegiatan', 'penerima_manfaat',
            'paket', 'penyedia', 'peserta', 'jadwal_tahap', 'dokumen', 'kontrak', 'pembayaran',
            'rab_item', 'harga_acuan', 'rab_perbandingan', 'snapshot', 'temuan',
            'pipeline_sources', 'pipeline_runs', 'permintaan_informasi', 'hari_libur',
            'laporan_warga', 'tanggapan_resmi', 'langganan', 'pengingat', 'audit_log',
        ];

        foreach ($expected as $table) {
            $this->assertTrue(Schema::hasTable($table), "Tabel {$table} tidak ditemukan");
        }
    }

    public function test_paket_rejects_invalid_status_and_missing_sumber_url(): void
    {
        $this->expectException(QueryException::class);
        DB::table('paket')->insert([
            'lpse_kode' => 'surabaya',
            'kode_paket' => '99999',
            'tahun' => 2026,
            'nama' => 'Paket Uji',
            'jenis' => 'konstruksi',
            'metode' => 'tender',
            'status' => 'korup_invalid',
            'presisi_lokasi' => 'kabkota',
            'provenance_label' => 'portal',
            'sumber_url' => null,
            'pertama_dilihat' => now(),
            'terakhir_dilihat' => now(),
            'hash_konten' => str_repeat('a', 64),
        ]);
    }

    public function test_postgis_point_column_accepts_wgs84_geometry(): void
    {
        DB::statement("INSERT INTO wilayah (kode_bps, nama, tipe, centroid, created_at, updated_at)
            VALUES ('3578', 'Kota Surabaya', 'kabupaten', ST_SetSRID(ST_MakePoint(112.7521, -7.2575), 4326), NOW(), NOW())");

        $row = DB::selectOne("SELECT ST_X(centroid) AS lng, ST_Y(centroid) AS lat FROM wilayah WHERE kode_bps = '3578'");
        $this->assertEqualsWithDelta(112.7521, (float) $row->lng, 0.0001);
        $this->assertEqualsWithDelta(-7.2575, (float) $row->lat, 0.0001);
    }
}
```

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `docker compose exec api php artisan test --filter=DatabaseSchemaContractTest`
Expected: FAIL (`Tabel wilayah tidak ditemukan`).

- [ ] **Step 3: Implementasikan 13 Backed Enum di `app/Domain/Shared/Enums/`**

Nilai persis mengikuti Spec Bagian 2.3 (mis. `ProvenanceLabel`: `resmi`, `portal`, `permohonan`, `warga`, `sistem`, `belum_tersedia`; `JenisTemuan`: 10 kode persis sesuai `CHECK` constraint tabel `temuan`).

- [ ] **Step 4: Implementasikan 7 file migrasi PostgreSQL + PostGIS**

Gunakan `DB::statement(...)` untuk kolom `GEOMETRY(MultiPolygon, 4326)`, `GEOMETRY(Point, 4326)`, `TEXT[]`, dan semua `CHECK` constraints (mengacu ke `Enum::values()`). Pastikan `paket` tidak punya kolom `ppk` nama penuh (hanya `ppk_inisial VARCHAR(20)`), memiliki `sumber_dana_id SMALLINT FK -> sumber_dana(id) NULL` (agar filter URL `?dana=` langsung jalan), dan `penyedia` hanya punya `npwp_hmac VARCHAR(64) UNIQUE NULL`.

- [ ] **Step 5: Jalankan migrasi pada DB utama & jalankan test**

Run:
```powershell
docker compose exec api php artisan migrate --force
docker compose exec api php artisan test --filter=DatabaseSchemaContractTest
```
Expected: PASS (3 passed).

- [ ] **Step 6: Commit**

```powershell
git add apps/api/app/Domain/Shared/Enums apps/api/database/migrations apps/api/tests/Feature/DatabaseSchemaContractTest.php
git commit -m "feat(db): add 13 domain enums and complete 24-table postgres+postgis migrations"
```

---

### Task 3: Anti Double-Counting View, Materialized View, Eloquent Models & Seeders

**Files:**
- Create: `apps/api/database/migrations/2026_12_02_000008_create_views_and_indexes.php`
- Create: `apps/api/app/Domain/Shared/Traits/HasPublicId.php`
- Create: `apps/api/app/Domain/Wilayah/Models/{Wilayah,Instansi}.php`
- Create: `apps/api/app/Domain/Anggaran/Models/{SumberDana,Program,Kegiatan,PenerimaManfaat}.php`
- Create: `apps/api/app/Domain/Anggaran/Services/BelanjaAggregationService.php`
- Create: `apps/api/app/Domain/Pengadaan/Models/{Paket,Peserta,JadwalTahap,Kontrak,Pembayaran,Dokumen}.php`
- Create: `apps/api/app/Domain/Penyedia/Models/Penyedia.php`
- Create: `apps/api/app/Domain/Pipeline/Models/{PipelineSource,PipelineRun,Snapshot}.php`
- Create: `apps/api/app/Domain/Temuan/Models/Temuan.php`
- Create: `apps/api/database/seeders/{SumberDanaSeeder,WilayahSeeder,HariLiburSeeder,PipelineSourceSeeder}.php`
- Modify: `apps/api/database/seeders/DatabaseSeeder.php`
- Test: `apps/api/tests/Feature/AntiDoubleCountingTest.php`

**Interfaces:**
- Consumes: 24-table schema & 13 Enums dari Task 2.
- Produces:
  - PostgreSQL View `v_belanja_unik` dan Materialized View `mv_wilayah_ringkasan` (+ seluruh indeks GiST, GIN `pg_trgm`, partial indexes dari Spec Bagian 2.5).
  - `BelanjaAggregationService::ringkasanPerLapis(int $wilayahId, int $tahun): array` → mengembalikan `['belanja_per_lapis' => [...], 'transfer_terpisah' => [...]]`.
  - `BelanjaAggregationService::refreshWilayahSummary(): void` → menjalankan `REFRESH MATERIALIZED VIEW CONCURRENTLY mv_wilayah_ringkasan` (atau non-concurrent jika baru pertama kali).
  - Seeders idempoten (`updateOrInsert` / `upsert`): 10 `sumber_dana`, hirarki `wilayah` (Nasional `00` → Jawa Timur `35` → Kota Surabaya `3578` + 31 kecamatan Surabaya + cadangan Sidoarjo `3515` & Malang `3573`), `hari_libur` 2025–2027, 3 `pipeline_sources`.

- [ ] **Step 1: Tulis failing test `AntiDoubleCountingTest.php` (Review Focus #1)**

```php
<?php

namespace Tests\Feature;

use App\Domain\Anggaran\Services\BelanjaAggregationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AntiDoubleCountingTest extends TestCase
{
    use RefreshDatabase;

    public function test_apbn_to_dana_desa_to_apbdes_chain_is_never_double_counted(): void
    {
        $this->seed();
        $surabayaId = DB::table('wilayah')->where('kode_bps', '3578')->value('id');
        $apbnId = DB::table('sumber_dana')->where('kode', 'APBN')->value('id');
        $ddId = DB::table('sumber_dana')->where('kode', 'DANA_DESA')->value('id');

        $instansiPusat = DB::table('instansi')->insertGetId([
            'nama' => 'Kementerian Keuangan', 'nama_normalized' => 'kementerian keuangan',
            'tipe' => 'kementerian', 'wilayah_id' => $surabayaId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $instansiDesa = DB::table('instansi')->insertGetId([
            'nama' => 'Pemerintah Desa Contoh', 'nama_normalized' => 'pemerintah desa contoh',
            'tipe' => 'pemdes', 'wilayah_id' => $surabayaId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Lapis 1/2: APBN mengirim transfer Dana Desa Rp900.000.000
        $transferProgramId = DB::table('program')->insertGetId([
            'instansi_id' => $instansiPusat, 'wilayah_id' => $surabayaId, 'tahun' => 2026,
            'kode' => 'TRF-DD-01', 'nama' => 'Transfer Dana Desa', 'pagu' => 900000000,
            'sumber_dana_id' => $apbnId, 'level_pembelanjaan' => 'pusat', 'is_transfer' => true,
            'provenance_label' => 'portal', 'sumber_url' => 'https://djpk.kemenkeu.go.id/test',
            'diambil_pada' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Lapis 6: Desa membelanjakan Rp900.000.000 (merujuk transfer_id)
        DB::table('program')->insert([
            'instansi_id' => $instansiDesa, 'wilayah_id' => $surabayaId, 'tahun' => 2026,
            'kode' => 'APBDES-01', 'nama' => 'Pembangunan Jalan Desa', 'pagu' => 900000000,
            'sumber_dana_id' => $ddId, 'level_pembelanjaan' => 'desa', 'is_transfer' => false,
            'transfer_id' => $transferProgramId, 'provenance_label' => 'resmi',
            'sumber_url' => 'https://desa.example.go.id/apbdes', 'diambil_pada' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $service = app(BelanjaAggregationService::class);
        $result = $service->ringkasanPerLapis($surabayaId, 2026);

        $totalBelanja = array_sum(array_column($result['belanja_per_lapis'], 'total_pagu'));
        $totalTransfer = array_sum(array_column($result['transfer_terpisah'], 'total_pagu'));

        $this->assertEquals(900000000.0, $totalBelanja);
        $this->assertEquals(900000000.0, $totalTransfer);
        $this->assertCount(1, $result['belanja_per_lapis']);
        $this->assertSame('desa', $result['belanja_per_lapis'][0]['level_pembelanjaan']);
    }

    public function test_mv_wilayah_ringkasan_refreshes_and_returns_surabaya_row(): void
    {
        $this->seed();
        app(BelanjaAggregationService::class)->refreshWilayahSummary();

        $row = DB::table('mv_wilayah_ringkasan')->where('kode_bps', '3578')->first();
        $this->assertNotNull($row);
    }
}
```

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `docker compose exec api php artisan test --filter=AntiDoubleCountingTest`
Expected: FAIL (`Class BelanjaAggregationService not found`).

- [ ] **Step 3: Buat migrasi `2026_12_02_000008_create_views_and_indexes.php`**

Membuat `v_belanja_unik`, `mv_wilayah_ringkasan` (dengan `COALESCE(pk.tahun, 0)` pada `GROUP BY`, kolom `has_data` untuk pola hatch peta tanpa data, `lewat_tenggat_count`, `temuan_prioritas`, `pct_dokumen_lengkap`, dan unique index `(wilayah_id, tahun)` agar wilayah tanpa paket tetap muncul dan `CONCURRENTLY` tidak pernah gagal), serta seluruh 11 indeks kinerja dari Spec Bagian 2.5.

- [ ] **Step 4: Implementasikan `HasPublicId`, seluruh Eloquent Models inti, `BelanjaAggregationService`, dan 4 Seeders**

Pastikan seluruh Model mendefinisikan `$fillable` eksplisit (VibeSec: cegah mass assignment), cast Enum PHP 8.3, dan relasi Eloquent. Pastikan `SumberDanaSeeder`, `WilayahSeeder`, `HariLiburSeeder`, dan `PipelineSourceSeeder` idempoten.

- [ ] **Step 5: Jalankan migrasi, seed, dan test**

Run:
```powershell
docker compose exec api php artisan migrate --force
docker compose exec api php artisan db:seed --force
docker compose exec api php artisan test --filter=AntiDoubleCountingTest
```
Expected: PASS (2 passed).

- [ ] **Step 6: Commit**

```powershell
git add apps/api/database apps/api/app/Domain apps/api/tests/Feature/AntiDoubleCountingTest.php
git commit -m "feat(db): add anti-double-counting view, materialized summary, models, and seeders"
```

---

### Task 4: Audit Log Hash-Chain Service & Verification Command

**Files:**
- Create: `apps/api/app/Domain/Audit/Models/AuditLog.php`
- Create: `apps/api/app/Domain/Audit/Services/AuditLogger.php`
- Create: `apps/api/app/Console/Commands/AuditVerifyCommand.php`
- Test: `apps/api/tests/Feature/AuditLogChainTest.php`

**Interfaces:**
- Produces:
  - `AuditLogger::record(string $aktorTipe, string $aktorId, string $aksi, string $objekTipe, string $objekId, array $metadata = []): AuditLog`
  - `AuditLogger::verifyChain(): array` → `['valid' => bool, 'checked' => int, 'broken_id' => ?int]`
  - Artisan command: `php artisan jejakdana:audit-verify` (exit `0` jika valid, exit `1` jika ada baris yang diubah).

- [ ] **Step 1: Tulis failing test `AuditLogChainTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Domain\Audit\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditLogChainTest extends TestCase
{
    use RefreshDatabase;

    public function test_hash_chain_verifies_cleanly_and_detects_tampering(): void
    {
        $logger = app(AuditLogger::class);
        $first = $logger->record('system', 'pipeline', 'import_csv', 'paket', '1', ['rows' => 10]);
        $second = $logger->record('system', 'findings', 'evaluate', 'paket', '1', ['found' => 2]);

        $this->assertSame($first->hash_self, $second->hash_prev);
        $this->artisan('jejakdana:audit-verify')->assertExitCode(0);

        // Simulasikan modifikasi ilegal langsung di DB
        DB::table('audit_log')->where('id', $first->id)->update(['metadata' => json_encode(['rows' => 999])]);

        $this->artisan('jejakdana:audit-verify')
            ->expectsOutputToContain("BROKEN at id={$first->id}")
            ->assertExitCode(1);
    }
}
```

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `docker compose exec api php artisan test --filter=AuditLogChainTest`
Expected: FAIL (`Class AuditLogger not found`).

- [ ] **Step 3: Implementasikan `AuditLog`, `AuditLogger`, dan `AuditVerifyCommand`**

Di `AuditLogger::record()`, bungkus dalam `DB::transaction()` dan panggil `DB::selectOne('SELECT pg_advisory_xact_lock(982451653)')` sebelum membaca `hash_self` baris terakhir (genesis `hash_prev = str_repeat('0', 64)`). Hitung `hash_self = hash('sha256', implode('|', [$hashPrev, $aktorTipe, $aktorId, $aksi, $objekTipe, $objekId, json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $waktuIso]))`.

- [ ] **Step 4: Jalankan test untuk memastikan lulus**

Run: `docker compose exec api php artisan test --filter=AuditLogChainTest`
Expected: PASS (1 passed).

- [ ] **Step 5: Commit**

```powershell
git add apps/api/app/Domain/Audit apps/api/app/Console/Commands/AuditVerifyCommand.php apps/api/tests/Feature/AuditLogChainTest.php
git commit -m "feat(audit): add tamper-evident hash chain logger and audit-verify command"
```

---

### Task 5: Ethical HTTP Fetcher (SSRF Guard, robots.txt, Rate Limiter, Circuit Breaker) & MinIO Archiver

**Files:**
- Create: `apps/api/app/Domain/Pipeline/Exceptions/{UnsafeUrlException,CircuitOpenException,RobotsDisallowedException}.php`
- Create: `apps/api/app/Domain/Pipeline/Services/SafeHttpClient.php`
- Create: `apps/api/app/Domain/Pipeline/Services/RobotsChecker.php`
- Create: `apps/api/app/Domain/Pipeline/Services/HostRateLimiter.php`
- Create: `apps/api/app/Domain/Pipeline/Services/CircuitBreaker.php`
- Create: `apps/api/app/Domain/Pipeline/Services/ArchiveStorageService.php`
- Create: `apps/api/app/Console/Commands/ProbeLpseCommand.php`
- Test: `apps/api/tests/Unit/SafeHttpClientSecurityTest.php`

**Interfaces:**
- Produces:
  - `SafeHttpClient::validateUrl(string $url, ?callable $dnsResolver = null): void` (throws `UnsafeUrlException`).
  - `SafeHttpClient::get(string $url, string $sourceKode, bool $bypassRateLimit = false): array` → `['status' => int, 'body' => string, 'content_type' => string, 'final_url' => string]`.
  - `RobotsChecker::isAllowed(string $url, ?string $robotsTxtOverride = null): bool`.
  - `CircuitBreaker::assertClosed(PipelineSource $source): void`, `recordSuccess(PipelineSource $source): void`, `recordFailure(PipelineSource $source): void`.
  - `ArchiveStorageService::store(string $sourceKode, string $ext, string $rawContent): array` → `['object_key' => string, 'hash_sha256' => string, 'size_bytes' => int]`.
  - Artisan command: `php artisan jejakdana:probe-lpse` → menguji LPSE Surabaya, Sidoarjo, Malang, memperbarui tabel `pipeline_sources`, dan menulis laporan status ke `docs/DATA-SOURCES.md`.

- [ ] **Step 1: Tulis failing test `SafeHttpClientSecurityTest.php` (Review Focus #2)**

```php
<?php

namespace Tests\Unit;

use App\Domain\Pipeline\Exceptions\RobotsDisallowedException;
use App\Domain\Pipeline\Exceptions\UnsafeUrlException;
use App\Domain\Pipeline\Models\PipelineSource;
use App\Domain\Pipeline\Services\CircuitBreaker;
use App\Domain\Pipeline\Services\RobotsChecker;
use App\Domain\Pipeline\Services\SafeHttpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SafeHttpClientSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_blocks_private_loopback_metadata_and_non_goid_urls(): void
    {
        $client = app(SafeHttpClient::class);
        $blocked = [
            'http://127.0.0.1/admin',
            'http://169.254.169.254/latest/meta-data/',
            'http://10.0.0.5/internal',
            'https://evil.example.com/lpse',
            'file:///etc/passwd',
        ];

        foreach ($blocked as $url) {
            try {
                $client->validateUrl($url, fn () => ['127.0.0.1']);
                $this->fail("URL seharusnya ditolak: {$url}");
            } catch (UnsafeUrlException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_blocks_redirect_from_goid_to_metadata_ip(): void
    {
        Http::fake([
            'https://lpse.surabaya.go.id/eproc4/lelang' => Http::response('', 302, [
                'Location' => 'http://169.254.169.254/latest/meta-data/',
            ]),
        ]);

        $client = app(SafeHttpClient::class);
        $this->expectException(UnsafeUrlException::class);
        $client->get('https://lpse.surabaya.go.id/eproc4/lelang', 'lpse_surabaya', bypassRateLimit: true);
    }

    public function test_robots_checker_respects_disallow_rule(): void
    {
        $robots = "User-agent: *\nDisallow: /eproc4/private\nAllow: /eproc4/lelang";
        $checker = app(RobotsChecker::class);

        $this->assertFalse($checker->isAllowed('https://lpse.surabaya.go.id/eproc4/private/123', $robots));
        $this->assertTrue($checker->isAllowed('https://lpse.surabaya.go.id/eproc4/lelang/123', $robots));
    }

    public function test_circuit_breaker_opens_after_three_failures(): void
    {
        $this->seed();
        $source = PipelineSource::where('kode', 'lpse_surabaya')->firstOrFail();
        $cb = app(CircuitBreaker::class);

        $cb->recordFailure($source);
        $cb->recordFailure($source);
        $this->assertNull($source->fresh()->circuit_open_until);

        $cb->recordFailure($source);
        $this->assertNotNull($source->fresh()->circuit_open_until);
    }
}
```

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `docker compose exec api php artisan test --filter=SafeHttpClientSecurityTest`
Expected: FAIL (`Class SafeHttpClient not found`).

- [ ] **Step 3: Implementasikan `SafeHttpClient`, `RobotsChecker`, `HostRateLimiter`, `CircuitBreaker`, `ArchiveStorageService`, dan `ProbeLpseCommand`**

Detail penting:
- `SafeHttpClient`: hanya izinkan skema `http`/`https`, host harus berakhiran `.go.id` (sesuai `config('jejakdana.allowed_crawl_domains')`), resolve IP via `dns_get_record` / `gethostbynamel` dan tolak `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE` gagal (`filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false`). Nonaktifkan auto-redirect (`withoutRedirecting()`), ikuti maks 3 hop secara manual dengan memanggil `validateUrl()` sebelum setiap hop.
- `ArchiveStorageService`: simpan ke `Storage::disk('minio_archives')` dengan key `"{$sourceKode}/" . now()->format('Y/m/d') . "/{$hash}.{$ext}"`.

- [ ] **Step 4: Jalankan test untuk memastikan lulus**

Run: `docker compose exec api php artisan test --filter=SafeHttpClientSecurityTest`
Expected: PASS (4 passed).

- [ ] **Step 5: Jalankan `jejakdana:probe-lpse` untuk mengecek akses nyata LPSE Surabaya & cadangan (Hari 1 Gate)**

Run: `docker compose exec api php artisan jejakdana:probe-lpse`
Expected: File `docs/DATA-SOURCES.md` terbuat dengan status HTTP, status `robots.txt`, dan rekomendasi apakah Surabaya bisa langsung di-crawl atau perlu mode `manual_csv` / pindah kota cadangan.

- [ ] **Step 6: Commit**

```powershell
git add apps/api/app/Domain/Pipeline apps/api/app/Console/Commands/ProbeLpseCommand.php apps/api/tests/Unit/SafeHttpClientSecurityTest.php docs/DATA-SOURCES.md
git commit -m "feat(pipeline): add SSRF-guarded fetcher, robots checker, circuit breaker, minio archiver, and LPSE probe"
```

---

### Task 6: LPSE HTML Parser, PII-Safe Normalizer & Snapshot/Idempotent Persistence

**Files:**
- Create: `apps/api/app/Domain/Pipeline/Services/RupiahParser.php`
- Create: `apps/api/app/Domain/Pipeline/Services/PiiSanitizer.php`
- Create: `apps/api/app/Domain/Pipeline/Services/LpseHtmlParser.php`
- Create: `apps/api/app/Domain/Pipeline/Services/PaketNormalizer.php`
- Create: `apps/api/app/Domain/Pipeline/Services/PaketPersistenceService.php`
- Create: `apps/api/tests/Fixtures/lpse_surabaya_sample.html`
- Test: `apps/api/tests/Unit/NormalizerAndSnapshotTest.php`

**Interfaces:**
- Consumes: Models (`Paket`, `Penyedia`, `Instansi`, `Wilayah`, `Snapshot`) dari Task 3.
- Produces:
  - `RupiahParser::parse(?string $raw): ?string` → string desimal 2 angka (mis. `'4950000000.00'`) atau `null` jika kosong/`-`.
  - `PiiSanitizer::toInitials(?string $fullName): ?string` → inisial murni tanpa gelar akademik/keagamaan (`'Dr. Ir. Budi Santoso, S.T., M.T.'` → `'B.S.'`).
  - `PiiSanitizer::hmacNpwp(?string $rawNpwp): ?string` → 64-char hex HMAC-SHA256 atas digit NPWP saja (`preg_replace('/\D/', '', $rawNpwp)`).
  - `LpseHtmlParser::parseDetailHtml(string $html, string $sourceUrl): array` → raw associative array dari arsip HTML LPSE.
  - `PaketNormalizer::normalize(array $raw, string $lpseKode): array` → payload tervalidasi sesuai skema `paket` + `hash_konten` deterministik (SHA-256 canonical JSON).
  - `PaketPersistenceService::upsertWithSnapshot(array $normalized, string $rawArchiveKey): array` → `['paket' => Paket, 'created' => bool, 'snapshot_created' => bool, 'diff' => ?array]`.

- [ ] **Step 1: Buat fixture `tests/Fixtures/lpse_surabaya_sample.html` & tulis failing test `NormalizerAndSnapshotTest.php` (Review Focus #4 & #5)**

```php
<?php

namespace Tests\Unit;

use App\Domain\Pipeline\Services\PaketNormalizer;
use App\Domain\Pipeline\Services\PaketPersistenceService;
use App\Domain\Pipeline\Services\PiiSanitizer;
use App\Domain\Pipeline\Services\RupiahParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NormalizerAndSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_rupiah_parser_handles_indonesian_currency_and_nulls(): void
    {
        $this->assertSame('4950000000.00', RupiahParser::parse('Rp 4.950.000.000,00'));
        $this->assertSame('125000000.50', RupiahParser::parse('125.000.000,50'));
        $this->assertNull(RupiahParser::parse('-'));
        $this->assertNull(RupiahParser::parse(''));
        $this->assertNull(RupiahParser::parse(null));
    }

    public function test_pii_sanitizer_strips_titles_and_hmacs_npwp(): void
    {
        $sanitizer = app(PiiSanitizer::class);

        $this->assertSame('B.S.', $sanitizer->toInitials('Dr. Ir. H. Budi Santoso, S.T., M.T.'));
        $hmac1 = $sanitizer->hmacNpwp('01.234.567.8-901.000');
        $hmac2 = $sanitizer->hmacNpwp('012345678901000');

        $this->assertSame($hmac1, $hmac2);
        $this->assertSame(64, strlen($hmac1));
        $this->assertStringNotContainsString('01234567', $hmac1);
    }

    public function test_upsert_is_idempotent_and_records_diff_when_pagu_changes(): void
    {
        $this->seed();
        $normalizer = app(PaketNormalizer::class);
        $persistence = app(PaketPersistenceService::class);

        $raw = [
            'kode_paket' => '10045012',
            'tahun' => 2026,
            'nama' => 'Rehabilitasi Jalan Rungkut Industri',
            'jenis' => 'Pekerjaan Konstruksi',
            'metode' => 'Tender',
            'pagu' => 'Rp 4.500.000.000,00',
            'hps' => 'Rp 4.450.000.000,00',
            'nilai_kontrak' => '',
            'status' => 'Aktif',
            'satker' => 'Dinas Sumber Daya Air dan Bina Marga Kota Surabaya',
            'ppk' => 'Ir. Ahmad Fauzi, M.M.',
            'lokasi_text' => 'Kecamatan Rungkut, Kota Surabaya',
            'penyedia_nama' => 'PT Karya Jalan Nusantara',
            'penyedia_npwp' => '01.234.567.8-609.000',
            'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/10045012/pengumumanlelang',
        ];

        $norm1 = $normalizer->normalize($raw, 'lpse_surabaya');
        $res1 = $persistence->upsertWithSnapshot($norm1, 'lpse_surabaya/2026/12/02/a.html');
        $this->assertTrue($res1['created']);
        $this->assertTrue($res1['snapshot_created']);
        $this->assertSame('A.F.', $res1['paket']->ppk_inisial);
        $this->assertNull($res1['paket']->nilai_kontrak);

        // Impor ulang data identik -> tidak boleh tambah paket maupun snapshot
        $res2 = $persistence->upsertWithSnapshot($norm1, 'lpse_surabaya/2026/12/02/a.html');
        $this->assertFalse($res2['created']);
        $this->assertFalse($res2['snapshot_created']);
        $this->assertSame(1, DB::table('paket')->count());
        $this->assertSame(1, DB::table('snapshot')->count());

        // Pagu naik Rp500 juta -> snapshot baru dengan diff.pagu
        $raw['pagu'] = 'Rp 5.000.000.000,00';
        $norm3 = $normalizer->normalize($raw, 'lpse_surabaya');
        $res3 = $persistence->upsertWithSnapshot($norm3, 'lpse_surabaya/2026/12/03/b.html');
        $this->assertTrue($res3['snapshot_created']);
        $this->assertSame('4500000000.00', $res3['diff']['pagu']['old']);
        $this->assertSame('5000000000.00', $res3['diff']['pagu']['new']);
        $this->assertSame(2, DB::table('snapshot')->count());
    }
}
```

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `docker compose exec api php artisan test --filter=NormalizerAndSnapshotTest`
Expected: FAIL (`Class RupiahParser not found`).

- [ ] **Step 3: Implementasikan `RupiahParser`, `PiiSanitizer`, `LpseHtmlParser`, `PaketNormalizer`, dan `PaketPersistenceService`**

Pastikan `PaketNormalizer` memetakan string LPSE Indonesia ke Enum (`Pekerjaan Konstruksi` → `konstruksi`, `Pengadaan Barang` → `barang`, `Penunjukan Langsung` → `penunjukan_langsung`, dll.), memetakan string sumber dana (`APBD`, `APBN`, `DAK`, dll.) ke `sumber_dana_id`, dan mencocokkan `lokasi_text` ke `wilayah.id` (kecamatan/kabkota Surabaya) dengan fallback `presisi_lokasi = 'kabkota'`.

- [ ] **Step 4: Jalankan test untuk memastikan lulus**

Run: `docker compose exec api php artisan test --filter=NormalizerAndSnapshotTest`
Expected: PASS (3 passed).

- [ ] **Step 5: Commit**

```powershell
git add apps/api/app/Domain/Pipeline/Services apps/api/tests/Fixtures/lpse_surabaya_sample.html apps/api/tests/Unit/NormalizerAndSnapshotTest.php
git commit -m "feat(pipeline): add rupiah parser, PII sanitizer, LPSE parser, normalizer, and snapshot persistence"
```

---

### Task 7: Horizon Pipeline Jobs & CSV Fallback Importer (`jejakdana:import-csv`)

**Files:**
- Create: `apps/api/app/Jobs/Pipeline/DiscoverSourceJob.php`
- Create: `apps/api/app/Jobs/Pipeline/FetchArchiveJob.php`
- Create: `apps/api/app/Jobs/Pipeline/ParseNormalizeJob.php`
- Create: `apps/api/app/Console/Commands/ImportCsvCommand.php`
- Create: `apps/api/tests/Fixtures/lpse_surabaya_sample.csv`
- Test: `apps/api/tests/Feature/CsvImportPipelineTest.php`

**Interfaces:**
- Consumes: `SafeHttpClient`, `ArchiveStorageService`, `LpseHtmlParser`, `PaketNormalizer`, `PaketPersistenceService` (Tasks 5–6), `BelanjaAggregationService` (Task 3), `AuditLogger` (Task 4).
- Produces:
  - Horizon jobs pada queue `pipeline` (`$tries = 3`, `$backoff = [60, 300, 900]`).
  - Artisan command: `php artisan jejakdana:import-csv --source=lpse_surabaya --file=/path/to/file.csv` → mengarsipkan CSV ke MinIO, menormalisasi tiap baris, menyimpan `paket` + `snapshot` + `pipeline_runs` + `audit_log`, lalu me-refresh `mv_wilayah_ringkasan`.

- [ ] **Step 1: Buat fixture `tests/Fixtures/lpse_surabaya_sample.csv` (5 baris nyata/terstruktur termasuk 1 baris duplikat & 1 baris nilai kontrak kosong) & tulis failing test `CsvImportPipelineTest.php`**

```php
<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CsvImportPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_import_archives_normalizes_and_records_pipeline_run(): void
    {
        Storage::fake('minio_archives');
        $this->seed();

        $csvPath = base_path('tests/Fixtures/lpse_surabaya_sample.csv');

        $this->artisan('jejakdana:import-csv', [
            '--source' => 'lpse_surabaya',
            '--file' => $csvPath,
        ])->assertExitCode(0);

        $this->assertSame(4, DB::table('paket')->count());
        $this->assertSame(1, DB::table('pipeline_runs')->where('status', 'success')->count());
        $this->assertSame(1, DB::table('audit_log')->where('aksi', 'import_csv')->count());
        $this->assertCount(1, Storage::disk('minio_archives')->allFiles());
    }
}
```

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `docker compose exec api php artisan test --filter=CsvImportPipelineTest`
Expected: FAIL (`The command "jejakdana:import-csv" does not exist`).

- [ ] **Step 3: Implementasikan 3 Horizon Jobs (`DiscoverSourceJob`, `FetchArchiveJob`, `ParseNormalizeJob`) dan `ImportCsvCommand`**

`ImportCsvCommand` memvalidasi path file (cegah path traversal dengan `realpath()` dan `is_readable()`), mengarsipkan isi mentah CSV ke `ArchiveStorageService::store($sourceKode, 'csv', $content)`, memproses per baris dengan error isolation (baris rusak dicatat tanpa menghentikan seluruh batch), mencatat `pipeline_runs`, memanggil `AuditLogger::record()`, dan me-refresh `mv_wilayah_ringkasan`.

- [ ] **Step 4: Jalankan test untuk memastikan lulus**

Run: `docker compose exec api php artisan test --filter=CsvImportPipelineTest`
Expected: PASS (1 passed).

- [ ] **Step 5: Commit**

```powershell
git add apps/api/app/Jobs/Pipeline apps/api/app/Console/Commands/ImportCsvCommand.php apps/api/tests/Fixtures/lpse_surabaya_sample.csv apps/api/tests/Feature/CsvImportPipelineTest.php
git commit -m "feat(pipeline): add horizon pipeline jobs and idempotent CSV fallback importer"
```

---

### Task 8: Sprint 1 Deterministic Findings Engine (5 Rules), Language Guard & Gate Verification Export

**Files:**
- Create: `apps/api/app/Domain/Temuan/Contracts/TemuanRuleInterface.php`
- Create: `apps/api/app/Domain/Temuan/DTOs/TemuanResult.php`
- Create: `apps/api/app/Domain/Temuan/Rules/TenggatTerlampauiRule.php`
- Create: `apps/api/app/Domain/Temuan/Rules/KontrakMendekatiPaguRule.php`
- Create: `apps/api/app/Domain/Temuan/Rules/PenyediaBerulangRule.php`
- Create: `apps/api/app/Domain/Temuan/Rules/PenunjukanLangsungTinggiRule.php`
- Create: `apps/api/app/Domain/Temuan/Rules/DokumenTidakTersediaRule.php`
- Create: `apps/api/app/Domain/Temuan/Services/TemuanEngine.php`
- Create: `apps/api/app/Console/Commands/RunFindingsCommand.php`
- Create: `apps/api/app/Console/Commands/ExportSprint1CheckCommand.php`
- Test: `apps/api/tests/Unit/FindingsEngineSprint1Test.php`
- Test: `apps/api/tests/Unit/TemuanLanguageGuardTest.php`

**Interfaces:**
- Consumes: `Paket`, `Kontrak`, `Dokumen`, `Peserta`, `Temuan` (Task 3), `JenisTemuan`, `TingkatTemuan` (Task 2).
- Produces:
  - `TemuanRuleInterface::evaluate(Paket $paket): ?TemuanResult`
  - `TemuanEngine::evaluatePaket(Paket $paket): array` (meng-upsert temuan aktif dan menonaktifkan temuan lama yang sudah tidak berlaku, `versi_algoritma = 'v1.0'`).
  - `php artisan jejakdana:run-findings` → mengevaluasi semua paket dan me-refresh `mv_wilayah_ringkasan`.
  - `php artisan jejakdana:export-sprint1-check --output=storage/app/sprint1_check.csv` → mengekspor paket + ringkasan temuan untuk verifikasi manual 10 baris & mengecek Gerbang Sprint 1 (`total_paket >= 40`).

- [ ] **Step 1: Tulis failing tests `FindingsEngineSprint1Test.php` dan `TemuanLanguageGuardTest.php` (Review Focus #3)**

```php
<?php

namespace Tests\Unit;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Temuan\Services\TemuanEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FindingsEngineSprint1Test extends TestCase
{
    use RefreshDatabase;

    public function test_evaluates_overdue_and_near_pagu_and_missing_docs_rules(): void
    {
        $this->seed();
        $surabayaId = DB::table('wilayah')->where('kode_bps', '3578')->value('id');
        $instansiId = DB::table('instansi')->insertGetId([
            'nama' => 'Dinas Bina Marga Surabaya', 'nama_normalized' => 'dinas bina marga surabaya',
            'tipe' => 'opd_kabkota', 'wilayah_id' => $surabayaId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $paket = Paket::create([
            'lpse_kode' => 'lpse_surabaya', 'kode_paket' => '77001', 'tahun' => 2025,
            'nama' => 'Peningkatan Jalan Ahmad Yani', 'jenis' => 'konstruksi', 'metode' => 'tender',
            'pagu' => 5000000000, 'hps' => 4990000000, 'nilai_kontrak' => 4980000000,
            'status' => 'aktif', 'instansi_id' => $instansiId, 'wilayah_id' => $surabayaId,
            'presisi_lokasi' => 'kabkota', 'jadwal_selesai' => now()->subDays(120)->toDateString(),
            'provenance_label' => 'portal', 'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/77001',
            'pertama_dilihat' => now()->subYear(), 'terakhir_dilihat' => now(), 'hash_konten' => str_repeat('b', 64),
        ]);

        $results = app(TemuanEngine::class)->evaluatePaket($paket);
        $jenis = array_map(fn ($t) => $t->jenis->value, $results);

        $this->assertContains('tenggat_terlampaui', $jenis);
        $this->assertContains('kontrak_mendekati_pagu', $jenis);
        $this->assertNotContains('dokumen_tidak_tersedia', $jenis); // status masih aktif, bukan selesai
    }
}
```

```php
<?php

namespace Tests\Unit;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Temuan\Services\TemuanEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TemuanLanguageGuardTest extends TestCase
{
    use RefreshDatabase;

    private const BANNED_WORDS = ['korupsi', 'korup', 'fiktif', 'curang', 'mark-up', 'markup', 'mangkrak'];

    public function test_all_sprint1_findings_emit_strictly_neutral_indonesian_titles(): void
    {
        $this->seed();
        $surabayaId = DB::table('wilayah')->where('kode_bps', '3578')->value('id');
        $instansiId = DB::table('instansi')->insertGetId([
            'nama' => 'Dinas Uji Netral', 'nama_normalized' => 'dinas uji netral',
            'tipe' => 'opd_kabkota', 'wilayah_id' => $surabayaId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $paket = Paket::create([
            'lpse_kode' => 'lpse_surabaya', 'kode_paket' => '88001', 'tahun' => 2025,
            'nama' => 'Pembangunan Saluran Air', 'jenis' => 'konstruksi', 'metode' => 'penunjukan_langsung',
            'pagu' => 1000000000, 'nilai_kontrak' => 998000000, 'status' => 'selesai',
            'instansi_id' => $instansiId, 'wilayah_id' => $surabayaId, 'presisi_lokasi' => 'kabkota',
            'jadwal_selesai' => now()->subDays(90)->toDateString(),
            'provenance_label' => 'portal', 'sumber_url' => 'https://lpse.surabaya.go.id/eproc4/lelang/88001',
            'pertama_dilihat' => now()->subYear(), 'terakhir_dilihat' => now(), 'hash_konten' => str_repeat('c', 64),
        ]);

        $results = app(TemuanEngine::class)->evaluatePaket($paket);
        $this->assertNotEmpty($results);

        foreach ($results as $temuan) {
            $blob = mb_strtolower($temuan->judul_netral . ' ' . json_encode($temuan->detail));
            foreach (self::BANNED_WORDS as $banned) {
                $this->assertStringNotContainsString($banned, $blob, "Kata terlarang '{$banned}' ditemukan pada {$temuan->jenis->value}");
            }
        }
    }
}
```

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `docker compose exec api php artisan test --filter="FindingsEngineSprint1Test|TemuanLanguageGuardTest"`
Expected: FAIL (`Class TemuanEngine not found`).

- [ ] **Step 3: Implementasikan `TemuanRuleInterface`, `TemuanResult`, 5 Rules, `TemuanEngine`, `RunFindingsCommand`, dan `ExportSprint1CheckCommand`**

Judul netral wajib persis mengikuti Spec Bagian 4.3:
- `TenggatTerlampauiRule`: `"Tenggat terlampaui {$hari} hari"`
- `KontrakMendekatiPaguRule`: `"Nilai kontrak {$pct}% dari pagu"`
- `PenyediaBerulangRule`: `"Penyedia memenangkan {$count} paket di wilayah ini dalam 3 tahun"`
- `PenunjukanLangsungTinggiRule`: `"Proporsi pengadaan non-tender instansi mencapai {$pct}%"`
- `DokumenTidakTersediaRule`: `"Dokumen kontrak dan RAB belum terpublikasi"`

- [ ] **Step 4: Jalankan seluruh test suite Sprint 1**

Run: `docker compose exec api php artisan test`
Expected: PASS (seluruh test Task 1–8 lulus, 0 failure).

- [ ] **Step 5: Commit**

```powershell
git add apps/api/app/Domain/Temuan apps/api/app/Console/Commands/RunFindingsCommand.php apps/api/app/Console/Commands/ExportSprint1CheckCommand.php apps/api/tests/Unit/FindingsEngineSprint1Test.php apps/api/tests/Unit/TemuanLanguageGuardTest.php
git commit -m "feat(findings): add first 5 deterministic findings rules, neutral language guard, and sprint 1 check export"
```

---

## Kriteria Selesai Sprint 1 (Hari 5 Gate)

1. `docker compose ps` menunjukkan seluruh 7 service sehat dan `GET /api/v1/health` mengembalikan HTTP 200.
2. `docker compose exec api php artisan test` lulus 100% (termasuk 5 test di **Review Focus**).
3. `docker compose exec api php artisan jejakdana:audit-verify` mengembalikan exit code `0`.
4. `docs/DATA-SOURCES.md` terisi hasil probe nyata LPSE Surabaya (dan cadangan Sidoarjo/Malang).
5. Minimal **40 paket nyata** Surabaya 2025–2026 (hasil pipeline atau `jejakdana:import-csv` dari unduhan resmi) berhasil dinormalisasi, dicek manual 10 baris lewat `jejakdana:export-sprint1-check`, dan dievaluasi oleh 5 aturan temuan pertama sebelum masuk ke **Plan 2 (Sprint 2: Read API & Meilisearch)**.
