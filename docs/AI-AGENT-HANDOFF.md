# JEJAKDANA — Panduan Lengkap & Kontrak Teknis untuk AI Agent (Team Handoff)

> **Dokumen ini wajib dibaca oleh setiap AI coding agent sebelum menulis satu baris kode pun di repositori `jejakdana`.**
> Repositori GitHub: `https://github.com/falichits/jejakdana`
> Status saat ini: **Sprint 1 & Sprint 2 Selesai + Fondasi Nasional, RAB Matcher & Frontend Awal Aktif (`apps/web` terhubung ke `@jejakdana/shared-types`, `13/13` PHP ↔ TS Enum parity 1:1).**

---

## 0. Apa Itu JejakDana (Ringkas & Wajib Dipahami)

**JejakDana** adalah platform transparansi anggaran dan proyek publik berbasis lokasi (*Smart Governance & Public Service · SDG 16*).

Platform ini menghubungkan 5 hal yang selama ini terpisah:
**lokasi proyek → sumber dana → dokumen pengadaan → nilai & realisasi → hak warga untuk bertanya.**

### 3 Pembeda Utama Produk
1. **Menunjukkan ketidaksesuaian secara deterministik (bukan AI, bukan tuduhan):** perbandingan harga satuan RAB vs SHBJ daerah & e-Katalog, riwayat perubahan pagu/tenggat lewat *snapshot* & *diff* berarsip, serta deteksi tenggat terlampaui.
2. **Mendorong tindakan warga:** laporan kondisi lapangan ber-watermark server-side, generator surat permintaan informasi PPID (PDF) mengikuti UU 14/2008 KIP, penghitung tenggat hari kerja, serta ruang tanggapan resmi terverifikasi bagi OPD/PPID.
3. **Jujur terhadap batas data (*Data Provenance*):** setiap angka punya label sumber (`Resmi`, `Portal`, `Permohonan`, `Warga`, `Sistem`, `Belum tersedia`) dan tautan URL asli. Data kosong **wajib `null`** (ditampilkan `—`), tidak pernah disamarkan menjadi `Rp 0`.

---

## 1. Aturan Keras yang TIDAK BOLEH Dilanggar (Hard Invariants)

1. **Bahasa Netral (Zero Accusatory Words):** DILARANG KERAS memunculkan kata `korupsi`, `korup`, `fiktif`, `curang`, `mark-up`, `markup`, `mangkrak` di seluruh kode API, judul temuan, maupun UI frontend. Gunakan bahasa deskriptif-netral (contoh: `"Tenggat terlampaui 412 hari"`, `"23 dari 40 item RAB di atas standar harga daerah"`).
2. **Anti `Rp 0` Palsu:** Nilai keuangan yang belum tersedia (`pagu`, `hps`, `nilai_kontrak`, `realisasi_pembayaran`, `realisasi`) **wajib `null`** + `provenance.label = "belum_tersedia"` + `can_request_ppid = true` — **TIDAK PERNAH `0` atau `"0.00"`**.
3. **Empat Angka Terpisah:** Di detail proyek (`GET /api/v1/paket/{public_id}`), `pagu`, `hps`, `nilai_kontrak`, dan `realisasi_pembayaran` harus tetap terpisah (jangan digabung jadi satu angka "anggaran proyek").
4. **Pemisahan 3 Moda Keras:**
   - **Moda Proyek** (`paket`, peta + daftar) — hanya pengadaan fisik/barang.
   - **Moda Anggaran** (`kegiatan` jenis `operasional`, `gaji`, `perjalanan`) — tabel per OPD, jangan pernah dipaksa jadi titik di peta.
   - **Moda Penerima Manfaat** (`penerima_manfaat` + `kegiatan` jenis `hibah`, `bansos`) — Lapis 6–7 (RT/RW, bansos, hibah kelompok), jangan pernah diperlakukan sebagai proyek konstruksi.
5. **Anti Double-Counting:** Semua agregasi anggaran wajib membaca view `v_belanja_unik` per `level_pembelanjaan` dan memisahkan baris `is_transfer = TRUE`. Jangan pernah menjumlahkan lintas level.
6. **Privasi UU PDP (UU 27/2022):**
   - NPWP tidak pernah disimpan/dikirim mentah — hanya `npwp_hmac` di DB dan **tidak pernah** diekspos di API, Meilisearch, atau log error.
   - Nama pejabat PPK hanya disimpan sebagai inisial (`ppk_inisial`).
   - Wajib gunakan `PiiSanitizer::sanitizeErrorMessage()` sebelum menyimpan/mencatat pesan error pipeline.
7. **Zero-Template Frontend (Aturan Lomba):** DILARANG memakai theme/template/UI kit jadi (baik berbayar maupun gratis). Seluruh komponen UI di `apps/web` wajib ditulis manual menggunakan **Tailwind CSS v4** + `docs/design-tokens.css` + **Lucide** (impor per-ikon). Dilarang keras memakai logo/ikon instansi pemerintah.
8. **Zero `any` di TypeScript:** Semua kode TypeScript di `packages/shared-types` dan `apps/web` wajib `strict: true` tanpa `any`.
9. **Dilarang `Cache::flush()` / `Redis::flushdb()`:** Selalu gunakan `CacheVersion::bump('<namespace>')` agar antrean Laravel Horizon dan rate limiter `api-read` tidak ikut terhapus.
10. **Etika Pengambilan Data:** Hormati `robots.txt`, rate limit sopan, tanpa login, dan **dilarang bypass CAPTCHA/WAF**. Hasil probe LPSE sudah dicatat jujur di `docs/DATA-SOURCES.md` (`lpse_surabaya` & `lpse_sidoarjo` di balik Cloudflare TLS alert 552, `lpse_malang` NXDOMAIN → gunakan jalur `jejakdana:import-csv`).

---

## 2. Setup & Aturan Lingkungan Kerja

### 2.1 Prasyarat & Perintah Wajib
- Seluruh service backend berjalan di **Docker Compose** (8 container: `postgres`, `redis`, `meilisearch`, `minio`, `minio-init`, `api`, `horizon`, `caddy`).
- **Semua perintah PHP, Composer, Artisan, dan Pint wajib dijalankan di dalam container `api`:**
  ```bash
  docker compose exec -T api php artisan test
  docker compose exec -T api ./vendor/bin/pint --test
  docker compose exec -T api php artisan migrate --force
  docker compose exec -T api php artisan db:seed --force
  ```
- **Node/TypeScript** (`packages/shared-types` dan nanti `apps/web`) dijalankan di host:
  ```bash
  cd packages/shared-types
  npm install
  npm run typecheck
  node scripts/verify-enum-parity.mjs
  ```

### 2.2 Catatan Infrastruktur Penting
- **S3 / MinIO:** Docker Hub menghapus `minio/minio`, jadi `docker-compose.yml` memakai drop-in `pgsty/silo@sha256:c20d1123...` dengan 3 bucket privat: `jejakdana-archives`, `jejakdana-docs`, `jejakdana-reports`.
- **Caddy Reverse Proxy:** Berjalan di `http://127.0.0.1:8000` (port lokal dapat di-override via `CADDY_PORT` di `.env`, mis. `18000`), meneruskan `/api/*` ke `api:9000` dan melayani `/tiles/*.pmtiles` dengan HTTP `Range` (`206 Partial Content`), CORS, dan `hide .*`. `apps/api/bootstrap/app.php` sudah mengonfigurasi `trustProxies` (`TRUSTED_PROXIES`) agar rate limiter membaca IP klien asli di belakang Caddy.
- **Catatan Windows:** Jika perintah `docker` mengarah ke shim `C:\windows\system32\docker`, gunakan `docker.exe compose ...`.
- **Database:** PostgreSQL 16 + PostGIS 3.4 (`postgis`, `pg_trgm`, `pgcrypto`). Terdapat 2 database: `jejakdana` (runtime) dan `jejakdana_test` (otomatis untuk `php artisan test`). Materialized view `mv_wilayah_ringkasan` melakukan roll-up rekursif dari anak wilayah ke induknya; test fitur menggunakan `TestFixtureSeeder` agar cepat tanpa memuat ~91 ribu baris `NationalWilayahSeeder`.
- **Laravel Horizon:** Antrean `pipeline` memiliki `timeout = 120s` dan `redis.retry_after = 150s`. Setiap mengubah config queue/job di `apps/api`, jalankan `docker compose exec -T api php artisan horizon:terminate` agar worker memuat ulang.

---

## 3. Peta Repositori & Modul yang Sudah Ada

```text
jejakdana/
├── docker-compose.yml
├── README.md
├── docs/
│   ├── AI-AGENT-HANDOFF.md         # Dokumen ini
│   ├── DATA-SOURCES.md             # Hasil probe nyata LPSE Surabaya/Sidoarjo/Malang
│   ├── design-tokens.css           # Token warna, font, radius, utilitas Tailwind v4
│   └── superpowers/
│       ├── specs/2026-12-02-backend-database-design.md
│       └── plans/
│           ├── 2026-12-02-sprint-1-backend-database-pipeline.md
│           └── 2026-12-03-sprint-2-core-read-api-meilisearch.md
├── packages/
│   └── shared-types/               # Kontrak TypeScript strict (@jejakdana/shared-types)
│       ├── src/enums.ts            # 13 enums 1:1 dengan PHP Backed Enums
│       ├── src/api.ts              # Seluruh DTO & ApiEnvelope<T, M> (zero any)
│       ├── src/index.ts
│       └── scripts/verify-enum-parity.mjs
└── apps/
    └── api/                        # Laravel 11 (PHP 8.3) Modular Monolith
        ├── config/jejakdana.php    # Pepper, crawl allowlist, rate limit, Meilisearch prefix
        ├── routes/api.php          # Seluruh route /api/v1/*
        ├── app/Domain/
        │   ├── Shared/
        │   │   ├── Enums/          # 13 Backed Enums (source of truth)
        │   │   ├── Casts/          # PostgresTextArray
        │   │   ├── Traits/         # HasPublicId (UUID auto-gen)
        │   │   └── Support/        # ApiResponse, CacheVersion, DomainValueFormatter, PostgresCheckConstraint
        │   ├── Wilayah/            # Wilayah, Instansi, WilayahQueryService (CTE descendantIds)
        │   ├── Anggaran/           # SumberDana, Program, Kegiatan, PenerimaManfaat, BelanjaAggregationService, AnggaranQueryService
        │   ├── Pengadaan/          # Paket, Peserta, JadwalTahap, Kontrak, Pembayaran, Dokumen, PaketQueryService
        │   ├── Penyedia/           # Penyedia, PenyediaQueryService
        │   ├── Pipeline/           # SafeHttpClient, RobotsChecker, BotBlockDetector, HostRateLimiter, CircuitBreaker,
        │   │                       # ArchiveStorageService, RupiahParser, PiiSanitizer, LpseHtmlParser, PaketNormalizer, PaketPersistenceService
        │   ├── Search/             # MeilisearchIndexService, SearchService (fallback PostgreSQL pg_trgm/ILIKE)
        │   ├── Temuan/             # 5 Rules Sprint 1 + TemuanEngine (v1.0)
        │   └── Audit/              # AuditLog + AuditLogger (hash chain + pg_advisory_xact_lock)
        ├── app/Http/
        │   ├── Controllers/Api/V1/ # Health, Wilayah, Paket, Anggaran, PenerimaManfaat, Penyedia, Search
        │   ├── Requests/Api/V1/    # FormRequest validasi zero-trust (max page 100000, per_page 50, \z anchors)
        │   └── Resources/V1/       # PaketList, PaketDetail, Dokumen, AnggaranKegiatan, PenerimaManfaat, PenyediaDetail
        ├── app/Jobs/Pipeline/      # DiscoverSourceJob, FetchArchiveJob, ParseNormalizeJob
        ├── app/Console/Commands/   # probe-lpse, import-csv, run-findings, export-sprint1-check, audit-verify, search-sync
        └── database/
            ├── migrations/         # 27 tabel domain + v_belanja_unik + mv_wilayah_ringkasan + mv_penyedia_ringkasan + 12 indeks
            └── seeders/            # WilayahSeeder (36), SumberDanaSeeder (10), HariLiburSeeder (51), PipelineSourceSeeder (3)
```

---

## 4. Kontrak API v1 yang Sudah Aktif (`apps/api/routes/api.php`)

Seluruh endpoint di bawah grup `v1` dilindungi middleware `throttle:api-read` (120 req/menit per IP) dan mengembalikan envelope `ApiResponse`:
`{ "data": ..., "meta": ..., "provenance": { "label", "sumber_url", "diambil_pada", "metodologi_url" } }` (kecuali `/health` dan `/geojson`).

| Endpoint | Fungsi & Catatan Kontrak |
|---|---|
| `GET /api/v1/health` | Status live `postgres`, `postgis`, `redis`, `meilisearch`, `minio` (`200` / `503`). |
| `GET /api/v1/wilayah` | Anak wilayah (`?parent=00&tahun=2026&metric=total_pagu`) + `has_data` + `pct_dokumen_lengkap` (`null` jika `!has_data`) + `meta.choropleth_breaks` (6 kelas). |
| `GET /api/v1/wilayah/{kode_bps}` | Detail wilayah + `breadcrumbs` (`00` → `35` → `3578` → kecamatan) + `ringkasan`. |
| `GET /api/v1/wilayah/{kode_bps}/geojson` | GeoJSON RFC 7946 dengan `?zoom=nasional\|provinsi\|kabkota&tahun=2026`, `has_data` konsisten dengan `mv_wilayah_ringkasan` & `coverage_registry`, `ETag`, `Cache-Control`, dan `304 Not Modified`. |
| `GET /api/v1/wilayah/{kode_bps}/lapis-dana` | Agregasi 7 lapis dana dari `v_belanja_unik` (`belanja_per_lapis` terpisah dari `transfer_terpisah`). |
| `GET /api/v1/cakupan-data` & `/wilayah/{kode_bps}/cakupan-data` | Matriks cakupan 14 jenis data per wilayah (`belum_diproses` eksplisit, tidak pernah memalsukan persentase). |
| `GET /api/v1/paket` | Daftar proyek dengan filter rekursif `?wilayah=3578`, 5 filter pill (`tahun`, `dana`, `jenis`, `status`, `tingkat_temuan`), `metode`, `min_pagu`, `sort`, `page`, `per_page`. |
| `GET /api/v1/paket/{public_id}` | UUID-only (`404` jika non-UUID). 4 blok keuangan terpisah (`pagu`, `hps`, `nilai_kontrak`, `realisasi_pembayaran`), `sisa_kontrak`, `progres_fisik_pct`, `ppk_inisial`, `penyedia_pemenang` (tanpa `npwp_hmac`). |
| `GET /api/v1/paket/{public_id}/dokumen` | Daftar dokumen + placeholder virtual eksplisit untuk `kontrak` dan `rab` jika belum tersedia (`can_request_ppid: true`). |
| `GET /api/v1/paket/{public_id}/anggaran` | UUID-only (`404` jika non-UUID), **read-only** membaca hasil `rab_perbandingan` (SHBJ/e-Katalog). Jalankan `php artisan jejakdana:match-rab` untuk memperbarui hasil pencocokan. |
| `GET /api/v1/anggaran` | Khusus Moda Anggaran (`operasional`, `gaji`, `perjalanan`; menolak `proyek` dengan `422`). |
| `GET /api/v1/penerima-manfaat` | Khusus Moda Penerima Manfaat (`hibah`, `bansos`), mendukung filter `wilayah` rekursif, `tahun`, `jenis_penerima`, `periode`. |
| `GET /api/v1/penyedia/{public_id}` | UUID-only (`404` jika non-UUID). Portofolio 3 tahun ter-deduplikasi dari `mv_penyedia_ringkasan` + daftar paket + `tanggapan_resmi` terverifikasi. |
| `GET /api/v1/cari?q=...` | Pencarian terkelompok maks 8 hasil `{ proyek, penyedia, wilayah }` via Meilisearch dengan fallback otomatis ke PostgreSQL `ILIKE`/`pg_trgm`. |

### Utilitas Shared yang Wajib Dipakai Ulang (Jangan Duplikasi)
- `App\Domain\Shared\Support\ApiResponse` — pembungkus JSON envelope (`success`, `error`, `normalizeProvenance`). Mendukung parameter `$encodingOptions` (mis. `JSON_PRESERVE_ZERO_FRACTION`).
- `App\Domain\Shared\Support\DomainValueFormatter` — `isValidUuid()`, `formatDecimal()`, `formatWilayah()`.
- `App\Domain\Shared\Support\CacheVersion` — `key(namespace, suffix)` dan `bump(namespace)`.
- `App\Domain\Wilayah\Services\WilayahQueryService::descendantIds(string $kodeBps): array` — CTE rekursif wilayah.
- `App\Domain\Pipeline\Services\PiiSanitizer` — `toInitials()`, `hmacNpwp()`, `sanitizeErrorMessage()`.
- `App\Domain\Audit\Services\AuditLogger::record(...)` — wajib dipanggil pada setiap perubahan data, moderasi, impor, dan verifikasi tanggapan.

---

## 5. Pekerjaan Berikutnya (Panduan Kerja Paralel)

Setelah PR #2 (`feat/sprint-2-core-read-api-meilisearch` → `main`) di-merge, pekerjaan dapat dijalankan paralel di dua jalur:

### Jalur A — Backend Sprint 3 (Fitur Pembeda) & Sprint 4 (Hardening & Demo)
Referensi detail kontrak ada di `docs/superpowers/specs/2026-12-02-backend-database-design.md` (§3, §4, §5).
1. **Perbandingan Harga RAB vs SHBJ/e-Katalog:**
   - Import seed SHBJ Surabaya + 1–2 paket contoh dengan `rab_item` lengkap.
   - Bangun `RabMatcherService` (`kode_eksak` + `pg_trgm` pada `harga_acuan.uraian_normalized`) → isi `rab_perbandingan` → endpoint `GET /api/v1/paket/{public_id}/anggaran`.
2. **Timeline Perubahan & Arsip HTML Sandboxed:**
   - Endpoint `GET /api/v1/paket/{public_id}/perubahan` (riwayat `snapshot` + `diff` terstruktur + delta) & `GET /api/v1/perubahan` (feed perubahan untuk jurnalis).
   - Endpoint `GET /api/v1/arsip/{snapshot_id}`: menyajikan arsip HTML dari MinIO dengan header wajib `Content-Security-Policy: sandbox` (anti-XSS).
3. **5 Aturan Temuan Lanjutan (Melengkapi 10 Aturan):**
   - `HargaDiAtasAcuanRule`, `AddendumPerpanjanganRule`, `PaguNaikPascaPengumumanRule`, `BelanjaTanpaPaketRule`, `PenyediaBaruMenangBesarRule` (semua implement `TemuanRuleInterface` & harus lolos `TemuanLanguageGuardTest`).
4. **Laporan Warga (Terstruktur + Watermark Server-Side):**
   - `GET` & `POST /api/v1/paket/{public_id}/laporan`.
   - Validasi magic bytes (`image/jpeg`, `image/png`, `image/webp`, maks 5 MB), simpan asli ke `minio_reports` + SHA-256 dedupe, bakar watermark (`tanggal + jam WIB server + lat,lng + ID`) via GD, rate limit (`5/hari/perangkat`, `2/proyek/minggu`), label wajib `"Laporan warga — belum diverifikasi"`.
5. **PPID PDF, Kalkulator Hari Kerja & Web Push:**
   - `POST /api/v1/ppid`, `GET /api/v1/ppid/{token}`, `PATCH /api/v1/ppid/{token}/kirim`, `GET /pdf` & `/keberatan-pdf` (`barryvdh/laravel-dompdf`), `POST /jawaban`.
   - Hitung hari kerja menggunakan tabel `hari_libur` (UU 14/2008 KIP), simpan `token_hash` (SHA-256, bandingkan dengan `hash_equals()`), jadwalkan pengingat Web Push H+5/10/17/48 via `minishlink/web-push` (maks 2 notif/minggu, dedupe `payload_hash`).
6. **Tanggapan Resmi OPD & Transparansi:**
   - `POST /api/v1/tanggapan-resmi/request-verify` & `POST /api/v1/tanggapan-resmi` (exact domain match ke `instansi.domain_email`, validasi email ketat).
   - `GET /api/v1/transparansi/batasan-data`, `GET /api/v1/transparansi/papan-keterbukaan`, `GET /api/v1/ekspor/{kode_bps}/{tahun}.{csv|json}` (streaming + formula neutralization).
7. **Sprint 4:** Audit keamanan VibeSec, `EXPLAIN ANALYZE` tuning (`p95 < 150ms`), dataset demo ≥ 40 paket Surabaya nyata via `jejakdana:import-csv` + cache offline, dan uji coba demo 5 menit.

### Jalur B — Frontend `apps/web` (React 19 + TypeScript + Vite + Tailwind v4 + MapLibre)
1. **Status Saat Ini:** `apps/web` sudah terinisialisasi (React 19 + TS strict + Vite 8 + MapLibre lazy chunk + terhubung ke `@jejakdana/shared-types`), menampilkan peta split-screen dengan pola *hatch* untuk wilayah tanpa data, pencarian `/api/v1/cari`, 5 filter pill tersinkron URL, dan berkas detail `/api/v1/paket/{public_id}` + `/anggaran`. Pekerjaan lanjutan: multi-halaman React Router (Moda Anggaran, Moda Penerima Manfaat, Profil Penyedia, Batasan Data, Metodologi) serta self-host font `woff2` & tile `PMTiles`.
2. **Desain Mengikat (*Civic Split-Screen*):**
   - Salin token dari `docs/design-tokens.css` (jangan ubah palet/font: Plus Jakarta Sans, Inter, IBM Plex Mono + `tabular-nums`, self-host). Gunakan `--color-ink-3` (`#57534E`, kontras 6,99:1) untuk teks label kecil di atas `#F4F5F7` (bukan `--color-ink-2`).
   - Desktop `≥1280px`: rasio **60:40** (peta gelap `#14161A` di kiri, berkas konten terang `#F4F5F7` di kanan). Ponsel `<768px`: peta **tidak** dimuat default (lazy via tombol "Lihat peta").
   - `#FACC15` **dilarang** sebagai teks di atas latar terang (hanya untuk isi tombol dengan `--accent-ink` `#181A1C`, atau pakai `--accent-text` `#B45309`).
   - Wilayah dengan `has_data === false` wajib dirender pola *hatch* diagonal `#2C3037` di peta, bukan warna kelas terendah.
   - Setiap angka menampilkan glif + label provenance langsung terlihat (`✓ Resmi`, `○ Portal`, `◇ Permohonan`, `● Warga`, `Σ Sistem`, `— Belum ada`), bukan di tooltip tersembunyi.
   - 5 filter pill tersinkron di URL (`?tahun=&dana=&jenis=&status=&tingkat_temuan=`), pencarian debounced 250ms (min 2 char) menampilkan maks 8 item terkelompok.

---

## 6. Checklist Wajib Sebelum Push / PR

- [ ] Seluruh test PHPUnit lulus: `docker compose exec -T api php artisan test` (0 gagal).
- [ ] Code style PHP bersih: `docker compose exec -T api ./vendor/bin/pint --test` pada semua file baru/ubah.
- [ ] Jika menambah/mengubah Enum PHP atau kontrak API, perbarui `packages/shared-types/` lalu verifikasi:
  - `cd packages/shared-types && npm run typecheck` (`0` error, zero `any`)
  - `node packages/shared-types/scripts/verify-enum-parity.mjs` (`13/13` atau N/N cocok 1:1)
- [ ] Audit log tetap utuh: `docker compose exec -T api php artisan jejakdana:audit-verify` exit `0`.
- [ ] Tidak ada `.env`, secret, NPWP mentah, nama penuh PPK, kata terlarang, atau file template pihak ketiga yang ter-commit.
