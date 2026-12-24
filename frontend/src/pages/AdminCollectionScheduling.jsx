import { useCallback, useEffect, useMemo, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import {
  adminCollectionRequests,
  adminCreateTimeSlot,
  adminMissedPickups,
  adminResolveMissedPickup,
  adminReviewMissedPickup,
  adminSchedulingCalendar,
  adminSchedulingOptions,
  adminSchedulingStats,
  adminTimeSlots,
  adminUpdateTimeSlot,
  isDemoMode,
} from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import CollectionDrawer from '../components/collection/CollectionDrawer'
import { Badge, errorText, isoDate, REQUEST_STATUSES, REQUEST_TYPES, SlotPicker, WEEKDAYS } from '../components/collection/collectionKit'
import { StatCard } from '../components/cleanup/cleanupKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { formatDate } from '../components/reports/reportKit'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'
import { useLiveVersion } from '../live'

const CARDS = [
  ['pending', 'Pending requests', { status: 'pending' }],
  ['approved', 'Approved', { status: 'approved' }],
  ['scheduled', 'Scheduled', { status: 'scheduled' }],
  ['today', "Today's pickups", { day: 'today' }],
  ['upcoming', 'Upcoming', { day: 'upcoming' }],
  ['cancelled', 'Cancelled', { status: 'cancelled' }],
  ['missed', 'Missed', { status: 'missed' }],
]

const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const addDays = (d, n) => {
  const x = new Date(d)
  x.setDate(x.getDate() + n)
  return x
}

// --------------------------------------------------------------------- list

function RequestsTab({ preset, onOpen, refresh }) {
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [filters, setFilters] = useState({ status: '', request_type: '', area: '', from: '', to: '' })
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    if (!preset) return
    const today = isoDate(0)
    setFilters((f) => ({
      ...f,
      status: preset.status ?? '',
      from: preset.day === 'today' ? today : preset.day === 'upcoming' ? isoDate(1) : '',
      to: preset.day === 'today' ? today : '',
    }))
  }, [preset])
  useEffect(() => {
    const t = setTimeout(() => setTerm(search.trim()), 300)
    return () => clearTimeout(t)
  }, [search])
  useEffect(() => setPage(1), [term, filters])

  useEffect(() => {
    adminCollectionRequests({ search: term, ...filters, page, per_page: 15, sort: filters.status === 'pending' ? 'created_at' : 'requested_date' })
      .then((r) => (setResult(r), setError('')))
      .catch((e) => setError(e.message))
  }, [term, filters, page, refresh])

  const set = (key) => (e) => setFilters((f) => ({ ...f, [key]: e.target.value }))
  const rows = result?.data
  return (
    <div className="space-y-4">
      <div className={`${panel} flex flex-col gap-3 p-4 lg:flex-row lg:flex-wrap lg:items-center`} role="search">
        <div className="relative flex-1 lg:min-w-[200px]">
          <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
          <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Reference or resident" aria-label="Search requests" className={`${inputClass()} pl-9`} />
        </div>
        {[
          ['status', 'Any status', REQUEST_STATUSES],
          ['request_type', 'All types', REQUEST_TYPES],
        ].map(([key, any, options]) => (
          <select key={key} value={filters[key]} onChange={set(key)} aria-label={any} className={`${inputClass()} lg:w-auto`}>
            <option value="">{any}</option>
            {options.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
        ))}
        <input value={filters.area} onChange={set('area')} placeholder="Area / district" aria-label="Area" className={`${inputClass()} lg:w-40`} />
        <div className="flex items-center gap-2 text-xs text-ink/60">
          <input type="date" value={filters.from} onChange={set('from')} aria-label="From date" className={`${inputClass()} min-w-0 flex-1 sm:w-auto sm:flex-none`} />
          <span>to</span>
          <input type="date" value={filters.to} min={filters.from || undefined} onChange={set('to')} aria-label="To date" className={`${inputClass()} min-w-0 flex-1 sm:w-auto sm:flex-none`} />
        </div>
      </div>
      {error ? (
        <FormError message={error} />
      ) : !rows ? (
        <div className={`${panel} h-[360px] animate-pulse`} />
      ) : rows.length === 0 ? (
        <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No requests match.</p>
      ) : (
        <>
          <div className={`${panel} overflow-x-auto`}>
            <table className="w-full min-w-[900px] text-left text-sm">
              <thead className="border-b border-ink/10 text-xs text-ink/55">
                <tr>
                  {['Request', 'Resident', 'Area', 'Pickup', 'Waste', 'Collector', 'Status'].map((h, i) => (
                    <th key={h} scope="col" className={`${i === 0 ? 'px-5' : 'px-3'} py-3 font-semibold`}>
                      {h}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-ink/[0.07]">
                {rows.map((r) => (
                  <tr key={r.id} className="cursor-pointer hover:bg-sage-100/40" onClick={() => onOpen(r.id)}>
                    <td className="px-5 py-3">
                      <button type="button" className="font-semibold text-ink hover:text-forest hover:underline">
                        {r.request_code}
                      </button>
                      <p className="text-xs text-ink/50">{r.request_type_label}</p>
                    </td>
                    <td className="px-3 py-3 text-xs text-ink/75">{r.resident?.name}</td>
                    <td className="px-3 py-3 text-xs text-ink/75">{[r.address?.area, r.address?.district].filter(Boolean).join(', ')}</td>
                    <td className="px-3 py-3 text-xs text-ink/75">
                      {formatDate(r.requested_date)}
                      <span className="block text-ink/50">{r.time_slot?.window}</span>
                    </td>
                    <td className="px-3 py-3 text-xs text-ink/75">
                      {r.category?.name}
                      {r.estimated_quantity != null && <span className="block text-ink/50">{r.estimated_quantity} {r.quantity_unit}</span>}
                    </td>
                    <td className="px-3 py-3 text-xs text-ink/75">
                      {r.collection?.collector?.name ?? '—'}
                      {r.collection?.vehicle && <span className="block text-ink/50">{r.collection.vehicle.vehicle_code}</span>}
                    </td>
                    <td className="px-3 py-3">
                      <Badge status={r.status} label={r.status_label} />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {result.meta?.pagination?.last_page > 1 && <Pager pagination={result.meta.pagination} onPage={setPage} />}
        </>
      )}
    </div>
  )
}

// ----------------------------------------------------------------- calendar

function CalendarTab({ onOpen, refresh }) {
  const [view, setView] = useState('week') // day | week | month
  const [anchor, setAnchor] = useState(() => new Date())
  const [filters, setFilters] = useState({ status: '', collector_id: '', vehicle_id: '', area: '' })
  const [options, setOptions] = useState({ collectors: [], vehicles: [], slots: [] })
  const [events, setEvents] = useState(null)
  const [error, setError] = useState('')

  const range = useMemo(() => {
    if (view === 'day') return [anchor, anchor]
    if (view === 'week') {
      const monday = addDays(anchor, -((anchor.getDay() + 6) % 7))
      return [monday, addDays(monday, 6)]
    }
    const first = new Date(anchor.getFullYear(), anchor.getMonth(), 1)
    const start = addDays(first, -((first.getDay() + 6) % 7))
    return [start, addDays(start, 41)]
  }, [view, anchor])

  useEffect(() => {
    adminSchedulingOptions().then(setOptions).catch(() => {})
  }, [])
  useEffect(() => {
    setEvents(null)
    adminSchedulingCalendar({ from: ymd(range[0]), to: ymd(range[1]), ...filters })
      .then((e) => (setEvents(e), setError('')))
      .catch((e) => setError(e.message))
  }, [range, filters, refresh])

  const byDay = useMemo(() => {
    const map = {}
    ;(events ?? []).forEach((e) => (map[e.date] ??= []).push(e))
    return map
  }, [events])

  const step = (dir) => setAnchor((a) => (view === 'day' ? addDays(a, dir) : view === 'week' ? addDays(a, 7 * dir) : new Date(a.getFullYear(), a.getMonth() + dir, 1)))
  const days = []
  for (let d = new Date(range[0]); d <= range[1]; d = addDays(d, 1)) days.push(new Date(d))
  const set = (key) => (e) => setFilters((f) => ({ ...f, [key]: e.target.value }))
  const title = view === 'month' ? anchor.toLocaleString('en-GB', { month: 'long', year: 'numeric' }) : `${formatDate(ymd(range[0]))}${view === 'week' ? ` – ${formatDate(ymd(range[1]))}` : ''}`

  const EventChip = ({ e }) => (
    <button type="button" onClick={() => onOpen(e.id)} className="block w-full truncate rounded-lg bg-white px-2 py-1 text-left text-[11px] ring-1 ring-ink/10 hover:ring-forest/50" title={`${e.request_code} · ${e.resident}`}>
      <span className="font-semibold">{e.slot?.start}</span> {e.request_code}
      <span className="block truncate text-ink/55">
        {e.district} · {e.collector ?? 'unassigned'}
      </span>
    </button>
  )

  return (
    <div className="space-y-4">
      <div className={`${panel} flex flex-wrap items-center gap-3 p-4`}>
        <div className="flex gap-1 rounded-full bg-ink/[0.04] p-1" role="group" aria-label="Calendar view">
          {['day', 'week', 'month'].map((v) => (
            <button key={v} type="button" aria-pressed={view === v} onClick={() => setView(v)} className={`rounded-full px-4 py-1.5 text-xs font-semibold capitalize ${view === v ? 'bg-forest text-white' : 'text-ink/70'}`}>
              {v}
            </button>
          ))}
        </div>
        <div className="flex items-center gap-2">
          <button type="button" onClick={() => step(-1)} className="btn-outline px-3 py-1.5 text-xs" aria-label="Previous">
            ‹
          </button>
          <button type="button" onClick={() => setAnchor(new Date())} className="btn-outline px-3 py-1.5 text-xs">
            Today
          </button>
          <button type="button" onClick={() => step(1)} className="btn-outline px-3 py-1.5 text-xs" aria-label="Next">
            ›
          </button>
          <span className="font-serif text-lg text-forest">{title}</span>
        </div>
        <div className="ml-auto flex flex-wrap gap-2">
          <select value={filters.status} onChange={set('status')} aria-label="Status" className={`${inputClass()} sm:w-auto`}>
            <option value="">Any status</option>
            {REQUEST_STATUSES.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
          <select value={filters.collector_id} onChange={set('collector_id')} aria-label="Collector" className={`${inputClass()} sm:w-auto`}>
            <option value="">All collectors</option>
            {options.collectors.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name}
              </option>
            ))}
          </select>
          <select value={filters.vehicle_id} onChange={set('vehicle_id')} aria-label="Vehicle" className={`${inputClass()} sm:w-auto`}>
            <option value="">All vehicles</option>
            {options.vehicles.map((v) => (
              <option key={v.id} value={v.id}>
                {v.vehicle_code}
              </option>
            ))}
          </select>
          <input value={filters.area} onChange={set('area')} placeholder="Area" aria-label="Area" className={`${inputClass()} sm:w-32`} />
        </div>
      </div>
      {error && <FormError message={error} />}
      {!events ? (
        <div className={`${panel} h-[420px] animate-pulse`} />
      ) : view === 'day' ? (
        <section className={`${panel} divide-y divide-ink/[0.07]`} aria-label="Day view">
          {options.slots.map((s) => {
            const list = (byDay[ymd(anchor)] ?? []).filter((e) => e.slot?.id === s.id)
            return (
              <div key={s.id} className="grid grid-cols-1 gap-3 p-4 sm:grid-cols-[160px_1fr]">
                <p className="text-sm font-semibold text-forest">
                  {s.name}
                  <span className="block text-xs font-normal text-ink/55">{s.window}</span>
                </p>
                <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">{list.length ? list.map((e) => <EventChip key={e.id} e={e} />) : <span className="text-xs text-ink/45">No pickups</span>}</div>
              </div>
            )
          })}
        </section>
      ) : (
        <section className={`${panel} grid grid-cols-7 gap-px overflow-hidden bg-ink/[0.06]`} aria-label={`${view} view`}>
          {WEEKDAYS.map(([, name]) => (
            <div key={name} className="bg-[#FBFAF5] px-2 py-1.5 text-center text-[11px] font-semibold text-ink/55">
              {name.slice(0, 3)}
            </div>
          ))}
          {days.map((d) => {
            const list = byDay[ymd(d)] ?? []
            const other = view === 'month' && d.getMonth() !== anchor.getMonth()
            const isToday = ymd(d) === ymd(new Date())
            return (
              <div key={ymd(d)} className={`min-h-[110px] space-y-1 bg-[#FBFAF5] p-1.5 ${view === 'week' ? 'min-h-[260px]' : ''} ${other ? 'opacity-50' : ''}`}>
                <button type="button" onClick={() => (setAnchor(d), setView('day'))} className={`text-xs font-semibold ${isToday ? 'rounded-full bg-forest px-1.5 text-white' : 'text-ink/60'}`}>
                  {d.getDate()}
                </button>
                {list.slice(0, view === 'month' ? 3 : 12).map((e) => (
                  <EventChip key={e.id} e={e} />
                ))}
                {list.length > (view === 'month' ? 3 : 12) && <p className="text-[11px] text-ink/55">+{list.length - (view === 'month' ? 3 : 12)} more</p>}
              </div>
            )
          })}
        </section>
      )}
    </div>
  )
}

// ------------------------------------------------------------ missed pickups

function MissedTab({ refresh, onOpen }) {
  const toast = useToast()
  const [status, setStatus] = useState('')
  const [rows, setRows] = useState(null)
  const [openId, setOpenId] = useState(null)
  const [notes, setNotes] = useState('')
  const [date, setDate] = useState(isoDate(1))
  const [slot, setSlot] = useState(null)
  const [tick, setTick] = useState(0)

  useEffect(() => {
    adminMissedPickups({ status, per_page: 50 }).then(({ data }) => setRows(data)).catch(() => setRows([]))
  }, [status, refresh, tick])

  const run = async (fn, message) => {
    try {
      await fn()
      toast(message)
      setNotes('')
      setTick((t) => t + 1)
    } catch (err) {
      toast(errorText(err), 'error')
    }
  }

  return (
    <div className="space-y-4">
      <select value={status} onChange={(e) => setStatus(e.target.value)} aria-label="Report status" className={`${inputClass()} sm:w-auto`}>
        <option value="">All reports</option>
        {['reported', 'under_review', 'confirmed', 'rescheduled', 'resolved', 'rejected'].map((s) => (
          <option key={s} value={s}>
            {s.replace('_', ' ')}
          </option>
        ))}
      </select>
      {!rows ? (
        <div className={`${panel} h-40 animate-pulse`} />
      ) : rows.length === 0 ? (
        <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No missed pickup reports.</p>
      ) : (
        <ul className="space-y-3">
          {rows.map((m) => (
            <li key={m.id} className={`${panel} space-y-3 p-4`}>
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <button type="button" onClick={() => onOpen(m.collection_request_id)} className="font-semibold text-ink hover:text-forest hover:underline">
                    {m.request?.request_code}
                  </button>
                  <p className="text-xs text-ink/55">
                    {m.resident?.name} · {m.reason_label} · {formatDate(m.reported_at, true)} · pickup {formatDate(m.request?.requested_date)} {m.request?.time_slot}
                  </p>
                </div>
                <Badge status={m.status} label={m.status_label} />
              </div>
              <p className="text-sm text-ink/80">{m.description}</p>
              {m.image_url && <img src={m.image_url} alt="Resident's photo" className="h-28 rounded-xl object-cover ring-1 ring-ink/10" />}
              {m.review_notes && <p className="text-xs text-ink/65">Review: {m.review_notes}</p>}
              {m.resolution_notes && <p className="text-xs text-forest">Outcome: {m.resolution_notes}</p>}
              {m.is_active && (
                <div className="border-t border-ink/10 pt-3">
                  {openId !== m.id ? (
                    <button type="button" onClick={() => (setOpenId(m.id), setNotes(''))} className="btn-outline px-4 py-1.5 text-xs">
                      Review
                    </button>
                  ) : (
                    <div className="space-y-3">
                      <textarea value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={2000} placeholder="Notes (the resident sees them)" aria-label="Review notes" className={`${inputClass()} min-h-[60px]`} />
                      <div className="flex flex-wrap gap-2">
                        {m.status === 'reported' && (
                          <button type="button" onClick={() => run(() => adminReviewMissedPickup(m.id, 'under_review', notes), 'Marked under review')} className="btn-outline px-4 py-1.5 text-xs">
                            Under review
                          </button>
                        )}
                        {m.status !== 'confirmed' && (
                          <button type="button" onClick={() => run(() => adminReviewMissedPickup(m.id, 'confirmed', notes), 'Missed pickup confirmed')} className="btn-outline px-4 py-1.5 text-xs">
                            Confirm missed
                          </button>
                        )}
                        <button type="button" disabled={!notes.trim()} onClick={() => run(() => adminReviewMissedPickup(m.id, 'rejected', notes), 'Report rejected')} className="rounded-full px-4 py-1.5 text-xs font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50 disabled:opacity-50">
                          Reject
                        </button>
                        <button type="button" disabled={notes.trim().length < 5} onClick={() => run(() => adminResolveMissedPickup(m.id, { action: 'resolve', resolution_notes: notes }), 'Resolved')} className="btn-outline px-4 py-1.5 text-xs disabled:opacity-50">
                          Resolve without new pickup
                        </button>
                      </div>
                      <div className="space-y-2 rounded-xl bg-white/70 p-3 ring-1 ring-ink/10">
                        <p className="text-xs font-semibold text-ink/70">Book a new pickup</p>
                        <SlotPicker date={date} onDate={(d) => (setDate(d), setSlot(null))} slotId={slot} onSlot={setSlot} label="New date" />
                        <button
                          type="button"
                          disabled={!slot || notes.trim().length < 5}
                          onClick={() => run(() => adminResolveMissedPickup(m.id, { action: 'reschedule', requested_date: date, pickup_time_slot_id: slot, resolution_notes: notes }), 'New pickup booked')}
                          className="btn-primary px-4 py-1.5 text-xs disabled:opacity-50"
                        >
                          Reschedule pickup
                        </button>
                        <p className="text-[11px] text-ink/55">Then assign a collector from the request panel.</p>
                      </div>
                    </div>
                  )}
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}

// ---------------------------------------------------------------- time slots

function SlotsTab() {
  const toast = useToast()
  const [slots, setSlots] = useState(null)
  const [form, setForm] = useState({ name: '', start_time: '08:00', end_time: '10:00', capacity: 20, operating_days: [6, 7, 1, 2, 3, 4], service_districts: '' })
  const [error, setError] = useState('')
  const load = () => adminTimeSlots().then(setSlots).catch((e) => setError(e.message))
  useEffect(() => {
    load()
  }, [])

  const save = async (e) => {
    e.preventDefault()
    setError('')
    try {
      await adminCreateTimeSlot({ ...form, capacity: Number(form.capacity), service_districts: form.service_districts ? form.service_districts.split(',').map((s) => s.trim()).filter(Boolean) : null })
      toast('Time slot added')
      setForm((f) => ({ ...f, name: '' }))
      load()
    } catch (err) {
      setError(errorText(err))
    }
  }
  const patch = async (slot, fields) => {
    try {
      await adminUpdateTimeSlot(slot.id, fields)
      toast('Time slot updated')
      load()
    } catch (err) {
      toast(errorText(err), 'error')
    }
  }
  const toggleDay = (d) => setForm((f) => ({ ...f, operating_days: f.operating_days.includes(d) ? f.operating_days.filter((x) => x !== d) : [...f.operating_days, d] }))

  return (
    <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_360px]">
      <div className={`${panel} overflow-x-auto`}>
        <table className="w-full min-w-[640px] text-left text-sm">
          <thead className="border-b border-ink/10 text-xs text-ink/55">
            <tr>
              {['Slot', 'Window', 'Capacity', 'Days', 'Districts', 'Active'].map((h) => (
                <th key={h} scope="col" className="px-4 py-3 font-semibold">
                  {h}
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-ink/[0.07]">
            {(slots ?? []).map((s) => (
              <tr key={s.id}>
                <td className="px-4 py-3 font-semibold">{s.name}</td>
                <td className="px-4 py-3 tabular-nums">{s.window}</td>
                <td className="px-4 py-3">
                  <input
                    type="number"
                    min="1"
                    defaultValue={s.capacity}
                    onBlur={(e) => Number(e.target.value) !== s.capacity && patch(s, { capacity: Number(e.target.value) })}
                    aria-label={`Capacity of ${s.name}`}
                    className="w-20 rounded-lg border border-ink/15 bg-white px-2 py-1"
                  />
                </td>
                <td className="px-4 py-3 text-xs">{s.operating_days.map((d) => WEEKDAYS.find(([v]) => v === d)?.[1].slice(0, 3)).join(' ')}</td>
                <td className="px-4 py-3 text-xs">{s.service_districts.length ? s.service_districts.join(', ') : 'All'}</td>
                <td className="px-4 py-3">
                  <input type="checkbox" checked={s.is_active} onChange={(e) => patch(s, { is_active: e.target.checked })} aria-label={`${s.name} active`} className="accent-[#1F4A2E]" />
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        <p className="px-4 py-2 text-xs text-ink/55">Switching a slot off stops new bookings; existing bookings stay.</p>
      </div>
      <form onSubmit={save} className={`${panel} space-y-3 p-5`} aria-label="Add a time slot">
        <h3 className="font-serif text-xl text-forest">Add a time slot</h3>
        <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder="Name, e.g. Early morning" required aria-label="Slot name" className={inputClass()} />
        <div className="grid grid-cols-3 gap-2">
          <input type="time" value={form.start_time} onChange={(e) => setForm({ ...form, start_time: e.target.value })} aria-label="Start time" className={inputClass()} />
          <input type="time" value={form.end_time} onChange={(e) => setForm({ ...form, end_time: e.target.value })} aria-label="End time" className={inputClass()} />
          <input type="number" min="1" value={form.capacity} onChange={(e) => setForm({ ...form, capacity: e.target.value })} aria-label="Capacity" className={inputClass()} />
        </div>
        <fieldset className="flex flex-wrap gap-1.5">
          <legend className="mb-1 text-xs font-semibold text-ink/70">Operating days</legend>
          {WEEKDAYS.map(([v, l]) => (
            <label key={v} className={`cursor-pointer rounded-full px-2.5 py-1 text-xs ring-1 ${form.operating_days.includes(v) ? 'bg-forest text-white ring-forest' : 'ring-ink/20'}`}>
              <input type="checkbox" checked={form.operating_days.includes(v)} onChange={() => toggleDay(v)} className="sr-only" />
              {l.slice(0, 3)}
            </label>
          ))}
        </fieldset>
        <input value={form.service_districts} onChange={(e) => setForm({ ...form, service_districts: e.target.value })} placeholder="Districts, comma separated (blank = all)" aria-label="Service districts" className={inputClass()} />
        <FormError message={error} />
        <button type="submit" className="btn-primary px-5 py-2 text-xs">
          Add slot
        </button>
      </form>
    </div>
  )
}

// ---------------------------------------------------------------------- page

export default function AdminCollectionScheduling() {
  const { user } = useAuth()
  const canManage = hasPermission(user, 'pickups.manage')
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') ?? 'requests'
  const openId = params.get('open')
  const [stats, setStats] = useState(null)
  const [preset, setPreset] = useState(null)
  const [refreshOwn, setRefresh] = useState(0)
  // Live: other people's changes show up without a reload.
  const refresh = refreshOwn + useLiveVersion(['pickups'], { staff: true })

  const loadStats = useCallback(() => {
    adminSchedulingStats().then(setStats).catch(() => {})
  }, [])
  useEffect(() => {
    if (!isDemoMode && canManage) loadStats()
  }, [canManage, loadStats, refresh])

  const setParam = (key, value) => {
    const next = new URLSearchParams(params)
    value ? next.set(key, value) : next.delete(key)
    setParams(next, { replace: true })
  }

  if (!canManage) {
    return (
      <DashboardShell active="Collection Scheduling">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>Scheduling pickups needs the pickup management permission.</p>
      </DashboardShell>
    )
  }

  return (
    <DashboardShell active="Collection Scheduling">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Collection scheduling</h1>
        <p className="mt-1 max-w-2xl text-sm text-ink/70">Approve requests, plan pickups by slot, assign collectors and vehicles, and handle missed pickups.</p>
      </div>
      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Scheduling needs the EcoCycle API.</p>
      ) : (
        <>
          <div className="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-7">
            {CARDS.map(([key, label, filter]) => (
              <StatCard
                key={key}
                value={stats?.[key]}
                label={label}
                tone={key === 'missed' || key === 'pending' ? 'warn' : 'default'}
                onClick={() => {
                  setParam('tab', 'requests')
                  setPreset({ ...filter, at: Date.now() })
                }}
              />
            ))}
          </div>
          <div className="mb-4 flex flex-wrap gap-1 rounded-full bg-ink/[0.04] p-1" role="tablist" aria-label="Scheduling views">
            {[
              ['requests', 'Requests'],
              ['calendar', 'Calendar'],
              ['missed', 'Missed pickups'],
              ['slots', 'Time slots'],
            ].map(([value, label]) => (
              <button key={value} type="button" role="tab" aria-selected={tab === value} onClick={() => setParam('tab', value)} className={`rounded-full px-4 py-1.5 text-xs font-semibold ${tab === value ? 'bg-forest text-white shadow' : 'text-ink/70 hover:text-forest'}`}>
                {label}
              </button>
            ))}
          </div>
          {tab === 'requests' && <RequestsTab preset={preset} onOpen={(id) => setParam('open', id)} refresh={refresh} />}
          {tab === 'calendar' && <CalendarTab onOpen={(id) => setParam('open', id)} refresh={refresh} />}
          {tab === 'missed' && <MissedTab onOpen={(id) => setParam('open', id)} refresh={refresh} />}
          {tab === 'slots' && <SlotsTab />}
        </>
      )}
      <CollectionDrawer requestId={openId} onClose={() => setParam('open', null)} onChanged={() => setRefresh((r) => r + 1)} />
    </DashboardShell>
  )
}
