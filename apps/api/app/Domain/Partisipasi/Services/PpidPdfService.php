<?php

declare(strict_types=1);

namespace App\Domain\Partisipasi\Services;

use App\Domain\Partisipasi\Models\PermintaanInformasi;
use Barryvdh\DomPDF\Facade\Pdf;

class PpidPdfService
{
    public function renderPermohonanPdf(PermintaanInformasi $ppid): string
    {
        $ppid->loadMissing(['instansi', 'paket']);
        $instansi = e((string) ($ppid->instansi?->nama ?? 'Pejabat Pengelola Informasi dan Dokumentasi (PPID)'));
        $paketLine = $ppid->paket !== null
            ? e("{$ppid->paket->nama} (Kode Paket: {$ppid->paket->kode_paket}, TA {$ppid->paket->tahun})")
            : 'Informasi Anggaran dan Pengadaan Publik';
        $docs = is_array($ppid->dokumen_diminta) ? $ppid->dokumen_diminta : [];
        $docListHtml = '';
        foreach ($docs as $doc) {
            $docListHtml .= '<li>'.e((string) $doc).'</li>';
        }
        $isi = nl2br(e((string) $ppid->isi_permintaan));
        $tanggal = $ppid->tanggal_kirim?->format('d F Y') ?? now('Asia/Jakarta')->format('d F Y');
        $tenggat = $ppid->tenggat_awal?->format('d F Y') ?? '10 hari kerja sejak diterima';
        $bukti = e((string) $ppid->hash_bukti);

        $html = <<<HTML
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 11px; line-height: 1.5; color: #111827; }
  h1 { font-size: 14px; text-align: center; text-transform: uppercase; margin-bottom: 4px; }
  .sub { text-align: center; font-size: 10px; color: #4b5563; margin-bottom: 18px; }
  .box { border: 1px solid #cbd5e1; padding: 10px; margin: 10px 0; background: #f8fafc; }
  .meta { font-size: 9px; color: #64748b; margin-top: 24px; border-top: 1px solid #e2e8f0; padding-top: 8px; }
</style>
</head>
<body>
  <h1>Surat Permohonan Informasi Publik</h1>
  <div class="sub">Berdasarkan Undang-Undang Nomor 14 Tahun 2008 tentang Keterbukaan Informasi Publik (KIP)</div>
  <p>Tanggal: {$tanggal}</p>
  <p>Kepada Yth.<br><strong>Pejabat Pengelola Informasi dan Dokumentasi (PPID)</strong><br>{$instansi}</p>
  <p>Dengan hormat,</p>
  <p>Melalui surat ini, kami mengajukan permohonan akses informasi publik terkait:</p>
  <div class="box"><strong>Objek Informasi:</strong><br>{$paketLine}</div>
  <p><strong>Dokumen yang Dimohonkan:</strong></p>
  <ul>{$docListHtml}</ul>
  <p><strong>Rincian Permohonan:</strong></p>
  <p>{$isi}</p>
  <p>Sesuai Pasal 22 ayat (7) UU No. 14 Tahun 2008 tentang KIP, kami berharap memperoleh tanggapan tertulis paling lambat 10 (sepuluh) hari kerja sejak permohonan ini diterima (estimasi tenggat: <strong>{$tenggat}</strong>).</p>
  <p>Hormat kami,<br><br><br>Pemohon Informasi Publik</p>
  <div class="meta">Dihasilkan secara netral melalui JejakDana | ID Permohonan: {$ppid->public_id} | SHA-256 Bukti: {$bukti}</div>
</body>
</html>
HTML;

        return Pdf::loadHTML($html)->setPaper('a4', 'portrait')->output();
    }

    public function renderKeberatanPdf(PermintaanInformasi $ppid): string
    {
        $ppid->loadMissing(['instansi', 'paket']);
        $instansi = e((string) ($ppid->instansi?->nama ?? 'Atasan PPID Instansi Terkait'));
        $tanggalKirim = $ppid->tanggal_kirim?->format('d F Y') ?? '-';
        $tenggatAwal = $ppid->tenggat_awal?->format('d F Y') ?? '-';
        $isi = nl2br(e((string) $ppid->isi_permintaan));
        $bukti = e((string) $ppid->hash_bukti);

        $html = <<<HTML
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 11px; line-height: 1.5; color: #111827; }
  h1 { font-size: 14px; text-align: center; text-transform: uppercase; margin-bottom: 4px; }
  .sub { text-align: center; font-size: 10px; color: #4b5563; margin-bottom: 18px; }
  .box { border: 1px solid #cbd5e1; padding: 10px; margin: 10px 0; background: #f8fafc; }
  .meta { font-size: 9px; color: #64748b; margin-top: 24px; border-top: 1px solid #e2e8f0; padding-top: 8px; }
</style>
</head>
<body>
  <h1>Surat Pengajuan Keberatan Informasi Publik</h1>
  <div class="sub">Berdasarkan Pasal 35 Undang-Undang Nomor 14 Tahun 2008 tentang Keterbukaan Informasi Publik (KIP)</div>
  <p>Kepada Yth.<br><strong>Atasan Pejabat Pengelola Informasi dan Dokumentasi (Atasan PPID)</strong><br>{$instansi}</p>
  <p>Dengan hormat,</p>
  <p>Sehubungan dengan permohonan informasi publik yang telah kami kirimkan pada tanggal <strong>{$tanggalKirim}</strong> dengan tenggat tanggapan awal <strong>{$tenggatAwal}</strong> dan hingga saat ini belum terpenuhi sebagaimana mestinya, kami mengajukan <strong>Keberatan Tertulis</strong> sesuai Pasal 35 UU No. 14 Tahun 2008.</p>
  <div class="box"><strong>Ringkasan Permohonan Awal:</strong><br>{$isi}</div>
  <p>Sesuai Pasal 36 ayat (2) UU KIP, Atasan PPID wajib memberikan tanggapan atas keberatan ini paling lambat 30 (tiga puluh) hari kerja sejak diterimanya keberatan secara tertulis.</p>
  <p>Hormat kami,<br><br><br>Pemohon Informasi Publik</p>
  <div class="meta">Dihasilkan secara netral melalui JejakDana | ID Permohonan: {$ppid->public_id} | SHA-256 Bukti: {$bukti}</div>
</body>
</html>
HTML;

        return Pdf::loadHTML($html)->setPaper('a4', 'portrait')->output();
    }
}
