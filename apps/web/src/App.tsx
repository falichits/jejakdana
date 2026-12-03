import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import * as maplibregl from 'maplibre-gl'
import type { Map as MapLibreMap, Marker } from 'maplibre-gl'
import 'maplibre-gl/dist/maplibre-gl.css'
import { ArrowUpRight, Bell, ChevronDown, CircleAlert, FileText, Filter, Globe2, HardHat, Map, Search, SlidersHorizontal, WalletCards } from 'lucide-react'
import './App.css'

type ProvenanceKind = 'portal' | 'resmi' | 'sistem' | 'belum_tersedia'

type Project = {
  id: string
  code: string
  name: string
  location: string
  agency: string
  status: string
  budget: string
  contract: string | null
  finding: string | null
  level: 'prioritas' | 'perhatian' | 'info' | null
  provenance: ProvenanceKind
  coordinates: [number, number]
}

maplibregl.setWorkerUrl(new URL('maplibre-gl/dist/maplibre-gl-worker.mjs', import.meta.url).href)

const mapStyle: maplibregl.StyleSpecification = {
  version: 8,
  sources: {
    osm: {
      type: 'raster',
      tiles: ['https://tile.openstreetmap.org/{z}/{x}/{y}.png'],
      tileSize: 256,
      attribution: '© OpenStreetMap contributors',
    },
  },
  layers: [{ id: 'osm', type: 'raster', source: 'osm' }],
}

const indonesiaCenter: [number, number] = [117.0, -2.2]
const indonesiaZoom = 4.4

function InteractiveMap({ projects, activeProject, onSelect }: { projects: Project[]; activeProject: Project; onSelect: (project: Project) => void }) {
  const containerRef = useRef<HTMLDivElement>(null)
  const mapRef = useRef<MapLibreMap | null>(null)
  const markersRef = useRef<Marker[]>([])
  const popupRef = useRef<maplibregl.Popup | null>(null)
  const [mapUnavailable, setMapUnavailable] = useState(false)
  const [mapAttempt, setMapAttempt] = useState(0)
  const initialViewRef = useRef(true)

  const showProjectPopup = (project: Project) => {
    const map = mapRef.current
    if (!map) return
    popupRef.current?.remove()
    popupRef.current = new maplibregl.Popup({ closeButton: false, closeOnClick: false, offset: 16, className: 'project-popup' })
      .setLngLat(project.coordinates)
      .setHTML(`<strong>${project.name}</strong><span>${project.location} · ${project.budget}</span>`)
      .addTo(map)
  }

  useEffect(() => () => { popupRef.current?.remove() }, [])

  useEffect(() => {
    if (!containerRef.current || mapRef.current) return
    const map = new maplibregl.Map({ container: containerRef.current, style: mapStyle, center: indonesiaCenter, zoom: indonesiaZoom, attributionControl: false })
    map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'bottom-right')
    map.addControl(new maplibregl.AttributionControl({ compact: true }), 'bottom-left')
    map.on('load', () => { setMapUnavailable(false); map.resize() })
    map.on('error', (event) => {
      if (event.error?.message?.toLowerCase().includes('tile') || event.error?.message?.toLowerCase().includes('fetch')) setMapUnavailable(true)
    })
    mapRef.current = map
    return () => { map.remove(); mapRef.current = null }
  }, [mapAttempt])

  useEffect(() => {
    const map = mapRef.current
    if (!map) return
    markersRef.current.forEach((marker) => marker.remove())
    markersRef.current = projects.map((project) => {
      const element = document.createElement('button')
      element.className = `live-marker ${project.id === activeProject.id ? 'active' : ''}`
      element.type = 'button'
      element.ariaLabel = `Pilih ${project.name}`
      element.title = project.name
      element.addEventListener('click', () => {
        onSelect(project)
        showProjectPopup(project)
      })
      element.addEventListener('pointerdown', (event) => event.stopPropagation())
      return new maplibregl.Marker({ element }).setLngLat(project.coordinates).addTo(map)
    })
    if (initialViewRef.current) {
      initialViewRef.current = false
    } else {
      map.flyTo({ center: activeProject.coordinates, zoom: 12.2, duration: 500 })
    }
  }, [projects, activeProject, onSelect])

  return <div className="map-stage"><div ref={containerRef} className="interactive-map" aria-label="Peta interaktif proyek Surabaya" />{mapUnavailable && <div className="map-fallback" role="status"><strong>Peta dasar sedang tidak tersedia</strong><span>Data proyek tetap bisa dibuka dari daftar di sebelah kanan.</span><button type="button" onClick={() => { setMapUnavailable(false); setMapAttempt((attempt) => attempt + 1) }}>Coba lagi</button></div>}</div>
}

const projects: Project[] = [
  { id: 'demo-001', code: 'LPSE-SBY-2026-001', name: 'Rehabilitasi Jalan Rungkut Asri', location: 'Rungkut, Surabaya', agency: 'Dinas PU Bina Marga', status: 'Berjalan', budget: 'Rp 4,90 M', contract: 'Rp 4,72 M', finding: 'Tenggat terlampaui 18 hari', level: 'prioritas', provenance: 'portal', coordinates: [112.7681, -7.3216] },
  { id: 'demo-002', code: 'LPSE-SBY-2026-014', name: 'Pembangunan Saluran Drainase Wonokromo', location: 'Wonokromo, Surabaya', agency: 'Dinas Sumber Daya Air', status: 'Selesai', budget: 'Rp 2,35 M', contract: 'Rp 2,18 M', finding: 'Dokumen RAB belum tersedia', level: 'perhatian', provenance: 'resmi', coordinates: [112.7135, -7.3004] },
  { id: 'demo-003', code: 'LPSE-SBY-2026-027', name: 'Pengadaan Lampu Penerangan Jalan', location: 'Sukolilo, Surabaya', agency: 'Dinas Perhubungan', status: 'Aktif', budget: 'Rp 1,20 M', contract: null, finding: null, level: null, provenance: 'portal', coordinates: [112.7847, -7.2766] },
  { id: 'demo-004', code: 'LPSE-SBY-2026-031', name: 'Perbaikan Gedung Sekolah Dasar', location: 'Tegalsari, Surabaya', agency: 'Dinas Pendidikan', status: 'Berjalan', budget: 'Rp 860 Jt', contract: 'Rp 820 Jt', finding: 'Nilai kontrak 95,3% dari pagu', level: 'info', provenance: 'sistem', coordinates: [112.7392, -7.2679] },
]

const projectCount = projects.length
const priorityCount = projects.filter((project) => project.level === 'prioritas').length
const demoBudget = 'Rp 9,31 M'

const provenanceLabels: Record<ProvenanceKind, string> = {
  portal: '○ Portal',
  resmi: '✓ Resmi',
  sistem: 'Σ Sistem',
  belum_tersedia: '— Belum tersedia',
}

function App() {
  const [query, setQuery] = useState('')
  const [activeProject, setActiveProject] = useState(projects[0])
  const [showMap, setShowMap] = useState(false)
  const [year, setYear] = useState('2026')
  const [filterOpen, setFilterOpen] = useState(false)

  const filteredProjects = useMemo(() => {
    const needle = query.trim().toLowerCase()
    if (!needle) return projects
    return projects.filter((project) => `${project.name} ${project.location} ${project.agency}`.toLowerCase().includes(needle))
  }, [query])

  const selectProject = (project: Project) => {
    setActiveProject(project)
    requestAnimationFrame(() => document.querySelector('.detail-preview')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }))
  }

  return (
    <main className="app-shell">
      <a className="skip-link" href="#project-list">Lewati ke daftar proyek</a>
      <section className={`map-panel ${showMap ? 'map-visible' : ''}`} aria-label="Konteks wilayah proyek">
        <InteractiveMap projects={filteredProjects} activeProject={activeProject} onSelect={selectProject} />
        <div className="map-overlay-header">
          <div className="brand-lockup"><span className="brand-mark"><HardHat size={17} /></span><span>JejakDana</span></div>
          <div className="map-meta">Surabaya · {year}<br /><strong>{projectCount} proyek</strong> · {demoBudget}</div>
        </div>
        <div className="map-card">
          <span className="eyebrow">Wilayah aktif</span>
          <strong>{projectCount} proyek · {priorityCount} prioritas</strong>
          <span className="muted-dark">Klik marker untuk membuka berkas proyek</span>
        </div>
        <div className="map-footer"><span><i className="legend-dot" /> kecil</span><span><i className="legend-dot bright" /> prioritas</span></div>
      </section>

      <section className="content-panel">
        <header className="topbar">
          <div className="breadcrumbs">Indonesia <span>›</span> Jawa Timur <span>›</span> Surabaya</div>
          <div className="top-actions"><button className="icon-button" aria-label="Notifikasi"><Bell size={18} /></button><button className="avatar" aria-label="Menu pengguna">JD</button></div>
        </header>
        <div className="search-row">
          <label className="search-box"><Search size={17} /><input value={query} onChange={(event) => setQuery(event.target.value)} placeholder="Cari proyek, penyedia, atau lokasi…" aria-label="Cari proyek, penyedia, atau lokasi" />{query && <button className="clear-button" onClick={() => setQuery('')} aria-label="Hapus pencarian">×</button>}</label>
          <button className="secondary-button map-toggle" onClick={() => setShowMap((visible) => !visible)}><Map size={16} /> {showMap ? 'Sembunyikan peta' : 'Lihat peta'}</button>
        </div>
        <div className="content-scroll">
          <div className="title-block"><div><span className="eyebrow">BERKAS PEMERIKSAAN PUBLIK</span><h1>Proyek di Surabaya</h1><p className="lede">Telusuri lokasi, nilai, dokumen, dan perubahan pengadaan yang dapat diperiksa.</p></div><button className="primary-button"><ArrowUpRight size={16} /> Bagikan tampilan</button></div>
          <div className="coverage-notice"><Globe2 size={18} /><div><strong>Ruang lingkup data</strong><span>Struktur wilayah JejakDana dirancang untuk Indonesia. Tampilan ini adalah dataset demonstrasi Surabaya 2026, bukan agregasi nasional.</span></div><button className="coverage-link">Lihat cakupan data <ArrowUpRight size={14} /></button></div>
          <div className="summary-grid"><Summary label="Proyek demo" value={String(projectCount)} icon={<HardHat size={17} />} /><Summary label="Pagu demo" value={demoBudget} icon={<WalletCards size={17} />} /><Summary label="Prioritas demo" value={String(priorityCount)} icon={<CircleAlert size={17} />} /><div className="openness-card"><div className="summary-head"><span>Keterbukaan data</span><strong>71%</strong></div><div className="meter"><span /></div><small>Dokumen lengkap pada paket aktif</small></div></div>
          <div className="filter-row"><div className="filter-pills"><button className="filter-pill active">Tahun <b>{year}</b> <ChevronDown size={14} /></button><button className="filter-pill">Sumber dana <ChevronDown size={14} /></button><button className="filter-pill">Jenis <ChevronDown size={14} /></button><button className="filter-pill">Status <ChevronDown size={14} /></button><button className="filter-pill more-filter" onClick={() => setFilterOpen((open) => !open)}><SlidersHorizontal size={14} /> Lainnya</button></div><button className="filter-icon" onClick={() => setFilterOpen((open) => !open)} aria-label="Buka filter"><Filter size={17} /></button></div>
          {filterOpen && <div className="filter-popover"><label>Tahun<select value={year} onChange={(event) => setYear(event.target.value)}><option>2026</option><option>2025</option></select></label><span>Filter tersimpan di URL saat API terhubung.</span></div>}
          <div className="section-heading" id="project-list"><div><h2>Daftar proyek</h2><span className="result-count">{filteredProjects.length} dari {projectCount} proyek demo ditampilkan</span></div><button className="sort-button">Terbaru <ChevronDown size={14} /></button></div>
          <div className="project-list">{filteredProjects.map((project) => <ProjectRow key={project.id} project={project} selected={activeProject.id === project.id} onSelect={() => selectProject(project)} />)}</div>
          {filteredProjects.length === 0 && <div className="empty-state"><Search size={24} /><strong>Tidak ada proyek yang cocok</strong><span>Coba gunakan kata kunci lain.</span></div>}
          <section className="detail-preview"><div className="detail-heading"><div><span className="eyebrow">PROYEK TERPILIH</span><h2>{activeProject.name}</h2><span className="code-label">{activeProject.code}</span></div><button className="secondary-button">Buka berkas <ArrowUpRight size={15} /></button></div><div className="financial-grid"><Financial label="Pagu anggaran" value={activeProject.budget} provenance={activeProject.provenance} /><Financial label="HPS" value="Rp 4,85 M" provenance="portal" /><Financial label="Nilai kontrak" value={activeProject.contract} provenance={activeProject.contract ? 'resmi' : 'belum_tersedia'} /><Financial label="Realisasi pembayaran" value={null} provenance="belum_tersedia" action /></div><div className="detail-actions"><button className="primary-button"><FileText size={16} /> Minta rincian anggaran</button><span className="method-note">Angka ditampilkan terpisah agar dapat ditelusuri ke sumber masing-masing.</span></div></section>
          <footer className="page-footer"><span>JejakDana · Data yang dapat diperiksa, tindakan yang dapat dilakukan.</span><a href="#project-list">Batasan data</a><a href="#project-list">Metodologi</a></footer>
        </div>
      </section>
    </main>
  )
}

function Summary({ label, value, icon }: { label: string; value: string; icon: ReactNode }) { return <div className="summary-card"><div className="summary-icon">{icon}</div><strong>{value}</strong><span>{label}</span></div> }
function Financial({ label, value, provenance, action = false }: { label: string; value: string | null; provenance: ProvenanceKind; action?: boolean }) { return <div className="financial"><span className="financial-label">{label}</span><strong className={value ? '' : 'missing'}>{value ?? '—'}</strong><span className={`provenance ${provenance}`}>{provenanceLabels[provenance]}{value ? ' · 2 Des 2026' : ''}</span>{action && <button className="request-link">Minta rincian</button>}</div> }
function ProjectRow({ project, selected, onSelect }: { project: Project; selected: boolean; onSelect: () => void }) { return <button className={`project-row ${selected ? 'selected' : ''}`} onClick={onSelect}><span className="project-type"><HardHat size={18} /></span><span className="project-main"><strong>{project.name}</strong><span>{project.location} · {project.agency}</span><small>{project.code}</small></span><span className="project-status"><span className="status-dot" />{project.status}</span><span className="project-money"><strong>{project.budget}</strong><span>Pagu · <span className={`provenance ${project.provenance}`}>{provenanceLabels[project.provenance]}</span></span></span><span className="project-finding">{project.finding ? <><span className={`severity ${project.level}`}>▎{project.level}</span><span>{project.finding}</span></> : <span className="muted">Tidak ada temuan aktif</span>}</span><ArrowUpRight className="row-arrow" size={17} /></button> }

export default App
