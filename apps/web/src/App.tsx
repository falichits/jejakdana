import { lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import {
  ISLAND_REGIONS,
  buildStreetViewUrl,
  findIslandById,
  type MapHoverInfo,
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
  ChevronDown,
  ChevronRight,
  CircleAlert,
  ExternalLink,
  FileText,
  HardHat,
  Layers,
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
  WatchSubscribeControl,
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
  type Wilayah,
  type WilayahDetail,
  type WilayahPinItem,
  type WilayahTipe,
} from './api'

function mapWilayahTipeToPinLevel(tipe: WilayahTipe): PinLevel {
  if (tipe === 'nasional') return 'nasional'
  if (tipe === 'provinsi') return 'provinsi'
  if (tipe === 'kabupaten') return 'kabupaten'
  if (tipe === 'kecamatan') return 'kecamatan'
  return 'desa'
}

const InteractiveMap = lazy(() => import('./InteractiveMap'))

type MainTab = 'proyek' | 'anggaran' | 'penerima' | 'transparansi'
type DetailTab = 'ringkasan' | 'rab' | 'dokumen' | 'tindak_lanjut'
type FollowUpSection = 'laporan' | 'ppid' | 'tanggapan'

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
  nasional: 'Nasional (APBN)',
  pulau: 'Pulau / Kawasan',
  provinsi: 'Provinsi',
  kabupaten: 'Kab/Kota',
  kecamatan: 'Kecamatan',
  desa: 'Desa / Kelurahan',
}

const ZOOM_TIERS: Array<{ level: PinLevel; label: string; targetZoom: number }> = [
  { level: 'nasional', label: 'Nasional', targetZoom: 4.1 },
  { level: 'pulau', label: 'Pulau', targetZoom: 4.9 },
  { level: 'provinsi', label: 'Provinsi', targetZoom: 6.0 },
  { level: 'kabupaten', label: 'Kab/Kota', targetZoom: 8.4 },
  { level: 'kecamatan', label: 'Kecamatan', targetZoom: 11.0 },
  { level: 'desa', label: 'Desa / Kel', targetZoom: 13.2 },
]

const ZOOM_BY_WILAYAH_TIPE: Record<string, number> = {
  nasional: 4.1,
  provinsi: 6.1,
  kabupaten: 8.6,
  kota: 8.6,
  kecamatan: 11.2,
  desa: 15.2,
  kelurahan: 15.2,
}

function inferZoomForRegion(kodeBps: string, tipe?: string): number {
  const normalizedTipe = tipe?.toLowerCase() ?? ''
  if (normalizedTipe && ZOOM_BY_WILAYAH_TIPE[normalizedTipe] !== undefined) {
    return ZOOM_BY_WILAYAH_TIPE[normalizedTipe]
  }
  if (kodeBps === '00') return 4.1
  if (kodeBps.length >= 10) return 15.2
  if (kodeBps.length >= 6) return 11.2
  if (kodeBps.length >= 4) return 8.6
  if (kodeBps.length >= 2) return 6.1
  return 8.6
}

type FilterState = {
  wilayah: string
  wilayahNama: string
  nationalOnly: boolean
  activeOnly: boolean
  hasRab: boolean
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
    activeOnly: params.get('aktif') === '1',
    hasRab: params.get('rab') === '1',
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
  if (paket.level_pembelanjaan === 'pusat') return 'nasional'
  if (paket.level_pembelanjaan === 'provinsi') return 'provinsi'
  if (paket.level_pembelanjaan === 'kecamatan') return 'kecamatan'
  if (paket.level_pembelanjaan === 'desa' || paket.level_pembelanjaan === 'rt_rw') return 'desa'
  return mapWilayahTipeToPinLevel(paket.wilayah?.tipe ?? 'kabupaten')
}

function MapPane({
  pins,
  pinsLoading,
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
  onSelectNasional,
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
  pinsLoading: boolean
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
  onSelectNasional: () => void
  onViewportChange: (state: ViewportStateEvent) => void
  onJumpZoomLevel: (targetZoom: number) => void
  onResetIndonesia: () => void
  regionLabel: string
  totalPackages: number | null
  boundaryUrl: string
  viewport?: MapViewport
  searchSlot: ReactNode
}) {
  const [hoverInfo, setHoverInfo] = useState<MapHoverInfo | null>(null)

  return (
    <section className={`map-panel ${sidebarOpen ? 'sidebar-open' : ''}`} aria-label="Peta interaktif 3D Indonesia">
      <Suspense fallback={<div className="map-fallback" role="status"><strong>Memuat peta 3D Indonesia…</strong><span>Menyiapkan layer OpenFreeMap.</span></div>}>
        <InteractiveMap
          pins={pins}
          activeKodeBps={activeKodeBps}
          activeZoomLevel={effectivePinLevel}
          is3D={is3D}
          onSelectRegion={onSelectRegion}
          onSelectIsland={onSelectIsland}
          onViewportChange={onViewportChange}
          onHoverChange={setHoverInfo}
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
          {!sidebarOpen && (
            <button
              type="button"
              className="map-float-btn primary"
              onClick={onToggleSidebar}
              aria-expanded={false}
              aria-controls="main-content"
            >
              <PanelRightOpen size={16} />
              <span>Buka Panel Data</span>
              <span className="float-badge num">{totalPackages ?? '—'}</span>
            </button>
          )}
        </div>
      </div>

      <div className="zoom-dock-wrap">
        {hoverInfo && (
          <div className="map-hover-pill" aria-live="polite">
            <span>{hoverInfo.levelLabel}</span>
            <strong>{hoverInfo.name}</strong>
            <small>{hoverInfo.hint ?? 'Klik untuk buka data'}</small>
          </div>
        )}
        <div className="zoom-hierarchy-dock" role="region" aria-label="Level hierarki zoom peta">
          <div className="zoom-dock-head">
            <span className="zoom-dock-title">
              <Layers size={13} /> Level Peta: <strong>{pinLevelLabels[effectivePinLevel]}</strong>
            </span>
            <span className="zoom-dock-meta">
              Zoom {currentZoom.toFixed(1)} · {pinsLoading && pins.length === 0 ? 'Memuat pin…' : `${pins.length} wilayah aktif`}
              {activeZoomLevel === 'desa' && effectivePinLevel === 'kecamatan' ? ' (menampilkan kecamatan sekitar)' : ''}
              {' '}· {regionLabel}
            </span>
          </div>
          <div className="zoom-tier-pills" role="group" aria-label="Lompat ke level zoom">
            {ZOOM_TIERS.map((tier) => (
              <button
                key={tier.level}
                type="button"
                className={`zoom-tier-btn level-${tier.level} ${effectivePinLevel === tier.level ? 'active' : ''}`}
                onClick={() => (tier.level === 'nasional' ? onSelectNasional() : onJumpZoomLevel(tier.targetZoom))}
              >
                <i className={`pin-dot level-${tier.level}`} />
                <span>{tier.label}</span>
              </button>
            ))}
          </div>
        </div>
      </div>
    </section>
  )
}

function App() {
  const [filters, setFilters] = useState<FilterState>(() => readInitialFilters())
  const [tab, setTab] = useState<MainTab>('proyek')
  const [selectedPaketId, setSelectedPaketId] = useState<string | null>(null)
  const [selectedPenyediaId, setSelectedPenyediaId] = useState<string | null>(null)
  const [penyediaProfile, setPenyediaProfile] = useState<PenyediaDetail | null>(null)
  const [penyediaProfileLoading, setPenyediaProfileLoading] = useState(false)
  const [detailTab, setDetailTab] = useState<DetailTab>('ringkasan')
  const [followUpSection, setFollowUpSection] = useState<FollowUpSection>('laporan')
  const [ppidRequestedDoc, setPpidRequestedDoc] = useState<string | undefined>(undefined)

  const [query, setQuery] = useState('')
  const [searchOpenAt, setSearchOpenAt] = useState<'map' | 'sidebar' | null>(null)
  const [searchResults, setSearchResults] = useState<GroupedSearchResult | null>(null)
  const [searchLoading, setSearchLoading] = useState(false)
  const [sidebarOpen, setSidebarOpen] = useState<boolean>(() => {
    const initialWilayah = new URLSearchParams(window.location.search).get('wilayah')
    return Boolean(initialWilayah && initialWilayah !== '00')
  })
  const [is3D, setIs3D] = useState(false)
  const [priorityOnly, setPriorityOnly] = useState(false)
  const [zoomLevel, setZoomLevel] = useState<PinLevel>('nasional')
  const [currentZoom, setCurrentZoom] = useState<number>(4.1)
  const currentZoomRef = useRef<number>(4.1)
  const [viewportBbox, setViewportBbox] = useState<[number, number, number, number] | null>(null)
  const [selectedIslandId, setSelectedIslandId] = useState<string | null>(null)
  const [flyToViewport, setFlyToViewport] = useState<MapViewport | undefined>(undefined)
  const flyNonceRef = useRef(0)
  const regionGeoCacheRef = useRef<Map<string, { centroid: { lat: number; lng: number } | null; tipe: string }>>(new Map())
  const pendingFlyKodeRef = useRef<string | null>((() => {
    const initialWilayah = new URLSearchParams(window.location.search).get('wilayah')
    return initialWilayah && initialWilayah !== '00' ? initialWilayah : null
  })())
  const pendingFlyPreserveZoomRef = useRef<boolean>(false)
  const [filterOpen, setFilterOpen] = useState(false)
  const [sortOpen, setSortOpen] = useState(false)
  const sortControlRef = useRef<HTMLDivElement | null>(null)

  useEffect(() => {
    if (!sortOpen) return
    const handlePointerDown = (event: PointerEvent) => {
      if (sortControlRef.current && !sortControlRef.current.contains(event.target as Node)) {
        setSortOpen(false)
      }
    }
    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') setSortOpen(false)
    }
    window.addEventListener('pointerdown', handlePointerDown)
    window.addEventListener('keydown', handleKeyDown)
    return () => {
      window.removeEventListener('pointerdown', handlePointerDown)
      window.removeEventListener('keydown', handleKeyDown)
    }
  }, [sortOpen])

  const [nationalPin, setNationalPin] = useState<WilayahPinItem | null>(null)
  const [nationalPusatCount, setNationalPusatCount] = useState<number | null>(null)
  const [nationalApbnTotal, setNationalApbnTotal] = useState<number | null>(null)
  const [provincePins, setProvincePins] = useState<WilayahPinItem[]>([])
  const [pinItems, setPinItems] = useState<WilayahPinItem[]>([])
  const [pinItemsLevel, setPinItemsLevel] = useState<PinLevel | null>(null)
  const [loadedPinRequestKey, setLoadedPinRequestKey] = useState<string | null>(null)
  const [kecamatanPins, setKecamatanPins] = useState<WilayahPinItem[]>([])
  const [childRegions, setChildRegions] = useState<Wilayah[]>([])
  const [childRegionsParent, setChildRegionsParent] = useState<string | null>(null)
  const [showAllChildren, setShowAllChildren] = useState(false)
  const [guideDismissed, setGuideDismissed] = useState<boolean>(() => {
    try {
      return window.localStorage.getItem('jejakdana_guide_dismissed_v1') === '1'
    } catch {
      return false
    }
  })
  const [packages, setPackages] = useState<Package[]>([])
  const [paketPage, setPaketPage] = useState(1)
  const [paketLastPage, setPaketLastPage] = useState(1)
  const [loadingMorePaket, setLoadingMorePaket] = useState(false)
  const [serverPrioritasCount, setServerPrioritasCount] = useState<number | null>(null)
  const [regionDetail, setRegionDetail] = useState<WilayahDetail | null>(null)
  const [lapisDana, setLapisDana] = useState<LapisDanaResponse | null>(null)
  const [anggaranItems, setAnggaranItems] = useState<AnggaranKegiatanItem[]>([])
  const [anggaranMeta, setAnggaranMeta] = useState<AnggaranIndexMeta | null>(null)
  const [anggaranPage, setAnggaranPage] = useState(1)
  const [loadingMoreAnggaran, setLoadingMoreAnggaran] = useState(false)
  const [penerimaItems, setPenerimaItems] = useState<PenerimaManfaatItem[]>([])
  const [penerimaMeta, setPenerimaMeta] = useState<PenerimaManfaatIndexMeta | null>(null)
  const [penerimaPage, setPenerimaPage] = useState(1)
  const [loadingMorePenerima, setLoadingMorePenerima] = useState(false)

  const [totalPackages, setTotalPackages] = useState<number | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [reloadNonce, setReloadNonce] = useState(0)
  const loadedScopeKeyRef = useRef<string | null>(null)

  const [detail, setDetail] = useState<PaketDetail | null>(null)
  const [detailLoading, setDetailLoading] = useState(false)
  const [rabItems, setRabItems] = useState<RabComparisonItem[]>([])
  const [rabMeta, setRabMeta] = useState<PaketAnggaranComparisonMeta | null>(null)
  const [dokumenItems, setDokumenItems] = useState<DokumenItem[]>([])
  const [dokumenMeta, setDokumenMeta] = useState<PaketDokumenMeta | null>(null)
  const [penyediaDetail, setPenyediaDetail] = useState<PenyediaDetail | null>(null)

  const activeKode = filters.wilayah || '00'
  const activeKodeRef = useRef<string>(activeKode)
  useEffect(() => {
    activeKodeRef.current = activeKode
  }, [activeKode])
  const isStrictEligible = !selectedIslandId && (activeKode === '00' || activeKode.length === 2 || activeKode.length === 4)

  // Sinkronkan filter aktif ke URL.
  useEffect(() => {
    const params = new URLSearchParams()
    if (filters.tahun !== '2026') params.set('tahun', filters.tahun)
    if (activeKode !== '00') params.set('wilayah', activeKode)
    if (isStrictEligible && !filters.nationalOnly) params.set('scope', 'subtree')
    if (filters.activeOnly) params.set('aktif', '1')
    if (filters.hasRab) params.set('rab', '1')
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
  }, [activeKode, isStrictEligible, filters.nationalOnly, filters.activeOnly, filters.hasRab, filters.tahun, filters.dana, filters.jenis, filters.kategoriPengadaan, filters.metode, filters.status, filters.tingkatTemuan, filters.sort])

  const bboxKey = viewportBbox
    ? [
        (Math.floor(viewportBbox[0] * 20) / 20).toFixed(2),
        (Math.floor(viewportBbox[1] * 20) / 20).toFixed(2),
        (Math.ceil(viewportBbox[2] * 20) / 20).toFixed(2),
        (Math.ceil(viewportBbox[3] * 20) / 20).toFixed(2),
      ].join(',')
    : ''

  const rememberRegionGeo = useCallback((kodeBps: string, centroid: { lat: number; lng: number } | null | undefined, tipe: string) => {
    if (!kodeBps || !centroid) return
    regionGeoCacheRef.current.set(kodeBps, { centroid, tipe })
  }, [])

  const triggerFlyToRegion = useCallback((
    kodeBps: string,
    centroid: { lat: number; lng: number } | null | undefined,
    tipe?: string,
    preserveDeeperZoom = false,
  ) => {
    if (kodeBps === '00') {
      flyNonceRef.current += 1
      setFlyToViewport({ center: [117.5, -2.2], zoom: 4.1, nonce: flyNonceRef.current })
      return
    }
    if (centroid) {
      const baseZoom = inferZoomForRegion(kodeBps, tipe)
      const targetZoom = preserveDeeperZoom ? Math.max(baseZoom, currentZoomRef.current) : baseZoom
      flyNonceRef.current += 1
      setFlyToViewport({
        center: [centroid.lng, centroid.lat],
        zoom: targetZoom,
        nonce: flyNonceRef.current,
      })
    }
  }, [])

  // Muat ringkasan nasional (00 + proyek pusat APBN) & 38 provinsi sekali per tahun untuk agregasi Level 1 & Level 2.
  useEffect(() => {
    const controller = new AbortController()
    Promise.all([
      fetchJson<WilayahPinItem[]>(`/api/v1/wilayah/pins?tahun=${filters.tahun}&level=provinsi`, controller.signal).catch(() => null),
      fetchJson<WilayahPinItem[]>(`/api/v1/wilayah/pins?tahun=${filters.tahun}&level=nasional`, controller.signal).catch(() => null),
      fetchJson<Package[], PaketIndexMeta>(`/api/v1/paket?tahun=${filters.tahun}&wilayah=00&scope=pusat&per_page=1`, controller.signal).catch(() => null),
      fetchJson<LapisDanaResponse>(`/api/v1/wilayah/00/lapis-dana?tahun=${filters.tahun}`, controller.signal).catch(() => null),
    ]).then(([provRes, natPinRes, natPaketRes, natLapisRes]) => {
      if (controller.signal.aborted) return
      const provs = provRes?.data ?? []
      provs.forEach((p) => rememberRegionGeo(p.kode_bps, p.centroid, p.tipe))
      setProvincePins(provs)
      setNationalPin(natPinRes?.data?.[0] ?? null)
      setNationalPusatCount(natPaketRes?.meta.pagination?.total ?? null)
      const pusatLayer = natLapisRes?.data?.tujuh_lapis?.find((layer) => layer.kode === 'pusat')
      const natSum = pusatLayer?.total_pagu
        ? Number(pusatLayer.total_pagu)
        : (natLapisRes?.data?.belanja_per_lapis?.reduce((acc, item) => acc + item.total_pagu, 0) ?? 0)
      setNationalApbnTotal(natSum > 0 ? natSum : null)
    })
    return () => controller.abort()
  }, [filters.tahun, rememberRegionGeo])

  const pinRequestKey = zoomLevel === 'nasional' || zoomLevel === 'pulau' || zoomLevel === 'provinsi'
    ? null
    : `${filters.tahun}|${zoomLevel}|${bboxKey}`
  const pinsLoading = pinRequestKey !== null && loadedPinRequestKey !== pinRequestKey

  // Muat pin Kab/Kota, Kecamatan, atau Desa/Kelurahan sesuai level zoom & viewport bbox.
  useEffect(() => {
    if (pinRequestKey === null) return
    const controller = new AbortController()
    const params = new URLSearchParams({
      tahun: filters.tahun,
      level: zoomLevel,
    })
    if (bboxKey) {
      params.set('bbox', bboxKey)
    }

    fetchJson<WilayahPinItem[]>(`/api/v1/wilayah/pins?${params.toString()}`, controller.signal)
      .then(async (res) => {
        if (controller.signal.aborted) return
        res.data.forEach((p) => rememberRegionGeo(p.kode_bps, p.centroid, p.tipe))
        setPinItems(res.data)
        setPinItemsLevel(zoomLevel)
        setLoadedPinRequestKey(pinRequestKey)
        if (zoomLevel === 'kecamatan') {
          setKecamatanPins(res.data)
        } else if (zoomLevel === 'desa' && res.data.length === 0) {
          const kecParams = new URLSearchParams({ tahun: filters.tahun, level: 'kecamatan' })
          if (bboxKey) kecParams.set('bbox', bboxKey)
          const kecRes = await fetchJson<WilayahPinItem[]>(`/api/v1/wilayah/pins?${kecParams.toString()}`, controller.signal).catch(() => null)
          if (!controller.signal.aborted && kecRes) {
            kecRes.data.forEach((p) => rememberRegionGeo(p.kode_bps, p.centroid, p.tipe))
            setKecamatanPins(kecRes.data)
          }
        }
      })
      .catch(() => {
        if (!controller.signal.aborted) {
          setPinItems([])
          setPinItemsLevel(zoomLevel)
          setLoadedPinRequestKey(pinRequestKey)
        }
      })
    return () => controller.abort()
  }, [filters.tahun, zoomLevel, bboxKey, pinRequestKey, rememberRegionGeo])

  const selectedIsland = useMemo(() => findIslandById(selectedIslandId), [selectedIslandId])

  const buildPaketQueryParams = useCallback((pageNum = 1) => {
    const paketParams = new URLSearchParams({
      tahun: filters.tahun,
      per_page: '50',
      page: String(pageNum),
      sort: filters.sort,
    })
    if (selectedIsland) {
      paketParams.set('wilayah_list', selectedIsland.provinceCodes.join(','))
    } else {
      paketParams.set('wilayah', activeKode)
      if (activeKode === '00' && filters.nationalOnly) {
        paketParams.set('scope', 'pusat')
      } else if ((activeKode.length === 2 || activeKode.length === 4) && filters.nationalOnly) {
        paketParams.set('scope', 'direct')
      }
    }
    if (filters.activeOnly) paketParams.set('active_only', '1')
    if (filters.hasRab) paketParams.set('has_rab', '1')
    if (filters.dana) paketParams.set('dana', filters.dana)
    if (filters.jenis) paketParams.set('jenis', filters.jenis)
    if (filters.kategoriPengadaan) paketParams.set('kategori_pengadaan', filters.kategoriPengadaan)
    if (filters.metode) paketParams.set('metode', filters.metode)
    if (filters.status) paketParams.set('status', filters.status)
    if (filters.tingkatTemuan) paketParams.set('tingkat_temuan', filters.tingkatTemuan)
    return paketParams
  }, [activeKode, selectedIsland, filters.nationalOnly, filters.activeOnly, filters.hasRab, filters.tahun, filters.dana, filters.jenis, filters.kategoriPengadaan, filters.metode, filters.status, filters.tingkatTemuan, filters.sort])

  const buildModeQueryParams = useCallback((pageNum = 1) => {
    const modeParams = new URLSearchParams({
      tahun: filters.tahun,
      per_page: '30',
      page: String(pageNum),
    })
    if (selectedIsland) {
      modeParams.set('wilayah', '00')
      modeParams.set('scope', 'direct')
    } else {
      modeParams.set('wilayah', activeKode)
      if (isStrictEligible && filters.nationalOnly) {
        modeParams.set('scope', 'direct')
      }
    }
    return modeParams
  }, [activeKode, isStrictEligible, selectedIsland, filters.nationalOnly, filters.tahun])

  // Muat metadata wilayah + daftar sub-wilayah lebih dulu agar navigasi & flyTo langsung responsif, sambil memuat paket/anggaran/desa.
  useEffect(() => {
    const controller = new AbortController()

    if (!selectedIsland) {
      void fetchJson<WilayahDetail>(`/api/v1/wilayah/${activeKode}?tahun=${filters.tahun}`, controller.signal)
        .then((showRes) => {
          if (controller.signal.aborted) return
          const detailData = showRes?.data ?? null
          if (detailData) {
            rememberRegionGeo(detailData.kode_bps, detailData.centroid, detailData.tipe)
            if (pendingFlyKodeRef.current === activeKode) {
              const preserveDeeper = pendingFlyPreserveZoomRef.current
              pendingFlyKodeRef.current = null
              pendingFlyPreserveZoomRef.current = false
              triggerFlyToRegion(activeKode, detailData.centroid, detailData.tipe, preserveDeeper)
            }
          }
          setRegionDetail(detailData)
        })
        .catch(() => {
          if (!controller.signal.aborted) setRegionDetail(null)
        })

      if (activeKode.length <= 6) {
        void fetchJson<Wilayah[]>(`/api/v1/wilayah?parent=${activeKode}&tahun=${filters.tahun}`, controller.signal)
          .then((childrenRes) => {
            if (controller.signal.aborted) return
            const items = childrenRes?.data ?? []
            items.forEach((item) => rememberRegionGeo(item.kode_bps, item.centroid, item.tipe))
            setChildRegions(items)
            setChildRegionsParent(activeKode)
          })
          .catch(() => {
            if (!controller.signal.aborted) {
              setChildRegions([])
              setChildRegionsParent(activeKode)
            }
          })
      }
    }

    async function load() {
      const scopeKey = `${selectedIsland?.id ?? activeKode}|${filters.tahun}`
      const scopeChanged = loadedScopeKeyRef.current !== null && loadedScopeKeyRef.current !== scopeKey
      loadedScopeKeyRef.current = scopeKey

      setLoading(true)
      setError(null)
      if (scopeChanged) {
        setPackages([])
        setTotalPackages(null)
        setServerPrioritasCount(null)
        setLapisDana(null)
        setAnggaranItems([])
        setAnggaranMeta(null)
        setPenerimaItems([])
        setPenerimaMeta(null)
      }
      try {
        const paketParams = buildPaketQueryParams(1)
        const modeParams = buildModeQueryParams(1)

        const [paketRes, lapisRes, anggaranRes, penerimaRes] = await Promise.all([
          fetchJson<Package[], PaketIndexMeta>(`/api/v1/paket?${paketParams.toString()}`, controller.signal),
          fetchJson<LapisDanaResponse>(
            `/api/v1/wilayah/${selectedIsland ? '00' : activeKode}/lapis-dana?tahun=${filters.tahun}`,
            controller.signal,
          ).catch(() => null),
          fetchJson<AnggaranKegiatanItem[], AnggaranIndexMeta>(`/api/v1/anggaran?${modeParams.toString()}`, controller.signal).catch(() => null),
          fetchJson<PenerimaManfaatItem[], PenerimaManfaatIndexMeta>(`/api/v1/penerima-manfaat?${modeParams.toString()}`, controller.signal).catch(() => null),
        ])

        if (controller.signal.aborted) return

        setPackages(paketRes.data)
        setPaketPage(paketRes.meta.pagination?.page ?? 1)
        setPaketLastPage(paketRes.meta.pagination?.last_page ?? 1)
        setTotalPackages(paketRes.meta.pagination?.total ?? paketRes.data.length)
        setServerPrioritasCount(paketRes.meta.ringkasan?.temuan_prioritas ?? null)
        setLapisDana(lapisRes?.data ?? null)
        setAnggaranItems(anggaranRes?.data ?? [])
        setAnggaranMeta(anggaranRes?.meta ?? null)
        setAnggaranPage(anggaranRes?.meta.pagination?.page ?? 1)
        setPenerimaItems(penerimaRes?.data ?? [])
        setPenerimaMeta(penerimaRes?.meta ?? null)
        setPenerimaPage(penerimaRes?.meta.pagination?.page ?? 1)
        if ((penerimaRes?.meta.pagination?.total ?? penerimaRes?.data?.length ?? 0) === 0) {
          setTab((curr) => (curr === 'penerima' ? 'proyek' : curr))
        }
      } catch (cause) {
        if (controller.signal.aborted) return
        setPackages([])
        setTotalPackages(null)
        setServerPrioritasCount(null)
        setLapisDana(null)
        setError(cause instanceof Error ? cause.message : 'Gagal memuat data')
      } finally {
        if (!controller.signal.aborted) setLoading(false)
      }
    }

    void load()
    return () => controller.abort()
  }, [activeKode, selectedIsland, filters.tahun, reloadNonce, buildPaketQueryParams, buildModeQueryParams, rememberRegionGeo, triggerFlyToRegion])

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

  // Hanya pakai pinItems yang memang berasal dari zoomLevel aktif agar tidak memicu "0 wilayah aktif" saat transisi level.
  const currentLevelPins = useMemo(
    () => (pinItemsLevel === zoomLevel ? pinItems : []),
    [pinItems, pinItemsLevel, zoomLevel],
  )

  // Jika anak wilayah desa/kelurahan dari kecamatan aktif sudah dimuat di sidebar, tampilkan segera sebagai pin desa
  // sambil menunggu pin desa viewport penuh selesai dimuat dari API.
  const childDesaPins = useMemo<WilayahPinItem[]>(() => {
    if (zoomLevel !== 'desa') return []
    return childRegions
      .filter((item) => (item.tipe === 'desa' || item.tipe === 'kelurahan') && item.centroid !== null)
      .map((item) => ({
        kode_bps: item.kode_bps,
        nama: item.nama,
        tipe: item.tipe,
        centroid: item.centroid,
        total_paket: item.total_paket,
        direct_paket: item.total_paket,
        total_pagu: item.total_pagu,
        total_kontrak: item.total_kontrak,
        temuan_prioritas: item.temuan_prioritas,
      }))
  }, [zoomLevel, childRegions])

  const activeDesaPins = currentLevelPins.length > 0 ? currentLevelPins : childDesaPins

  // Level efektif: saat berada di Zoom Desa/Kelurahan, pertahankan level 'desa' selama masih memuat atau ada pin desa;
  // hanya fallback ke 'kecamatan' bila API desa sudah selesai dan benar-benar belum ada pin desa di viewport.
  const desaFetchCompletedEmpty = !pinsLoading && pinItemsLevel === 'desa' && currentLevelPins.length === 0 && childDesaPins.length === 0
  const effectivePinLevel: PinLevel = zoomLevel === 'desa' && desaFetchCompletedEmpty && kecamatanPins.length > 0
    ? 'kecamatan'
    : zoomLevel

  const allMapPins = useMemo<MapRegionPin[]>(() => {
    if (effectivePinLevel === 'nasional') {
      return [{
        kodeBps: '00',
        name: 'Indonesia',
        level: 'nasional',
        levelLabel: pinLevelLabels.nasional,
        projectCount: nationalPusatCount ?? nationalPin?.direct_paket ?? 0,
        priorityFindings: nationalPin?.temuan_prioritas ?? 0,
        budgetLabel: formatCompactRupiah(nationalApbnTotal ?? nationalPin?.total_pagu ?? null),
        coordinates: [117.5, -2.2],
      }]
    }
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
      : zoomLevel === 'desa'
        ? (effectivePinLevel === 'kecamatan' ? kecamatanPins : activeDesaPins)
        : currentLevelPins

    return sourcePins.flatMap((pin) => {
      if (!pin.centroid) return []
      const level = mapWilayahTipeToPinLevel(pin.tipe)
      if (level !== effectivePinLevel) return []
      const count = pin.kode_bps === '00'
        ? (nationalPusatCount ?? pin.direct_paket ?? pin.total_paket)
        : level === 'provinsi'
          ? (pin.direct_paket || pin.total_paket)
          : level === 'kabupaten'
            ? (pin.direct_paket > 0 ? pin.direct_paket : pin.total_paket)
            : pin.total_paket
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
  }, [effectivePinLevel, islandStats, nationalPin, nationalPusatCount, nationalApbnTotal, provincePins, currentLevelPins, activeDesaPins, kecamatanPins, zoomLevel])

  const priorityPinCount = useMemo(
    () => allMapPins.filter((pin) => pin.priorityFindings > 0).length,
    [allMapPins],
  )

  const mapPins = useMemo<MapRegionPin[]>(
    () => (priorityOnly ? allMapPins.filter((pin) => pin.priorityFindings > 0) : allMapPins),
    [allMapPins, priorityOnly],
  )

  const activeRegionDetail = regionDetail?.kode_bps === activeKode ? regionDetail : null
  const activeChildRegions = useMemo(() => {
    if (selectedIsland || childRegionsParent !== activeKode) return []
    return [...childRegions].sort((a, b) => {
      const aHas = a.total_paket > 0 || Number(a.total_pagu || 0) > 0 ? 1 : 0
      const bHas = b.total_paket > 0 || Number(b.total_pagu || 0) > 0 ? 1 : 0
      if (aHas !== bHas) return bHas - aHas
      const paguDiff = Number(b.total_pagu || 0) - Number(a.total_pagu || 0)
      if (paguDiff !== 0) return paguDiff
      return a.nama.localeCompare(b.nama, 'id')
    })
  }, [selectedIsland, childRegionsParent, activeKode, childRegions])

  const childRegionGroupLabel = activeKode === '00'
    ? 'Provinsi'
    : activeKode.length === 2
      ? 'Kabupaten / Kota'
      : activeKode.length === 4
        ? 'Kecamatan'
        : 'Desa / Kelurahan'

  const handleViewportChange = useCallback((state: ViewportStateEvent) => {
    setZoomLevel(state.level)
    setCurrentZoom(state.zoom)
    currentZoomRef.current = state.zoom
    setViewportBbox(state.bbox)
  }, [])

  const jumpToZoomLevel = useCallback((targetZoom: number) => {
    flyNonceRef.current += 1
    setFlyToViewport({ zoom: targetZoom, nonce: flyNonceRef.current })
  }, [])

  useEffect(() => {
    if (!selectedPenyediaId) return
    const controller = new AbortController()
    let cancelled = false

    async function loadVendor() {
      try {
        const res = await fetchJson<PenyediaDetail>(`/api/v1/penyedia/${selectedPenyediaId}?per_page=20`, controller.signal)
        if (!cancelled && !controller.signal.aborted) setPenyediaProfile(res.data)
      } catch {
        if (!cancelled && !controller.signal.aborted) setPenyediaProfile(null)
      } finally {
        if (!cancelled && !controller.signal.aborted) setPenyediaProfileLoading(false)
      }
    }

    void loadVendor()
    return () => {
      cancelled = true
      controller.abort()
    }
  }, [selectedPenyediaId])

  const activePenyediaProfile = selectedPenyediaId && penyediaProfile?.penyedia.public_id === selectedPenyediaId
    ? penyediaProfile
    : null

  const loadMorePackages = useCallback(async () => {
    if (loadingMorePaket || paketPage >= paketLastPage) return
    setLoadingMorePaket(true)
    try {
      const nextPage = paketPage + 1
      const params = buildPaketQueryParams(nextPage)
      const res = await fetchJson<Package[], PaketIndexMeta>(`/api/v1/paket?${params.toString()}`)
      setPackages((prev) => [...prev, ...res.data])
      setPaketPage(res.meta.pagination?.page ?? nextPage)
      setPaketLastPage(res.meta.pagination?.last_page ?? paketLastPage)
    } catch {
      // Abaikan kegagalan memuat halaman lanjutan agar daftar yang ada tetap tampil.
    } finally {
      setLoadingMorePaket(false)
    }
  }, [loadingMorePaket, paketPage, paketLastPage, buildPaketQueryParams])

  const loadMoreAnggaran = useCallback(async () => {
    const lastPage = anggaranMeta?.pagination.last_page ?? 1
    if (loadingMoreAnggaran || anggaranPage >= lastPage) return
    setLoadingMoreAnggaran(true)
    try {
      const nextPage = anggaranPage + 1
      const params = buildModeQueryParams(nextPage)
      const res = await fetchJson<AnggaranKegiatanItem[], AnggaranIndexMeta>(`/api/v1/anggaran?${params.toString()}`)
      setAnggaranItems((prev) => [...prev, ...res.data])
      setAnggaranPage(res.meta.pagination?.page ?? nextPage)
    } catch {
      // Abaikan agar data yang sudah dimuat tetap stabil.
    } finally {
      setLoadingMoreAnggaran(false)
    }
  }, [loadingMoreAnggaran, anggaranPage, anggaranMeta, buildModeQueryParams])

  const loadMorePenerima = useCallback(async () => {
    const lastPage = penerimaMeta?.pagination.last_page ?? 1
    if (loadingMorePenerima || penerimaPage >= lastPage) return
    setLoadingMorePenerima(true)
    try {
      const nextPage = penerimaPage + 1
      const params = buildModeQueryParams(nextPage)
      const res = await fetchJson<PenerimaManfaatItem[], PenerimaManfaatIndexMeta>(`/api/v1/penerima-manfaat?${params.toString()}`)
      setPenerimaItems((prev) => [...prev, ...res.data])
      setPenerimaPage(res.meta.pagination?.page ?? nextPage)
    } catch {
      // Abaikan agar data yang sudah dimuat tetap stabil.
    } finally {
      setLoadingMorePenerima(false)
    }
  }, [loadingMorePenerima, penerimaPage, penerimaMeta, buildModeQueryParams])

  const selectIsland = useCallback((islandId: string) => {
    setSelectedIslandId(islandId)
    setFilters((prev) => ({
      ...prev,
      wilayah: '00',
      wilayahNama: '',
    }))
    setSelectedPaketId(null)
    setSelectedPenyediaId(null)
    setTab('proyek')
    setSearchOpenAt(null)
    setSidebarOpen(true)
    const island = findIslandById(islandId)
    if (island) {
      flyNonceRef.current += 1
      setFlyToViewport({ center: island.center, zoom: 4.9, nonce: flyNonceRef.current })
    }
  }, [])

  const selectRegion = useCallback((kodeBps: string, nama: string, openSidebar = true, shouldFly = false) => {
    const targetKode = kodeBps || '00'
    setSelectedIslandId(null)
    setShowAllChildren(false)
    setFilters((prev) => ({
      ...prev,
      wilayah: targetKode,
      wilayahNama: nama,
      nationalOnly: true,
    }))
    setSelectedPaketId(null)
    setSelectedPenyediaId(null)
    setTab('proyek')
    setSearchOpenAt(null)
    if (openSidebar) setSidebarOpen(true)

    if (shouldFly) {
      if (targetKode === '00') {
        pendingFlyKodeRef.current = null
        pendingFlyPreserveZoomRef.current = false
        triggerFlyToRegion('00', null, 'nasional')
      } else {
        const prevKode = activeKodeRef.current
        const preserveDeeper = prevKode === '00' || targetKode.length >= prevKode.length
        const match = [...provincePins, ...pinItems, ...kecamatanPins, ...childRegions].find(
          (pin) => pin.kode_bps === targetKode && pin.centroid !== null,
        )
        const cached = match?.centroid
          ? { centroid: match.centroid, tipe: match.tipe }
          : regionGeoCacheRef.current.get(targetKode)
        if (cached?.centroid) {
          pendingFlyKodeRef.current = null
          pendingFlyPreserveZoomRef.current = false
          triggerFlyToRegion(targetKode, cached.centroid, cached.tipe, preserveDeeper)
        } else {
          pendingFlyKodeRef.current = targetKode
          pendingFlyPreserveZoomRef.current = preserveDeeper
        }
      }
    }
  }, [provincePins, pinItems, kecamatanPins, childRegions, triggerFlyToRegion])

  const openProjectDetail = useCallback((publicId: string) => {
    setSelectedPenyediaId(null)
    setSelectedPaketId(publicId)
    setTab('proyek')
    setDetailTab('ringkasan')
    setFollowUpSection('laporan')
    setSearchOpenAt(null)
    setSidebarOpen(true)
  }, [])

  const openPenyediaDetail = useCallback((publicId: string) => {
    setSelectedPaketId(null)
    setPenyediaProfileLoading(true)
    setSelectedPenyediaId(publicId)
    setSearchOpenAt(null)
    setSidebarOpen(true)
  }, [])

  const resetFilters = useCallback(() => {
    setSelectedIslandId(null)
    setFilters({
      wilayah: '00',
      wilayahNama: '',
      nationalOnly: true,
      activeOnly: false,
      hasRab: false,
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
    setSelectedPenyediaId(null)
    setTab('proyek')
    setQuery('')
    setSearchResults(null)
    setSearchOpenAt(null)
    pendingFlyKodeRef.current = null
    triggerFlyToRegion('00', null, 'nasional')
  }, [triggerFlyToRegion])

  const priority = selectedIsland && activeIslandStats
    ? activeIslandStats.temuanPrioritas
    : (serverPrioritasCount ?? packages.reduce((sum, paket) => sum + paket.temuan_summary.prioritas_count, 0))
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

  const breadcrumbs = useMemo(() => {
    if (selectedIsland) {
      return [
        { kode_bps: '00', nama: 'Indonesia', tipe: 'nasional' as const },
        { kode_bps: selectedIsland.kodeBps, nama: `Pulau ${selectedIsland.name}`, tipe: 'nasional' as const },
      ]
    }
    if (activeKode === '00') {
      return [{ kode_bps: '00', nama: 'Indonesia', tipe: 'nasional' as const }]
    }
    if (activeRegionDetail?.breadcrumbs && activeRegionDetail.breadcrumbs.length > 0) {
      return activeRegionDetail.breadcrumbs
    }
    if (regionDetail?.breadcrumbs) {
      const idx = regionDetail.breadcrumbs.findIndex((crumb) => crumb.kode_bps === activeKode)
      if (idx >= 0) {
        return regionDetail.breadcrumbs.slice(0, idx + 1)
      }
    }
    return [
      { kode_bps: '00', nama: 'Indonesia', tipe: 'nasional' as const },
      {
        kode_bps: activeKode,
        nama: regionLabel,
        tipe: (activeKode.length === 2 ? 'provinsi' : activeKode.length === 4 ? 'kabupaten' : 'kecamatan') as WilayahTipe,
      },
    ]
  }, [selectedIsland, activeKode, activeRegionDetail, regionDetail, regionLabel])
  const hasAnyActiveFilter = Boolean(selectedIsland || activeKode !== '00' || filters.activeOnly || filters.hasRab || filters.dana || filters.jenis || filters.kategoriPengadaan || filters.metode || filters.status || filters.tingkatTemuan)

  const totalBelanjaWilayah = useMemo(() => {
    if (!lapisDana) return null
    if (activeKode === '00' && !selectedIsland) {
      const pusatLayer = lapisDana.tujuh_lapis.find((layer) => layer.kode === 'pusat')
      if (pusatLayer?.total_pagu) return Number(pusatLayer.total_pagu)
    }
    const sum = lapisDana.belanja_per_lapis.reduce((acc, item) => acc + item.total_pagu, 0)
    return sum > 0 ? sum : null
  }, [lapisDana, activeKode, selectedIsland])

  const totalTransferWilayah = useMemo(() => {
    if (!lapisDana) return null
    const sum = lapisDana.transfer_terpisah.reduce((acc, item) => acc + item.total_pagu, 0)
    return sum > 0 ? sum : null
  }, [lapisDana])

  const totalRealisasiWilayah = useMemo(() => {
    if (!lapisDana) return null
    if (activeKode === '00' && !selectedIsland) {
      const pusatLayer = lapisDana.tujuh_lapis.find((layer) => layer.kode === 'pusat')
      if (pusatLayer?.total_realisasi) return Number(pusatLayer.total_realisasi)
    }
    const sum = lapisDana.belanja_per_lapis.reduce((acc, item) => acc + (item.total_realisasi || 0), 0)
    return sum > 0 ? sum : null
  }, [lapisDana, activeKode, selectedIsland])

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
            ? 'Cari wilayah atau proyek…'
            : 'Cari kota, desa, atau proyek…'}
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
                      onClick={() => {
                        setQuery('')
                        setSearchResults(null)
                        selectRegion(item.kode_bps, item.nama, true, true)
                      }}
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
                    <button
                      key={item.public_id}
                      type="button"
                      className="search-option"
                      onClick={() => openPenyediaDetail(item.public_id)}
                    >
                      <strong>{item.nama}</strong>
                      <span>{item.bentuk_usaha ?? 'Penyedia'} · {item.wilayah_nama ?? 'Wilayah belum tersedia'} · Lihat portofolio</span>
                    </button>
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
        pinsLoading={pinsLoading}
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
        onSelectRegion={(kodeBps, nama, openPanel) => selectRegion(kodeBps, nama, openPanel ?? true, true)}
        onSelectIsland={selectIsland}
        onSelectNasional={() => selectRegion('00', 'Indonesia', true, true)}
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
            {breadcrumbs.map((crumb, index) => {
              const isLast = index === breadcrumbs.length - 1
              const isClickable = !isLast || selectedPaketId !== null || selectedPenyediaId !== null
              const displayName = !isLast && breadcrumbs.length >= 4
                ? crumb.nama.replace(/^Kabupaten\s+/i, 'Kab. ')
                : crumb.nama
              return (
                <span key={crumb.kode_bps} className="crumb-item">
                  {index > 0 && <ChevronRight size={13} className="crumb-sep" aria-hidden="true" />}
                  {isClickable ? (
                    <button
                      type="button"
                      className="crumb-button"
                      title={crumb.nama}
                      onClick={() => selectRegion(crumb.kode_bps, crumb.nama, true, true)}
                    >
                      {displayName}
                    </button>
                  ) : (
                    <span className="crumb-current" title={crumb.nama}>{displayName}</span>
                  )}
                </span>
              )
            })}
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
          {/* ==================== TAMPILAN PORTOFOLIO PENYEDIA (SAAT PILIH PENYEDIA DARI PENCARIAN) ==================== */}
          {selectedPenyediaId ? (
            <section className="detail-preview" aria-label="Portofolio publik penyedia terpilih">
              <div className="detail-top-nav">
                <button type="button" className="back-button" onClick={() => setSelectedPenyediaId(null)}>
                  <ArrowLeft size={14} /> Kembali ke daftar
                </button>
              </div>

              {penyediaProfileLoading || !activePenyediaProfile ? (
                <div className="detail-loading">Memuat portofolio penyedia pengadaan…</div>
              ) : (
                <>
                  <div className="detail-heading">
                    <span className="project-thumb vendor-thumb-badge" aria-hidden="true">
                      <Building2 size={18} />
                    </span>
                    <div className="detail-heading-main">
                      <span className="eyebrow">
                        PORTOFOLIO PENYEDIA · {activePenyediaProfile.penyedia.bentuk_usaha ?? 'BADAN USAHA'}
                      </span>
                      <h1>{activePenyediaProfile.penyedia.nama}</h1>
                      <span className="code-label">
                        {activePenyediaProfile.penyedia.wilayah?.nama ?? 'Wilayah belum tersedia'}
                        {activePenyediaProfile.penyedia.alamat ? ` · ${activePenyediaProfile.penyedia.alamat}` : ''}
                      </span>
                    </div>
                  </div>

                  <div className="vendor-stats vendor-stats-top">
                    <div><strong className="num">{activePenyediaProfile.ringkasan.total_paket_3_tahun}</strong><span>Paket 3 tahun</span></div>
                    <div><strong className="num">{activePenyediaProfile.ringkasan.jumlah_opd}</strong><span>OPD berbeda</span></div>
                    <div><strong className="num">{activePenyediaProfile.ringkasan.lewat_tenggat_count}</strong><span>Lewat tenggat</span></div>
                    <div><strong className="num">{activePenyediaProfile.ringkasan.avg_rasio_kontrak_pagu !== null ? `${activePenyediaProfile.ringkasan.avg_rasio_kontrak_pagu}%` : '—'}</strong><span>Kontrak/pagu</span></div>
                  </div>

                  <div className="detail-section">
                    <h3>Paket Dimenangkan ({activePenyediaProfile.ringkasan.total_paket_semua})</h3>
                    {activePenyediaProfile.paket_dimenangkan.length === 0 ? (
                      <p className="method-note">Belum ada riwayat paket dimenangkan yang tercatat.</p>
                    ) : (
                      <div className="program-list">
                        {activePenyediaProfile.paket_dimenangkan.map((won) => (
                          <button
                            key={won.public_id}
                            type="button"
                            className="program-row interactive-row"
                            onClick={() => openProjectDetail(won.public_id)}
                          >
                            <div>
                              <strong>{won.nama}</strong>
                              <span>
                                {won.instansi_nama ?? 'Instansi'} · {won.wilayah_nama ?? 'Nasional'} · TA {won.tahun} · {won.kode_paket}
                              </span>
                            </div>
                            <div className="program-money">
                              <strong className="num">{formatCompactRupiah(won.nilai_kontrak ?? won.pagu)}</strong>
                              <span>{won.nilai_kontrak ? 'Kontrak' : 'Pagu'}</span>
                            </div>
                          </button>
                        ))}
                      </div>
                    )}
                  </div>
                </>
              )}
            </section>
          ) : selectedPaketId ? (
            /* ==================== TAMPILAN DETAIL PROYEK (MUNCUL SAAT BARIS LIST DITEKAN) ==================== */
            <section className="detail-preview" aria-label="Detail proyek terpilih">
              <div className="detail-top-nav">
                <button type="button" className="back-button" onClick={() => setSelectedPaketId(null)}>
                  <ArrowLeft size={14} /> Kembali
                </button>
                <div className="detail-top-actions">
                  {activeDetail && (
                    <WatchSubscribeControl
                      key={`paket-${activeDetail.public_id}`}
                      scopeType="paket"
                      targetCode={activeDetail.public_id}
                      targetLabel={activeDetail.nama}
                    />
                  )}
                  {activeDetail?.provenance.sumber_url && (
                    <a className="secondary-button detail-source-btn" href={activeDetail.provenance.sumber_url} target="_blank" rel="noreferrer">
                      Sumber LPSE <ExternalLink size={13} />
                    </a>
                  )}
                </div>
              </div>

              {detailLoading || !activeDetail ? (
                <div className="detail-loading">Memuat rincian proyek dan anggaran…</div>
              ) : (
                <>
                  <div className="detail-heading">
                    <ProjectThumbnail
                      nama={activeDetail.nama}
                      jenis={activeDetail.jenis}
                      metode={activeDetail.metode}
                    />
                    <div className="detail-heading-main">
                      <span className="eyebrow">
                        {isNonTenderMetode(activeDetail.metode) ? 'NON-TENDER' : 'TENDER'} · {activeDetail.wilayah?.nama.toUpperCase() ?? 'NASIONAL'}
                        {activeDetail.status === 'dibatalkan' ? ' · DIBATALKAN' : ''}
                      </span>
                      <h1>{activeDetail.nama}</h1>
                      <span className="code-label">
                        {activeDetail.kode_paket}
                        {activeDetail.sumber_dana ? ` · ${activeDetail.sumber_dana.kode}` : ''}
                        {activeDetail.ppk_inisial ? ` · PPK ${activeDetail.ppk_inisial}` : ''}
                      </span>
                    </div>
                  </div>

                  <div className="sub-tabs" role="tablist" aria-label="Bagian berkas proyek">
                    <button type="button" role="tab" aria-selected={detailTab === 'ringkasan'} className={`sub-tab ${detailTab === 'ringkasan' ? 'active' : ''}`} onClick={() => setDetailTab('ringkasan')}>
                      Ringkasan
                    </button>
                    <button type="button" role="tab" aria-selected={detailTab === 'rab'} className={`sub-tab ${detailTab === 'rab' ? 'active' : ''}`} onClick={() => setDetailTab('rab')}>
                      RAB
                      {activeRabItems.length > 0 && <span className="sub-tab-count">{activeRabItems.length}</span>}
                    </button>
                    <button type="button" role="tab" aria-selected={detailTab === 'dokumen'} className={`sub-tab ${detailTab === 'dokumen' ? 'active' : ''}`} onClick={() => setDetailTab('dokumen')}>
                      Dokumen
                      <span className="sub-tab-count">{activeDokumenMeta?.tersedia_count ?? activeDetail.dokumen_summary.tersedia_count}</span>
                    </button>
                    <button type="button" role="tab" aria-selected={detailTab === 'tindak_lanjut'} className={`sub-tab ${detailTab === 'tindak_lanjut' ? 'active' : ''}`} onClick={() => setDetailTab('tindak_lanjut')}>
                      Lapor & PPID
                      {(activeDetail.tanggapan_resmi?.length ?? 0) > 0 && (
                        <span className="sub-tab-count">{activeDetail.tanggapan_resmi?.length ?? 0}</span>
                      )}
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
                          onRequestPpid={() => {
                            setPpidRequestedDoc('Harga Perkiraan Sendiri (HPS)')
                            setFollowUpSection('ppid')
                            setDetailTab('tindak_lanjut')
                          }}
                        />
                        <FinancialBlock
                          label="Nilai kontrak"
                          hint="Harga final yang disepakati bersama pemenang lelang"
                          field={activeDetail.anggaran.nilai_kontrak}
                          onRequestPpid={() => {
                            setPpidRequestedDoc('Salinan Dokumen Kontrak')
                            setFollowUpSection('ppid')
                            setDetailTab('tindak_lanjut')
                          }}
                        />
                        <FinancialBlock
                          label="Realisasi pembayaran"
                          hint="Uang yang sudah benar-benar dibayarkan sesuai progres termin"
                          field={activeDetail.anggaran.realisasi_pembayaran}
                          onRequestPpid={() => {
                            setPpidRequestedDoc('Laporan Realisasi Pembayaran / SP2D')
                            setFollowUpSection('ppid')
                            setDetailTab('tindak_lanjut')
                          }}
                        />
                      </div>

                      <BudgetComparisonBars
                        detail={activeDetail}
                        onRequestPpid={() => {
                          setPpidRequestedDoc('Salinan Dokumen Kontrak dan HPS')
                          setFollowUpSection('ppid')
                          setDetailTab('tindak_lanjut')
                        }}
                      />

                      {/* Rincian Penggunaan Biaya & Asal Dana langsung tampil di Ringkasan */}
                      <div className="detail-section">
                        <div className="section-head-stack">
                          <div className="section-head-inline">
                            <h3>Rincian Penggunaan Biaya &amp; Asal Dana</h3>
                            {activeRabItems.length > 0 && (
                              <button type="button" className="secondary-button detail-action-compact" onClick={() => setDetailTab('rab')}>
                                Bandingkan SHBJ ({activeRabItems.length}) <ArrowUpRight size={14} />
                              </button>
                            )}
                          </div>
                          <p className="method-note top-tight">
                            Asal dana: <strong>{activeDetail.sumber_dana ? `${activeDetail.sumber_dana.nama} (${activeDetail.sumber_dana.kode.replaceAll('_', ' ')})` : 'Belum tersedia'}</strong>
                            {activeDetail.kegiatan?.program ? ` · ${activeDetail.kegiatan.program.nama}` : ''}
                          </p>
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
                                <div className="funding-banner-top">
                                  <span className="funding-banner-label">Total {activeRabItems.length} pos penggunaan biaya</span>
                                  <strong className="funding-banner-total num">{formatRupiah(totalRabSum) ?? '—'}</strong>
                                </div>
                                <span className={`funding-banner-note provenance ${isSystemEstimate ? 'sistem' : 'resmi'}`}>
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
                                        <div className="cost-row-main">
                                          <strong>{item.uraian}</strong>
                                          <span>
                                            {Number(item.volume).toLocaleString('id-ID')} {item.satuan} × {formatRupiah(item.harga_satuan) ?? '—'} / {item.satuan}
                                          </span>
                                        </div>
                                        <div className="cost-row-right">
                                          <strong className="num">{formatRupiah(item.jumlah) ?? '—'}</strong>
                                          <span className="cost-share-pct num-inline">{sharePct.toFixed(1)}% dari total</span>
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
                            <dd>
                              {activeDetail.lokasi_text ?? activeDetail.wilayah?.nama ?? '—'}
                              {selectedPaketCoords && (
                                <>
                                  {' · '}
                                  <a
                                    className="inline-doc-link"
                                    href={buildStreetViewUrl(selectedPaketCoords.lat, selectedPaketCoords.lng)}
                                    target="_blank"
                                    rel="noreferrer"
                                  >
                                    Street View <ExternalLink size={12} />
                                  </a>
                                </>
                              )}
                            </dd>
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
                    <>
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
                                    setFollowUpSection('ppid')
                                    setDetailTab('tindak_lanjut')
                                  }}
                                >
                                  Ajukan Surat PPID
                                </button>
                              )}
                            </div>
                          ))}
                        </div>
                      </div>

                      <div className="detail-section">
                        <h3>Peserta & Portofolio Penyedia</h3>
                        {(!activeDetail.peserta || activeDetail.peserta.length === 0) ? (
                          <div className="empty-state compact">
                            <strong>
                              {isNonTenderMetode(activeDetail.metode)
                                ? 'Paket diproses tanpa lelang terbuka'
                                : 'Daftar peserta dan kontrak belum dipublikasikan oleh instansi'}
                            </strong>
                            <span>
                              {isNonTenderMetode(activeDetail.metode)
                                ? 'Pengadaan Non-Tender / Swakelola tidak melalui daftar peserta lelang terbuka. Informasi penyedia dan kontrak dapat dimohonkan via PPID.'
                                : 'Portal resmi belum menampilkan rincian peserta lelang dan nilai kontrak paket ini. Anda dapat meminta salinan penetapan pemenang dan kontrak via PPID.'}
                            </span>
                            <button
                              type="button"
                              className="ppid-badge ppid-action"
                              onClick={() => {
                                setPpidRequestedDoc('Dokumen Penetapan Penyedia & Salinan Kontrak')
                                setFollowUpSection('ppid')
                                setDetailTab('tindak_lanjut')
                              }}
                            >
                              Minta Dokumen via PPID
                            </button>
                          </div>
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

                      <div className="detail-section">
                        <PerubahanPanel paketPublicId={activeDetail.public_id} />
                      </div>
                    </>
                  )}

                  {detailTab === 'tindak_lanjut' && (
                    <div className="detail-section top-flush">
                      <div className="filter-segmented follow-up-switcher" role="tablist" aria-label="Pilih kanal tindak lanjut">
                        <button
                          type="button"
                          role="tab"
                          aria-selected={followUpSection === 'laporan'}
                          className={`seg-btn ${followUpSection === 'laporan' ? 'active' : ''}`}
                          onClick={() => setFollowUpSection('laporan')}
                        >
                          Laporan
                        </button>
                        <button
                          type="button"
                          role="tab"
                          aria-selected={followUpSection === 'ppid'}
                          className={`seg-btn ${followUpSection === 'ppid' ? 'active' : ''}`}
                          onClick={() => setFollowUpSection('ppid')}
                        >
                          Surat PPID
                        </button>
                        <button
                          type="button"
                          role="tab"
                          aria-selected={followUpSection === 'tanggapan'}
                          className={`seg-btn ${followUpSection === 'tanggapan' ? 'active' : ''}`}
                          onClick={() => setFollowUpSection('tanggapan')}
                        >
                          Respon OPD ({activeDetail.tanggapan_resmi?.length ?? 0})
                        </button>
                      </div>

                      {followUpSection === 'laporan' && (
                        <LaporanWargaPanel paketPublicId={activeDetail.public_id} />
                      )}

                      {followUpSection === 'ppid' && (
                        <PpidGeneratorPanel
                          key={`${activeDetail.public_id}-${ppidRequestedDoc ?? 'default'}`}
                          detail={activeDetail}
                          defaultDoc={ppidRequestedDoc}
                        />
                      )}

                      {followUpSection === 'tanggapan' && (
                        <TanggapanResmiPanel key={activeDetail.public_id} detail={activeDetail} />
                      )}
                    </div>
                  )}
                </>
              )}
            </section>
          ) : (
            /* ==================== TAMPILAN LIST AWAL PER WILAYAH (LIST-FIRST) ==================== */
            <>
              <div className="title-block">
                <div className="title-main">
                  <div className="title-head-row">
                    <div>
                      <span className="eyebrow">{regionLevelLabel.toUpperCase()}</span>
                      <h1>{regionLabel}</h1>
                    </div>
                    {!selectedIsland && (
                      <WatchSubscribeControl
                        key={`wilayah-${activeKode}`}
                        scopeType="wilayah"
                        targetCode={activeKode}
                        targetLabel={regionLabel}
                      />
                    )}
                  </div>
                  {totalTransferWilayah !== null && (
                    <p className="lede">
                      Ditambah dana transfer terpisah <strong className="num-inline">{formatCompactRupiah(totalTransferWilayah)}</strong> (dipisah agar tidak dihitung ganda).
                    </p>
                  )}
                </div>
              </div>

              {!guideDismissed && activeKode === '00' && !selectedIsland && (
                <div className="citizen-guide-card" role="region" aria-label="Panduan singkat untuk warga">
                  <div className="citizen-guide-head">
                    <strong>Cara Pakai dalam 3 Langkah</strong>
                    <button
                      type="button"
                      className="icon-close-btn"
                      aria-label="Tutup panduan singkat"
                      onClick={() => {
                        setGuideDismissed(true)
                        try {
                          window.localStorage.setItem('jejakdana_guide_dismissed_v1', '1')
                        } catch {
                          // Abaikan jika penyimpanan browser dibatasi.
                        }
                      }}
                    >
                      <X size={14} />
                    </button>
                  </div>
                  <ol className="citizen-guide-steps">
                    <li><b>1. Pilih Wilayah</b> di peta atau ketik nama daerah / desa di pencarian.</li>
                    <li><b>2. Cek RAB &amp; SHBJ</b> pada proyek untuk melihat rincian pos biaya dan pembanding harga daerah.</li>
                    <li><b>3. Kawal Bersama</b> lewat Laporan Warga atau buat Surat Permohonan PPID otomatis.</li>
                  </ol>
                </div>
              )}

              <div className="summary-grid" aria-live="polite">
                <Summary
                  label={selectedIsland ? `Pagu ${selectedIsland.name} TA ${filters.tahun}` : activeKode === '00' ? `Pagu APBN TA ${filters.tahun}` : `Pagu Anggaran TA ${filters.tahun}`}
                  value={loading ? '…' : formatCompactRupiah(
                    selectedIsland && activeIslandStats
                      ? (activeIslandStats.totalPagu > 0 ? activeIslandStats.totalPagu : null)
                      : (totalBelanjaWilayah ?? regionDetail?.ringkasan.total_pagu ?? null),
                  )}
                  sub={!loading && !selectedIsland && totalRealisasiWilayah !== null ? `Sudah terpakai: ${formatCompactRupiah(totalRealisasiWilayah)}` : null}
                  icon={<WalletCards size={17} />}
                />
                <Summary label="Proyek terdata" value={loading ? '…' : String(totalPackages ?? 0)} icon={<HardHat size={17} />} />
                <Summary label="Temuan prioritas" value={loading ? '…' : String(priority)} icon={<CircleAlert size={17} />} />
              </div>

              {!selectedIsland && activeKode === '00' && (
                <div className="demo-showcase" aria-label="Sorotan kasus data lengkap">
                  <span className="demo-label">Sorotan wilayah dengan RAB, temuan &amp; data desa lengkap:</span>
                  <div className="demo-pills">
                    <button
                      type="button"
                      className="demo-pill"
                      onClick={() => selectRegion('3578', 'Kota Surabaya', true, true)}
                    >
                      Surabaya · RAB &amp; Temuan
                    </button>
                    <button
                      type="button"
                      className="demo-pill"
                      onClick={() => selectRegion('11', 'Aceh', true, true)}
                    >
                      Aceh · 34 DAS &amp; Gampong
                    </button>
                    <button
                      type="button"
                      className="demo-pill"
                      onClick={() => selectRegion('7371', 'Kota Makassar', true, true)}
                    >
                      Makassar · 153 Desa/Kel
                    </button>
                  </div>
                </div>
              )}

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

              {!selectedIsland && activeChildRegions.length > 0 && (
                <div className="region-strip" aria-label={`Daftar ${childRegionGroupLabel} di ${regionLabel}`}>
                  <div className="strip-head">
                    <span className="strip-label">
                      {childRegionGroupLabel} di {regionLabel} ({activeChildRegions.length} · klik untuk masuk)
                    </span>
                    {activeChildRegions.length > 6 && (
                      <button
                        type="button"
                        className="strip-toggle-btn"
                        onClick={() => setShowAllChildren((v) => !v)}
                      >
                        {showAllChildren ? 'Ringkas' : `Lihat semua (${activeChildRegions.length})`}
                      </button>
                    )}
                  </div>
                  <div className="region-chips">
                    {(showAllChildren ? activeChildRegions : activeChildRegions.slice(0, 6)).map((child) => {
                      const hasProjects = child.total_paket > 0
                      const hasPagu = Number(child.total_pagu || 0) > 0
                      return (
                        <button
                          key={child.kode_bps}
                          type="button"
                          className={`region-chip ${!hasProjects && !hasPagu ? 'muted-child' : ''}`}
                          onClick={() => selectRegion(child.kode_bps, child.nama, true, true)}
                        >
                          <strong>{child.nama}</strong>
                          <span className="num">
                            {hasProjects
                              ? `${child.total_paket.toLocaleString('id-ID')} proyek · ${formatCompactRupiah(child.total_pagu)}`
                              : hasPagu
                                ? `Pagu ${formatCompactRupiah(child.total_pagu)}`
                                : 'Lihat wilayah ini'}
                          </span>
                        </button>
                      )
                    })}
                  </div>
                </div>
              )}

              <div className="mode-tabs" role="tablist" aria-label="Kategori informasi wilayah">
                <button type="button" role="tab" aria-selected={tab === 'proyek'} className={`mode-tab ${tab === 'proyek' ? 'active' : ''}`} onClick={() => setTab('proyek')}>
                  <HardHat size={15} />
                  <span>Proyek</span>
                  <span className="mode-tab-count">{loading ? '…' : (totalPackages ?? 0)}</span>
                </button>
                <button type="button" role="tab" aria-selected={tab === 'anggaran'} className={`mode-tab ${tab === 'anggaran' ? 'active' : ''}`} onClick={() => setTab('anggaran')}>
                  <Layers size={15} />
                  <span>Anggaran</span>
                </button>
                {!loading && (penerimaMeta?.pagination.total ?? penerimaItems.length) > 0 && (
                  <button type="button" role="tab" aria-selected={tab === 'penerima'} className={`mode-tab ${tab === 'penerima' ? 'active' : ''}`} onClick={() => setTab('penerima')} title="Penyaluran Dana Desa & RT/RW">
                    <Users size={15} />
                    <span>Desa</span>
                    <span className="mode-tab-count">{penerimaMeta?.pagination.total ?? penerimaItems.length}</span>
                  </button>
                )}
                <button type="button" role="tab" aria-selected={tab === 'transparansi'} className={`mode-tab ${tab === 'transparansi' ? 'active' : ''}`} onClick={() => setTab('transparansi')} title="Unduh data terbuka & papan keterbukaan">
                  <ShieldCheck size={15} />
                  <span>Ekspor</span>
                </button>
              </div>

              {error && (
                <div className="empty-state">
                  <CircleAlert size={24} />
                  <strong>Data belum dapat dimuat</strong>
                  <span>{error}. Periksa koneksi API lalu muat ulang.</span>
                  <button type="button" className="secondary-button" onClick={() => setReloadNonce((n) => n + 1)}>
                    <RotateCcw size={14} /> Muat ulang data
                  </button>
                </div>
              )}

              {/* TAB 1: LIST PROYEK (DEFAULT) */}
              {!error && tab === 'proyek' && (() => {
                const hasSubtreeScope = isStrictEligible && !filters.nationalOnly
                const activeExtraFilterCount =
                  (hasSubtreeScope ? 1 : 0) +
                  (filters.activeOnly ? 1 : 0) +
                  (filters.hasRab ? 1 : 0) +
                  (filters.dana ? 1 : 0) +
                  (filters.jenis ? 1 : 0) +
                  (filters.metode ? 1 : 0) +
                  (filters.tingkatTemuan ? 1 : 0)

                const resetExtraFilters = () =>
                  setFilters((prev) => ({
                    ...prev,
                    nationalOnly: isStrictEligible ? true : prev.nationalOnly,
                    activeOnly: false,
                    hasRab: false,
                    dana: '',
                    jenis: '',
                    metode: '',
                    tingkatTemuan: '',
                  }))

                return (
                <section className="mode-section" aria-label={`Daftar proyek ${regionLabel}`}>
                  <div className="filter-toolbar">
                    <div className="filter-row">
                      <div className="filter-segmented" role="group" aria-label="Jenis pengadaan">
                        <button
                          type="button"
                          className={`seg-btn ${filters.kategoriPengadaan === '' ? 'active' : ''}`}
                          onClick={() => setFilters((prev) => ({ ...prev, kategoriPengadaan: '', metode: '' }))}
                        >
                          Semua
                        </button>
                        <button
                          type="button"
                          className={`seg-btn ${filters.kategoriPengadaan === 'tender' ? 'active' : ''}`}
                          onClick={() => setFilters((prev) => ({ ...prev, kategoriPengadaan: 'tender', metode: '' }))}
                        >
                          Tender
                        </button>
                        <button
                          type="button"
                          className={`seg-btn ${filters.kategoriPengadaan === 'non_tender' ? 'active' : ''}`}
                          onClick={() => setFilters((prev) => ({ ...prev, kategoriPengadaan: 'non_tender', metode: '' }))}
                        >
                          Non-Tender
                        </button>
                      </div>
                      <div className="filter-actions">
                        <div className="sort-control" ref={sortControlRef}>
                          <button
                            type="button"
                            className={`sort-trigger ${sortOpen ? 'open' : ''}`}
                            aria-haspopup="listbox"
                            aria-expanded={sortOpen}
                            aria-label="Urutkan proyek"
                            onClick={() => setSortOpen((open) => !open)}
                          >
                            <span>{sortLabels[filters.sort]}</span>
                            <ChevronDown size={14} className="sort-chevron" />
                          </button>
                          {sortOpen && (
                            <div className="sort-menu" role="listbox" aria-label="Pilihan urutan proyek">
                              {(Object.keys(sortLabels) as PaketSortOption[]).map((option) => {
                                const selected = filters.sort === option
                                return (
                                  <button
                                    key={option}
                                    type="button"
                                    role="option"
                                    aria-selected={selected}
                                    className={`sort-menu-item ${selected ? 'active' : ''}`}
                                    onClick={() => {
                                      setFilters((prev) => ({ ...prev, sort: option }))
                                      setSortOpen(false)
                                    }}
                                  >
                                    <span>{sortLabels[option]}</span>
                                    {selected && <Check size={14} />}
                                  </button>
                                )
                              })}
                            </div>
                          )}
                        </div>
                        <button
                          type="button"
                          className={`filter-trigger-btn ${filterOpen || activeExtraFilterCount > 0 ? 'active' : ''}`}
                          onClick={() => setFilterOpen((open) => !open)}
                          aria-label="Buka filter lanjutan"
                          aria-expanded={filterOpen}
                        >
                          <SlidersHorizontal size={14} />
                          <span>Filter</span>
                          {activeExtraFilterCount > 0 && (
                            <span className="filter-count-badge">{activeExtraFilterCount}</span>
                          )}
                        </button>
                      </div>
                    </div>

                    {activeExtraFilterCount > 0 && (
                      <div className="active-filters-bar" aria-label="Filter aktif">
                        {hasSubtreeScope && (
                          <button
                            type="button"
                            className="active-filter-chip"
                            onClick={() => setFilters((prev) => ({ ...prev, nationalOnly: true }))}
                            title="Klik untuk kembali ke level wilayah ini saja"
                          >
                            <span>Termasuk sub-wilayah</span>
                            <X size={12} />
                          </button>
                        )}
                        {filters.activeOnly && (
                          <button
                            type="button"
                            className="active-filter-chip"
                            onClick={() => setFilters((prev) => ({ ...prev, activeOnly: false }))}
                          >
                            <span>Aktif (&gt; Rp 0)</span>
                            <X size={12} />
                          </button>
                        )}
                        {filters.hasRab && (
                          <button
                            type="button"
                            className="active-filter-chip"
                            onClick={() => setFilters((prev) => ({ ...prev, hasRab: false }))}
                          >
                            <span>Punya RAB</span>
                            <X size={12} />
                          </button>
                        )}
                        {filters.tingkatTemuan && (
                          <button
                            type="button"
                            className="active-filter-chip"
                            onClick={() => setFilters((prev) => ({ ...prev, tingkatTemuan: '' }))}
                          >
                            <span>Temuan: {filters.tingkatTemuan}</span>
                            <X size={12} />
                          </button>
                        )}
                        {filters.dana && (
                          <button
                            type="button"
                            className="active-filter-chip"
                            onClick={() => setFilters((prev) => ({ ...prev, dana: '' }))}
                          >
                            <span>Dana: {filters.dana.replaceAll('_', ' ')}</span>
                            <X size={12} />
                          </button>
                        )}
                        {filters.jenis && (
                          <button
                            type="button"
                            className="active-filter-chip"
                            onClick={() => setFilters((prev) => ({ ...prev, jenis: '' }))}
                          >
                            <span>Jenis: {filters.jenis.replaceAll('_', ' ')}</span>
                            <X size={12} />
                          </button>
                        )}
                        {filters.metode && (
                          <button
                            type="button"
                            className="active-filter-chip"
                            onClick={() => setFilters((prev) => ({ ...prev, metode: '' }))}
                          >
                            <span>Metode: {filters.metode.replaceAll('_', ' ')}</span>
                            <X size={12} />
                          </button>
                        )}
                        <button type="button" className="active-filter-reset" onClick={resetExtraFilters}>
                          Reset
                        </button>
                      </div>
                    )}
                  </div>

                  {filterOpen && (
                    <div className="filter-popover" role="region" aria-label="Pengaturan filter proyek">
                      <div className="filter-group">
                        <span className="filter-group-label">Filter cepat</span>
                        <div className="filter-quick-grid">
                          <button
                            type="button"
                            className={`scope-chip ${filters.hasRab ? 'active' : ''}`}
                            onClick={() => setFilters((prev) => ({ ...prev, hasRab: !prev.hasRab }))}
                            aria-pressed={filters.hasRab}
                          >
                            {filters.hasRab && <Check size={13} />}
                            <span>Punya RAB</span>
                          </button>
                          <button
                            type="button"
                            className={`scope-chip ${filters.tingkatTemuan === 'prioritas' ? 'active' : ''}`}
                            onClick={() => setFilters((prev) => ({
                              ...prev,
                              tingkatTemuan: prev.tingkatTemuan === 'prioritas' ? '' : 'prioritas',
                            }))}
                            aria-pressed={filters.tingkatTemuan === 'prioritas'}
                          >
                            {filters.tingkatTemuan === 'prioritas' && <Check size={13} />}
                            <span>Temuan prioritas</span>
                          </button>
                          <button
                            type="button"
                            className={`scope-chip ${filters.activeOnly ? 'active' : ''}`}
                            onClick={() => setFilters((prev) => ({ ...prev, activeOnly: !prev.activeOnly }))}
                            aria-pressed={filters.activeOnly}
                          >
                            {filters.activeOnly && <Check size={13} />}
                            <span>Aktif (&gt; Rp 0)</span>
                          </button>
                          {isStrictEligible && (
                            <button
                              type="button"
                              className={`scope-chip ${!filters.nationalOnly ? 'active' : ''}`}
                              onClick={() => setFilters((prev) => ({ ...prev, nationalOnly: !prev.nationalOnly }))}
                              aria-pressed={!filters.nationalOnly}
                            >
                              {!filters.nationalOnly && <Check size={13} />}
                              <span>Sertakan sub-wilayah</span>
                            </button>
                          )}
                        </div>
                      </div>

                      <div className="filter-group">
                        <span className="filter-group-label">Kriteria pengadaan</span>
                        <div className="filter-select-grid">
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
                            Jenis belanja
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
                      </div>

                      <div className="filter-popover-footer">
                        <button
                          type="button"
                          className="active-filter-reset"
                          disabled={activeExtraFilterCount === 0}
                          onClick={resetExtraFilters}
                        >
                          Reset semua filter
                        </button>
                        <button
                          type="button"
                          className="secondary-button detail-action-compact"
                          onClick={() => setFilterOpen(false)}
                        >
                          Selesai
                        </button>
                      </div>
                    </div>
                  )}

                  {loading && <div className="empty-state"><strong>Memuat daftar proyek…</strong><span>Mengambil data dari API.</span></div>}
                  {!loading && packages.length === 0 && (
                    <div className="empty-state">
                      <FileText size={24} />
                      <strong>Belum ada proyek {isStrictEligible && filters.nationalOnly ? `tingkat ${regionLevelLabel}` : 'pengadaan'} di {regionLabel}</strong>
                      <span>
                        {activeKode.length === 4 && filters.nationalOnly && (activeRegionDetail?.ringkasan.total_paket ?? 0) > 0
                          ? `Tersedia ${(activeRegionDetail?.ringkasan.total_paket ?? 0).toLocaleString('id-ID')} proyek di tingkat Kecamatan & Desa di bawah ${regionLabel}.`
                          : 'Data proyek resmi untuk wilayah dan filter ini belum tersedia (tidak diganti dengan Rp 0).'}
                      </span>
                      {activeKode.length === 4 && filters.nationalOnly && (activeRegionDetail?.ringkasan.total_paket ?? 0) > 0 && (
                        <button
                          type="button"
                          className="secondary-button"
                          onClick={() => setFilters((prev) => ({ ...prev, nationalOnly: false }))}
                        >
                          Tampilkan proyek Kecamatan & Desa
                        </button>
                      )}
                    </div>
                  )}

                  {!loading && packages.length > 0 && (
                    <>
                      <div className="project-list">
                        {packages.map((paket) => (
                          <PackageRow
                            key={paket.public_id}
                            paket={paket}
                            onSelect={() => openProjectDetail(paket.public_id)}
                          />
                        ))}
                      </div>
                      {paketPage < paketLastPage && (
                        <div className="load-more-wrap">
                          <button
                            type="button"
                            className="secondary-button load-more-btn"
                            onClick={loadMorePackages}
                            disabled={loadingMorePaket}
                          >
                            {loadingMorePaket
                              ? 'Memuat proyek berikutnya…'
                              : `Muat lebih banyak (${packages.length} dari ${totalPackages ?? packages.length})`}
                          </button>
                        </div>
                      )}
                    </>
                  )}
                </section>
                )
              })()}

              {/* TAB 2: ANGGARAN TERPADU (PROGRAM APBN/APBD, BELANJA OPERASIONAL & 7 LAPIS) */}
              {!error && tab === 'anggaran' && (
                <section className="mode-section" aria-label={`Anggaran dan belanja ${selectedIsland ? 'Indonesia (Nasional)' : regionLabel}`}>
                  {selectedIsland && (
                    <div className="coverage-notice">
                      <Layers size={16} />
                      <div>
                        <strong>Ringkasan APBN & 7 Lapis Nasional</strong>
                        <span>Menampilkan data anggaran nasional (Indonesia). Pilih salah satu provinsi di atas untuk melihat APBD & rincian belanjanya.</span>
                      </div>
                    </div>
                  )}

                  {loading ? (
                    <div className="empty-state"><strong>Memuat data anggaran…</strong><span>Mengambil rincian APBN/APBD dan 7 lapis dari API.</span></div>
                  ) : (
                    <>
                      {lapisDana && (
                        <>
                          <div className="transfer-split">
                            <div className="split-card">
                              <span className="split-label">Total Pagu Belanja Langsung</span>
                              <strong className="num">{formatCompactRupiah(totalBelanjaWilayah)}</strong>
                            </div>
                            <div className="split-card transfer">
                              <span className="split-label">Dana Transfer Pusat (Dipisah)</span>
                              <strong className="num">{formatCompactRupiah(totalTransferWilayah)}</strong>
                            </div>
                          </div>

                          <div className="panel-card">
                            <div className="card-head">
                              <strong>Program & Alokasi Resmi ({lapisDana.alokasi_program.length})</strong>
                              <span className="card-sub">{lapisDana.catatan_anti_double_count}</span>
                            </div>
                            {lapisDana.alokasi_program.length === 0 ? (
                              <div className="empty-state compact"><strong>Belum ada daftar program tercatat di level ini.</strong></div>
                            ) : (
                              <div className="program-list">
                                {lapisDana.alokasi_program.map((prog) => (
                                  <div key={prog.kode} className="program-row">
                                    <div>
                                      <strong>{prog.nama}</strong>
                                      <span>
                                        {prog.instansi_nama} · {prog.sumber_dana.kode}
                                        {prog.is_transfer ? ' · Transfer terpisah' : ''}
                                        {prog.wilayah_nama ? ` · ${prog.wilayah_nama}` : ''}
                                      </span>
                                      <span className={`provenance ${prog.provenance.label}`}>{provenanceLabels[prog.provenance.label]}</span>
                                    </div>
                                    <div className="program-money">
                                      <strong className="num">{formatCompactRupiah(prog.pagu)}</strong>
                                      <span>Realisasi: {formatCompactRupiah(prog.realisasi)}</span>
                                    </div>
                                  </div>
                                ))}
                              </div>
                            )}
                          </div>

                          <div className="panel-card">
                            <div className="card-head">
                              <strong>Rincian 7 Lapis Tata Kelola</strong>
                              <span className="card-sub">Pemisahan APBN Pusat, Transfer, APBD Provinsi, Kab/Kota, Kecamatan, Desa, dan RT/RW.</span>
                            </div>
                            <div className="layers-list">
                              {lapisDana.tujuh_lapis.map((layer) => (
                                <div key={layer.lapis} className={`layer-row ${layer.has_data ? '' : 'no-data'}`}>
                                  <span className="layer-badge">Lapis {layer.lapis}</span>
                                  <div className="layer-info">
                                    <strong>{layer.nama}</strong>
                                    <span>
                                      {layer.keterangan} · {layer.jumlah_entri.toLocaleString('id-ID')} entri
                                      {layer.is_transfer ? ' · Anti double-count' : ''}
                                    </span>
                                  </div>
                                  <div className="layer-amount">
                                    <strong className={`num ${layer.total_pagu ? '' : 'missing'}`}>
                                      {layer.total_pagu ? formatCompactRupiah(layer.total_pagu) : '—'}
                                    </strong>
                                    <span>Realisasi: {formatCompactRupiah(layer.total_realisasi)}</span>
                                  </div>
                                </div>
                              ))}
                            </div>
                          </div>
                        </>
                      )}

                      {anggaranItems.length > 0 && (
                        <div className="panel-card">
                          <div className="card-head">
                            <strong>Belanja Operasional & Layanan ({anggaranMeta?.ringkasan.total_kegiatan ?? anggaranItems.length})</strong>
                            <span className="card-sub">
                              Gaji ASN, layanan publik, dan operasional rutin · Pagu {formatCompactRupiah(anggaranMeta?.ringkasan.total_pagu ?? null)} · Realisasi {formatCompactRupiah(anggaranMeta?.ringkasan.total_realisasi ?? null)}
                            </span>
                          </div>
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
                          {anggaranPage < (anggaranMeta?.pagination.last_page ?? 1) && (
                            <div className="load-more-wrap">
                              <button
                                type="button"
                                className="secondary-button load-more-btn"
                                onClick={loadMoreAnggaran}
                                disabled={loadingMoreAnggaran}
                              >
                                {loadingMoreAnggaran
                                  ? 'Memuat belanja berikutnya…'
                                  : `Muat lebih banyak (${anggaranItems.length} dari ${anggaranMeta?.pagination.total ?? anggaranItems.length})`}
                              </button>
                            </div>
                          )}
                        </div>
                      )}

                      {!lapisDana && anggaranItems.length === 0 && (
                        <div className="empty-state compact"><strong>Data anggaran dan belanja belum tersedia untuk {regionLabel}.</strong></div>
                      )}
                    </>
                  )}
                </section>
              )}

              {/* TAB 3: LIST DESA & RT/RW (PENERIMA MANFAAT) */}
              {!error && tab === 'penerima' && (
                <section className="mode-section" aria-label={`Daftar penyaluran Desa dan RT RW ${regionLabel}`}>
                  {loading ? (
                    <div className="empty-state"><strong>Memuat data penerima…</strong><span>Mengambil penyaluran desa &amp; warga dari API.</span></div>
                  ) : (
                    <>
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
                        <>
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
                          {penerimaPage < (penerimaMeta?.pagination.last_page ?? 1) && (
                            <div className="load-more-wrap">
                              <button
                                type="button"
                                className="secondary-button load-more-btn"
                                onClick={loadMorePenerima}
                                disabled={loadingMorePenerima}
                              >
                                {loadingMorePenerima
                                  ? 'Memuat data desa berikutnya…'
                                  : `Muat lebih banyak (${penerimaItems.length} dari ${penerimaMeta?.pagination.total ?? penerimaItems.length})`}
                              </button>
                            </div>
                          )}
                        </>
                      )}
                    </>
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

function BudgetComparisonBars({
  detail,
  onRequestPpid,
}: {
  detail: PaketDetail
  onRequestPpid?: () => void
}) {
  const pagu = Number(detail.anggaran.pagu.nilai ?? 0)
  const rows = [
    { label: 'Pagu', val: detail.anggaran.pagu.nilai, accent: false },
    { label: 'HPS', val: detail.anggaran.hps.nilai, accent: false },
    { label: 'Kontrak', val: detail.anggaran.nilai_kontrak.nilai, accent: false },
    { label: 'Dibayar', val: detail.anggaran.realisasi_pembayaran.nilai, accent: true },
  ]
  if (pagu <= 0) return null
  const missingContractData = detail.anggaran.hps.nilai === null && detail.anggaran.nilai_kontrak.nilai === null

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
      {missingContractData && (
        <div className="budget-bars-note">
          <span>Data HPS &amp; kontrak belum dipublikasikan oleh instansi.</span>
          {onRequestPpid && (
            <button type="button" className="ppid-cue ppid-cue-btn" onClick={onRequestPpid}>
              Minta Dokumen via PPID →
            </button>
          )}
        </div>
      )}
    </div>
  )
}

function Summary({ label, value, sub, icon }: { label: string; value: string; sub?: string | null; icon: ReactNode }) {
  return (
    <div className="summary-card">
      <div className="summary-head">
        <div className="summary-icon">{icon}</div>
        <span>{label}</span>
      </div>
      <strong className="summary-val">{value}</strong>
      {sub && <small className="summary-sub">{sub}</small>}
    </div>
  )
}

function FinancialBlock({
  label,
  hint,
  field,
  onRequestPpid,
}: {
  label: string
  hint: string
  field: FinancialField
  onRequestPpid?: () => void
}) {
  const formatted = formatRupiah(field.nilai)
  const provLabel: ProvenanceLabel = formatted ? field.provenance.label : 'belum_tersedia'
  return (
    <div className="financial">
      <span className="financial-label">{label}</span>
      <strong className={`num ${formatted ? '' : 'missing'}`}>{formatted ?? '—'}</strong>
      <span className="financial-hint">{hint}</span>
      <span className={`provenance ${provLabel}`}>{provenanceLabels[provLabel]}</span>
      {field.can_request_ppid && (
        onRequestPpid ? (
          <button type="button" className="ppid-cue ppid-cue-btn" onClick={onRequestPpid}>
            Ajukan via PPID →
          </button>
        ) : (
          <span className="ppid-cue">Dapat diminta via PPID</span>
        )
      )}
    </div>
  )
}

function PackageRow({ paket, onSelect }: { paket: Package; onSelect: () => void }) {
  const findings = paket.temuan_summary
  const isZeroPagu = paket.pagu === null || Number(paket.pagu) === 0
  const isBatal = paket.status === 'dibatalkan' || paket.status === 'gagal'
  const paguFormatted = isZeroPagu ? (isBatal ? 'Batal' : 'Rp 0') : formatCompactRupiah(paket.pagu)
  const paguProv: ProvenanceLabel = !isZeroPagu ? paket.provenance.label : 'belum_tersedia'
  const level = resolvePaketLevel(paket)
  const nonTender = isNonTenderMetode(paket.metode)
  const metodeLabel = nonTender
    ? `Non-Tender · ${paket.metode.replaceAll('_', ' ')}`
    : (paket.metode === 'tender' ? 'Tender' : `Tender · ${paket.metode.replaceAll('_', ' ')}`)

  return (
    <button type="button" className="project-row" onClick={onSelect}>
      <ProjectThumbnail nama={paket.nama} jenis={paket.jenis} metode={paket.metode} />
      <span className="project-main">
        <strong className="project-title">{paket.nama}</strong>
        <span className="project-sub">
          <i className={`pin-dot inline level-${level}`} />
          <span>{paket.wilayah?.nama ?? 'Nasional'} · {paket.instansi?.nama ?? 'Instansi'}</span>
        </span>
        <span className="project-meta">
          <span className={`metode-chip ${nonTender ? 'non-tender' : 'tender'}`}>{metodeLabel}</span>
          {isBatal && <span className="status-chip batal">Batal</span>}
          {!isBatal && isZeroPagu && <span className="status-chip zero">Tanpa pagu</span>}
          <span>{paket.sumber_dana?.kode ?? '—'}</span>
          <span>{paket.kode_paket}</span>
        </span>
      </span>
      <span className="project-money">
        <strong className={`project-price ${isZeroPagu ? 'muted' : ''}`}>{paguFormatted}</strong>
        <span className={`provenance ${paguProv}`}>{isBatal ? 'Dibatalkan' : provenanceLabels[paguProv]}</span>
        {findings.prioritas_count > 0 && (
          <span className="severity prioritas">{findings.prioritas_count} prioritas</span>
        )}
      </span>
      <ArrowUpRight className="row-arrow" size={16} />
    </button>
  )
}

export default App
