# JejakDana — Status Gabungan Terbaru & Panduan Tim

> **Basis `origin/main`:** `953ada9` (PR #1–#8 tergabung penuh) + restorasi `dana_desa_kab_2026` Aceh  
> **Repositori:** `https://github.com/falichits/jejakdana`  
> **Database bersama:** **Supabase PostgreSQL 16 + PostGIS 3.4**

---

## 1. Seluruh Pekerjaan yang Sudah Tergabung

| Area | Kontributor | Status Saat Ini |
|---|---|---|
| **Sprint 1 & 2** | `falichits` | Fondasi Docker/Laravel 11, 27 tabel PostGIS, `v_belanja_unik`, `audit_log` hash-chain, pipeline LPSE, Core Read API `/api/v1/*`, Meilisearch `/cari`, `packages/shared-types` (`13/13` enum parity). |
| **Fondasi Wilayah Nasional & Frontend + Supabase** | `ariefihsann` | Direktori BPS se-Indonesia, React 19 + Vite 8 + MapLibre split-screen, migrasi ke Supabase, dataset nasional 38 provinsi TA 2026, `RabMatcherService` + `jejakdana:match-rab`, dan roll-up `mv_wilayah_ringkasan`. |
| **Cakupan Penuh Aceh (`11`) & Detail RAB** | `ariefihsann` | **6.814 wilayah Aceh (1 Provinsi, 23 Kab/Kota, 290 Kecamatan, 6.500 Gampong)** + konservasi Dana Desa resmi DJPK `dana_desa_kab_2026` (selisih `Rp 0,00`), tampilan rincian biaya RAB inline, filter `Semua` · `Tender` · `Non-Tender`, pin peta hierarkis, dan batch importer `jejakdana:populate-province-full`. |
| **Dossier SPSE 38 Provinsi & Papua (`91`)** | `falichits`, `Marvella-blip` | 38 file JSON provinsi (`11_*.json`–`96_*.json`), script `fetch_national_spse_2026.mjs`, kolom `kode_rup` & `metadata_spse` pada `paket`, serta dataset multi-lapis Papua (`91`). |
| **Sprint 3 & Sprint 4 Lengkap** | `falichits` | **10/10 aturan temuan**, Timeline Perubahan & Arsip HTML Sandboxed, Laporan Warga ber-watermark GD, Generator PDF PPID (UU 14/2008 KIP), Tanggapan Resmi OPD, Transparansi & Ekspor CSV/JSON, Web Push Langganan API (`/api/v1/langganan`), integrasi UI `Sprint3Panels.tsx`, Pint cleanup, dan sinkronisasi `README.md`. |

---

## 2. Langkah Menjalankan Lokal (Terkoneksi ke Supabase Bersama)

```bash
git pull origin main
composer install --working-dir=apps/api
npm --prefix apps/web install
```

1. Salin `apps/api/.env.supabase.example` (atau `.env.example`) → `apps/api/.env`, isi kredensial Supabase bersama secara privat.
2. Untuk run PHP lokal tanpa Redis/Docker, set sementara di `apps/api/.env`:
   ```env
   CACHE_STORE=file
   SESSION_DRIVER=file
   QUEUE_CONNECTION=sync
   ```
3. Jalankan backend API (port `18000`) & frontend Vite (port `5173`):
   ```bash
   php -d extension=pdo_pgsql -d extension=pgsql -S 127.0.0.1:18000 -t apps/api/public
   npm --prefix apps/web run dev
   ```

---

## 3. Fokus Tersisa: Pemerataan Data Penuh ke Supabase untuk 37 Provinsi Lainnya

Secara kode & fitur aplikasi (Sprint 1–4), sistem sudah selesai. Di **Supabase**, data skema & migrasi sudah sinkron dengan `7.272` paket dan `977` temuan, namun cakupan penuh hingga seluruh Kecamatan & Desa baru selesai di **Aceh (`11`)** (**38/38 Provinsi, 73/514 Kab/Kota, 293/7.285 Kecamatan, 6.501/83.762 Desa** aktif).

Untuk memperluas provinsi lain (`12`–`96`) ke Supabase hingga tingkat Kecamatan & Desa:
```bash
php -d extension=pdo_pgsql -d extension=pgsql apps/api/artisan jejakdana:import-province-data <kode_bps>
php -d extension=pdo_pgsql -d extension=pgsql apps/api/artisan jejakdana:populate-province-full <kode_bps>
php -d extension=pdo_pgsql -d extension=pgsql apps/api/artisan jejakdana:match-rab
```
Pastikan setiap `kabkota` pada file JSON provinsi menyertakan nilai resmi **`dana_desa_kab_2026`** dari DJPK Kemenkeu sebelum menjalankan `populate-province-full`.
