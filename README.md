# JejakDana

**Platform Transparansi Anggaran & Proyek Publik Berbasis Lokasi**  
*Sub-tema: Smart Governance & Public Service · SDG 16 (Peace, Justice and Strong Institutions)*

> *"Kami tidak hanya memetakan proyek pemerintah. Kami menelusuri tujuh lapis uang yang masuk ke satu kecamatan, dan menunjukkan lapis mana yang tidak bisa dilihat warga."*

JejakDana menghubungkan lima hal yang selama ini terpisah di portal pengadaan dan anggaran publik: **lokasi proyek → sumber dana → dokumen pengadaan → nilai & realisasi → hak warga untuk bertanya.**

---

## Tiga Pembeda Utama

1. **Menunjukkan ketidaksesuaian secara objektif (deterministik, bukan tuduhan):** perbandingan harga satuan RAB terhadap Standar Harga Daerah (SHBJ) & e-Katalog, riwayat perubahan pagu/tenggat lewat *snapshot* & *diff* berarsip, serta deteksi tenggat terlampaui — selalu dengan bahasa deskriptif-netral.
2. **Mendorong tindakan warga, bukan sekadar pajangan:** laporan kondisi lapangan ber-watermark server-side, generator surat permintaan informasi PPID (PDF) mengikuti UU 14/2008 KIP, penghitung tenggat hari kerja, serta ruang tanggapan resmi terverifikasi bagi OPD/PPID.
3. **Jujur terhadap batas data (*Data Provenance*):** setiap angka membawa label sumber (`Resmi`, `Portal`, `Permohonan`, `Warga`, `Sistem`, `Belum tersedia`) dan tautan ke URL asli. Wilayah atau dokumen yang kosong ditampilkan apa adanya — tidak pernah disamarkan menjadi `Rp 0`.

---

## Arsitektur & Stack Teknologi

| Lapisan | Teknologi | Peran |
|---|---|---|
| **Backend API** | Laravel 11 (PHP 8.3-FPM) | Modular monolith per domain, validasi, policy, PDF PPID, REST API v1 |
| **Database** | PostgreSQL 16 + PostGIS 3.4 (Lokal Docker / Supabase) | 27 tabel domain, `coverage_registry`, `kode_rup` & `metadata_spse`, geometri 38 provinsi / 514 Kab/Kota / 7.285 Kecamatan / 83.762 Desa, view anti *double-counting* (`v_belanja_unik`), materialized summary (`mv_wilayah_ringkasan`, `mv_penyedia_ringkasan`) |
| **Queue & Cache** | Redis 7 + Laravel Horizon | Worker pipeline (`pipeline` queue, `retry_after=150s`), rate limiter per host & `api-read`, cache berversi (`CacheVersion`) |
| **Pencarian** | Meilisearch v1.11 | Pencarian terkelompok (`/api/v1/cari`) toleran salah ketik + fallback otomatis PostgreSQL `ILIKE`/`pg_trgm` |
| **Object Storage** | S3-compatible MinIO (`pgsty/silo` pinned digest) | 3 bucket privat: arsip HTML/CSV mentah (`jejakdana-archives`), dokumen/PDF (`jejakdana-docs`), foto laporan warga (`jejakdana-reports`) |
| **Reverse Proxy** | Caddy 2 | Proxy `/api/*`, static `/tiles/*.pmtiles` (HTTP `Range` + CORS + `hide .*`), security headers |
| **Shared Types** | TypeScript 5 (`@jejakdana/shared-types`) | Kontrak DTO strict (`zero any`) & paritas 1:1 terhadap 13 PHP Backed Enums ([`packages/shared-types`](packages/shared-types)) |
| **Frontend** | React 19 + TypeScript + Vite 8 + Tailwind v4 + MapLibre GL JS | Desain *Civic Split-Screen* 60:40 (`apps/web`), peta interaktif lazy-loaded 38 provinsi, panel RAB, Perubahan & Arsip, Laporan Warga, Surat PPID PDF, Tanggapan Resmi OPD, dan Keterbukaan & Ekspor ([`docs/design-tokens.css`](docs/design-tokens.css)) |

---

## Struktur Repositori

```text
jejakdana/
├── docker-compose.yml            # 8 service siap jalan (postgres, redis, meilisearch, minio, minio-init, api, horizon, caddy)
├── docker/
│   ├── api/                      # PHP 8.3-FPM Dockerfile + entrypoint
│   ├── caddy/                    # Caddyfile (API proxy, PMTiles Range, security headers)
│   └── postgres/                 # Init DB utama (jejakdana) & test (jejakdana_test) + PostGIS/pg_trgm/pgcrypto
├── apps/
│   └── api/                      # Backend Laravel 11 (Domain-driven modular monolith)
│       ├── app/Domain/           # Wilayah, Anggaran, Pengadaan, Penyedia, Search, Pipeline, Temuan, Audit, Shared
│       ├── app/Http/             # Controllers, FormRequests, Resources (API v1)
│       ├── app/Jobs/Pipeline/    # Horizon jobs: Discover → Fetch/Archive → Parse/Normalize
│       ├── app/Console/Commands/ # probe-lpse, import-csv, run-findings, export-sprint1-check, audit-verify, search-sync
│       ├── database/migrations/  # 27 tabel domain + v_belanja_unik + mv_wilayah_ringkasan + mv_penyedia_ringkasan + 12 indeks
│       ├── database/seeders/     # Wilayah (31 kec. Surabaya + Jatim), 10 sumber dana, hari libur 2025–2027, 3 LPSE
│       └── tests/                # 101 test (2567 assertions) mencakup keamanan, privasi, API v1, anti double-counting, dan temuan
├── packages/
│   └── shared-types/             # Kontrak TypeScript strict (@jejakdana/shared-types) + script parity 13 Enums
└── docs/
    ├── AI-AGENT-HANDOFF.md       # Panduan lengkap & hard invariants untuk AI coding agent / tim
    ├── DATA-SOURCES.md           # Hasil probe nyata LPSE Surabaya, Sidoarjo, dan Malang
    ├── design-tokens.css         # Token warna, tipografi, dan utilitas Tailwind v4 (WCAG AA terukur)
    └── superpowers/
        ├── specs/                # Rancangan lengkap backend & database
        └── plans/                # Rencana implementasi per sprint
```

---

## Cara Menjalankan (1 Perintah Docker)

Prasyarat: **Docker Desktop** (atau Docker Engine + Docker Compose v2). Host tidak perlu memasang PHP atau Composer lokal.

```bash
# 1. Siapkan env lokal backend
cp apps/api/.env.example apps/api/.env

# 2. Nyalakan seluruh 8 service
docker compose up -d --build

# 3. Generate APP_KEY, jalankan migrasi & seeder referensi
docker compose exec -T api php artisan key:generate
docker compose exec -T api php artisan migrate --force
docker compose exec -T api php artisan db:seed --force

# 4. Cek kesehatan seluruh layanan (PostgreSQL, PostGIS, Redis, Meilisearch, MinIO)
curl http://localhost:8000/api/v1/health
```

Respons sehat (`HTTP 200`):

```json
{
  "status": "ok",
  "services": {
    "postgres": true,
    "postgis": true,
    "redis": true,
    "meilisearch": true,
    "minio": true
  }
}
```

> Catatan: Port default Caddy adalah `127.0.0.1:8000` (dapat diubah lewat `CADDY_PORT` di `.env`).

---

## Perintah CLI Utama (Pipeline, Temuan & Audit)

```bash
# Uji akses portal LPSE & perbarui docs/DATA-SOURCES.md (patuh robots.txt, tanpa bypass)
docker compose exec -T api php artisan jejakdana:probe-lpse

# Impor data CSV pengadaan (arsip mentah ke MinIO → normalisasi PII → snapshot/diff → refresh MV)
docker compose exec -T api php artisan jejakdana:import-csv --source=lpse_surabaya --file=/path/to/file.csv

# Jalankan mesin temuan deterministik & refresh ringkasan wilayah
docker compose exec -T api php artisan jejakdana:run-findings

# Ekspor ringkasan paket + temuan ke CSV (terbatas aman di dalam storage/) & cek gerbang >= 40 paket
docker compose exec -T api php artisan jejakdana:export-sprint1-check --output=storage/app/sprint1_check.csv

# Sinkronisasi indeks pencarian Meilisearch (paket, penyedia, wilayah)
docker compose exec -T api php artisan jejakdana:search-sync

# Verifikasi keutuhan rantai hash audit_log (tamper-evident)
docker compose exec -T api php artisan jejakdana:audit-verify
```

---

## Endpoint REST API v1 Aktif

Seluruh endpoint di bawah `/api/v1/*` dilindungi rate limiter `api-read` (`120 req/menit` per IP) dan mengembalikan envelope `{ data, meta, provenance }` (kecuali `/health` dan `/geojson`):

| Endpoint | Fungsi |
|---|---|
| `GET /api/v1/health` | Status live PostgreSQL, PostGIS, Redis, Meilisearch, MinIO |
| `GET /api/v1/wilayah` | Anak wilayah + `has_data` + `pct_dokumen_lengkap` + 6 kelas choropleth |
| `GET /api/v1/wilayah/{kode_bps}` | Detail wilayah + *breadcrumbs* + ringkasan |
| `GET /api/v1/wilayah/{kode_bps}/geojson` | GeoJSON RFC 7946 per zoom (`nasional`/`provinsi`/`kabkota`) + `ETag` `304` |
| `GET /api/v1/wilayah/{kode_bps}/lapis-dana` | Agregasi 7 lapis dana (`v_belanja_unik`, transfer dipisah) |
| `GET /api/v1/paket` | Daftar proyek (filter wilayah rekursif + 5 filter pill URL) |
| `GET /api/v1/paket/{public_id}` | Detail berkas proyek (UUID-only, 4 nilai terpisah, `kode_rup`, `metadata_spse`, `tanggapan_resmi`, `null` bukan `Rp 0`) |
| `GET /api/v1/paket/{public_id}/dokumen` | Daftar dokumen + placeholder eksplisit `kontrak`/`rab` yang belum tersedia |
| `GET /api/v1/paket/{public_id}/anggaran` | Perbandingan item RAB terhadap harga acuan SHBJ daerah / e-Katalog |
| `GET /api/v1/paket/{public_id}/perubahan` | Timeline snapshot & diff perubahan data paket |
| `GET /api/v1/perubahan` | Feed global perubahan data pengadaan (filter `wilayah`, `field`, `tahun`) |
| `GET /api/v1/arsip/{snapshot_id}` | Arsip HTML/JSON mentah ber-header wajib `Content-Security-Policy: sandbox` |
| `GET/POST /api/v1/paket/{public_id}/laporan` | Daftar & kirim laporan warga (validasi magic bytes, dedupe SHA-256, watermark GD) |
| `POST/GET/PATCH /api/v1/ppid[/{token}/...]` | Generator Surat PPID & Keberatan (PDF via DomPDF) + kalkulator 10+7 hari kerja UU 14/2008 KIP |
| `POST /api/v1/tanggapan-resmi[/request-verify]` | Ruang klarifikasi resmi OPD terverifikasi domain `.go.id` |
| `POST/DELETE /api/v1/langganan[/{token}]` | Langganan notifikasi Web Push (push keys terenkripsi + `unsubscribe_token`) |
| `GET /api/v1/transparansi/batasan-data` | Laporan jujur batasan sumber data, kelengkapan HPS/kontrak/RAB, & status pipeline |
| `GET /api/v1/transparansi/papan-keterbukaan` | Papan keterbukaan 38 provinsi & statistik respons PPID |
| `GET /api/v1/ekspor/{kode_bps}/{tahun}.{csv\|json}` | Ekspor data terbuka per wilayah & tahun tanpa PII (dengan netralisasi formula CSV) |
| `GET /api/v1/wilayah/pins` | Pin peta hierarkis lintas level (Nasional, Provinsi, Kab/Kota, Kecamatan, Desa) |
| `GET /api/v1/cakupan-data` | Registri cakupan data nasional per wilayah (`coverage_registry`) |
| `GET /api/v1/anggaran` | Moda Anggaran non-proyek (`operasional`, `gaji`, `perjalanan`) |
| `GET /api/v1/penerima-manfaat` | Moda Penerima Manfaat Lapis 6–7 (`hibah`, `bansos`) |
| `GET /api/v1/penyedia/{public_id}` | Portofolio 3 tahun ter-deduplikasi (`mv_penyedia_ringkasan`, tanpa `npwp_hmac`) |
| `GET /api/v1/cari?q=...` | Pencarian terkelompok maks 8 hasil `{ proyek, penyedia, wilayah }` + fallback PostgreSQL |

---

## Pengujian

Seluruh suite berjalan terhadap PostgreSQL 16 + PostGIS 3.4 asli (`jejakdana_test`):

```bash
docker compose exec -T api php artisan test
```

Status saat ini: **101 passed (2567 assertions)** di PHPUnit + **`tsc --noEmit` 0 errors** + **13/13 PHP ↔ TS Enums parity**, mencakup:
- Kontrak skema 27 tabel PostGIS & 13 Backed Enums (`DatabaseSchemaContractTest`)
- Anti *double-counting* lintas rantai transfer APBN → Dana Desa → APBDes & anti *fan-out* `mv_wilayah_ringkasan` (`AntiDoubleCountingTest`)
- Verifikasi rantai hash `audit_log` & deteksi manipulasi baris (`AuditLogChainTest`)
- Guard SSRF IPv4/IPv6 (`::ffff:0:0/96`, NAT64, 6to4, multicast, redirect hop), `robots.txt` BOM + fail-closed `401`/`403`/WAF, rate limiter, circuit breaker (`SafeHttpClientSecurityTest`)
- Parser HTML LPSE, `RupiahParser` (`null` bukan `0`), `PiiSanitizer` (inisial PPK & HMAC NPWP fail-closed), dan persistensi idempoten dengan `snapshot` + `diff` (`NormalizerAndSnapshotTest`)
- Horizon pipeline jobs & `jejakdana:import-csv` dengan path-traversal guard dan redaksi NPWP 15/16 digit (`CsvImportPipelineTest`)
- 5 aturan temuan deterministik Sprint 1 & guard bahasa netral (`FindingsEngineSprint1Test`, `TemuanLanguageGuardTest`)
- Core Read API v1: Wilayah/GeoJSON/Lapis-Dana (`WilayahApiTest`), Paket/Dokumen (`PaketReadApiTest`), isolasi 3 moda (`AnggaranAndPenerimaManfaatApiTest`), Penyedia anti *fan-out* (`PenyediaApiTest`), Meilisearch + fallback PostgreSQL (`SearchApiTest`), serta invalidasi cache berversi (`CacheAndSharedTypesTest`)

```bash
# Verifikasi kontrak TypeScript & paritas 13 Enum PHP <-> TS
cd packages/shared-types
npm install
npm run typecheck
node scripts/verify-enum-parity.mjs
```

---

## Keamanan, Privasi & Kepatuhan

- **UU 27/2022 (Pelindungan Data Pribadi):** NPWP tidak pernah disimpan mentah (`npwp_hmac` dengan pepper server, fail-closed jika pepper kosong/default di produksi); nama pejabat PPK hanya disimpan sebagai inisial (`ppk_inisial`); redaksi NPWP 15 & 16 digit pada log error.
- **Anti Double-Counting:** Agregasi anggaran selalu membaca view `v_belanja_unik` per `level_pembelanjaan` dan memisahkan arus `is_transfer = TRUE`.
- **Etika Pengambilan Data:** Mematuhi `robots.txt`, rate limit sopan (`2–3 detik` ±40% jitter per host), circuit breaker (`3 gagal → istirahat 1 jam`), allowlist domain `.go.id` + SSRF guard, arsip mentah terlebih dahulu, tanpa login dan tanpa bypass CAPTCHA/WAF. Portal yang tidak dapat diakses otomatis dicatat terbuka di [`docs/DATA-SOURCES.md`](docs/DATA-SOURCES.md).
- **Tamper-Evident Audit:** Setiap pencatatan `audit_log` dirantai dengan SHA-256 dan dikunci `pg_advisory_xact_lock`.

---

## Peta Jalan (4 Sprint)

| Sprint | Cakupan | Status |
|---|---|---|
| **Sprint 1** (Hari 1–5) | Fondasi Docker & Laravel 11, 27 tabel PostGIS, anti *double-counting*, `audit_log` hash-chain, pipeline LPSE anti-SSRF + CSV fallback, 5 aturan temuan pertama | **Selesai** |
| **Sprint 2** (Hari 6–10) | Core Read API v1 (Wilayah & GeoJSON per zoom, 3 Moda terpisah, detail proyek 4 nilai + provenance per-field, Penyedia, Meilisearch `/cari`, Redis cache berversi, `packages/shared-types`) | **Selesai** |
| **Sprint 3** (Hari 11–15) | Pencocokan RAB vs SHBJ/e-Katalog, timeline perubahan + arsip HTML sandboxed, 10/10 aturan temuan deterministik, Laporan Warga ber-watermark, Generator PDF PPID (10+7 hari kerja UU KIP), Tanggapan Resmi OPD (`.go.id`), Transparansi & Ekspor CSV/JSON, serta integrasi UI Frontend `apps/web` + data nyata SPSE 38 provinsi | **Selesai** |
| **Sprint 4** (Hari 16–20) | Hardening, UI Tanggapan Resmi OPD, Web Push Langganan API, perbaikan zoom peta, Laravel Pint 100% repo-wide, dan sinkronisasi dokumentasi | **Selesai** |

---

## Dokumen Rujukan

- [Panduan Lengkap & Kontrak Teknis AI Agent (Team Handoff)](docs/AI-AGENT-HANDOFF.md)
- [Rancangan Backend & Database](docs/superpowers/specs/2026-12-02-backend-database-design.md)
- [Rencana Implementasi Sprint 1](docs/superpowers/plans/2026-12-02-sprint-1-backend-database-pipeline.md)
- [Rencana Implementasi Sprint 2](docs/superpowers/plans/2026-12-03-sprint-2-core-read-api-meilisearch.md)
- [Status Akses Sumber Data LPSE](docs/DATA-SOURCES.md)
- [Design Tokens Frontend (Tailwind v4)](docs/design-tokens.css)
