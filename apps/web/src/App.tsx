import { lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import type { MapProject } from './InteractiveMap'
import { ArrowUpRight, Bell, ChevronDown, CircleAlert, FileText, Filter, Globe2, HardHat, Map, Search, SlidersHorizontal, WalletCards } from 'lucide-react'
import './App.css'
import { fetchJson, type Package, type Provenance, type Wilayah } from './api'

type ProvenanceKind = Provenance['label']

const InteractiveMap = lazy(() => import('./InteractiveMap'))
function MapPane({ enabled, projects, activeId, onSelect, year, totalPackages, withData }: { enabled: boolean; projects: MapProject[]; activeId: string | null; onSelect: (project: MapProject) => void; year: string; totalPackages: number | null; withData: number }) {
  const sectionRef = useRef<HTMLElement>(null)
  const [mountMap, setMountMap] = useState(false)

  useEffect(() => {
    if (mountMap) return
    const section = sectionRef.current
    if (!section) return
    // Peta di mobile disembunyikan CSS sampai pengguna menekan "Lihat peta".
    if (enabled || getComputedStyle(section).display !== 'none') {
      const start = () => setMountMap(true)
      if (typeof window.requestIdleCallback === 'function') {
        const handle = window.requestIdleCallback(start, { timeout: 1500 })
        return () => window.cancelIdleCallback(handle)
      }
      const timer = window.setTimeout(start, 300)
      return () => window.clearTimeout(timer)
    }
  }, [enabled, mountMap])

  return <section ref={sectionRef} className={`map-panel ${enabled ? 'map-visible' : ''}`} aria-label="Konteks wilayah proyek">
    {mountMap && <Suspense fallback={<div className="map-fallback" role="status"><strong>Memuat peta…</strong><span>Daftar paket tetap dapat dibuka tanpa peta.</span></div>}>
      <InteractiveMap projects={projects} activeId={activeId} onSelect={onSelect} />
    </Suspense>}
    <div className="map-overlay-header"><div className="brand-lockup"><span className="brand-mark"><HardHat size={17} /></span><span>JejakDana</span></div><div className="map-meta">Indonesia · {year}<br /><strong>{totalPackages ?? '—'} paket</strong></div></div>
    <div className="map-card"><span className="eyebrow">Cakupan aktif</span><strong>{withData} wilayah berisi data</strong><span className="muted-dark">Wilayah tanpa data ditampilkan sebagai belum tersedia</span></div>
    <div className="map-footer"><span><i className="legend-dot" /> wilayah</span><span><i className="legend-dot bright" /> ada data</span></div>
  </section>
}

const provenanceLabels: Record<ProvenanceKind, string> = {
  portal: '○ Portal',
  resmi: '✓ Resmi',
  sistem: 'Σ Sistem',
  belum_tersedia: '— Belum tersedia',
}

function formatRupiah(value: string | null): string | null {
  if (value === null || value.trim() === '') return null
  const numeric = Number(value)
  if (!Number.isFinite(numeric)) return null
  return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(numeric)
}

function App() {
  const [query, setQuery] = useState('')
  const [activeId, setActiveId] = useState<string | null>(null)
  const [showMap, setShowMap] = useState(false)
  const [year, setYear] = useState('2026')
  const [filterOpen, setFilterOpen] = useState(false)
  const [packages, setPackages] = useState<Package[]>([])
  const [wilayah, setWilayah] = useState<Wilayah[]>([])
  const [totalPackages, setTotalPackages] = useState<number | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    const controller = new AbortController()

    async function load() {
      setLoading(true)
      setError(null)
      try {
        const [paketResponse, wilayahResponse] = await Promise.all([
          fetchJson<Package[]>(`/api/v1/paket?tahun=${year}&per_page=50`, controller.signal),
          fetchJson<Wilayah[]>('/api/v1/wilayah', controller.signal),
        ])
        setPackages(paketResponse.data)
        setTotalPackages(paketResponse.meta?.pagination?.total ?? paketResponse.data.length)
        setWilayah(wilayahResponse.data)
      } catch (cause) {
        if (controller.signal.aborted) return
        setError(cause instanceof Error ? cause.message : 'Gagal memuat data')
      } finally {
        if (!controller.signal.aborted) setLoading(false)
      }
    }

    void load()
    return () => controller.abort()
  }, [year])

  const filteredPackages = useMemo(() => {
    const needle = query.trim().toLowerCase()
    if (!needle) return packages
    return packages.filter((paket) => `${paket.nama} ${paket.wilayah?.nama ?? ''} ${paket.instansi?.nama ?? ''}`.toLowerCase().includes(needle))
  }, [packages, query])

  const activePackage = filteredPackages.find((paket) => paket.public_id === activeId) ?? filteredPackages[0] ?? null

  const mapProjects = useMemo<MapProject[]>(() => {
    return filteredPackages.flatMap((paket) => {
      const centroid = paket.wilayah ? wilayah.find((region) => region.kode_bps === paket.wilayah?.kode_bps)?.centroid : undefined
      if (!centroid) return []
      return [{
        id: paket.public_id,
        name: paket.nama,
        location: paket.wilayah?.nama ?? 'Lokasi belum tersedia',
        budget: formatRupiah(paket.pagu),
        coordinates: centroid,
      }]
    })
  }, [filteredPackages, wilayah])

  const selectProject = useCallback((project: MapProject) => {
    setActiveId(project.id)
    requestAnimationFrame(() => document.querySelector('.detail-preview')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }))
  }, [])

  const withData = wilayah.filter((region) => region.has_data).length
  const priority = packages.reduce((sum, paket) => sum + paket.temuan_summary.prioritas, 0)

  return (
    <main className="app-shell">
      <a className="skip-link" href="#project-list">Lewati ke daftar proyek</a>
      <MapPane enabled={showMap} projects={mapProjects} activeId={activePackage?.public_id ?? null} onSelect={selectProject} year={year} totalPackages={totalPackages} withData={withData} />

      <section className="content-panel">
        <header className="topbar">
          <div className="breadcrumbs">Indonesia <span>›</span> Semua wilayah</div>
          <div className="top-actions"><button className="icon-button" aria-label="Notifikasi"><Bell size={18} /></button><button className="avatar" aria-label="Menu pengguna">JD</button></div>
        </header>
        <div className="search-row">
          <label className="search-box"><Search size={17} /><input value={query} onChange={(event) => setQuery(event.target.value)} placeholder="Cari paket, instansi, atau wilayah…" aria-label="Cari paket, instansi, atau wilayah" />{query && <button className="clear-button" onClick={() => setQuery('')} aria-label="Hapus pencarian">×</button>}</label>
          <button className="secondary-button map-toggle" onClick={() => setShowMap((visible) => !visible)}><Map size={16} /> {showMap ? 'Sembunyikan peta' : 'Lihat peta'}</button>
        </div>
        <div className="content-scroll">
          <div className="title-block"><div><span className="eyebrow">BERKAS PEMERIKSAAN PUBLIK</span><h1>Paket pengadaan</h1><p className="lede">Telusuri lokasi, nilai, dokumen, dan perubahan pengadaan yang dapat diperiksa.</p></div><button className="primary-button"><ArrowUpRight size={16} /> Bagikan tampilan</button></div>
          <div className="coverage-notice"><Globe2 size={18} /><div><strong>Ruang lingkup data</strong><span>Nilai yang belum tersedia tetap ditampilkan sebagai belum tersedia; tidak diganti dengan nol. Cakupan wilayah bukan bukti ketersediaan data paket.</span></div></div>
          <div className="summary-grid">
            <Summary label="Paket tersimpan" value={loading ? '…' : String(totalPackages ?? 0)} icon={<HardHat size={17} />} />
            <Summary label="Temuan prioritas" value={loading ? '…' : String(priority)} icon={<CircleAlert size={17} />} />
            <Summary label="Wilayah berisi data" value={loading ? '…' : `${withData}/${wilayah.length}`} icon={<WalletCards size={17} />} />
            <div className="openness-card"><div className="summary-head"><span>Status sumber data</span><strong>{error ? 'Gagal' : loading ? 'Memuat' : 'Terhubung'}</strong></div><div className="meter"><span style={{ width: error ? '0%' : loading ? '45%' : '100%' }} /></div><small>{error ? 'API tidak dapat dihubungi; angka tidak ditampilkan.' : 'Data berasal dari API JejakDana, bukan contoh statis.'}</small></div>
          </div>
          <div className="filter-row"><div className="filter-pills"><button className="filter-pill active">Tahun <b>{year}</b> <ChevronDown size={14} /></button><button className="filter-pill more-filter" onClick={() => setFilterOpen((open) => !open)}><SlidersHorizontal size={14} /> Ubah tahun</button></div><button className="filter-icon" onClick={() => setFilterOpen((open) => !open)} aria-label="Buka filter"><Filter size={17} /></button></div>
          {filterOpen && <div className="filter-popover"><label>Tahun<select value={year} onChange={(event) => setYear(event.target.value)}><option>2026</option><option>2025</option></select></label><span>Filter lain menyusul setelah kontrak API diperluas.</span></div>}
          <div className="section-heading" id="project-list"><div><h2>Daftar paket</h2><span className="result-count">{loading ? 'Memuat data…' : error ? 'Data tidak tersedia' : `${filteredPackages.length} dari ${totalPackages ?? 0} paket ditampilkan`}</span></div><button className="sort-button">Terbaru <ChevronDown size={14} /></button></div>
          {loading && <div className="empty-state"><strong>Memuat paket pengadaan…</strong><span>Mengambil data dari API.</span></div>}
          {error && <div className="empty-state"><CircleAlert size={24} /><strong>Data belum dapat dimuat</strong><span>{error}. Periksa koneksi API lalu muat ulang.</span></div>}
          {!loading && !error && filteredPackages.length === 0 && <div className="empty-state"><FileText size={24} /><strong>Belum ada paket pengadaan</strong><span>Sumber resmi belum mengisi data paket. Nilai tidak ditampilkan sebagai nol.</span></div>}
          <div className="project-list">{filteredPackages.map((paket) => <PackageRow key={paket.public_id} paket={paket} selected={activePackage?.public_id === paket.public_id} onSelect={() => setActiveId(paket.public_id)} />)}</div>
          {activePackage && <section className="detail-preview">
            <div className="detail-heading"><div><span className="eyebrow">PAKET TERPILIH</span><h2>{activePackage.nama}</h2><span className="code-label">{activePackage.kode_paket}</span></div><button className="secondary-button">Buka berkas <ArrowUpRight size={15} /></button></div>
            <div className="financial-grid">
              <Financial label="Pagu anggaran" value={formatRupiah(activePackage.pagu)} provenance={activePackage.pagu ? activePackage.provenance.label : 'belum_tersedia'} />
              <Financial label="HPS" value={formatRupiah(activePackage.hps)} provenance={activePackage.hps ? activePackage.provenance.label : 'belum_tersedia'} />
              <Financial label="Nilai kontrak" value={formatRupiah(activePackage.nilai_kontrak)} provenance={activePackage.nilai_kontrak ? activePackage.provenance.label : 'belum_tersedia'} />
              <Financial label="Realisasi pembayaran" value={null} provenance="belum_tersedia" action />
            </div>
            <div className="detail-actions"><button className="primary-button"><FileText size={16} /> Minta rincian anggaran</button><span className="method-note">Angka ditampilkan terpisah agar dapat ditelusuri ke sumber masing-masing.</span></div>
          </section>}
          <footer className="page-footer"><span>JejakDana · Data yang dapat diperiksa, tindakan yang dapat dilakukan.</span><a href="#project-list">Batasan data</a><a href="#project-list">Metodologi</a></footer>
        </div>
      </section>
    </main>
  )
}

function Summary({ label, value, icon }: { label: string; value: string; icon: ReactNode }) { return <div className="summary-card"><div className="summary-icon">{icon}</div><strong>{value}</strong><span>{label}</span></div> }

function Financial({ label, value, provenance, action = false }: { label: string; value: string | null; provenance: ProvenanceKind; action?: boolean }) {
  return <div className="financial"><span className="financial-label">{label}</span><strong className={value ? '' : 'missing'}>{value ?? '—'}</strong><span className={`provenance ${provenance}`}>{provenanceLabels[provenance]}</span>{action && <button className="request-link">Minta rincian</button>}</div>
}

function PackageRow({ paket, selected, onSelect }: { paket: Package; selected: boolean; onSelect: () => void }) {
  const findings = paket.temuan_summary
  return <button className={`project-row ${selected ? 'selected' : ''}`} onClick={onSelect}>
    <span className="project-type"><HardHat size={18} /></span>
    <span className="project-main"><strong>{paket.nama}</strong><span>{paket.wilayah?.nama ?? 'Wilayah belum tersedia'} · {paket.instansi?.nama ?? 'Instansi belum tersedia'}</span><small>{paket.kode_paket}</small></span>
    <span className="project-status"><span className="status-dot" />{paket.status}</span>
    <span className="project-money"><strong>{formatRupiah(paket.pagu) ?? '—'}</strong><span>Pagu · <span className={`provenance ${paket.pagu ? paket.provenance.label : 'belum_tersedia'}`}>{provenanceLabels[paket.pagu ? paket.provenance.label : 'belum_tersedia']}</span></span></span>
    <span className="project-finding">{findings.prioritas > 0 ? <><span className="severity prioritas">▎prioritas</span><span>{findings.prioritas} temuan prioritas</span></> : <span className="muted">Tidak ada temuan prioritas</span>}</span>
    <ArrowUpRight className="row-arrow" size={17} />
  </button>
}

export default App
