export type PinLevel = 'nasional' | 'pulau' | 'provinsi' | 'kabupaten' | 'kecamatan' | 'desa'

// Visual tokens for administrative boundary layers (no scattered magic numbers)
export const BOUNDARY_TOKENS = {
  provinsi: {
    fill: '#7C3AED',
    line: '#5B21B6',
    highlightLine: '#4C1D95',
    fillOpacity: { pulau: 0.12, provinsi: 0.10, hover: 0.24, selected: 0.20 },
    lineWidth: { minZoom: 5.3, minWidth: 1.15, maxZoom: 7.2, maxWidth: 1.9, highlightWidth: 2.8 },
  },
  kabkota: {
    fill: '#2563EB',
    line: '#1D4ED8',
    highlightLine: '#1E3A8A',
    fillOpacity: { base: 0.11, mid: 0.08, hover: 0.22, selected: 0.18 },
    lineWidth: { minZoom: 7.25, minWidth: 1.15, maxZoom: 10.0, maxWidth: 2.0, highlightWidth: 3.0 },
  },
  kecamatan: {
    fill: '#D97706',
    line: '#B45309',
    highlightLine: '#78350F',
    subDataFill: '#059669',
    subDataLine: '#047857',
    fillOpacity: { base: 0.09, mid: 0.07, subData: 0.05, deep: 0.04, hover: 0.20, selected: 0.16 },
    lineWidth: { minZoom: 10.05, minWidth: 1.15, midZoom: 12.5, midWidth: 1.8, maxZoom: 16.0, maxWidth: 2.2, highlightWidth: 3.0 },
  },
} as const

export type IslandRegion = {
  id: string
  kodeBps: string
  name: string
  provinceCodes: string[]
  center: [number, number]
  zoom: number
}

export const ISLAND_REGIONS: IslandRegion[] = [
  {
    id: 'sumatera',
    kodeBps: 'pulau:sumatera',
    name: 'Sumatera',
    provinceCodes: ['11', '12', '13', '14', '15', '16', '17', '18', '19', '21'],
    center: [101.4, -0.4],
    zoom: 5.5,
  },
  {
    id: 'jawa',
    kodeBps: 'pulau:jawa',
    name: 'Jawa',
    // DI Yogyakarta (34) dipisahkan sebagai provinsi tersendiri dari Jawa Tengah (33)
    provinceCodes: ['31', '32', '33', '34', '35', '36'],
    center: [110.25, -7.35],
    zoom: 6.1,
  },
  {
    id: 'kalimantan',
    kodeBps: 'pulau:kalimantan',
    name: 'Kalimantan',
    provinceCodes: ['61', '62', '63', '64', '65'],
    center: [114.6, -0.4],
    zoom: 5.7,
  },
  {
    id: 'sulawesi',
    kodeBps: 'pulau:sulawesi',
    name: 'Sulawesi',
    provinceCodes: ['71', '72', '73', '74', '75', '76'],
    center: [120.4, -2.0],
    zoom: 5.9,
  },
  {
    id: 'balinusra',
    kodeBps: 'pulau:balinusra',
    name: 'Bali & Nusa Tenggara',
    provinceCodes: ['51', '52', '53'],
    center: [119.3, -8.65],
    zoom: 6.2,
  },
  {
    id: 'maluku',
    kodeBps: 'pulau:maluku',
    name: 'Maluku',
    provinceCodes: ['81', '82'],
    center: [128.4, -2.5],
    zoom: 6.0,
  },
  {
    id: 'papua',
    kodeBps: 'pulau:papua',
    name: 'Papua',
    provinceCodes: ['91', '92', '93', '94', '95', '96'],
    center: [137.4, -4.1],
    zoom: 5.7,
  },
]

export function findIslandByProvinceCode(kodeBps: string): IslandRegion | undefined {
  const prefix = kodeBps.slice(0, 2)
  return ISLAND_REGIONS.find((island) => island.provinceCodes.includes(prefix))
}

export function findIslandById(id: string | null | undefined): IslandRegion | undefined {
  if (!id) return undefined
  return ISLAND_REGIONS.find((island) => island.id === id)
}

export type MapRegionPin = {
  kodeBps: string
  name: string
  level: PinLevel
  levelLabel: string
  projectCount: number
  priorityFindings: number
  budgetLabel: string
  coordinates: [number, number]
  islandId?: string
}

export type MapViewport = {
  center?: [number, number]
  zoom: number
  nonce: number
}

export type ViewportStateEvent = {
  level: PinLevel
  zoom: number
  bbox: [number, number, number, number]
}

export type MapHoverInfo = {
  levelLabel: string
  name: string
  hint?: string
}

export type ThumbnailSector =
  | 'jalan'
  | 'air'
  | 'gedung'
  | 'barang'
  | 'konsultansi'
  | 'desa'
  | 'layanan'

export type SectorTheme = {
  sector: ThumbnailSector
  label: string
  bgStart: string
  bgEnd: string
  accent: string
  ink: string
}

export function zoomToHierarchyLevel(zoom: number): PinLevel {
  if (zoom < 4.5) return 'nasional'
  if (zoom < 5.3) return 'pulau'
  if (zoom < 7.3) return 'provinsi'
  if (zoom < 10.1) return 'kabupaten'
  if (zoom < 12.1) return 'kecamatan'
  return 'desa'
}

export function buildStreetViewUrl(lat: number, lng: number): string {
  return `https://www.google.com/maps/@?api=1&map_action=pano&viewpoint=${lat.toFixed(6)},${lng.toFixed(6)}`
}

export function buildMapillaryUrl(lat: number, lng: number): string {
  return `https://www.mapillary.com/app/?lat=${lat.toFixed(6)}&lng=${lng.toFixed(6)}&z=17`
}

const SECTOR_THEMES: Record<ThumbnailSector, SectorTheme> = {
  jalan: {
    sector: 'jalan',
    label: 'Jalan & Jembatan',
    bgStart: '#1E293B',
    bgEnd: '#334155',
    accent: '#F59E0B',
    ink: '#F8FAFC',
  },
  air: {
    sector: 'air',
    label: 'Air & SDA',
    bgStart: '#0F4C5C',
    bgEnd: '#155E75',
    accent: '#38BDF8',
    ink: '#F0F9FF',
  },
  gedung: {
    sector: 'gedung',
    label: 'Gedung & Fasilitas',
    bgStart: '#3F2E21',
    bgEnd: '#5C4033',
    accent: '#FBBF24',
    ink: '#FFFBEB',
  },
  barang: {
    sector: 'barang',
    label: 'Pengadaan Barang',
    bgStart: '#1E3A5F',
    bgEnd: '#1D4ED8',
    accent: '#93C5FD',
    ink: '#EFF6FF',
  },
  konsultansi: {
    sector: 'konsultansi',
    label: 'Konsultansi',
    bgStart: '#312E81',
    bgEnd: '#4338CA',
    accent: '#C7D2FE',
    ink: '#EEF2FF',
  },
  desa: {
    sector: 'desa',
    label: 'Dana Desa',
    bgStart: '#064E3B',
    bgEnd: '#047857',
    accent: '#6EE7B7',
    ink: '#ECFDF5',
  },
  layanan: {
    sector: 'layanan',
    label: 'Jasa Lainnya',
    bgStart: '#1F2937',
    bgEnd: '#374151',
    accent: '#FB923C',
    ink: '#F9FAFB',
  },
}

export function detectProjectSector(nama: string, jenis?: string, metode?: string): SectorTheme {
  const low = nama.toLowerCase()
  if (metode === 'swakelola' || low.includes('dana desa') || low.includes('gampong') || low.includes('apbdes') || low.includes('apbg')) {
    return SECTOR_THEMES.desa
  }
  if (jenis === 'jasa_konsultansi' || low.includes('perencanaan') || low.includes('konsultansi') || low.includes('pengawasan')) {
    return SECTOR_THEMES.konsultansi
  }
  if (jenis === 'barang' || low.includes('laptop') || low.includes('komputer') || low.includes('alat kesehatan') || low.includes('pengadaan')) {
    return SECTOR_THEMES.barang
  }
  if (low.includes('sungai') || low.includes('irigasi') || low.includes('bendungan') || low.includes('drainase') || low.includes('air minum') || low.includes('spam') || low.includes('limbah')) {
    return SECTOR_THEMES.air
  }
  if (low.includes('jalan') || low.includes('jembatan') || low.includes('aspal') || low.includes('trotoar')) {
    return SECTOR_THEMES.jalan
  }
  if (jenis === 'konstruksi' || low.includes('gedung') || low.includes('sekolah') || low.includes('puskesmas') || low.includes('rsud') || low.includes('rehabilitasi') || low.includes('pembangunan')) {
    return SECTOR_THEMES.gedung
  }
  return SECTOR_THEMES.layanan
}
