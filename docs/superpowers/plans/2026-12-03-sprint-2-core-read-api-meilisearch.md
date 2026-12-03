# JejakDana Sprint 2 (Core Read API v1, GeoJSON, Meilisearch & Shared Types) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun seluruh **Core Read API v1** (Wilayah & GeoJSON per zoom, 3 Moda terpisah: Proyek / Anggaran / Penerima Manfaat, detail berkas proyek 4 nilai terpisah + provenance per-field, portofolio Penyedia, pencarian terkelompok Meilisearch `/cari` dengan fallback PostgreSQL), caching Redis ber-invalidation, dan kontrak TypeScript ketat `packages/shared-types`.

**Architecture:** Controller tipis (`app/Http/Controllers/Api/V1/`) + FormRequest validasi zero-trust + Domain Query/Service (`app/Domain/*/Services/`) + API Resource (`app/Http/Resources/V1/`) yang menjamin setiap blok data finansial membawa metadata `provenance` dan nilai kosong tetap `null` (tidak pernah `0`).

**Tech Stack:** Laravel 11 (PHP 8.3), PostgreSQL 16 + PostGIS 3.4, Redis 7, Meilisearch v1.11 (`meilisearch/meilisearch-php`), TypeScript 5 (`packages/shared-types`).

**Spec:** [2026-12-02-backend-database-design.md](file:///C:/Users/Lenovo/Downloads/kuliah%20pens/FILE%20TUGAS/Rincian%20Tugas/heketon/jejakdana/docs/superpowers/specs/2026-12-02-backend-database-design.md)

## Global Constraints

- **Host Windows:** Semua perintah `php artisan`, `composer`, dan `pint` wajib via `docker compose exec -T api ...`; `npm`/`tsc` untuk `packages/shared-types` jalan langsung di host Node (`node` tersedia di host).
- **Zero-Trust Input & IDOR Prevention (VibeSec):** Semua endpoint publik pakai `public_id` (UUID) untuk `paket` dan `penyedia` — tolak non-UUID dengan HTTP `404` (jangan bocorkan sequential integer ID); validasi seluruh query param lewat `FormRequest`; jangan pernah mengekspos `npwp_hmac`, `email_pengirim_hash`, atau raw PII di respons API.
- **Provenance & Anti `Rp 0` Palsu (Spesifikasi Desain §5.6, §9):**
  - 4 angka keuangan proyek (`pagu`, `hps`, `nilai_kontrak`, `realisasi_pembayaran`) dikembalikan terpisah, masing-masing `{ nilai: ?string, provenance: { label, sumber_url, diambil_pada, metodologi_url? }, can_request_ppid?: bool }`.
  - Nilai yang tidak tersedia **wajib `null`** + `provenance.label = "belum_tersedia"` + `can_request_ppid = true` — **tidak pernah `0` atau `"0.00"`**.
- **3 Moda Terpisah Keras:** `GET /api/v1/paket` (Moda Proyek), `GET /api/v1/anggaran` (HANYA `operasional`, `gaji`, `perjalanan`), `GET /api/v1/penerima-manfaat` (HANYA `hibah`, `bansos` Lapis 6–7).
- **Peta Choropleth & Lubang Data (Spesifikasi Desain §2.6, §11):** `GET /api/v1/wilayah` wajib mengembalikan `has_data: bool` (agar frontend merender pola *hatch* `#2C3037`, bukan kelas terendah), `lewat_tenggat_count`, `temuan_prioritas`, `pct_dokumen_lengkap`, dan `choropleth_breaks` (6 kelas). `GET /api/v1/wilayah/{kode_bps}/geojson?zoom=` mendukung `nasional` (`0.01`), `provinsi` (`0.002`), `kabkota` (`0.0005`) dengan `ETag` & `Cache-Control`.
- **Pencarian Terkelompok (Spesifikasi Desain §5.3):** `GET /api/v1/cari?q=` minimal 2 karakter, maksimal 8 hasil total terkelompok `{ proyek, penyedia, wilayah }`.
- **Anti Double-Counting:** `GET /api/v1/wilayah/{kode_bps}/lapis-dana` wajib memanggil `BelanjaAggregationService::ringkasanPerLapis()` (`v_belanja_unik`), memisahkan `belanja_per_lapis` dan `transfer_terpisah`.
- **Bahasa Netral:** Tanpa kata `korupsi`, `korup`, `fiktif`, `curang`, `mark-up`, `mangkrak` di seluruh endpoint (termasuk profil Penyedia).
- **Zero `any` di TypeScript:** `packages/shared-types` wajib `strict: true`, tanpa `any`, dan lulus `tsc --noEmit` + test paritas Enum PHP ↔ TS.

## Review Focus

1. **Recursive Wilayah Filtering (`?wilayah=3578` Surabaya mencakup 31 kecamatan):** Filter `GET /api/v1/paket?wilayah=3578` harus mencocokkan paket yang `wilayah_id`-nya mengarah ke Kota Surabaya (`3578`) MAUPUN ke salah satu dari 31 kecamatan anak (`357803` Rungkut, dll.) lewat PostgreSQL `WITH RECURSIVE` CTE — **dipasang di Task 2 (`PaketReadApiTest`)**.
2. **Null vs Zero Financial Integrity pada `/paket/{public_id}`:** Paket yang belum memiliki baris `pembayaran` atau belum punya `nilai_kontrak` wajib mengembalikan `nilai: null` + `provenance.label: "belum_tersedia"` + `can_request_ppid: true` (BUKAN `"0.00"`), sedangkan paket yang punya pembayaran mengembalikan total pembayaran + `sisa_kontrak` akurat — **dipasang di Task 2 (`PaketReadApiTest`)**.
3. **Strict 3-Mode Isolation:** `GET /api/v1/anggaran` tidak boleh pernah membocorkan kegiatan berjenis `proyek`, `hibah`, atau `bansos`, dan `GET /api/v1/penerima-manfaat` tidak boleh membocorkan `gaji`/`operasional`/`proyek` — **dipasang di Task 3 (`AnggaranAndPenerimaManfaatApiTest`)**.
4. **Penyedia Anti-Fan-Out & Zero PII Exposure:** `mv_penyedia_ringkasan` & `GET /api/v1/penyedia/{public_id}` tidak boleh menggandakan jumlah paket saat satu paket punya `peserta` + beberapa addendum `kontrak`, dan JSON respons tidak boleh mengandung `npwp_hmac` maupun `npwp` — **dipasang di Task 4 (`PenyediaApiTest`)**.
5. **Meilisearch Outage Fallback & Max-8 Grouping + Cache Invalidation Safety:** Ketika Meilisearch tidak terjangkau, `GET /api/v1/cari?q=` tetap mengembalikan HTTP 200 menggunakan fallback PostgreSQL `ILIKE`/`pg_trgm` dengan total hasil ≤ 8; dan invalidasi cache Redis pada `refreshWilayahSummary()` hanya menaikkan versi namespace cache (bukan `Redis::flushdb()` yang merusak Horizon/rate-limit) — **dipasang di Task 5 & Task 6 (`SearchApiTest`, `CacheAndSharedTypesTest`)**.

---

## Tasks (Sprint 2 — 6 Right-Sized Tasks)

- **Task 1:** API Envelope, Read Rate Limiter & Wilayah/Choropleth + GeoJSON + Lapis-Dana Endpoints (`GET /api/v1/wilayah`, `/wilayah/{kode_bps}`, `/wilayah/{kode_bps}/geojson`, `/wilayah/{kode_bps}/lapis-dana`).
- **Task 2:** Moda Proyek Read API (`GET /api/v1/paket`, `/paket/{public_id}`, `/paket/{public_id}/dokumen`) dengan Recursive Wilayah CTE, 5 filter pill URL, dan 4 blok nilai terpisah (`null` bukan `0`).
- **Task 3:** Moda Anggaran (`GET /api/v1/anggaran`) & Moda Penerima Manfaat (`GET /api/v1/penerima-manfaat`) dengan isolasi 3 moda ketat.
- **Task 4:** Materialized View `mv_penyedia_ringkasan` (anti fan-out) & Penyedia Portfolio API (`GET /api/v1/penyedia/{public_id}`).
- **Task 5:** Meilisearch Indexing Service (`jejakdana:search-sync`) & Grouped Search API (`GET /api/v1/cari`) dengan fallback PostgreSQL `pg_trgm`/`ILIKE`.
- **Task 6:** Versioned Redis Response Cache + Invalidation Hook & `packages/shared-types` (TypeScript strict contracts + PHP↔TS Enum parity test).
