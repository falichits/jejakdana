import { afterEach, describe, expect, it, vi } from 'vitest'
import { fetchJson, type ApiEnvelope, type Package, type Wilayah } from './api'

afterEach(() => {
  vi.restoreAllMocks()
})

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

describe('fetchJson', () => {
  it('returns the envelope with packages and pagination metadata', async () => {
    const envelope: ApiEnvelope<Package[]> = {
      data: [],
      meta: { pagination: { page: 1, per_page: 10, total: 0, last_page: 1 } },
      provenance: { label: 'sistem', sumber_url: null, diambil_pada: null, metodologi_url: '/metodologi#pengadaan' },
    }
    const fetchMock = vi.fn().mockResolvedValue(jsonResponse(envelope))
    vi.stubGlobal('fetch', fetchMock)

    const result = await fetchJson<Package[]>('/api/v1/paket')

    expect(result.data).toEqual([])
    expect(result.meta?.pagination?.total).toBe(0)
    expect(fetchMock).toHaveBeenCalledWith('/api/v1/paket', expect.objectContaining({ headers: { Accept: 'application/json' } }))
  })

  it('keeps wilayah rows with has_data=false instead of inventing spending numbers', async () => {
    const row: Wilayah = {
      kode_bps: '11',
      nama: 'Aceh',
      tipe: 'provinsi',
      populasi: null,
      kemiskinan_pct: null,
      centroid: null,
      has_data: false,
      total_paket: 0,
      total_pagu: '0.00',
      total_kontrak: '0.00',
      temuan_prioritas: 0,
      lewat_tenggat_count: 0,
      pct_dokumen_lengkap: null,
    }
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse({ data: [row] })))

    const result = await fetchJson<Wilayah[]>('/api/v1/wilayah')

    expect(result.data[0].has_data).toBe(false)
    expect(result.data[0].pct_dokumen_lengkap).toBeNull()
  })

  it('rejects on HTTP errors so the UI can show a real error state', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse({ message: 'unavailable' }, 503)))

    await expect(fetchJson('/api/v1/paket')).rejects.toThrow('HTTP 503')
  })
})
