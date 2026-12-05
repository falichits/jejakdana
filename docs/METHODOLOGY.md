# Metodologi Perhitungan & Integritas Data — JejakDana

Dokumen ini menjelaskan secara terbuka bagaimana setiap angka, agregasi, perbandingan harga, dan sinyal pemeriksaan dihitung di JejakDana.

## 1. Anti Double-Counting (`#anti-double-count`)
Aliran dana lintas pemerintahan (mis. APBN → Transfer Dana Desa → Belanja APBDes) tidak pernah dijumlahkan sekaligus:
- Setiap baris pada tabel `program` memiliki `level_pembelanjaan` (`pusat`, `provinsi`, `kabkota`, `kecamatan`, `desa`, `rt_rw`), flag `is_transfer`, dan opsional `transfer_id`.
- Agregasi belanja akhir selalu membaca view PostgreSQL `v_belanja_unik`, yang menyaring `is_transfer = FALSE` dan mengecualikan baris induk yang dirujuk sebagai `transfer_id` oleh anak pada tahun yang sama.
- Arus `is_transfer = TRUE` selalu ditampilkan terpisah pada blok `transfer_terpisah`.

## 2. Empat Nilai Keuangan Terpisah & Anti `Rp 0` Palsu (`#pengadaan`)
Pada setiap berkas proyek (`GET /api/v1/paket/{public_id}`), **Pagu**, **HPS**, **Nilai Kontrak**, dan **Realisasi Pembayaran** ditampilkan sebagai empat blok independen dengan label *provenance* masing-masing (`resmi`, `portal`, `permohonan`, `warga`, `sistem`, `belum_tersedia`).
- Jika suatu nilai tidak tersedia di sumber, API mengembalikan `null` (ditampilkan `—` di UI) disertai `can_request_ppid: true` — **tidak pernah** diganti menjadi `Rp 0`.

## 3. Agregasi Choropleth Wilayah (`#wilayah-choropleth`)
- Ringkasan per wilayah disimpan di materialized view `mv_wilayah_ringkasan` dengan roll-up rekursif dari wilayah anak (desa/kecamatan/kabkota) ke induknya tanpa duplikasi (*zero fan-out*).
- Wilayah tanpa paket terverifikasi ditandai `has_data = false` dan `pct_dokumen_lengkap = null` (dirender dengan pola *hatch* diagonal di peta, bukan kelas warna terendah).
- Pembagian 6 kelas choropleth dihitung dengan kuantil hanya pada wilayah yang memiliki `has_data = true`.

## 4. Perbandingan Harga Satuan RAB (`#perbandingan-rab`)
- Pencocokan dilakukan oleh `RabMatcherService` melalui perintah batch `php artisan jejakdana:match-rab` (endpoint `GET /api/v1/paket/{public_id}/anggaran` bersifat murni *read-only*).
- Syarat mutlak pencocokan: **`wilayah_id`, `tahun`, dan `satuan` harus identik**.
- Prioritas pencocokan: (1) `kode_eksak` pada SHBJ Daerah / e-Katalog, kemudian (2) kesamaan trigram PostgreSQL (`pg_trgm` operator `%` dengan `similarity >= 0.55`).
- Toleransi default adalah `15%`.
- **Catatan Penting:** Selisih harga satuan merupakan **sinyal pembanding administratif**, bukan kesimpulan hukum, bukan tuduhan pelanggaran, dan **bukan** estimasi kerugian keuangan negara. Perbedaan spesifikasi teknis, lokasi angkut, atau metode kerja dapat memengaruhi harga wajar.

## 5. Sinyal Pemeriksaan Deterministik (`v1.0`)
Seluruh temuan dihasilkan oleh aturan deterministik yang dapat diaudit (tanpa AI/LLM generatif) dan menggunakan bahasa deskriptif-netral:
1. `tenggat_terlampaui` (*prioritas*): `jadwal_selesai < hari ini` dengan status bukan `selesai`/`gagal`/`dibatalkan` dan tanpa addendum perpanjangan.
2. `kontrak_mendekati_pagu` (*info*): `nilai_kontrak / pagu >= 0.995`.
3. `penyedia_berulang` (*info*): penyedia yang sama memenangkan >= ambang paket dalam 1 wilayah pada rentang 3 tahun.
4. `penunjukan_langsung_tinggi` (*perhatian*): proporsi metode non-tender per OPD melebihi ambang.
5. `dokumen_tidak_tersedia` (*perhatian*): paket selesai tanpa dokumen `kontrak` atau `rab` berstatus `terbuka`.

## 6. Jejak Audit & Privasi (UU 27/2022 PDP)
- Setiap perubahan impor, pencocokan, dan moderasi dicatat pada `audit_log` berantai SHA-256 yang dapat diverifikasi kapan saja dengan `php artisan jejakdana:audit-verify`.
- NPWP penyedia tidak pernah disimpan mentah (hanya `npwp_hmac` ber-pepper yang tidak pernah diekspos ke API/indeks pencarian); nama pejabat PPK hanya disimpan sebagai inisial (`ppk_inisial`).
