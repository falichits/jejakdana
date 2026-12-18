import type {
  AlokasiProgramItem,
  AnggaranIndexMeta,
  AnggaranKegiatanItem,
  ApiEnvelope,
  DokumenItem,
  FinancialField,
  GroupedSearchResult,
  LapisDanaMeta,
  LapisDanaResponse,
  LaporanWargaItem,
  LevelPembelanjaan,
  PaketAnggaranComparisonMeta,
  PaketDetail,
  PaketDokumenMeta,
  PaketIndexMeta,
  PaketListItem,
  PaketPesertaItem,
  PaketSortOption,
  PapanKeterbukaanProvinsiItem,
  PenerimaManfaatIndexMeta,
  PenerimaManfaatItem,
  PenyediaDetail,
  PenyediaShowMeta,
  PerubahanSnapshotItem,
  PpidDetail,
  Provenance,
  ProvenanceLabel,
  RabComparisonItem,
  SearchMeta,
  SumberPemasukanItem,
  TujuhLapisItem,
  WilayahChildSummary,
  WilayahDetail,
  WilayahGeoJsonResponse,
  WilayahIndexMeta,
  WilayahPinItem,
  WilayahTipe,
} from '@jejakdana/shared-types'

export type {
  AlokasiProgramItem,
  AnggaranIndexMeta,
  AnggaranKegiatanItem,
  ApiEnvelope,
  DokumenItem,
  FinancialField,
  GroupedSearchResult,
  LapisDanaMeta,
  LapisDanaResponse,
  LaporanWargaItem,
  LevelPembelanjaan,
  PaketAnggaranComparisonMeta,
  PaketDetail,
  PaketDokumenMeta,
  PaketIndexMeta,
  PaketListItem,
  PaketPesertaItem,
  PaketSortOption,
  PapanKeterbukaanProvinsiItem,
  PenerimaManfaatIndexMeta,
  PenerimaManfaatItem,
  PenyediaDetail,
  PenyediaShowMeta,
  PerubahanSnapshotItem,
  PpidDetail,
  Provenance,
  ProvenanceLabel,
  RabComparisonItem,
  SearchMeta,
  SumberPemasukanItem,
  TujuhLapisItem,
  WilayahChildSummary,
  WilayahDetail,
  WilayahGeoJsonResponse,
  WilayahIndexMeta,
  WilayahPinItem,
  WilayahTipe,
}

export type Package = PaketListItem
export type Wilayah = WilayahChildSummary

const rawApiBase = import.meta.env.VITE_API_BASE_URL?.trim().replace(/\/$/, '') ?? ''
// vercel.json on *.vercel.app proxies /api/* to the fast production backend; ignore deprecated jejakdana-api host.
export const API_BASE_URL = rawApiBase === 'https://jejakdana-api.vercel.app' ? '' : rawApiBase

export async function fetchJson<T, M = Record<string, unknown>>(
  path: string,
  signal?: AbortSignal,
): Promise<ApiEnvelope<T, M>> {
  const url = `${API_BASE_URL}${path}`
  let response: Response
  try {
    response = await fetch(url, {
      headers: { Accept: 'application/json' },
      signal,
    })
  } catch (err) {
    if (signal?.aborted) throw err
    response = await fetch(url, {
      headers: { Accept: 'application/json' },
      signal,
    })
  }
  if (!response.ok) throw new Error(`API request failed: HTTP ${response.status}`)
  return response.json() as Promise<ApiEnvelope<T, M>>
}

export async function postJson<T, M = Record<string, unknown>>(
  path: string,
  body: Record<string, unknown>,
): Promise<ApiEnvelope<T, M>> {
  const response = await fetch(`${API_BASE_URL}${path}`, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  })
  const payload = (await response.json()) as ApiEnvelope<T, M> & { message?: string }
  if (!response.ok) throw new Error(payload.message ?? `Permintaan gagal (HTTP ${response.status})`)
  return payload
}

export async function patchJson<T, M = Record<string, unknown>>(
  path: string,
  body: Record<string, unknown>,
): Promise<ApiEnvelope<T, M>> {
  const response = await fetch(`${API_BASE_URL}${path}`, {
    method: 'PATCH',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  })
  const payload = (await response.json()) as ApiEnvelope<T, M> & { message?: string }
  if (!response.ok) throw new Error(payload.message ?? `Permintaan gagal (HTTP ${response.status})`)
  return payload
}

export async function postFormData<T, M = Record<string, unknown>>(
  path: string,
  formData: FormData,
): Promise<ApiEnvelope<T, M>> {
  const response = await fetch(`${API_BASE_URL}${path}`, {
    method: 'POST',
    headers: { Accept: 'application/json' },
    body: formData,
  })
  const payload = (await response.json()) as ApiEnvelope<T, M> & { message?: string }
  if (!response.ok) throw new Error(payload.message ?? `Pengiriman gagal (HTTP ${response.status})`)
  return payload
}

export async function deleteJson<T, M = Record<string, unknown>>(
  path: string,
): Promise<ApiEnvelope<T, M>> {
  const response = await fetch(`${API_BASE_URL}${path}`, {
    method: 'DELETE',
    headers: { Accept: 'application/json' },
  })
  const payload = (await response.json()) as ApiEnvelope<T, M> & { message?: string }
  if (!response.ok) throw new Error(payload.message ?? `Permintaan gagal (HTTP ${response.status})`)
  return payload
}

export interface BatasanDataPayload {
  tahun: number
  prinsip_kejujuran: string[]
  ringkasan_kelengkapan: {
    total_paket: number
    paket_tanpa_hps_terbuka: number
    paket_tanpa_nilai_kontrak_terbuka: number
    dokumen_rab_perlu_ppid: number
  }
  sumber_pipeline: Array<{
    kode: string
    nama: string
    base_url: string
    robots_allowed: boolean
    status: string
    last_success_at: string | null
    catatan_batasan: string | null
  }>
}

export interface PapanKeterbukaanPayload {
  tahun: number
  provinsi: PapanKeterbukaanProvinsiItem[]
  statistik_ppid: Record<string, number>
}

export interface PpidCreateResult {
  public_id: string
  token: string
  status: string
  dokumen_diminta: string[]
  hash_bukti: string
  pdf_url: string
  keberatan_pdf_url: string
}

export interface LanggananResult {
  id: number
  channel: string
  status: string
  frekuensi: 'harian' | 'mingguan'
  filter: {
    wilayah?: string
    paket_public_id?: string
  }
  unsubscribe_token: string
}
