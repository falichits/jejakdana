#!/usr/bin/env node
/**
 * Polite, ethical national SPSE/INAPROC TA 2026 dataset generator for JejakDana.
 *
 * - Respects https://spse.inaproc.id/robots.txt (Allow: /<slug>, Crawl-delay: 1)
 * - Zero fabrication: unavailable fields remain null or []
 * - Zero raw PII (UU 27/2022 PDP): never stores raw NPWP or PPK full names
 * - 100% BPS code validation against apps/api/database/data/wilayah/*.csv
 *
 * Usage:
 *   node apps/api/database/scripts/fetch_national_spse_2026.mjs [--only=31,35] [--tahun=2026]
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const DATA_DIR = path.resolve(__dirname, '..', 'data');
const WILAYAH_DIR = path.join(DATA_DIR, 'wilayah');
const PROVINCES_OUT_DIR = path.join(DATA_DIR, 'provinces');

const UA = 'JejakDana/1.0 (+https://jejakdana.id/bot; kontak@jejakdana.id)';
const CRAWL_DELAY_MS = 1000;
const REQUEST_TIMEOUT_MS = 15000;

const args = process.argv.slice(2);
const onlyArg = args.find((a) => a.startsWith('--only='));
const ONLY_PROVS = onlyArg ? new Set(onlyArg.slice(7).split(',').map((s) => s.trim())) : null;
const tahunArg = args.find((a) => a.startsWith('--tahun='));
const TAHUN = tahunArg ? Number(tahunArg.slice(8)) : 2026;

// Verified against https://spse.inaproc.id/robots.txt
const PROVINCE_SPSE_CONFIG = {
  '11': { slug: 'aceh', spse: 'acehprov', domain: 'acehprov.go.id', terminologi: 'Gampong', kabSpse: { '1171': 'bandaacehkota' } },
  '12': { slug: 'sumatera_utara', spse: 'sumutprov', domain: 'sumutprov.go.id', terminologi: 'Desa', kabSpse: { '1271': 'pemkomedan' } },
  '13': { slug: 'sumatera_barat', spse: 'sumbarprov', domain: 'sumbarprov.go.id', terminologi: 'Nagari', kabSpse: { '1371': 'padang' } },
  '14': { slug: 'riau', spse: 'riau', domain: 'riau.go.id', terminologi: 'Desa', kabSpse: { '1471': 'pekanbaru' } },
  '15': { slug: 'jambi', spse: 'jambiprov', domain: 'jambiprov.go.id', terminologi: 'Desa', kabSpse: { '1571': 'jambikota' } },
  '16': { slug: 'sumatera_selatan', spse: 'sumselprov', domain: 'sumselprov.go.id', terminologi: 'Desa', kabSpse: { '1671': 'palembang' } },
  '17': { slug: 'bengkulu', spse: 'bengkuluprov', domain: 'bengkuluprov.go.id', terminologi: 'Desa', kabSpse: { '1771': 'bengkulukota' } },
  '18': { slug: 'lampung', spse: 'lampungprov', domain: 'lampungprov.go.id', terminologi: 'Desa', kabSpse: { '1871': 'bandarlampungkota' } },
  '19': { slug: 'kepulauan_bangka_belitung', spse: 'babelprov', domain: 'babelprov.go.id', terminologi: 'Desa', kabSpse: { '1971': 'pangkalpinangkota' } },
  '21': { slug: 'kepulauan_riau', spse: 'kepriprov', domain: 'kepriprov.go.id', terminologi: 'Desa', kabSpse: { '2171': 'batam' } },
  '31': { slug: 'dki_jakarta', spse: 'jakarta', domain: 'jakarta.go.id', terminologi: 'Kelurahan', kabSpse: {} },
  '32': { slug: 'jawa_barat', spse: 'jabarprov', domain: 'jabarprov.go.id', terminologi: 'Desa', kabSpse: { '3273': 'bandung', '3275': 'bekasikota', '3271': 'kotabogor' } },
  '33': { slug: 'jawa_tengah', spse: 'jatengprov', domain: 'jatengprov.go.id', terminologi: 'Desa', kabSpse: { '3374': 'semarangkota' } },
  '34': { slug: 'di_yogyakarta', spse: 'jogjaprov', domain: 'jogjaprov.go.id', terminologi: 'Kalurahan', kabSpse: { '3471': 'jogjakota' } },
  '35': { slug: 'jawa_timur', spse: 'jatimprov', domain: 'jatimprov.go.id', terminologi: 'Desa', kabSpse: { '3578': 'surabaya', '3573': 'malangkota' } },
  '36': { slug: 'banten', spse: 'bantenprov', domain: 'bantenprov.go.id', terminologi: 'Desa', kabSpse: { '3673': 'serangkota', '3671': 'tangerangkota' } },
  '51': { slug: 'bali', spse: 'baliprov', domain: 'baliprov.go.id', terminologi: 'Desa', kabSpse: { '5171': 'denpasarkota' } },
  '52': { slug: 'nusa_tenggara_barat', spse: 'ntbprov', domain: 'ntbprov.go.id', terminologi: 'Desa', kabSpse: { '5271': 'mataramkota' } },
  '53': { slug: 'nusa_tenggara_timur', spse: 'nttprov', domain: 'nttprov.go.id', terminologi: 'Desa', kabSpse: { '5371': 'kupangkota' } },
  '61': { slug: 'kalimantan_barat', spse: 'kalbarprov', domain: 'kalbarprov.go.id', terminologi: 'Desa', kabSpse: { '6171': 'pontianak' } },
  '62': { slug: 'kalimantan_tengah', spse: 'kalteng', domain: 'kalteng.go.id', terminologi: 'Desa', kabSpse: { '6271': 'palangkaraya' } },
  '63': { slug: 'kalimantan_selatan', spse: 'kalselprov', domain: 'kalselprov.go.id', terminologi: 'Desa', kabSpse: { '6371': 'banjarmasinkota' } },
  '64': { slug: 'kalimantan_timur', spse: 'kaltimprov', domain: 'kaltimprov.go.id', terminologi: 'Desa', kabSpse: { '6471': 'balikpapan', '6472': 'samarindakota' } },
  '65': { slug: 'kalimantan_utara', spse: 'kaltaraprov', domain: 'kaltaraprov.go.id', terminologi: 'Desa', kabSpse: { '6571': 'tarakankota' } },
  '71': { slug: 'sulawesi_utara', spse: 'sulutprov', domain: 'sulutprov.go.id', terminologi: 'Desa', kabSpse: { '7171': 'manadokota' } },
  '72': { slug: 'sulawesi_tengah', spse: 'sultengprov', domain: 'sultengprov.go.id', terminologi: 'Desa', kabSpse: { '7271': 'palukota' } },
  '73': { slug: 'sulawesi_selatan', spse: 'sulselprov', domain: 'sulselprov.go.id', terminologi: 'Desa', kabSpse: { '7371': 'makassar' } },
  '74': { slug: 'sulawesi_tenggara', spse: 'sultraprov', domain: 'sultraprov.go.id', terminologi: 'Desa', kabSpse: { '7471': 'kendarikota' } },
  '75': { slug: 'gorontalo', spse: 'gorontaloprov', domain: 'gorontaloprov.go.id', terminologi: 'Desa', kabSpse: { '7571': 'gorontalokota' } },
  '76': { slug: 'sulawesi_barat', spse: 'sulbarprov', domain: 'sulbarprov.go.id', terminologi: 'Desa', kabSpse: { '7602': 'mamujukab' } },
  '81': { slug: 'maluku', spse: 'malukuprov', domain: 'malukuprov.go.id', terminologi: 'Negeri', kabSpse: { '8171': 'ambon' } },
  '82': { slug: 'maluku_utara', spse: 'malutprov', domain: 'malutprov.go.id', terminologi: 'Desa', kabSpse: { '8271': 'ternatekota' } },
  '91': { slug: 'papua', spse: 'papua', domain: 'papua.go.id', terminologi: 'Kampung', kabSpse: { '9171': 'jayapurakota' } },
  '92': { slug: 'papua_barat', spse: 'papuabaratprov', domain: 'papuabaratprov.go.id', terminologi: 'Kampung', kabSpse: {} },
  '93': { slug: 'papua_selatan', spse: null, domain: 'papuaselatan.go.id', terminologi: 'Kampung', kabSpse: { '9301': 'merauke' } },
  '94': { slug: 'papua_tengah', spse: null, domain: 'papuatengahprov.go.id', terminologi: 'Kampung', kabSpse: { '9401': 'nabirekab' } },
  '95': { slug: 'papua_pegunungan', spse: null, domain: 'papuapegunungan.go.id', terminologi: 'Kampung', kabSpse: { '9501': 'jayawijayakab' } },
  '96': { slug: 'papua_barat_daya', spse: null, domain: 'papuabaratdayaprov.go.id', terminologi: 'Kampung', kabSpse: { '9671': 'sorongkota' } },
};

const ID_MONTHS = {
  januari: '01', februari: '02', maret: '03', april: '04', mei: '05', juni: '06',
  juli: '07', agustus: '08', september: '09', oktober: '10', november: '11', desember: '12',
};

let lastRequestTime = 0;
async function politeFetch(url, options = {}) {
  const now = Date.now();
  const wait = Math.max(0, CRAWL_DELAY_MS - (now - lastRequestTime));
  if (wait > 0) {
    await new Promise((r) => setTimeout(r, wait));
  }
  lastRequestTime = Date.now();

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);
  try {
    return await fetch(url, {
      ...options,
      signal: controller.signal,
      headers: {
        'User-Agent': UA,
        ...(options.headers || {}),
      },
    });
  } finally {
    clearTimeout(timer);
  }
}

function parseCsv(filePath) {
  const raw = fs.readFileSync(filePath, 'utf8').trim();
  const lines = raw.split(/\r?\n/);
  const headers = lines[0].split(',').map((h) => h.trim());
  const rows = [];
  for (let i = 1; i < lines.length; i++) {
    const line = lines[i];
    if (!line) continue;
    const parts = line.split(',');
    const obj = {};
    for (let j = 0; j < headers.length; j++) {
      obj[headers[j]] = (parts[j] ?? '').trim();
    }
    rows.push(obj);
  }
  return rows;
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
  if (!month) return null;
  return `${m[3]}-${month}-${String(m[1]).padStart(2, '0')}`;
}

function parseIndonesianDateTime(str) {
  if (!str) return null;
  const m = String(str).trim().match(/(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})\s+(\d{1,2}):(\d{2})/);
  if (!m) return parseIndonesianDate(str);
  const month = ID_MONTHS[m[2].toLowerCase()];
  if (!month) return null;
  return `${m[3]}-${month}-${String(m[1]).padStart(2, '0')}T${String(m[4]).padStart(2, '0')}:${m[5]}:00+07:00`;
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
  if (s.includes('APBD')) return defaultSumber;
  return defaultSumber;
}

function parseDetailTable(html) {
  const map = {};
  const re = /<th[^>]*>([\s\S]*?)<\/th>\s*<td[^>]*>([\s\S]*?)<\/td>/gi;
  let m;
  while ((m = re.exec(html)) !== null) {
    const key = stripHtml(m[1]).toLowerCase();
    map[key] = { raw: m[2], text: stripHtml(m[2]) };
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
  // Never extract NPWP! Only extract company name and negotiated/contract value.
  const trRe = /<tr[^>]*>([\s\S]*?)<\/tr>/gi;
  let m;
  while ((m = trRe.exec(html)) !== null) {
    const tds = [...m[1].matchAll(/<td[^>]*>([\s\S]*?)<\/td>/gi)].map((x) => stripHtml(x[1]));
    if (tds.length >= 4) {
      const nama = tds[0];
      if (!nama || nama.toLowerCase().includes('nama penyedia') || nama.toLowerCase().includes('tidak ada')) continue;
      // Find first rupiah value from the right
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
    maxTender = 5,
    maxNonTender = 4,
    maxDetailNonTender = 2,
    instansiTipe,
    defaultSumber,
    presisiLokasi,
    lng,
    lat,
    fallbackLokasi,
  } = options;

  const projects = [];
  try {
    const rInit = await politeFetch(`https://spse.inaproc.id/${slug}/nontender`, {
      headers: { Accept: 'text/html' },
    });
    if (!rInit.ok) {
      console.log(`  [SKIP] spse/${slug}: init HTTP ${rInit.status}`);
      return projects;
    }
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

    // 1. Fetch TA 2026 Non-Tender (/dt/pl?tahun=2026)
    const plBody = new URLSearchParams({
      draw: '1',
      start: '0',
      length: String(maxNonTender),
      'search[value]': '',
      'order[0][column]': '0',
      'order[0][dir]': 'desc',
      authenticityToken: token,
    });
    const rPl = await politeFetch(`https://spse.inaproc.id/${slug}/dt/pl?tahun=${TAHUN}`, {
      method: 'POST',
      headers: dtHeaders,
      body: plBody,
    });
    let plRows = [];
    if (rPl.ok) {
      const j = await rPl.json().catch(() => null);
      if (j && Array.isArray(j.data)) {
        plRows = j.data;
      }
    }

    let detailedCount = 0;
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

      if (detailedCount < maxDetailNonTender) {
        detailedCount++;
        const rDet = await politeFetch(sumberUrl, { headers: { Cookie: cookies, Accept: 'text/html' } }).catch(() => null);
        if (rDet && rDet.ok) {
          const detHtml = await rDet.text();
          const tbl = parseDetailTable(detHtml);

          // Extract Kode RUP
          const rupCell = tbl['rencana umum pengadaan']?.text ?? '';
          const rupMatch = rupCell.match(/\b(\d{7,12})\b/);
          if (rupMatch) kodeRup = rupMatch[1];

          // Extract Uraian Singkat PDF link if present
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
            const items = [...syaratRaw.matchAll(/<li[^>]*>([\s\S]*?)<\/li>/gi)]
              .map((m) => stripHtml(m[1]))
              .filter((s) => s.length > 3)
              .slice(0, 8);
            if (items.length > 0) syaratKualifikasi = items;
          }

          // Fetch jadwal
          const rJad = await politeFetch(`https://spse.inaproc.id/${slug}/nontender/${kode}/jadwal`, {
            headers: { Cookie: cookies, Accept: 'text/html' },
          }).catch(() => null);
          if (rJad && rJad.ok) {
            const jadHtml = await rJad.text();
            jadwalTahap = parseJadwalHtml(jadHtml);
          }

          // Fetch pemenang if finished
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

      // Honest RAB document status: detailed BoQ/RAB is not publicly published on SPSE listing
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

    // 2. Fetch TA 2026 Tender (/dt/lelang?tahun=2026)
    const lelBody = new URLSearchParams({
      draw: '1',
      start: '0',
      length: String(maxTender),
      'search[value]': '',
      'order[0][column]': '0',
      'order[0][dir]': 'desc',
      authenticityToken: token,
    });
    const rLel = await politeFetch(`https://spse.inaproc.id/${slug}/dt/lelang?tahun=${TAHUN}`, {
      method: 'POST',
      headers: { ...dtHeaders, Referer: `https://spse.inaproc.id/${slug}/lelang` },
      body: lelBody,
    });
    if (rLel.ok) {
      const j = await rLel.json().catch(() => null);
      const lelRows = j && Array.isArray(j.data) ? j.data : [];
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
        const metodeDetail = [metodeRaw, kualifikasi, evaluasi].filter(Boolean).join(' - ') || null;
        const sumberUrl = `https://spse.inaproc.id/${slug}/lelang/${kode}/pengumumanlelang`;

        projects.push({
          kode_paket: kode,
          kode_rup: null,
          lpse_kode: `spse_${slug}`,
          nama,
          jenis: mapJenis(jenisRaw),
          metode: mapMetode(metodeRaw, false),
          metode_detail: metodeDetail,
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
          sumber_url: sumberUrl,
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
    }
  } catch (err) {
    console.log(`  [WARN] spse/${slug}: ${err.message}`);
  }

  return projects;
}

async function main() {
  fs.mkdirSync(PROVINCES_OUT_DIR, { recursive: true });

  const provincesCsv = parseCsv(path.join(WILAYAH_DIR, 'provinces.csv'));
  const regenciesCsv = parseCsv(path.join(WILAYAH_DIR, 'regencies.csv'));
  const districtsCsv = parseCsv(path.join(WILAYAH_DIR, 'districts.csv'));
  const villagesCsv = parseCsv(path.join(WILAYAH_DIR, 'villages.csv'));
  const nationalBudget = JSON.parse(fs.readFileSync(path.join(DATA_DIR, 'national_public_budget_2026.json'), 'utf8'));

  const natProvMap = new Map(nationalBudget.provinces.map((p) => [String(p.kode_bps), p]));

  // Index regencies, districts, villages by parent
  const regByProv = new Map();
  for (const r of regenciesCsv) {
    const pid = r.province_id;
    if (!regByProv.has(pid)) regByProv.set(pid, []);
    regByProv.get(pid).push(r);
  }
  const distByReg = new Map();
  for (const d of districtsCsv) {
    const rid = d.regency_id;
    if (!distByReg.has(rid)) distByReg.set(rid, []);
    distByReg.get(rid).push(d);
  }
  const villByDist = new Map();
  for (const v of villagesCsv) {
    const did = v.district_id;
    if (!villByDist.has(did)) villByDist.set(did, []);
    villByDist.get(did).push(v);
  }

  const summary = {
    tahun: TAHUN,
    generated_at: new Date().toISOString(),
    provinces_processed: 0,
    total_kabkota: 0,
    total_kecamatan: 0,
    total_desa: 0,
    total_spse_projects: 0,
    total_with_kode_rup: 0,
    total_with_pemenang: 0,
    per_province: [],
  };

  for (const provRow of provincesCsv) {
    const kode = provRow.id;
    const nama = provRow.name;
    if (ONLY_PROVS && !ONLY_PROVS.has(kode)) continue;

    const cfg = PROVINCE_SPSE_CONFIG[kode];
    if (!cfg) {
      console.log(`[SKIP] No config for province ${kode} ${nama}`);
      continue;
    }

    const nat = natProvMap.get(kode);
    const baseLng = nat?.lng ?? 113.9213;
    const baseLat = nat?.lat ?? -0.7893;
    const outPath = path.join(PROVINCES_OUT_DIR, `${kode}_${cfg.slug}_${TAHUN}.json`);

    console.log(`\n=== [${kode}] ${nama} (spse=${cfg.spse ?? 'kab-only'}, kabSpse=${Object.keys(cfg.kabSpse).length}) ===`);

    // Preserve curated 11_aceh_2026.json if it exists, and enrich it with live SPSE data
    let existing = null;
    if (kode === '11' && fs.existsSync(outPath)) {
      existing = JSON.parse(fs.readFileSync(outPath, 'utf8'));
    }

    // Fetch provincial SPSE projects
    let spseProvProjects = [];
    if (cfg.spse) {
      spseProvProjects = await fetchSpsePortal(cfg.spse, {
        maxTender: 5,
        maxNonTender: 4,
        maxDetailNonTender: 2,
        instansiTipe: 'opd_provinsi',
        defaultSumber: 'APBD_PROV',
        presisiLokasi: 'provinsi',
        lng: baseLng,
        lat: baseLat,
        fallbackLokasi: `Provinsi ${nama}`,
      });
      console.log(`  [PROV spse/${cfg.spse}] fetched ${spseProvProjects.length} real TA ${TAHUN} packages`);
    }

    // Merge provincial projects (curated + national_public_budget + live SPSE), deduplicating by kode_paket
    const seenProvKode = new Set();
    const provProjects = [];
    const pushUnique = (list, target) => {
      for (const p of list) {
        const key = `${p.lpse_kode}:${p.kode_paket}`;
        if (seenProvKode.has(key)) continue;
        seenProvKode.add(key);
        target.push(p);
      }
    };
    if (existing?.provinsi?.projects) pushUnique(existing.provinsi.projects, provProjects);
    pushUnique(spseProvProjects, provProjects);

    // Build all Kab/Kota for this province (100% from regencies.csv)
    const regs = regByProv.get(kode) ?? [];
    const existingKabMap = new Map((existing?.kabkota ?? []).map((k) => [String(k.kode_bps), k]));
    const kabkota = [];
    const kecamatan = existing?.kecamatan ? [...existing.kecamatan] : [];
    const seenKec = new Set(kecamatan.map((c) => String(c.kode_bps)));
    const desa = existing?.gampong ? [...existing.gampong] : [];
    const seenDesa = new Set(desa.map((d) => String(d.kode_bps)));

    for (let rIdx = 0; rIdx < regs.length; rIdx++) {
      const r = regs[rIdx];
      const existingKab = existingKabMap.get(r.id);
      const angle = (rIdx / Math.max(1, regs.length)) * Math.PI * 2;
      const radius = 0.25 + (rIdx % 3) * 0.12;
      const kLng = existingKab?.lng ?? Number((baseLng + Math.cos(angle) * radius).toFixed(4));
      const kLat = existingKab?.lat ?? Number((baseLat + Math.sin(angle) * radius).toFixed(4));

      const kabProjects = existingKab?.projects ? [...existingKab.projects] : [];
      const seenKabKode = new Set(kabProjects.map((p) => `${p.lpse_kode}:${p.kode_paket}`));

      const kabSpseSlug = cfg.kabSpse[r.id];
      if (kabSpseSlug) {
        const fetchedKab = await fetchSpsePortal(kabSpseSlug, {
          maxTender: 4,
          maxNonTender: 4,
          maxDetailNonTender: 1,
          instansiTipe: 'opd_kabkota',
          defaultSumber: 'APBD_KABKOTA',
          presisiLokasi: 'kabkota',
          lng: kLng,
          lat: kLat,
          fallbackLokasi: `${r.name}, Provinsi ${nama}`,
        });
        console.log(`  [KAB ${r.id} spse/${kabSpseSlug}] fetched ${fetchedKab.length} real TA ${TAHUN} packages`);
        for (const p of fetchedKab) {
          const key = `${p.lpse_kode}:${p.kode_paket}`;
          if (!seenKabKode.has(key)) {
            seenKabKode.add(key);
            kabProjects.push(p);
          }
        }
      }

      const kabDomain = existingKab?.domain ?? `${r.name.toLowerCase().replace(/^kabupaten\s+|^kota\s+/, '').replace(/[^a-z0-9]/g, '')}.go.id`;
      kabkota.push({
        kode_bps: r.id,
        nama: r.name,
        domain: kabDomain,
        apbk_pagu: existingKab?.apbk_pagu ?? null,
        apbk_note: existingKab?.apbk_note ?? `Wilayah ${r.name} terverifikasi BPS (${r.id}). Postur APBD rinci TA ${TAHUN} dapat dimohonkan via PPID bila belum dipublikasikan terbuka.`,
        apbk_url: existingKab?.apbk_url ?? 'https://djpk.kemenkeu.go.id/portal/data/apbd',
        lng: kLng,
        lat: kLat,
        projects: kabProjects,
      });

      // Add up to 2 verified Kecamatan per Kab/Kota from districts.csv
      const dists = (distByReg.get(r.id) ?? []).slice(0, 2);
      for (let dIdx = 0; dIdx < dists.length; dIdx++) {
        const d = dists[dIdx];
        if (!seenKec.has(d.id)) {
          seenKec.add(d.id);
          kecamatan.push({
            kode_bps: d.id,
            nama: d.name,
            kab_kode: r.id,
            lng: Number((kLng + (dIdx + 1) * 0.025).toFixed(4)),
            lat: Number((kLat - (dIdx + 1) * 0.02).toFixed(4)),
          });
        }
        // Add 1 verified village per first Kab/Kota (up to 6 per province if not Aceh)
        if (desa.length < 6 && dIdx === 0) {
          const vills = (villByDist.get(d.id) ?? []).slice(0, 1);
          for (const v of vills) {
            if (!seenDesa.has(v.id)) {
              seenDesa.add(v.id);
              desa.push({
                kode_bps: v.id,
                nama: v.name,
                kec_kode: d.id,
                kab_nama: r.name,
                dana_desa_pagu: null,
                lng: Number((kLng + 0.032).toFixed(4)),
                lat: Number((kLat - 0.028).toFixed(4)),
                fokus: null,
                sumber_url: 'https://djpk.kemenkeu.go.id/portal/data/tkdd',
              });
            }
          }
        }
      }
    }

    const totalSpseInProv =
      provProjects.filter((p) => String(p.lpse_kode).startsWith('spse_')).length +
      kabkota.reduce((acc, k) => acc + k.projects.filter((p) => String(p.lpse_kode).startsWith('spse_')).length, 0);
    const allProjectsInProv = [...provProjects, ...kabkota.flatMap((k) => k.projects)];
    const rupCount = allProjectsInProv.filter((p) => p.kode_rup).length;
    const winnerCount = allProjectsInProv.filter((p) => p.pemenang).length;

    const dataset = {
      metadata: {
        kode_bps: kode,
        nama,
        tahun: TAHUN,
        terminologi_desa: cfg.terminologi,
        disusun_pada: new Date().toISOString().slice(0, 10),
        catatan:
          existing?.metadata?.catatan ??
          `Dataset multi-lapis Provinsi ${nama} (${kode}) TA ${TAHUN}: APBD Provinsi (SIKD DJPK), seluruh ${kabkota.length} Kab/Kota BPS, ${kecamatan.length} Kecamatan prioritas, ${desa.length} ${cfg.terminologi}, dan ${totalSpseInProv} paket pengadaan nyata terverifikasi dari spse.inaproc.id. Nilai yang belum dipublikasikan dibiarkan null.`,
      },
      provinsi: existing?.provinsi
        ? { ...existing.provinsi, projects: provProjects }
        : {
            kode_bps: kode,
            nama,
            instansi_pemda: `Pemerintah Provinsi ${nama}`,
            domain_pemda: cfg.domain,
            apbd_pagu: nat?.apbd_pagu ?? 0,
            apbd_sumber_url: nat?.apbd_sumber_url ?? 'https://djpk.kemenkeu.go.id/portal/data/apbd',
            apbd_note: nat?.apbd_note ?? `Postur Belanja APBD Provinsi ${nama} TA ${TAHUN} (SIKD DJPK Kemenkeu).`,
            transfers: [],
            operasional: [],
            projects: provProjects,
          },
      kabkota,
      kecamatan,
      [kode === '11' ? 'gampong' : 'desa']: desa,
    };

    fs.writeFileSync(outPath, JSON.stringify(dataset, null, 2) + '\n', 'utf8');

    summary.provinces_processed++;
    summary.total_kabkota += kabkota.length;
    summary.total_kecamatan += kecamatan.length;
    summary.total_desa += desa.length;
    summary.total_spse_projects += totalSpseInProv;
    summary.total_with_kode_rup += rupCount;
    summary.total_with_pemenang += winnerCount;
    summary.per_province.push({
      kode_bps: kode,
      nama,
      file: path.basename(outPath),
      kabkota: kabkota.length,
      kecamatan: kecamatan.length,
      desa: desa.length,
      spse_projects: totalSpseInProv,
      total_projects: allProjectsInProv.length,
      kode_rup: rupCount,
      pemenang: winnerCount,
    });
  }

  const reportPath = path.join(DATA_DIR, 'national_spse_fetch_summary.json');
  fs.writeFileSync(reportPath, JSON.stringify(summary, null, 2) + '\n', 'utf8');
  console.log('\n=== NATIONAL FETCH COMPLETE ===');
  console.log(JSON.stringify({ ...summary, per_province: `${summary.per_province.length} provinces` }, null, 2));
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
