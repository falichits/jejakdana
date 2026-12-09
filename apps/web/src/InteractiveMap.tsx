import { useEffect, useRef, useState } from 'react'
import * as maplibregl from 'maplibre-gl'
import type { Map as MapLibreMap, Marker } from 'maplibre-gl'
import 'maplibre-gl/dist/maplibre-gl.css'
import type { WilayahGeoJsonResponse } from './api'

maplibregl.setWorkerUrl(new URL('maplibre-gl/dist/maplibre-gl-worker.mjs', import.meta.url).href)

export type PinLevel = 'nasional' | 'provinsi' | 'kabupaten' | 'kecamatan' | 'desa'

export type MapRegionPin = {
  kodeBps: string
  name: string
  level: PinLevel
  levelLabel: string
  projectCount: number
  budgetLabel: string
  coordinates: [number, number]
}

export type MapViewport = {
  center: [number, number]
  zoom: number
}

const mapStyle: maplibregl.StyleSpecification = {
  version: 8,
  sources: {},
  layers: [{ id: 'background', type: 'background', paint: { 'background-color': '#14161A' } }],
}

const indonesiaCenter: [number, number] = [117.0, -2.2]
const indonesiaZoom = 4.35

const boundarySourceId = 'batas-wilayah'
const hatchImageId = 'no-data-hatch'
type BoundarySourceData = maplibregl.GeoJSONSourceSpecification['data']

function registerHatchPattern(map: MapLibreMap): void {
  if (map.hasImage(hatchImageId)) return
  const size = 12
  const canvas = document.createElement('canvas')
  canvas.width = size
  canvas.height = size
  const ctx = canvas.getContext('2d')
  if (!ctx) return
  ctx.fillStyle = '#1E2126'
  ctx.fillRect(0, 0, size, size)
  ctx.strokeStyle = '#2C3037'
  ctx.lineWidth = 2
  ctx.beginPath()
  ctx.moveTo(-2, size + 2)
  ctx.lineTo(size + 2, -2)
  ctx.moveTo(-2, 2)
  ctx.lineTo(2, -2)
  ctx.moveTo(size - 2, size + 2)
  ctx.lineTo(size + 2, size - 2)
  ctx.stroke()
  const imageData = ctx.getImageData(0, 0, size, size)
  map.addImage(hatchImageId, { width: size, height: size, data: imageData.data })
}

export default function InteractiveMap({
  pins,
  activeKodeBps,
  onSelectRegion,
  boundaryUrl,
  viewport,
}: {
  pins: MapRegionPin[]
  activeKodeBps: string
  onSelectRegion: (kodeBps: string, nama: string) => void
  boundaryUrl?: string
  viewport?: MapViewport
}) {
  const containerRef = useRef<HTMLDivElement>(null)
  const mapRef = useRef<MapLibreMap | null>(null)
  const markersRef = useRef<Marker[]>([])
  const popupRef = useRef<maplibregl.Popup | null>(null)
  const lastViewportKeyRef = useRef<string>('')
  const onSelectRegionRef = useRef(onSelectRegion)

  useEffect(() => {
    onSelectRegionRef.current = onSelectRegion
  }, [onSelectRegion])

  const [mapUnavailable, setMapUnavailable] = useState(false)
  const [mapError, setMapError] = useState<string | null>(null)
  const [boundaryStatus, setBoundaryStatus] = useState('waiting')
  const [attempt, setAttempt] = useState(0)

  useEffect(() => () => { popupRef.current?.remove() }, [])

  useEffect(() => {
    if (!containerRef.current || mapRef.current) return
    const map = new maplibregl.Map({
      container: containerRef.current,
      style: mapStyle,
      center: indonesiaCenter,
      zoom: indonesiaZoom,
      attributionControl: false,
    })
    map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'bottom-right')
    map.addControl(new maplibregl.AttributionControl({ compact: true }), 'bottom-left')
    map.on('load', () => {
      registerHatchPattern(map)
      setMapUnavailable(false)
      map.resize()
    })
    map.on('error', (event) => {
      setMapError(event.error?.message ?? 'unknown map error')
    })
    mapRef.current = map

    const observer = typeof ResizeObserver !== 'undefined'
      ? new ResizeObserver(() => map.resize())
      : null
    observer?.observe(containerRef.current)

    return () => {
      observer?.disconnect()
      map.remove()
      mapRef.current = null
    }
  }, [attempt])

  useEffect(() => {
    const map = mapRef.current
    if (!map || !viewport) return
    const key = `${viewport.center[0].toFixed(4)},${viewport.center[1].toFixed(4)},${viewport.zoom.toFixed(2)}`
    if (lastViewportKeyRef.current === key) return
    lastViewportKeyRef.current = key
    map.flyTo({
      center: viewport.center,
      zoom: viewport.zoom,
      duration: 600,
      essential: true,
    })
  }, [viewport])

  // Batas administratif 38 provinsi: wilayah tanpa data memakai pola hatch diagonal #2C3037.
  useEffect(() => {
    const map = mapRef.current
    if (!map || !boundaryUrl) return
    let cancelled = false
    let controller: AbortController | null = null
    setBoundaryStatus('effect-start')

    const loadBoundary = async () => {
      controller = new AbortController()
      setBoundaryStatus('fetching')
      const response = await fetch(boundaryUrl, {
        signal: controller.signal,
        cache: 'no-cache',
        headers: { Accept: 'application/json' },
      })
      if (!response.ok) throw new Error(`HTTP ${response.status}`)
      const collection = await response.json() as WilayahGeoJsonResponse
      if (cancelled) return

      registerHatchPattern(map)

      const existing = map.getSource(boundarySourceId) as maplibregl.GeoJSONSource | undefined
      if (existing) {
        existing.setData(collection as BoundarySourceData)
        setBoundaryStatus('ready')
        return
      }

      map.addSource(boundarySourceId, { type: 'geojson', data: collection as BoundarySourceData })
      map.addLayer({
        id: `${boundarySourceId}-nodata`,
        type: 'fill',
        source: boundarySourceId,
        filter: ['!=', ['get', 'has_data'], true],
        paint: {
          'fill-pattern': hatchImageId,
          'fill-opacity': 0.9,
        },
      })
      map.addLayer({
        id: `${boundarySourceId}-fill`,
        type: 'fill',
        source: boundarySourceId,
        filter: ['==', ['get', 'has_data'], true],
        paint: {
          'fill-color': '#BE9012',
          'fill-opacity': 0.35,
        },
      })
      map.addLayer({
        id: `${boundarySourceId}-line`,
        type: 'line',
        source: boundarySourceId,
        paint: {
          'line-color': ['case', ['==', ['get', 'has_data'], true], '#FACC15', '#3F444C'],
          'line-opacity': 0.85,
          'line-width': ['interpolate', ['linear'], ['zoom'], 3, 0.7, 8, 1.8],
        },
      })

      const interactiveLayers = [`${boundarySourceId}-fill`, `${boundarySourceId}-nodata`]

      const showRegionPopup = (event: maplibregl.MapLayerMouseEvent) => {
        const feature = event.features?.[0]
        if (!feature) return
        const properties = feature.properties ?? {}
        const nama = typeof properties.nama === 'string' ? properties.nama : 'Wilayah'
        const hasData = properties.has_data === true
        popupRef.current?.remove()
        const popup = new maplibregl.Popup({ closeButton: false, closeOnClick: false, offset: 10, className: 'project-popup' })
          .setLngLat(event.lngLat)
          .setHTML('<strong></strong><span></span>')
          .addTo(map)
        const strong = popup.getElement()?.querySelector('strong')
        const span = popup.getElement()?.querySelector('span')
        if (strong) strong.textContent = nama
        if (span) span.textContent = hasData ? 'Klik untuk melihat daftar proyek wilayah ini' : 'Batas wilayah · data paket belum tersedia'
        popupRef.current = popup
      }

      for (const layerId of interactiveLayers) {
        map.on('mousemove', layerId, (event) => {
          map.getCanvas().style.cursor = 'pointer'
          showRegionPopup(event)
        })
        map.on('mouseleave', layerId, () => {
          map.getCanvas().style.cursor = ''
          popupRef.current?.remove()
        })
        map.on('click', layerId, (event) => {
          const feature = event.features?.[0]
          const properties = feature?.properties ?? {}
          const kode = typeof properties.kode_bps === 'string' ? properties.kode_bps : null
          const nama = typeof properties.nama === 'string' ? properties.nama : ''
          if (kode) {
            onSelectRegionRef.current(kode, nama)
          }
        })
      }

      setBoundaryStatus('ready')
    }

    const start = () => {
      loadBoundary().catch((error: unknown) => {
        if (!cancelled && (error as Error).name !== 'AbortError') {
          setMapError((error as Error).message)
          setMapUnavailable(true)
          setBoundaryStatus('error')
        }
      })
    }

    if (map.isStyleLoaded()) start()
    else map.once('load', start)

    return () => { cancelled = true; controller?.abort() }
  }, [boundaryUrl, attempt])

  // Render pin wilayah berwarna per level: Merah=Nasional, Ungu=Provinsi, Biru=Kab/Kota, Kuning=Kecamatan, Hijau=Desa
  useEffect(() => {
    const map = mapRef.current
    if (!map) return
    markersRef.current.forEach((marker) => marker.remove())
    markersRef.current = pins.map((pin) => {
      const element = document.createElement('button')
      const isActive = pin.kodeBps === activeKodeBps
      element.className = `live-marker level-${pin.level} ${isActive ? 'active' : ''}`
      element.type = 'button'
      element.ariaLabel = `${pin.levelLabel} ${pin.name} (${pin.projectCount} proyek)`
      element.title = `${pin.levelLabel}: ${pin.name} · ${pin.projectCount} proyek`
      element.addEventListener('click', (event) => {
        event.stopPropagation()
        onSelectRegionRef.current(pin.kodeBps, pin.name)
        popupRef.current?.remove()
        const popup = new maplibregl.Popup({ closeButton: false, closeOnClick: false, offset: 16, className: 'project-popup' })
          .setLngLat(pin.coordinates)
          .setHTML('<strong></strong><span></span>')
          .addTo(map)
        const strong = popup.getElement()?.querySelector('strong')
        const span = popup.getElement()?.querySelector('span')
        if (strong) strong.textContent = `${pin.name} (${pin.levelLabel})`
        if (span) span.textContent = `${pin.projectCount} proyek · ${pin.budgetLabel}`
        popupRef.current = popup
      })
      element.addEventListener('pointerdown', (event) => event.stopPropagation())
      return new maplibregl.Marker({ element }).setLngLat(pin.coordinates).addTo(map)
    })
  }, [pins, activeKodeBps])

  return (
    <div className="map-stage" data-boundary-status={boundaryStatus}>
      <div ref={containerRef} className="interactive-map" aria-label="Peta interaktif pin wilayah lintas level" />
      {mapUnavailable && (
        <div className="map-fallback" role="status">
          <strong>Peta wilayah tidak dapat dimuat</strong>
          <span>{mapError ?? 'Daftar proyek tetap bisa dibuka tanpa peta.'}</span>
          <button type="button" onClick={() => { setMapUnavailable(false); setAttempt((value) => value + 1) }}>Coba lagi</button>
        </div>
      )}
    </div>
  )
}
