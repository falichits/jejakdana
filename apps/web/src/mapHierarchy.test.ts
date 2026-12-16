import { describe, expect, it } from 'vitest'
import {
  ISLAND_REGIONS,
  buildMapillaryUrl,
  buildStreetViewUrl,
  detectProjectSector,
  findIslandByProvinceCode,
  zoomToHierarchyLevel,
} from './mapHelpers'

describe('zoomToHierarchyLevel', () => {
  it('transitions smoothly across nasional -> pulau -> provinsi -> kabupaten -> kecamatan -> desa', () => {
    expect(zoomToHierarchyLevel(4.1)).toBe('nasional')
    expect(zoomToHierarchyLevel(4.49)).toBe('nasional')
    expect(zoomToHierarchyLevel(4.55)).toBe('pulau')
    expect(zoomToHierarchyLevel(5.29)).toBe('pulau')
    expect(zoomToHierarchyLevel(5.3)).toBe('provinsi')
    expect(zoomToHierarchyLevel(7.29)).toBe('provinsi')
    expect(zoomToHierarchyLevel(7.3)).toBe('kabupaten')
    expect(zoomToHierarchyLevel(10.09)).toBe('kabupaten')
    expect(zoomToHierarchyLevel(10.1)).toBe('kecamatan')
    expect(zoomToHierarchyLevel(12.09)).toBe('kecamatan')
    expect(zoomToHierarchyLevel(12.1)).toBe('desa')
    expect(zoomToHierarchyLevel(15.5)).toBe('desa')
  })
})

describe('ISLAND_REGIONS & DIY separation', () => {
  it('keeps DI Yogyakarta (34) as a distinct province in Jawa separate from Jawa Tengah (33)', () => {
    const jawa = ISLAND_REGIONS.find((r) => r.id === 'jawa')
    expect(jawa).toBeDefined()
    expect(jawa?.provinceCodes).toContain('33')
    expect(jawa?.provinceCodes).toContain('34')
    expect(jawa?.provinceCodes).toContain('35')
    expect(findIslandByProvinceCode('34')?.id).toBe('jawa')
    expect(findIslandByProvinceCode('64')?.id).toBe('kalimantan')
    expect(findIslandByProvinceCode('73')?.id).toBe('sulawesi')
  })
})

describe('panorama URL builders', () => {
  it('builds free Mapillary and Google Street View panorama URLs', () => {
    expect(buildMapillaryUrl(-7.2575, 112.7521)).toBe('https://www.mapillary.com/app/?lat=-7.257500&lng=112.752100&z=17')
    expect(buildStreetViewUrl(-7.2575, 112.7521)).toBe('https://www.google.com/maps/@?api=1&map_action=pano&viewpoint=-7.257500,112.752100')
  })
})

describe('detectProjectSector', () => {
  it('classifies road, water, village fund, and goods projects cleanly', () => {
    expect(detectProjectSector('Rehabilitasi Jalan Rungkut Surabaya', 'konstruksi', 'tender').sector).toBe('jalan')
    expect(detectProjectSector('Normalisasi Sungai & Drainase Kota', 'konstruksi', 'tender').sector).toBe('air')
    expect(detectProjectSector('Pembangunan Jalan Usaha Tani Dana Desa', 'konstruksi', 'swakelola').sector).toBe('desa')
    expect(detectProjectSector('Pengadaan Alat Kesehatan RSUD', 'barang', 'e_purchasing').sector).toBe('barang')
    expect(detectProjectSector('Perencanaan Teknis Gedung Sekolah', 'jasa_konsultansi', 'seleksi').sector).toBe('konsultansi')
  })
})
