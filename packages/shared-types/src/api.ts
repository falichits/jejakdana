import type {
  JenisKegiatan,
  JenisPaket,
  JenisTemuan,
  LevelPembelanjaan,
  MetodePengadaan,
  PresisiLokasi,
  ProvenanceLabel,
  StatusAksesDokumen,
  StatusPaket,
  TingkatTemuan,
} from './enums.js';

export interface Provenance {
  label: ProvenanceLabel;
  sumber_url: string | null;
  diambil_pada: string | null;
  metodologi_url?: string | null;
}

export interface EnvelopeProvenance extends Provenance {
  diambil_pada: string;
  metodologi_url: string | null;
}

export interface ApiEnvelope<T, M = Record<string, unknown>> {
  data: T;
  meta: M;
  provenance: EnvelopeProvenance;
}

export interface ApiErrorDetail {
  code: string;
  message: string;
}

export interface ApiErrorResponse {
  message: string;
  error: ApiErrorDetail;
  errors?: Record<string, string[]>;
}

export interface PaginationMeta {
  page: number;
  per_page: number;
  total: number;
  last_page: number;
}

export interface FinancialField {
  nilai: string | null;
  provenance: Provenance;
  can_request_ppid: boolean;
}

export type WilayahTipe =
  | 'nasional'
  | 'provinsi'
  | 'kabupaten'
  | 'kecamatan'
  | 'desa'
  | 'kelurahan';

export type InstansiTipe =
  | 'kementerian'
  | 'lembaga'
  | 'opd_provinsi'
  | 'opd_kabkota'
  | 'kecamatan'
  | 'pemdes'
  | 'rt_rw'
  | 'bumn'
  | 'blu';

export interface WilayahRef {
  kode_bps: string;
  nama: string;
  tipe: WilayahTipe;
}

export interface WilayahCentroid {
  lat: number;
  lng: number;
}

export interface SumberDanaRef {
  kode: string;
  nama: string;
}

export interface ProgramSummary {
  kode: string;
  nama: string;
  tahun: number;
  level_pembelanjaan: LevelPembelanjaan;
  sumber_dana: SumberDanaRef | null;
}

export type WilayahMetric =
  | 'total_pagu'
  | 'total_paket'
  | 'temuan_prioritas'
  | 'pct_dokumen_lengkap';

export interface WilayahChildSummary {
  kode_bps: string;
  nama: string;
  tipe: WilayahTipe;
  populasi: number | null;
  kemiskinan_pct: string | null;
  centroid: WilayahCentroid | null;
  has_data: boolean;
  total_paket: number;
  total_pagu: string;
  total_kontrak: string;
  temuan_prioritas: number;
  lewat_tenggat_count: number;
  pct_dokumen_lengkap: number | null;
}

export interface WilayahPinItem {
  kode_bps: string;
  nama: string;
  tipe: WilayahTipe;
  centroid: WilayahCentroid | null;
  total_paket: number;
  direct_paket: number;
  total_pagu: string;
  total_kontrak: string;
  temuan_prioritas: number;
}

export interface WilayahIndexMeta {
  parent: WilayahRef;
  tahun: number;
  metric: WilayahMetric;
  total: number;
  has_data_count: number;
  choropleth_breaks: number[];
  filters_applied: {
    parent: string;
    tahun: number;
    metric: WilayahMetric;
  };
}

export interface WilayahRingkasan {
  tahun: number;
  has_data: boolean;
  total_paket: number;
  total_pagu: string;
  total_kontrak: string;
  temuan_prioritas: number;
  lewat_tenggat_count: number;
  pct_dokumen_lengkap: number | null;
}

export interface WilayahDetail {
  kode_bps: string;
  nama: string;
  tipe: WilayahTipe;
  populasi: number | null;
  kemiskinan_pct: string | null;
  centroid: WilayahCentroid | null;
  breadcrumbs: WilayahRef[];
  ringkasan: WilayahRingkasan;
}

export interface WilayahShowMeta {
  tahun: number;
  children_count: number;
  filters_applied: {
    kode_bps: string;
    tahun: number;
  };
}

export type GeoJsonPosition = [number, number] | [number, number, number];

export type GeoJsonGeometry =
  | { type: 'Point'; coordinates: GeoJsonPosition }
  | { type: 'MultiPoint'; coordinates: GeoJsonPosition[] }
  | { type: 'LineString'; coordinates: GeoJsonPosition[] }
  | { type: 'MultiLineString'; coordinates: GeoJsonPosition[][] }
  | { type: 'Polygon'; coordinates: GeoJsonPosition[][] }
  | { type: 'MultiPolygon'; coordinates: GeoJsonPosition[][][] };

export interface WilayahGeoJsonProperties {
  kode_bps: string;
  nama: string;
  tipe: WilayahTipe;
  has_polygon: boolean;
  has_data: boolean;
}

export interface WilayahGeoJsonFeature {
  type: 'Feature';
  id: string;
  properties: WilayahGeoJsonProperties;
  geometry: GeoJsonGeometry | null;
}

export interface WilayahGeoJsonResponse {
  type: 'FeatureCollection';
  features: WilayahGeoJsonFeature[];
}

export interface LapisBelanjaItem {
  level_pembelanjaan: LevelPembelanjaan;
  total_pagu: number;
  total_realisasi: number;
}

export interface TransferTerpisahItem {
  level_pembelanjaan: LevelPembelanjaan;
  total_pagu: number;
}

export interface TujuhLapisItem {
  lapis: number;
  kode: string;
  nama: string;
  keterangan: string;
  is_transfer: boolean;
  has_data: boolean;
  total_pagu: string | null;
  total_realisasi: string | null;
  jumlah_entri: number;
}

export interface SumberPemasukanItem {
  kode: string;
  nama: string;
  tipe: string;
  is_transfer: boolean;
  total_pagu: string;
  total_realisasi: string | null;
  jumlah_program: number;
}

export interface AlokasiProgramItem {
  kode: string;
  nama: string;
  instansi_nama: string;
  level_pembelanjaan: LevelPembelanjaan;
  is_transfer: boolean;
  pagu: string;
  realisasi: string | null;
  sumber_dana: SumberDanaRef;
  wilayah_kode: string | null;
  wilayah_nama: string | null;
  provenance: Provenance;
}

export interface LapisDanaResponse {
  wilayah: WilayahRef;
  tahun: number;
  belanja_per_lapis: LapisBelanjaItem[];
  transfer_terpisah: TransferTerpisahItem[];
  tujuh_lapis: TujuhLapisItem[];
  sumber_pemasukan: SumberPemasukanItem[];
  alokasi_program: AlokasiProgramItem[];
  catatan_anti_double_count: string;
}

export interface LapisDanaMeta {
  tahun: number;
  filters_applied: {
    kode_bps: string;
    tahun: number;
  };
}

export interface TemuanSummary {
  total_active: number;
  highest_tingkat: TingkatTemuan | null;
  prioritas_count: number;
  perhatian_count: number;
  info_count: number;
}

export interface PaketListInstansi {
  id: number;
  nama: string;
  tipe: InstansiTipe;
}

export interface PaketListItem {
  public_id: string;
  kode_paket: string;
  lpse_kode: string;
  tahun: number;
  nama: string;
  jenis: JenisPaket;
  metode: MetodePengadaan;
  status: StatusPaket;
  pagu: string | null;
  hps: string | null;
  nilai_kontrak: string | null;
  jadwal_mulai: string | null;
  jadwal_selesai: string | null;
  wilayah: WilayahRef | null;
  koordinat?: WilayahCentroid | null;
  level_pembelanjaan?: LevelPembelanjaan | null;
  instansi: PaketListInstansi | null;
  sumber_dana: SumberDanaRef | null;
  temuan_summary: TemuanSummary;
  provenance: Provenance;
}

export type PaketSortOption = 'pagu_desc' | 'pagu_asc' | 'terbaru' | 'tenggat_asc';

export interface PaketFiltersApplied {
  wilayah?: string;
  tahun?: number;
  dana?: string;
  jenis?: JenisPaket;
  status?: StatusPaket;
  tingkat_temuan?: TingkatTemuan;
  metode?: MetodePengadaan;
  kategori_pengadaan?: 'tender' | 'non_tender';
  active_only?: boolean;
  min_pagu?: string;
  sort: PaketSortOption;
}

export interface PaketIndexMeta {
  pagination: PaginationMeta;
  ringkasan?: {
    temuan_prioritas: number;
  };
  filters_applied: PaketFiltersApplied;
}

export interface PaketDetailInstansi {
  id: number;
  nama: string;
  tipe: InstansiTipe;
  ppid_email: string | null;
  ppid_url: string | null;
}

export interface PaketDetailProgram {
  kode: string;
  nama: string;
  tahun: number;
  level_pembelanjaan: LevelPembelanjaan;
}

export interface PaketDetailKegiatan {
  kode: string;
  nama: string;
  jenis: JenisKegiatan;
  program: PaketDetailProgram | null;
}

export interface PaketDetailAnggaran {
  pagu: FinancialField;
  hps: FinancialField;
  nilai_kontrak: FinancialField;
  realisasi_pembayaran: FinancialField;
  sisa_kontrak: string | null;
  progres_fisik_pct: number | null;
}

export interface PaketWinnerPenyedia {
  public_id: string;
  nama: string;
  bentuk_usaha: string | null;
  wilayah: WilayahRef | null;
}

export interface PaketPesertaItem {
  penyedia_public_id: string | null;
  nama: string;
  bentuk_usaha: string | null;
  harga_penawaran: string | null;
  harga_terkoreksi: string | null;
  hasil_kualifikasi: string | null;
  menang: boolean;
}

export interface PaketJadwalTahap {
  urutan: number;
  tahap: string;
  mulai: string | null;
  selesai: string | null;
  perubahan_count: number;
}

export interface PaketTemuanItem {
  jenis: JenisTemuan;
  tingkat: TingkatTemuan;
  judul_netral: string;
  detail: Record<string, unknown>;
  versi_algoritma: string;
  dihitung_pada: string | null;
}

export interface PaketDokumenSummary {
  total: number;
  tersedia_count: number;
  perlu_ppid_count: number;
}

export interface PaketMetadataSpse {
  metode_detail: string | null;
  jenis_kontrak: string | null;
  kualifikasi_usaha: string | null;
  syarat_kualifikasi: string[];
  tanggal_pembuatan: string | null;
  tahap_saat_ini: string | null;
}

export interface PaketDetail {
  public_id: string;
  kode_paket: string;
  kode_rup?: string | null;
  lpse_kode: string;
  tahun: number;
  nama: string;
  jenis: JenisPaket;
  metode: MetodePengadaan;
  status: StatusPaket;
  satker: string | null;
  ppk_inisial: string | null;
  lokasi_text: string | null;
  presisi_lokasi: PresisiLokasi;
  jadwal_mulai: string | null;
  jadwal_selesai: string | null;
  pertama_dilihat: string | null;
  terakhir_dilihat: string | null;
  wilayah: WilayahRef | null;
  instansi: PaketDetailInstansi | null;
  sumber_dana: SumberDanaRef | null;
  kegiatan: PaketDetailKegiatan | null;
  anggaran: PaketDetailAnggaran;
  penyedia_pemenang: PaketWinnerPenyedia | null;
  peserta?: PaketPesertaItem[];
  jadwal_tahap: PaketJadwalTahap[];
  temuan: PaketTemuanItem[];
  temuan_summary: TemuanSummary;
  dokumen_summary: PaketDokumenSummary;
  tanggapan_resmi?: TanggapanResmiItem[];
  metadata_spse?: PaketMetadataSpse | null;
  provenance: Provenance;
}

export type DokumenTipe =
  | 'pengumuman'
  | 'dokumen_pemilihan'
  | 'kontrak'
  | 'addendum'
  | 'rab'
  | 'boq'
  | 'berita_acara'
  | 'laporan'
  | 'jawaban_ppid';

export interface DokumenItem {
  id: number | null;
  tipe: DokumenTipe;
  judul: string;
  status_akses: StatusAksesDokumen;
  provenance_label: ProvenanceLabel;
  url_asli: string | null;
  mime_type: string | null;
  ukuran_bytes: number | null;
  diambil_pada: string | null;
  can_request_ppid: boolean;
}

export interface PaketDokumenMeta {
  paket: {
    public_id: string;
    kode_paket: string;
    nama: string;
  };
  total: number;
  tersedia_count: number;
  perlu_ppid_count: number;
}

export type AnggaranJenis = 'operasional' | 'gaji' | 'perjalanan';

export interface AnggaranKegiatanItem {
  kode: string;
  nama: string;
  jenis: AnggaranJenis;
  pagu: string;
  realisasi: string | null;
  program: ProgramSummary | null;
  instansi: PaketListInstansi | null;
  wilayah: WilayahRef | null;
  provenance: Provenance;
}

export interface AnggaranJenisSummary {
  total_kegiatan: number;
  total_pagu: string;
  total_realisasi: string | null;
}

export interface AnggaranRingkasan {
  total_kegiatan: number;
  total_pagu: string;
  total_realisasi: string | null;
  per_jenis: Record<AnggaranJenis, AnggaranJenisSummary>;
}

export interface AnggaranFiltersApplied {
  wilayah?: string;
  scope?: 'direct' | 'subtree';
  tahun?: number;
  jenis?: AnggaranJenis;
  instansi_id?: number;
  dana?: string;
}

export interface AnggaranIndexMeta {
  pagination: PaginationMeta;
  ringkasan: AnggaranRingkasan;
  filters_applied: AnggaranFiltersApplied;
}

export type JenisPenerima = 'rt' | 'rw' | 'kelompok' | 'individu_anonim' | 'lembaga';

export type PenerimaKegiatanJenis = Extract<JenisKegiatan, 'hibah' | 'bansos'>;

export interface PenerimaManfaatKegiatan {
  kode: string;
  nama: string;
  jenis: PenerimaKegiatanJenis;
}

export interface PenerimaManfaatItem {
  nama_penerima: string;
  jenis_penerima: JenisPenerima;
  jumlah_penerima: number;
  nilai: string;
  periode: string;
  wilayah: WilayahRef | null;
  kegiatan: PenerimaManfaatKegiatan | null;
  program: ProgramSummary | null;
  instansi: {
    nama: string;
  } | null;
  provenance: Provenance;
}

export interface PenerimaManfaatRingkasan {
  total_penerima_rows: number;
  total_jumlah_penerima: number;
  total_nilai: string;
  catatan_moda: string;
}

export interface PenerimaManfaatFiltersApplied {
  wilayah?: string;
  scope?: 'direct' | 'subtree';
  tahun?: number;
  jenis_penerima?: JenisPenerima;
  periode?: string;
}

export interface PenerimaManfaatIndexMeta {
  pagination: PaginationMeta;
  ringkasan: PenerimaManfaatRingkasan;
  filters_applied: PenerimaManfaatFiltersApplied;
}

export interface PenyediaProfile {
  public_id: string;
  nama: string;
  bentuk_usaha: string | null;
  alamat: string | null;
  wilayah: WilayahRef | null;
  tanggal_berdiri: string | null;
}

export interface PenyediaRingkasan {
  total_paket_3_tahun: number;
  total_paket_semua: number;
  jumlah_opd: number;
  lewat_tenggat_count: number;
  avg_rasio_kontrak_pagu: number | null;
  total_nilai_kontrak: string | null;
}

export interface PenyediaWonPaketItem {
  public_id: string;
  kode_paket: string;
  tahun: number;
  nama: string;
  pagu: string | null;
  nilai_kontrak: string | null;
  status: StatusPaket;
  instansi_nama: string | null;
  wilayah_nama: string | null;
  temuan_prioritas_count: number;
  sumber_url: string | null;
}

export type TanggapanVerifikasi = 'domain' | 'surat';

export interface TanggapanDokumen {
  judul: string;
  url_asli: string | null;
  status_akses: StatusAksesDokumen;
}

export interface TanggapanResmiItem {
  id: number;
  instansi_nama: string;
  isi: string;
  verifikasi: TanggapanVerifikasi;
  tanggal_tanggapan: string;
  dokumen: TanggapanDokumen | null;
}

export interface PenyediaDetail {
  penyedia: PenyediaProfile;
  ringkasan: PenyediaRingkasan;
  paket_dimenangkan: PenyediaWonPaketItem[];
  tanggapan_resmi: TanggapanResmiItem[];
}

export interface PenyediaShowMeta {
  pagination: PaginationMeta;
}

export interface SearchProyekItem {
  public_id: string;
  kode_paket: string;
  nama: string;
  tahun: number;
  wilayah_nama: string | null;
  pagu: string | null;
  status: StatusPaket;
}

export interface SearchPenyediaItem {
  public_id: string;
  nama: string;
  bentuk_usaha: string | null;
  wilayah_nama: string | null;
}

export type SearchWilayahItem = WilayahRef;

export interface GroupedSearchResult {
  proyek: SearchProyekItem[];
  penyedia: SearchPenyediaItem[];
  wilayah: SearchWilayahItem[];
}

export type SearchEngine = 'meilisearch' | 'postgres_fallback';

export interface SearchMeta {
  query: string;
  total: number;
  engine: SearchEngine;
}

export type RabComparisonStatus = 'di_atas_acuan' | 'dalam_toleransi' | 'belum_ada_acuan';

export type RabMatchMethod = 'kode_eksak' | 'trigram_auto' | 'manual_kurasi';

export interface RabPriceComparison {
  status: RabComparisonStatus;
  match_method: RabMatchMethod | null;
  match_score: string | null;
  harga_acuan: string | null;
  jenis_acuan: 'shbj_daerah' | 'e_katalog' | 'ihk' | 'standar_nasional' | null;
  uraian_acuan: string | null;
  satuan_acuan: string | null;
  selisih_rupiah: string | null;
  selisih_pct: string | null;
  toleransi_pct: string | null;
  sumber_url: string | null;
  diambil_pada: string | null;
  provenance: Provenance;
}

export interface RabComparisonItem {
  id: number;
  kode: string | null;
  uraian: string;
  satuan: string;
  volume: string;
  harga_satuan: string;
  jumlah: string;
  provenance: Provenance;
  perbandingan: RabPriceComparison;
}

export interface PaketAnggaranComparisonMeta {
  paket: {
    public_id: string;
    kode_paket: string;
  };
  total: number;
  matched_count: number;
  unmatched_count: number;
  methodology: {
    matching: string;
    tolerance_pct: number;
    interpretation: string;
  };
}

export type PaketAnggaranComparisonResponse = ApiEnvelope<RabComparisonItem[], PaketAnggaranComparisonMeta>;

export type CoverageDataType =
  | 'wilayah'
  | 'apbn'
  | 'apbd'
  | 'program'
  | 'kegiatan'
  | 'paket'
  | 'dokumen'
  | 'rab'
  | 'kontrak'
  | 'pembayaran'
  | 'realisasi'
  | 'penerima_manfaat'
  | 'transfer'
  | 'harga_acuan';

export type CoverageStatus =
  | 'tersedia'
  | 'sebagian'
  | 'belum_tersedia'
  | 'tidak_dapat_diakses'
  | 'belum_diproses'
  | 'tidak_relevan';

export interface CoverageItem {
  jenis_data: CoverageDataType;
  total_available: number;
  total_expected: number | null;
  coverage_pct: string | null;
  status: CoverageStatus;
  sumber_url: string | null;
  diambil_pada: string | null;
  catatan_batasan: string | null;
}

export interface CoverageWilayahEntry {
  wilayah: WilayahRef;
  items: CoverageItem[];
}

export interface CoverageIndexMeta {
  parent: WilayahRef;
  tahun: number;
  data_types: CoverageDataType[];
  regions_with_registry: number;
  registry_available: boolean;
  region_limit: number;
}

export type CoverageIndexResponse = ApiEnvelope<CoverageWilayahEntry[], CoverageIndexMeta>;

export type HealthStatus = 'ok' | 'degraded';

export interface HealthServicesStatus {
  postgres: boolean;
  postgis: boolean;
  redis: boolean;
  meilisearch: boolean;
  minio: boolean;
}

export interface HealthResponse {
  status: HealthStatus;
  services: HealthServicesStatus;
}

export interface PerubahanSnapshotItem {
  snapshot_id: number;
  hash_konten: string;
  changed_fields: string[];
  diff: Record<string, unknown> | null;
  diambil_pada: string | null;
  arsip_url: string;
}

export interface LaporanWargaFoto {
  object_key: string;
  sha256: string;
  mime_type: string;
  size_bytes: number;
  watermarked: boolean;
}

export interface LaporanWargaItem {
  public_id: string;
  jenis: 'kondisi_lapangan' | 'ketidaksesuaian' | 'pertanyaan';
  status_lapangan: 'belum_dikerjakan' | 'berjalan' | 'selesai' | 'rusak_lagi' | null;
  kategori_ketidaksesuaian: string | null;
  catatan: string;
  lat: number | null;
  lng: number | null;
  foto: LaporanWargaFoto[];
  status_moderasi: string;
  label_verifikasi: string;
  waktu_server: string | null;
}

export interface PpidDetail {
  public_id: string;
  status: string;
  dokumen_diminta: string[];
  isi_permintaan: string;
  tanggal_kirim: string | null;
  tenggat_awal: string | null;
  tenggat_perpanjangan: string | null;
  hash_bukti: string;
  instansi: {
    id: number;
    nama: string;
    ppid_email: string | null;
    ppid_url: string | null;
  } | null;
  paket: {
    public_id: string;
    kode_paket: string;
    nama: string;
  } | null;
  jawaban_dokumen: {
    id: number;
    judul: string;
    url_asli: string | null;
  } | null;
}

export interface PapanKeterbukaanProvinsiItem {
  peringkat: number;
  kode_bps: string;
  nama: string;
  has_data: boolean;
  total_paket: number;
  total_pagu: string;
  temuan_prioritas: number;
  pct_dokumen_lengkap: number | null;
}
