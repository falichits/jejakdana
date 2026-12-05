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
  LevelPembelanjaan,
  PaketAnggaranComparisonMeta,
  PaketDetail,
  PaketDokumenMeta,
  PaketIndexMeta,
  PaketListItem,
  PaketPesertaItem,
  PaketSortOption,
  PenerimaManfaatIndexMeta,
  PenerimaManfaatItem,
  PenyediaDetail,
  PenyediaShowMeta,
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
  LevelPembelanjaan,
  PaketAnggaranComparisonMeta,
  PaketDetail,
  PaketDokumenMeta,
  PaketIndexMeta,
  PaketListItem,
  PaketPesertaItem,
  PaketSortOption,
  PenerimaManfaatIndexMeta,
  PenerimaManfaatItem,
  PenyediaDetail,
  PenyediaShowMeta,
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

const configuredApiBase = import.meta.env.VITE_API_BASE_URL?.trim()
export const API_BASE_URL = configuredApiBase ? configuredApiBase.replace(/\/$/, '') : ''

export async function fetchJson<T, M = Record<string, unknown>>(
  path: string,
  signal?: AbortSignal,
): Promise<ApiEnvelope<T, M>> {
  const response = await fetch(`${API_BASE_URL}${path}`, {
    headers: { Accept: 'application/json' },
    signal,
  })
  if (!response.ok) throw new Error(`API request failed: HTTP ${response.status}`)
  return response.json() as Promise<ApiEnvelope<T, M>>
}
