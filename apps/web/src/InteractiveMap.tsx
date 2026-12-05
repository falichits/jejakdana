import { useEffect, useRef, useState } from 'react'
import * as maplibregl from 'maplibre-gl'
import type { Map as MapLibreMap, Marker } from 'maplibre-gl'
import 'maplibre-gl/dist/maplibre-gl.css'

export type MapProject = {
  id: string
  name: string
  location: string
  budget: string | null
  coordinates: [number, number]
}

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

export default function InteractiveMap({ projects, activeId, onSelect }: { projects: MapProject[]; activeId: string | null; onSelect: (project: MapProject) => void }) {
  const containerRef = useRef<HTMLDivElement>(null)
  const mapRef = useRef<MapLibreMap | null>(null)
  const markersRef = useRef<Marker[]>([])
  const popupRef = useRef<maplibregl.Popup | null>(null)
  const [mapUnavailable, setMapUnavailable] = useState(false)
  const [attempt, setAttempt] = useState(0)

  useEffect(() => () => { popupRef.current?.remove() }, [])

  useEffect(() => {
    if (!containerRef.current || mapRef.current) return
    const map = new maplibregl.Map({ container: containerRef.current, style: mapStyle, center: indonesiaCenter, zoom: indonesiaZoom, attributionControl: false })
    map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'bottom-right')
    map.addControl(new maplibregl.AttributionControl({ compact: true }), 'bottom-left')
    map.on('load', () => { setMapUnavailable(false); map.resize() })
    map.on('error', (event) => {
      const message = event.error?.message?.toLowerCase() ?? ''
      if (message.includes('tile') || message.includes('fetch')) setMapUnavailable(true)
    })
    mapRef.current = map
    return () => { map.remove(); mapRef.current = null }
  }, [attempt])

  useEffect(() => {
    const map = mapRef.current
    if (!map) return
    markersRef.current.forEach((marker) => marker.remove())
    markersRef.current = projects.map((project) => {
      const element = document.createElement('button')
      element.className = `live-marker ${project.id === activeId ? 'active' : ''}`
      element.type = 'button'
      element.ariaLabel = `Pilih ${project.name}`
      element.title = project.name
      element.addEventListener('click', () => {
        onSelect(project)
        popupRef.current?.remove()
        const popup = new maplibregl.Popup({ closeButton: false, closeOnClick: false, offset: 16, className: 'project-popup' })
          .setLngLat(project.coordinates)
          .setHTML('<strong></strong><span></span>')
          .addTo(map)
        const strong = popup.getElement()?.querySelector('strong')
        const span = popup.getElement()?.querySelector('span')
        if (strong) strong.textContent = project.name
        if (span) span.textContent = `${project.location} · ${project.budget ?? 'Nilai belum tersedia'}`
        popupRef.current = popup
      })
      element.addEventListener('pointerdown', (event) => event.stopPropagation())
      return new maplibregl.Marker({ element }).setLngLat(project.coordinates).addTo(map)
    })
  }, [projects, activeId, onSelect])

  return <div className="map-stage">
    <div ref={containerRef} className="interactive-map" aria-label="Peta interaktif lokasi paket" />
    {mapUnavailable && <div className="map-fallback" role="status"><strong>Peta dasar sedang tidak tersedia</strong><span>Daftar paket tetap bisa dibuka tanpa peta.</span><button type="button" onClick={() => { setMapUnavailable(false); setAttempt((value) => value + 1) }}>Coba lagi</button></div>}
  </div>
}
