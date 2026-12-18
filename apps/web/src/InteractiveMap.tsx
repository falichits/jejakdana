import { useEffect, useRef, useState } from 'react'
import * as maplibregl from 'maplibre-gl'
import type { LngLatBoundsLike, Map as MapLibreMap, Marker } from 'maplibre-gl'
import 'maplibre-gl/dist/maplibre-gl.css'
import {
  BOUNDARY_TOKENS,
  buildMapillaryUrl,
  buildStreetViewUrl,
  findIslandByProvinceCode,
  zoomToHierarchyLevel,
  type MapHoverInfo,
  type MapRegionPin,
  type MapViewport,
  type PinLevel,
  type ViewportStateEvent,
} from './mapHelpers'

maplibregl.setWorkerUrl(new URL('maplibre-gl/dist/maplibre-gl-worker.mjs', import.meta.url).href)

// 100% Free & Open-Source OpenFreeMap "liberty" vector style (Google-Maps-like bright roads, labels, contours + 3D buildings)
const OPENFREEMAP_LIBERTY_STYLE = 'https://tiles.openfreemap.org/styles/liberty'

// Roomy Indonesia bounding box so zoom 4.1 stays reachable on split-screen desktop viewports
const INDONESIA_MAX_BOUNDS: LngLatBoundsLike = [
  [84.0, -20.0],
  [152.0, 16.0],
]
const INDONESIA_CENTER: [number, number] = [117.5, -2.2]
const INDONESIA_INITIAL_ZOOM = 4.1

const provinsiSourceId = 'batas-provinsi'
const provinsiLinesSourceId = 'batas-provinsi-lines'
const kabkotaSourceId = 'batas-kabkota'
const kabkotaLinesSourceId = 'batas-kabkota-lines'
const kecamatanSourceId = 'batas-kecamatan'
const kecamatanLinesSourceId = 'batas-kecamatan-lines'

const PROVINSI_GEOJSON_URL = '/geo/provinsi_indonesia.geojson'
const PROVINSI_LINES_URL = '/geo/provinsi_lines.geojson'
const KABKOTA_GEOJSON_URL = '/geo/kabkota_indonesia.geojson'
const KABKOTA_LINES_URL = '/geo/kabkota_lines.geojson'
const KECAMATAN_GEOJSON_URL = '/geo/kecamatan_indonesia.geojson'
const KECAMATAN_LINES_URL = '/geo/kecamatan_lines.geojson'
type BoundarySourceData = maplibregl.GeoJSONSourceSpecification['data']

export default function InteractiveMap({
  pins,
  activeKodeBps,
  activeZoomLevel,
  is3D,
  onSelectRegion,
  onSelectIsland,
  onViewportChange,
  onHoverChange,
  viewport,
}: {
  pins: MapRegionPin[]
  activeKodeBps: string
  activeZoomLevel: PinLevel
  is3D: boolean
  onSelectRegion: (kodeBps: string, nama: string, openSidebar?: boolean) => void
  onSelectIsland: (islandId: string) => void
  onViewportChange: (state: ViewportStateEvent) => void
  onHoverChange?: (info: MapHoverInfo | null) => void
  boundaryUrl?: string
  viewport?: MapViewport
}) {
  const containerRef = useRef<HTMLDivElement>(null)
  const mapRef = useRef<MapLibreMap | null>(null)
  const mapLoadedRef = useRef(false)
  const markersRef = useRef<Marker[]>([])
  const popupRef = useRef<maplibregl.Popup | null>(null)
  const lastViewportNonceRef = useRef<number>(-1)
  const viewportRef = useRef<MapViewport | undefined>(viewport)
  const is3DRef = useRef(is3D)
  const activeZoomLevelRef = useRef(activeZoomLevel)
  const selectedStateRef = useRef<{ source: string; id: string }>({ source: '', id: '' })
  const onSelectRegionRef = useRef(onSelectRegion)
  const onSelectIslandRef = useRef(onSelectIsland)
  const onViewportChangeRef = useRef(onViewportChange)
  const onHoverChangeRef = useRef(onHoverChange)
  const lastHoverKeyRef = useRef<string>('')

  useEffect(() => {
    viewportRef.current = viewport
  }, [viewport])

  useEffect(() => {
    is3DRef.current = is3D
  }, [is3D])

  useEffect(() => {
    activeZoomLevelRef.current = activeZoomLevel
  }, [activeZoomLevel])

  useEffect(() => {
    onSelectRegionRef.current = onSelectRegion
  }, [onSelectRegion])

  useEffect(() => {
    onSelectIslandRef.current = onSelectIsland
  }, [onSelectIsland])

  useEffect(() => {
    onViewportChangeRef.current = onViewportChange
  }, [onViewportChange])

  useEffect(() => {
    onHoverChangeRef.current = onHoverChange
  }, [onHoverChange])

  const [mapUnavailable, setMapUnavailable] = useState(false)
  const [mapError, setMapError] = useState<string | null>(null)
  const [boundaryStatus, setBoundaryStatus] = useState('waiting')
  const [hoverInfo, setHoverInfo] = useState<MapHoverInfo | null>(null)

  const emitHoverInfo = (next: MapHoverInfo | null) => {
    const nextKey = next ? `${next.levelLabel}|${next.name}|${next.hint ?? ''}` : ''
    if (lastHoverKeyRef.current === nextKey) return
    lastHoverKeyRef.current = nextKey
    if (onHoverChangeRef.current) {
      onHoverChangeRef.current(next)
    } else {
      setHoverInfo(next)
    }
  }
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
      minZoom: 3.7,
      maxZoom: 18.5,
      maxBounds: INDONESIA_MAX_BOUNDS,
      pitch: 0,
      maxPitch: 70,
      dragRotate: true,
      pitchWithRotate: true,
      attributionControl: false,
    })

    map.addControl(new maplibregl.NavigationControl({ showCompass: true, visualizePitch: true }), 'bottom-right')
    map.addControl(new maplibregl.ScaleControl({ maxWidth: 100, unit: 'metric' }), 'bottom-left')
    map.addControl(
      new maplibregl.AttributionControl({
        compact: true,
        customAttribution: 'Batas wilayah: HDX COD-AB (BPS, CC BY-IGO 2020-2025)',
      }),
      'bottom-right',
    )
    window.requestAnimationFrame(() => {
      map.getContainer().querySelector('.maplibregl-ctrl-attrib')?.classList.remove('maplibregl-compact-show')
    })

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
      moveTimer = window.setTimeout(emitViewport, 380)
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

    const hoveredState: { source: string; id: string | number } = { source: '', id: '' }

    const clearHover = () => {
      if (hoveredState.source && hoveredState.id !== '') {
        try {
          map.setFeatureState({ source: hoveredState.source, id: hoveredState.id }, { hover: false })
        } catch {
          // ignore if source removed
        }
      }
      hoveredState.source = ''
      hoveredState.id = ''
      map.getCanvas().style.cursor = ''
      emitHoverInfo(null)
    }

    const bindPolygonHover = (
      layerId: string,
      sourceId: string,
      allowedLevels: PinLevel[],
      resolveInfo: (kode: string, nama: string, lvl: PinLevel) => { levelLabel: string; name: string; hint?: string; passive?: boolean } | null,
    ) => {
      map.on('mousemove', layerId, (e) => {
        const lvl = zoomToHierarchyLevel(map.getZoom())
        if (!allowedLevels.includes(lvl)) {
          if (hoveredState.source === sourceId) clearHover()
          return
        }
        const feature = e.features?.[0]
        const kode = String(feature?.properties?.kode_bps ?? '')
        const nama = String(feature?.properties?.nama ?? '')
        if (!kode) return

        if (hoveredState.source !== sourceId || hoveredState.id !== kode) {
          if (hoveredState.source && hoveredState.id !== '') {
            try {
              map.setFeatureState({ source: hoveredState.source, id: hoveredState.id }, { hover: false })
            } catch {
              // ignore
            }
          }
          hoveredState.source = sourceId
          hoveredState.id = kode
          try {
            map.setFeatureState({ source: sourceId, id: kode }, { hover: true })
          } catch {
            // ignore
          }
        }
        const info = resolveInfo(kode, nama, lvl)
        map.getCanvas().style.cursor = info?.passive ? '' : 'pointer'
        if (info) emitHoverInfo({ levelLabel: info.levelLabel, name: info.name, hint: info.hint })
      })

      map.on('mouseleave', layerId, () => {
        if (hoveredState.source === sourceId) clearHover()
      })
    }

    const loadAllAdministrativeLayers = async () => {
      const pTok = BOUNDARY_TOKENS.provinsi
      const kTok = BOUNDARY_TOKENS.kabkota
      const cTok = BOUNDARY_TOKENS.kecamatan

      // 1. Level 1 (Pulau < 5.3: ungu utuh tanpa garis) & Level 2 (Provinsi 5.3-7.3: fill + mesh garis tunggal + highlight)
      try {
        const [provData, provLines] = await Promise.all([
          fetchGeo(PROVINSI_GEOJSON_URL),
          fetchGeo(PROVINSI_LINES_URL),
        ])
        if (cancelled) return
        if (!map.getSource(provinsiSourceId)) {
          map.addSource(provinsiSourceId, { type: 'geojson', data: provData, promoteId: 'kode_bps' })
          map.addSource(provinsiLinesSourceId, { type: 'geojson', data: provLines })

          map.addLayer({
            id: `${provinsiSourceId}-fill`,
            type: 'fill',
            source: provinsiSourceId,
            maxzoom: 7.35,
            paint: {
              'fill-color': pTok.fill,
              'fill-opacity': [
                'interpolate',
                ['linear'],
                ['zoom'],
                4.2, [
                  'case',
                  ['boolean', ['feature-state', 'hover'], false], pTok.fillOpacity.hover,
                  ['boolean', ['feature-state', 'selected'], false], pTok.fillOpacity.selected,
                  pTok.fillOpacity.pulau,
                ],
                5.3, [
                  'case',
                  ['boolean', ['feature-state', 'hover'], false], pTok.fillOpacity.hover,
                  ['boolean', ['feature-state', 'selected'], false], pTok.fillOpacity.selected,
                  pTok.fillOpacity.provinsi,
                ],
                7.25, [
                  'case',
                  ['boolean', ['feature-state', 'hover'], false], pTok.fillOpacity.selected,
                  ['boolean', ['feature-state', 'selected'], false], pTok.fillOpacity.selected,
                  pTok.fillOpacity.provinsi,
                ],
              ],
            },
          })

          // Shared-border mesh drawn strictly once
          map.addLayer({
            id: `${provinsiSourceId}-mesh`,
            type: 'line',
            source: provinsiLinesSourceId,
            minzoom: 5.25,
            maxzoom: 7.35,
            layout: { 'line-join': 'round', 'line-cap': 'round' },
            paint: {
              'line-color': pTok.line,
              'line-opacity': ['interpolate', ['linear'], ['zoom'], 5.25, 0.0, 5.45, 0.85, 7.25, 0.88],
              'line-width': [
                'interpolate',
                ['linear'],
                ['zoom'],
                pTok.lineWidth.minZoom, pTok.lineWidth.minWidth,
                pTok.lineWidth.maxZoom, pTok.lineWidth.maxWidth,
              ],
            },
          })

          // Dedicated highlight layer for hover & selected state
          map.addLayer({
            id: `${provinsiSourceId}-highlight`,
            type: 'line',
            source: provinsiSourceId,
            minzoom: 5.25,
            maxzoom: 7.35,
            layout: { 'line-join': 'round', 'line-cap': 'round' },
            paint: {
              'line-color': pTok.highlightLine,
              'line-opacity': [
                'case',
                ['any', ['boolean', ['feature-state', 'hover'], false], ['boolean', ['feature-state', 'selected'], false]],
                0.95,
                0.0,
              ],
              'line-width': pTok.lineWidth.highlightWidth,
            },
          })

          bindPolygonHover(
            `${provinsiSourceId}-fill`,
            provinsiSourceId,
            ['pulau', 'provinsi'],
            (kode, nama, lvl) => {
              if (lvl === 'pulau') {
                const island = findIslandByProvinceCode(kode)
                return island ? { levelLabel: 'Pulau / Kawasan', name: island.name } : null
              }
              return { levelLabel: 'Provinsi', name: nama }
            },
          )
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

      // 2. Level 3 (Kota/Kabupaten 7.25-10.15): fill biru + mesh garis tunggal + highlight
      try {
        const [kabData, kabLines] = await Promise.all([
          fetchGeo(KABKOTA_GEOJSON_URL),
          fetchGeo(KABKOTA_LINES_URL),
        ])
        if (cancelled) return
        if (!map.getSource(kabkotaSourceId)) {
          map.addSource(kabkotaSourceId, { type: 'geojson', data: kabData, promoteId: 'kode_bps' })
          map.addSource(kabkotaLinesSourceId, { type: 'geojson', data: kabLines })

          map.addLayer({
            id: `${kabkotaSourceId}-fill`,
            type: 'fill',
            source: kabkotaSourceId,
            minzoom: 7.25,
            maxzoom: 10.15,
            paint: {
              'fill-color': kTok.fill,
              'fill-opacity': [
                'interpolate',
                ['linear'],
                ['zoom'],
                7.25, [
                  'case',
                  ['boolean', ['feature-state', 'hover'], false], kTok.fillOpacity.hover,
                  ['boolean', ['feature-state', 'selected'], false], kTok.fillOpacity.selected,
                  kTok.fillOpacity.base,
                ],
                9.5, [
                  'case',
                  ['boolean', ['feature-state', 'hover'], false], kTok.fillOpacity.hover,
                  ['boolean', ['feature-state', 'selected'], false], kTok.fillOpacity.selected,
                  kTok.fillOpacity.mid,
                ],
                10.15, [
                  'case',
                  ['boolean', ['feature-state', 'hover'], false], kTok.fillOpacity.selected,
                  ['boolean', ['feature-state', 'selected'], false], kTok.fillOpacity.selected,
                  kTok.fillOpacity.mid,
                ],
              ],
            },
          })

          map.addLayer({
            id: `${kabkotaSourceId}-mesh`,
            type: 'line',
            source: kabkotaLinesSourceId,
            minzoom: 7.25,
            maxzoom: 10.15,
            layout: { 'line-join': 'round', 'line-cap': 'round' },
            paint: {
              'line-color': kTok.line,
              'line-opacity': ['interpolate', ['linear'], ['zoom'], 7.25, 0.88, 9.8, 0.84, 10.15, 0.78],
              'line-width': [
                'interpolate',
                ['linear'],
                ['zoom'],
                kTok.lineWidth.minZoom, kTok.lineWidth.minWidth,
                kTok.lineWidth.maxZoom, kTok.lineWidth.maxWidth,
              ],
            },
          })

          map.addLayer({
            id: `${kabkotaSourceId}-highlight`,
            type: 'line',
            source: kabkotaSourceId,
            minzoom: 7.25,
            maxzoom: 10.15,
            layout: { 'line-join': 'round', 'line-cap': 'round' },
            paint: {
              'line-color': kTok.highlightLine,
              'line-opacity': [
                'case',
                ['any', ['boolean', ['feature-state', 'hover'], false], ['boolean', ['feature-state', 'selected'], false]],
                0.96,
                0.0,
              ],
              'line-width': kTok.lineWidth.highlightWidth,
            },
          })

          bindPolygonHover(
            `${kabkotaSourceId}-fill`,
            kabkotaSourceId,
            ['kabupaten'],
            (_kode, nama) => ({ levelLabel: 'Kab/Kota', name: nama }),
          )
          map.on('click', `${kabkotaSourceId}-fill`, (e) => {
            if (zoomToHierarchyLevel(map.getZoom()) !== 'kabupaten') return
            const feature = e.features?.[0]
            const kode = String(feature?.properties?.kode_bps ?? '')
            const nama = String(feature?.properties?.nama ?? '')
            if (kode) onSelectRegionRef.current(kode, nama, true)
          })
        }
      } catch {
        if (!cancelled) setBoundaryStatus('error')
      }

      // 3. Level 4 (Kecamatan 10.1-12.1: amber) & Level 5 (Zoom dekat >= 12.1: hijau) - fill + mesh garis tunggal + highlight
      try {
        const [kecData, kecLines] = await Promise.all([
          fetchGeo(KECAMATAN_GEOJSON_URL),
          fetchGeo(KECAMATAN_LINES_URL),
        ])
        if (cancelled) return
        if (!map.getSource(kecamatanSourceId)) {
          map.addSource(kecamatanSourceId, { type: 'geojson', data: kecData, promoteId: 'kode_bps' })
          map.addSource(kecamatanLinesSourceId, { type: 'geojson', data: kecLines })

          map.addLayer({
            id: `${kecamatanSourceId}-fill`,
            type: 'fill',
            source: kecamatanSourceId,
            minzoom: 10.05,
            paint: {
              'fill-color': ['step', ['zoom'], cTok.fill, 12.1, cTok.subDataFill],
              'fill-opacity': [
                'interpolate',
                ['linear'],
                ['zoom'],
                10.05, [
                  'case',
                  ['boolean', ['feature-state', 'hover'], false], cTok.fillOpacity.hover,
                  ['boolean', ['feature-state', 'selected'], false], cTok.fillOpacity.selected,
                  cTok.fillOpacity.base,
                ],
                12.0, [
                  'case',
                  ['boolean', ['feature-state', 'hover'], false], cTok.fillOpacity.selected,
                  ['boolean', ['feature-state', 'selected'], false], cTok.fillOpacity.selected,
                  cTok.fillOpacity.mid,
                ],
                12.2, [
                  'case',
                  ['boolean', ['feature-state', 'hover'], false], cTok.fillOpacity.selected,
                  ['boolean', ['feature-state', 'selected'], false], cTok.fillOpacity.selected,
                  cTok.fillOpacity.subData,
                ],
                16.0, [
                  'case',
                  ['boolean', ['feature-state', 'hover'], false], 0.16,
                  ['boolean', ['feature-state', 'selected'], false], 0.14,
                  cTok.fillOpacity.deep,
                ],
              ],
            },
          })

          map.addLayer({
            id: `${kecamatanSourceId}-mesh`,
            type: 'line',
            source: kecamatanLinesSourceId,
            minzoom: 10.05,
            layout: { 'line-join': 'round', 'line-cap': 'round' },
            paint: {
              'line-color': ['step', ['zoom'], cTok.line, 12.1, cTok.subDataLine],
              'line-opacity': ['interpolate', ['linear'], ['zoom'], 10.05, 0.86, 12.1, 0.78, 16.0, 0.65],
              'line-width': [
                'interpolate',
                ['linear'],
                ['zoom'],
                cTok.lineWidth.minZoom, cTok.lineWidth.minWidth,
                cTok.lineWidth.midZoom, cTok.lineWidth.midWidth,
                cTok.lineWidth.maxZoom, cTok.lineWidth.maxWidth,
              ],
            },
          })

          map.addLayer({
            id: `${kecamatanSourceId}-highlight`,
            type: 'line',
            source: kecamatanSourceId,
            minzoom: 10.05,
            layout: { 'line-join': 'round', 'line-cap': 'round' },
            paint: {
              'line-color': ['step', ['zoom'], cTok.highlightLine, 12.1, cTok.subDataLine],
              'line-opacity': [
                'case',
                ['any', ['boolean', ['feature-state', 'hover'], false], ['boolean', ['feature-state', 'selected'], false]],
                0.96,
                0.0,
              ],
              'line-width': cTok.lineWidth.highlightWidth,
            },
          })

          bindPolygonHover(
            `${kecamatanSourceId}-fill`,
            kecamatanSourceId,
            ['kecamatan', 'desa'],
            (_kode, nama, lvl) => {
              if (lvl === 'desa' && activeZoomLevelRef.current === 'desa') {
                return {
                  levelLabel: 'Area Kecamatan',
                  name: nama,
                  hint: 'Pilih pin hijau Desa/Kelurahan di peta',
                  passive: true,
                }
              }
              return {
                levelLabel: 'Kecamatan',
                name: nama,
              }
            },
          )
          map.on('click', `${kecamatanSourceId}-fill`, (e) => {
            const lvl = zoomToHierarchyLevel(map.getZoom())
            if (lvl !== 'kecamatan' && lvl !== 'desa') return
            if (lvl === 'desa' && activeZoomLevelRef.current === 'desa') return
            const feature = e.features?.[0]
            const kode = String(feature?.properties?.kode_bps ?? '')
            const nama = String(feature?.properties?.nama ?? '')
            if (kode) onSelectRegionRef.current(kode, nama, true)
          })
        }
      } catch {
        if (!cancelled) setBoundaryStatus('error')
      }
    }

    const applyViewport = (target: MapViewport) => {
      if (lastViewportNonceRef.current === target.nonce) return
      lastViewportNonceRef.current = target.nonce
      if (target.center) {
        map.flyTo({
          center: target.center,
          zoom: target.zoom,
          pitch: is3DRef.current ? 52 : map.getPitch(),
          duration: 650,
          essential: true,
        })
      } else {
        map.easeTo({
          zoom: target.zoom,
          duration: 450,
          essential: true,
        })
      }
    }

    map.on('load', () => {
      mapLoadedRef.current = true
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
      if (viewportRef.current) {
        applyViewport(viewportRef.current)
      }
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
      mapLoadedRef.current = false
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
    if (!map || !mapLoadedRef.current) return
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
    if (!map || !viewport || !mapLoadedRef.current) return
    if (lastViewportNonceRef.current === viewport.nonce) return
    lastViewportNonceRef.current = viewport.nonce
    if (viewport.center) {
      map.flyTo({
        center: viewport.center,
        zoom: viewport.zoom,
        pitch: is3DRef.current ? 52 : map.getPitch(),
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
  }, [viewport])

  // Sync selected region polygon highlight (feature-state.selected) whenever activeKodeBps changes
  useEffect(() => {
    const map = mapRef.current
    if (!map) return
    const prev = selectedStateRef.current
    if (prev.source && prev.id) {
      try {
        map.setFeatureState({ source: prev.source, id: prev.id }, { selected: false })
      } catch {
        // ignore if source not yet loaded
      }
      selectedStateRef.current = { source: '', id: '' }
    }
    if (!activeKodeBps || activeKodeBps === '00' || activeKodeBps.startsWith('pulau:')) return
    const targetSource = activeKodeBps.length === 2
      ? provinsiSourceId
      : activeKodeBps.length === 4
        ? kabkotaSourceId
        : activeKodeBps.length === 6
          ? kecamatanSourceId
          : ''
    if (!targetSource || !map.getSource(targetSource)) return
    try {
      map.setFeatureState({ source: targetSource, id: activeKodeBps }, { selected: true })
      selectedStateRef.current = { source: targetSource, id: activeKodeBps }
    } catch {
      // ignore if feature not in source
    }
  }, [activeKodeBps, boundaryStatus])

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
      const hasPriority = pin.priorityFindings > 0
      element.className = `live-marker level-${pin.level} ${isActive ? 'active' : ''} ${hasPriority ? 'has-priority' : ''}`
      element.type = 'button'
      element.ariaLabel = `${pin.levelLabel} ${pin.name} (${pin.projectCount} proyek${hasPriority ? `, ${pin.priorityFindings} temuan prioritas` : ''})`
      element.title = `${pin.name} · ${pin.projectCount} proyek · ${pin.budgetLabel}${hasPriority ? ` · ${pin.priorityFindings} temuan prioritas` : ''}`

      const labelSpan = document.createElement('span')
      labelSpan.className = 'marker-pill-label'
      labelSpan.textContent = pin.level === 'pulau'
        ? pin.name
        : pin.level === 'nasional'
          ? (pin.projectCount > 0 ? `${pin.name} (${pin.projectCount} Pusat)` : pin.name)
          : (pin.projectCount > 0 ? `${pin.name} (${pin.projectCount})` : pin.name)
      element.appendChild(labelSpan)

      if (hasPriority) {
        const badgeSpan = document.createElement('span')
        badgeSpan.className = 'marker-priority-badge'
        badgeSpan.textContent = `! ${pin.priorityFindings}`
        element.appendChild(badgeSpan)
      }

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
        if (stats) {
          stats.textContent = `${pin.projectCount.toLocaleString('id-ID')} proyek · ${pin.budgetLabel}${pin.priorityFindings > 0 ? ` · ${pin.priorityFindings} temuan prioritas` : ''}`
        }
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
      {!onHoverChange && hoverInfo && (
        <div className="map-hover-pill" aria-live="polite">
          <span>{hoverInfo.levelLabel}</span>
          <strong>{hoverInfo.name}</strong>
          <small>{hoverInfo.hint ?? 'Klik untuk buka data'}</small>
        </div>
      )}
      {boundaryStatus === 'waiting' && (
        <div className="map-boundary-status" role="status">
          Memuat batas wilayah...
        </div>
      )}
      {boundaryStatus === 'error' && (
        <div className="map-boundary-status error" role="alert">
          <span>Batas wilayah gagal dimuat.</span>
          <button
            type="button"
            onClick={() => {
              setBoundaryStatus('waiting')
              setAttempt((value) => value + 1)
            }}
          >
            Coba lagi
          </button>
        </div>
      )}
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
