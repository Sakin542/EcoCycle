import L from 'leaflet'
import { useEffect, useMemo, useRef, useState } from 'react'
import { Circle, CircleMarker, MapContainer, Marker, Polyline, TileLayer, Tooltip, useMap, useMapEvents } from 'react-leaflet'
import { Link } from 'react-router-dom'
import { isDemoMode, mapPoints } from '../../api'
import { useNotifications } from '../../notifications'
import MapBoundary from '../map/MapBoundary'
import { BANGLADESH_CENTER, BANGLADESH_ZOOM, TILE_URL } from '../map/mapKit'
import { fetchRoute, fmtDistance, fmtDuration, MODES } from '../map/routing'
import DIcon from './DashIcons'

// Live recycling map: real OpenStreetMap tiles, the user's position as it moves
// (browser geolocation), recycling centres and smart bins from the API, and bin
// fill levels pushed over the WebSocket (`recycling-map` channel).

const REFRESH_MS = 120_000 // full reload, in case a live update was missed

/** Straight-line distance in km. */
function km(a, b) {
  const rad = (d) => (d * Math.PI) / 180
  const dLat = rad(b.latitude - a.latitude)
  const dLng = rad(b.longitude - a.longitude)
  const h = Math.sin(dLat / 2) ** 2 + Math.cos(rad(a.latitude)) * Math.cos(rad(b.latitude)) * Math.sin(dLng / 2) ** 2
  return 6371 * 2 * Math.asin(Math.sqrt(h))
}

const fillTone = (p) => (p == null ? '#5C8A4E' : p >= 90 ? '#D64545' : p >= 70 ? '#E9A23B' : '#3FA34D')

function icon(point, selected) {
  const center = point.type === 'center'
  const fill = center ? '#14532D' : fillTone(point.fill_percentage)
  const inner = center
    ? '<path d="M13 19l-1.5-2.4 1.6-2.8M19 19h-3.2M16.3 12.4l1.6 2.7" stroke="#14532D" stroke-width="1.6" fill="none" stroke-linecap="round"/>'
    : `<circle cx="16" cy="16" r="2.8" fill="${fill}"/>`
  const ring = selected ? '<circle cx="16" cy="16" r="15" fill="none" stroke="#22A045" stroke-width="3" opacity=".5"/>' : ''
  return L.divIcon({
    className: 'eco-pin',
    html: `<svg width="32" height="42" viewBox="0 0 32 42" aria-hidden="true">${ring}<path d="M16 41c-1-4-12-15-12-25a12 12 0 1 1 24 0c0 10-11 21-12 25z" fill="${fill}" stroke="#fff" stroke-width="2"/><circle cx="16" cy="16" r="7" fill="#fff"/>${inner}</svg>`,
    iconSize: [32, 42],
    iconAnchor: [16, 41],
  })
}

/**
 * Frames the map: every place at first, then (once, when your position arrives) you and
 * the three nearest places. After that the user is free to pan and zoom.
 */
function Frame({ me, points, recenter }) {
  const map = useMap()
  const framed = useRef('none') // none | all | me
  useEffect(() => {
    if (points.length === 0 || framed.current === 'me') return
    if (!me && framed.current === 'all') return
    const bounds = me ? points.slice(0, 3).map((p) => [p.latitude, p.longitude]).concat([[me.latitude, me.longitude]]) : points.map((p) => [p.latitude, p.longitude])
    // Wait a frame so the container has its final size before fitting.
    const id = requestAnimationFrame(() => {
      map.invalidateSize()
      map.fitBounds(bounds, { padding: [40, 40], maxZoom: 15, animate: false })
    })
    framed.current = me ? 'me' : 'all'
    return () => cancelAnimationFrame(id)
  }, [map, me, points])
  useEffect(() => {
    if (recenter && me) map.setView([me.latitude, me.longitude], Math.max(map.getZoom(), 14))
  }, [recenter]) // eslint-disable-line react-hooks/exhaustive-deps
  return null
}

/** Taps on the map choose where the route starts (while directions are open). */
function PickStart({ enabled, onPick }) {
  useMapEvents({ click: (e) => enabled && onPick({ latitude: e.latlng.lat, longitude: e.latlng.lng }) })
  return null
}

/** Zooms to a new route once. */
function FitRoute({ coords }) {
  const map = useMap()
  useEffect(() => {
    if (coords?.length) map.fitBounds(coords, { padding: [36, 36], maxZoom: 17 })
  }, [coords, map])
  return null
}

export default function RecyclingMap({ height = 'h-[220px]', full = false }) {
  const { echo } = useNotifications()
  const [raw, setRaw] = useState(null)
  const [error, setError] = useState('')
  const [me, setMe] = useState(undefined) // undefined = asking, null = not available, else { latitude, longitude, accuracy }
  const [geoNote, setGeoNote] = useState('')
  const [selectedId, setSelectedId] = useState(null)
  const [recenter, setRecenter] = useState(0)

  // Directions on our own map.
  const [directionsOn, setDirectionsOn] = useState(false)
  const [mode, setMode] = useState('car')
  const [customStart, setCustomStart] = useState(null) // a point tapped on the map
  const [picking, setPicking] = useState(false) // waiting for a tap to set the start
  const [route, setRoute] = useState(null)
  const [routing, setRouting] = useState(false)
  const [routeError, setRouteError] = useState('')
  const [showSteps, setShowSteps] = useState(false)

  // Places, reloaded every 2 minutes.
  useEffect(() => {
    if (isDemoMode) return undefined
    const load = () => mapPoints().then((p) => (setRaw(p ?? []), setError(''))).catch((e) => setError(e.message))
    load()
    const id = setInterval(load, REFRESH_MS)
    return () => clearInterval(id)
  }, [])

  // Live bin fill levels.
  useEffect(() => {
    if (!echo) return undefined
    echo.channel('recycling-map').listen('.bin.updated', (u) => setRaw((list) => list?.map((p) => (p.id === u.id ? { ...p, ...u } : p)) ?? list))
    return () => echo.leaveChannel('recycling-map')
  }, [echo])

  // Your position, followed as you move.
  useEffect(() => {
    if (!navigator.geolocation) {
      setMe(null)
      setGeoNote('This browser cannot share your location.')
      return undefined
    }
    const id = navigator.geolocation.watchPosition(
      (pos) => {
        setMe({ latitude: pos.coords.latitude, longitude: pos.coords.longitude, accuracy: pos.coords.accuracy })
        setGeoNote('')
      },
      (err) => {
        setMe((m) => m ?? null)
        setGeoNote(err.code === 1 ? 'Allow location access to see distances and the nearest place.' : 'Your location is not available right now.')
      },
      { enableHighAccuracy: true, maximumAge: 15_000, timeout: 20_000 },
    )
    return () => navigator.geolocation.clearWatch(id)
  }, [])

  // Nearest first, as you move.
  const points = useMemo(() => {
    if (!raw) return []
    if (!me) return raw
    return raw.map((p) => ({ ...p, distance_km: km(me, p) })).sort((a, b) => a.distance_km - b.distance_km)
  }, [raw, me])
  const selected = points.find((p) => p.id === selectedId) ?? points[0]

  // The route starts at a tapped point, else at your position. Rounded (~100 m) so small
  // GPS jitter does not ask for a new route every few seconds.
  const start = customStart ?? me ?? null
  const startKey = start ? `${start.latitude.toFixed(3)},${start.longitude.toFixed(3)}` : ''

  useEffect(() => {
    if (!directionsOn || !selected) return undefined
    if (!start) {
      setPicking(true)
      setRoute(null)
      return undefined
    }
    const ctrl = new AbortController()
    setRouting(true)
    setRouteError('')
    fetchRoute(start, selected, mode, ctrl.signal)
      .then((r) => setRoute(r))
      .catch((e) => e.name !== 'AbortError' && (setRoute(null), setRouteError(e.message)))
      .finally(() => !ctrl.signal.aborted && setRouting(false))
    return () => ctrl.abort()
  }, [directionsOn, selected?.id, mode, startKey]) // eslint-disable-line react-hooks/exhaustive-deps

  const closeDirections = () => {
    setDirectionsOn(false)
    setRoute(null)
    setRouteError('')
    setPicking(false)
    setCustomStart(null)
    setShowSteps(false)
  }
  const osmLink = selected && start
    ? `https://www.openstreetmap.org/directions?engine=fossgis_osrm_${mode}&route=${start.latitude}%2C${start.longitude}%3B${selected.latitude}%2C${selected.longitude}`
    : null

  return (
    <div>
      <div className="flex items-center justify-between">
        <h2 className="flex items-center gap-3 font-serif text-[22px] text-forest">
          <DIcon name="pin" className="h-6 w-6" />
          Recycling Map
          {echo && (
            <span className="flex items-center gap-1 font-sans text-[11px] font-semibold text-[#2F6B2A]">
              <span className="h-1.5 w-1.5 animate-pulse rounded-full bg-[#3FA34D]" aria-hidden="true" /> Live
            </span>
          )}
        </h2>
        {full ? (
          me && (
            <button type="button" onClick={() => setRecenter((n) => n + 1)} className="text-xs font-medium text-forest hover:underline">
              Centre on me
            </button>
          )
        ) : (
          <Link to="/dashboard/recycling-map" className="text-xs font-medium text-forest hover:underline">
            View Map
          </Link>
        )}
      </div>

      <div className={`relative mt-4 ${height} overflow-hidden rounded-xl ring-1 ring-ink/10`}>
        {isDemoMode ? (
          <p className="grid h-full place-items-center bg-sage-50 p-4 text-center text-sm text-ink/65">The live map needs the EcoCycle API.</p>
        ) : error ? (
          <p className="grid h-full place-items-center bg-sage-50 p-4 text-center text-sm text-red-800">{error}</p>
        ) : (
          <MapBoundary>
            <MapContainer attributionControl={false} center={BANGLADESH_CENTER} zoom={BANGLADESH_ZOOM} scrollWheelZoom={full} className="h-full w-full">
              <TileLayer url={TILE_URL} />
              <Frame me={me} points={points} recenter={recenter} />
              <PickStart
                enabled={directionsOn && picking}
                onPick={(p) => {
                  setCustomStart(p)
                  setPicking(false)
                }}
              />
              {route && (
                <>
                  <FitRoute coords={route.coords} />
                  <Polyline positions={route.coords} pathOptions={{ color: '#ffffff', weight: 8, opacity: 0.9 }} />
                  <Polyline positions={route.coords} pathOptions={{ color: '#1F7A3A', weight: 5, opacity: 0.95 }} />
                </>
              )}
              {directionsOn && customStart && (
                <CircleMarker center={[customStart.latitude, customStart.longitude]} radius={8} pathOptions={{ color: '#fff', weight: 3, fillColor: '#E9A23B', fillOpacity: 1 }}>
                  <Tooltip direction="top">Start</Tooltip>
                </CircleMarker>
              )}
              {points.map((p) => (
                <Marker key={p.id} position={[p.latitude, p.longitude]} icon={icon(p, p.id === selected?.id)} eventHandlers={{ click: () => setSelectedId(p.id) }} title={p.name}>
                  <Tooltip direction="top" offset={[0, -38]}>
                    {p.name}
                    {p.type === 'bin' && p.fill_percentage != null ? ` · ${p.fill_percentage}% full` : ''}
                  </Tooltip>
                </Marker>
              ))}
              {me && (
                <>
                  {me.accuracy < 1500 && <Circle center={[me.latitude, me.longitude]} radius={me.accuracy} pathOptions={{ color: '#2E7BD6', weight: 1, fillOpacity: 0.12 }} />}
                  <CircleMarker center={[me.latitude, me.longitude]} radius={7} pathOptions={{ color: '#fff', weight: 3, fillColor: '#2E7BD6', fillOpacity: 1 }}>
                    <Tooltip direction="top">You are here</Tooltip>
                  </CircleMarker>
                </>
              )}
            </MapContainer>
          </MapBoundary>
        )}
        {raw === null && !error && !isDemoMode && <div className="pointer-events-none absolute inset-0 animate-pulse bg-ink/[0.04]" />}
        {directionsOn && picking && (
          <p className="pointer-events-none absolute inset-x-2 top-2 z-[500] rounded-lg bg-forest/90 px-3 py-2 text-center text-xs font-medium text-white shadow">
            Tap the map where you want to start
          </p>
        )}
      </div>

      <div className="relative z-[1] -mt-6 flex flex-col gap-3 px-2 sm:flex-row sm:items-end">
        {selected ? (
          <div key={selected.id} className="dash-pop flex min-w-0 flex-1 gap-3 rounded-xl bg-white p-3 shadow-card ring-1 ring-ink/10">
            <span className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-sage-100 text-forest">
              <DIcon name={selected.type === 'center' ? 'recycle' : 'bin'} />
            </span>
            <div className="min-w-0 flex-1">
              <p className="truncate text-sm font-semibold text-ink">{selected.name}</p>
              <p className="text-xs text-ink/60">
                {selected.distance_km != null ? `${selected.distance_km < 1 ? `${Math.round(selected.distance_km * 1000)} m` : `${selected.distance_km.toFixed(1)} km`} away` : selected.address || 'Location on the map'}
              </p>
              {selected.type === 'bin' && selected.fill_percentage != null && (
                <div className="mt-1 flex items-center gap-2" aria-label={`${selected.fill_percentage}% full`}>
                  <span className="h-1.5 w-24 overflow-hidden rounded-full bg-ink/10">
                    <span className="block h-full rounded-full transition-all duration-700" style={{ width: `${selected.fill_percentage}%`, background: fillTone(selected.fill_percentage) }} />
                  </span>
                  <span className="text-[11px] text-ink/60">{selected.fill_percentage}% full</span>
                </div>
              )}
              {!directionsOn ? (
                <button type="button" onClick={() => setDirectionsOn(true)} className="mt-1 inline-flex items-center gap-1 text-xs font-semibold text-forest hover:underline">
                  Get Directions <DIcon name="arrowRight" className="h-3.5 w-3.5" />
                </button>
              ) : (
                <div className="mt-2 space-y-2" aria-live="polite">
                  <div className="flex flex-wrap items-center gap-1" role="group" aria-label="Travel by">
                    {MODES.map(([value, label]) => (
                      <button
                        key={value}
                        type="button"
                        aria-pressed={mode === value}
                        onClick={() => setMode(value)}
                        className={`rounded-full px-2.5 py-1 text-[11px] font-semibold transition ${mode === value ? 'bg-forest text-white' : 'bg-sage-100 text-forest hover:bg-sage-200'}`}
                      >
                        {label}
                      </button>
                    ))}
                  </div>
                  {routing ? (
                    <p className="text-xs text-ink/60">Finding the best route…</p>
                  ) : routeError ? (
                    <p className="text-xs text-red-800">{routeError}</p>
                  ) : route ? (
                    <p className="text-sm font-semibold text-forest">
                      {fmtDuration(route.duration)} <span className="font-normal text-ink/60">· {fmtDistance(route.distance)}</span>
                    </p>
                  ) : picking ? (
                    <p className="text-xs text-ink/60">{me ? 'Tap the map to choose your start.' : 'Your location is off. Tap the map to choose where you start.'}</p>
                  ) : null}
                  <div className="flex flex-wrap gap-x-3 gap-y-1 text-[11px] font-semibold text-forest">
                    <button type="button" onClick={() => setPicking(true)} className="hover:underline">
                      Change start
                    </button>
                    {customStart && me && (
                      <button type="button" onClick={() => setCustomStart(null)} className="hover:underline">
                        Start from my location
                      </button>
                    )}
                    {route?.steps?.length > 0 && (
                      <button type="button" aria-expanded={showSteps} onClick={() => setShowSteps((v) => !v)} className="hover:underline">
                        {showSteps ? 'Hide steps' : `Steps (${route.steps.length})`}
                      </button>
                    )}
                    {osmLink && (
                      <a href={osmLink} target="_blank" rel="noreferrer" className="font-normal text-ink/55 hover:underline">
                        Open in OpenStreetMap
                      </a>
                    )}
                    <button type="button" onClick={closeDirections} className="text-ink/60 hover:underline">
                      Close
                    </button>
                  </div>
                  {showSteps && route && (
                    <ol className="max-h-48 space-y-1 overflow-y-auto rounded-lg bg-sage-50 p-2 text-xs text-ink/80">
                      {route.steps.map((st, i) => (
                        <li key={i} className="flex justify-between gap-3">
                          <span>
                            {i + 1}. {st.text}
                          </span>
                          {st.distance > 0 && <span className="shrink-0 text-ink/50">{fmtDistance(st.distance)}</span>}
                        </li>
                      ))}
                    </ol>
                  )}
                </div>
              )}
            </div>
          </div>
        ) : (
          <p className="flex-1 rounded-xl bg-white p-3 text-xs text-ink/60 shadow-card ring-1 ring-ink/10">{raw?.length === 0 ? 'No recycling places yet.' : 'Loading places…'}</p>
        )}
        <ul className="shrink-0 space-y-1.5 whitespace-nowrap rounded-xl bg-white p-3 text-xs text-ink/75 shadow-card ring-1 ring-ink/10">
          <li className="flex items-center gap-2">
            <DIcon name="recycle" className="h-4 w-4 text-forest" /> Recycling Center
          </li>
          <li className="flex items-center gap-2">
            <DIcon name="pin" className="h-4 w-4 text-forest" /> Collection Point
          </li>
          <li className="flex items-center gap-2">
            <span className="mx-0.5 h-3 w-3 rounded-full bg-[#2E7BD6] ring-2 ring-[#2E7BD6]/25" /> Your Location
          </li>
          {directionsOn && (
            <li className="flex items-center gap-2">
              <span className="mx-0.5 h-1 w-4 rounded-full bg-[#1F7A3A]" /> Route
            </li>
          )}
        </ul>
      </div>
      {geoNote && <p className="mt-2 px-2 text-[11px] text-ink/55">{geoNote}</p>}
    </div>
  )
}
