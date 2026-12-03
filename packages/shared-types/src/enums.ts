export const PROVENANCE_LABELS = [
  'resmi',
  'portal',
  'permohonan',
  'warga',
  'sistem',
  'belum_tersedia',
] as const;
export type ProvenanceLabel = (typeof PROVENANCE_LABELS)[number];

export const LEVEL_PEMBELANJAAN = [
  'pusat',
  'provinsi',
  'kabkota',
  'kecamatan',
  'desa',
  'rt_rw',
] as const;
export type LevelPembelanjaan = (typeof LEVEL_PEMBELANJAAN)[number];

export const JENIS_KEGIATAN = [
  'proyek',
  'operasional',
  'hibah',
  'bansos',
  'gaji',
  'perjalanan',
] as const;
export type JenisKegiatan = (typeof JENIS_KEGIATAN)[number];

export const JENIS_PAKET = [
  'barang',
  'konstruksi',
  'jasa_konsultansi',
  'jasa_lainnya',
] as const;
export type JenisPaket = (typeof JENIS_PAKET)[number];

export const METODE_PENGADAAN = [
  'tender',
  'tender_cepat',
  'seleksi',
  'penunjukan_langsung',
  'pengadaan_langsung',
  'swakelola',
  'e_purchasing',
] as const;
export type MetodePengadaan = (typeof METODE_PENGADAAN)[number];

export const STATUS_PAKET = [
  'draft',
  'aktif',
  'selesai',
  'gagal',
  'dibatalkan',
] as const;
export type StatusPaket = (typeof STATUS_PAKET)[number];

export const PRESISI_LOKASI = [
  'koordinat',
  'desa',
  'kecamatan',
  'kabkota',
  'provinsi',
  'tidak_diketahui',
] as const;
export type PresisiLokasi = (typeof PRESISI_LOKASI)[number];

export const STATUS_AKSES_DOKUMEN = [
  'terbuka',
  'perlu_permohonan',
  'tidak_tersedia',
  'gagal',
] as const;
export type StatusAksesDokumen = (typeof STATUS_AKSES_DOKUMEN)[number];

export const JENIS_TEMUAN = [
  'tenggat_terlampaui',
  'kontrak_mendekati_pagu',
  'harga_di_atas_acuan',
  'penyedia_berulang',
  'penunjukan_langsung_tinggi',
  'addendum_perpanjangan',
  'pagu_naik_pasca_pengumuman',
  'dokumen_tidak_tersedia',
  'belanja_tanpa_paket',
  'penyedia_baru_menang_besar',
] as const;
export type JenisTemuan = (typeof JENIS_TEMUAN)[number];

export const TINGKAT_TEMUAN = [
  'info',
  'perhatian',
  'prioritas',
] as const;
export type TingkatTemuan = (typeof TINGKAT_TEMUAN)[number];

export const STATUS_SUMBER_PIPELINE = [
  'aktif',
  'diblokir_bot',
  'robots_disallow',
  'error_sementara',
  'manual_csv',
] as const;
export type StatusSumberPipeline = (typeof STATUS_SUMBER_PIPELINE)[number];

export const STATUS_MODERASI = [
  'menunggu',
  'tampil',
  'tersembunyi',
  'ditolak',
] as const;
export type StatusModerasi = (typeof STATUS_MODERASI)[number];

export const STATUS_PPID = [
  'draft',
  'terkirim',
  'dijawab',
  'terlambat',
  'keberatan',
  'sengketa',
] as const;
export type StatusPpid = (typeof STATUS_PPID)[number];
