// Shared pieces for collection routes (STEP 13). Values match the backend enums RouteStatus
// and RouteStopStatus. Distances and times shown here are ESTIMATES from the server
// (straight-line distance × road factor at an average speed), not real roads or traffic.
import L from 'leaflet'
import { useEffect, useMemo, useRef, useState } from 'react'
import { AttributionControl, CircleMarker, MapContainer, Marker, Polyline, TileLayer, Tooltip, useMap } from 'react-leaflet'
import { useAuth } from '../../auth'
import { useNotifications } from '../../notifications'
import MapBoundary from '../map/MapBoundary'
import { BANGLADESH_CENTER, BANGLADESH_ZOOM, STREET_ZOOM, TILE_ATTRIBUTION, TILE_URL } from '../map/mapKit'

const TZ = 'Asia/Dhaka'

export const ROUTE_STATUSES = [
  ['draft', 'Draft'],
  ['assigned', 'Assigned'],
  ['in_progress', 'In progress'],
  ['completed', 'Completed'],
  ['cancelled', 'Cancelled'],
]

const tone = {
  draft: 'bg-[#E4E3F1] text-[#433E7A]',
  assigned: 'bg-[#E3EED8] text-[#2F6B2A]',
  in_progress: 'bg-[#F8E5CF] text-[#8A4B0F]',
  completed: 'bg-forest text-white',
  cancelled: 'bg-ink/[0.08] text-ink/70',
  pending: 'bg-ink/[0.06] text-ink/75',
  arrived: 'bg-[#F8E5CF] text-[#8A4B0F]',
  done: 'bg-forest text-white',
  skipped: 'bg-red-50 text-red-800 ring-1 ring-red-200',
}

export function RouteBadge({ status, label }) {
  return <span className={`inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-semibold ${tone[status] ?? tone.pending}`}>{label ?? status}</span>
}

/** "08:15" in Dhaka time. */
export const fmtTime = (iso) => (iso ? new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: TZ }) : '–')
export const fmtKm = (km) => (km == null ? '–' : `${Number(km).toFixed(km < 10 ? 1 : 0)} km`)
export const fmtMinutes = (min) => (min == null ? '–' : min < 60 ? `${min} min` : `${Math.floor(min / 60)} h ${min % 60} min`)

/** Today in Dhaka as Y-m-d (service dates are Dhaka dates). */
export const dhakaToday = (days = 0) => {
  const d = new Date(Date.now() + days * 86400000)
  return new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' }).format(d)
}

/** All validation messages of an error (the API lists every failing pickup on assignment). */
export const allErrors = (err) => {
  const list = Object.entries(err?.fields || {})
    .filter(([k]) => k !== 'stops')
    .map(([, v]) => v)
  const summary = err?.fields?.stops
  return [...(summary ? [summary] : []), ...list].length ? [...(summary ? [summary] : []), ...list] : [err?.message || 'Something went wrong.']
}

/**
 * Calls `fn` now and every `ms` while `enabled`, and pauses while the tab is hidden
 * (no polling in the background). Resumes with a fresh call when the tab is shown again.
 */
export function usePolling(fn, ms, enabled = true) {
  const saved = useRef(fn)
  saved.current = fn
  useEffect(() => {
    if (!enabled) return
    let timer = null
    const tick = () => {
      if (document.visibilityState === 'visible') saved.current()
    }
    const start = () => {
      clearInterval(timer)
      timer = setInterval(tick, ms)
    }
    const onVisibility = () => {
      if (document.visibilityState === 'visible') {
        saved.current()
        start()
      } else clearInterval(timer)
    }
    start()
    document.addEventListener('visibilitychange', onVisibility)
    return () => {
      clearInterval(timer)
      document.removeEventListener('visibilitychange', onVisibility)
    }
  }, [ms, enabled])
}

/**
 * Live routes over WebSockets. `channel`: 'staff' (private `collection-routes`, every route)
 * or 'me' (the signed-in user's own channel: a collector's own route, a resident's pickups).
 * `event`: 'route.changed' or 'pickup.tracking'. `live` tells whether the WebSocket is
 * connected, so pages can fall back to polling only while it is down.
 */
export function useRouteLive(event, onEvent, { channel = 'staff' } = {}) {
  const { echo, status } = useNotifications()
  const { user } = useAuth()
  const ref = useRef(onEvent)
  ref.current = onEvent
  useEffect(() => {
    if (!echo || !user) return undefined
    const handler = (e) => ref.current(e)
    const ch = echo.private(channel === 'staff' ? 'collection-routes' : `users.${user.id}`)
    ch.listen(`.${event}`, handler)
    return () => ch.stopListening(`.${event}`, handler)
  }, [echo, user, channel, event])
  return { live: status === 'connected' }
}

/** Re-renders every `ms` so "not updated recently" appears on time without any request. */
export function useTick(ms = 30000) {
  const [, setT] = useState(0)
  useEffect(() => {
    const t = setInterval(() => setT((x) => x + 1), ms)
    return () => clearInterval(t)
  }, [ms])
}

/** Stale when the last position is older than 3 minutes (the server's rule), from the browser clock. */
export const isStale = (position) => !position || Date.now() - new Date(position.recorded_at).getTime() > 3 * 60000

// ------------------------------------------------------------------- map

// STEP 16: a bin stop is a square with "B" (pickups are round), so they differ without colour.
const numberIcon = (n, status, next, type = 'pickup') =>
  L.divIcon({
    className: 'eco-pin',
    html: `<span style="display:grid;place-items:center;width:28px;height:28px;border-radius:${type === 'bin' ? '6px' : '9999px'};font:700 12px/1 system-ui;color:#fff;border:2px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.35);background:${
      status === 'done' ? '#1F4A2E' : status === 'skipped' ? '#B42318' : next ? '#E9A23B' : type === 'bin' ? '#1E5B6E' : '#5C8A4E'
    }${next ? ';outline:3px solid rgba(233,162,59,.45)' : ''}">${type === 'bin' ? `B${n}` : n}</span>`,
    iconSize: [28, 28],
    iconAnchor: [14, 14],
  })

const pointIcon = (label) =>
  L.divIcon({
    className: 'eco-pin',
    html: `<span style="display:grid;place-items:center;width:26px;height:26px;border-radius:6px;font:700 11px/1 system-ui;color:#fff;background:#1C2A20;border:2px solid #fff">${label}</span>`,
    iconSize: [26, 26],
    iconAnchor: [13, 13],
  })

function Frame({ points }) {
  const map = useMap()
  const key = points.map((p) => p.join(',')).join('|')
  useEffect(() => {
    map.invalidateSize()
    if (points.length === 1) map.setView(points[0], STREET_ZOOM - 1, { animate: false })
    else if (points.length > 1) map.fitBounds(points, { padding: [30, 30], maxZoom: STREET_ZOOM - 1, animate: false })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key, map])
  return null
}

/**
 * Stops as numbered pins, joined in order (a straight line between stops: the estimate, not
 * the road), with the start (S) and end (E) points. `live` adds the collector's position
 * (staff only); `nextId` highlights the next stop.
 */
export function RouteMap({ stops, start, end, live, nextId, className = 'h-full w-full' }) {
  const located = useMemo(() => stops.filter((s) => s.latitude != null), [stops])
  const line = useMemo(
    () => [...(start ? [[start.latitude, start.longitude]] : []), ...located.map((s) => [s.latitude, s.longitude]), ...(end ? [[end.latitude, end.longitude]] : [])],
    [located, start, end],
  )
  const framed = useMemo(() => [...line, ...(live ? [[live.latitude, live.longitude]] : [])], [line, live])

  return (
    <MapBoundary>
      <MapContainer attributionControl={false} center={BANGLADESH_CENTER} zoom={BANGLADESH_ZOOM} scrollWheelZoom={false} className={className}>
        <TileLayer url={TILE_URL} attribution={TILE_ATTRIBUTION} />
        <AttributionControl position="bottomright" prefix={false} />
        <Frame points={framed} />
        {line.length > 1 && <Polyline positions={line} pathOptions={{ color: '#1F4A2E', weight: 3, opacity: 0.55, dashArray: '6 6' }} />}
        {start && (
          <Marker position={[start.latitude, start.longitude]} icon={pointIcon('S')} title={`Start: ${start.label ?? ''}`}>
            <Tooltip direction="top">Start{start.label ? `: ${start.label}` : ''}</Tooltip>
          </Marker>
        )}
        {end && (
          <Marker position={[end.latitude, end.longitude]} icon={pointIcon('E')} title={`End: ${end.label ?? ''}`}>
            <Tooltip direction="top">End{end.label ? `: ${end.label}` : ''}</Tooltip>
          </Marker>
        )}
        {located.map((s) => (
          <Marker key={s.id} position={[s.latitude, s.longitude]} icon={numberIcon(s.position, s.status, s.id === nextId, s.stop_type)} title={s.stop_type === 'bin' ? `Bin stop ${s.position}` : `Stop ${s.position}`}>
            <Tooltip direction="top" offset={[0, -12]}>
              {s.position}. {s.stop_type === 'bin' ? `Bin ${s.bin?.bin_code ?? ''}` : s.pickup?.request_code} · {s.status_label}
            </Tooltip>
          </Marker>
        ))}
        {live && (
          <CircleMarker center={[live.latitude, live.longitude]} radius={9} pathOptions={{ color: '#fff', weight: 3, fillColor: live.stale ? '#8C8C8C' : '#2563EB', fillOpacity: 1 }}>
            <Tooltip direction="top">Collector · {live.stale ? 'not updated recently' : 'live'} · {fmtTime(live.recorded_at)}</Tooltip>
          </CircleMarker>
        )}
      </MapContainer>
    </MapBoundary>
  )
}

// ------------------------------------------------------------- stop list

/**
 * Ordered stops. Drag to reorder (mouse) or use the up / down buttons (keyboard, touch).
 * `isLocked(stop)` keeps a stop in place (finished stops on a route in progress). Stops
 * without a location always stay last. `onChange(ids)` gets the new order; `onRemove(id)`
 * shows a remove button.
 */
export function StopList({ stops, editable, isLocked = () => false, onChange, onRemove, render }) {
  const [dragId, setDragId] = useState(null)
  const movable = (s) => editable && !isLocked(s) && !s.location_missing

  const move = (from, to) => {
    if (to < 0 || to >= stops.length || from === to) return
    const target = stops[to]
    if (!movable(stops[from]) || isLocked(target) || target.location_missing) return
    const ids = stops.map((s) => s.id)
    const [id] = ids.splice(from, 1)
    ids.splice(to, 0, id)
    onChange(ids)
  }

  return (
    <ol className="space-y-2" aria-label="Stops in order">
      {stops.map((s, i) => (
        <li
          key={s.id}
          draggable={movable(s)}
          onDragStart={(e) => {
            setDragId(s.id)
            e.dataTransfer.effectAllowed = 'move'
          }}
          onDragOver={(e) => movable(s) && dragId && e.preventDefault()}
          onDrop={(e) => {
            e.preventDefault()
            const from = stops.findIndex((x) => x.id === dragId)
            setDragId(null)
            if (from >= 0) move(from, i)
          }}
          onDragEnd={() => setDragId(null)}
          className={`flex items-start gap-3 rounded-xl bg-white/80 p-3 ring-1 transition ${dragId === s.id ? 'opacity-50 ring-forest' : 'ring-ink/10'} ${movable(s) ? 'cursor-grab' : ''}`}
        >
          <span
            className={`grid h-7 w-7 shrink-0 place-items-center text-xs font-bold text-white ${s.stop_type === 'bin' ? 'rounded-md' : 'rounded-full'} ${
              s.status === 'done' ? 'bg-forest' : s.status === 'skipped' ? 'bg-red-700' : s.location_missing ? 'bg-ink/40' : s.stop_type === 'bin' ? 'bg-[#1E5B6E]' : 'bg-[#5C8A4E]'
            }`}
            aria-hidden="true"
          >
            {s.stop_type === 'bin' ? `B${s.position}` : s.position}
          </span>
          <div className="min-w-0 flex-1">{render(s)}</div>
          {editable && (
            <div className="flex shrink-0 flex-col gap-1">
              <button type="button" onClick={() => move(i, i - 1)} disabled={!movable(s) || i === 0} className="rounded-md px-2 py-0.5 text-xs ring-1 ring-ink/15 hover:bg-sage-50 disabled:opacity-30" aria-label={`Move stop ${s.position} up`}>
                ↑
              </button>
              <button type="button" onClick={() => move(i, i + 1)} disabled={!movable(s) || i === stops.length - 1} className="rounded-md px-2 py-0.5 text-xs ring-1 ring-ink/15 hover:bg-sage-50 disabled:opacity-30" aria-label={`Move stop ${s.position} down`}>
                ↓
              </button>
              {onRemove && !isLocked(s) && (
                <button type="button" onClick={() => onRemove(s.id)} className="rounded-md px-2 py-0.5 text-[11px] text-red-700 ring-1 ring-red-200 hover:bg-red-50" aria-label={`Remove stop ${s.position}`}>
                  ✕
                </button>
              )}
            </div>
          )}
        </li>
      ))}
    </ol>
  )
}

/** STEP 16: a bin stop: empty a smart bin (its task), clearly not a pickup. */
export function BinStopSummary({ stop }) {
  const b = stop.bin
  const t = stop.task
  return (
    <div className="text-sm">
      <p className="flex flex-wrap items-center gap-2">
        <span className="rounded-md bg-[#DCEBF0] px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide text-[#1E5B6E]">🗑 Bin stop</span>
        <span className="font-semibold">{b?.bin_code}</span>
        <RouteBadge status={stop.status} label={stop.status_label} />
        {t?.priority === 'urgent' && <span className="rounded-full bg-red-50 px-2 py-0.5 text-[11px] font-semibold text-red-800 ring-1 ring-red-300">⚠ Urgent</span>}
      </p>
      <p className="text-xs text-ink/65">
        {b?.name ? `${b.name} · ` : ''}
        {b?.location_text}
      </p>
      <p className="text-xs text-ink/60">
        {[t?.task_code, b?.category, b?.fill_percentage != null && `last level ${b.fill_percentage}%`, t?.estimated_load_kg != null && `about ${Math.round(t.estimated_load_kg)} kg (estimate)`].filter(Boolean).join(' · ')}
        {stop.planned_arrival_at && ` · arrive ≈ ${fmtTime(stop.planned_arrival_at)}`}
      </p>
      {stop.skip_reason && <p className="mt-1 text-xs text-red-800">Not emptied: {stop.skip_reason}</p>}
    </div>
  )
}

/** A short line about one pickup on a stop: code, slot, address, waste. */
export function StopSummary({ stop, staff = false }) {
  if (stop.stop_type === 'bin') return <BinStopSummary stop={stop} />
  const p = stop.pickup
  return (
    <div className="text-sm">
      <p className="flex flex-wrap items-center gap-2">
        <span className="font-semibold">{p?.request_code}</span>
        <RouteBadge status={stop.status} label={stop.status_label} />
        {stop.location_missing && <span className="rounded-full bg-[#FCEFD9] px-2 py-0.5 text-[11px] font-semibold text-[#6E3B08]">Location missing</span>}
      </p>
      <p className="text-xs text-ink/65">
        {p?.address?.formatted_address}
        {p?.time_slot && ` · ${p.time_slot.name} ${p.time_slot.window}`}
      </p>
      <p className="text-xs text-ink/60">
        {[p?.category?.name, p?.estimated_quantity != null && `about ${p.estimated_quantity} ${p.quantity_unit}`].filter(Boolean).join(' · ')}
        {stop.planned_arrival_at && ` · arrive ≈ ${fmtTime(stop.planned_arrival_at)}`}
        {stop.arrived_at && ` · arrived ${fmtTime(stop.arrived_at)}`}
        {staff && p?.resident?.name && ` · ${p.resident.name}`}
      </p>
      {stop.skip_reason && <p className="mt-1 text-xs text-red-800">Skipped: {stop.skip_reason}</p>}
    </div>
  )
}

export function ProgressBar({ progress }) {
  if (!progress) return null
  return (
    <div>
      <div className="h-2 overflow-hidden rounded-full bg-ink/10" role="progressbar" aria-valuenow={progress.percent} aria-valuemin={0} aria-valuemax={100} aria-label="Route progress">
        <div className="h-full rounded-full bg-forest transition-all" style={{ width: `${progress.percent}%` }} />
      </div>
      <p className="mt-1.5 text-xs text-ink/65">
        {progress.done} done · {progress.skipped} skipped · {progress.left} left · {progress.percent}%
        {progress.delay_minutes > 0 && <span className="font-semibold text-[#8A4B0F]"> · about {progress.delay_minutes} min behind plan</span>}
      </p>
    </div>
  )
}
