# Rancangan Backend & Database — JEJAKDANA

> **Target Waktu:** 2–3 Minggu (4 Sprint / 18–20 Hari)
> **Stack Backend:** Laravel 11 (PHP 8.3) · PostgreSQL 16 + PostGIS 3.4 · Redis 7 + Horizon · Meilisearch · MinIO · Caddy
> **Fokus MVP:** Provinsi Jawa Timur → Kota Surabaya (2025–2026), 50–150 paket konstruksi & barang (fokus jalan/jembatan)

---

## 1. Pendekatan Arsitektur Backend

Untuk target **2–3 minggu** dengan kompleksitas data tinggi (24 entitas, geometri PostGIS, pipeline crawling, PDF PPID, dan Web Push), pendekatan yang paling tepat adalah **Modular Monolith di Laravel 11**.

| Pendekatan | Kelebihan | Risiko untuk 2–3 Minggu | Keputusan |
|---|---|---|---|
| **Modular Monolith Laravel 11 + Horizon** | Satu codebase, migrasi/validasi/queue/PDF/rate-limit bawaan, mudah dideploy via 1 `docker compose up` | Scraper PHP perlu disiplin memory/timeout di worker | **Dipilih** |
| Microservices (Laravel + Python FastAPI + Node) | Scraper Python lebih kaya | Overhead orkestrasi, kontrak API ganda, rawan gagal saat demo | Ditolak (Python hanya jadi fallback jika HTML target butuh headless) |
| Laravel tanpa PostGIS & Meilisearch | Setup lebih cepat | Choropleth spasial lambat, pencarian nama paket tidak toleran typo | Ditolak (waktu 2–3 minggu cukup untuk stack penuh) |

### Struktur Domain (`apps/api/app/`)

```text
app/
├── Domain/
│   ├── Wilayah/         # Hirarki BPS, GeoJSON, ringkasan choropleth
│   ├── Anggaran/        # Program, kegiatan, sumber dana, anti double-count, penerima manfaat
│   ├── Pengadaan/       # Paket, peserta, jadwal, kontrak, pembayaran, dokumen
│   ├── Penyedia/        # Profil & portofolio penyedia (NPWP ter-HMAC)
│   ├── Harga/           # RAB item, harga acuan (SHBJ/e-Katalog), matcher perbandingan
│   ├── Pipeline/        # Discovery, Fetch, Archive, Parse, Normalize, Reconcile, Snapshot
│   ├── Temuan/          # 10 aturan temuan deterministik (versi terkelola)
│   ├── Partisipasi/     # Laporan warga (watermark), PPID (PDF + tenggat), tanggapan resmi
│   ├── Notifikasi/      # Langganan Web Push (VAPID), pengingat, anti-fatigue
│   └── Audit/           # Audit log hash-chain & papan keterbukaan
├── Http/
│   ├── Controllers/Api/V1/
│   ├── Requests/        # FormRequest validasi ketat (zero-trust input)
│   ├── Resources/       # Transformasi JSON + injeksi label provenance wajib
│   └── Middleware/      # Rate limiter bertingkat, security headers
├── Jobs/                # Horizon queues: default, pipeline, notifications, pdf
└── Console/Commands/    # Scheduler crawl malam, refresh MV, import CSV fallback, audit verify
```

---

## 2. Desain Database (PostgreSQL 16 + PostGIS 3.4)

### 2.1 Prinsip & Konvensi Skema

1. **Gunakan `VARCHAR` + `CHECK` constraint (bukan Postgres `CREATE TYPE ENUM`)** dan pasangkan dengan PHP 8.3 Backed Enum. Di sprint cepat 2–3 minggu, mengubah `CHECK` constraint jauh lebih aman daripada `ALTER TYPE` saat iterasi migrasi.
2. **Dual Identifier untuk Entitas Publik:** `id BIGSERIAL` untuk performa join internal + `public_id UUID DEFAULT gen_random_uuid()` untuk entitas sensitif (`paket`, `permintaan_informasi`, `laporan_warga`) guna mencegah enumerasi ID (IDOR).
3. **Provenance Wajib di Level Skema:** Setiap tabel data finansial dan pengadaan memiliki kolom `provenance_label`, `sumber_url`, dan `diambil_pada` dengan constraint `NOT NULL`.
4. **Anti Double-Counting di Level Skema:** `program` memiliki `level_pembelanjaan` dan `transfer_id` (self-FK). Agregasi lintas level dilarang keras.
5. **Ekstensi PostgreSQL:**
   ```sql
   CREATE EXTENSION IF NOT EXISTS postgis;
   CREATE EXTENSION IF NOT EXISTS pg_trgm;
   CREATE EXTENSION IF NOT EXISTS pgcrypto;
   ```

### 2.2 Diagram Relasi Entitas (ERD Inti)

```mermaid
erDiagram
    wilayah ||--o{ wilayah : "parent_id"
    wilayah ||--o{ instansi : "wilayah_id"
    wilayah ||--o{ paket : "wilayah_id"
    wilayah ||--o{ harga_acuan : "wilayah_id"

    sumber_dana ||--o{ program : "sumber_dana_id"
    instansi ||--o{ program : "instansi_id"
    program ||--o{ program : "transfer_id (anti double-count)"
    program ||--o{ kegiatan : "program_id"
    kegiatan ||--o{ penerima_manfaat : "kegiatan_id"
    kegiatan ||--o{ paket : "kegiatan_id"

    instansi ||--o{ paket : "instansi_id"
    paket ||--o{ peserta : "paket_id"
    penyedia ||--o{ peserta : "penyedia_id"
    paket ||--o{ jadwal_tahap : "paket_id"
    paket ||--o{ kontrak : "paket_id"
    penyedia ||--o{ kontrak : "penyedia_id"
    kontrak ||--o{ kontrak : "addendum_dari"
    kontrak ||--o{ pembayaran : "kontrak_id"

    paket ||--o{ dokumen : "paket_id"
    paket ||--o{ rab_item : "paket_id"
    rab_item ||--o| rab_perbandingan : "rab_item_id"
    harga_acuan ||--o{ rab_perbandingan : "harga_acuan_id"

    paket ||--o{ snapshot : "paket_id"
    paket ||--o{ temuan : "paket_id"
    paket ||--o{ laporan_warga : "paket_id"
    paket ||--o{ permintaan_informasi : "paket_id"
```

### 2.3 Definisi Lengkap 24 Tabel

#### A. Wilayah & Instansi (2 Tabel)

| Tabel | Kolom Utama & Constraint | Catatan Teknis |
|---|---|---|
| `wilayah` | `id BIGSERIAL PK`, `kode_bps VARCHAR(10) UNIQUE NOT NULL`, `nama VARCHAR(120) NOT NULL`, `tipe VARCHAR(20) CHECK IN ('nasional','provinsi','kabupaten','kecamatan','desa','kelurahan')`, `parent_id BIGINT FK -> wilayah(id)`, `geom GEOMETRY(MultiPolygon, 4326)`, `centroid GEOMETRY(Point, 4326)`, `populasi INT`, `kemiskinan_pct NUMERIC(5,2)`, `timestamps` | Indeks GiST pada `geom`; gunakan `ST_SimplifyPreserveTopology(geom, 0.001)` untuk API choropleth agar payload ringan (< 150 KB). |
| `instansi` | `id BIGSERIAL PK`, `nama VARCHAR(255) NOT NULL`, `nama_normalized VARCHAR(255) NOT NULL`, `tipe VARCHAR(20) CHECK IN ('kementerian','lembaga','opd_provinsi','opd_kabkota','kecamatan','pemdes','rt_rw','bumn','blu')`, `wilayah_id BIGINT FK -> wilayah(id)`, `kode_satker VARCHAR(40)`, `domain_email VARCHAR(120)`, `ppid_email VARCHAR(120)`, `ppid_url TEXT`, `timestamps` | `domain_email` dipakai untuk verifikasi tanggapan resmi OPD (mis. `@surabaya.go.id`). |

#### B. Anggaran & 7 Lapis Uang (4 Tabel)

| Tabel | Kolom Utama & Constraint | Catatan Teknis |
|---|---|---|
| `sumber_dana` | `id SMALLSERIAL PK`, `kode VARCHAR(20) UNIQUE NOT NULL`, `nama VARCHAR(120) NOT NULL`, `tipe VARCHAR(20) CHECK IN ('pusat','transfer','daerah','desa','lain')` | Seed awal: `APBN`, `DAU`, `DAK_FISIK`, `DAK_NONFISIK`, `DANA_DESA`, `APBD_PROV`, `APBD_KABKOTA`, `ADD`, `ADK`, `HIBAH_RTRW`. |
| `program` | `id BIGSERIAL PK`, `instansi_id BIGINT FK`, `wilayah_id BIGINT FK`, `tahun SMALLINT NOT NULL`, `kode VARCHAR(40) NOT NULL`, `nama VARCHAR(255) NOT NULL`, `pagu NUMERIC(18,2) NOT NULL CHECK (pagu >= 0)`, `realisasi NUMERIC(18,2)`, `sumber_dana_id SMALLINT FK`, `level_pembelanjaan VARCHAR(20) CHECK IN ('pusat','provinsi','kabkota','kecamatan','desa','rt_rw')`, `transfer_id BIGINT FK -> program(id) NULL`, `is_transfer BOOLEAN DEFAULT FALSE`, `provenance_label VARCHAR(20) NOT NULL`, `sumber_url TEXT NOT NULL`, `diambil_pada TIMESTAMPTZ NOT NULL`, `timestamps` | `UNIQUE(instansi_id, tahun, kode, level_pembelanjaan)`. Jika `is_transfer = TRUE`, baris ini dicatat sebagai "dana yang dikirim", bukan belanja akhir. |
| `kegiatan` | `id BIGSERIAL PK`, `program_id BIGINT FK -> program(id) ON DELETE CASCADE`, `kode VARCHAR(40) NOT NULL`, `nama VARCHAR(255) NOT NULL`, `pagu NUMERIC(18,2) NOT NULL`, `realisasi NUMERIC(18,2)`, `jenis VARCHAR(20) CHECK IN ('proyek','operasional','hibah','bansos','gaji','perjalanan')`, `provenance_label VARCHAR(20) NOT NULL`, `sumber_url TEXT NOT NULL`, `diambil_pada TIMESTAMPTZ NOT NULL`, `timestamps` | Penentu **3 Moda Tampilan**: `proyek` → Moda Proyek (peta); `operasional/gaji/perjalanan` → Moda Anggaran (tabel); `hibah/bansos` → Moda Penerima Manfaat. |
| `penerima_manfaat` | `id BIGSERIAL PK`, `kegiatan_id BIGINT FK`, `nama_penerima VARCHAR(200) NOT NULL`, `jenis_penerima VARCHAR(20) CHECK IN ('rt','rw','kelompok','individu_anonim','lembaga')`, `jumlah_penerima INT DEFAULT 1 CHECK (jumlah_penerima > 0)`, `nilai NUMERIC(18,2) NOT NULL CHECK (nilai >= 0)`, `periode VARCHAR(30) NOT NULL`, `wilayah_id BIGINT FK`, `provenance_label VARCHAR(20) NOT NULL`, `sumber_url TEXT NOT NULL`, `diambil_pada TIMESTAMPTZ NOT NULL`, `timestamps` | `UNIQUE(kegiatan_id, nama_penerima, periode)`. Khusus Lapis 6–7 (RT/RW, bansos, hibah). |

#### C. Pengadaan & Penyedia (6 Tabel)

| Tabel | Kolom Utama & Constraint | Catatan Teknis |
|---|---|---|
| `paket` | `id BIGSERIAL PK`, `public_id UUID UNIQUE DEFAULT gen_random_uuid()`, `lpse_kode VARCHAR(20) NOT NULL`, `kode_paket VARCHAR(40) NOT NULL`, `tahun SMALLINT NOT NULL`, `nama TEXT NOT NULL`, `jenis VARCHAR(25) CHECK IN ('barang','konstruksi','jasa_konsultansi','jasa_lainnya')`, `metode VARCHAR(30) CHECK IN ('tender','tender_cepat','seleksi','penunjukan_langsung','pengadaan_langsung','swakelola','e_purchasing')`, `pagu NUMERIC(18,2)`, `hps NUMERIC(18,2)`, `nilai_kontrak NUMERIC(18,2)`, `status VARCHAR(20) CHECK IN ('draft','aktif','selesai','gagal','dibatalkan')`, `instansi_id BIGINT FK`, `kegiatan_id BIGINT FK NULL`, `sumber_dana_id SMALLINT FK -> sumber_dana(id) NULL`, `satker VARCHAR(255)`, `ppk_inisial VARCHAR(20) NULL`, `lokasi_text TEXT`, `wilayah_id BIGINT FK NULL`, `geom_titik GEOMETRY(Point, 4326) NULL`, `presisi_lokasi VARCHAR(20) CHECK IN ('koordinat','desa','kecamatan','kabkota','provinsi','tidak_diketahui')`, `jadwal_mulai DATE`, `jadwal_selesai DATE`, `provenance_label VARCHAR(20) NOT NULL DEFAULT 'portal'`, `sumber_url TEXT NOT NULL`, `pertama_dilihat TIMESTAMPTZ NOT NULL`, `terakhir_dilihat TIMESTAMPTZ NOT NULL`, `hash_konten VARCHAR(64) NOT NULL`, `timestamps` | `UNIQUE(lpse_kode, tahun, kode_paket)`. **Privasi UU PDP:** hanya simpan `ppk_inisial` (mis. `B.S.`). `sumber_dana_id` langsung di `paket` agar filter URL `?dana=apbd_kab` tetap bekerja meski paket belum direkonsiliasi ke `kegiatan`. Nilai kosong wajib `NULL` (tidak pernah `0`). |
| `penyedia` | `id BIGSERIAL PK`, `public_id UUID UNIQUE DEFAULT gen_random_uuid()`, `nama VARCHAR(255) NOT NULL`, `nama_normalized VARCHAR(255) NOT NULL`, `npwp_hmac VARCHAR(64) UNIQUE NULL`, `bentuk_usaha VARCHAR(60)`, `alamat TEXT`, `wilayah_id BIGINT FK NULL`, `tanggal_berdiri DATE NULL`, `timestamps` | **Privasi:** `npwp_hmac = HMAC-SHA256(normalized_npwp, APP_NPWP_PEPPER)`. Tidak menyimpan NPWP mentah. `tanggal_berdiri` opsional untuk Temuan #10. |
| `peserta` | `id BIGSERIAL PK`, `paket_id BIGINT FK ON DELETE CASCADE`, `penyedia_id BIGINT FK`, `harga_penawaran NUMERIC(18,2)`, `harga_terkoreksi NUMERIC(18,2)`, `hasil_kualifikasi VARCHAR(60)`, `menang BOOLEAN DEFAULT FALSE`, `timestamps` | `UNIQUE(paket_id, penyedia_id)`. |
| `jadwal_tahap` | `id BIGSERIAL PK`, `paket_id BIGINT FK ON DELETE CASCADE`, `urutan SMALLINT NOT NULL`, `tahap VARCHAR(100) NOT NULL`, `mulai TIMESTAMPTZ`, `selesai TIMESTAMPTZ`, `perubahan_count SMALLINT DEFAULT 0`, `timestamps` | Melacak tahapan LPSE (pengumuman, pendaftaran, evaluasi, penetapan, tandatangan kontrak). |
| `kontrak` | `id BIGSERIAL PK`, `paket_id BIGINT FK`, `penyedia_id BIGINT FK`, `nomor VARCHAR(100)`, `nilai NUMERIC(18,2) NOT NULL`, `tanggal_ttd DATE`, `tanggal_mulai DATE`, `tanggal_selesai DATE`, `addendum_dari BIGINT FK -> kontrak(id) NULL`, `alasan_addendum TEXT NULL`, `sumber_dokumen_id BIGINT FK -> dokumen(id) NULL`, `provenance_label VARCHAR(20) NOT NULL`, `timestamps` | Rantai `addendum_dari` dipakai oleh Temuan #1 (tenggat) dan Temuan #6 (perpanjangan durasi). |
| `pembayaran` | `id BIGSERIAL PK`, `kontrak_id BIGINT FK ON DELETE CASCADE`, `termin VARCHAR(30) NOT NULL`, `tanggal DATE`, `nilai NUMERIC(18,2) NOT NULL`, `progres_fisik_pct NUMERIC(5,2)`, `sumber_dokumen_id BIGINT FK -> dokumen(id) NULL`, `provenance_label VARCHAR(20) NOT NULL`, `status_verifikasi VARCHAR(20) CHECK IN ('resmi','permohonan','belum_diverifikasi')`, `timestamps` | Memisahkan secara tegas `pagu`, `hps`, `nilai_kontrak`, dan `realisasi pembayaran`. |

#### D. Dokumen, RAB & Perbandingan Harga (4 Tabel)

| Tabel | Kolom Utama & Constraint | Catatan Teknis |
|---|---|---|
| `dokumen` | `id BIGSERIAL PK`, `paket_id BIGINT FK ON DELETE CASCADE`, `tipe VARCHAR(30) CHECK IN ('pengumuman','dokumen_pemilihan','kontrak','addendum','rab','boq','berita_acara','laporan','jawaban_ppid')`, `judul VARCHAR(255) NOT NULL`, `url_asli TEXT`, `object_key VARCHAR(255)`, `mime_type VARCHAR(80)`, `hash_sha256 VARCHAR(64)`, `ukuran_bytes BIGINT`, `status_akses VARCHAR(25) CHECK IN ('terbuka','perlu_permohonan','tidak_tersedia','gagal')`, `provenance_label VARCHAR(20) NOT NULL`, `diambil_pada TIMESTAMPTZ NOT NULL`, `timestamps` | Jika RAB tidak dipublikasikan, tetap buat record atau tandai `status_akses = 'tidak_tersedia'` agar ketiadaan data tercatat eksplisit. |
| `rab_item` | `id BIGSERIAL PK`, `paket_id BIGINT FK ON DELETE CASCADE`, `kode VARCHAR(30)`, `uraian TEXT NOT NULL`, `uraian_normalized TEXT NOT NULL`, `satuan VARCHAR(30) NOT NULL`, `volume NUMERIC(14,3) NOT NULL`, `harga_satuan NUMERIC(18,2) NOT NULL`, `jumlah NUMERIC(18,2) NOT NULL`, `sumber_dokumen_id BIGINT FK -> dokumen(id)`, `provenance_label VARCHAR(20) NOT NULL`, `timestamps` | `uraian_normalized` (lowercase, hapus tanda baca) mempercepat pencocokan dengan SHBJ & e-Katalog. |
| `harga_acuan` | `id BIGSERIAL PK`, `wilayah_id BIGINT FK`, `tahun SMALLINT NOT NULL`, `kode VARCHAR(40)`, `uraian TEXT NOT NULL`, `uraian_normalized TEXT NOT NULL`, `satuan VARCHAR(30) NOT NULL`, `harga NUMERIC(18,2) NOT NULL`, `jenis_acuan VARCHAR(25) CHECK IN ('shbj_daerah','e_katalog','ihk','standar_nasional')`, `sumber_url TEXT NOT NULL`, `diambil_pada TIMESTAMPTZ NOT NULL`, `timestamps` | Indeks GIN `pg_trgm` pada `uraian_normalized`. |
| `rab_perbandingan` | `id BIGSERIAL PK`, `rab_item_id BIGINT UNIQUE FK ON DELETE CASCADE`, `harga_acuan_id BIGINT FK`, `ekatalog_acuan_id BIGINT FK NULL`, `match_method VARCHAR(20) CHECK IN ('kode_eksak','trigram_auto','manual_kurasi')`, `match_score NUMERIC(4,3)`, `selisih_rupiah NUMERIC(18,2)`, `selisih_pct NUMERIC(8,2)`, `toleransi_pct NUMERIC(5,2) DEFAULT 15.00`, `di_atas_acuan BOOLEAN NOT NULL`, `dihitung_pada TIMESTAMPTZ NOT NULL` | Hasil pre-komputasi agar tab Anggaran terbuka < 50ms dan angka agregat ("23 dari 40 item di atas standar") 100% konsisten. |

#### E. Riwayat, Temuan & Pipeline (4 Tabel)

| Tabel | Kolom Utama & Constraint | Catatan Teknis |
|---|---|---|
| `snapshot` | `id BIGSERIAL PK`, `paket_id BIGINT FK ON DELETE CASCADE`, `raw_archive_key VARCHAR(255) NOT NULL`, `hash_konten VARCHAR(64) NOT NULL`, `payload JSONB NOT NULL`, `diff JSONB NULL`, `changed_fields TEXT[] NULL`, `diambil_pada TIMESTAMPTZ NOT NULL` | **Append-only** (tidak pernah di-update). `raw_archive_key` menunjuk ke file HTML/PDF mentah di MinIO sebagai bukti arsip halaman lama. |
| `temuan` | `id BIGSERIAL PK`, `paket_id BIGINT FK ON DELETE CASCADE`, `jenis VARCHAR(40) CHECK IN ('tenggat_terlampaui','kontrak_mendekati_pagu','harga_di_atas_acuan','penyedia_berulang','penunjukan_langsung_tinggi','addendum_perpanjangan','pagu_naik_pasca_pengumuman','dokumen_tidak_tersedia','belanja_tanpa_paket','penyedia_baru_menang_besar')`, `tingkat VARCHAR(15) CHECK IN ('info','perhatian','prioritas')`, `judul_netral VARCHAR(200) NOT NULL`, `detail JSONB NOT NULL`, `versi_algoritma VARCHAR(20) NOT NULL`, `is_active BOOLEAN DEFAULT TRUE`, `dihitung_pada TIMESTAMPTZ NOT NULL` | `UNIQUE(paket_id, jenis, versi_algoritma)`. `judul_netral` divalidasi oleh unit test agar bebas kata terlarang (`korupsi`, `fiktif`, `curang`, `mark-up`). |
| `pipeline_sources` | `id BIGSERIAL PK`, `kode VARCHAR(30) UNIQUE NOT NULL`, `nama VARCHAR(120) NOT NULL`, `base_url TEXT NOT NULL`, `wilayah_id BIGINT FK`, `robots_allowed BOOLEAN DEFAULT TRUE`, `robots_checked_at TIMESTAMPTZ`, `status VARCHAR(25) CHECK IN ('aktif','diblokir_bot','robots_disallow','error_sementara','manual_csv')`, `consecutive_failures SMALLINT DEFAULT 0`, `circuit_open_until TIMESTAMPTZ NULL`, `last_success_at TIMESTAMPTZ NULL`, `catatan_batasan TEXT NULL`, `timestamps` | Sumber kebenaran langsung untuk halaman **Batasan Data** (mis. "12 LPSE tidak bisa diakses otomatis"). |
| `pipeline_runs` | `id BIGSERIAL PK`, `source_id BIGINT FK`, `stage VARCHAR(20)`, `status VARCHAR(20) CHECK IN ('running','success','partial','failed')`, `fetched_count INT DEFAULT 0`, `parsed_count INT DEFAULT 0`, `changed_count INT DEFAULT 0`, `error_summary TEXT NULL`, `started_at TIMESTAMPTZ`, `finished_at TIMESTAMPTZ` | Observabilitas pipeline; memicu alert jika 0 paket baru 3 hari berturut-turut. |

#### F. Partisipasi Warga, PPID, Notifikasi & Audit (6 Tabel)

| Tabel | Kolom Utama & Constraint | Catatan Teknis |
|---|---|---|
| `permintaan_informasi` | `id BIGSERIAL PK`, `public_id UUID UNIQUE DEFAULT gen_random_uuid()`, `paket_id BIGINT FK NULL`, `instansi_id BIGINT FK NOT NULL`, `dokumen_diminta JSONB NOT NULL`, `isi_permintaan TEXT NOT NULL`, `token_hash VARCHAR(64) UNIQUE NOT NULL`, `tanggal_kirim DATE NULL`, `tenggat_awal DATE NULL`, `tenggat_perpanjangan DATE NULL`, `status VARCHAR(20) CHECK IN ('draft','terkirim','dijawab','terlambat','keberatan','sengketa')`, `pdf_object_key VARCHAR(255)`, `keberatan_pdf_key VARCHAR(255) NULL`, `jawaban_dokumen_id BIGINT FK -> dokumen(id) NULL`, `hash_bukti VARCHAR(64) NOT NULL`, `timestamps` | Token anonim 32-byte random hanya ditampilkan sekali ke pengguna; DB hanya menyimpan `SHA-256(token)`. |
| `hari_libur` | `tanggal DATE PK`, `keterangan VARCHAR(120) NOT NULL` | Tabel referensi hari libur nasional 2025–2027 untuk menghitung **hari kerja** tenggat UU 14/2008 KIP secara akurat (10 hari kerja + 7 hari kerja perpanjangan). |
| `laporan_warga` | `id BIGSERIAL PK`, `public_id UUID UNIQUE DEFAULT gen_random_uuid()`, `paket_id BIGINT FK NOT NULL`, `jenis VARCHAR(25) CHECK IN ('kondisi_lapangan','ketidaksesuaian','pertanyaan')`, `status_lapangan VARCHAR(25) CHECK IN ('belum_dikerjakan','berjalan','selesai','rusak_lagi') NULL`, `kategori_ketidaksesuaian VARCHAR(25) NULL`, `catatan VARCHAR(300) NOT NULL`, `lat NUMERIC(10,7) NULL`, `lng NUMERIC(10,7) NULL`, `geom_titik GEOMETRY(Point, 4326) NULL`, `geohash VARCHAR(12) NULL`, `waktu_server TIMESTAMPTZ NOT NULL DEFAULT NOW()`, `foto_json JSONB NOT NULL DEFAULT '[]'`, `pelapor_fingerprint_hash VARCHAR(64) NOT NULL`, `status_moderasi VARCHAR(20) CHECK IN ('menunggu','tampil','tersembunyi','ditolak')`, `alasan_moderasi TEXT NULL`, `anonimisasi_pada TIMESTAMPTZ NOT NULL`, `timestamps` | `kondisi_lapangan` (dengan foto + geotag valid) otomatis `tampil`; `ketidaksesuaian` & `pertanyaan` masuk antrian `menunggu`. `anonimisasi_pada = NOW() + INTERVAL '24 months'` (UU PDP). |
| `tanggapan_resmi` | `id BIGSERIAL PK`, `objek_tipe VARCHAR(20) CHECK IN ('paket','penyedia','instansi')`, `objek_id BIGINT NOT NULL`, `instansi_id BIGINT FK NOT NULL`, `isi TEXT NOT NULL`, `email_pengirim_hash VARCHAR(64) NOT NULL`, `verifikasi VARCHAR(20) CHECK IN ('domain','surat','belum')`, `verify_token_hash VARCHAR(64) NULL`, `dokumen_id BIGINT FK -> dokumen(id) NULL`, `tanggal_tanggapan TIMESTAMPTZ NOT NULL`, `timestamps` | Verifikasi lewat magic link ke email domain instansi (`@surabaya.go.id`) agar OPD punya hak membela diri yang terverifikasi. |
| `langganan` & `pengingat` | `langganan`: `id`, `user_hash VARCHAR(64)`, `unsubscribe_token_hash VARCHAR(64) UNIQUE`, `push_endpoint TEXT NOT NULL`, `push_keys_encrypted TEXT NOT NULL`, `filter JSONB`, `frekuensi VARCHAR(15)`, `status VARCHAR(15)`, `notif_sent_this_week SMALLINT DEFAULT 0`, `terakhir_kirim TIMESTAMPTZ`, `failed_count SMALLINT DEFAULT 0`. `pengingat`: `id`, `langganan_id FK`, `tipe VARCHAR(25)`, `jadwal_kirim TIMESTAMPTZ`, `status VARCHAR(15)`, `payload JSONB`, `payload_hash VARCHAR(64) UNIQUE`, `percobaan SMALLINT DEFAULT 0` | `push_keys_encrypted` dienkripsi via Laravel `Crypt`. Anti-fatigue: cek `notif_sent_this_week < 2` sebelum kirim; prune endpoint mati setelah 90 hari. |
| `audit_log` | `id BIGSERIAL PK`, `aktor_tipe VARCHAR(20)`, `aktor_id VARCHAR(64)`, `aksi VARCHAR(60) NOT NULL`, `objek_tipe VARCHAR(30)`, `objek_id VARCHAR(64)`, `metadata JSONB NOT NULL`, `waktu TIMESTAMPTZ NOT NULL DEFAULT NOW()`, `hash_prev VARCHAR(64) NOT NULL`, `hash_self VARCHAR(64) NOT NULL` | **Tamper-evident chain:** `hash_self = sha256(hash_prev \| aktor_id \| aksi \| metadata \| waktu)`. Dicek berkala via `php artisan jejakdana:audit-verify`. |

---

### 2.4 View Anti Double-Counting & Materialized Views

```sql
-- 1. View Anti Double-Counting (WAJIB dipakai semua agregasi anggaran)
CREATE OR REPLACE VIEW v_belanja_unik AS
SELECT
    p.id,
    p.wilayah_id,
    p.instansi_id,
    p.tahun,
    p.level_pembelanjaan,
    p.sumber_dana_id,
    p.pagu,
    p.realisasi,
    p.is_transfer,
    p.transfer_id
FROM program p
WHERE p.is_transfer = FALSE
  AND NOT EXISTS (
      -- Cegah hitung ganda jika baris induk adalah transfer yang sudah dirinci di level bawah
      SELECT 1 FROM program child
      WHERE child.transfer_id = p.id
        AND child.tahun = p.tahun
  );

-- 2. Materialized View Ringkasan Wilayah (untuk Peta Choropleth < 50ms + pola hatch lubang data)
CREATE MATERIALIZED VIEW mv_wilayah_ringkasan AS
SELECT
    w.id AS wilayah_id,
    w.kode_bps,
    w.tipe,
    COALESCE(pk.tahun, 0) AS tahun,
    (COUNT(pk.id) > 0) AS has_data,
    COUNT(pk.id) AS total_paket,
    COALESCE(SUM(pk.pagu), 0) AS total_pagu,
    COALESCE(SUM(pk.nilai_kontrak), 0) AS total_kontrak,
    COUNT(DISTINCT t.id) FILTER (WHERE t.tingkat = 'prioritas' AND t.is_active) AS temuan_prioritas,
    COUNT(DISTINCT t.id) FILTER (WHERE t.jenis = 'tenggat_terlampaui' AND t.is_active) AS lewat_tenggat_count,
    ROUND(
        100.0 * COUNT(pk.id) FILTER (
            WHERE EXISTS (
                SELECT 1 FROM dokumen d
                WHERE d.paket_id = pk.id
                  AND d.tipe IN ('kontrak', 'rab')
                  AND d.status_akses = 'terbuka'
            )
        ) / NULLIF(COUNT(pk.id), 0),
        2
    ) AS pct_dokumen_lengkap
FROM wilayah w
LEFT JOIN paket pk ON pk.wilayah_id = w.id
LEFT JOIN temuan t ON t.paket_id = pk.id
GROUP BY w.id, w.kode_bps, w.tipe, COALESCE(pk.tahun, 0);

CREATE UNIQUE INDEX idx_mv_wilayah_ringkasan ON mv_wilayah_ringkasan (wilayah_id, tahun);
```

### 2.5 Indeks Kinerja Wajib

```sql
-- Spasial & Wilayah
CREATE INDEX idx_wilayah_geom ON wilayah USING GIST (geom);
CREATE INDEX idx_wilayah_parent ON wilayah (parent_id, tipe);
CREATE INDEX idx_paket_geom ON paket USING GIST (geom_titik) WHERE geom_titik IS NOT NULL;

-- Filter utama & daftar paket
CREATE INDEX idx_paket_wilayah_tahun_jenis ON paket (wilayah_id, tahun, jenis, status);
CREATE INDEX idx_paket_instansi_tahun ON paket (instansi_id, tahun);
CREATE INDEX idx_paket_tenggat_aktif ON paket (jadwal_selesai) WHERE status IN ('aktif', 'draft');

-- Temuan, Snapshot, RAB & Partisipasi
CREATE INDEX idx_temuan_active ON temuan (jenis, tingkat, dihitung_pada DESC) WHERE is_active = TRUE;
CREATE INDEX idx_snapshot_paket_waktu ON snapshot (paket_id, diambil_pada DESC);
CREATE INDEX idx_rab_item_paket ON rab_item (paket_id);
CREATE INDEX idx_harga_acuan_trgm ON harga_acuan USING GIN (uraian_normalized gin_trgm_ops);
CREATE INDEX idx_laporan_paket_tampil ON laporan_warga (paket_id, waktu_server DESC) WHERE status_moderasi = 'tampil';
CREATE INDEX idx_pengingat_due ON pengingat (jadwal_kirim) WHERE status = 'pending';
```

---

## 3. Kontrak REST API v1

### 3.1 Standar Envelope & Provenance Wajib

Setiap respons API mengikuti format konsisten agar mudah dikonsumsi TypeScript (`packages/shared-types`):

```json
{
  "data": { "...": "..." },
  "meta": {
    "pagination": { "page": 1, "per_page": 20, "total": 112 },
    "filters_applied": { "wilayah": "3578", "tahun": 2026 }
  },
  "provenance": {
    "label": "portal",
    "sumber_url": "https://lpse.surabaya.go.id/eproc4/lelang/...",
    "diambil_pada": "2026-12-02T03:14:00+07:00",
    "metodologi_url": "/metodologi#pengadaan"
  }
}
```

### 3.2 Daftar Endpoint

| Grup | Method & Path | Fungsi & Cache / Rate Limit |
|---|---|---|
| **Wilayah & Peta** | `GET /api/v1/wilayah?parent={kode_bps}&tahun=2026` | Daftar anak wilayah + metrik choropleth (`has_data` untuk pola hatch lubang data, `pct_dokumen_lengkap` untuk Meter Keterbukaan, `lewat_tenggat_count`, `temuan_prioritas`, plus batas 6 kelas choropleth). Cache Redis 15 mnt. |
| | `GET /api/v1/wilayah/{kode_bps}/geojson?zoom=provinsi` | GeoJSON ter-simplifikasi per level zoom (`nasional`=0.01, `provinsi`=0.002, `kabkota`=0.0005), ETag + Cache-Control 24 jam. |
| | `GET /api/v1/wilayah/{kode_bps}/lapis-dana?tahun=2026` | Rincian 7 lapis dana dari `v_belanja_unik` (belanja & transfer dipisah tegas). |
| **Moda Proyek** | `GET /api/v1/paket` | Filter persis 5 pill URL: `tahun`, `dana` (`sumber_dana.kode`), `jenis`, `status`, `tingkat_temuan`, plus `wilayah`, `metode`, `min_pagu`, `sort`, `page`. |
| | `GET /api/v1/paket/{public_id}` | Berkas periksa bergaya LPSE: 4 baris terpisah (`pagu`, `hps`, `nilai_kontrak`, `realisasi_pembayaran`) yang masing-masing membawa `{ nilai: ?string, provenance }` — **wajib `null` (bukan `0`) + `label: "belum_tersedia"`** jika kosong, plus `progres_fisik_pct`, tenggat, dan temuan aktif. |
| | `GET /api/v1/paket/{public_id}/anggaran` | Item RAB + `rab_perbandingan` (3 angka: RAB, SHBJ, e-Katalog dengan provenance masing-masing + `selisih_pct` netral + ringkasan & catatan metodologi). |
| | `GET /api/v1/paket/{public_id}/dokumen` | Daftar dokumen + status akses (`terbuka` / `tidak_tersedia` + tombol minta). |
| | `GET /api/v1/paket/{public_id}/perubahan` | Timeline `snapshot` + `diff` terstruktur + delta (`+10,2%` / `+90 hari`) + tautan arsip aman `/api/v1/arsip/{snapshot_id}`. |
| | `GET /api/v1/arsip/{snapshot_id}` | Menampilkan arsip HTML lama dari MinIO dengan header `Content-Security-Policy: sandbox` (anti-XSS, tanpa eksekusi script). |
| **Moda Lain** | `GET /api/v1/anggaran?wilayah={kode}&tahun=2026` | Moda Anggaran non-proyek (gaji, operasional, perjalanan dinas per OPD). |
| | `GET /api/v1/penerima-manfaat?wilayah={kode}&tahun=2026` | Moda Penerima Manfaat (Lapis 6–7: operasional RT/RW, bansos, hibah kelompok). |
| **Penyedia & Feed** | `GET /api/v1/penyedia/{public_id}` | Portofolio 3 tahun (jumlah paket, OPD, lewat tenggat, rasio kontrak/pagu, tanggapan resmi). |
| | `GET /api/v1/perubahan?wilayah={kode}&hari=7` | Feed perubahan terbaru untuk jurnalis (pagu naik, jadwal mundur, pemenang baru). |
| | `GET /api/v1/cari?q=...` | Proxy Meilisearch (min 2 karakter) mengembalikan maks 8 hasil terkelompok: `{ proyek: [...], penyedia: [...], wilayah: [...] }`. |
| **Laporan Warga** | `GET /api/v1/paket/{public_id}/laporan` | Daftar laporan `status_moderasi = 'tampil'` + label "Laporan warga — belum diverifikasi". |
| | `POST /api/v1/paket/{public_id}/laporan` | Upload 1–4 foto + geotag + status. Rate limit: **5/hari/perangkat, 2/proyek/minggu**. |
| **PPID & Tenggat** | `POST /api/v1/ppid` | Buat draf permintaan, kembalikan `token` anonim (sekali tampil) + PDF surat siap kirim. |
| | `GET /api/v1/ppid/{token}` | Cek status & hitung mundur hari kerja tenggat (UU KIP). |
| | `PATCH /api/v1/ppid/{token}/kirim` | Catat `tanggal_kirim`, hitung `tenggat_awal` (+10 hari kerja), jadwalkan pengingat H+5/10/17/48. |
| | `GET /api/v1/ppid/{token}/pdf` & `/keberatan-pdf` | Unduh PDF surat permohonan / surat keberatan ke atasan PPID (`dompdf`). |
| | `POST /api/v1/ppid/{token}/jawaban` | Unggah dokumen jawaban PPID (masuk antrian verifikasi → tampil berlabel `Permohonan`). |
| **Tanggapan Resmi** | `POST /api/v1/tanggapan-resmi/request-verify` | Kirim magic link verifikasi ke email domain instansi (`instansi.domain_email`). |
| | `POST /api/v1/tanggapan-resmi` | Simpan tanggapan resmi + lampiran dokumen (tampil sejajar dengan temuan). |
| **Notifikasi** | `POST /api/v1/langganan` & `DELETE /api/v1/langganan/{token}` | Daftar & berhenti Web Push (VAPID) tanpa akun. |
| **Keterbukaan** | `GET /api/v1/transparansi/batasan-data` | Status `pipeline_sources`, % paket tanpa RAB, daftar LPSE terblokir. |
| | `GET /api/v1/transparansi/papan-keterbukaan` | Skor keterbukaan per OPD (% dokumen lengkap + % permintaan PPID terjawab). |
| | `GET /api/v1/ekspor/{kode_bps}/{tahun}.{csv\|json}` | Streaming export CSV/JSON untuk peneliti/jurnalis. |
| **Operasional** | `GET /api/v1/health` | Status DB, PostGIS, Redis, Meilisearch, MinIO, dan kesegaran data pipeline. |

---

## 4. Pipeline Data & Mesin Temuan Deterministik

### 4.1 Alur 9 Tahap di Laravel Horizon

```mermaid
flowchart TD
    A["1. Discovery (Cek Host & robots.txt)"] --> B["2. Fetch (Token Bucket 1 req/2-3s)"]
    B --> C["3. Archive (HTML/PDF Mentah -> MinIO + SHA-256)"]
    C --> D["4. Parse (Symfony DomCrawler dari Arsip)"]
    D --> E["5. Normalize (Skema paket + Resolusi Wilayah BPS)"]
    E --> F["6. Reconcile (Cocokkan Paket <-> Kegiatan APBD)"]
    F --> G["7. Snapshot & Diff (Bandingkan hash_konten)"]
    G --> H["8. Findings Engine (10 Aturan Deterministik)"]
    H --> I["9. Publish (Refresh MV + Meilisearch + Queue Push)"]
```

### 4.2 Keamanan & Etika Pipeline (VibeSec + Kepatuhan)

- **SSRF Guard:** `SafeHttpClient` memvalidasi setiap URL terhadap allowlist domain resmi (`*.lpse.*.go.id`, `*.lkpp.go.id`, `*.go.id`), melakukan DNS resolution terlebih dahulu, dan **menolak** IP privat (`127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `169.254.169.254`). Redirect diikuti manual dengan validasi ulang di tiap hop.
- **Rate Limiter Sopan:** `Redis::funnel` / token bucket per host (`1 req / 2–3 detik` + jitter ±40%), maks 2 worker per host, jadwal crawl otomatis hanya `21:00–05:00 WIB`.
- **Circuit Breaker:** 3 kegagalan berturut-turut pada satu host → set `circuit_open_until = now()->addHour()`, catat di `pipeline_sources`.
- **Fallback Anti-Gagal Demo:** Perintah `php artisan jejakdana:import-csv --source=lpse_surabaya --file=...` yang melewati tahap `Fetch` dan langsung masuk ke `Archive → Normalize → Snapshot → Findings → Publish`. Ini menjamin demo 5 menit tetap 100% memakai data nyata walau portal target sedang down atau memasang proteksi bot.

### 4.3 Implementasi 10 Aturan Temuan (`App\Domain\Temuan\Rules\`)

Setiap aturan adalah class terpisah yang mengimplementasikan `TemuanRuleInterface::evaluate(Paket $paket): ?TemuanResult` dengan `versi_algoritma = 'v1.0'`:

1. `TenggatTerlampauiRule` (**prioritas**): `jadwal_selesai < today` AND tidak ada kontrak addendum aktif yang memperpanjang tanggal selesai AND `status != 'selesai'`. Judul: `"Tenggat terlampaui {n} hari"`.
2. `KontrakMendekatiPaguRule` (**info**): `pagu > 0` AND `nilai_kontrak / pagu >= 0.995`. Judul: `"Nilai kontrak {pct}% dari pagu"`.
3. `HargaDiAtasAcuanRule` (**perhatian**): `COUNT(rab_perbandingan WHERE di_atas_acuan) > 0`. Judul: `"{k} dari {n} item RAB di atas standar harga daerah"`.
4. `PenyediaBerulangRule` (**info**): penyedia menang ≥ 3 paket di wilayah sama dalam 3 tahun terakhir. Judul: `"Penyedia memenangkan {n} paket di wilayah ini dalam 3 tahun"`.
5. `PenunjukanLangsungTinggiRule` (**perhatian**): proporsi nilai/paket non-tender per OPD dalam 1 tahun > 40%.
6. `AddendumPerpanjanganRule` (**perhatian**): selisih `kontrak.tanggal_selesai` addendum vs kontrak awal > 30 hari.
7. `PaguNaikPascaPengumumanRule` (**prioritas**): terdapat `snapshot` dengan `diff.pagu.new > diff.pagu.old` setelah `pertama_dilihat`. Judul: `"Pagu meningkat Rp{selisih} setelah pengumuman"`.
8. `DokumenTidakTersediaRule` (**perhatian**): `status = 'selesai'` tanpa dokumen `kontrak` atau `rab` berstatus `terbuka`.
9. `BelanjaTanpaPaketRule` (**prioritas**): `kegiatan` berjenis `proyek` dengan `pagu > Rp200 juta` tanpa relasi `paket` di LPSE pada tahun berjalan.
10. `PenyediaBaruMenangBesarRule` (**perhatian**): `penyedia.tanggal_berdiri` < 12 bulan dari `tanggal_ttd` dengan `nilai_kontrak > Rp1 miliar`.

---

## 5. Keamanan, Privasi & Pemrosesan Media (VibeSec)

| Aspek | Implementasi Konkret |
|---|---|
| **Upload Foto Laporan Warga** | Validasi magic bytes (`finfo_buffer`) hanya `image/jpeg`, `image/png`, `image/webp` maks 5 MB. Simpan file asli ke bucket privat MinIO (tanpa kompresi ulang + SHA-256 dedupe), lalu buat versi tayang dengan **watermark permanen dibakar ke piksel** (via Intervention Image / GD): `tanggal + jam WIB server + koordinat lat,lng + ID laporan`. |
| **Anti-Spam Tanpa Akun** | Gabungan IP subnet hash + User-Agent hash + header fingerprint (`pelapor_fingerprint_hash`) dibatasi Redis sliding window: maks 5 laporan/hari, maks 2 laporan/proyek/minggu. |
| **Token Anonim PPID** | Generate `bin2hex(random_bytes(32))`, kembalikan ke user sekali saja, simpan `hash('sha256', $token)` di kolom `token_hash`. Perbandingan selalu `hash_equals()`. |
| **Privasi UU PDP (UU 27/2022)** | `npwp_hmac` dengan server pepper; `ppk_inisial` bukan nama penuh; job harian `AnonymizeExpiredReportsJob` menghapus `pelapor_fingerprint_hash` & detail sensitif setelah 24 bulan. |
| **Verifikasi Tanggapan Resmi** | Email pengirim wajib cocok dengan `instansi.domain_email` (exact domain match, cegah subdomain spoofing); token verifikasi berlaku 30 menit, single-use. |
| **Tamper-Evident Audit Log** | Semua aksi moderasi, perubahan data, dan verifikasi tanggapan ditulis lewat `AuditLogger::record()` dalam transaksi DB `LOCK TABLE` ringan / advisory lock agar rantai `hash_prev → hash_self` tidak bercabang. |

---

## 6. Infrastruktur Docker Compose

Satu file `docker-compose.yml` di root monorepo menjalankan 7 service terisolasi:

| Service | Image | Peran & Volume |
|---|---|---|
| `postgres` | `postgis/postgis:16-3.4-alpine` | Database utama + PostGIS (`pgdata` volume) |
| `redis` | `redis:7-alpine` | Cache API, rate limiter, queue Horizon (`redisdata` volume) |
| `meilisearch` | `getmeili/meilisearch:v1.11` | Pencarian typo-tolerant paket/penyedia/wilayah |
| `minio` | `minio/minio:latest` | Bucket `jejakdana-archives` (HTML/PDF mentah), `jejakdana-docs` (PDF PPID/dokumen), `jejakdana-reports` (foto warga) |
| `api` | Custom PHP 8.3-FPM + GD + pdo_pgsql + redis | Laravel 11 REST API |
| `horizon` | Same image as `api` (`php artisan horizon`) | Worker pipeline, PDF, watermark, Web Push |
| `caddy` | `caddy:2-alpine` | Reverse proxy `/api/*` → `api`, `/` → `web`, file statis `/tiles/*.pmtiles` (HTTP `Range` + CORS untuk Protomaps MapLibre), TLS otomatis, security headers |

---

## 7. Peta Eksekusi Backend & Database (2–3 Minggu / 20 Hari)

### Sprint 1 (Hari 1–5) — Fondasi DB, Uji LPSE & Bukti Data
- **Hari 1 (Gerbang Data):** Setup `docker-compose.yml` + Laravel 11 + PostGIS. Uji akses LPSE Surabaya (`robots.txt`, struktur HTML, respons). Dokumentasikan di `docs/DATA-SOURCES.md`. Jika terblokir, langsung siapkan kota cadangan (mis. Malang/Sidoarjo) + skema CSV fallback.
- **Hari 2:** Tulis seluruh migrasi 24 tabel + `v_belanja_unik` + `mv_wilayah_ringkasan` + indeks. Seed `wilayah` (Indonesia → Provinsi → Kab/Kota Jawa Timur + Surabaya), `sumber_dana`, dan `hari_libur` 2025–2027.
- **Hari 3–4:** Bangun Pipeline Stages 1–5 (`SafeHttpClient` + SSRF Guard, token bucket, MinIO Archive, DomCrawler Parser, Normalizer, serta command `jejakdana:import-csv`).
- **Hari 5 (Gerbang Keputusan ≥ 40 Paket):** Jalankan pipeline Surabaya 2025–2026, verifikasi manual 10 paket terhadap halaman asli LPSE, implementasi 5 aturan temuan pertama + unit test bahasa netral.

### Sprint 2 (Hari 6–10) — Core Read API, Spasial & Pencarian
- **Hari 6–7:** Implementasi API Wilayah (`/wilayah`, `/geojson`, `/lapis-dana` berbasis `v_belanja_unik`) + unit test anti double-counting (uji rantai APBN → Dana Desa → APBDes).
- **Hari 8:** Implementasi API Moda Proyek (`/paket`, `/paket/{public_id}`, `/dokumen`) + Moda Anggaran (`/anggaran`) + Moda Penerima Manfaat (`/penerima-manfaat`).
- **Hari 9:** Integrasi Meilisearch (`/cari`) + API Penyedia (`/penyedia/{public_id}`) + Redis response caching.
- **Hari 10:** Generate kontrak TypeScript (`packages/shared-types`) dari schema API + integration test semua endpoint baca.

### Sprint 3 (Hari 11–15) — Fitur Pembeda (RAB, Diff, Laporan Warga, PPID)
- **Hari 11:** Import 1 set SHBJ Surabaya + 1–2 paket contoh dengan RAB lengkap. Bangun `RabMatcherService` (`kode_eksak` + `pg_trgm`) → isi `rab_perbandingan` + endpoint `/paket/{public_id}/anggaran`.
- **Hari 12:** Bangun `SnapshotDiffService` (Stages 7–8) + sisa 5 aturan temuan + endpoint `/paket/{public_id}/perubahan` & `/perubahan`.
- **Hari 13:** Bangun Modul Laporan Warga (`POST /laporan`, validasi magic bytes, watermark server-side, SHA-256 dedupe, rate limit, moderasi).
- **Hari 14:** Bangun Modul PPID (`POST /ppid`, generator PDF surat permohonan & keberatan via `dompdf`, kalkulator hari kerja UU KIP, jadwal pengingat Web Push H+5/10/17/48).
- **Hari 15:** Bangun Modul Tanggapan Resmi (verifikasi domain email OPD), `AuditLogger` hash-chain, serta endpoint Transparansi (`/batasan-data`, `/papan-keterbukaan`, `/ekspor`).

### Sprint 4 (Hari 16–20) — Hardening, Optimasi & Kesiapan Demo
- **Hari 16:** Audit keamanan (VibeSec checklist: SSRF, IDOR, mass assignment, MIME spoof, rate limit) + `php artisan jejakdana:audit-verify`.
- **Hari 17:** Optimasi query (`EXPLAIN ANALYZE` pada query peta & filter paket, pastikan p95 < 150ms), konfigurasi Horizon retry & health check `/health`.
- **Hari 18:** Seed & kunci dataset demo realistis (100% dari sumber nyata + arsip HTML tersimpan di MinIO agar demo tetap lancar walau internet panggung tidak stabil).
- **Hari 19–20:** Gladi resik alur demo 5 menit end-to-end (peta → detail → laporan warga → RAB vs SHBJ → snapshot diff → PDF PPID + push notif → Batasan Data), backup DB & MinIO.

---

## 8. Keputusan yang Perlu Kamu Konfirmasi Sebelum Mulai Kode

1. **Kota & sumber data utama:** Apakah kita kunci **Surabaya (Jawa Timur) 2025–2026** sebagai target utama (dengan Sidoarjo/Malang sebagai cadangan jika LPSE Surabaya memblokir bot)?
2. **Lokasi pembuatan proyek:** Apakah monorepo `jejakdana/` dibuat langsung di dalam folder workspace saat ini (`.../heketon/jejakdana`)?
3. **Langkah berikutnya:** Setelah kamu setujui rancangan ini, apakah kita langsung membuat **implementation plan** detail per tugas (dimulai dari Sprint 1 Hari 1: Docker Compose + Laravel 11 + Migrasi 24 Tabel + Uji LPSE)?
