// STEP 17: shared pieces for the recycling center pages (resident, manager and admin).
// Status is always text + icon (never colour alone); star ratings work with the keyboard and
// screen readers; capacity bars are real meters with their numbers written out.
import L from 'leaflet'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { AttributionControl, MapContainer, Marker, TileLayer, Tooltip, useMap } from 'react-leaflet'
import { getBangladeshLocations, listWasteCategories } from '../../api'
import { Field, FormError, inputClass } from '../AuthLayout'
import LocationPicker from '../map/LocationPicker'
import MapBoundary from '../map/MapBoundary'
import { BANGLADESH_CENTER, BANGLADESH_ZOOM, STREET_ZOOM, TILE_ATTRIBUTION, TILE_URL } from '../map/mapKit'

export const TZ = 'Asia/Dhaka'
export const firstError = (err) => Object.values(err?.fields || {})[0] || err?.message || 'Something went wrong.'
export const selectClass = (error) =>
  `${inputClass(error)} appearance-none bg-[url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%231C2A20' stroke-width='2'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E")] bg-[right_0.9rem_center] bg-no-repeat pr-9`

export const fmtDate = (d) => (d ? new Date(`${d.length === 10 ? `${d}T00:00:00+06:00` : d}`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: TZ }) : '–')
export const fmtDateTime = (iso) => (iso ? new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: TZ }) : '–')
export const fmtKg = (n) => (n == null ? '–' : `${Number(n).toLocaleString('en-GB', { maximumFractionDigits: 2 })} kg`)
export const distanceText = (m) => (m == null ? null : m < 1000 ? `${Math.round(m)} m away` : `${(m / 1000).toFixed(1)} km away`)

export const OPERATING = {
  open: { label: 'Open for deliveries', icon: '✓', tone: 'bg-[#E6F2E3] text-[#1F5C2E] ring-[#1F5C2E]/20' },
  temporarily_closed: { label: 'Temporarily closed', icon: '⏸', tone: 'bg-[#FDF3E1] text-[#7A4A05] ring-[#7A4A05]/20' },
  full: { label: 'Full: not taking waste', icon: '■', tone: 'bg-[#FDE8E4] text-[#8A2414] ring-[#8A2414]/20' },
  permanently_closed: { label: 'Permanently closed', icon: '✕', tone: 'bg-ink/10 text-ink/75 ring-ink/15' },
}
export const OPERATING_OPTIONS = [
  { value: 'open', label: 'Open' },
  { value: 'temporarily_closed', label: 'Temporarily closed' },
  { value: 'full', label: 'Full' },
  { value: 'permanently_closed', label: 'Permanently closed' },
]
export const VERIFICATION = {
  pending: { label: 'Waiting for verification', icon: '…', tone: 'bg-[#FDF3E1] text-[#7A4A05] ring-[#7A4A05]/20' },
  verified: { label: 'Verified', icon: '✓', tone: 'bg-[#E6F2E3] text-[#1F5C2E] ring-[#1F5C2E]/20' },
  rejected: { label: 'Rejected', icon: '✕', tone: 'bg-[#FDE8E4] text-[#8A2414] ring-[#8A2414]/20' },
}
export const RECORD_STATUS = {
  received: { label: 'Received', icon: '↓' },
  sorting: { label: 'Sorting', icon: '⇆' },
  processing: { label: 'Processing', icon: '⚙' },
  completed: { label: 'Completed', icon: '✓' },
  rejected: { label: 'Rejected', icon: '✕' },
}
export const RECORD_STEPS = ['received', 'sorting', 'processing', 'completed']
export const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']

function Chip({ meta, size = 'sm' }) {
  return (
    <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full font-semibold ring-1 ${meta.tone} ${size === 'lg' ? 'px-3 py-1.5 text-sm' : 'px-2.5 py-1 text-[11px]'}`}>
      <span aria-hidden="true">{meta.icon}</span>
      {meta.label}
    </span>
  )
}

export const OperatingBadge = ({ status, size }) => <Chip meta={OPERATING[status] ?? OPERATING.open} size={size} />
export const VerificationBadge = ({ status, size }) => <Chip meta={VERIFICATION[status] ?? VERIFICATION.pending} size={size} />

export function RecordBadge({ status }) {
  const s = RECORD_STATUS[status] ?? { label: status, icon: '•' }
  const tone = status === 'completed' ? 'bg-[#E6F2E3] text-[#1F5C2E] ring-[#1F5C2E]/20' : status === 'rejected' ? 'bg-[#FDE8E4] text-[#8A2414] ring-[#8A2414]/20' : 'bg-sage-50 text-forest ring-forest/15'
  return <Chip meta={{ ...s, tone }} />
}

/** "Open now · closes 6:00 PM" / "Closed now" / "Hours not available". */
export function OpenBadge({ open, size }) {
  if (!open) return null
  const meta =
    open.state === 'open'
      ? { label: open.label, icon: '●', tone: 'bg-[#E6F2E3] text-[#1F5C2E] ring-[#1F5C2E]/20' }
      : open.state === 'unknown'
        ? { label: open.label, icon: '?', tone: 'bg-ink/5 text-ink/70 ring-ink/15' }
        : { label: open.label, icon: '○', tone: 'bg-ink/5 text-ink/75 ring-ink/15' }
  return <Chip meta={meta} size={size} />
}

export function NextOpen({ open }) {
  if (!open?.next_open_at || open.state === 'open') return null
  return <span className="text-xs text-ink/60">Opens {fmtDateTime(open.next_open_at)}</span>
}

/** Read-only stars, announced as "4.5 out of 5". */
export function Stars({ value, size = 'text-base' }) {
  const v = Number(value) || 0
  return (
    <span className={`inline-flex ${size} leading-none`} role="img" aria-label={`${v.toFixed(1)} out of 5 stars`}>
      {[1, 2, 3, 4, 5].map((i) => (
        <span key={i} aria-hidden="true" className={v >= i - 0.25 ? 'text-[#C98A12]' : v >= i - 0.75 ? 'text-[#C98A12]/60' : 'text-ink/20'}>
          ★
        </span>
      ))}
    </span>
  )
}

export function RatingSummary({ rating, compact = false }) {
  if (!rating || !rating.count) return <span className="text-xs text-ink/55">No reviews yet</span>
  return (
    <span className="inline-flex items-center gap-1.5 text-xs text-ink/70">
      <Stars value={rating.average} size={compact ? 'text-sm' : 'text-base'} />
      <span className="font-semibold text-ink">{Number(rating.average).toFixed(1)}</span>
      <span>({rating.count})</span>
    </span>
  )
}

/** Keyboard star picker: a radio group (arrow keys move, numbers 1–5 jump). */
export function StarInput({ value, onChange, label = 'Your rating' }) {
  const refs = useRef([])
  const pick = (n) => {
    onChange(n)
    refs.current[n - 1]?.focus()
  }
  const onKey = (e) => {
    const now = value || 0
    if (['ArrowRight', 'ArrowUp'].includes(e.key)) (e.preventDefault(), pick(Math.min(5, now + 1)))
    if (['ArrowLeft', 'ArrowDown'].includes(e.key)) (e.preventDefault(), pick(Math.max(1, now - 1)))
    if (/^[1-5]$/.test(e.key)) (e.preventDefault(), pick(Number(e.key)))
  }
  const words = ['', 'Poor', 'Fair', 'Good', 'Very good', 'Excellent']
  return (
    <div>
      <p id="star-input-label" className="text-sm font-semibold text-ink">
        {label}
      </p>
      <div role="radiogroup" aria-labelledby="star-input-label" className="mt-1 flex items-center gap-1" onKeyDown={onKey}>
        {[1, 2, 3, 4, 5].map((n) => (
          <button
            key={n}
            ref={(el) => (refs.current[n - 1] = el)}
            type="button"
            role="radio"
            aria-checked={value === n}
            aria-label={`${n} star${n > 1 ? 's' : ''} (${words[n]})`}
            tabIndex={value ? (value === n ? 0 : -1) : n === 1 ? 0 : -1}
            onClick={() => onChange(n)}
            className={`rounded-md px-0.5 text-3xl leading-none transition focus:outline-none focus-visible:ring-2 focus-visible:ring-forest ${value >= n ? 'text-[#C98A12]' : 'text-ink/25 hover:text-[#C98A12]/60'}`}
          >
            ★
          </button>
        ))}
        <span className="ml-2 text-sm text-ink/65" aria-live="polite">
          {value ? words[value] : 'Choose 1 to 5 stars'}
        </span>
      </div>
    </div>
  )
}

/** A capacity meter: "Storage: 330 of 400 kg (83 %), nearly full". */
export function CapacityBar({ title, part }) {
  if (!part) return null
  const notSet = part.state === 'not_set'
  const pct = notSet ? 0 : Math.min(100, part.percent ?? 0)
  const tone = part.state === 'full' ? 'bg-[#B3361F]' : part.state === 'warning' ? 'bg-[#C98A12]' : 'bg-[#3E7A4A]'
  const icon = part.state === 'full' ? '■' : part.state === 'warning' ? '▲' : notSet ? '–' : '✓'
  return (
    <div>
      <div className="flex items-baseline justify-between gap-2 text-sm">
        <span className="font-semibold text-forest">{title}</span>
        <span className="text-xs text-ink/65">
          {notSet ? `${fmtKg(part.used_kg)} · capacity not set` : `${fmtKg(part.used_kg)} of ${fmtKg(part.capacity_kg)} (${part.percent} %)`}
        </span>
      </div>
      <div
        className="mt-1.5 h-3 overflow-hidden rounded-full bg-ink/10"
        role="meter"
        aria-label={title}
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={notSet ? undefined : part.percent}
        aria-valuetext={notSet ? 'Not set' : `${part.percent} percent, ${part.label}`}
      >
        <div className={`h-full rounded-full ${tone} transition-[width] duration-500`} style={{ width: `${pct}%` }} />
      </div>
      <p className="mt-1 text-xs font-semibold text-ink/70">
        <span aria-hidden="true">{icon} </span>
        {notSet ? 'Not set' : part.label}
      </p>
    </div>
  )
}

// --- Map ---------------------------------------------------------------------------------

function centerIcon(c, selected) {
  const fill = c.open === 'open' || c.open?.state === 'open' ? '#1F5C2E' : c.operating_status && c.operating_status !== 'open' ? '#8A2414' : '#5C6B60'
  const ring = selected ? '<circle cx="18" cy="17" r="16" fill="none" stroke="#22A045" stroke-width="3" opacity=".5"/>' : ''
  return L.divIcon({
    className: 'eco-pin',
    html: `<svg width="36" height="46" viewBox="0 0 36 46" aria-hidden="true">${ring}<path d="M18 45c-1-4-13-16-13-27a13 13 0 1 1 26 0c0 11-12 23-13 27z" fill="${fill}" stroke="#fff" stroke-width="2"/><path d="M12 18l4 4 8-8" fill="none" stroke="#fff" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg>`,
    iconSize: [36, 46],
    iconAnchor: [18, 45],
  })
}

const meIcon = L.divIcon({
  className: 'eco-pin',
  html: '<svg width="22" height="22" viewBox="0 0 22 22" aria-hidden="true"><circle cx="11" cy="11" r="9" fill="#2563EB" stroke="#fff" stroke-width="3"/></svg>',
  iconSize: [22, 22],
  iconAnchor: [11, 11],
})

function Frame({ points, focus }) {
  const map = useMap()
  const key = points.map((p) => `${p.latitude},${p.longitude}`).join('|')
  const fitRef = useRef(() => {})
  fitRef.current = () => {
    map.invalidateSize()
    const el = map.getContainer()
    if (!el.clientWidth || !el.clientHeight) return // hidden (phone list view): fit once it is shown
    if (focus) return void map.setView([focus.latitude, focus.longitude], STREET_ZOOM - 1, { animate: false })
    if (points.length === 1) map.setView([points[0].latitude, points[0].longitude], STREET_ZOOM - 2, { animate: false })
    else if (points.length > 1) map.fitBounds(points.map((p) => [p.latitude, p.longitude]), { padding: [30, 30], maxZoom: STREET_ZOOM - 1, animate: false })
  }
  useEffect(() => {
    fitRef.current()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key, focus?.latitude, focus?.longitude, map])
  // Shown, hidden or resized (list ↔ map on phones, window resize): fit again.
  useEffect(() => {
    let was = 0
    const ro = new ResizeObserver(([e]) => {
      const w = Math.round(e.contentRect.width)
      if (w && w !== was) fitRef.current()
      was = w
    })
    ro.observe(map.getContainer())
    return () => ro.disconnect()
  }, [map])
  return null
}

/** Centers on a Leaflet map (Bangladesh), with the person's own position when they shared it. */
export function CentersMap({ centers, selectedId, onSelect, me, focus, className = 'h-full w-full' }) {
  const located = centers.filter((c) => c.latitude != null && c.longitude != null)
  const points = me ? [...located, me] : located
  return (
    <MapBoundary>
      <MapContainer attributionControl={false} center={BANGLADESH_CENTER} zoom={BANGLADESH_ZOOM} scrollWheelZoom className={className}>
        <TileLayer url={TILE_URL} attribution={TILE_ATTRIBUTION} />
        <AttributionControl position="bottomright" prefix={false} />
        <Frame points={points} focus={focus} />
        {me && (
          <Marker position={[me.latitude, me.longitude]} icon={meIcon} title="You are here">
            <Tooltip direction="top">You are here</Tooltip>
          </Marker>
        )}
        {located.map((c) => (
          <Marker key={c.id} position={[c.latitude, c.longitude]} icon={centerIcon(c, c.id === selectedId)} title={c.name} eventHandlers={onSelect ? { click: () => onSelect(c.id) } : undefined}>
            <Tooltip direction="top" offset={[0, -16]}>
              {c.name}
              {c.open_label || c.open?.label ? ` · ${c.open_label ?? c.open.label}` : ''}
            </Tooltip>
          </Marker>
        ))}
      </MapContainer>
    </MapBoundary>
  )
}

/** The browser's position, once asked for (never stored). */
export function usePosition() {
  const [me, setMe] = useState(null)
  const [state, setState] = useState('idle') // idle | asking | ok | denied
  const ask = useCallback(() => {
    if (!navigator.geolocation) return setState('denied')
    setState('asking')
    navigator.geolocation.getCurrentPosition(
      (p) => (setMe({ latitude: Math.round(p.coords.latitude * 1e5) / 1e5, longitude: Math.round(p.coords.longitude * 1e5) / 1e5 }), setState('ok')),
      () => setState('denied'),
      { enableHighAccuracy: false, timeout: 10000, maximumAge: 300000 },
    )
  }, [])
  return { me, state, ask, clear: () => (setMe(null), setState('idle')) }
}

// --- Week, materials ---------------------------------------------------------------------

const clock = (hhmm) => {
  if (!hhmm) return ''
  const [h, m] = hhmm.split(':').map(Number)
  return `${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`
}

export function WeekTable({ week, special = [] }) {
  if (!week?.length) return null
  const none = week.every((d) => !d.periods.length)
  return (
    <div>
      {none ? (
        <p className="text-sm text-ink/60">Hours not available</p>
      ) : (
        <table className="w-full text-sm">
          <caption className="sr-only">Opening hours (Bangladesh time)</caption>
          <tbody>
            {week.map((d) => (
              <tr key={d.weekday} className={d.today ? 'bg-sage-50 font-semibold' : ''} aria-current={d.today ? 'date' : undefined}>
                <th scope="row" className="py-1.5 pl-2 pr-3 text-left font-medium text-ink/80">
                  {d.name}
                  {d.today && <span className="ml-1.5 rounded-full bg-forest px-1.5 py-0.5 text-[10px] text-white">Today</span>}
                </th>
                <td className="py-1.5 pr-2 text-right text-ink/75">
                  {d.periods.length ? d.periods.map((p) => `${clock(p.opens_at)} – ${clock(p.closes_at)}${p.overnight ? ' (next day)' : ''}`).join(', ') : 'Closed'}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {special.length > 0 && (
        <div className="mt-3">
          <p className="text-xs font-semibold uppercase tracking-wide text-ink/50">Special dates</p>
          <ul className="mt-1 space-y-1 text-sm">
            {special.map((s) => (
              <li key={s.id ?? s.date} className="flex flex-wrap justify-between gap-2">
                <span className="font-medium">{fmtDate(s.date)}</span>
                <span className="text-ink/70">
                  {s.is_closed ? 'Closed' : `${clock(s.opens_at)} – ${clock(s.closes_at)}`}
                  {s.reason ? ` · ${s.reason}` : ''}
                </span>
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  )
}

/** Accepted materials for residents: [{ category, items_excluded, condition_note, … }]. */
export function MaterialsList({ materials }) {
  if (!materials?.length) return <p className="text-sm text-ink/60">This center has not listed its materials yet.</p>
  return (
    <ul className="flex flex-wrap gap-2">
      {materials.map((m, i) => (
        <li key={m.id ?? i} className="rounded-xl bg-sage-50 px-3 py-2 text-sm ring-1 ring-forest/10">
          <span className="font-semibold text-forest">{m.category?.name ?? m.category ?? m.name}</span>
          {m.item && <span className="text-ink/70"> · {m.item.name ?? m.item}</span>}
          {m.excluded_items?.length > 0 && <span className="block text-xs text-ink/60">Not: {m.excluded_items.map((x) => x.name ?? x).join(', ')}</span>}
          {m.condition_note && <span className="block text-xs text-ink/60">{m.condition_note}</span>}
          {(m.max_kg || m.min_kg) && (
            <span className="block text-xs text-ink/55">
              {m.min_kg ? `from ${m.min_kg} kg ` : ''}
              {m.max_kg ? `up to ${m.max_kg} kg per delivery` : ''}
            </span>
          )}
        </li>
      ))}
    </ul>
  )
}

// --- Center form (apply / create / edit) ----------------------------------------------------

const emptyCenter = {
  name: '', description: '', registration_number: '', license_number: '', license_expires_on: '', contact_person: '', phone: '', email: '', website: '',
  division: '', district: '', upazila: '', area: '', street_address: '', latitude: '', longitude: '', processing_capacity: '', storage_capacity_kg: '',
}
const APPROVAL_FIELDS = ['name', 'registration_number', 'license_number', 'license_expires_on', 'division', 'district', 'upazila', 'area', 'street_address', 'latitude', 'longitude']

/**
 * The center's details with its own location (Bangladesh hierarchy + a map pin). `needsApproval`:
 * a manager editing a verified center; name, license and location then wait for an admin.
 */
export function CenterForm({ center, onSubmit, submitLabel = 'Save', needsApproval = false, withFiles = true }) {
  const [form, setForm] = useState(() => ({ ...emptyCenter, ...Object.fromEntries(Object.entries(center || {}).filter(([k]) => k in emptyCenter).map(([k, v]) => [k, v ?? ''])) }))
  const [photo, setPhoto] = useState(null)
  const [license, setLicense] = useState(null)
  const [tree, setTree] = useState(null)
  const [errors, setErrors] = useState({})
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    getBangladeshLocations()
      .then((t) => setTree(t.divisions))
      .catch(() => setTree([]))
  }, [])
  const division = useMemo(() => tree?.find((d) => d.name === form.division), [tree, form.division])
  const district = useMemo(() => division?.districts.find((d) => d.name === form.district), [division, form.district])
  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value, ...(k === 'division' ? { district: '', upazila: '' } : k === 'district' ? { upazila: '' } : {}) }))
  const point = form.latitude !== '' && form.longitude !== '' ? { lat: Number(form.latitude), lng: Number(form.longitude) } : null
  const focus = useMemo(() => {
    const up = district?.upazilas?.find((u) => u.name === form.upazila) ?? district?.thanas?.find((u) => u.name === form.upazila)
    const at = up?.lat ? up : district?.lat ? district : null
    return at ? { lat: at.lat, lng: at.lng, zoom: up ? 13 : 11 } : null
  }, [district, form.upazila])
  const changedApproval = needsApproval && center ? APPROVAL_FIELDS.filter((k) => String(center[k] ?? '') !== String(form[k] ?? '')) : []

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    setError('')
    try {
      const fields = Object.fromEntries(Object.entries(form).map(([k, v]) => [k, v === '' ? null : v]))
      await onSubmit(fields, withFiles ? { photo, license_file: license } : {})
    } catch (err) {
      setErrors(err.fields || {})
      setError(err.fields && Object.keys(err.fields).length ? 'Please check the highlighted fields.' : err.message)
    } finally {
      setBusy(false)
    }
  }

  const text = (k, label, props = {}) => (
    <Field label={label} id={`c-${k}`} error={errors[k]} hint={props.hint}>
      <input id={`c-${k}`} value={form[k]} onChange={set(k)} className={inputClass(errors[k])} aria-invalid={!!errors[k]} aria-describedby={errors[k] ? `c-${k}-error` : undefined} {...props} hint={undefined} />
    </Field>
  )

  return (
    <form onSubmit={submit} className="space-y-5" noValidate>
      <FormError message={error} />
      <fieldset className="grid gap-4 sm:grid-cols-2">
        <legend className="mb-2 font-serif text-lg text-forest">Center</legend>
        {text('name', 'Name', { required: true, maxLength: 150 })}
        {text('registration_number', 'Registration number', { required: true, maxLength: 60 })}
        <div className="sm:col-span-2">
          <Field label="Description" id="c-description" error={errors.description}>
            <textarea id="c-description" rows={3} maxLength={2000} value={form.description} onChange={set('description')} className={inputClass(errors.description)} />
          </Field>
        </div>
        {text('license_number', 'License number', { maxLength: 80 })}
        {text('license_expires_on', 'License expires on', { type: 'date' })}
      </fieldset>

      <fieldset className="grid gap-4 sm:grid-cols-2">
        <legend className="mb-2 font-serif text-lg text-forest">Contact</legend>
        {text('contact_person', 'Contact person', { maxLength: 120 })}
        {text('phone', 'Phone', { required: true, type: 'tel', maxLength: 30, placeholder: '+8801…' })}
        {text('email', 'Email', { type: 'email', maxLength: 255 })}
        {text('website', 'Website', { type: 'url', maxLength: 255, placeholder: 'https://' })}
      </fieldset>

      <fieldset className="grid gap-4 sm:grid-cols-2">
        <legend className="mb-2 font-serif text-lg text-forest">Location</legend>
        <Field label="Division" id="c-division" error={errors.division}>
          <select id="c-division" value={form.division} onChange={set('division')} className={selectClass(errors.division)} required>
            <option value="">Choose…</option>
            {tree?.map((d) => (
              <option key={d.name}>{d.name}</option>
            ))}
          </select>
        </Field>
        <Field label="District" id="c-district" error={errors.district}>
          <select id="c-district" value={form.district} onChange={set('district')} className={selectClass(errors.district)} disabled={!division} required>
            <option value="">Choose…</option>
            {division?.districts.map((d) => (
              <option key={d.name}>{d.name}</option>
            ))}
          </select>
        </Field>
        <Field label="Upazila / thana (optional)" id="c-upazila" error={errors.upazila}>
          <select id="c-upazila" value={form.upazila} onChange={set('upazila')} className={selectClass(errors.upazila)} disabled={!district}>
            <option value="">–</option>
            {district?.thanas?.length > 0 && (
              <optgroup label="City areas (thanas)">
                {district.thanas.map((u) => (
                  <option key={`t-${u.name}`}>{u.name}</option>
                ))}
              </optgroup>
            )}
            <optgroup label="Upazilas">
              {district?.upazilas.map((u) => (
                <option key={u.name}>{u.name}</option>
              ))}
            </optgroup>
          </select>
        </Field>
        {text('area', 'Area (optional)', { maxLength: 120 })}
        <div className="sm:col-span-2">{text('street_address', 'Street address', { required: true, maxLength: 255 })}</div>
        <div className="sm:col-span-2">
          <p className="mb-1.5 text-sm font-semibold text-ink">Pin on the map</p>
          <LocationPicker value={point} focus={focus} onChange={({ lat, lng }) => setForm((f) => ({ ...f, latitude: lat, longitude: lng }))} height={260} />
          <p className={`mt-1.5 text-xs ${errors.latitude || errors.longitude ? 'font-medium text-red-700' : 'text-ink/55'}`}>
            {errors.latitude || errors.longitude || (point ? `${point.lat}, ${point.lng}` : 'Click the map to place the center (inside Bangladesh).')}
          </p>
        </div>
      </fieldset>

      <fieldset className="grid gap-4 sm:grid-cols-2">
        <legend className="mb-2 font-serif text-lg text-forest">Capacity</legend>
        {text('processing_capacity', 'Daily processing capacity (kg)', { type: 'number', min: 0, step: '0.01', hint: 'Leave empty or 0 for “Not set”.' })}
        {text('storage_capacity_kg', 'Storage capacity (kg)', { type: 'number', min: 0, step: '0.01', hint: 'Waste received and not yet processed.' })}
      </fieldset>

      {withFiles && (
        <fieldset className="grid gap-4 sm:grid-cols-2">
          <legend className="mb-2 font-serif text-lg text-forest">Files</legend>
          <Field label="Photo (JPG, PNG or WebP)" id="c-photo" error={errors.photo}>
            <input id="c-photo" type="file" accept="image/jpeg,image/png,image/webp" onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} className="block w-full text-sm" />
          </Field>
          <Field label="License file (PDF or image, private)" id="c-license" error={errors.license_file} hint="Only staff can open it.">
            <input id="c-license" type="file" accept="application/pdf,image/jpeg,image/png,image/webp" onChange={(e) => setLicense(e.target.files?.[0] ?? null)} className="block w-full text-sm" />
          </Field>
        </fieldset>
      )}

      {changedApproval.length > 0 && (
        <p className="rounded-xl bg-[#FDF3E1] px-3 py-2 text-xs text-[#7A4A05]" role="note">
          <span aria-hidden="true">▲ </span>
          Changes to {changedApproval.join(', ').replaceAll('_', ' ')} wait for an admin before residents see them. Phone, hours, materials and description change at once.
        </p>
      )}
      <button type="submit" className="btn-primary px-6 py-2.5 text-sm" disabled={busy}>
        {busy ? 'Saving…' : submitLabel}
      </button>
    </form>
  )
}

// --- Hours editor --------------------------------------------------------------------------

/** Weekly periods per day (several per day; closing earlier than opening = after midnight). */
export function HoursEditor({ hours, onSave }) {
  const toDays = (rows) => WEEKDAYS.map((_, i) => (rows || []).filter((h) => h.weekday === i + 1).map((h) => ({ opens_at: h.opens_at, closes_at: h.closes_at })))
  const [days, setDays] = useState(() => toDays(hours))
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [saved, setSaved] = useState(false)
  useEffect(() => setDays(toDays(hours)), [hours])

  const update = (d, fn) => (setSaved(false), setDays((all) => all.map((p, i) => (i === d ? fn(p) : p))))
  const copyToAll = (d) => (setSaved(false), setDays((all) => all.map(() => all[d].map((p) => ({ ...p })))))

  const save = async () => {
    setBusy(true)
    setError('')
    try {
      await onSave(days.flatMap((periods, i) => periods.map((p) => ({ weekday: i + 1, ...p }))))
      setSaved(true)
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="space-y-3">
      <FormError message={error} />
      <ul className="divide-y divide-ink/10">
        {WEEKDAYS.map((name, d) => (
          <li key={name} className="flex flex-col gap-2 py-3 sm:flex-row sm:items-start">
            <div className="w-28 shrink-0 pt-2 text-sm font-semibold text-forest">{name}</div>
            <div className="flex-1 space-y-2">
              {days[d].length === 0 && <p className="pt-2 text-sm text-ink/55">Closed</p>}
              {days[d].map((p, i) => (
                <div key={i} className="flex flex-wrap items-center gap-2">
                  <label className="sr-only" htmlFor={`h-${d}-${i}-o`}>{`${name} period ${i + 1} opens`}</label>
                  <input id={`h-${d}-${i}-o`} type="time" value={p.opens_at} onChange={(e) => update(d, (ps) => ps.map((x, j) => (j === i ? { ...x, opens_at: e.target.value } : x)))} className={`${inputClass()} w-32`} required />
                  <span aria-hidden="true">–</span>
                  <label className="sr-only" htmlFor={`h-${d}-${i}-c`}>{`${name} period ${i + 1} closes`}</label>
                  <input id={`h-${d}-${i}-c`} type="time" value={p.closes_at} onChange={(e) => update(d, (ps) => ps.map((x, j) => (j === i ? { ...x, closes_at: e.target.value } : x)))} className={`${inputClass()} w-32`} required />
                  {p.closes_at && p.opens_at && p.closes_at <= p.opens_at && <span className="text-xs text-ink/60">ends next day</span>}
                  <button type="button" onClick={() => update(d, (ps) => ps.filter((_, j) => j !== i))} className="text-xs font-semibold text-red-700 underline">
                    Remove<span className="sr-only">{` ${name} period ${i + 1}`}</span>
                  </button>
                </div>
              ))}
            </div>
            <div className="flex shrink-0 gap-3 pt-2 text-xs font-semibold">
              <button type="button" className="text-forest underline" onClick={() => update(d, (ps) => [...ps, { opens_at: ps.at(-1)?.closes_at || '09:00', closes_at: '17:00' }])}>
                + Period<span className="sr-only">{` on ${name}`}</span>
              </button>
              {days[d].length > 0 && (
                <button type="button" className="text-forest underline" onClick={() => copyToAll(d)}>
                  Copy to all days<span className="sr-only">{` from ${name}`}</span>
                </button>
              )}
            </div>
          </li>
        ))}
      </ul>
      <div className="flex items-center gap-3">
        <button type="button" onClick={save} disabled={busy} className="btn-primary px-5 py-2.5 text-sm">
          {busy ? 'Saving…' : 'Save hours'}
        </button>
        {saved && (
          <span className="text-sm text-[#1F5C2E]" role="status">
            ✓ Saved
          </span>
        )}
      </div>
    </div>
  )
}

// --- Materials editor -----------------------------------------------------------------------

/** Accepted categories (whole category) with optional limits; hazardous / e-waste / medical need an admin. */
export function MaterialsEditor({ materials, onSave }) {
  const [categories, setCategories] = useState(null)
  const [rows, setRows] = useState([])
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    listWasteCategories({ per_page: 100 })
      .then(({ data }) => setCategories(data))
      .catch(() => setCategories([]))
  }, [])
  useEffect(() => {
    setRows(
      (materials || [])
        .filter((m) => !m.waste_item_id)
        .map((m) => ({ waste_category_id: m.waste_category_id, min_kg: m.min_kg ?? '', max_kg: m.max_kg ?? '', daily_limit_kg: m.daily_limit_kg ?? '', condition_note: m.condition_note ?? '', active: m.active, approval_status: m.approval_status })),
    )
  }, [materials])
  const excluded = (materials || []).filter((m) => m.waste_item_id)
  const chosen = new Set(rows.map((r) => r.waste_category_id))
  const needsAdmin = (c) => ['hazardous', 'e-waste', 'medical'].includes(c?.slug)

  const toggle = (c) =>
    setRows((rs) => (chosen.has(c.id) ? rs.filter((r) => r.waste_category_id !== c.id) : [...rs, { waste_category_id: c.id, min_kg: '', max_kg: '', daily_limit_kg: '', condition_note: '', active: true }]))
  const edit = (id, k, v) => setRows((rs) => rs.map((r) => (r.waste_category_id === id ? { ...r, [k]: v } : r)))

  const save = async () => {
    setBusy(true)
    setError('')
    try {
      const keepExcluded = excluded.map((m) => ({ waste_category_id: m.waste_category_id, waste_item_id: m.waste_item_id, is_excluded: m.is_excluded, condition_note: m.condition_note }))
      await onSave([
        ...rows.map((r) => ({ ...r, min_kg: r.min_kg === '' ? null : r.min_kg, max_kg: r.max_kg === '' ? null : r.max_kg, daily_limit_kg: r.daily_limit_kg === '' ? null : r.daily_limit_kg, condition_note: r.condition_note || null, approval_status: undefined })),
        ...keepExcluded,
      ])
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }

  if (!categories) return <div className="h-40 animate-pulse rounded-xl bg-ink/5" aria-busy="true" />
  return (
    <div className="space-y-3">
      <FormError message={error} />
      <ul className="space-y-2">
        {categories.map((c) => {
          const row = rows.find((r) => r.waste_category_id === c.id)
          return (
            <li key={c.id} className={`rounded-xl p-3 ring-1 ${row ? 'bg-sage-50 ring-forest/20' : 'ring-ink/10'}`}>
              <label className="flex cursor-pointer items-center gap-2 text-sm font-semibold text-forest">
                <input type="checkbox" checked={!!row} onChange={() => toggle(c)} className="h-4 w-4 accent-forest" />
                {c.name}
                {needsAdmin(c) && <span className="text-[11px] font-normal text-[#7A4A05]">needs admin approval</span>}
                {row?.approval_status && row.approval_status !== 'approved' && (
                  <span className="rounded-full bg-[#FDF3E1] px-2 py-0.5 text-[11px] text-[#7A4A05]">{row.approval_status === 'pending' ? '… Waiting for admin' : '✕ Not approved'}</span>
                )}
              </label>
              {row && (
                <div className="mt-2 grid gap-2 sm:grid-cols-4">
                  {[
                    ['min_kg', 'Min kg / delivery'],
                    ['max_kg', 'Max kg / delivery'],
                    ['daily_limit_kg', 'Daily limit kg'],
                  ].map(([k, label]) => (
                    <label key={k} className="text-xs font-semibold text-ink/70">
                      {label}
                      <input type="number" min="0" step="0.01" value={row[k]} onChange={(e) => edit(c.id, k, e.target.value)} className={`${inputClass()} mt-1`} />
                    </label>
                  ))}
                  <label className="text-xs font-semibold text-ink/70">
                    Condition
                    <input value={row.condition_note} maxLength={255} placeholder="e.g. washed and dry" onChange={(e) => edit(c.id, 'condition_note', e.target.value)} className={`${inputClass()} mt-1`} />
                  </label>
                </div>
              )}
            </li>
          )
        })}
      </ul>
      {excluded.length > 0 && <p className="text-xs text-ink/60">Excluded items kept: {excluded.map((m) => m.item).join(', ')}.</p>}
      <button type="button" onClick={save} disabled={busy} className="btn-primary px-5 py-2.5 text-sm">
        {busy ? 'Saving…' : 'Save materials'}
      </button>
    </div>
  )
}

/** Loading / empty / error blocks used on every center page. */
export function Loading({ h = 'h-48' }) {
  return <div className={`${h} animate-pulse rounded-2xl bg-ink/5`} aria-busy="true" aria-label="Loading" />
}
export function Empty({ title, children }) {
  return (
    <div className="rounded-2xl bg-[#FBFAF5] p-8 text-center ring-1 ring-ink/[0.06]">
      <p className="font-serif text-xl text-forest">{title}</p>
      {children && <div className="mt-2 text-sm text-ink/65">{children}</div>}
    </div>
  )
}
