import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  fetchJson,
  type ApiEnvelope,
  type PaketIndexMeta,
  type Package,
  type Wilayah,
} from './api'

afterEach(() => {
  vi.restoreAllMocks()
})

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

describe('fetchJson', () => {
  it('returns the envelope with packages, temuan_summary counts, and pagination metadata', async () => {
    const samplePackage: Package = {
      public_id: '550e8400-e29b-41d4-a716-446655440000',
      kode_paket: 'PKT-2026-001',
      lpse_kode: 'lpse_surabaya',
      tahun: 2026,
      nama: 'Rehabilitasi Jalan Rungkut',
      jenis: 'konstruksi',
      metode: 'tender',
      status: 'aktif',
      pagu: '5000000000.00',
      hps: '4950000000.00',
      nilai_kontrak: null,
      jadwal_mulai: '2026-02-01',
      jadwal_selesai: '2026-11-30',
      wilayah: { kode_bps: '3578', nama: 'Kota Surabaya', tipe: 'kabupaten' },
      instansi: { id: 1, nama: 'Dinas Pekerjaan Umum', tipe: 'opd_kabkota' },
      sumber_dana: { kode: 'APBD_KABKOTA', nama: 'APBD Kabupaten/Kota' },
      temuan_summary: {
        total_active: 2,
        highest_tingkat: 'prioritas',
        prioritas_count: 1,
        perhatian_count: 1,
        info_count: 0,
      },
      provenance: {
        label: 'portal',
        sumber_url: 'https://lpse.surabaya.go.id/paket/1',
        diambil_pada: '2026-12-05T10:00:00+07:00',
      },
    }

    const envelope: ApiEnvelope<Package[], PaketIndexMeta> = {
      data: [samplePackage],
      meta: {
        pagination: { page: 1, per_page: 10, total: 1, last_page: 1 },
        filters_applied: { sort: 'pagu_desc' },
      },
      provenance: {
        label: 'sistem',
        sumber_url: null,
        diambil_pada: '2026-12-05T10:00:00+07:00',
        metodologi_url: '/metodologi#pengadaan',
      },
    }
    const fetchMock = vi.fn().mockResolvedValue(jsonResponse(envelope))
    vi.stubGlobal('fetch', fetchMock)

    const result = await fetchJson<Package[], PaketIndexMeta>('/api/v1/paket')

    expect(result.data).toHaveLength(1)
    expect(result.data[0].temuan_summary.prioritas_count).toBe(1)
    expect(result.meta.pagination.total).toBe(1)
    expect(fetchMock).toHaveBeenCalledWith(
      '/api/v1/paket',
      expect.objectContaining({ headers: { Accept: 'application/json' } }),
    )
  })

  it('keeps wilayah rows with object centroid and has_data=false instead of inventing spending numbers', async () => {
    const row: Wilayah = {
      kode_bps: '35',
      nama: 'Jawa Timur',
      tipe: 'provinsi',
      populasi: null,
      kemiskinan_pct: null,
      centroid: { lat: -7.536, lng: 112.238 },
      has_data: false,
      total_paket: 0,
      total_pagu: '0.00',
      total_kontrak: '0.00',
      temuan_prioritas: 0,
      lewat_tenggat_count: 0,
      pct_dokumen_lengkap: null,
    }
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse({ data: [row], meta: {}, provenance: { label: 'sistem', sumber_url: null, diambil_pada: '2026-12-05T10:00:00Z', metodologi_url: null } })))

    const result = await fetchJson<Wilayah[]>('/api/v1/wilayah')

    expect(result.data[0].has_data).toBe(false)
    expect(result.data[0].pct_dokumen_lengkap).toBeNull()
    expect(result.data[0].centroid).toEqual({ lat: -7.536, lng: 112.238 })
  })

  it('rejects on HTTP errors so the UI can show a real error state', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse({ message: 'unavailable' }, 503)))

    await expect(fetchJson('/api/v1/paket')).rejects.toThrow('HTTP 503')
  })
})
