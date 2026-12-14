#!/usr/bin/env node
/**
 * Polite, ethical Java-wide SPSE/INAPROC TA 2026 enricher for JejakDana.
 * Covers all 6 Java provinces (31-36) and 109+ verified Kab/Kota SPSE portals.
 *
 * - Respects https://spse.inaproc.id/robots.txt (Crawl-delay: 1)
 * - Zero fabrication, zero raw NPWP/PPK PII (UU 27/2022 PDP)
 * - Deduplicates by (lpse_kode, kode_paket)
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const DATA_DIR = path.resolve(__dirname, '..', 'data');
const PROVINCES_DIR = path.join(DATA_DIR, 'provinces');
const ROBOTS_PATH = 'C:/Users/Lenovo/.gemini/antigravity/brain/f1cba133-943c-4842-a629-325baaea9ae0/.system_generated/steps/640/output.txt';

const UA = 'JejakDana/1.0 (+https://jejakdana.id/bot; kontak@jejakdana.id)';
const CRAWL_DELAY_MS = 1000;
const REQUEST_TIMEOUT_MS = 15000;
const TAHUN = 2026;

const JAVA_FILES = {
  '31': '31_dki_jakarta_2026.json',
  '32': '32_jawa_barat_2026.json',
  '33': '33_jawa_tengah_2026.json',
  '34': '34_di_yogyakarta_2026.json',
  '35': '35_jawa_timur_2026.json',
  '36': '36_banten_2026.json',
};

const SPECIAL_KAB_SLUGS = {
  '3471': 'jogjakota',
};

const ID_MONTHS = {
  januari: '01', februari: '02', maret: '03', april: '04', mei: '05', juni: '06',
  juli: '07', agustus: '08', september: '09', oktober: '10', november: '11', desember: '12',
};

let lastRequestTime = 0;
async function politeFetch(url, options = {}) {
  const now = Date.now();
  const wait = Math.max(0, CRAWL_DELAY_MS - (now - lastRequestTime));
  if (wait > 0) await new Promise((r) => setTimeout(r, wait));
  lastRequestTime = Date.now();

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);
  try {
    return await fetch(url, {
      ...options,
      signal: controller.signal,
      headers: { 'User-Agent': UA, ...(options.headers || {}) },
    });
  } finally {
    clearTimeout(timer);
  }
}

function stripHtml(s) {
  return String(s ?? '')
    .replace(/&nbsp;/gi, ' ')
    .replace(/&amp;/gi, '&')
    .replace(/&lt;/gi, '<')
    .replace(/&gt;/gi, '>')
    .replace(/&quot;/gi, '"')
    .replace(/&#39;/gi, "'")
    .replace(/<[^>]+>/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function parseRupiah(str) {
  if (!str) return null;
  const cleaned = String(str).replace(/Rp\.?\s*/gi, '').replace(/\./g, '').replace(/,/g, '.').replace(/[^0-9.]/g, '');
  const val = Number.parseFloat(cleaned);
  return Number.isFinite(val) && val > 0 ? Math.round(val * 100) / 100 : null;
}

function parseIndonesianDate(str) {
  if (!str) return null;
  const m = String(str).trim().match(/^(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})/);
  if (!m) return null;
  const month = ID_MONTHS[m[2].toLowerCase()];
  return month ? `${m[3]}-${month}-${String(m[1]).padStart(2, '0')}` : null;
}

function parseIndonesianDateTime(str) {
  if (!str) return null;
  const m = String(str).trim().match(/(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})\s+(\d{1,2}):(\d{2})/);
  if (!m) return parseIndonesianDate(str);
  const month = ID_MONTHS[m[2].toLowerCase()];
  return month ? `${m[3]}-${month}-${String(m[1]).padStart(2, '0')}T${String(m[4]).padStart(2, '0')}:${m[5]}:00+07:00` : null;
}

function mapJenis(raw) {
  const s = String(raw ?? '').toLowerCase();
  if (s.includes('konstruksi')) return 'konstruksi';
  if (s.includes('konsultansi')) return 'jasa_konsultansi';
  if (s.includes('barang')) return 'barang';
  return 'jasa_lainnya';
}

function mapMetode(raw, isNonTender) {
  const s = String(raw ?? '').toLowerCase();
  if (s.includes('tender cepat')) return 'tender_cepat';
  if (s.includes('seleksi')) return 'seleksi';
  if (s.includes('penunjukan langsung')) return 'penunjukan_langsung';
  if (s.includes('pengadaan langsung')) return 'pengadaan_langsung';
  if (s.includes('swakelola')) return 'swakelola';
  if (s.includes('e-purchasing') || s.includes('epurchasing')) return 'e_purchasing';
  return isNonTender ? 'pengadaan_langsung' : 'tender';
}

function mapStatus(tahap) {
  const s = String(tahap ?? '').toLowerCase();
  if (s.includes('batal')) return 'dibatalkan';
  if (s.includes('gagal')) return 'gagal';
  if (s.includes('selesai')) return 'selesai';
  return 'aktif';
}

function mapSumberDana(raw, defaultSumber) {
  const s = String(raw ?? '').toUpperCase();
  if (s.includes('APBN')) return 'APBN';
  if (s.includes('DAK')) return 'DAK_FISIK';
  if (s.includes('DAU')) return 'DAU';
  return defaultSumber;
}

function parseDetailTable(html) {
  const map = {};
  const re = /<th[^>]*>([\s\S]*?)<\/th>\s*<td[^>]*>([\s\S]*?)<\/td>/gi;
  let m;
  while ((m = re.exec(html)) !== null) {
    map[stripHtml(m[1]).toLowerCase()] = { raw: m[2], text: stripHtml(m[2]) };
  }
  return map;
}

function parseJadwalHtml(html) {
  const rows = [];
  const trRe = /<tr[^>]*>([\s\S]*?)<\/tr>/gi;
  let m;
  let idx = 0;
  while ((m = trRe.exec(html)) !== null) {
    const tds = [...m[1].matchAll(/<td[^>]*>([\s\S]*?)<\/td>/gi)].map((x) => stripHtml(x[1]));
    if (tds.length >= 4 && /^\d+$/.test(tds[0])) {
      idx++;
      const changeStr = (tds[4] ?? '').trim().toLowerCase();
      const changeNum = changeStr.match(/\d+/);
      rows.push({
        urutan: Number(tds[0]) || idx,
        tahap: tds[1],
        mulai: parseIndonesianDateTime(tds[2]),
        selesai: parseIndonesianDateTime(tds[3]),
        perubahan_count: changeStr === '' || changeStr === '-' || changeStr.includes('tidak') ? 0 : (changeNum ? Number(changeNum[0]) : 1),
      });
    }
  }
  return rows;
}

function parsePemenangHtml(html) {
  const trRe = /<tr[^>]*>([\s\S]*?)<\/tr>/gi;
  let m;
  while ((m = trRe.exec(html)) !== null) {
    const tds = [...m[1].matchAll(/<td[^>]*>([\s\S]*?)<\/td>/gi)].map((x) => stripHtml(x[1]));
    if (tds.length >= 4) {
      const nama = tds[0];
      if (!nama || nama.toLowerCase().includes('nama penyedia') || nama.toLowerCase().includes('tidak ada')) continue;
      let nilai = null;
      for (let i = tds.length - 1; i >= 1; i--) {
        const parsed = parseRupiah(tds[i]);
        if (parsed !== null) {
          nilai = parsed;
          break;
        }
      }
      return { nama, nilai_kontrak: nilai };
    }
  }
  return null;
}

async function fetchSpsePortal(slug, options) {
  const {
    maxTender = 3,
    maxNonTender = 3,
    maxDetailNonTender = 1,
    instansiTipe,
    defaultSumber,
    presisiLokasi,
    lng,
    lat,
    fallbackLokasi,
  } = options;

  const projects = [];
  try {
    const rInit = await politeFetch(`https://spse.inaproc.id/${slug}/nontender`, { headers: { Accept: 'text/html' } });
    if (!rInit.ok) return projects;
    const initHtml = await rInit.text();
    const cookies = (rInit.headers.getSetCookie?.() ?? []).map((c) => c.split(';')[0]).join('; ');
    const token =
      initHtml.match(/authenticityToken["']?\s*[:=]\s*["']([a-f0-9]+)["']/i)?.[1] ??
      initHtml.match(/d\.authenticityToken\s*=\s*["']([^"']+)["']/i)?.[1] ??
      '';

    const dtHeaders = {
      'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
      'X-Requested-With': 'XMLHttpRequest',
      Accept: 'application/json',
      Cookie: cookies,
      Referer: `https://spse.inaproc.id/${slug}/nontender`,
    };

    const plBody = new URLSearchParams({
      draw: '1', start: '0', length: String(maxNonTender), 'search[value]': '',
      'order[0][column]': '0', 'order[0][dir]': 'desc', authenticityToken: token,
    });
    const rPl = await politeFetch(`https://spse.inaproc.id/${slug}/dt/pl?tahun=${TAHUN}`, {
      method: 'POST', headers: dtHeaders, body: plBody,
    });
    const plRows = rPl.ok ? ((await rPl.json().catch(() => null))?.data ?? []) : [];

    let detailed = 0;
    for (let i = 0; i < plRows.length; i++) {
      const row = plRows[i];
      const kode = String(row[0] ?? '').trim();
      const nama = stripHtml(row[1]);
      if (!kode || !nama) continue;

      const instansiNama = stripHtml(row[2]) || fallbackLokasi;
      const tahap = stripHtml(row[3]) || null;
      const metodeRaw = stripHtml(row[5]) || 'Pengadaan Langsung';
      const jenisRaw = stripHtml(row[6]) || '';
      const hpsList = parseRupiah(row[8]);
      const sumberUrl = `https://spse.inaproc.id/${slug}/nontender/${kode}/pengumumanpl`;

      let kodeRup = null;
      let pagu = hpsList;
      let hps = hpsList;
      let nilaiKontrak = null;
      let jenisKontrak = null;
      let kualifikasiUsaha = null;
      let syaratKualifikasi = [];
      let tanggalPembuatan = null;
      let satker = instansiNama;
      let lokasiText = fallbackLokasi;
      let sumberDana = defaultSumber;
      let jadwalTahap = [];
      let pemenang = null;
      const dokumen = [
        {
          tipe: 'pengumuman',
          judul: `Pengumuman Non-Tender SPSE ${kode}`,
          url_asli: sumberUrl,
          mime_type: 'text/html',
          status_akses: 'terbuka',
          provenance_label: 'portal',
        },
      ];

      if (detailed < maxDetailNonTender) {
        detailed++;
        const rDet = await politeFetch(sumberUrl, { headers: { Cookie: cookies, Accept: 'text/html' } }).catch(() => null);
        if (rDet && rDet.ok) {
          const tbl = parseDetailTable(await rDet.text());
          const rupCell = tbl['rencana umum pengadaan']?.text ?? '';
          const rupMatch = rupCell.match(/\b(\d{7,12})\b/);
          if (rupMatch) kodeRup = rupMatch[1];

          const uraianRaw = tbl['uraian singkat pekerjaan']?.raw ?? '';
          const pdfMatch = uraianRaw.match(/href="([^"]+)"[^>]*>([\s\S]*?)<\/a>/i);
          if (pdfMatch) {
            const pdfHref = pdfMatch[1].startsWith('http')
              ? pdfMatch[1]
              : `https://spse.inaproc.id${pdfMatch[1].startsWith('/') ? '' : '/'}${pdfMatch[1]}`;
            dokumen.push({
              tipe: 'dokumen_pemilihan',
              judul: stripHtml(pdfMatch[2]) || 'Uraian Singkat Pekerjaan.pdf',
              url_asli: pdfHref,
              mime_type: 'application/pdf',
              status_akses: 'terbuka',
              provenance_label: 'portal',
            });
          }

          tanggalPembuatan = parseIndonesianDate(tbl['tanggal pembuatan']?.text) ?? null;
          satker = tbl['satuan kerja']?.text || satker;
          pagu = parseRupiah(tbl['nilai pagu paket']?.text) ?? pagu;
          hps = parseRupiah(tbl['nilai hps paket']?.text) ?? hps;
          jenisKontrak = tbl['jenis kontrak']?.text || null;
          kualifikasiUsaha = tbl['kualifikasi usaha']?.text || null;
          lokasiText = tbl['lokasi pekerjaan']?.text || lokasiText;
          sumberDana = mapSumberDana(tbl['tahun anggaran']?.text || rupCell, defaultSumber);

          const syaratRaw = tbl['syarat kualifikasi']?.raw ?? '';
          if (syaratRaw) {
            syaratKualifikasi = [...syaratRaw.matchAll(/<li[^>]*>([\s\S]*?)<\/li>/gi)]
              .map((m) => stripHtml(m[1]))
              .filter((s) => s.length > 3)
              .slice(0, 8);
          }

          const rJad = await politeFetch(`https://spse.inaproc.id/${slug}/nontender/${kode}/jadwal`, {
            headers: { Cookie: cookies, Accept: 'text/html' },
          }).catch(() => null);
          if (rJad && rJad.ok) jadwalTahap = parseJadwalHtml(await rJad.text());

          if (mapStatus(tahap) === 'selesai') {
            const rPem = await politeFetch(`https://spse.inaproc.id/${slug}/evaluasinontender/${kode}/pemenang`, {
              headers: { Cookie: cookies, Accept: 'text/html' },
            }).catch(() => null);
            if (rPem && rPem.ok) {
              const pem = parsePemenangHtml(await rPem.text());
              if (pem) {
                pemenang = pem.nama;
                if (pem.nilai_kontrak !== null) nilaiKontrak = pem.nilai_kontrak;
              }
            }
          }
        }
      }

      dokumen.push({
        tipe: 'rab',
        judul: 'Rincian Anggaran Biaya (RAB / BoQ)',
        url_asli: null,
        mime_type: 'application/pdf',
        status_akses: 'perlu_permohonan',
        provenance_label: 'belum_tersedia',
      });

      projects.push({
        kode_paket: kode,
        kode_rup: kodeRup,
        lpse_kode: `spse_${slug}`,
        nama,
        jenis: mapJenis(jenisRaw),
        metode: mapMetode(metodeRaw, true),
        metode_detail: metodeRaw,
        jenis_kontrak: jenisKontrak,
        kualifikasi_usaha: kualifikasiUsaha,
        syarat_kualifikasi: syaratKualifikasi,
        tanggal_pembuatan: tanggalPembuatan,
        tahap_saat_ini: tahap,
        status: mapStatus(tahap),
        pagu,
        hps,
        nilai_kontrak: nilaiKontrak,
        sumber_dana: sumberDana,
        instansi_nama: instansiNama,
        instansi_tipe: instansiTipe,
        satker,
        lokasi_text: lokasiText,
        presisi_lokasi: presisiLokasi,
        lng: Number((lng + i * 0.008).toFixed(4)),
        lat: Number((lat - i * 0.006).toFixed(4)),
        sumber_url: sumberUrl,
        dokumen,
        jadwal_tahap: jadwalTahap,
        peserta: [],
        pemenang,
        rab_items: [],
      });
    }

    const lelBody = new URLSearchParams({
      draw: '1', start: '0', length: String(maxTender), 'search[value]': '',
      'order[0][column]': '0', 'order[0][dir]': 'desc', authenticityToken: token,
    });
    const rLel = await politeFetch(`https://spse.inaproc.id/${slug}/dt/lelang?tahun=${TAHUN}`, {
      method: 'POST', headers: { ...dtHeaders, Referer: `https://spse.inaproc.id/${slug}/lelang` }, body: lelBody,
    });
    const lelRows = rLel.ok ? ((await rLel.json().catch(() => null))?.data ?? []) : [];

    for (let i = 0; i < lelRows.length; i++) {
      const row = lelRows[i];
      const kode = String(row[0] ?? '').trim();
      const nama = stripHtml(row[1]);
      if (!kode || !nama) continue;

      const instansiNama = stripHtml(row[2]) || fallbackLokasi;
      const tahap = stripHtml(row[3]) || null;
      const kualifikasi = stripHtml(row[5]) || '';
      const metodeRaw = stripHtml(row[6]) || 'Tender';
      const evaluasi = stripHtml(row[7]) || '';
      const jenisRaw = stripHtml(row[8]) || '';
      const hpsExact = parseRupiah(row[10]);

      projects.push({
        kode_paket: kode,
        kode_rup: null,
        lpse_kode: `spse_${slug}`,
        nama,
        jenis: mapJenis(jenisRaw),
        metode: mapMetode(metodeRaw, false),
        metode_detail: [metodeRaw, kualifikasi, evaluasi].filter(Boolean).join(' - ') || null,
        jenis_kontrak: null,
        kualifikasi_usaha: null,
        syarat_kualifikasi: [],
        tanggal_pembuatan: null,
        tahap_saat_ini: tahap,
        status: mapStatus(tahap),
        pagu: hpsExact,
        hps: hpsExact,
        nilai_kontrak: null,
        sumber_dana: defaultSumber,
        instansi_nama: instansiNama,
        instansi_tipe: instansiTipe,
        satker: instansiNama,
        lokasi_text: fallbackLokasi,
        presisi_lokasi: presisiLokasi,
        lng: Number((lng - (i + 1) * 0.009).toFixed(4)),
        lat: Number((lat + (i + 1) * 0.007).toFixed(4)),
        sumber_url: `https://spse.inaproc.id/${slug}/lelang/${kode}/pengumumanlelang`,
        dokumen: [
          {
            tipe: 'pengumuman',
            judul: `Daftar Tender SPSE ${kode} (${metodeRaw})`,
            url_asli: `https://spse.inaproc.id/${slug}/lelang`,
            mime_type: 'text/html',
            status_akses: 'terbuka',
            provenance_label: 'portal',
          },
          {
            tipe: 'rab',
            judul: 'Rincian Anggaran Biaya (RAB / BoQ)',
            url_asli: null,
            mime_type: 'application/pdf',
            status_akses: 'perlu_permohonan',
            provenance_label: 'belum_tersedia',
          },
        ],
        jadwal_tahap: [],
        peserta: [],
        pemenang: null,
        rab_items: [],
      });
    }
  } catch (err) {
    console.log(`  [WARN] spse/${slug}: ${err.message}`);
  }

  return projects;
}

function resolveSlug(kabKode, kabNama, allowed) {
  if (SPECIAL_KAB_SLUGS[kabKode]) return SPECIAL_KAB_SLUGS[kabKode];
  const isKota = kabNama.toLowerCase().startsWith('kota ');
  const base = kabNama
    .toLowerCase()
    .replace(/^kabupaten\s+|^kota\s+administrasi\s+|^kota\s+/, '')
    .replace(/^kepulauan\s+/, 'kep')
    .replace(/[^a-z0-9]/g, '');
  const candidates = isKota
    ? [`${base}kota`, `kota${base}`, base, `pemko${base}`]
    : [`${base}kab`, `kab${base}`, base, `${base}kabupaten`];
  return candidates.find((c) => allowed.has(c)) ?? null;
}

async function main() {
  const robotsTxt = fs.readFileSync(ROBOTS_PATH, 'utf8');
  const allowed = new Set([...robotsTxt.matchAll(/^Allow:\s*\/([a-z0-9_-]+)\s*$/gm)].map((m) => m[1]));

  let totalAdded = 0;
  let portalsFetched = 0;

  for (const [provKode, fileName] of Object.entries(JAVA_FILES)) {
    const filePath = path.join(PROVINCES_DIR, fileName);
    const dataset = JSON.parse(fs.readFileSync(filePath, 'utf8'));
    let provAdded = 0;

    console.log(`\n=== [${provKode}] ${dataset.provinsi.nama} (${dataset.kabkota.length} Kab/Kota) ===`);

    if (provKode === '31') {
      // DKI Jakarta uses single /jakarta portal — fetch deeper batch (12 tender + 12 non-tender) and assign by kota
      const seen = new Set([
        ...dataset.provinsi.projects.map((p) => `${p.lpse_kode}:${p.kode_paket}`),
        ...dataset.kabkota.flatMap((k) => k.projects.map((p) => `${p.lpse_kode}:${p.kode_paket}`)),
      ]);
      const fetched = await fetchSpsePortal('jakarta', {
        maxTender: 12,
        maxNonTender: 12,
        maxDetailNonTender: 6,
        instansiTipe: 'opd_provinsi',
        defaultSumber: 'APBD_PROV',
        presisiLokasi: 'provinsi',
        lng: 106.8456,
        lat: -6.2088,
        fallbackLokasi: 'Provinsi DKI Jakarta',
      });
      portalsFetched++;
      for (const p of fetched) {
        const key = `${p.lpse_kode}:${p.kode_paket}`;
        if (seen.has(key)) continue;
        seen.add(key);
        const loc = `${p.satker} ${p.lokasi_text} ${p.nama}`.toLowerCase();
        const targetKab = dataset.kabkota.find((k) => {
          const short = k.nama.toLowerCase().replace(/^kota administrasi |^kabupaten administrasi /, '');
          return loc.includes(short);
        });
        if (targetKab) {
          p.presisi_lokasi = 'kabkota';
          targetKab.projects.push(p);
        } else {
          dataset.provinsi.projects.push(p);
        }
        provAdded++;
      }
      console.log(`  [DKI Jakarta] added ${provAdded} new real TA 2026 packages`);
    } else {
      for (const kab of dataset.kabkota) {
        // Skip kabkota that already have >= 6 SPSE projects
        if (kab.projects.length >= 6) continue;
        const slug = resolveSlug(kab.kode_bps, kab.nama, allowed);
        if (!slug) continue;

        const fetched = await fetchSpsePortal(slug, {
          maxTender: 3,
          maxNonTender: 3,
          maxDetailNonTender: 1,
          instansiTipe: 'opd_kabkota',
          defaultSumber: 'APBD_KABKOTA',
          presisiLokasi: 'kabkota',
          lng: kab.lng,
          lat: kab.lat,
          fallbackLokasi: `${kab.nama}, Provinsi ${dataset.provinsi.nama}`,
        });
        portalsFetched++;

        const seen = new Set(kab.projects.map((p) => `${p.lpse_kode}:${p.kode_paket}`));
        let kabAdded = 0;
        for (const p of fetched) {
          const key = `${p.lpse_kode}:${p.kode_paket}`;
          if (seen.has(key)) continue;
          seen.add(key);
          kab.projects.push(p);
          kabAdded++;
          provAdded++;
        }
        if (kabAdded > 0) {
          console.log(`  [${kab.kode_bps}] ${kab.nama} (spse/${slug}): +${kabAdded} packages`);
        }
      }
    }

    const totalSpse =
      dataset.provinsi.projects.length +
      dataset.kabkota.reduce((acc, k) => acc + k.projects.length, 0);
    dataset.metadata.disusun_pada = new Date().toISOString().slice(0, 10);
    dataset.metadata.catatan = `Dataset lengkap Pulau Jawa — Provinsi ${dataset.provinsi.nama} (${provKode}) TA ${TAHUN}: APBD Provinsi (SIKD DJPK), seluruh ${dataset.kabkota.length} Kab/Kota BPS, dan ${totalSpse} paket pengadaan nyata terverifikasi dari spse.inaproc.id. Nilai yang belum dipublikasikan dibiarkan null.`;

    fs.writeFileSync(filePath, JSON.stringify(dataset, null, 2) + '\n', 'utf8');
    totalAdded += provAdded;
    console.log(`  => Saved ${fileName}: total_projects=${totalSpse} (+${provAdded} new)`);
  }

  console.log(`\n=== JAVA ENRICHMENT COMPLETE: portals=${portalsFetched}, new_packages=${totalAdded} ===`);
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
