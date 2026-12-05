# JejakDana Data Sources & LPSE Probe Report

- **Probed at:** 2026-12-03T01:05:47+07:00 (`Asia/Jakarta`)
- **User-Agent:** `JejakDana/1.0 (+https://jejakdana.id/bot; kontak@jejakdana.id)`
- **Rate Limit Policy:** `2000–3000 ms` ±40% jitter per host
- **SSRF Guard:** `.go.id` domain allowlist + DNS public IP validation + max 3 validated redirect hops
- **Ethical Policy:** Strictly honors `robots.txt`; never logs in, never bypasses CAPTCHA or WAF blocks.

## Summary Matrix

| Kode | Nama | Base URL | `robots.txt` | `robots_allowed` | Public Probe | DB Status | Rekomendasi |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `lpse_surabaya` | LPSE Kota Surabaya | `https://lpse.surabaya.go.id` | Connection/Request error: cURL error 35: TLS connect error: error:0A000410:SSL routines::ssl/tls alert handshake failure (see https://curl.se/libcurl/c/libcurl-errors.html) for https://lpse.surabaya.go.id/robots.txt | `false` | Skipped | `error_sementara` | Retry later or use manual_csv fallback for offline/unreachable portal |
| `lpse_sidoarjo` | LPSE Kabupaten Sidoarjo | `https://lpse.sidoarjokab.go.id` | Connection/Request error: cURL error 35: TLS connect error: error:0A000410:SSL routines::ssl/tls alert handshake failure (see https://curl.se/libcurl/c/libcurl-errors.html) for https://lpse.sidoarjokab.go.id/robots.txt | `false` | Skipped | `error_sementara` | Retry later or use manual_csv fallback for offline/unreachable portal |
| `lpse_malang` | LPSE Kota Malang | `https://lpse.malangkota.go.id` | Connection/Request error: DNS resolution returned no IP addresses for host [lpse.malangkota.go.id]. | `false` | Skipped | `error_sementara` | Retry later or use manual_csv fallback for offline/unreachable portal |

## Detailed Observations

### `lpse_surabaya` — LPSE Kota Surabaya

- **Base URL:** `https://lpse.surabaya.go.id`
- **Resolved DNS IPs:** `162.159.140.153, 172.66.0.151`
- **Recorded DB Status:** `error_sementara` (`robots_allowed = false`)
- **`/robots.txt` URL:** `https://lpse.surabaya.go.id/robots.txt` → Connection/Request error: cURL error 35: TLS connect error: error:0A000410:SSL routines::ssl/tls alert handshake failure (see https://curl.se/libcurl/c/libcurl-errors.html) for https://lpse.surabaya.go.id/robots.txt
- **Public Endpoint Probe:** Skipped because `robots_allowed = false` or WAF/bot block encountered on `/robots.txt`.
- **Catatan Batasan:** Network/DNS/TLS error probing portal: cURL error 35: TLS connect error: error:0A000410:SSL routines::ssl/tls alert handshake failure (see https://curl.se/libcurl/c/libcurl-errors.html) for https://lpse.surabaya.go.id/robots.txt
- **Rekomendasi:** Retry later or use manual_csv fallback for offline/unreachable portal

### `lpse_sidoarjo` — LPSE Kabupaten Sidoarjo

- **Base URL:** `https://lpse.sidoarjokab.go.id`
- **Resolved DNS IPs:** `162.159.140.153, 172.66.0.151`
- **Recorded DB Status:** `error_sementara` (`robots_allowed = false`)
- **`/robots.txt` URL:** `https://lpse.sidoarjokab.go.id/robots.txt` → Connection/Request error: cURL error 35: TLS connect error: error:0A000410:SSL routines::ssl/tls alert handshake failure (see https://curl.se/libcurl/c/libcurl-errors.html) for https://lpse.sidoarjokab.go.id/robots.txt
- **Public Endpoint Probe:** Skipped because `robots_allowed = false` or WAF/bot block encountered on `/robots.txt`.
- **Catatan Batasan:** Network/DNS/TLS error probing portal: cURL error 35: TLS connect error: error:0A000410:SSL routines::ssl/tls alert handshake failure (see https://curl.se/libcurl/c/libcurl-errors.html) for https://lpse.sidoarjokab.go.id/robots.txt
- **Rekomendasi:** Retry later or use manual_csv fallback for offline/unreachable portal

### `lpse_malang` — LPSE Kota Malang

- **Base URL:** `https://lpse.malangkota.go.id`
- **Resolved DNS IPs:** `none (NXDOMAIN / empty)`
- **Recorded DB Status:** `error_sementara` (`robots_allowed = false`)
- **`/robots.txt` URL:** `https://lpse.malangkota.go.id/robots.txt` → Connection/Request error: DNS resolution returned no IP addresses for host [lpse.malangkota.go.id].
- **Public Endpoint Probe:** Skipped because `robots_allowed = false` or WAF/bot block encountered on `/robots.txt`.
- **Catatan Batasan:** Network/DNS/TLS error probing portal: DNS resolution returned no IP addresses for host [lpse.malangkota.go.id].
- **Rekomendasi:** Retry later or use manual_csv fallback for offline/unreachable portal

## Sprint 1 Gate Decision

- Primary portal `lpse_surabaya` is NOT directly crawlable (`error_sementara`). No live LPSE portal returned crawlable SPSE HTML cleanly; rely on `jejakdana:import-csv` (`manual_csv` mode) for deterministic Sprint 1 ingestion.

## Curated National Public Dataset (38 Provinsi & APBN TA 2026)

Untuk melengkapi cakupan seluruh **38 provinsi Indonesia** secara etis tanpa melewati WAF/CAPTCHA portal LPSE, dataset terverifikasi disimpan secara auditabel di `apps/api/database/data/national_public_budget_2026.json` dan di-ingest idempoten melalui `NationalPublicDataSeeder` (`php artisan jejakdana:seed-demo`):

- **APBN TA 2026 & Transfer ke Daerah (Kemenkeu RI / DJPK):** Alokasi makro resmi (`Pendidikan Rp 769,1 T`, `Perlindungan Sosial Rp 508,2 T`, `Ketahanan Energi Rp 402,4 T`, `MBG Rp 335 T`, `Kesehatan Rp 244 T`, `Ketahanan Pangan Rp 164,7 T`, `Kementerian PU Rp 118,5 T`), `Transfer ke Daerah Non-Dana Desa Rp 589,43 T`, serta `Dana Desa TA 2026 Rp 60,57 T` (PMK No. 7/2026) yang dipisahkan via `is_transfer = true` agar bebas hitung ganda.
- **APBD 38 Provinsi:** Postur belanja APBD seluruh 38 provinsi (`11` Aceh hingga `96` Papua Barat Daya) berdasarkan publikasi SIKD Kemenkeu dan Perda APBD 2025–2026, disertai pencegahan hitung ganda terhadap sub-program provinsi yang sudah tercatat terpisah.
- **Proyek Infrastruktur Publik Lintas Pulau:** Paket terpublikasi Kementerian PU (Bina Marga, SDA, Cipta Karya, Prasarana Strategis), Kemenkes RI (PHTC / Quick Wins RSUD), dan Pemda di 38 provinsi. Nilai HPS, kontrak, realisasi pembayaran, dan RAB yang belum dipublikasikan dibiarkan `null` (`—` di UI) dan ditandai dapat diajukan melalui kanal PPID.
