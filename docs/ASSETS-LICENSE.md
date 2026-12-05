# Inventaris Aset & Lisensi — JejakDana

Seluruh antarmuka JejakDana dibangun langsung dari kode sumber (**zero third-party theme/template**) menggunakan token desain buatan sendiri di [`docs/design-tokens.css`](design-tokens.css). Tidak ada logo, lambang, atau ikon resmi milik instansi pemerintah yang digunakan di dalam aplikasi.

| Kategori | Aset / Pustaka | Lisensi | Sumber & Catatan Kepatuhan |
|---|---|---|---|
| **Framework UI** | React 19 + Vite + TypeScript | MIT | Kode komponen ditulis manual di `apps/web/src/`. |
| **Styling** | Tailwind CSS v4 (`@tailwindcss/vite`) | MIT | Utilitas CSS dengan token kustom WCAG AA di `docs/design-tokens.css`. |
| **Ikonografi** | Lucide (`lucide-react`) | ISC | Impor per-ikon (`HardHat`, `FileText`, `Globe2`, dll.), bukan seluruh paket. |
| **Peta Interaktif** | MapLibre GL JS | BSD-3-Clause | Render vektor gelap tanpa token berbayar atau vendor lock; atribusi ditampilkan di kiri bawah peta. |
| **Batas Administratif** | Direktori kode wilayah BPS + GeoJSON batas provinsi Indonesia | Terbuka / Publik | Diimpor melalui `NationalWilayahSeeder` & `jejakdana:import-province-boundaries`; atribusi sumber dicatat di metadata provenance. |
| **Tipografi** | Plus Jakarta Sans, Inter, IBM Plex Mono | SIL OFL 1.1 | Dideklarasikan di `docs/design-tokens.css`; target produksi memakai berkas `woff2` self-host tanpa CDN pelacak. |
| **Identitas & Mark** | Logo / mark JejakDana | Milik tim peserta | Dibuat mandiri, tidak menyerupai logo kementerian/lembaga/pemda. |
| **Backend & Infrastruktur** | Laravel 11, PostgreSQL 16 + PostGIS 3.4, Redis 7, Meilisearch, MinIO/Silo, Caddy 2 | MIT / PostgreSQL / BSD / Apache-2.0 | Seluruh service didefinisikan terbuka di `docker-compose.yml`. |
