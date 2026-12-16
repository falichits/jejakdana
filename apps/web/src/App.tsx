import { lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import {
  ISLAND_REGIONS,
  buildMapillaryUrl,
  buildStreetViewUrl,
  findIslandById,
  type MapRegionPin,
  type MapViewport,
  type PinLevel,
  type ViewportStateEvent,
} from './mapHelpers'
import { ProjectThumbnail } from './ProjectThumbnail'
import {
  ArrowLeft,
  ArrowUpRight,
  Box,
  Building2,
  Check,
  CircleAlert,
  Compass,
  ExternalLink,
  FileText,
  HardHat,
  Layers,
  PanelRightClose,
  PanelRightOpen,
  RotateCcw,
  Search,
  ShieldCheck,
  SlidersHorizontal,
  Users,
  WalletCards,
  X,
} from 'lucide-react'
import './App.css'
import {
  LaporanWargaPanel,
  PerubahanPanel,
  PpidGeneratorPanel,
  TanggapanResmiPanel,
  TransparansiPanel,
} from './Sprint3Panels'
import {
  API_BASE_URL,
  fetchJson,
  type AnggaranIndexMeta,
  type AnggaranKegiatanItem,
  type DokumenItem,
  type FinancialField,
  type GroupedSearchResult,
  type LapisDanaResponse,
  type Package,
  type PaketAnggaranComparisonMeta,
  type PaketDetail,
  type PaketDokumenMeta,
  type PaketIndexMeta,
  type PaketSortOption,
  type PenerimaManfaatIndexMeta,
  type PenerimaManfaatItem,
  type PenyediaDetail,
  type ProvenanceLabel,
  type RabComparisonItem,
  type SearchMeta,
  type WilayahDetail,
  type WilayahPinItem,
  type WilayahTipe,
} from './api'

function mapWilayahTipeToPinLevel(tipe: WilayahTipe): PinLevel {
  if (tipe === 'nasional') return 'pulau'
  if (tipe === 'provinsi') return 'provinsi'
  if (tipe === 'kabupaten') return 'kabupaten'
  if (tipe === 'kecamatan') return 'kecamatan'
  return 'desa'
}

const InteractiveMap = lazy(() => import('./InteractiveMap'))

type MainTab = 'proyek' | 'anggaran' | 'penerima' | 'transparansi'
type DetailTab = 'ringkasan' | 'rab' | 'dokumen' | 'penyedia' | 'perubahan' | 'laporan' | 'ppid' | 'tanggapan'

const provenanceLabels: Record<ProvenanceLabel, string> = {
  portal: '○ Portal',
  resmi: '✓ Resmi',
  permohonan: '◇ Permohonan',
  warga: '● Warga',
  sistem: 'Σ Sistem',
  belum_tersedia: '— Belum tersedia',
}

const sortLabels: Record<PaketSortOption, string> = {
  pagu_desc: 'Pagu tertinggi',
  pagu_asc: 'Pagu terendah',
  terbaru: 'Terbaru',
  tenggat_asc: 'Tenggat terdekat',
}

const metodeAwam: Record<string, string> = {
  tender: 'Lelang terbuka untuk semua penyedia yang memenuhi syarat',
  tender_cepat: 'Lelang terbuka dipercepat berbasis kinerja penyedia',
  seleksi: 'Pemilihan terbuka khusus jasa konsultansi',
  penunjukan_langsung: 'Penunjukan langsung tanpa lelang terbuka (kondisi tertentu)',
  pengadaan_langsung: 'Pembelian langsung bernilai kecil sesuai batas regulasi',
  swakelola: 'Dikerjakan langsung oleh instansi atau masyarakat desa',
  e_purchasing: 'Pembelian langsung melalui katalog elektronik pemerintah (e-Katalog)',
}

const pinLevelLabels: Record<PinLevel, string> = {
  pulau: 'Pulau / Kawasan',
  provinsi: 'Provinsi',
  kabupaten: 'Kab/Kota',
  kecamatan: 'Kecamatan',
  desa: 'Sub-Data / Desa',
}

const ZOOM_TIERS: Array<{ level: PinLevel; label: string; targetZoom: number }> = [
  { level: 'pulau', label: 'Pulau', targetZoom: 4.55 },
  { level: 'provinsi', label: 'Provinsi', targetZoom: 6.0 },
  { level: 'kabupaten', label: 'Kab/Kota', targetZoom: 8.4 },
  { level: 'kecamatan', label: 'Kecamatan', targetZoom: 11.0 },
  { level: 'desa', label: 'Sub-Data', targetZoom: 13.2 },
]

const ZOOM_BY_WILAYAH_TIPE: Record<string, number> = {
  nasional: 4.55,
  provinsi: 6.1,
  kabupaten: 8.6,
  kecamatan: 11.2,
  desa: 13.5,
  kelurahan: 13.5,
}

type FilterState = {
  wilayah: string
  wilayahNama: string
  nationalOnly: boolean
  tahun: string
  dana: string
  jenis: string
  kategoriPengadaan: '' | 'tender' | 'non_tender'
  metode: string
  status: string
  tingkatTemuan: string
  sort: PaketSortOption
}

function isNonTenderMetode(metode: string): boolean {
  return metode === 'pengadaan_langsung' || metode === 'penunjukan_langsung' || metode === 'e_purchasing' || metode === 'swakelola'
}

function readInitialFilters(): FilterState {
  const params = new URLSearchParams(window.location.search)
  const rawSort = params.get('sort')
  const sort: PaketSortOption = rawSort === 'pagu_asc' || rawSort === 'terbaru' || rawSort === 'tenggat_asc'
    ? rawSort
    : 'pagu_desc'
  const rawKat = params.get('kategori')
  const kategoriPengadaan: '' | 'tender' | 'non_tender' = rawKat === 'tender' || rawKat === 'non_tender' ? rawKat : ''

  return {
    wilayah: params.get('wilayah') ?? '00',
    wilayahNama: '',
    nationalOnly: params.get('scope') !== 'subtree',
    tahun: params.get('tahun') ?? '2026',
    dana: params.get('dana') ?? '',
    jenis: params.get('jenis') ?? '',
    kategoriPengadaan,
    metode: params.get('metode') ?? '',
    status: params.get('status') ?? '',
    tingkatTemuan: params.get('tingkat_temuan') ?? '',
    sort,
  }
}

function formatRupiah(value: string | number | null): string | null {
  if (value === null) return null
  const numeric = typeof value === 'number' ? value : Number(value)
  if (!Number.isFinite(numeric)) return null
  return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(numeric)
}

function formatCompactRupiah(value: string | number | null): string {
  if (value === null) return '—'
  const numeric = typeof value === 'number' ? value : Number(value)
  if (!Number.isFinite(numeric)) return '—'
  const abs = Math.abs(numeric)
  if (abs >= 1_000_000_000_000) return `Rp ${(numeric / 1_000_000_000_000).toLocaleString('id-ID', { maximumFractionDigits: 2 })} T`
  if (abs >= 1_000_000_000) return `Rp ${(numeric / 1_000_000_000).toLocaleString('id-ID', { maximumFractionDigits: 2 })} M`
  if (abs >= 1_000_000) return `Rp ${(numeric / 1_000_000).toLocaleString('id-ID', { maximumFractionDigits: 1 })} Jt`
  return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(numeric)
}

function resolvePaketLevel(paket: Package): PinLevel {
  if (paket.level_pembelanjaan === 'pusat') return 'pulau'
  if (paket.level_pembelanjaan === 'provinsi') return 'provinsi'
  if (paket.level_pembelanjaan === 'kecamatan') return 'kecamatan'
  if (paket.level_pembelanjaan === 'desa' || paket.level_pembelanjaan === 'rt_rw') return 'desa'
  return mapWilayahTipeToPinLevel(paket.wilayah?.tipe ?? 'kabupaten')
}

function MapPane({
  pins,
  activeKodeBps,
  activeZoomLevel,
  effectivePinLevel,
  currentZoom,
  is3D,
  priorityOnly,
  priorityPinCount,
  sidebarOpen,
  onToggle3D,
  onTogglePriorityOnly,
  onToggleSidebar,
  onSelectRegion,
  onSelectIsland,
  onViewportChange,
  onJumpZoomLevel,
  onResetIndonesia,
  regionLabel,
  totalPackages,
  boundaryUrl,
  viewport,
  searchSlot,
}: {
  pins: MapRegionPin[]
  activeKodeBps: string
  activeZoomLevel: PinLevel
  effectivePinLevel: PinLevel
  currentZoom: number
  is3D: boolean
  priorityOnly: boolean
  priorityPinCount: number
  sidebarOpen: boolean
  onToggle3D: () => void
  onTogglePriorityOnly: () => void
  onToggleSidebar: () => void
  onSelectRegion: (kodeBps: string, nama: string, openSidebar?: boolean) => void
  onSelectIsland: (islandId: string) => void
  onViewportChange: (state: ViewportStateEvent) => void
  onJumpZoomLevel: (targetZoom: number) => void
  onResetIndonesia: () => void
  regionLabel: string
  totalPackages: number | null
  boundaryUrl: string
  viewport?: MapViewport
  searchSlot: ReactNode
}) {
  return (
    <section className="map-panel" aria-label="Peta interaktif 3D Indonesia">
      <Suspense fallback={<div className="map-fallback" role="status"><strong>Memuat peta 3D Indonesia…</strong><span>Menyiapkan layer OpenFreeMap.</span></div>}>
        <InteractiveMap
          pins={pins}
          activeKodeBps={activeKodeBps}
          activeZoomLevel={effectivePinLevel}
          is3D={is3D}
          onSelectRegion={onSelectRegion}
          onSelectIsland={onSelectIsland}
          onViewportChange={onViewportChange}
          boundaryUrl={boundaryUrl}
          viewport={viewport}
        />
      </Suspense>

      <div className="map-overlay-header">
        <div className="map-top-left">
          <button type="button" className="brand-pill" onClick={onResetIndonesia} title="Kembali ke tampilan penuh Indonesia">
            <span className="brand-mark"><HardHat size={17} /></span>
            <span className="brand-text">
              <strong>JejakDana</strong>
            </span>
          </button>
          <div className="map-floating-search">
            {searchSlot}
          </div>
        </div>

        <div className="map-top-right">
          <button
            type="button"
            className={`map-float-btn priority-filter ${priorityOnly ? 'active-priority' : ''}`}
            onClick={onTogglePriorityOnly}
            aria-pressed={priorityOnly}
            title="Saring pin wilayah yang memiliki temuan prioritas"
          >
            <CircleAlert size={15} />
            <span>Temuan Prioritas</span>
            {priorityPinCount > 0 && (
              <span className="priority-count-pill num">{priorityPinCount}</span>
            )}
          </button>
          <button
            type="button"
            className={`map-float-btn ${is3D ? 'active' : ''}`}
            onClick={onToggle3D}
            aria-pressed={is3D}
            title="Ubah sudut pandang peta 3D / 2D"
          >
            <Box size={15} />
            <span>{is3D ? '3D Aktif' : 'Mode 3D'}</span>
          </button>
          <button
            type="button"
            className={`map-float-btn primary ${sidebarOpen ? 'open' : ''}`}
            onClick={onToggleSidebar}
            aria-expanded={sidebarOpen}
            aria-controls="main-content"
          >
            {sidebarOpen ? <PanelRightClose size={16} /> : <PanelRightOpen size={16} />}
            <span>{sidebarOpen ? 'Tutup Panel' : 'Buka Panel Data'}</span>
            {!sidebarOpen && (
              <span className="float-badge num">{totalPackages ?? '—'}</span>
            )}
          </button>
        </div>
      </div>

      <div className="zoom-hierarchy-dock" role="region" aria-label="Level hierarki zoom peta">
        <div className="zoom-dock-head">
          <span className="zoom-dock-title">
            <Layers size={13} /> Level Peta: <strong>{pinLevelLabels[effectivePinLevel]}</strong>
          </span>
          <span className="zoom-dock-meta num">
            Zoom {currentZoom.toFixed(1)} · {pins.length} wilayah aktif
            {activeZoomLevel === 'desa' && effectivePinLevel === 'kecamatan' ? ' (belum ada sub-data desa)' : ''}
            {' '}· {regionLabel}
          </span>
        </div>
        <div className="zoom-tier-pills" role="group" aria-label="Lompat ke level zoom">
          {ZOOM_TIERS.map((tier) => (
            <button
              key={tier.level}
              type="button"
              className={`zoom-tier-btn level-${tier.level} ${effectivePinLevel === tier.level ? 'active' : ''}`}
              onClick={() => onJumpZoomLevel(tier.targetZoom)}
            >
              <i className={`pin-dot level-${tier.level}`} />
              <span>{tier.label}</span>
            </button>
          ))}
        </div>
      </div>
    </section>
  )
}

function App() {
  const [filters, setFilters] = useState<FilterState>(() => readInitialFilters())
  const [tab, setTab] = useState<MainTab>('proyek')
  const [selectedPaketId, setSelectedPaketId] = useState<string | null>(null)
  const [detailTab, setDetailTab] = useState<DetailTab>('ringkasan')
  const [ppidRequestedDoc, setPpidRequestedDoc] = useState<string | undefined>(undefined)

  const [query, setQuery] = useState('')
  const [searchOpenAt, setSearchOpenAt] = useState<'map' | 'sidebar' | null>(null)
  const [searchResults, setSearchResults] = useState<GroupedSearchResult | null>(null)
  const [searchLoading, setSearchLoading] = useState(false)
  const [sidebarOpen, setSidebarOpen] = useState(false)
  const [is3D, setIs3D] = useState(false)
  const [priorityOnly, setPriorityOnly] = useState(false)
  const [zoomLevel, setZoomLevel] = useState<PinLevel>('pulau')
  const [currentZoom, setCurrentZoom] = useState<number>(4.55)
  const [viewportBbox, setViewportBbox] = useState<[number, number, number, number] | null>(null)
  const [selectedIslandId, setSelectedIslandId] = useState<string | null>(null)
  const [flyToViewport, setFlyToViewport] = useState<MapViewport | undefined>(undefined)
  const flyNonceRef = useRef(0)
  const pendingFlyKodeRef = useRef<string | null>(null)
  const [filterOpen, setFilterOpen] = useState(false)
  const [copiedNotice, setCopiedNotice] = useState(false)

  const [provincePins, setProvincePins] = useState<WilayahPinItem[]>([])
  const [pinItems, setPinItems] = useState<WilayahPinItem[]>([])
  const [kecamatanPins, setKecamatanPins] = useState<WilayahPinItem[]>([])
  const [packages, setPackages] = useState<Package[]>([])
  const [regionDetail, setRegionDetail] = useState<WilayahDetail | null>(null)
  const [lapisDana, setLapisDana] = useState<LapisDanaResponse | null>(null)
  const [anggaranItems, setAnggaranItems] = useState<AnggaranKegiatanItem[]>([])
  const [anggaranMeta, setAnggaranMeta] = useState<AnggaranIndexMeta | null>(null)
  const [penerimaItems, setPenerimaItems] = useState<PenerimaManfaatItem[]>([])
  const [penerimaMeta, setPenerimaMeta] = useState<PenerimaManfaatIndexMeta | null>(null)

  const [totalPackages, setTotalPackages] = useState<number | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  const [detail, setDetail] = useState<PaketDetail | null>(null)
  const [detailLoading, setDetailLoading] = useState(false)
  const [rabItems, setRabItems] = useState<RabComparisonItem[]>([])
  const [rabMeta, setRabMeta] = useState<PaketAnggaranComparisonMeta | null>(null)
  const [dokumenItems, setDokumenItems] = useState<DokumenItem[]>([])
  const [dokumenMeta, setDokumenMeta] = useState<PaketDokumenMeta | null>(null)
  const [penyediaDetail, setPenyediaDetail] = useState<PenyediaDetail | null>(null)

  const activeKode = filters.wilayah || '00'

  // Sinkronkan filter aktif ke URL.
  useEffect(() => {
    const params = new URLSearchParams()
    if (activeKode !== '00') params.set('wilayah', activeKode)
    if (activeKode === '00' && !filters.nationalOnly) params.set('scope', 'subtree')
    if (filters.dana) params.set('dana', filters.dana)
    if (filters.jenis) params.set('jenis', filters.jenis)
    if (filters.kategoriPengadaan) params.set('kategori', filters.kategoriPengadaan)
    if (filters.metode) params.set('metode', filters.metode)
    if (filters.status) params.set('status', filters.status)
    if (filters.tingkatTemuan) params.set('tingkat_temuan', filters.tingkatTemuan)
    if (filters.sort !== 'pagu_desc') params.set('sort', filters.sort)
    const nextSearch = params.toString()
    const nextUrl = nextSearch ? `${window.location.pathname}?${nextSearch}` : window.location.pathname
    window.history.replaceState(null, '', nextUrl)
  }, [activeKode, filters.nationalOnly, filters.tahun, filters.dana, filters.jenis, filters.kategoriPengadaan, filters.metode, filters.status, filters.tingkatTemuan, filters.sort])

  const bboxKey = viewportBbox
    ? viewportBbox.map((n) => n.toFixed(2)).join(',')
    : ''

  // Muat 38 provinsi sekali per tahun untuk agregasi Level 1 (Pulau) & Level 2 (Provinsi, termasuk DIY terpisah).
  useEffect(() => {
    const controller = new AbortController()
    fetchJson<WilayahPinItem[]>(`/api/v1/wilayah/pins?tahun=${filters.tahun}&level=provinsi`, controller.signal)
      .then((res) => {
        if (!controller.signal.aborted) setProvincePins(res.data)
      })
      .catch(() => {
        if (!controller.signal.aborted) setProvincePins([])
      })
    return () => controller.abort()
  }, [filters.tahun])

  // Muat pin Kab/Kota, Kecamatan, atau Sub-Data Desa sesuai level zoom & viewport bbox.
  useEffect(() => {
    if (zoomLevel === 'pulau' || zoomLevel === 'provinsi') return
    const controller = new AbortController()
    const params = new URLSearchParams({
      tahun: filters.tahun,
      level: zoomLevel,
    })
    if (bboxKey) {
      params.set('bbox', bboxKey)
    }

    if (zoomLevel === 'desa') {
      const kecParams = new URLSearchParams({ tahun: filters.tahun, level: 'kecamatan' })
      if (bboxKey) kecParams.set('bbox', bboxKey)
      Promise.all([
        fetchJson<WilayahPinItem[]>(`/api/v1/wilayah/pins?${params.toString()}`, controller.signal).catch(() => null),
        fetchJson<WilayahPinItem[]>(`/api/v1/wilayah/pins?${kecParams.toString()}`, controller.signal).catch(() => null),
      ]).then(([desaRes, kecRes]) => {
        if (controller.signal.aborted) return
        setPinItems(desaRes?.data ?? [])
        setKecamatanPins(kecRes?.data ?? [])
      })
    } else {
      fetchJson<WilayahPinItem[]>(`/api/v1/wilayah/pins?${params.toString()}`, controller.signal)
        .then((res) => {
          if (controller.signal.aborted) return
          setPinItems(res.data)
          if (zoomLevel === 'kecamatan') setKecamatanPins(res.data)
        })
        .catch(() => {
          if (!controller.signal.aborted) setPinItems([])
        })
    }
    return () => controller.abort()
  }, [filters.tahun, zoomLevel, bboxKey])

  const selectedIsland = useMemo(() => findIslandById(selectedIslandId), [selectedIslandId])

  // Muat daftar proyek, ringkasan anggaran wilayah, belanja operasional, dan desa/RT-RW untuk wilayah atau pulau terpilih.
  useEffect(() => {
    const controller = new AbortController()

    async function load() {
      setLoading(true)
      setError(null)
      try {
        const paketParams = new URLSearchParams({
          tahun: filters.tahun,
          per_page: '50',
          sort: filters.sort,
        })
        if (selectedIsland) {
          paketParams.set('wilayah_list', selectedIsland.provinceCodes.join(','))
        } else {
          paketParams.set('wilayah', activeKode)
          if (activeKode === '00' && filters.nationalOnly) {
            paketParams.set('scope', 'direct')
          }
        }
        if (filters.dana) paketParams.set('dana', filters.dana)
        if (filters.jenis) paketParams.set('jenis', filters.jenis)
        if (filters.kategoriPengadaan) paketParams.set('kategori_pengadaan', filters.kategoriPengadaan)
        if (filters.metode) paketParams.set('metode', filters.metode)
        if (filters.status) paketParams.set('status', filters.status)
        if (filters.tingkatTemuan) paketParams.set('tingkat_temuan', filters.tingkatTemuan)

        const modeParams = new URLSearchParams({ tahun: filters.tahun, per_page: '30' })
        if (!selectedIsland && activeKode !== '00') modeParams.set('wilayah', activeKode)

        const [paketRes, showRes, lapisRes, anggaranRes, penerimaRes] = await Promise.all([
          fetchJson<Package[], PaketIndexMeta>(`/api/v1/paket?${paketParams.toString()}`, controller.signal),
          selectedIsland
            ? Promise.resolve(null)
            : fetchJson<WilayahDetail>(`/api/v1/wilayah/${activeKode}?tahun=${filters.tahun}`, controller.signal).catch(() => null),
          selectedIsland
            ? Promise.resolve(null)
            : fetchJson<LapisDanaResponse>(`/api/v1/wilayah/${activeKode}/lapis-dana?tahun=${filters.tahun}`, controller.signal).catch(() => null),
          fetchJson<AnggaranKegiatanItem[], AnggaranIndexMeta>(`/api/v1/anggaran?${modeParams.toString()}`, controller.signal).catch(() => null),
          fetchJson<PenerimaManfaatItem[], PenerimaManfaatIndexMeta>(`/api/v1/penerima-manfaat?${modeParams.toString()}`, controller.signal).catch(() => null),
        ])

        setPackages(paketRes.data)
        setTotalPackages(paketRes.meta.pagination?.total ?? paketRes.data.length)
        setRegionDetail(showRes?.data ?? null)
        setLapisDana(lapisRes?.data ?? null)
        setAnggaranItems(anggaranRes?.data ?? [])
        setAnggaranMeta(anggaranRes?.meta ?? null)
        setPenerimaItems(penerimaRes?.data ?? [])
        setPenerimaMeta(penerimaRes?.meta ?? null)
      } catch (cause) {
        if (controller.signal.aborted) return
        setError(cause instanceof Error ? cause.message : 'Gagal memuat data')
      } finally {
        if (!controller.signal.aborted) setLoading(false)
      }
    }

    void load()
    return () => controller.abort()
  }, [activeKode, selectedIsland, filters.nationalOnly, filters.tahun, filters.dana, filters.jenis, filters.kategoriPengadaan, filters.metode, filters.status, filters.tingkatTemuan, filters.sort])

  // Pencarian terkelompok (/api/v1/cari) debounced 250ms, min 2 karakter.
  useEffect(() => {
    const trimmed = query.trim()
    if (trimmed.length < 2) return

    const controller = new AbortController()
    const timer = window.setTimeout(async () => {
      setSearchLoading(true)
      try {
        const response = await fetchJson<GroupedSearchResult, SearchMeta>(
          `/api/v1/cari?q=${encodeURIComponent(trimmed)}`,
          controller.signal,
        )
        setSearchResults(response.data)
      } catch {
        if (!controller.signal.aborted) setSearchResults(null)
      } finally {
        if (!controller.signal.aborted) setSearchLoading(false)
      }
    }, 250)

    return () => {
      window.clearTimeout(timer)
      controller.abort()
    }
  }, [query])

  const hasSearchQuery = query.trim().length >= 2
  const visibleSearchResults = hasSearchQuery ? searchResults : null
  const isSearchLoading = hasSearchQuery && searchLoading

  // Muat berkas detail LPSE + RAB + Dokumen + Penyedia hanya saat pengguna memilih satu proyek dari daftar.
  useEffect(() => {
    if (!selectedPaketId) return

    const controller = new AbortController()
    let active = true

    async function loadDetail() {
      setDetailLoading(true)
      try {
        const [detailRes, rabRes, docRes] = await Promise.all([
          fetchJson<PaketDetail>(`/api/v1/paket/${selectedPaketId}`, controller.signal),
          fetchJson<RabComparisonItem[], PaketAnggaranComparisonMeta>(`/api/v1/paket/${selectedPaketId}/anggaran`, controller.signal).catch(() => null),
          fetchJson<DokumenItem[], PaketDokumenMeta>(`/api/v1/paket/${selectedPaketId}/dokumen`, controller.signal).catch(() => null),
        ])
        if (!active || controller.signal.aborted) return
        setDetail(detailRes.data)
        setRabItems(rabRes?.data ?? [])
        setRabMeta(rabRes?.meta ?? null)
        setDokumenItems(docRes?.data ?? [])
        setDokumenMeta(docRes?.meta ?? null)

        const winnerId = detailRes.data.penyedia_pemenang?.public_id
        if (winnerId) {
          const penyediaRes = await fetchJson<PenyediaDetail>(`/api/v1/penyedia/${winnerId}`, controller.signal).catch(() => null)
          if (active && !controller.signal.aborted) {
            setPenyediaDetail(penyediaRes?.data ?? null)
          }
        } else {
          setPenyediaDetail(null)
        }
      } catch {
        if (active && !controller.signal.aborted) {
          setDetail(null)
          setRabItems([])
          setRabMeta(null)
          setDokumenItems([])
          setDokumenMeta(null)
          setPenyediaDetail(null)
        }
      } finally {
        if (active && !controller.signal.aborted) setDetailLoading(false)
      }
    }

    void loadDetail()
    return () => {
      active = false
      controller.abort()
    }
  }, [selectedPaketId])

  const activeDetail = selectedPaketId && detail?.public_id === selectedPaketId ? detail : null
  const activeRabMeta = selectedPaketId && rabMeta?.paket.public_id === selectedPaketId ? rabMeta : null
  const activeRabItems = activeRabMeta ? rabItems : []
  const activeDokumenMeta = selectedPaketId && dokumenMeta?.paket.public_id === selectedPaketId ? dokumenMeta : null
  const activeDokumenItems = activeDokumenMeta ? dokumenItems : []
  const activePenyedia = activeDetail?.penyedia_pemenang?.public_id && penyediaDetail?.penyedia.public_id === activeDetail.penyedia_pemenang.public_id
    ? penyediaDetail
    : null

  // Agregat Level 1 (Pulau / Kawasan Besar) dihitung langsung dari 38 provinsi nyata di API
  const islandStats = useMemo(() => {
    return ISLAND_REGIONS.map((island) => {
      const matchedProvinces = provincePins.filter((p) => island.provinceCodes.includes(p.kode_bps))
      const totalPaket = matchedProvinces.reduce((sum, p) => sum + p.total_paket, 0)
      const totalPagu = matchedProvinces.reduce((sum, p) => sum + Number(p.total_pagu || 0), 0)
      const temuanPrioritas = matchedProvinces.reduce((sum, p) => sum + p.temuan_prioritas, 0)
      return {
        island,
        provinces: matchedProvinces,
        totalPaket,
        totalPagu,
        temuanPrioritas,
      }
    })
  }, [provincePins])

  const activeIslandStats = useMemo(
    () => (selectedIsland ? islandStats.find((s) => s.island.id === selectedIsland.id) ?? null : null),
    [selectedIsland, islandStats],
  )

  // Level efektif: jika zoom berada di Level 5 (desa) tapi area viewport belum punya sub-data nyata,
  // pertahankan Level 4 (kecamatan) agar tidak menampilkan data kosong/palsu.
  const effectivePinLevel: PinLevel = zoomLevel === 'desa' && pinItems.length === 0 && kecamatanPins.length > 0
    ? 'kecamatan'
    : zoomLevel

  const allMapPins = useMemo<MapRegionPin[]>(() => {
    if (effectivePinLevel === 'pulau') {
      return islandStats.map(({ island, totalPaket, totalPagu, temuanPrioritas }) => ({
        kodeBps: island.kodeBps,
        name: island.name,
        level: 'pulau' as const,
        levelLabel: pinLevelLabels.pulau,
        projectCount: totalPaket,
        priorityFindings: temuanPrioritas,
        budgetLabel: formatCompactRupiah(totalPagu > 0 ? totalPagu : null),
        coordinates: island.center,
        islandId: island.id,
      }))
    }

    const sourcePins = effectivePinLevel === 'provinsi'
      ? provincePins
      : (zoomLevel === 'desa' && effectivePinLevel === 'kecamatan' ? kecamatanPins : pinItems)

    return sourcePins.flatMap((pin) => {
      if (!pin.centroid) return []
      const level = mapWilayahTipeToPinLevel(pin.tipe)
      if (level !== effectivePinLevel) return []
      const count = pin.kode_bps === '00' ? (pin.direct_paket || pin.total_paket) : pin.total_paket
      return [{
        kodeBps: pin.kode_bps,
        name: pin.nama,
        level,
        levelLabel: pinLevelLabels[level],
        projectCount: count,
        priorityFindings: pin.temuan_prioritas,
        budgetLabel: formatCompactRupiah(pin.total_pagu),
        coordinates: [pin.centroid.lng, pin.centroid.lat] as [number, number],
      }]
    })
  }, [effectivePinLevel, islandStats, provincePins, pinItems, kecamatanPins, zoomLevel])

  const priorityPinCount = useMemo(
    () => allMapPins.filter((pin) => pin.priorityFindings > 0).length,
    [allMapPins],
  )

  const mapPins = useMemo<MapRegionPin[]>(
    () => (priorityOnly ? allMapPins.filter((pin) => pin.priorityFindings > 0) : allMapPins),
    [allMapPins, priorityOnly],
  )

  const activeRegionDetail = regionDetail?.kode_bps === activeKode ? regionDetail : null

  const handleViewportChange = useCallback((state: ViewportStateEvent) => {
    setZoomLevel(state.level)
    setCurrentZoom(state.zoom)
    setViewportBbox(state.bbox)
  }, [])

  const jumpToZoomLevel = useCallback((targetZoom: number) => {
    flyNonceRef.current += 1
    setFlyToViewport({ zoom: targetZoom, nonce: flyNonceRef.current })
  }, [])

  const triggerFlyToRegion = useCallback((kodeBps: string, centroid: { lat: number; lng: number } | null | undefined, tipe?: string) => {
    if (kodeBps === '00') {
      flyNonceRef.current += 1
      setFlyToViewport({ center: [117.5, -2.2], zoom: 4.55, nonce: flyNonceRef.current })
      return
    }
    if (centroid) {
      flyNonceRef.current += 1
      setFlyToViewport({
        center: [centroid.lng, centroid.lat],
        zoom: ZOOM_BY_WILAYAH_TIPE[tipe ?? ''] ?? 8.6,
        nonce: flyNonceRef.current,
      })
    }
  }, [])

  // Jika pengguna memilih wilayah dari pencarian/breadcrumb dan koordinatnya baru tersedia setelah regionDetail dimuat, arahkan peta ke sana.
  useEffect(() => {
    const pendingKode = pendingFlyKodeRef.current
    if (!pendingKode || !activeRegionDetail || activeRegionDetail.kode_bps !== pendingKode) return
    pendingFlyKodeRef.current = null
    if (activeRegionDetail.centroid) {
      flyNonceRef.current += 1
      const nextViewport: MapViewport = {
        center: [activeRegionDetail.centroid.lng, activeRegionDetail.centroid.lat],
        zoom: ZOOM_BY_WILAYAH_TIPE[activeRegionDetail.tipe] ?? 8.6,
        nonce: flyNonceRef.current,
      }
      window.setTimeout(() => setFlyToViewport(nextViewport), 0)
    }
  }, [activeRegionDetail])

  const selectIsland = useCallback((islandId: string) => {
    setSelectedIslandId(islandId)
    setFilters((prev) => ({
      ...prev,
      wilayah: '00',
      wilayahNama: '',
    }))
    setSelectedPaketId(null)
    setTab('proyek')
    setSearchOpenAt(null)
    setSidebarOpen(true)
  }, [])

  const selectRegion = useCallback((kodeBps: string, nama: string, openSidebar = true, shouldFly = false) => {
    const targetKode = kodeBps || '00'
    setSelectedIslandId(null)
    setFilters((prev) => ({
      ...prev,
      wilayah: targetKode,
      wilayahNama: nama,
    }))
    setSelectedPaketId(null)
    setTab('proyek')
    setSearchOpenAt(null)
    if (openSidebar) setSidebarOpen(true)

    if (shouldFly) {
      if (targetKode === '00') {
        pendingFlyKodeRef.current = null
        triggerFlyToRegion('00', null, 'nasional')
      } else {
        const match = [...provincePins, ...pinItems, ...kecamatanPins].find(
          (pin) => pin.kode_bps === targetKode && pin.centroid !== null,
        )
        if (match?.centroid) {
          pendingFlyKodeRef.current = null
          triggerFlyToRegion(targetKode, match.centroid, match.tipe)
        } else {
          pendingFlyKodeRef.current = targetKode
        }
      }
    }
  }, [provincePins, pinItems, kecamatanPins, triggerFlyToRegion])

  const openProjectDetail = useCallback((publicId: string) => {
    setSelectedPaketId(publicId)
    setTab('proyek')
    setDetailTab('ringkasan')
    setSearchOpenAt(null)
    setSidebarOpen(true)
  }, [])

  const resetFilters = useCallback(() => {
    setSelectedIslandId(null)
    setFilters({
      wilayah: '00',
      wilayahNama: '',
      nationalOnly: true,
      tahun: '2026',
      dana: '',
      jenis: '',
      kategoriPengadaan: '',
      metode: '',
      status: '',
      tingkatTemuan: '',
      sort: 'pagu_desc',
    })
    setSelectedPaketId(null)
    setTab('proyek')
    setQuery('')
    setSearchResults(null)
    setSearchOpenAt(null)
    pendingFlyKodeRef.current = null
    triggerFlyToRegion('00', null, 'nasional')
  }, [triggerFlyToRegion])

  const shareCurrentView = useCallback(async () => {
    try {
      await navigator.clipboard.writeText(window.location.href)
      setCopiedNotice(true)
      window.setTimeout(() => setCopiedNotice(false), 2500)
    } catch {
      setCopiedNotice(false)
    }
  }, [])

  const priority = selectedIsland && activeIslandStats
    ? activeIslandStats.temuanPrioritas
    : packages.reduce((sum, paket) => sum + paket.temuan_summary.prioritas_count, 0)
  const regionLabel = selectedIsland
    ? `Pulau ${selectedIsland.name}`
    : (activeRegionDetail?.nama ?? (filters.wilayahNama || (activeKode === '00' ? 'Indonesia' : `Wilayah ${activeKode}`)))
  const regionLevelLabel = selectedIsland
    ? 'Kawasan Pulau'
    : activeRegionDetail
      ? pinLevelLabels[mapWilayahTipeToPinLevel(activeRegionDetail.tipe)]
      : activeKode === '00'
        ? 'Nasional (APBN)'
        : activeKode.length === 2
          ? 'Provinsi'
          : activeKode.length === 4
            ? 'Kab/Kota'
            : activeKode.length === 6
              ? 'Kecamatan'
              : 'Desa/Kelurahan'
  const boundaryUrl = `${API_BASE_URL}/api/v1/wilayah/00/geojson?zoom=nasional&tahun=${filters.tahun}`

  const breadcrumbs = selectedIsland
    ? [
        { kode_bps: '00', nama: 'Indonesia', tipe: 'nasional' as const },
        { kode_bps: selectedIsland.kodeBps, nama: `Pulau ${selectedIsland.name}`, tipe: 'nasional' as const },
      ]
    : (regionDetail?.breadcrumbs ?? [{ kode_bps: '00', nama: 'Indonesia', tipe: 'nasional' as const }])
  const hasAnyActiveFilter = Boolean(selectedIsland || activeKode !== '00' || filters.dana || filters.jenis || filters.kategoriPengadaan || filters.metode || filters.status || filters.tingkatTemuan)

  const totalBelanjaWilayah = useMemo(() => {
    if (!lapisDana) return null
    const sum = lapisDana.belanja_per_lapis.reduce((acc, item) => acc + item.total_pagu, 0)
    return sum > 0 ? sum : null
  }, [lapisDana])

  const totalTransferWilayah = useMemo(() => {
    if (!lapisDana) return null
    const sum = lapisDana.transfer_terpisah.reduce((acc, item) => acc + item.total_pagu, 0)
    return sum > 0 ? sum : null
  }, [lapisDana])

  const selectedPaketCoords = useMemo(() => {
    if (!selectedPaketId) return null
    const listMatch = packages.find((p) => p.public_id === selectedPaketId)
    return listMatch?.koordinat ?? activeRegionDetail?.centroid ?? null
  }, [selectedPaketId, packages, activeRegionDetail])

  const renderSearchControl = (slot: 'map' | 'sidebar') => (
    <div className="search-wrap">
      <label className="search-box">
        <Search size={16} />
        <input
          value={query}
          onFocus={() => setSearchOpenAt(slot)}
          onChange={(event) => {
            setQuery(event.target.value)
            setSearchOpenAt(slot)
          }}
          placeholder={slot === 'map'
            ? 'Cari wilayah (Surabaya, Dinoyo) atau proyek…'
            : 'Cari wilayah (mis. Surabaya, Sukolilo, Desa) atau proyek…'}
          aria-label="Cari wilayah, proyek, atau penyedia"
        />
        {query && (
          <button
            type="button"
            className="clear-button"
            onClick={() => { setQuery(''); setSearchResults(null); setSearchOpenAt(null) }}
            aria-label="Hapus pencarian"
          >
            ×
          </button>
        )}
      </label>
      {searchOpenAt === slot && (isSearchLoading || visibleSearchResults) && (
        <div className="search-dropdown" role="listbox" aria-label="Hasil pencarian">
          {isSearchLoading && <div className="search-empty">Mencari…</div>}
          {!isSearchLoading && visibleSearchResults && (
            <>
              {visibleSearchResults.proyek.length === 0 && visibleSearchResults.penyedia.length === 0 && visibleSearchResults.wilayah.length === 0 && (
                <div className="search-empty">Tidak ada hasil untuk &ldquo;{query.trim()}&rdquo;.</div>
              )}
              {visibleSearchResults.wilayah.length > 0 && (
                <div className="search-group">
                  <span className="search-group-label">Wilayah</span>
                  {visibleSearchResults.wilayah.map((item) => (
                    <button
                      key={item.kode_bps}
                      type="button"
                      className="search-option"
                      onClick={() => selectRegion(item.kode_bps, item.nama, true, true)}
                    >
                      <strong>{item.nama}</strong>
                      <span>{pinLevelLabels[mapWilayahTipeToPinLevel(item.tipe)]} · kode {item.kode_bps}</span>
                    </button>
                  ))}
                </div>
              )}
              {visibleSearchResults.proyek.length > 0 && (
                <div className="search-group">
                  <span className="search-group-label">Proyek</span>
                  {visibleSearchResults.proyek.map((item) => (
                    <button
                      key={item.public_id}
                      type="button"
                      className="search-option"
                      onClick={() => openProjectDetail(item.public_id)}
                    >
                      <strong>{item.nama}</strong>
                      <span>{item.wilayah_nama ?? 'Nasional'} · {formatCompactRupiah(item.pagu)}</span>
                    </button>
                  ))}
                </div>
              )}
              {visibleSearchResults.penyedia.length > 0 && (
                <div className="search-group">
                  <span className="search-group-label">Penyedia</span>
                  {visibleSearchResults.penyedia.map((item) => (
                    <div key={item.public_id} className="search-option static">
                      <strong>{item.nama}</strong>
                      <span>{item.bentuk_usaha ?? 'Penyedia'} · {item.wilayah_nama ?? 'Wilayah belum tersedia'}</span>
                    </div>
                  ))}
                </div>
              )}
            </>
          )}
        </div>
      )}
    </div>
  )

  return (
    <main className="app-shell">
      <a className="skip-link" href="#main-content" onClick={() => setSidebarOpen(true)}>Lewati ke daftar proyek</a>
      <MapPane
        pins={mapPins}
        activeKodeBps={selectedIsland ? selectedIsland.kodeBps : activeKode}
        activeZoomLevel={zoomLevel}
        effectivePinLevel={effectivePinLevel}
        currentZoom={currentZoom}
        is3D={is3D}
        priorityOnly={priorityOnly}
        priorityPinCount={priorityPinCount}
        sidebarOpen={sidebarOpen}
        onToggle3D={() => setIs3D((prev) => !prev)}
        onTogglePriorityOnly={() => setPriorityOnly((prev) => !prev)}
        onToggleSidebar={() => setSidebarOpen((open) => !open)}
        onSelectRegion={(kodeBps, nama, openPanel) => selectRegion(kodeBps, nama, openPanel ?? true, false)}
        onSelectIsland={selectIsland}
        onViewportChange={handleViewportChange}
        onJumpZoomLevel={jumpToZoomLevel}
        onResetIndonesia={resetFilters}
        regionLabel={regionLabel}
        totalPackages={totalPackages}
        boundaryUrl={boundaryUrl}
        viewport={flyToViewport}
        searchSlot={renderSearchControl('map')}
      />

      {sidebarOpen && (
        <div
          className="sidebar-backdrop"
          aria-hidden="true"
          onClick={() => setSidebarOpen(false)}
        />
      )}

      <section
        className={`content-panel ${sidebarOpen ? 'open' : ''}`}
        id="main-content"
        aria-hidden={!sidebarOpen}
      >
        <header className="topbar">
          <nav className="breadcrumbs" aria-label="Breadcrumb wilayah">
            {breadcrumbs.map((crumb, index) => (
              <span key={crumb.kode_bps} className="crumb-item">
                {index > 0 && <span className="crumb-sep">›</span>}
                {index < breadcrumbs.length - 1 ? (
                  <button type="button" className="crumb-button" onClick={() => selectRegion(crumb.kode_bps, crumb.nama, true, true)}>
                    {crumb.nama}
                  </button>
                ) : (
                  <span className="crumb-current">{crumb.nama}</span>
                )}
              </span>
            ))}
          </nav>
          <div className="top-actions">
            {hasAnyActiveFilter && (
              <button type="button" className="secondary-button" onClick={resetFilters}>
                <RotateCcw size={14} /> Reset
              </button>
            )}
            <button
              type="button"
              className="secondary-button close-sidebar-btn"
              onClick={() => setSidebarOpen(false)}
              aria-label="Tutup panel informasi"
            >
              <X size={15} /> Tutup
            </button>
          </div>
        </header>

        <div className="search-row">
          {renderSearchControl('sidebar')}
        </div>

        <div className="content-scroll">
          {/* ==================== TAMPILAN DETAIL PROYEK (MUNCUL SAAT BARIS LIST DITEKAN) ==================== */}
          {selectedPaketId ? (
            <section className="detail-preview" aria-label="Detail proyek terpilih">
              <div className="detail-top-nav">
                <button type="button" className="back-button" onClick={() => setSelectedPaketId(null)}>
                  <ArrowLeft size={15} /> Kembali ke daftar proyek {regionLabel}
                </button>
                {activeDetail?.provenance.sumber_url && (
                  <a className="secondary-button" href={activeDetail.provenance.sumber_url} target="_blank" rel="noreferrer">
                    Buka sumber LPSE <ExternalLink size={14} />
                  </a>
                )}
              </div>

              {detailLoading || !activeDetail ? (
                <div className="detail-loading">Memuat rincian proyek dan anggaran…</div>
              ) : (
                <>
                  <ProjectThumbnail
                    nama={activeDetail.nama}
                    jenis={activeDetail.jenis}
                    metode={activeDetail.metode}
                    variant="banner"
                  />

                  <div className="detail-heading">
                    <div>
                      <span className="eyebrow">
                        BERKAS PROYEK · {isNonTenderMetode(activeDetail.metode) ? 'NON-TENDER' : 'TENDER'} · {activeDetail.wilayah?.nama.toUpperCase() ?? 'NASIONAL'} · {activeDetail.jenis.toUpperCase()}
                      </span>
                      <h1>{activeDetail.nama}</h1>
                      <span className="code-label">
                        Kode Paket: {activeDetail.kode_paket}
                        {activeDetail.sumber_dana ? ` · Sumber Dana: ${activeDetail.sumber_dana.kode}` : ''}
                        {activeDetail.ppk_inisial ? ` · PPK: ${activeDetail.ppk_inisial}` : ''}
                      </span>
                      {selectedPaketCoords && (
                        <div className="detail-pano-links">
                          <a
                            className="pano-chip"
                            href={buildMapillaryUrl(selectedPaketCoords.lat, selectedPaketCoords.lng)}
                            target="_blank"
                            rel="noreferrer"
                          >
                            <Compass size={13} /> Panorama Mapillary 360° <ExternalLink size={11} />
                          </a>
                          <a
                            className="pano-chip"
                            href={buildStreetViewUrl(selectedPaketCoords.lat, selectedPaketCoords.lng)}
                            target="_blank"
                            rel="noreferrer"
                          >
                            <Compass size={13} /> Google Street View <ExternalLink size={11} />
                          </a>
                        </div>
                      )}
                    </div>
                  </div>

                  <div className="sub-tabs" role="tablist" aria-label="Bagian berkas proyek">
                    <button type="button" role="tab" aria-selected={detailTab === 'ringkasan'} className={`sub-tab ${detailTab === 'ringkasan' ? 'active' : ''}`} onClick={() => setDetailTab('ringkasan')}>
                      Ringkasan & Info LPSE
                    </button>
                    <button type="button" role="tab" aria-selected={detailTab === 'rab'} className={`sub-tab ${detailTab === 'rab' ? 'active' : ''}`} onClick={() => setDetailTab('rab')}>
                      Rincian Anggaran / RAB ({activeRabItems.length})
                    </button>
                    <button type="button" role="tab" aria-selected={detailTab === 'dokumen'} className={`sub-tab ${detailTab === 'dokumen' ? 'active' : ''}`} onClick={() => setDetailTab('dokumen')}>
                      Dokumen ({activeDokumenMeta?.tersedia_count ?? activeDetail.dokumen_summary.tersedia_count})
                    </button>
                    <button type="button" role="tab" aria-selected={detailTab === 'penyedia'} className={`sub-tab ${detailTab === 'penyedia' ? 'active' : ''}`} onClick={() => setDetailTab('penyedia')}>
                      Peserta & Penyedia
                    </button>
                    <button type="button" role="tab" aria-selected={detailTab === 'perubahan'} className={`sub-tab ${detailTab === 'perubahan' ? 'active' : ''}`} onClick={() => setDetailTab('perubahan')}>
                      Perubahan & Arsip
                    </button>
                    <button type="button" role="tab" aria-selected={detailTab === 'laporan'} className={`sub-tab ${detailTab === 'laporan' ? 'active' : ''}`} onClick={() => setDetailTab('laporan')}>
                      Laporan Warga
                    </button>
                    <button type="button" role="tab" aria-selected={detailTab === 'ppid'} className={`sub-tab ${detailTab === 'ppid' ? 'active' : ''}`} onClick={() => setDetailTab('ppid')}>
                      Surat PPID
                    </button>
                    <button type="button" role="tab" aria-selected={detailTab === 'tanggapan'} className={`sub-tab ${detailTab === 'tanggapan' ? 'active' : ''}`} onClick={() => setDetailTab('tanggapan')}>
                      Tanggapan OPD ({activeDetail.tanggapan_resmi?.length ?? 0})
                    </button>
                  </div>

                  {detailTab === 'ringkasan' && (
                    <>
                      <div className="financial-grid">
                        <FinancialBlock
                          label="Pagu anggaran"
                          hint="Batas tertinggi uang yang disetujui untuk proyek ini"
                          field={activeDetail.anggaran.pagu}
                        />
                        <FinancialBlock
                          label="HPS (Harga Perkiraan)"
                          hint="Perkiraan harga wajar yang dihitung pemerintah sebelum lelang"
                          field={activeDetail.anggaran.hps}
                        />
                        <FinancialBlock
                          label="Nilai kontrak"
                          hint="Harga final yang disepakati bersama pemenang lelang"
                          field={activeDetail.anggaran.nilai_kontrak}
                        />
                        <FinancialBlock
                          label="Realisasi pembayaran"
                          hint="Uang yang sudah benar-benar dibayarkan sesuai progres termin"
                          field={activeDetail.anggaran.realisasi_pembayaran}
                        />
                      </div>

                      <BudgetComparisonBars detail={activeDetail} />

                      {/* Rincian Penggunaan Biaya & Asal Dana langsung tampil di Ringkasan */}
                      <div className="detail-section">
                        <div className="section-head-inline">
                          <div>
                            <h3>Rincian Penggunaan Biaya & Asal Dana</h3>
                            <p className="method-note">
                              Asal dana: <strong>{activeDetail.sumber_dana ? `${activeDetail.sumber_dana.nama} (${activeDetail.sumber_dana.kode})` : 'Belum tersedia'}</strong>
                              {activeDetail.kegiatan?.program ? ` · ${activeDetail.kegiatan.program.nama}` : ''}
                            </p>
                          </div>
                          {activeRabItems.length > 0 && (
                            <button type="button" className="secondary-button" onClick={() => setDetailTab('rab')}>
                              Bandingkan SHBJ ({activeRabItems.length}) <ArrowUpRight size={14} />
                            </button>
                          )}
                        </div>

                        {activeRabItems.length === 0 ? (
                          <div className="empty-state compact">
                            <strong>Rincian penggunaan biaya belum dipublikasikan oleh instansi</strong>
                            <span>Tidak diganti dengan angka perkiraan; dokumen RAB/BoQ dapat dimohonkan melalui kanal PPID (UU 14/2008 KIP).</span>
                          </div>
                        ) : (() => {
                          const totalRabSum = activeRabItems.reduce((acc, item) => acc + Number(item.jumlah || 0), 0)
                          const isSystemEstimate = activeRabItems.some((item) => item.provenance.label === 'sistem')
                          return (
                            <>
                              <div className="funding-banner">
                                <div>
                                  <span>Total {activeRabItems.length} pos penggunaan biaya</span>
                                  <strong className="num">{formatRupiah(totalRabSum) ?? '—'}</strong>
                                </div>
                                <span className={`provenance ${isSystemEstimate ? 'sistem' : 'resmi'}`}>
                                  {isSystemEstimate
                                    ? 'Σ Sistem · Rincian komponen AHSP/SNI (dokumen RAB resmi dapat dimohonkan via PPID)'
                                    : '✓ Resmi · Bersumber dari dokumen RAB / BoQ proyek'}
                                </span>
                              </div>
                              <ul className="cost-breakdown-list">
                                {activeRabItems.map((item) => {
                                  const subtotal = Number(item.jumlah || 0)
                                  const sharePct = totalRabSum > 0 ? (subtotal / totalRabSum) * 100 : 0
                                  return (
                                    <li key={item.id} className="cost-row">
                                      <div className="cost-row-top">
                                        <div>
                                          <strong>{item.uraian}</strong>
                                          <span>
                                            {Number(item.volume).toLocaleString('id-ID')} {item.satuan} × {formatRupiah(item.harga_satuan) ?? '—'} / {item.satuan}
                                          </span>
                                        </div>
                                        <div className="cost-row-right">
                                          <strong className="num">{formatRupiah(item.jumlah) ?? '—'}</strong>
                                          <span className="num-inline">{sharePct.toFixed(1)}% dari total</span>
                                        </div>
                                      </div>
                                      <div className="cost-bar-track">
                                        <span className="cost-bar-fill" style={{ width: `${Math.min(100, Math.max(2, sharePct))}%` }} />
                                      </div>
                                    </li>
                                  )
                                })}
                              </ul>
                            </>
                          )
                        })()}
                      </div>

                      <div className="detail-section">
                        <h3>Informasi Pengadaan (Format LPSE — Bahasa Awam)</h3>
                        <dl className="lpse-table">
                          <div>
                            <dt>Kode Paket{activeDetail.kode_rup ? ' & Kode RUP' : ''}</dt>
                            <dd className="num-inline">
                              {activeDetail.kode_paket}
                              {activeDetail.kode_rup ? ` · RUP ${activeDetail.kode_rup}` : ''}
                            </dd>
                          </div>
                          {activeDetail.metadata_spse?.jenis_kontrak && (
                            <div>
                              <dt>Jenis Kontrak & Kualifikasi</dt>
                              <dd>
                                {activeDetail.metadata_spse.jenis_kontrak}
                                {activeDetail.metadata_spse.kualifikasi_usaha ? ` · Usaha ${activeDetail.metadata_spse.kualifikasi_usaha}` : ''}
                              </dd>
                            </div>
                          )}
                          <div>
                            <dt>K/L/PD / Instansi</dt>
                            <dd>{activeDetail.instansi?.nama ?? '—'}</dd>
                          </div>
                          <div>
                            <dt>Satuan Kerja Pelaksana</dt>
                            <dd>{activeDetail.satker ?? '—'}</dd>
                          </div>
                          <div>
                            <dt>Sumber Dana</dt>
                            <dd>
                              {activeDetail.sumber_dana ? `${activeDetail.sumber_dana.nama} (${activeDetail.sumber_dana.kode})` : '—'}
                              {activeDetail.kegiatan?.program ? ` · ${activeDetail.kegiatan.program.nama}` : ''}
                            </dd>
                          </div>
                          <div>
                            <dt>Uraian Singkat / Spektek</dt>
                            <dd>
                              {(() => {
                                const pengumuman = activeDokumenItems.find((doc) => doc.tipe === 'pengumuman' && doc.status_akses === 'terbuka')
                                if (pengumuman?.url_asli) {
                                  return (
                                    <a className="inline-doc-link" href={pengumuman.url_asli} target="_blank" rel="noreferrer">
                                      <FileText size={13} /> {pengumuman.judul} <ExternalLink size={12} />
                                    </a>
                                  )
                                }
                                return 'Belum tersedia di portal publik'
                              })()}
                            </dd>
                          </div>
                          <div>
                            <dt>Tahap Paket Saat Ini</dt>
                            <dd>
                              {activeDetail.status === 'selesai'
                                ? 'Selesai / Serah Terima Pekerjaan'
                                : activeDetail.jadwal_tahap[1]?.tahap ?? activeDetail.jadwal_tahap[0]?.tahap ?? activeDetail.status}
                            </dd>
                          </div>
                          <div>
                            <dt>Jenis & Metode Pengadaan</dt>
                            <dd>
                              <strong className="cap">{activeDetail.jenis.replaceAll('_', ' ')} · {activeDetail.metode.replaceAll('_', ' ')}</strong>
                              <span className="awam-note"> — {metodeAwam[activeDetail.metode] ?? 'Prosedur pengadaan publik'}</span>
                            </dd>
                          </div>
                          <div>
                            <dt>Lokasi Pekerjaan</dt>
                            <dd>{activeDetail.lokasi_text ?? activeDetail.wilayah?.nama ?? '—'}</dd>
                          </div>
                          <div>
                            <dt>Jadwal Pelaksanaan</dt>
                            <dd className="num-inline">
                              {activeDetail.jadwal_mulai ?? '—'} s.d. {activeDetail.jadwal_selesai ?? '—'}
                              {activeDetail.anggaran.progres_fisik_pct !== null ? ` · Progres fisik ${activeDetail.anggaran.progres_fisik_pct}%` : ''}
                            </dd>
                          </div>
                          <div>
                            <dt>Penyedia Pemenang</dt>
                            <dd>{activeDetail.penyedia_pemenang?.nama ?? 'Belum ditetapkan / tidak tersedia'}</dd>
                          </div>
                          <div>
                            <dt>Pejabat Pembuat Komitmen</dt>
                            <dd>{activeDetail.ppk_inisial ? `${activeDetail.ppk_inisial} (inisial — UU PDP)` : '—'}</dd>
                          </div>
                        </dl>
                      </div>

                      {activeDetail.jadwal_tahap.length > 0 && (
                        <div className="detail-section">
                          <h3>Tahapan Tender ({activeDetail.jadwal_tahap.length} tahap)</h3>
                          <ol className="stage-list">
                            {activeDetail.jadwal_tahap.map((stage) => (
                              <li key={stage.urutan} className="stage-row">
                                <span className="stage-num">{stage.urutan}</span>
                                <div>
                                  <strong>{stage.tahap}</strong>
                                  <span>
                                    {stage.mulai ? stage.mulai.slice(0, 10) : '—'} s.d. {stage.selesai ? stage.selesai.slice(0, 10) : '—'}
                                    {stage.perubahan_count > 0 ? ` · ${stage.perubahan_count}× penyesuaian jadwal` : ''}
                                  </span>
                                </div>
                              </li>
                            ))}
                          </ol>
                        </div>
                      )}

                      {activeDetail.temuan.length > 0 && (
                        <div className="detail-section">
                          <h3>Sinyal Pemeriksaan Otomatis ({activeDetail.temuan.length})</h3>
                          <ul className="finding-list">
                            {activeDetail.temuan.map((item, idx) => (
                              <li key={`${item.jenis}-${idx}`} className={`finding-item ${item.tingkat}`}>
                                <span className={`severity ${item.tingkat}`}>▎{item.tingkat}</span>
                                <strong>{item.judul_netral}</strong>
                              </li>
                            ))}
                          </ul>
                        </div>
                      )}
                    </>
                  )}

                  {detailTab === 'rab' && (
                    <div className="detail-section top-flush">
                      <h3>Rincian Penggunaan Anggaran (RAB) & Perbandingan Standar Harga Daerah</h3>
                      {activeRabItems.length === 0 ? (
                        <div className="empty-state compact">
                          <FileText size={22} />
                          <strong>Rincian item RAB belum dipublikasikan oleh instansi</strong>
                          <span>Rincian pembelian material dan operasional belum tersedia di portal publik. Warga dapat mengajukannya lewat permohonan informasi PPID (UU 14/2008 KIP).</span>
                        </div>
                      ) : (
                        <>
                          {activeRabMeta && (
                            <p className="rab-summary-banner">
                              <strong>{activeRabMeta.matched_count} dari {activeRabMeta.total} item penggunaan anggaran</strong> dipadankan terhadap Standar Harga Daerah (SHBJ) / e-Katalog pada wilayah, tahun, dan satuan yang sama.
                            </p>
                          )}
                          <ul className="rab-list">
                            {activeRabItems.map((item) => {
                              const rabPrice = Number(item.harga_satuan)
                              const refPrice = item.perbandingan.harga_acuan ? Number(item.perbandingan.harga_acuan) : null
                              const maxBar = Math.max(rabPrice, refPrice ?? 0, 1)
                              const pct = item.perbandingan.selisih_pct !== null ? Number(item.perbandingan.selisih_pct) : null
                              return (
                                <li key={item.id} className="rab-card">
                                  <div className="rab-card-head">
                                    <div>
                                      <strong>{item.uraian}</strong>
                                      <span>
                                        Volume: {Number(item.volume).toLocaleString('id-ID')} {item.satuan} · Total pos: <b className="num-inline">{formatRupiah(item.jumlah) ?? '—'}</b> · {provenanceLabels[item.provenance.label]}
                                      </span>
                                    </div>
                                    {pct !== null && (
                                      <span className="delta-chip num-inline">
                                        {pct >= 0 ? `+${pct.toFixed(1)}%` : `${pct.toFixed(1)}%`} vs acuan
                                      </span>
                                    )}
                                  </div>
                                  <div className="rab-bars">
                                    <div className="bar-line">
                                      <span className="bar-name">Harga RAB</span>
                                      <div className="bar-track"><span className="bar-fill rab" style={{ width: `${Math.min(100, (rabPrice / maxBar) * 100)}%` }} /></div>
                                      <strong className="num">{formatRupiah(item.harga_satuan) ?? '—'} / {item.satuan}</strong>
                                    </div>
                                    <div className="bar-line">
                                      <span className="bar-name">{item.perbandingan.jenis_acuan === 'e_katalog' ? 'e-Katalog' : 'Standar SHBJ'}</span>
                                      <div className="bar-track"><span className="bar-fill ref" style={{ width: refPrice ? `${Math.min(100, (refPrice / maxBar) * 100)}%` : '0%' }} /></div>
                                      <strong className="num">{formatRupiah(item.perbandingan.harga_acuan) ?? '—'}</strong>
                                    </div>
                                  </div>
                                  <span className={`provenance ${item.perbandingan.provenance.label}`}>
                                    {provenanceLabels[item.perbandingan.provenance.label]}
                                    {item.perbandingan.status === 'di_atas_acuan' ? ' · Di atas toleransi 15%' : item.perbandingan.status === 'dalam_toleransi' ? ' · Dalam toleransi 15%' : ' · Belum ada harga acuan sepadan'}
                                  </span>
                                </li>
                              )
                            })}
                          </ul>
                          {activeRabMeta && <p className="method-note">{activeRabMeta.methodology.interpretation}</p>}
                        </>
                      )}
                    </div>
                  )}

                  {detailTab === 'dokumen' && (
                    <div className="detail-section top-flush">
                      <h3>Dokumen Pengadaan & Status Keterbukaan</h3>
                      <div className="doc-list">
                        {activeDokumenItems.map((doc, idx) => (
                          <div key={`${doc.tipe}-${doc.id ?? idx}`} className={`doc-row ${doc.status_akses === 'terbuka' ? 'open' : 'missing'}`}>
                            <div>
                              <strong>{doc.judul}</strong>
                              <span>
                                Tipe: {doc.tipe.replaceAll('_', ' ')} · <span className={`provenance ${doc.provenance_label}`}>{provenanceLabels[doc.provenance_label]}</span>
                              </span>
                            </div>
                            {doc.url_asli && doc.status_akses === 'terbuka' ? (
                              <a className="secondary-button" href={doc.url_asli} target="_blank" rel="noreferrer">
                                Buka dokumen <ExternalLink size={14} />
                              </a>
                            ) : (
                              <button
                                type="button"
                                className="ppid-badge ppid-action"
                                onClick={() => {
                                  setPpidRequestedDoc(doc.judul)
                                  setDetailTab('ppid')
                                }}
                              >
                                Ajukan Surat PPID
                              </button>
                            )}
                          </div>
                        ))}
                      </div>
                    </div>
                  )}

                  {detailTab === 'penyedia' && (
                    <div className="detail-section top-flush">
                      <h3>Daftar Peserta Tender</h3>
                      {(!activeDetail.peserta || activeDetail.peserta.length === 0) ? (
                        <p className="method-note">Daftar peserta tender belum tersedia untuk paket ini.</p>
                      ) : (
                        <div className="peserta-list">
                          {activeDetail.peserta.map((p, idx) => (
                            <div key={`${p.nama}-${idx}`} className={`peserta-row ${p.menang ? 'winner' : ''}`}>
                              <div>
                                <strong>{p.nama} {p.menang && <span className="winner-pill">Pemenang</span>}</strong>
                                <span>{p.hasil_kualifikasi ?? 'Peserta terdaftar'}</span>
                              </div>
                              <div className="program-money">
                                <strong className="num">{formatRupiah(p.harga_penawaran) ?? '—'}</strong>
                                <span>Penawaran</span>
                              </div>
                            </div>
                          ))}
                        </div>
                      )}

                      {activePenyedia && (
                        <div className="vendor-box">
                          <div className="vendor-head">
                            <Building2 size={18} />
                            <div>
                              <strong>Portofolio Publik: {activePenyedia.penyedia.nama}</strong>
                              <span>{activePenyedia.penyedia.alamat ?? 'Alamat belum tersedia'}</span>
                            </div>
                          </div>
                          <div className="vendor-stats">
                            <div><strong className="num">{activePenyedia.ringkasan.total_paket_3_tahun}</strong><span>Paket 3 tahun</span></div>
                            <div><strong className="num">{activePenyedia.ringkasan.jumlah_opd}</strong><span>OPD berbeda</span></div>
                            <div><strong className="num">{activePenyedia.ringkasan.lewat_tenggat_count}</strong><span>Lewat tenggat</span></div>
                            <div><strong className="num">{activePenyedia.ringkasan.avg_rasio_kontrak_pagu !== null ? `${activePenyedia.ringkasan.avg_rasio_kontrak_pagu}%` : '—'}</strong><span>Kontrak/pagu</span></div>
                          </div>
                        </div>
                      )}
                    </div>
                  )}

                  {detailTab === 'perubahan' && (
                    <PerubahanPanel paketPublicId={activeDetail.public_id} />
                  )}

                  {detailTab === 'laporan' && (
                    <LaporanWargaPanel paketPublicId={activeDetail.public_id} />
                  )}

                  {detailTab === 'ppid' && (
                    <PpidGeneratorPanel
                      key={`${activeDetail.public_id}-${ppidRequestedDoc ?? 'default'}`}
                      detail={activeDetail}
                      defaultDoc={ppidRequestedDoc}
                    />
                  )}

                  {detailTab === 'tanggapan' && (
                    <TanggapanResmiPanel key={activeDetail.public_id} detail={activeDetail} />
                  )}
                </>
              )}
            </section>
          ) : (
            /* ==================== TAMPILAN LIST AWAL PER WILAYAH (LIST-FIRST) ==================== */
            <>
              <div className="title-block">
                <div>
                  <span className="eyebrow">{regionLevelLabel.toUpperCase()}</span>
                  <h1>{regionLabel}</h1>
                  {totalTransferWilayah !== null && (
                    <p className="lede">
                      Termasuk arus transfer terpisah <strong className="num-inline">{formatCompactRupiah(totalTransferWilayah)}</strong> (tidak dihitung ganda ke belanja akhir).
                    </p>
                  )}
                </div>
                <button type="button" className="primary-button" onClick={() => void shareCurrentView()}>
                  {copiedNotice ? <Check size={16} /> : <ArrowUpRight size={16} />}
                  {copiedNotice ? 'Tautan disalin' : 'Bagikan'}
                </button>
              </div>

              <div className="summary-grid" aria-live="polite">
                <Summary
                  label={selectedIsland ? `Total anggaran ${selectedIsland.name}` : activeKode === '00' ? 'Anggaran APBN' : 'Anggaran diterima / belanja'}
                  value={loading ? '…' : formatCompactRupiah(
                    selectedIsland && activeIslandStats
                      ? (activeIslandStats.totalPagu > 0 ? activeIslandStats.totalPagu : null)
                      : (totalBelanjaWilayah ?? regionDetail?.ringkasan.total_pagu ?? null),
                  )}
                  icon={<WalletCards size={17} />}
                />
                <Summary label="Jumlah proyek" value={loading ? '…' : String(totalPackages ?? 0)} icon={<HardHat size={17} />} />
                <Summary label="Temuan prioritas" value={loading ? '…' : String(priority)} icon={<CircleAlert size={17} />} />
              </div>

              {selectedIsland && activeIslandStats && activeIslandStats.provinces.length > 0 && (
                <div className="region-strip" aria-label={`Daftar provinsi di ${selectedIsland.name}`}>
                  <span className="strip-label">
                    Provinsi di {selectedIsland.name} ({activeIslandStats.provinces.length} provinsi · klik untuk masuk ke provinsi)
                  </span>
                  <div className="region-chips">
                    {activeIslandStats.provinces.map((prov) => (
                      <button
                        key={prov.kode_bps}
                        type="button"
                        className="region-chip"
                        onClick={() => selectRegion(prov.kode_bps, prov.nama, true, true)}
                      >
                        <strong>{prov.nama}</strong>
                        <span className="num">{prov.total_paket.toLocaleString('id-ID')} proyek · {formatCompactRupiah(prov.total_pagu)}</span>
                      </button>
                    ))}
                  </div>
                </div>
              )}

              {/* 3 Tab Bersih: Proyek (Default), Belanja Operasional, Desa & RT/RW */}
              <div className="mode-tabs" role="tablist" aria-label="Jenis belanja wilayah">
                <button type="button" role="tab" aria-selected={tab === 'proyek'} className={`mode-tab ${tab === 'proyek' ? 'active' : ''}`} onClick={() => setTab('proyek')}>
                  <HardHat size={15} /> Proyek ({totalPackages ?? 0})
                </button>
                <button type="button" role="tab" aria-selected={tab === 'anggaran'} className={`mode-tab ${tab === 'anggaran' ? 'active' : ''}`} onClick={() => setTab('anggaran')}>
                  <WalletCards size={15} /> Belanja Operasional ({anggaranItems.length})
                </button>
                <button type="button" role="tab" aria-selected={tab === 'penerima'} className={`mode-tab ${tab === 'penerima' ? 'active' : ''}`} onClick={() => setTab('penerima')}>
                  <Users size={15} /> Desa & RT/RW ({penerimaItems.length})
                </button>
                <button type="button" role="tab" aria-selected={tab === 'transparansi'} className={`mode-tab ${tab === 'transparansi' ? 'active' : ''}`} onClick={() => setTab('transparansi')}>
                  <ShieldCheck size={15} /> Keterbukaan & Ekspor
                </button>
              </div>

              {error && (
                <div className="empty-state">
                  <CircleAlert size={24} />
                  <strong>Data belum dapat dimuat</strong>
                  <span>{error}. Periksa koneksi API lalu muat ulang.</span>
                </div>
              )}

              {/* TAB 1: LIST PROYEK (DEFAULT) */}
              {!error && tab === 'proyek' && (
                <section className="mode-section" aria-label={`Daftar proyek ${regionLabel}`}>
                  <div className="filter-row">
                    <div className="filter-pills">
                      {activeKode === '00' && (
                        <button
                          type="button"
                          className={`filter-pill ${filters.nationalOnly ? 'active' : ''}`}
                          onClick={() => setFilters((prev) => ({ ...prev, nationalOnly: !prev.nationalOnly }))}
                        >
                          {filters.nationalOnly ? 'Khusus proyek nasional' : 'Semua proyek se-Indonesia'}
                        </button>
                      )}
                      <button
                        type="button"
                        className={`filter-pill ${filters.kategoriPengadaan === '' ? 'active' : ''}`}
                        onClick={() => setFilters((prev) => ({ ...prev, kategoriPengadaan: '', metode: '' }))}
                      >
                        Semua
                      </button>
                      <button
                        type="button"
                        className={`filter-pill ${filters.kategoriPengadaan === 'tender' ? 'active' : ''}`}
                        onClick={() => setFilters((prev) => ({ ...prev, kategoriPengadaan: 'tender', metode: '' }))}
                      >
                        Tender
                      </button>
                      <button
                        type="button"
                        className={`filter-pill ${filters.kategoriPengadaan === 'non_tender' ? 'active' : ''}`}
                        onClick={() => setFilters((prev) => ({ ...prev, kategoriPengadaan: 'non_tender', metode: '' }))}
                      >
                        Non-Tender
                      </button>
                      {filters.dana && <button type="button" className="filter-pill active" onClick={() => setFilterOpen((open) => !open)}>Dana <b>{filters.dana}</b></button>}
                      {filters.jenis && <button type="button" className="filter-pill active" onClick={() => setFilterOpen((open) => !open)}>Jenis <b>{filters.jenis}</b></button>}
                      {filters.metode && <button type="button" className="filter-pill active" onClick={() => setFilterOpen((open) => !open)}>Metode <b>{filters.metode.replaceAll('_', ' ')}</b></button>}
                      {filters.tingkatTemuan && <button type="button" className="filter-pill active" onClick={() => setFilterOpen((open) => !open)}>Temuan <b>{filters.tingkatTemuan}</b></button>}
                    </div>
                    <div className="filter-actions">
                      <label className="sort-control">
                        <span className="sr-only">Urutkan proyek</span>
                        <select
                          className="sort-select"
                          value={filters.sort}
                          onChange={(e) => setFilters((prev) => ({ ...prev, sort: e.target.value as PaketSortOption }))}
                        >
                          {(Object.keys(sortLabels) as PaketSortOption[]).map((option) => (
                            <option key={option} value={option}>{sortLabels[option]}</option>
                          ))}
                        </select>
                      </label>
                      <button type="button" className="filter-icon" onClick={() => setFilterOpen((open) => !open)} aria-label="Buka filter lanjutan">
                        <SlidersHorizontal size={15} />
                      </button>
                    </div>
                  </div>

                  {filterOpen && (
                    <div className="filter-popover">
                      <label>
                        Sumber dana
                        <select value={filters.dana} onChange={(e) => setFilters((prev) => ({ ...prev, dana: e.target.value }))}>
                          <option value="">Semua</option>
                          <option value="APBN">APBN</option>
                          <option value="APBD_PROV">APBD Provinsi</option>
                          <option value="APBD_KABKOTA">APBD Kab/Kota</option>
                          <option value="DANA_DESA">Dana Desa</option>
                          <option value="ADK">Alokasi Dana Kelurahan</option>
                          <option value="BUMN">BUMN</option>
                        </select>
                      </label>
                      <label>
                        Jenis
                        <select value={filters.jenis} onChange={(e) => setFilters((prev) => ({ ...prev, jenis: e.target.value }))}>
                          <option value="">Semua</option>
                          <option value="konstruksi">Konstruksi</option>
                          <option value="barang">Barang</option>
                          <option value="jasa_konsultansi">Jasa Konsultansi</option>
                          <option value="jasa_lainnya">Jasa Lainnya</option>
                        </select>
                      </label>
                      <label>
                        Metode pengadaan
                        <select
                          value={filters.metode}
                          onChange={(e) => setFilters((prev) => ({ ...prev, metode: e.target.value, kategoriPengadaan: '' }))}
                        >
                          <option value="">Semua metode</option>
                          <option value="tender">Tender</option>
                          <option value="tender_cepat">Tender Cepat</option>
                          <option value="seleksi">Seleksi (Konsultansi)</option>
                          <option value="pengadaan_langsung">Non-Tender · Pengadaan Langsung</option>
                          <option value="penunjukan_langsung">Non-Tender · Penunjukan Langsung</option>
                          <option value="e_purchasing">Non-Tender · e-Purchasing</option>
                          <option value="swakelola">Non-Tender · Swakelola</option>
                        </select>
                      </label>
                      <label>
                        Tingkat temuan
                        <select value={filters.tingkatTemuan} onChange={(e) => setFilters((prev) => ({ ...prev, tingkatTemuan: e.target.value }))}>
                          <option value="">Semua</option>
                          <option value="prioritas">Prioritas</option>
                          <option value="perhatian">Perhatian</option>
                          <option value="info">Info</option>
                        </select>
                      </label>
                    </div>
                  )}

                  {loading && <div className="empty-state"><strong>Memuat daftar proyek…</strong><span>Mengambil data dari API.</span></div>}
                  {!loading && packages.length === 0 && (
                    <div className="empty-state">
                      <FileText size={24} />
                      <strong>Belum ada proyek pengadaan di {regionLabel}</strong>
                      <span>Data proyek resmi untuk wilayah dan filter ini belum tersedia (tidak diganti dengan Rp 0).</span>
                    </div>
                  )}

                  <div className="project-list">
                    {packages.map((paket) => (
                      <PackageRow
                        key={paket.public_id}
                        paket={paket}
                        onSelect={() => openProjectDetail(paket.public_id)}
                      />
                    ))}
                  </div>
                </section>
              )}

              {/* TAB 2: LIST BELANJA OPERASIONAL */}
              {!error && tab === 'anggaran' && (
                <section className="mode-section" aria-label={`Daftar belanja operasional ${regionLabel}`}>
                  {anggaranMeta && (
                    <div className="transfer-split">
                      <div className="split-card">
                        <span className="split-label">Total Pagu Operasional ({anggaranMeta.ringkasan.total_kegiatan} kegiatan)</span>
                        <strong className="num">{formatCompactRupiah(anggaranMeta.ringkasan.total_pagu)}</strong>
                      </div>
                      <div className="split-card">
                        <span className="split-label">Realisasi</span>
                        <strong className="num">{formatCompactRupiah(anggaranMeta.ringkasan.total_realisasi)}</strong>
                      </div>
                    </div>
                  )}
                  {anggaranItems.length === 0 ? (
                    <div className="empty-state compact"><strong>Belum ada data belanja operasional untuk {regionLabel}.</strong></div>
                  ) : (
                    <div className="program-list">
                      {anggaranItems.map((item) => (
                        <div key={`${item.kode}-${item.nama}`} className="program-row">
                          <div>
                            <strong>{item.nama}</strong>
                            <span>{item.instansi?.nama ?? 'Instansi'} · {item.jenis} · {item.program?.sumber_dana?.kode ?? '—'}</span>
                            <span className={`provenance ${item.provenance.label}`}>{provenanceLabels[item.provenance.label]}</span>
                          </div>
                          <div className="program-money">
                            <strong className="num">{formatCompactRupiah(item.pagu)}</strong>
                            <span>Realisasi: {formatCompactRupiah(item.realisasi)}</span>
                          </div>
                        </div>
                      ))}
                    </div>
                  )}
                </section>
              )}

              {/* TAB 3: LIST DESA & RT/RW (PENERIMA MANFAAT) */}
              {!error && tab === 'penerima' && (
                <section className="mode-section" aria-label={`Daftar penyaluran Desa dan RT RW ${regionLabel}`}>
                  {penerimaMeta && (
                    <div className="transfer-split">
                      <div className="split-card">
                        <span className="split-label">Total Bantuan / Operasional RT-RW & Desa</span>
                        <strong className="num">{formatCompactRupiah(penerimaMeta.ringkasan.total_nilai)}</strong>
                      </div>
                      <div className="split-card">
                        <span className="split-label">Total Penerima Tercatat</span>
                        <strong className="num">{penerimaMeta.ringkasan.total_jumlah_penerima.toLocaleString('id-ID')}</strong>
                      </div>
                    </div>
                  )}
                  {penerimaItems.length === 0 ? (
                    <div className="empty-state compact"><strong>Belum ada data bantuan RT/RW atau desa untuk {regionLabel}.</strong></div>
                  ) : (
                    <div className="program-list">
                      {penerimaItems.map((item, idx) => (
                        <div key={`${item.nama_penerima}-${idx}`} className="program-row">
                          <div>
                            <strong>{item.nama_penerima}</strong>
                            <span>
                              {item.kegiatan?.nama ?? 'Program bantuan'} · {item.jenis_penerima.replaceAll('_', ' ')} · Periode {item.periode} · {item.jumlah_penerima.toLocaleString('id-ID')} penerima
                            </span>
                            <span className={`provenance ${item.provenance.label}`}>{provenanceLabels[item.provenance.label]}</span>
                          </div>
                          <div className="program-money">
                            <strong className="num">{formatCompactRupiah(item.nilai)}</strong>
                            <span>{item.wilayah?.nama ?? '—'}</span>
                          </div>
                        </div>
                      ))}
                    </div>
                  )}
                </section>
              )}

              {!error && tab === 'transparansi' && (
                <TransparansiPanel
                  tahun={filters.tahun}
                  activeKode={activeKode}
                  regionLabel={regionLabel}
                  onSelectProvince={(kodeBps, nama) => {
                    selectRegion(kodeBps, nama, true, true)
                    setTab('proyek')
                  }}
                />
              )}
            </>
          )}

          <footer className="page-footer">
            <span>JejakDana · Transparansi Anggaran & Proyek Publik</span>
            <span>Bahasa netral · Provenance per baris · Anti double-counting</span>
          </footer>
        </div>
      </section>
    </main>
  )
}

function BudgetComparisonBars({ detail }: { detail: PaketDetail }) {
  const pagu = Number(detail.anggaran.pagu.nilai ?? 0)
  const rows = [
    { label: 'Pagu', val: detail.anggaran.pagu.nilai, accent: false },
    { label: 'HPS', val: detail.anggaran.hps.nilai, accent: false },
    { label: 'Kontrak', val: detail.anggaran.nilai_kontrak.nilai, accent: false },
    { label: 'Dibayar', val: detail.anggaran.realisasi_pembayaran.nilai, accent: true },
  ]
  if (pagu <= 0) return null

  return (
    <div className="budget-bars" aria-label="Perbandingan visual Pagu, HPS, Kontrak, dan Realisasi">
      {rows.map((row) => {
        const numeric = row.val !== null ? Number(row.val) : null
        const widthPct = numeric !== null ? Math.min(100, (numeric / pagu) * 100) : 0
        return (
          <div key={row.label} className="bar-line">
            <span className="bar-name">{row.label}</span>
            <div className="bar-track">
              <span className={`bar-fill ${row.accent ? 'paid' : 'neutral'}`} style={{ width: `${widthPct}%` }} />
            </div>
            <strong className="num">{formatCompactRupiah(row.val)}</strong>
          </div>
        )
      })}
    </div>
  )
}

function Summary({ label, value, icon }: { label: string; value: string; icon: ReactNode }) {
  return (
    <div className="summary-card">
      <div className="summary-icon">{icon}</div>
      <strong className="num">{value}</strong>
      <span>{label}</span>
    </div>
  )
}

function FinancialBlock({ label, hint, field }: { label: string; hint: string; field: FinancialField }) {
  const formatted = formatRupiah(field.nilai)
  const provLabel: ProvenanceLabel = formatted ? field.provenance.label : 'belum_tersedia'
  return (
    <div className="financial">
      <span className="financial-label">{label}</span>
      <strong className={`num ${formatted ? '' : 'missing'}`}>{formatted ?? '—'}</strong>
      <span className="financial-hint">{hint}</span>
      <span className={`provenance ${provLabel}`}>{provenanceLabels[provLabel]}</span>
      {field.can_request_ppid && <span className="ppid-cue">Dapat diminta via PPID</span>}
    </div>
  )
}

function PackageRow({ paket, onSelect }: { paket: Package; onSelect: () => void }) {
  const findings = paket.temuan_summary
  const paguFormatted = formatCompactRupiah(paket.pagu)
  const paguProv: ProvenanceLabel = paket.pagu ? paket.provenance.label : 'belum_tersedia'
  const level = resolvePaketLevel(paket)
  const nonTender = isNonTenderMetode(paket.metode)

  return (
    <button type="button" className="project-row" onClick={onSelect}>
      <ProjectThumbnail nama={paket.nama} jenis={paket.jenis} metode={paket.metode} />
      <span className="project-main">
        <strong>{paket.nama}</strong>
        <span>
          <i className={`pin-dot inline level-${level}`} /> {paket.wilayah?.nama ?? 'Nasional'} · {paket.instansi?.nama ?? 'Instansi'}
        </span>
        <small>
          <span className={`metode-chip ${nonTender ? 'non-tender' : 'tender'}`}>
            {nonTender ? 'Non-Tender' : 'Tender'} · {paket.metode.replaceAll('_', ' ')}
          </span>
          {' '}· {paket.kode_paket} · {paket.sumber_dana?.kode ?? '—'}
        </small>
      </span>
      <span className="project-money">
        <strong className="num">{paguFormatted}</strong>
        <span>Pagu · <span className={`provenance ${paguProv}`}>{provenanceLabels[paguProv]}</span></span>
      </span>
      <span className="project-finding">
        {findings.prioritas_count > 0 ? (
          <><span className="severity prioritas">▎prioritas</span><span>{findings.prioritas_count} temuan prioritas</span></>
        ) : findings.perhatian_count > 0 ? (
          <><span className="severity perhatian">▎perhatian</span><span>{findings.perhatian_count} perhatian</span></>
        ) : findings.info_count > 0 ? (
          <><span className="severity info">▎info</span><span>{findings.info_count} catatan</span></>
        ) : (
          <span className="muted">Klik lihat rincian</span>
        )}
      </span>
      <ArrowUpRight className="row-arrow" size={17} />
    </button>
  )
}

export default App
