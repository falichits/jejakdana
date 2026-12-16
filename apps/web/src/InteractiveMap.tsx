import { useEffect, useRef, useState } from 'react'
import * as maplibregl from 'maplibre-gl'
import type { LngLatBoundsLike, Map as MapLibreMap, Marker } from 'maplibre-gl'
import 'maplibre-gl/dist/maplibre-gl.css'
import {
  buildMapillaryUrl,
  buildStreetViewUrl,
  findIslandByProvinceCode,
  zoomToHierarchyLevel,
  type MapRegionPin,
  type MapViewport,
  type PinLevel,
  type ViewportStateEvent,
} from './mapHelpers'

maplibregl.setWorkerUrl(new URL('maplibre-gl/dist/maplibre-gl-worker.mjs', import.meta.url).href)

// 100% Free & Open-Source OpenFreeMap "liberty" vector style (Google-Maps-like bright roads, labels, contours + 3D buildings)
const OPENFREEMAP_LIBERTY_STYLE = 'https://tiles.openfreemap.org/styles/liberty'

// Strict Indonesia bounding box (Sabang to Merauke, Miangas to Rote)
const INDONESIA_MAX_BOUNDS: LngLatBoundsLike = [
  [94.2, -11.8],
  [141.8, 6.8],
]
const INDONESIA_CENTER: [number, number] = [117.5, -2.2]
const INDONESIA_INITIAL_ZOOM = 4.55

const provinsiSourceId = 'batas-provinsi'
const kabkotaSourceId = 'batas-kabkota'
const kecamatanSourceId = 'batas-kecamatan'
const PROVINSI_GEOJSON_URL = '/geo/provinsi_indonesia.geojson'
const KABKOTA_GEOJSON_URL = '/geo/kabkota_indonesia.geojson'
const KECAMATAN_GEOJSON_URL = '/geo/kecamatan_indonesia.geojson'
type BoundarySourceData = maplibregl.GeoJSONSourceSpecification['data']

export default function InteractiveMap({
  pins,
  activeKodeBps,
  activeZoomLevel,
  is3D,
  onSelectRegion,
  onSelectIsland,
  onViewportChange,
  viewport,
}: {
  pins: MapRegionPin[]
  activeKodeBps: string
  activeZoomLevel: PinLevel
  is3D: boolean
  onSelectRegion: (kodeBps: string, nama: string, openSidebar?: boolean) => void
  onSelectIsland: (islandId: string) => void
  onViewportChange: (state: ViewportStateEvent) => void
  boundaryUrl?: string
  viewport?: MapViewport
}) {
  const containerRef = useRef<HTMLDivElement>(null)
  const mapRef = useRef<MapLibreMap | null>(null)
  const markersRef = useRef<Marker[]>([])
  const popupRef = useRef<maplibregl.Popup | null>(null)
  const lastViewportNonceRef = useRef<number>(-1)
  const onSelectRegionRef = useRef(onSelectRegion)
  const onSelectIslandRef = useRef(onSelectIsland)
  const onViewportChangeRef = useRef(onViewportChange)

  useEffect(() => {
    onSelectRegionRef.current = onSelectRegion
  }, [onSelectRegion])

  useEffect(() => {
    onSelectIslandRef.current = onSelectIsland
  }, [onSelectIsland])

  useEffect(() => {
    onViewportChangeRef.current = onViewportChange
  }, [onViewportChange])

  const [mapUnavailable, setMapUnavailable] = useState(false)
  const [mapError, setMapError] = useState<string | null>(null)
  const [boundaryStatus, setBoundaryStatus] = useState('waiting')
  const [attempt, setAttempt] = useState(0)

  useEffect(() => () => { popupRef.current?.remove() }, [])

  // Initialize MapLibre GL JS with bright OpenFreeMap 3D style & strict Indonesia bounds
  useEffect(() => {
    if (!containerRef.current || mapRef.current) return
    const map = new maplibregl.Map({
      container: containerRef.current,
      style: OPENFREEMAP_LIBERTY_STYLE,
      center: INDONESIA_CENTER,
      zoom: INDONESIA_INITIAL_ZOOM,
      minZoom: 4.1,
      maxZoom: 18.5,
      maxBounds: INDONESIA_MAX_BOUNDS,
      pitch: 0,
      maxPitch: 70,
      dragRotate: true,
      pitchWithRotate: true,
      attributionControl: false,
    })

    map.addControl(new maplibregl.NavigationControl({ showCompass: true, visualizePitch: true }), 'bottom-right')
    map.addControl(new maplibregl.ScaleControl({ maxWidth: 110, unit: 'metric' }), 'bottom-left')
    map.addControl(new maplibregl.AttributionControl({ compact: true }), 'bottom-left')

    let moveTimer: number | null = null
    const emitViewport = () => {
      const z = map.getZoom()
      const b = map.getBounds()
      onViewportChangeRef.current({
        level: zoomToHierarchyLevel(z),
        zoom: z,
        bbox: [b.getWest(), b.getSouth(), b.getEast(), b.getNorth()],
      })
    }

    const scheduleEmit = () => {
      if (moveTimer !== null) window.clearTimeout(moveTimer)
      moveTimer = window.setTimeout(emitViewport, 180)
    }

    let cancelled = false
    const layerAbort = new AbortController()

    const fetchGeo = async (url: string): Promise<BoundarySourceData> => {
      const res = await fetch(url, {
        signal: layerAbort.signal,
        headers: { Accept: 'application/json' },
      })
      if (!res.ok) throw new Error(`HTTP ${res.status}`)
      return (await res.json()) as BoundarySourceData
    }

    const loadAllAdministrativeLayers = async () => {
      // 1. Level 1 (Pulau < 5.3: ungu utuh tanpa garis) & Level 2 (Provinsi 5.3–7.3: ungu + garis provinsi)
      try {
        const provData = await fetchGeo(PROVINSI_GEOJSON_URL)
        if (cancelled) return
        if (!map.getSource(provinsiSourceId)) {
          map.addSource(provinsiSourceId, { type: 'geojson', data: provData })
          map.addLayer({
            id: `${provinsiSourceId}-fill`,
            type: 'fill',
            source: provinsiSourceId,
            maxzoom: 7.35,
            paint: {
              'fill-color': '#7C3AED',
              'fill-opacity': ['interpolate', ['linear'], ['zoom'], 4.2, 0.28, 5.3, 0.24, 7.25, 0.18],
            },
          })
          map.addLayer({
            id: `${provinsiSourceId}-line`,
            type: 'line',
            source: provinsiSourceId,
            minzoom: 5.25,
            maxzoom: 7.35,
            paint: {
              'line-color': '#5B21B6',
              'line-opacity': ['interpolate', ['linear'], ['zoom'], 5.25, 0.0, 5.45, 0.85, 7.25, 0.88],
              'line-width': ['interpolate', ['linear'], ['zoom'], 5.3, 1.4, 7.2, 2.2],
            },
          })

          map.on('mouseenter', `${provinsiSourceId}-fill`, () => {
            const lvl = zoomToHierarchyLevel(map.getZoom())
            if (lvl === 'pulau' || lvl === 'provinsi') map.getCanvas().style.cursor = 'pointer'
          })
          map.on('mouseleave', `${provinsiSourceId}-fill`, () => {
            map.getCanvas().style.cursor = ''
          })
          map.on('click', `${provinsiSourceId}-fill`, (e) => {
            const feature = e.features?.[0]
            const kode = String(feature?.properties?.kode_bps ?? '')
            const nama = String(feature?.properties?.nama ?? '')
            if (!kode) return
            const lvl = zoomToHierarchyLevel(map.getZoom())
            if (lvl === 'pulau') {
              const island = findIslandByProvinceCode(kode)
              if (island) onSelectIslandRef.current(island.id)
            } else if (lvl === 'provinsi') {
              onSelectRegionRef.current(kode, nama, true)
            }
          })
          setBoundaryStatus('ready')
        }
      } catch {
        if (!cancelled) setBoundaryStatus('error')
      }

      // 2. Level 3 (Kota/Kabupaten 7.25–10.15): biru samar + garis batas biru 514 Kab/Kota
      try {
        const kabData = await fetchGeo(KABKOTA_GEOJSON_URL)
        if (cancelled) return
        if (!map.getSource(kabkotaSourceId)) {
          map.addSource(kabkotaSourceId, { type: 'geojson', data: kabData })
          map.addLayer({
            id: `${kabkotaSourceId}-fill`,
            type: 'fill',
            source: kabkotaSourceId,
            minzoom: 7.25,
            maxzoom: 10.15,
            paint: {
              'fill-color': '#2563EB',
              'fill-opacity': ['interpolate', ['linear'], ['zoom'], 7.25, 0.22, 9.5, 0.16, 10.15, 0.12],
            },
          })
          map.addLayer({
            id: `${kabkotaSourceId}-line`,
            type: 'line',
            source: kabkotaSourceId,
            minzoom: 7.25,
            maxzoom: 10.15,
            paint: {
              'line-color': '#1D4ED8',
              'line-opacity': ['interpolate', ['linear'], ['zoom'], 7.25, 0.88, 9.8, 0.82, 10.15, 0.72],
              'line-width': ['interpolate', ['linear'], ['zoom'], 7.25, 1.5, 10.0, 2.3],
            },
          })

          map.on('mouseenter', `${kabkotaSourceId}-fill`, () => {
            if (zoomToHierarchyLevel(map.getZoom()) === 'kabupaten') map.getCanvas().style.cursor = 'pointer'
          })
          map.on('mouseleave', `${kabkotaSourceId}-fill`, () => {
            map.getCanvas().style.cursor = ''
          })
          map.on('click', `${kabkotaSourceId}-fill`, (e) => {
            if (zoomToHierarchyLevel(map.getZoom()) !== 'kabupaten') return
            const feature = e.features?.[0]
            const kode = String(feature?.properties?.kode_bps ?? '')
            const nama = String(feature?.properties?.nama ?? '')
            if (kode) onSelectRegionRef.current(kode, nama, true)
          })
        }
      } catch {
        // ignore abort
      }

      // 3. Level 4 (Kecamatan 10.1–12.1: amber samar + garis amber) & Level 5 (Zoom dekat >= 12.1: hijau samar + garis hijau)
      // Tanpa maxzoom agar batas wilayah tetap terlihat walau di-zoom paling dekat!
      try {
        const kecData = await fetchGeo(KECAMATAN_GEOJSON_URL)
        if (cancelled) return
        if (!map.getSource(kecamatanSourceId)) {
          map.addSource(kecamatanSourceId, { type: 'geojson', data: kecData })
          map.addLayer({
            id: `${kecamatanSourceId}-fill`,
            type: 'fill',
            source: kecamatanSourceId,
            minzoom: 10.05,
            paint: {
              'fill-color': ['step', ['zoom'], '#D97706', 12.1, '#059669'],
              'fill-opacity': ['interpolate', ['linear'], ['zoom'], 10.05, 0.16, 12.0, 0.12, 12.2, 0.09, 16.0, 0.06],
            },
          })
          map.addLayer({
            id: `${kecamatanSourceId}-line`,
            type: 'line',
            source: kecamatanSourceId,
            minzoom: 10.05,
            paint: {
              'line-color': ['step', ['zoom'], '#B45309', 12.1, '#047857'],
              'line-opacity': ['interpolate', ['linear'], ['zoom'], 10.05, 0.82, 12.1, 0.72, 16.0, 0.58],
              'line-width': ['interpolate', ['linear'], ['zoom'], 10.05, 1.5, 12.5, 2.2, 16.0, 2.5],
            },
          })

          map.on('mouseenter', `${kecamatanSourceId}-fill`, () => {
            if (zoomToHierarchyLevel(map.getZoom()) === 'kecamatan') map.getCanvas().style.cursor = 'pointer'
          })
          map.on('mouseleave', `${kecamatanSourceId}-fill`, () => {
            map.getCanvas().style.cursor = ''
          })
          map.on('click', `${kecamatanSourceId}-fill`, (e) => {
            if (zoomToHierarchyLevel(map.getZoom()) !== 'kecamatan') return
            const feature = e.features?.[0]
            const kode = String(feature?.properties?.kode_bps ?? '')
            const nama = String(feature?.properties?.nama ?? '')
            if (kode) onSelectRegionRef.current(kode, nama, true)
          })
        }
      } catch {
        // ignore abort
      }
    }

    map.on('load', () => {
      setMapUnavailable(false)
      // Enhance 3D building extrusion visibility when zoomed in
      const style = map.getStyle()
      if (style?.layers) {
        for (const layer of style.layers) {
          if (layer.type === 'fill-extrusion') {
            try {
              map.setPaintProperty(layer.id, 'fill-extrusion-opacity', 0.82)
            } catch {
              // ignore if style expression disallows override
            }
          }
        }
      }
      map.resize()
      emitViewport()
      void loadAllAdministrativeLayers()
    })

    map.on('moveend', scheduleEmit)
    map.on('zoomend', scheduleEmit)

    map.on('error', (event) => {
      if (event.error?.message && !map.isStyleLoaded()) {
        setMapError(event.error.message)
      }
    })

    mapRef.current = map

    const observer = typeof ResizeObserver !== 'undefined'
      ? new ResizeObserver(() => map.resize())
      : null
    observer?.observe(containerRef.current)

    return () => {
      cancelled = true
      layerAbort.abort()
      if (moveTimer !== null) window.clearTimeout(moveTimer)
      observer?.disconnect()
      map.remove()
      mapRef.current = null
    }
  }, [attempt])

  // Smooth 3D / 2D pitch & tilt transition
  useEffect(() => {
    const map = mapRef.current
    if (!map) return
    map.easeTo({
      pitch: is3D ? 52 : 0,
      bearing: is3D ? -14 : 0,
      duration: 550,
      essential: true,
    })
  }, [is3D])

  // External programmatic flyTo / easeTo (from search, breadcrumb, reset, or zoom-level bar)
  useEffect(() => {
    const map = mapRef.current
    if (!map || !viewport) return
    if (lastViewportNonceRef.current === viewport.nonce) return
    lastViewportNonceRef.current = viewport.nonce
    if (viewport.center) {
      map.flyTo({
        center: viewport.center,
        zoom: viewport.zoom,
        pitch: is3D ? 52 : map.getPitch(),
        duration: 650,
        essential: true,
      })
    } else {
      map.easeTo({
        zoom: viewport.zoom,
        duration: 450,
        essential: true,
      })
    }
  }, [viewport, is3D])

  // Render strictly active zoom-level markers (Pulau -> Provinsi -> Kab/Kota -> Kecamatan -> Sub-Data)
  useEffect(() => {
    const map = mapRef.current
    if (!map) return

    markersRef.current.forEach((marker) => marker.remove())
    markersRef.current = []
    popupRef.current?.remove()

    markersRef.current = pins.map((pin) => {
      const element = document.createElement('button')
      const isActive = pin.kodeBps === activeKodeBps
      element.className = `live-marker level-${pin.level} ${isActive ? 'active' : ''}`
      element.type = 'button'
      element.ariaLabel = `${pin.levelLabel} ${pin.name} (${pin.projectCount} proyek)`
      element.title = `${pin.name} · ${pin.projectCount} proyek · ${pin.budgetLabel}`

      const labelSpan = document.createElement('span')
      labelSpan.className = 'marker-pill-label'
      labelSpan.textContent = pin.level === 'pulau'
        ? pin.name
        : (pin.projectCount > 0 ? `${pin.name} (${pin.projectCount})` : pin.name)
      element.appendChild(labelSpan)

      element.addEventListener('click', (event) => {
        event.stopPropagation()
        if (pin.level === 'pulau' && pin.islandId) {
          onSelectIslandRef.current(pin.islandId)
        } else {
          onSelectRegionRef.current(pin.kodeBps, pin.name, true)
        }
        popupRef.current?.remove()

        const [lng, lat] = pin.coordinates
        const popup = new maplibregl.Popup({
          closeButton: true,
          closeOnClick: true,
          offset: 18,
          className: 'project-popup light-popup',
        })
          .setLngLat(pin.coordinates)
          .setHTML(
            '<div class="popup-card">' +
              `<div class="popup-thumb level-${pin.level}" aria-hidden="true">` +
                '<svg viewBox="0 0 64 36" width="64" height="36">' +
                  '<path d="M6 30 L20 14 L32 24 L44 10 L58 30 Z" fill="rgba(255,255,255,0.22)" />' +
                  '<circle cx="48" cy="10" r="4" fill="rgba(255,255,255,0.85)" />' +
                '</svg>' +
                '<span class="popup-badge"></span>' +
              '</div>' +
              '<div class="popup-body">' +
                '<strong class="popup-title"></strong>' +
                '<span class="popup-stats"></span>' +
                '<div class="popup-actions">' +
                  '<a class="popup-link mapillary" target="_blank" rel="noreferrer">Mapillary 360°</a>' +
                  '<a class="popup-link streetview" target="_blank" rel="noreferrer">Street View</a>' +
                '</div>' +
              '</div>' +
            '</div>',
          )
          .addTo(map)

        const root = popup.getElement()
        const badge = root?.querySelector('.popup-badge')
        const title = root?.querySelector('.popup-title')
        const stats = root?.querySelector('.popup-stats')
        const mapillary = root?.querySelector('.popup-link.mapillary') as HTMLAnchorElement | null
        const streetView = root?.querySelector('.popup-link.streetview') as HTMLAnchorElement | null
        if (badge) badge.textContent = pin.levelLabel
        if (title) title.textContent = pin.name
        if (stats) stats.textContent = `${pin.projectCount.toLocaleString('id-ID')} proyek · ${pin.budgetLabel}`
        if (mapillary) mapillary.href = buildMapillaryUrl(lat, lng)
        if (streetView) streetView.href = buildStreetViewUrl(lat, lng)
        popupRef.current = popup
      })

      element.addEventListener('pointerdown', (event) => event.stopPropagation())
      return new maplibregl.Marker({ element, anchor: 'center' }).setLngLat(pin.coordinates).addTo(map)
    })
  }, [pins, activeKodeBps])

  return (
    <div className="map-stage" data-boundary-status={boundaryStatus} data-zoom-level={activeZoomLevel}>
      <div ref={containerRef} className="interactive-map" aria-label="Peta interaktif 3D Indonesia" />
      {mapUnavailable && (
        <div className="map-fallback" role="status">
          <strong>Peta wilayah tidak dapat dimuat</strong>
          <span>{mapError ?? 'Daftar proyek tetap bisa dibuka melalui panel data.'}</span>
          <button type="button" onClick={() => { setMapUnavailable(false); setAttempt((value) => value + 1) }}>Coba lagi</button>
        </div>
      )}
    </div>
  )
}
