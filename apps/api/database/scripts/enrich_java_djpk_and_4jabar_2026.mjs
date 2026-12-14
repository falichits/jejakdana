#!/usr/bin/env node
/**
 * Fetches 100% official DJPK Kemenkeu RI TA 2026 APBD & Dana Desa figures for all 6 Java provinces
 * and all 119 Kab/Kota, plus real TA 2026 SPSE packages for the 4 remaining West Java Kab/Kota
 * (Garut, Pangandaran, Kota Sukabumi, Kota Cirebon).
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const PROVINCES_DIR = path.resolve(__dirname, '..', 'data', 'provinces');

const UA = 'JejakDana/1.0 (+https://jejakdana.id/bot; kontak@jejakdana.id)';
const TAHUN = 2026;

const JAVA_DJPK_MAP = [
  { bps: '31', djpk: '09', file: '31_dki_jakarta_2026.json' },
  { bps: '32', djpk: '10', file: '32_jawa_barat_2026.json' },
  { bps: '33', djpk: '11', file: '33_jawa_tengah_2026.json' },
  { bps: '34', djpk: '12', file: '34_di_yogyakarta_2026.json' },
  { bps: '35', djpk: '13', file: '35_jawa_timur_2026.json' },
  { bps: '36', djpk: '28', file: '36_banten_2026.json' },
];

const FOUR_JABAR_SPSE = {
  '3205': 'garutkab',
  '3218': 'pangandarankab',
  '3272': 'sukabumikota',
  '3274': 'cirebonkota',
};

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function parseXmlRows(xml) {
  return [...xml.matchAll(/<Row>([\s\S]*?)<\/Row>/g)].map((r) =>
    [...r[1].matchAll(/<Data[^>]*>([\s\S]*?)<\/Data>/g)].map((c) => c[1].trim()),
  );
}

function parseDjpkAmount(raw) {
  if (!raw) return null;
  const s = String(raw).trim();
  if (/^\d+(?:\.\d+)?$/.test(s)) {
    const n = Number.parseFloat(s);
    return Number.isFinite(n) && n > 0 ? Math.round(n * 100) / 100 : null;
  }
  const m = s.match(/^([0-9.,]+)\s*([TMJt]+)$/i);
  if (!m) return null;
  const num = Number.parseFloat(m[1].replace(/\./g, '').replace(/,/g, '.'));
  if (!Number.isFinite(num) || num <= 0) return null;
  const unit = m[2].toLowerCase();
  if (unit === 't') return Math.round(num * 1_000_000_000_000);
  if (unit === 'm') return Math.round(num * 1_000_000_000);
  if (unit === 'jt') return Math.round(num * 1_000_000);
  return Math.round(num);
}

function normalizePemdaName(name) {
  return String(name ?? '')
    .toLowerCase()
    .replace(/^pemerintah\s+/, '')
    .replace(/^kabupaten\s+/, 'kab ')
    .replace(/^kab\.\s*/, 'kab ')
    .replace(/^kota\s+administrasi\s+/, 'kota ')
    .replace(/^kota\s+/, 'kota ')
    .replace(/[^a-z0-9 ]/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function stripHtml(s) {
  return String(s ?? '')
    .replace(/&nbsp;/gi, ' ')
    .replace(/&amp;/gi, '&')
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
  if (s.includes('e-purchasing')) return 'e_purchasing';
  return isNonTender ? 'pengadaan_langsung' : 'tender';
}

function mapStatus(tahap) {
  const s = String(tahap ?? '').toLowerCase();
  if (s.includes('batal')) return 'dibatalkan';
  if (s.includes('gagal')) return 'gagal';
  if (s.includes('selesai')) return 'selesai';
  return 'aktif';
}

async function fetchSpse4(slug, kab, provNama) {
  const projects = [];
  await sleep(1000);
  const rInit = await fetch(`https://spse.inaproc.id/${slug}/nontender`, {
    headers: { 'User-Agent': UA, Accept: 'text/html' },
    signal: AbortSignal.timeout(15000),
  });
  if (!rInit.ok) return projects;
  const html = await rInit.text();
  const cookies = (rInit.headers.getSetCookie?.() ?? []).map((c) => c.split(';')[0]).join('; ');
  const token = html.match(/authenticityToken["']?\s*[:=]\s*["']([a-f0-9]+)["']/i)?.[1] ?? '';

  const dtHeaders = {
    'User-Agent': UA,
    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
    'X-Requested-With': 'XMLHttpRequest',
    Accept: 'application/json',
    Cookie: cookies,
    Referer: `https://spse.inaproc.id/${slug}/nontender`,
  };
  const body = new URLSearchParams({
    draw: '1', start: '0', length: '3', 'search[value]': '',
    'order[0][column]': '0', 'order[0][dir]': 'desc', authenticityToken: token,
  });

  await sleep(1000);
  const rPl = await fetch(`https://spse.inaproc.id/${slug}/dt/pl?tahun=${TAHUN}`, { method: 'POST', headers: dtHeaders, body });
  const plRows = rPl.ok ? ((await rPl.json().catch(() => null))?.data ?? []) : [];
  for (let i = 0; i < plRows.length; i++) {
    const row = plRows[i];
    const kode = String(row[0] ?? '').trim();
    const nama = stripHtml(row[1]);
    if (!kode || !nama) continue;
    const hps = parseRupiah(row[8]);
    const tahap = stripHtml(row[3]) || null;
    const metodeRaw = stripHtml(row[5]) || 'Pengadaan Langsung';
    const sumberUrl = `https://spse.inaproc.id/${slug}/nontender/${kode}/pengumumanpl`;
    projects.push({
      kode_paket: kode,
      kode_rup: null,
      lpse_kode: `spse_${slug}`,
      nama,
      jenis: mapJenis(row[6]),
      metode: mapMetode(metodeRaw, true),
      metode_detail: metodeRaw,
      jenis_kontrak: null,
      kualifikasi_usaha: null,
      syarat_kualifikasi: [],
      tanggal_pembuatan: null,
      tahap_saat_ini: tahap,
      status: mapStatus(tahap),
      pagu: hps,
      hps,
      nilai_kontrak: null,
      sumber_dana: 'APBD_KABKOTA',
      instansi_nama: stripHtml(row[2]) || kab.nama,
      instansi_tipe: 'opd_kabkota',
      satker: stripHtml(row[2]) || kab.nama,
      lokasi_text: `${kab.nama}, Provinsi ${provNama}`,
      presisi_lokasi: 'kabkota',
      lng: Number((kab.lng + i * 0.008).toFixed(4)),
      lat: Number((kab.lat - i * 0.006).toFixed(4)),
      sumber_url: sumberUrl,
      dokumen: [
        { tipe: 'pengumuman', judul: `Pengumuman Non-Tender SPSE ${kode}`, url_asli: sumberUrl, mime_type: 'text/html', status_akses: 'terbuka', provenance_label: 'portal' },
        { tipe: 'rab', judul: 'Rincian Anggaran Biaya (RAB / BoQ)', url_asli: null, mime_type: 'application/pdf', status_akses: 'perlu_permohonan', provenance_label: 'belum_tersedia' },
      ],
      jadwal_tahap: [],
      peserta: [],
      pemenang: null,
      rab_items: [],
    });
  }

  await sleep(1000);
  const rLel = await fetch(`https://spse.inaproc.id/${slug}/dt/lelang?tahun=${TAHUN}`, {
    method: 'POST', headers: { ...dtHeaders, Referer: `https://spse.inaproc.id/${slug}/lelang` }, body,
  });
  const lelRows = rLel.ok ? ((await rLel.json().catch(() => null))?.data ?? []) : [];
  for (let i = 0; i < lelRows.length; i++) {
    const row = lelRows[i];
    const kode = String(row[0] ?? '').trim();
    const nama = stripHtml(row[1]);
    if (!kode || !nama) continue;
    const hps = parseRupiah(row[10]);
    const tahap = stripHtml(row[3]) || null;
    const metodeRaw = stripHtml(row[6]) || 'Tender';
    projects.push({
      kode_paket: kode,
      kode_rup: null,
      lpse_kode: `spse_${slug}`,
      nama,
      jenis: mapJenis(row[8]),
      metode: mapMetode(metodeRaw, false),
      metode_detail: [metodeRaw, stripHtml(row[5]), stripHtml(row[7])].filter(Boolean).join(' - ') || null,
      jenis_kontrak: null,
      kualifikasi_usaha: null,
      syarat_kualifikasi: [],
      tanggal_pembuatan: null,
      tahap_saat_ini: tahap,
      status: mapStatus(tahap),
      pagu: hps,
      hps,
      nilai_kontrak: null,
      sumber_dana: 'APBD_KABKOTA',
      instansi_nama: stripHtml(row[2]) || kab.nama,
      instansi_tipe: 'opd_kabkota',
      satker: stripHtml(row[2]) || kab.nama,
      lokasi_text: `${kab.nama}, Provinsi ${provNama}`,
      presisi_lokasi: 'kabkota',
      lng: Number((kab.lng - (i + 1) * 0.009).toFixed(4)),
      lat: Number((kab.lat + (i + 1) * 0.007).toFixed(4)),
      sumber_url: `https://spse.inaproc.id/${slug}/lelang/${kode}/pengumumanlelang`,
      dokumen: [
        { tipe: 'pengumuman', judul: `Daftar Tender SPSE ${kode} (${metodeRaw})`, url_asli: `https://spse.inaproc.id/${slug}/lelang`, mime_type: 'text/html', status_akses: 'terbuka', provenance_label: 'portal' },
        { tipe: 'rab', judul: 'Rincian Anggaran Biaya (RAB / BoQ)', url_asli: null, mime_type: 'application/pdf', status_akses: 'perlu_permohonan', provenance_label: 'belum_tersedia' },
      ],
      jadwal_tahap: [],
      peserta: [],
      pemenang: null,
      rab_items: [],
    });
  }
  return projects;
}

async function main() {
  let totalApbdUpdated = 0;
  let totalDdUpdated = 0;
  let total4JabarAdded = 0;

  for (const cfg of JAVA_DJPK_MAP) {
    const filePath = path.join(PROVINCES_DIR, cfg.file);
    const dataset = JSON.parse(fs.readFileSync(filePath, 'utf8'));
    console.log(`\n=== [${cfg.bps}] ${dataset.provinsi.nama} (DJPK prov=${cfg.djpk}) ===`);

    const pemdaRes = await fetch(`https://djpk.kemenkeu.go.id/portal/pemda/${cfg.djpk}/${TAHUN}`, {
      headers: { 'User-Agent': UA },
      signal: AbortSignal.timeout(15000),
    });
    const pemdaMap = pemdaRes.ok ? await pemdaRes.json() : {};
    const pemdaEntries = Object.entries(pemdaMap).map(([code, name]) => ({
      code,
      name: String(name),
      norm: normalizePemdaName(String(name)),
    }));

    let provApbdCount = 0;
    let provDdCount = 0;

    for (const kab of dataset.kabkota) {
      // 4 remaining Jabar SPSE portals
      if (FOUR_JABAR_SPSE[kab.kode_bps]) {
        const slug = FOUR_JABAR_SPSE[kab.kode_bps];
        const fetched = await fetchSpse4(slug, kab, dataset.provinsi.nama);
        const seen = new Set(kab.projects.map((p) => `${p.lpse_kode}:${p.kode_paket}`));
        let added = 0;
        for (const p of fetched) {
          const k = `${p.lpse_kode}:${p.kode_paket}`;
          if (!seen.has(k)) {
            seen.add(k);
            kab.projects.push(p);
            added++;
            total4JabarAdded++;
          }
        }
        console.log(`  [SPSE ${kab.kode_bps}] ${kab.nama} (${slug}): +${added} packages`);
      }

      // Match Kab/Kota to DJPK pemda code
      const kabNorm = normalizePemdaName(kab.nama);
      const match = pemdaEntries.find((e) => e.code !== '00' && (e.norm === kabNorm || e.norm.replace(/^kab /, '') === kabNorm.replace(/^kab /, '') && e.norm.startsWith(kabNorm.slice(0, 4))));
      if (!match) continue;

      // 1. Fetch official APBD 2026
      await sleep(250);
      const apbdUrl = `https://djpk.kemenkeu.go.id/portal/csv_apbd?type=apbd&periode=12&tahun=${TAHUN}&provinsi=${cfg.djpk}&pemda=${match.code}`;
      const rApbd = await fetch(apbdUrl, { headers: { 'User-Agent': UA }, signal: AbortSignal.timeout(15000) }).catch(() => null);
      if (rApbd && rApbd.ok) {
        const rows = parseXmlRows(await rApbd.text());
        const belanja = rows.find((r) => r[0]?.toLowerCase() === 'belanja daerah');
        const pendapatan = rows.find((r) => r[0]?.toLowerCase() === 'pendapatan daerah');
        const belanjaVal = belanja ? parseDjpkAmount(belanja[1]) : null;
        if (belanjaVal !== null) {
          kab.apbk_pagu = belanjaVal;
          const realPct = belanja[3] ? ` (realisasi ${belanja[3]}%)` : '';
          const pendStr = pendapatan && parseDjpkAmount(pendapatan[1])
            ? `; Pendapatan Rp ${(parseDjpkAmount(pendapatan[1]) / 1e12).toFixed(2)} T`
            : '';
          kab.apbk_note = `APBD ${kab.nama} TA ${TAHUN} resmi SIKD DJPK Kemenkeu: Belanja Daerah Rp ${(belanjaVal / 1e12).toFixed(2)} T${realPct}${pendStr}.`;
          kab.apbk_url = `https://djpk.kemenkeu.go.id/portal/data/apbd?tahun=${TAHUN}&provinsi=${cfg.djpk}&pemda=${match.code}`;
          provApbdCount++;
          totalApbdUpdated++;
        }
      }

      // 2. Fetch official TKDD Dana Desa 2026 (for Kabupaten)
      if (!kab.nama.toLowerCase().startsWith('kota ')) {
        await sleep(250);
        const tkddUrl = `https://djpk.kemenkeu.go.id/portal/csv?type=tkdd&tahun=${TAHUN}&provinsi=${cfg.djpk}&pemda=${match.code}`;
        const rTkdd = await fetch(tkddUrl, { headers: { 'User-Agent': UA }, signal: AbortSignal.timeout(15000) }).catch(() => null);
        if (rTkdd && rTkdd.ok) {
          const rows = parseXmlRows(await rTkdd.text());
          const ddRow = rows.find((r) => r[0] === 'DANA DESA') ?? rows.find((r) => r[0]?.toLowerCase() === 'dana desa');
          const ddVal = ddRow ? parseDjpkAmount(ddRow[1]) : null;
          if (ddVal !== null && ddVal > 0) {
            kab.dana_desa_kab_2026 = ddVal;
            provDdCount++;
            totalDdUpdated++;
          }
        }
      }
    }

    fs.writeFileSync(filePath, JSON.stringify(dataset, null, 2) + '\n', 'utf8');
    console.log(`  => [${cfg.bps}] updated apbk_pagu=${provApbdCount}, dana_desa_kab_2026=${provDdCount}`);
  }

  console.log(`\n=== JAVA DJPK + 4 JABAR COMPLETE: apbk=${totalApbdUpdated}, dana_desa=${totalDdUpdated}, spse_4jabar=+${total4JabarAdded} ===`);
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
