export type Provenance = {
  label: 'portal' | 'resmi' | 'sistem' | 'belum_tersedia'
  sumber_url: string | null
  diambil_pada: string | null
  metodologi_url: string | null
}

export type Pagination = { page: number; per_page: number; total: number; last_page: number }
export type ApiMeta = { pagination?: Pagination; [key: string]: unknown }
export type ApiEnvelope<T> = { data: T; meta?: ApiMeta; provenance?: Provenance }
export type PaginatedResponse<T> = ApiEnvelope<T[]>

export type Package = {
  public_id: string
  kode_paket: string
  lpse_kode: string
  tahun: number
  nama: string
  jenis: string
  metode: string
  status: string
  pagu: string | null
  hps: string | null
  nilai_kontrak: string | null
  jadwal_mulai: string | null
  jadwal_selesai: string | null
  wilayah: { kode_bps: string; nama: string; tipe: string } | null
  instansi: { id: number; nama: string; tipe: string } | null
  sumber_dana: { kode: string; nama: string } | null
  temuan_summary: { prioritas: number; perhatian: number; info: number }
  provenance: Provenance
}

export type Wilayah = {
  kode_bps: string
  nama: string
  tipe: string
  populasi: number | null
  kemiskinan_pct: string | null
  centroid: [number, number] | null
  has_data: boolean
  total_paket: number
  total_pagu: string
  total_kontrak: string
  temuan_prioritas: number
  lewat_tenggat_count: number
  pct_dokumen_lengkap: string | null
}

const configuredApiBase = import.meta.env.VITE_API_BASE_URL?.trim()
export const API_BASE_URL = configuredApiBase ? configuredApiBase.replace(/\/$/, '') : ''

export async function fetchJson<T>(path: string, signal?: AbortSignal): Promise<ApiEnvelope<T>> {
  const response = await fetch(`${API_BASE_URL}${path}`, {
    headers: { Accept: 'application/json' },
    signal,
  })
  if (!response.ok) throw new Error(`API request failed: HTTP ${response.status}`)
  return response.json() as Promise<ApiEnvelope<T>>
}
