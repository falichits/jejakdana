# JejakDana

**Platform Transparansi Anggaran & Proyek Publik Berbasis Lokasi**  
*Smart Governance & Public Service · SDG 16 (Peace, Justice and Strong Institutions)*

> *"Kami tidak hanya memetakan proyek pemerintah. Kami menelusuri tujuh lapis uang yang masuk ke satu kecamatan, dan menunjukkan lapis mana yang tidak bisa dilihat warga."*

JejakDana menghubungkan lima hal yang selama ini terpisah di portal pengadaan dan anggaran publik: **lokasi proyek → sumber dana → dokumen pengadaan → nilai & realisasi → hak warga untuk bertanya.**

---

## Fitur & Pembeda Utama

1. **Peta Interaktif 3D Berbasis Hierarki Zoom (Seluruh Indonesia):**
   - Tampilan awal peta layar penuh (*full-screen*) bergaya terang dengan dukungan **Mode 3D** (*pitch/tilt* & bangunan 3D) berbasis **MapLibre GL JS** dan **OpenFreeMap** (100% open-source & gratis) yang dikunci pada wilayah Indonesia.
   - Transisi wilayah otomatis hanya dengan *zoom in / zoom out*: **Pulau / Kawasan Besar** (overlay ungu utuh) → **Provinsi** (termasuk DI Yogyakarta terpisah dari Jawa Tengah) → **Kota/Kabupaten** (batas biru resmi 514 Kab/Kota) → **Kecamatan** → **Sub-Data / Desa** (hanya tampil bila data nyata tersedia).
   - Klik wilayah atau label langsung membuka panel informasi (*slide-in sidebar*) berisi ringkasan anggaran, proyek per sektor lengkap dengan thumbnail, serta tautan panorama jalan gratis (**Mapillary 360°** & **Google Street View**).
2. **Analisis Ketidaksesuaian Objektif (Deterministik, Tanpa Tuduhan):**
   - Perbandingan harga satuan RAB terhadap **Standar Harga Daerah (SHBJ)** & e-Katalog.
   - 10 aturan deteksi deterministik otomatis, riwayat perubahan pagu/tenggat lewat *snapshot* & *diff* berarsip (`Content-Security-Policy: sandbox`), serta pelacakan tenggat proyek — seluruhnya disajikan dengan bahasa deskriptif-netral.
3. **Mendorong Partisipasi Warga Secara Terstruktur:**
   - **Laporan Warga** ber-watermark server-side dengan validasi berkas & deduplikasi SHA-256.
   - **Generator Surat Permintaan Informasi PPID (PDF)** sesuai UU 14/2008 KIP lengkap dengan kalkulator 10+7 hari kerja dan draf surat keberatan.
   - **Ruang Tanggapan Resmi OPD** terverifikasi domain `.go.id` serta ekspor data terbuka (`.csv` / `.json`).
4. **Kejujuran Data (*Data Provenance*) & Anti Double-Counting:**
   - Setiap angka menyertakan label sumber (`Resmi`, `Portal`, `Permohonan`, `Warga`, `Sistem`, `Belum tersedia`) beserta tautan ke sumber asli.
   - Data yang belum dipublikasikan ditampilkan apa adanya (`—`, bukan `Rp 0` palsu), dan arus transfer antar tingkat pemerintahan dipisahkan lewat view `v_belanja_unik` agar tidak dihitung ganda.

---

## Arsitektur & Stack Teknologi

| Lapisan | Teknologi | Peran |
|---|---|---|
| **Frontend** | React 19, TypeScript, Vite 8, Tailwind CSS v4, MapLibre GL JS | Peta 3D full-screen berbasis OpenFreeMap, hierarki zoom 5 tingkat, panel *slide-in* (Proyek, RAB, Dokumen, Penyedia, Perubahan & Arsip, Laporan Warga, Surat PPID PDF, Tanggapan OPD, Keterbukaan & Ekspor) |
| **Backend API** | Laravel 11 (PHP 8.3-FPM) | Arsitektur *modular monolith* per domain, validasi ketat, generator PDF PPID (DomPDF), mesin temuan deterministik, REST API v1 |
| **Database** | PostgreSQL 16 + PostGIS 3.4 (Docker / Supabase) | 27 tabel domain, geometri & titik koordinat resmi 38 Provinsi, 514 Kab/Kota, 7.284 Kecamatan, dan 83.762 Desa/Kelurahan, view anti *double-counting* (`v_belanja_unik`), serta materialized view (`mv_wilayah_ringkasan`, `mv_penyedia_ringkasan`) |
| **Queue & Cache** | Redis 7 + Laravel Horizon | Worker pipeline data, rate limiter, serta cache berversi (`CacheVersion`) |
| **Pencarian** | Meilisearch v1.11 | Pencarian terkelompok (`/api/v1/cari`) toleran salah ketik + fallback otomatis PostgreSQL `ILIKE`/`pg_trgm` |
| **Object Storage** | MinIO (S3-compatible) | Bucket privat untuk arsip mentah (`jejakdana-archives`), dokumen/PDF (`jejakdana-docs`), dan foto laporan warga (`jejakdana-reports`) |
| **Reverse Proxy** | Caddy 2 | Proxy `/api/*`, *security headers*, dan penyajian aset statis |
| **Shared Types** | TypeScript 5 (`@jejakdana/shared-types`) | Kontrak DTO strict (*zero `any`*) dengan paritas 1:1 terhadap 13 PHP Backed Enums |

---

## Struktur Repositori

```text
jejakdana/
├── docker-compose.yml            # Layanan backend terintegrasi (postgres, redis, meilisearch, minio, api, horizon, caddy)
├── docker/                       # Konfigurasi container PHP-FPM, Caddy, dan init PostgreSQL/PostGIS
├── apps/
│   ├── api/                      # Backend Laravel 11 (modular per domain)
│   │   ├── app/Domain/           # Wilayah, Anggaran, Pengadaan, Penyedia, Search, Pipeline, Temuan, Audit, Shared
│   │   ├── app/Http/             # Controllers, FormRequests, Resources (API v1)
│   │   ├── app/Console/Commands/ # Pipeline impor data, sinkronisasi koordinat, pemadanan RAB, mesin temuan & audit
│   │   ├── database/             # Migrasi 27 tabel PostGIS, seeder referensi, dan dataset wilayah & anggaran
│   │   └── tests/                # Suite pengujian fitur & unit (keamanan, privasi, API v1, anti double-counting, temuan)
│   └── web/                      # Frontend React 19 + TypeScript + Vite 8 + MapLibre GL JS 3D
│       ├── public/geo/           # Poligon batas resmi 514 Kabupaten/Kota se-Indonesia
│       └── src/                  # Komponen peta 3D, sidebar data, panel RAB/PPID/laporan warga, dan klien API
├── packages/
│   └── shared-types/             # Kontrak TypeScript strict (@jejakdana/shared-types) + verifikasi paritas Enum
└── docs/
    ├── DATA-SOURCES.md           # Catatan keterbukaan & status akses sumber data publik
    └── design-tokens.css         # Token warna, tipografi (Montserrat, Inter, Poppins), dan utilitas aksesibilitas
```

---

## Cara Menjalankan Aplikasi

### Prasyarat
- **Docker Desktop** (atau Docker Engine + Docker Compose v2)
- **Node.js 20+** dan **npm** (untuk menjalankan frontend `apps/web`)

### 1. Jalankan Backend API (Docker)

```bash
# Salin konfigurasi environment backend
cp apps/api/.env.example apps/api/.env

# Nyalakan seluruh layanan backend (API tersedia di http://127.0.0.1:8000)
docker compose up -d --build

# Generate APP_KEY, jalankan migrasi & seeder referensi
docker compose exec -T api php artisan key:generate
docker compose exec -T api php artisan migrate --force
docker compose exec -T api php artisan db:seed --force

# Sinkronkan titik koordinat administratif resmi se-Indonesia
docker compose exec -T api php artisan jejakdana:sync-wilayah-centroids

# Periksa kesehatan seluruh layanan
curl http://127.0.0.1:8000/api/v1/health
```

### 2. Jalankan Frontend Web

```bash
npm --prefix apps/web install
VITE_API_PROXY_TARGET=http://127.0.0.1:8000 npm --prefix apps/web run dev
```

*(Pada Windows PowerShell: `$env:VITE_API_PROXY_TARGET = 'http://127.0.0.1:8000'; npm --prefix apps/web run dev`)*

Buka **`http://127.0.0.1:5173`** di browser.

---

## Ringkasan Endpoint REST API v1

Seluruh endpoint di bawah `/api/v1/*` dilindungi rate limiter dan mengembalikan format terstandar `{ data, meta, provenance }` (kecuali `/health` dan `/geojson`):

| Endpoint | Fungsi |
|---|---|
| `GET /api/v1/health` | Status layanan PostgreSQL, PostGIS, Redis, Meilisearch, dan MinIO |
| `GET /api/v1/wilayah/pins` | Pin peta berbasis level zoom (`provinsi`, `kabupaten`, `kecamatan`, `desa`) & filter spasial `bbox` |
| `GET /api/v1/wilayah` | Daftar anak wilayah, status cakupan data (`has_data`), & kelas choropleth |
| `GET /api/v1/wilayah/{kode_bps}` | Detail wilayah, *breadcrumbs* hierarki, dan ringkasan agregasi |
| `GET /api/v1/wilayah/{kode_bps}/geojson` | GeoJSON batas wilayah RFC 7946 dengan cache `ETag` |
| `GET /api/v1/wilayah/{kode_bps}/lapis-dana` | Agregasi 7 lapis dana (`v_belanja_unik`, arus transfer terpisah) |
| `GET /api/v1/paket` | Daftar proyek pengadaan (mendukung filter wilayah tunggal, kawasan pulau `wilayah_list`, sumber dana, jenis, metode, & temuan) |
| `GET /api/v1/paket/{public_id}` | Dossier proyek (UUID-only, 4 nilai anggaran terpisah, `kode_rup`, `metadata_spse`, dan tanggapan OPD) |
| `GET /api/v1/paket/{public_id}/anggaran` | Perbandingan rincian item RAB terhadap standar harga SHBJ / e-Katalog |
| `GET /api/v1/paket/{public_id}/dokumen` | Daftar dokumen terbuka & penanda dokumen yang dapat dimohonkan via PPID |
| `GET /api/v1/paket/{public_id}/perubahan` | Timeline *snapshot* & *diff* perubahan data paket |
| `GET /api/v1/arsip/{snapshot_id}` | Arsip bukti mentah terisolasi (`Content-Security-Policy: sandbox`) |
| `GET/POST /api/v1/paket/{public_id}/laporan` | Daftar & kirim laporan warga ber-watermark server-side |
| `POST/GET/PATCH /api/v1/ppid[/{token}/...]` | Generator surat PPID & keberatan (PDF) + kalkulator tenggat hari kerja UU KIP |
| `POST /api/v1/tanggapan-resmi[/request-verify]` | Klarifikasi resmi OPD terverifikasi domain `.go.id` |
| `GET /api/v1/anggaran` & `/api/v1/penerima-manfaat` | Data belanja operasional non-proyek serta penyaluran tingkat desa & RT/RW |
| `GET /api/v1/penyedia/{public_id}` | Portofolio penyedia ter-deduplikasi tanpa mengekspos NPWP |
| `GET /api/v1/cari?q=...` | Pencarian terkelompok `{ wilayah, proyek, penyedia }` |
| `GET /api/v1/transparansi/batasan-data` & `/papan-keterbukaan` | Laporan keterbukaan 38 provinsi & keterbatasan sumber data secara transparan |
| `GET /api/v1/ekspor/{kode_bps}/{tahun}.{csv\|json}` | Ekspor data terbuka per wilayah tanpa PII (dengan netralisasi formula CSV) |

---

## Pengujian & Verifikasi

```bash
# Backend PHPUnit (terhadap PostgreSQL 16 + PostGIS 3.4)
docker compose exec -T api php artisan test

# Frontend lint, typecheck, production build & unit test
npm --prefix apps/web run lint
npm --prefix apps/web run build
npm --prefix apps/web exec vitest run

# Verifikasi paritas kontrak TypeScript <-> PHP Enums
npm --prefix packages/shared-types run typecheck
node packages/shared-types/scripts/verify-enum-parity.mjs
```

---

## Keamanan, Privasi & Etika Data

- **Kepatuhan UU 27/2022 (Pelindungan Data Pribadi):** NPWP tidak pernah disimpan atau ditampilkan mentah (`npwp_hmac` ber-pepper server); nama pejabat PPK hanya disimpan sebagai inisial (`ppk_inisial`); log error menyensor pola NPWP otomatis.
- **Keamanan Akses & Jaringan:** Proteksi SSRF IPv4/IPv6, validasi *magic bytes* unggahan foto warga, *sandboxed CSP* untuk arsip HTML, netralisasi injeksi formula pada ekspor CSV, serta rantai hash SHA-256 *tamper-evident* pada `audit_log`.
- **Etika Pengambilan Data Publik:** Mematuhi `robots.txt`, menerapkan *rate limit* sopan dengan *circuit breaker*, hanya mengakses halaman publik tanpa *bypass* CAPTCHA/WAF, serta mencatat keterbatasan sumber data secara terbuka di [`docs/DATA-SOURCES.md`](docs/DATA-SOURCES.md).

---

## Lisensi & Atribusi Data Terbuka

- Peta dasar vektor 3D menggunakan **OpenFreeMap** & **OpenStreetMap** (ODbL).
- Data batas & titik koordinat administratif wilayah merujuk pada referensi kode BPS/Kemendagri dan [`cahyadsn/wilayah_boundaries`](https://github.com/cahyadsn/wilayah_boundaries) (MIT License).
