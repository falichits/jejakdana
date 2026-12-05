# Batasan Data (Data Limitations) — JejakDana

Kejujuran terhadap celah data adalah fitur inti JejakDana. Bagian yang kosong ditampilkan apa adanya — tidak pernah disembunyikan atau diganti dengan angka nol.

## 1. Akses Otomatis Portal LPSE/SPSE
Berdasarkan hasil probe tercatat di [`docs/DATA-SOURCES.md`](DATA-SOURCES.md), JejakDana mematuhi `robots.txt`, menerapkan rate limit sopan (`2–3 detik` ±40% jitter), dan **tidak melakukan bypass CAPTCHA/WAF maupun login**:
- `lpse_surabaya` & `lpse_sidoarjo`: mengembalikan kegagalan *TLS handshake* di depan proteksi Cloudflare (`error_sementara`).
- `lpse_malang`: resolusi DNS kosong / NXDOMAIN (`error_sementara`).
- **Mitigasi transparan:** Pengambilan data untuk portal yang tidak dapat diakses otomatis dilakukan melalui jalur impor CSV terverifikasi (`php artisan jejakdana:import-csv`) yang tetap mengarsipkan berkas mentah (SHA-256) ke penyimpanan objek privat sebelum normalisasi.

## 2. Ketersediaan Dokumen RAB, Kontrak & Realisasi Pembayaran
- Sebagian besar halaman publik LPSE hanya memuat pagu, HPS, jadwal, dan pemenang — **tidak** menyertakan berkas RAB rinci, kontrak bertanda tangan, maupun termin realisasi pembayaran.
- Pada kondisi tersebut, JejakDana menampilkan `—` (*Belum tersedia*) beserta penanda bahwa dokumen dapat diajukan melalui mekanisme permintaan informasi publik (PPID) sesuai UU 14/2008 KIP.
- Batas administratif 38 provinsi dan direktori ~91 ribu wilayah nasional **bukan klaim** bahwa seluruh wilayah tersebut sudah memiliki data paket; status ketersediaan per jenis data dilacak eksplisit melalui endpoint `GET /api/v1/cakupan-data`.

## 3. Batasan Perbandingan Harga Satuan (RAB vs SHBJ / e-Katalog)
- Item RAB hanya dibandingkan terhadap referensi dari **wilayah, tahun, dan satuan yang sama**. Jika belum ada padanan yang memenuhi syarat (`kode_eksak` atau trigram `>= 0.55`), status dicatat sebagai `belum_ada_acuan`.
- Perbedaan spesifikasi material atau lokasi konstruksi tidak selalu tercermin pada teks uraian singkat; setiap selisih wajib diverifikasi ke dokumen teknis asli.

## 4. Batasan Data Lapis 6–7 (Desa & RT/RW)
- Bantuan operasional RT/RW, hibah, dan bansos tidak diperlakukan sebagai proyek konstruksi dan tidak dipetakan sebagai titik proyek fisik; data tersebut dipisahkan pada Moda Penerima Manfaat (`GET /api/v1/penerima-manfaat`).

## 5. Laporan Warga
- Setiap laporan kondisi lapangan warga selalu berlabel **"Laporan warga — belum diverifikasi"**, dipisahkan secara visual dan struktural dari data resmi pemerintah, serta tidak pernah mengubah nilai kontrak atau status resmi proyek.
