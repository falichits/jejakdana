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
| **Database** | PostgreSQL 16 + PostGIS 3.4 | 27 tabel domain, geometri wilayah/proyek, view anti *double-counting* (`v_belanja_unik`), materialized summary (`mv_wilayah_ringkasan`) |
| **Queue & Cache** | Redis 7 + Laravel Horizon | Worker pipeline (`pipeline` queue, `retry_after=150s`), rate limiter per host, cache agregat wilayah |
| **Pencarian** | Meilisearch v1.11 | Pencarian paket, penyedia, dan wilayah yang toleran salah ketik |
| **Object Storage** | S3-compatible MinIO (`pgsty/silo` pinned digest) | 3 bucket privat: arsip HTML/CSV mentah (`jejakdana-archives`), dokumen/PDF (`jejakdana-docs`), foto laporan warga (`jejakdana-reports`) |
| **Reverse Proxy** | Caddy 2 | Proxy `/api/*`, static `/tiles/*.pmtiles` (HTTP `Range` + CORS + `hide .*`), security headers |
| **Frontend (Sprint 2–3)** | React 19 + TypeScript + Vite + Tailwind v4 + MapLibre GL JS | Desain *Civic Split-Screen* 60:40, ditulis manual tanpa template pihak ketiga ([`docs/design-tokens.css`](docs/design-tokens.css)) |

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
│       ├── app/Domain/           # Wilayah, Anggaran, Pengadaan, Penyedia, Pipeline, Temuan, Audit, Shared
│       ├── app/Jobs/Pipeline/    # Horizon jobs: Discover → Fetch/Archive → Parse/Normalize
│       ├── app/Console/Commands/ # probe-lpse, import-csv, run-findings, export-sprint1-check, audit-verify
│       ├── database/migrations/  # 27 tabel domain + v_belanja_unik + mv_wilayah_ringkasan + 12 indeks
│       ├── database/seeders/     # Wilayah (31 kec. Surabaya + Jatim), 10 sumber dana, hari libur 2025–2027, 3 LPSE
│       └── tests/                # 65 test (730 assertions) mencakup keamanan, privasi, anti double-counting, dan temuan
└── docs/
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

# Verifikasi keutuhan rantai hash audit_log (tamper-evident)
docker compose exec -T api php artisan jejakdana:audit-verify
```

---

## Pengujian

Seluruh suite berjalan terhadap PostgreSQL 16 + PostGIS 3.4 asli (`jejakdana_test`):

```bash
docker compose exec -T api php artisan test
```

Status saat ini: **65 passed (730 assertions)** mencakup:
- Kontrak skema 27 tabel PostGIS & 13 Backed Enums (`DatabaseSchemaContractTest`)
- Anti *double-counting* lintas rantai transfer APBN → Dana Desa → APBDes & anti *fan-out* `mv_wilayah_ringkasan` (`AntiDoubleCountingTest`)
- Verifikasi rantai hash `audit_log` & deteksi manipulasi baris (`AuditLogChainTest`)
- Guard SSRF IPv4/IPv6 (`::ffff:0:0/96`, NAT64, 6to4, multicast, redirect hop), `robots.txt` BOM + fail-closed `401`/`403`/WAF, rate limiter, circuit breaker (`SafeHttpClientSecurityTest`)
- Parser HTML LPSE, `RupiahParser` (`null` bukan `0`), `PiiSanitizer` (inisial PPK & HMAC NPWP fail-closed), dan persistensi idempoten dengan `snapshot` + `diff` (`NormalizerAndSnapshotTest`)
- Horizon pipeline jobs & `jejakdana:import-csv` dengan path-traversal guard dan redaksi NPWP 15/16 digit (`CsvImportPipelineTest`)
- 5 aturan temuan deterministik Sprint 1 & guard bahasa netral (`FindingsEngineSprint1Test`, `TemuanLanguageGuardTest`)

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
| **Sprint 2** (Hari 6–10) | Core Read API v1 (Wilayah & GeoJSON per zoom, 3 Moda terpisah, detail proyek 4 nilai + provenance per-field, Penyedia, Meilisearch `/cari`, Redis cache, `packages/shared-types`) | Berikutnya |
| **Sprint 3** (Hari 11–15) | Pencocokan RAB vs SHBJ/e-Katalog, timeline perubahan + arsip HTML sandboxed, 5 aturan temuan lanjutan, Laporan Warga ber-watermark, Generator PDF PPID + Web Push, Tanggapan Resmi OPD, endpoint Transparansi | Terencana |
| **Sprint 4** (Hari 16–20) | Hardening keamanan, optimasi query (`EXPLAIN ANALYZE`), penguncian dataset demo + cache offline, gladi resik demo 5 menit | Terencana |

---

## Dokumen Rujukan

- [Rancangan Backend & Database](docs/superpowers/specs/2026-12-02-backend-database-design.md)
- [Rencana Implementasi Sprint 1](docs/superpowers/plans/2026-12-02-sprint-1-backend-database-pipeline.md)
- [Status Akses Sumber Data LPSE](docs/DATA-SOURCES.md)
- [Design Tokens Frontend (Tailwind v4)](docs/design-tokens.css)
