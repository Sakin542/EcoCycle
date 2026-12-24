// Shared pieces for smart bins (STEP 14). Values match the backend enums BinType,
// BinCondition, SmartBinStatus, BinProblemType, BinMaintenanceType. People enter every
// value; there are no sensors. Conditions always show an icon and text, never colour alone.
import L from 'leaflet'
import { useEffect, useMemo, useRef, useState } from 'react'
import { AttributionControl, MapContainer, Marker, TileLayer, Tooltip, useMap } from 'react-leaflet'
import { useAuth } from '../../auth'
import { useNotifications } from '../../notifications'
import MapBoundary from '../map/MapBoundary'
import { BANGLADESH_CENTER, BANGLADESH_ZOOM, STREET_ZOOM, TILE_ATTRIBUTION, TILE_URL } from '../map/mapKit'

const TZ = 'Asia/Dhaka'

export const BIN_TYPES = [
  ['street', 'Street bin'],
  ['household', 'Household bin'],
  ['community', 'Community bin'],
  ['commercial', 'Commercial bin'],
  ['underground', 'Underground bin'],
  ['recycling_station', 'Recycling station'],
]

export const BIN_STATUSES = [
  ['active', 'Active'],
  ['full', 'Full'],
  ['maintenance', 'In maintenance'],
  ['inactive', 'Inactive'],
]

export const PROBLEM_TYPES = [
  ['damaged', 'Damaged'],
  ['blocked', 'Blocked'],
  ['lid_broken', 'Lid broken'],
  ['overflowing', 'Overflowing'],
  ['other', 'Other'],
]

export const MAINTENANCE_TYPES = [
  ['cleaning', 'Cleaning'],
  ['repair', 'Repair'],
  ['relocation', 'Relocation'],
  ['replacement', 'Replacement'],
  ['inspection', 'Inspection'],
  ['other', 'Other'],
]

/** label, icon (a text glyph, read by screen readers through the label), tone. */
export const CONDITIONS = {
  normal: { label: 'Normal', icon: '✓', tone: 'bg-[#E3EED8] text-[#2F6B2A] ring-[#2F6B2A]/25', fill: '#3F8A4A' },
  almost_full: { label: 'Almost full', icon: '◔', tone: 'bg-[#FCEFD9] text-[#6E3B08] ring-[#E9A23B]/50', fill: '#C98A1F' },
  full: { label: 'Full', icon: '◕', tone: 'bg-[#F8E5CF] text-[#8A4B0F] ring-[#8A4B0F]/30', fill: '#B5651D' },
  overflowing: { label: 'Overflowing', icon: '⚠', tone: 'bg-red-50 text-red-800 ring-red-300', fill: '#B42318' },
}

export function ConditionBadge({ condition, size = 'sm' }) {
  const c = CONDITIONS[condition] ?? CONDITIONS.normal
  return (
    <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full font-semibold ring-1 ${c.tone} ${size === 'lg' ? 'px-3 py-1.5 text-sm' : 'px-2.5 py-1 text-[11px]'}`}>
      <span aria-hidden="true">{c.icon}</span>
      {c.label}
    </span>
  )
}

const statusTone = {
  active: 'bg-ink/[0.06] text-ink/75',
  full: 'bg-[#F8E5CF] text-[#8A4B0F]',
  maintenance: 'bg-[#DCEBF0] text-[#1E5B6E]',
  inactive: 'bg-ink/[0.08] text-ink/55',
}

export function BinStatusBadge({ status, label }) {
  return <span className={`inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-semibold ${statusTone[status] ?? statusTone.active}`}>{label ?? BIN_STATUSES.find(([v]) => v === status)?.[1] ?? status}</span>
}

/** "12:40, 4 Jan" in Dhaka time; relative for recent ones. */
export function fmtWhen(iso) {
  if (!iso) return null
  const d = new Date(iso)
  const mins = Math.round((Date.now() - d.getTime()) / 60000)
  if (mins >= 0 && mins < 1) return 'just now'
  if (mins >= 0 && mins < 60) return `${mins} min ago`
  return d.toLocaleString('en-GB', { hour: '2-digit', minute: '2-digit', day: 'numeric', month: 'short', timeZone: TZ })
}

/** "Last updated …" or "No reading yet". */
export function LastUpdated({ bin, className = 'text-xs text-ink/60' }) {
  return <p className={className}>{bin.last_reading_at ? `Last updated ${fmtWhen(bin.last_reading_at)}` : 'No reading yet'}</p>
}

/** The fill level as a bar with the number in text (no reading: an empty, dashed bar). */
export function LevelBar({ bin, large = false }) {
  const level = bin.fill_percentage
  const c = CONDITIONS[bin.condition] ?? CONDITIONS.normal
  return (
    <div className="flex items-center gap-2">
      <div
        className={`flex-1 overflow-hidden rounded-full bg-ink/10 ${large ? 'h-4' : 'h-2'} ${level == null ? 'border border-dashed border-ink/25 bg-transparent' : ''}`}
        role="meter"
        aria-label="Fill level"
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={level ?? undefined}
        aria-valuetext={level == null ? 'No reading yet' : `${level}% full`}
      >
        {level != null && <div className="h-full rounded-full transition-all duration-500" style={{ width: `${Math.max(level, 2)}%`, background: c.fill }} />}
      </div>
      <span className={`shrink-0 tabular-nums font-semibold text-ink ${large ? 'text-lg' : 'text-xs'}`}>{level == null ? '–' : `${level}%`}</span>
    </div>
  )
}

/**
 * Live updates (STEP 14): `onChange(event)` for every `smart-bin.changed` on the private
 * `smart-bins` channel. `event.bin` is a small snapshot (level, status, condition, last
 * reading) for patching a list at once; detail pages reload what they show. Bunched (250 ms).
 */
export function useBinLive(onChange, enabled = true) {
  const { echo } = useNotifications()
  const { user } = useAuth()
  const ref = useRef(onChange)
  ref.current = onChange

  useEffect(() => {
    if (!echo || !user || !enabled) return undefined
    const queue = []
    let timer
    const handler = (e) => {
      queue.push(e)
      clearTimeout(timer)
      timer = setTimeout(() => queue.splice(0).forEach((x) => ref.current(x)), 250)
    }
    const channel = echo.private('smart-bins')
    channel.listen('.smart-bin.changed', handler)
    return () => {
      clearTimeout(timer)
      channel.stopListening('.smart-bin.changed', handler)
    }
  }, [echo, user, enabled])
}

/** Merge a live snapshot into a list of bins (unknown bins are ignored). */
export const patchBins = (list, e) => list?.map((b) => (b.id === e.bin_id && e.bin ? { ...b, ...e.bin } : b)) ?? list

// ------------------------------------------------------------------ chart

/**
 * Fill level over time: one series (no legend), a 2px line in one hue, recessive grid, the
 * almost-full / full / overflowing limits as labelled reference lines, a crosshair tooltip on
 * hover. The history table below it is the accessible table view.
 */
export function FillHistoryChart({ readings, limits = { almost_full: 80, full: 95 }, height = 220 }) {
  const wrap = useRef(null)
  const [width, setWidth] = useState(640)
  const [hover, setHover] = useState(null)
  useEffect(() => {
    if (!wrap.current) return undefined
    const ro = new ResizeObserver(([e]) => setWidth(Math.max(280, e.contentRect.width)))
    ro.observe(wrap.current)
    return () => ro.disconnect()
  }, [])

  const points = useMemo(() => [...readings].sort((a, b) => new Date(a.recorded_at) - new Date(b.recorded_at)), [readings])
  if (points.length === 0) return <p className="grid h-[160px] place-items-center rounded-xl bg-ink/[0.03] text-sm text-ink/60">No readings in this period.</p>

  const pad = { l: 36, r: 12, t: 12, b: 26 }
  const w = width - pad.l - pad.r
  const h = height - pad.t - pad.b
  const t0 = new Date(points[0].recorded_at).getTime()
  const t1 = Math.max(new Date(points[points.length - 1].recorded_at).getTime(), t0 + 60000)
  const x = (iso) => pad.l + ((new Date(iso).getTime() - t0) / (t1 - t0)) * w
  const y = (v) => pad.t + h - (v / 100) * h
  const path = points.map((p, i) => `${i ? 'L' : 'M'}${x(p.recorded_at).toFixed(1)},${y(p.fill_percentage).toFixed(1)}`).join(' ')
  const ticks = [0, 1, 2, 3].map((i) => t0 + ((t1 - t0) * i) / 3)

  const onMove = (e) => {
    const box = e.currentTarget.getBoundingClientRect()
    const px = e.clientX - box.left
    let best = null
    for (const p of points) if (!best || Math.abs(x(p.recorded_at) - px) < Math.abs(x(best.recorded_at) - px)) best = p
    setHover(best)
  }

  return (
    <div ref={wrap} className="relative w-full">
      <svg width={width} height={height} role="img" aria-label={`Fill level over time, ${points.length} readings`} onMouseMove={onMove} onMouseLeave={() => setHover(null)} className="block touch-none">
        {[0, 25, 50, 75, 100].map((v) => (
          <g key={v}>
            <line x1={pad.l} x2={pad.l + w} y1={y(v)} y2={y(v)} stroke="#1C2A20" strokeOpacity="0.08" />
            <text x={pad.l - 6} y={y(v) + 3} textAnchor="end" fontSize="10" fill="#1C2A20" fillOpacity="0.55">
              {v}%
            </text>
          </g>
        ))}
        {[
          [limits.almost_full, 'Almost full'],
          [limits.full, 'Full'],
        ].map(([v, label]) => (
          <g key={label}>
            <line x1={pad.l} x2={pad.l + w} y1={y(v)} y2={y(v)} stroke="#8A4B0F" strokeOpacity="0.45" strokeDasharray="4 4" />
            <text x={pad.l + w} y={y(v) - 3} textAnchor="end" fontSize="10" fill="#6E3B08">
              {label} {v}%
            </text>
          </g>
        ))}
        {ticks.map((t) => (
          <text key={t} x={pad.l + ((t - t0) / (t1 - t0)) * w} y={height - 8} textAnchor="middle" fontSize="10" fill="#1C2A20" fillOpacity="0.55">
            {new Date(t).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: TZ })}
          </text>
        ))}
        <path d={path} fill="none" stroke="#1F4A2E" strokeWidth="2" strokeLinejoin="round" strokeLinecap="round" />
        {points.length <= 60 && points.map((p) => <circle key={p.id} cx={x(p.recorded_at)} cy={y(p.fill_percentage)} r={p.source === 'emptied' ? 4 : 2.5} fill={p.source === 'emptied' ? '#FBFAF5' : '#1F4A2E'} stroke="#1F4A2E" strokeWidth="1.5" />)}
        {hover && (
          <g pointerEvents="none">
            <line x1={x(hover.recorded_at)} x2={x(hover.recorded_at)} y1={pad.t} y2={pad.t + h} stroke="#1C2A20" strokeOpacity="0.3" />
            <circle cx={x(hover.recorded_at)} cy={y(hover.fill_percentage)} r="5" fill="#1F4A2E" stroke="#FBFAF5" strokeWidth="2" />
          </g>
        )}
      </svg>
      {hover && (
        <div className="pointer-events-none absolute top-1 rounded-lg bg-ink px-2.5 py-1.5 text-[11px] text-white shadow-lg" style={{ left: Math.min(Math.max(x(hover.recorded_at) - 70, 0), width - 150) }}>
          <b>{hover.fill_percentage}%</b> · {fmtWhen(hover.recorded_at)}
          <br />
          {hover.source === 'emptied' ? 'Emptied' : 'Entered'} by {hover.recorded_by ?? 'System'}
        </div>
      )}
      <p className="mt-1 text-[11px] text-ink/55">Hollow dots: marked as emptied.</p>
    </div>
  )
}

// -------------------------------------------------------------------- map

const binIcon = (bin, selected) => {
  const c = CONDITIONS[bin.condition] ?? CONDITIONS.normal
  const muted = bin.status === 'inactive' || bin.status === 'maintenance' || bin.archived
  // STEP 15 shapes, not colour alone: square = a report or problem waits; dashed ring = no recent update.
  const square = !muted && (bin.reported || bin.problem)
  const stale = !muted && (bin.freshness === 'no_recent_update' || bin.freshness === 'never_updated')
  const glyph = muted ? (bin.status === 'maintenance' ? '🔧' : '–') : square ? '!' : c.icon
  return L.divIcon({
    className: 'eco-pin',
    html: `<span style="display:grid;place-items:center;width:30px;height:30px;border-radius:${square ? '7px' : '9999px'};font:700 14px/1 system-ui;color:#fff;border:2px ${stale ? 'dashed #1f2937' : 'solid #fff'};box-shadow:0 1px 4px rgba(0,0,0,.35);background:${muted ? '#8C8C8C' : c.fill}${selected ? ';outline:3px solid rgba(34,160,69,.55)' : ''}">${glyph}</span>`,
    iconSize: [30, 30],
    iconAnchor: [15, 15],
  })
}

function Frame({ bins, focus }) {
  const map = useMap()
  const key = bins.map((b) => b.id).join(',')
  useEffect(() => {
    map.invalidateSize()
    if (focus) {
      map.setView([focus.latitude, focus.longitude], STREET_ZOOM, { animate: false })
      return
    }
    if (bins.length === 1) map.setView([bins[0].latitude, bins[0].longitude], STREET_ZOOM - 1, { animate: false })
    else if (bins.length > 1) map.fitBounds(bins.map((b) => [b.latitude, b.longitude]), { padding: [30, 30], maxZoom: STREET_ZOOM - 1, animate: false })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key, focus?.latitude, focus?.longitude, map])
  return null
}

/** Bins as pins showing their condition (icon + colour); grey = maintenance / inactive. */
export function BinsMap({ bins, selectedId, onSelect, focus, className = 'h-full w-full' }) {
  return (
    <MapBoundary>
      <MapContainer attributionControl={false} center={BANGLADESH_CENTER} zoom={BANGLADESH_ZOOM} scrollWheelZoom className={className}>
        <TileLayer url={TILE_URL} attribution={TILE_ATTRIBUTION} />
        <AttributionControl position="bottomright" prefix={false} />
        <Frame bins={bins} focus={focus} />
        {bins.map((b) => (
          <Marker key={b.id} position={[b.latitude, b.longitude]} icon={binIcon(b, b.id === selectedId)} eventHandlers={onSelect ? { click: () => onSelect(b.id) } : undefined} title={`${b.bin_code} · ${CONDITIONS[b.condition]?.label ?? ''}`}>
            <Tooltip direction="top" offset={[0, -14]}>
              {b.bin_code} · {b.fill_percentage === undefined ? '' : b.fill_percentage == null ? 'no reading yet · ' : `${b.fill_percentage}% · `}
              {CONDITIONS[b.condition]?.label}
              {b.freshness === 'no_recent_update' ? ' · no recent update' : b.freshness === 'never_updated' ? ' · never updated' : ''}
              {b.reported ? ' · reported, not confirmed' : ''}
            </Tooltip>
          </Marker>
        ))}
      </MapContainer>
    </MapBoundary>
  )
}
