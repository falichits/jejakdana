<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Services;

use App\Domain\Anggaran\Models\SumberDana;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Wilayah\Models\Wilayah;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

class PaketNormalizer
{
    /**
     * Indonesian month names to numeric month strings.
     *
     * @var array<string, string>
     */
    private const INDONESIAN_MONTHS = [
        'januari' => '01',
        'jan' => '01',
        'februari' => '02',
        'feb' => '02',
        'maret' => '03',
        'mar' => '03',
        'april' => '04',
        'apr' => '04',
        'mei' => '05',
        'may' => '05',
        'juni' => '06',
        'jun' => '06',
        'juli' => '07',
        'jul' => '07',
        'agustus' => '08',
        'agu' => '08',
        'agt' => '08',
        'aug' => '08',
        'september' => '09',
        'sep' => '09',
        'sept' => '09',
        'oktober' => '10',
        'okt' => '10',
        'oct' => '10',
        'november' => '11',
        'nopember' => '11',
        'nov' => '11',
        'nop' => '11',
        'desember' => '12',
        'des' => '12',
        'dec' => '12',
    ];

    /**
     * Normalize raw procurement fields into validated schema values, resolved references, and a deterministic hash.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public function normalize(array $raw, string $lpseKode): array
    {
        $cleanLpseKode = $this->cleanString($lpseKode);
        $kodePaket = $this->cleanString($raw['kode_paket'] ?? null);
        $nama = $this->cleanString($raw['nama'] ?? null);
        $sumberUrl = $this->cleanString($raw['sumber_url'] ?? null);

        if ($cleanLpseKode === null || $kodePaket === null || $nama === null || $sumberUrl === null) {
            throw new InvalidArgumentException('Required procurement fields [lpse_kode, kode_paket, nama, sumber_url] must be non-empty.');
        }

        $cleanLpseKode = $this->limitLength($cleanLpseKode, 20);
        $kodePaket = $this->limitLength($kodePaket, 40);

        $tahun = $this->resolveTahun($raw['tahun'] ?? null, $raw['jadwal_mulai'] ?? null);
        $jenis = $this->mapJenisPaket($this->cleanString($raw['jenis'] ?? null));
        $metode = $this->mapMetodePengadaan($this->cleanString($raw['metode'] ?? null));
        $status = $this->mapStatusPaket($this->cleanString($raw['status'] ?? null));
        $provenanceLabel = $this->mapProvenanceLabel($this->cleanString($raw['provenance_label'] ?? null));

        $pagu = RupiahParser::parse($this->stringOrNull($raw['pagu'] ?? null));
        $hps = RupiahParser::parse($this->stringOrNull($raw['hps'] ?? null));
        $nilaiKontrak = RupiahParser::parse($this->stringOrNull($raw['nilai_kontrak'] ?? null));

        $satkerRaw = $this->cleanString($raw['satker'] ?? null);
        $satker = $satkerRaw !== null ? $this->limitLength($satkerRaw, 255) : null;
        $instansiRaw = $this->cleanString($raw['instansi'] ?? null);
        $instansiNama = $this->limitLength($satker ?? $instansiRaw ?? ('Instansi '.$cleanLpseKode), 255);
        $instansiNamaNormalized = $this->limitLength($this->normalizeEntityName($instansiNama), 255);
        $instansiTipe = $this->inferInstansiTipe($instansiNamaNormalized);

        $ppkSource = $this->cleanString($raw['ppk'] ?? ($raw['ppk_nama'] ?? null));
        $ppkInisial = PiiSanitizer::toInitials($ppkSource);
        if ($ppkInisial === null && isset($raw['ppk_inisial'])) {
            $rawInisial = $this->cleanString($raw['ppk_inisial']);
            if ($rawInisial !== null) {
                $ppkInisial = preg_match('/^(?:[A-Z]\.){1,10}$/', $rawInisial) === 1
                    ? $rawInisial
                    : PiiSanitizer::toInitials($rawInisial);
            }
        }

        $penyediaNamaRaw = $this->cleanString($raw['penyedia_nama'] ?? null);
        $penyediaNama = $penyediaNamaRaw !== null ? $this->limitLength($penyediaNamaRaw, 255) : null;
        $penyediaNamaNormalized = $penyediaNama !== null
            ? $this->limitLength($this->normalizeEntityName($penyediaNama), 255)
            : null;
        $penyediaNpwpHmac = PiiSanitizer::hmacNpwp($this->stringOrNull($raw['penyedia_npwp'] ?? null));

        $lokasiText = $this->cleanString($raw['lokasi_text'] ?? null);
        $wilayahResolution = $this->resolveWilayah($lokasiText);

        $sumberDanaRaw = $this->cleanString($raw['sumber_dana'] ?? null);
        [$sumberDanaId, $sumberDanaKode] = $this->resolveSumberDana($sumberDanaRaw, $cleanLpseKode);

        $jadwalMulai = $this->parseDate($this->stringOrNull($raw['jadwal_mulai'] ?? null));
        $jadwalSelesai = $this->parseDate($this->stringOrNull($raw['jadwal_selesai'] ?? null));

        $substantivePayload = [
            'hps' => $hps,
            'instansi_nama' => $instansiNama,
            'instansi_nama_normalized' => $instansiNamaNormalized,
            'jadwal_mulai' => $jadwalMulai,
            'jadwal_selesai' => $jadwalSelesai,
            'jenis' => $jenis->value,
            'kode_paket' => $kodePaket,
            'lokasi_text' => $lokasiText,
            'lpse_kode' => $cleanLpseKode,
            'metode' => $metode->value,
            'nama' => $nama,
            'nilai_kontrak' => $nilaiKontrak,
            'pagu' => $pagu,
            'penyedia_nama' => $penyediaNama,
            'penyedia_npwp_hmac' => $penyediaNpwpHmac,
            'ppk_inisial' => $ppkInisial,
            'presisi_lokasi' => $wilayahResolution['presisi_lokasi']->value,
            'provenance_label' => $provenanceLabel->value,
            'satker' => $satker,
            'status' => $status->value,
            'sumber_dana_id' => $sumberDanaId,
            'sumber_dana_kode' => $sumberDanaKode,
            'sumber_url' => $sumberUrl,
            'tahun' => $tahun,
            'wilayah_id' => $wilayahResolution['wilayah_id'],
        ];

        $canonicalPayload = $this->canonicalizeValue($substantivePayload);
        $canonicalJson = json_encode(
            $canonicalPayload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        return [
            'lpse_kode' => $cleanLpseKode,
            'kode_paket' => $kodePaket,
            'tahun' => $tahun,
            'nama' => $nama,
            'jenis' => $jenis->value,
            'metode' => $metode->value,
            'pagu' => $pagu,
            'hps' => $hps,
            'nilai_kontrak' => $nilaiKontrak,
            'status' => $status->value,
            'instansi_nama' => $instansiNama,
            'instansi_nama_normalized' => $instansiNamaNormalized,
            'instansi_tipe' => $instansiTipe,
            'sumber_dana_id' => $sumberDanaId,
            'sumber_dana_kode' => $sumberDanaKode,
            'satker' => $satker,
            'ppk_inisial' => $ppkInisial,
            'lokasi_text' => $lokasiText,
            'wilayah_id' => $wilayahResolution['wilayah_id'],
            'presisi_lokasi' => $wilayahResolution['presisi_lokasi']->value,
            'jadwal_mulai' => $jadwalMulai,
            'jadwal_selesai' => $jadwalSelesai,
            'provenance_label' => $provenanceLabel->value,
            'sumber_url' => $sumberUrl,
            'penyedia_nama' => $penyediaNama,
            'penyedia_nama_normalized' => $penyediaNamaNormalized,
            'penyedia_npwp_hmac' => $penyediaNpwpHmac,
            'hash_konten' => hash('sha256', $canonicalJson),
            'payload' => $canonicalPayload,
        ];
    }

    private function resolveTahun(mixed $rawTahun, mixed $rawJadwalMulai): int
    {
        if (is_int($rawTahun) && $rawTahun >= 2000 && $rawTahun <= 2100) {
            return $rawTahun;
        }

        if (is_string($rawTahun) || is_numeric($rawTahun)) {
            $text = (string) $rawTahun;
            if (preg_match('/\b(20\d{2})\b/', $text, $matches) === 1) {
                return (int) $matches[1];
            }
        }

        if (is_string($rawJadwalMulai) && preg_match('/\b(20\d{2})\b/', $rawJadwalMulai, $matches) === 1) {
            return (int) $matches[1];
        }

        return (int) CarbonImmutable::now('Asia/Jakarta')->format('Y');
    }

    private function mapJenisPaket(?string $raw): JenisPaket
    {
        if ($raw === null) {
            return JenisPaket::Barang;
        }

        $lower = mb_strtolower($raw);
        $snake = str_replace([' ', '-'], '_', $lower);
        $direct = JenisPaket::tryFrom($snake);
        if ($direct !== null) {
            return $direct;
        }

        if (str_contains($lower, 'konstruksi')) {
            return JenisPaket::Konstruksi;
        }

        if (str_contains($lower, 'konsultansi')) {
            return JenisPaket::JasaKonsultansi;
        }

        if (str_contains($lower, 'jasa lainnya') || str_contains($lower, 'lainnya')) {
            return JenisPaket::JasaLainnya;
        }

        if (str_contains($lower, 'barang')) {
            return JenisPaket::Barang;
        }

        return JenisPaket::JasaLainnya;
    }

    private function mapMetodePengadaan(?string $raw): MetodePengadaan
    {
        if ($raw === null) {
            return MetodePengadaan::Tender;
        }

        $lower = mb_strtolower($raw);
        $snake = str_replace([' ', '-'], '_', $lower);
        $direct = MetodePengadaan::tryFrom($snake);
        if ($direct !== null) {
            return $direct;
        }

        if (str_contains($lower, 'tender cepat')) {
            return MetodePengadaan::TenderCepat;
        }

        if (str_contains($lower, 'penunjukan langsung')) {
            return MetodePengadaan::PenunjukanLangsung;
        }

        if (str_contains($lower, 'pengadaan langsung')) {
            return MetodePengadaan::PengadaanLangsung;
        }

        if (str_contains($lower, 'purchasing') || str_contains($lower, 'katalog')) {
            return MetodePengadaan::EPurchasing;
        }

        if (str_contains($lower, 'swakelola')) {
            return MetodePengadaan::Swakelola;
        }

        if (str_contains($lower, 'seleksi')) {
            return MetodePengadaan::Seleksi;
        }

        return MetodePengadaan::Tender;
    }

    private function mapStatusPaket(?string $raw): StatusPaket
    {
        if ($raw === null) {
            return StatusPaket::Aktif;
        }

        $lower = mb_strtolower($raw);
        $direct = StatusPaket::tryFrom($lower);
        if ($direct !== null) {
            return $direct;
        }

        if (str_contains($lower, 'batal') || str_contains($lower, 'dibatalkan')) {
            return StatusPaket::Dibatalkan;
        }

        if (str_contains($lower, 'gagal')) {
            return StatusPaket::Gagal;
        }

        if (str_contains($lower, 'selesai')) {
            return StatusPaket::Selesai;
        }

        if (str_contains($lower, 'draft') || str_contains($lower, 'rencana') || str_contains($lower, 'persiapan')) {
            return StatusPaket::Draft;
        }

        return StatusPaket::Aktif;
    }

    private function mapProvenanceLabel(?string $raw): ProvenanceLabel
    {
        if ($raw === null) {
            return ProvenanceLabel::Portal;
        }

        return ProvenanceLabel::tryFrom(mb_strtolower($raw)) ?? ProvenanceLabel::Portal;
    }

    /**
     * Resolve sumber_dana text (e.g. "APBD", "APBN", "DAK", "DANA DESA") to seeded sumber_dana.id.
     *
     * @return array{0: ?int, 1: ?string}
     */
    private function resolveSumberDana(?string $raw, string $lpseKode): array
    {
        if ($raw === null) {
            return [null, null];
        }

        $upper = mb_strtoupper(trim($raw));
        $normalizedCode = (string) preg_replace('/[^A-Z0-9]+/', '_', $upper);
        $normalizedCode = trim($normalizedCode, '_');

        $kode = match (true) {
            in_array($normalizedCode, ['APBN', 'DAU', 'DAK_FISIK', 'DAK_NONFISIK', 'DANA_DESA', 'APBD_PROV', 'APBD_KABKOTA', 'ADD', 'ADK', 'HIBAH_RTRW'], true) => $normalizedCode,
            str_contains($upper, 'ALOKASI DANA DESA') || preg_match('/\bADD\b/', $upper) === 1 => 'ADD',
            str_contains($upper, 'ALOKASI DANA KELURAHAN') || preg_match('/\bADK\b/', $upper) === 1 => 'ADK',
            str_contains($upper, 'DANA DESA') || preg_match('/\bAPBDES\b/', $upper) === 1 => 'DANA_DESA',
            preg_match('/\bDAK\b/', $upper) === 1 && str_contains($upper, 'NON') => 'DAK_NONFISIK',
            preg_match('/\bDAK\b/', $upper) === 1 => 'DAK_FISIK',
            str_contains($upper, 'HIBAH') => 'HIBAH_RTRW',
            preg_match('/\bDAU\b/', $upper) === 1 => 'DAU',
            preg_match('/\bAPBNP?\b/', $upper) === 1 => 'APBN',
            preg_match('/\bAPBDP?\b/', $upper) === 1 && (str_contains($upper, 'PROV') || str_contains($upper, 'JATIM')) => 'APBD_PROV',
            preg_match('/\bAPBDP?\b/', $upper) === 1 => str_contains(mb_strtolower($lpseKode), 'prov') ? 'APBD_PROV' : 'APBD_KABKOTA',
            default => null,
        };

        if ($kode === null) {
            return [null, null];
        }

        $id = SumberDana::query()->where('kode', $kode)->value('id');

        return [$id !== null ? (int) $id : null, $kode];
    }

    /**
     * Match lokasi_text to seeded Wilayah records and return precise PresisiLokasi.
     *
     * @return array{wilayah_id: ?int, presisi_lokasi: PresisiLokasi}
     */
    private function resolveWilayah(?string $lokasiText): array
    {
        if ($lokasiText === null) {
            return ['wilayah_id' => null, 'presisi_lokasi' => PresisiLokasi::TidakDiketahui];
        }

        $cleanLokasi = mb_strtolower($lokasiText);
        $wilayahRows = Wilayah::query()
            ->whereIn('tipe', ['kecamatan', 'kabupaten', 'provinsi'])
            ->get(['id', 'nama', 'tipe']);

        $kecamatanRows = $wilayahRows
            ->where('tipe', 'kecamatan')
            ->sortByDesc(static fn (Wilayah $w): int => mb_strlen($w->nama));

        foreach ($kecamatanRows as $wilayah) {
            $nameLower = mb_strtolower($wilayah->nama);
            if ($this->matchesBoundary($cleanLokasi, $nameLower)) {
                return [
                    'wilayah_id' => (int) $wilayah->id,
                    'presisi_lokasi' => PresisiLokasi::Kecamatan,
                ];
            }
        }

        $kabkotaRows = $wilayahRows
            ->where('tipe', 'kabupaten')
            ->sortByDesc(static fn (Wilayah $w): int => mb_strlen($w->nama));

        foreach ($kabkotaRows as $wilayah) {
            $fullName = mb_strtolower($wilayah->nama);
            $shortName = trim((string) preg_replace('/^(?:kota|kabupaten|kab\.)\s+/u', '', $fullName));

            if ($this->matchesBoundary($cleanLokasi, $fullName) || ($shortName !== '' && $this->matchesBoundary($cleanLokasi, $shortName))) {
                return [
                    'wilayah_id' => (int) $wilayah->id,
                    'presisi_lokasi' => PresisiLokasi::Kabkota,
                ];
            }
        }

        $provinsiRows = $wilayahRows->where('tipe', 'provinsi');
        foreach ($provinsiRows as $wilayah) {
            $nameLower = mb_strtolower($wilayah->nama);
            if ($this->matchesBoundary($cleanLokasi, $nameLower)) {
                return [
                    'wilayah_id' => (int) $wilayah->id,
                    'presisi_lokasi' => PresisiLokasi::Provinsi,
                ];
            }
        }

        return ['wilayah_id' => null, 'presisi_lokasi' => PresisiLokasi::TidakDiketahui];
    }

    private function matchesBoundary(string $haystack, string $needle): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])'.preg_quote($needle, '/').'(?![\p{L}\p{N}])/u', $haystack) === 1;
    }

    private function parseDate(?string $raw): ?string
    {
        $clean = $this->cleanString($raw);
        if ($clean === null || in_array(mb_strtolower($clean), ['-', '--', 'n/a', 'tidak ada'], true)) {
            return null;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|\s|T)/', $clean, $matches) === 1) {
            return $this->formatValidatedDate((int) $matches[1], (int) $matches[2], (int) $matches[3]);
        }

        if (preg_match('/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})(?:$|\s)/', $clean, $matches) === 1) {
            return $this->formatValidatedDate((int) $matches[3], (int) $matches[2], (int) $matches[1]);
        }

        if (preg_match('/^(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})(?:$|\s)/u', $clean, $matches) === 1) {
            $monthKey = mb_strtolower($matches[2]);
            if (isset(self::INDONESIAN_MONTHS[$monthKey])) {
                return $this->formatValidatedDate((int) $matches[3], (int) self::INDONESIAN_MONTHS[$monthKey], (int) $matches[1]);
            }

            return null;
        }

        try {
            return CarbonImmutable::parse($clean)->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }

    private function formatValidatedDate(int $year, int $month, int $day): ?string
    {
        if ($year < 1900 || $year > 2100 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private function inferInstansiTipe(string $normalizedName): string
    {
        return match (true) {
            str_contains($normalizedName, 'kementerian') => 'kementerian',
            str_starts_with($normalizedName, 'kecamatan ') || str_starts_with($normalizedName, 'kec. ') => 'kecamatan',
            str_contains($normalizedName, 'pemerintah desa') || str_contains($normalizedName, 'pemdes') => 'pemdes',
            str_contains($normalizedName, 'provinsi') || str_contains($normalizedName, 'jawa timur') => 'opd_provinsi',
            str_contains($normalizedName, 'rsud') || str_contains($normalizedName, 'blu') || str_contains($normalizedName, 'puskesmas') => 'blu',
            str_contains($normalizedName, 'bumn') || str_contains($normalizedName, 'bumd') || str_contains($normalizedName, 'pdam') => 'bumn',
            default => 'opd_kabkota',
        };
    }

    private function normalizeEntityName(string $name): string
    {
        $collapsed = preg_replace('/[\s\x{00A0}]+/u', ' ', $name) ?? $name;

        return mb_strtolower(trim($collapsed));
    }

    private function cleanString(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $collapsed = preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $value) ?? (string) $value;
        $trimmed = trim($collapsed);

        if ($trimmed === '' || in_array(mb_strtolower($trimmed), ['-', '--', 'n/a', 'tidak ada'], true)) {
            return null;
        }

        return $trimmed;
    }

    private function limitLength(string $value, int $maxLength): string
    {
        if (mb_strlen($value, 'UTF-8') <= $maxLength) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, $maxLength, 'UTF-8'));
    }

    private function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value) || is_numeric($value)) {
            return (string) $value;
        }

        return null;
    }

    private function canonicalizeValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if ($value === [] || array_is_list($value)) {
            return array_map($this->canonicalizeValue(...), $value);
        }

        $sorted = [];
        foreach ($value as $key => $item) {
            $sorted[$key] = $this->canonicalizeValue($item);
        }
        ksort($sorted, SORT_STRING);

        return $sorted;
    }
}
