// Shared pieces for waste collection (STEP 10). Values match the backend enums:
// CollectionRequestType, CollectionRequestStatus, CollectionStatus, MissedPickupReason.
import { useEffect, useState } from 'react'
import { getSlotAvailability } from '../../api'
import { formatDate } from '../reports/reportKit'

export const REQUEST_TYPES = [
  ['regular_household', 'Regular household waste'],
  ['recyclable', 'Recyclable waste'],
  ['organic', 'Organic waste'],
  ['e_waste', 'E-waste collection'],
  ['bulk', 'Bulk waste collection'],
  ['construction', 'Construction waste collection'],
  ['special', 'Special waste collection'],
  ['report_cleanup', 'Report-based cleanup collection'],
]

export const REQUEST_STATUSES = [
  ['pending', 'Pending approval'],
  ['approved', 'Approved'],
  ['scheduled', 'Scheduled'],
  ['assigned', 'Collector assigned'],
  ['in_progress', 'Collection in progress'],
  ['completed', 'Completed'],
  ['partially_completed', 'Partially completed'],
  ['missed', 'Missed'],
  ['cancelled', 'Cancelled'],
  ['rejected', 'Rejected'],
]

export const UNITS = [
  ['kg', 'kg'],
  ['item', 'items'],
  ['liter', 'litres'],
]

export const MISSED_REASONS = [
  ['collector_no_show', 'Collector did not arrive'],
  ['delayed', 'Delayed beyond the confirmed window'],
  ['partial_collection', 'Only part of the waste was collected'],
  ['wrongly_completed', 'Wrongly marked as completed'],
  ['cancelled_unnotified', 'Cancelled without notice'],
]

export const WEEKDAYS = [
  [1, 'Monday'],
  [2, 'Tuesday'],
  [3, 'Wednesday'],
  [4, 'Thursday'],
  [5, 'Friday'],
  [6, 'Saturday'],
  [7, 'Sunday'],
]

const tone = {
  pending: 'bg-[#E4E3F1] text-[#433E7A]',
  approved: 'bg-[#DCEBF0] text-[#1E5B6E]',
  scheduled: 'bg-[#EEF0D9] text-[#55611B]',
  assigned: 'bg-[#E3EED8] text-[#2F6B2A]',
  in_progress: 'bg-[#F8E5CF] text-[#8A4B0F]',
  en_route: 'bg-[#F8E5CF] text-[#8A4B0F]',
  arrived: 'bg-[#F8E5CF] text-[#8A4B0F]',
  collecting: 'bg-[#F8E5CF] text-[#8A4B0F]',
  completed: 'bg-forest text-white',
  collected: 'bg-forest text-white',
  delivered: 'bg-forest text-white',
  partially_completed: 'bg-[#FCEFD9] text-[#6E3B08] ring-1 ring-[#E9A23B]/50',
  partially_collected: 'bg-[#FCEFD9] text-[#6E3B08] ring-1 ring-[#E9A23B]/50',
  missed: 'bg-red-50 text-red-800 ring-1 ring-red-200',
  failed: 'bg-red-50 text-red-800 ring-1 ring-red-200',
  rejected: 'bg-red-50 text-red-800 ring-1 ring-red-200',
  cancelled: 'bg-ink/[0.08] text-ink/70',
  reported: 'bg-[#E4E3F1] text-[#433E7A]',
  under_review: 'bg-[#F8E5CF] text-[#8A4B0F]',
  confirmed: 'bg-red-50 text-red-800 ring-1 ring-red-200',
  rescheduled: 'bg-[#DCEBF0] text-[#1E5B6E]',
  resolved: 'bg-forest text-white',
}

export function Badge({ status, label }) {
  return (
    <span className={`inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-semibold ${tone[status] ?? tone.cancelled}`}>
      {label ?? REQUEST_STATUSES.find(([v]) => v === status)?.[1] ?? status}
    </span>
  )
}

export const errorText = (err) => Object.values(err?.fields || {})[0] || err?.message || 'Something went wrong.'

/** "Tue 5 Jan 2027 · Morning 08:00–10:00". */
export const whenText = (r) => [r.requested_date && formatDate(r.requested_date), r.time_slot && `${r.time_slot.name} ${r.time_slot.window}`].filter(Boolean).join(' · ')

/** Local Y-m-d, `days` from today. */
export const isoDate = (days = 0) => {
  const d = new Date()
  d.setDate(d.getDate() + days)
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

/**
 * Date + slot chooser. Availability always comes from the server (and the booking checks it
 * again), so a slot shown as free can still be refused if someone else takes the last place.
 */
export function SlotPicker({ date, onDate, slotId, onSlot, addressId, ignoreRequestId, error, label = 'Pickup date' }) {
  const [slots, setSlots] = useState(null)
  const [loadError, setLoadError] = useState('')

  useEffect(() => {
    if (!date) return setSlots(null)
    let live = true
    setSlots(null)
    getSlotAvailability(date, addressId, ignoreRequestId)
      .then((d) => live && (setSlots(d.slots), setLoadError('')))
      .catch((e) => live && setLoadError(e.message))
    return () => {
      live = false
    }
  }, [date, addressId, ignoreRequestId])

  return (
    <fieldset className="space-y-3">
      <div>
        <label htmlFor="slot-date" className="text-sm font-semibold text-ink">
          {label}
        </label>
        <input
          id="slot-date"
          type="date"
          value={date}
          min={isoDate(0)}
          max={isoDate(60)}
          onChange={(e) => onDate(e.target.value)}
          className="mt-1.5 w-full rounded-xl border border-ink/15 bg-white px-3 py-2.5 text-sm focus:border-leaf focus:outline-none focus:ring-4 focus:ring-leaf/20 sm:w-60"
        />
      </div>
      <legend className="sr-only">Time slot</legend>
      {!date ? null : loadError ? (
        <p className="text-sm text-red-700">{loadError}</p>
      ) : !slots ? (
        <div className="h-24 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
      ) : slots.length === 0 ? (
        <p className="text-sm text-ink/60">No time slots are set up yet.</p>
      ) : (
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3" role="radiogroup" aria-label="Time slot">
          {slots.map((s) => (
            <label
              key={s.id}
              className={`flex cursor-pointer flex-col rounded-xl p-3 text-sm ring-1 transition ${
                !s.available ? 'cursor-not-allowed bg-ink/[0.03] text-ink/45 ring-ink/10' : slotId === s.id ? 'bg-sage-100 ring-2 ring-forest' : 'bg-white ring-ink/15 hover:ring-forest/40'
              }`}
            >
              <span className="flex items-center gap-2">
                <input type="radio" name="slot" value={s.id} checked={slotId === s.id} disabled={!s.available} onChange={() => onSlot(s.id)} className="accent-[#1F4A2E]" />
                <span className="font-semibold">{s.name}</span>
                <span className="ml-auto tabular-nums text-xs">{s.window}</span>
              </span>
              <span className="mt-1 text-xs">{s.available ? `${s.remaining} place${s.remaining === 1 ? '' : 's'} left` : s.reason}</span>
            </label>
          ))}
        </div>
      )}
      {error && (
        <p className="text-sm font-medium text-red-700" role="alert">
          {error}
        </p>
      )}
    </fieldset>
  )
}

const EVENT_TITLE = { rescheduled: 'Rescheduled', assignment: 'Reassigned', missed_report: 'Missed pickup report', note: 'Note' }

/** Status changes, oldest first. `staff` shows names. */
export function CollectionTimeline({ history, staff = false }) {
  if (!history?.length) return <p className="text-sm text-ink/60">No updates yet.</p>
  const label = (v) => REQUEST_STATUSES.find(([s]) => s === v)?.[1] ?? v?.replaceAll('_', ' ')
  return (
    <ol className="relative space-y-4 border-l-2 border-sage-100 pl-5">
      {history.map((h) => (
        <li key={h.id} className="relative">
          <span className={`absolute -left-[27px] top-1 h-3 w-3 rounded-full ring-4 ring-[#FBFAF5] ${h.event === 'status' ? 'bg-forest' : 'bg-ink/30'}`} aria-hidden="true" />
          <p className="text-sm font-semibold capitalize text-ink">{EVENT_TITLE[h.event] ?? label(h.new_status)}</p>
          <p className="text-xs text-ink/55">
            {formatDate(h.created_at, true)} · {staff ? (h.changed_by?.name ?? 'System') : h.changed_by_label}
          </p>
          {h.notes && <p className="mt-1 rounded-lg bg-white/70 px-3 py-2 text-sm text-ink/80 ring-1 ring-ink/[0.06]">{h.notes}</p>}
        </li>
      ))}
    </ol>
  )
}

/** Request → approved → scheduled → assigned → on the way → completed. */
export function CollectionProgress({ request }) {
  const steps = [
    ['Requested', ['pending']],
    ['Approved', ['approved']],
    ['Scheduled', ['scheduled']],
    ['Collector assigned', ['assigned']],
    ['On the way', ['in_progress']],
    ['Completed', ['completed', 'partially_completed']],
  ]
  if (['cancelled', 'rejected', 'missed'].includes(request.status)) {
    return (
      <p className={`rounded-xl px-4 py-3 text-sm font-medium ring-1 ${request.status === 'missed' ? 'bg-red-50 text-red-800 ring-red-200' : 'bg-ink/[0.04] text-ink/75 ring-ink/10'}`}>
        This pickup is {request.status_label.toLowerCase()}.
        {request.rejection_reason ? ` ${request.rejection_reason}` : ''}
        {request.cancellation_reason ? ` ${request.cancellation_reason}` : ''}
      </p>
    )
  }
  const at = steps.findIndex(([, s]) => s.includes(request.status))
  const run = request.collection?.status
  const sub = { en_route: 'On the way', arrived: 'Arrived', collecting: 'Collecting' }[run]
  return (
    <div>
      <ol className="grid grid-cols-6 gap-1" aria-label="Progress">
        {steps.map(([name], i) => (
          <li key={name} className="text-center">
            <span className={`block h-1.5 rounded-full ${i <= at ? 'bg-forest' : 'bg-ink/10'}`} />
            <span className={`mt-1.5 hidden text-[10px] font-semibold sm:block ${i === at ? 'text-forest' : 'text-ink/45'}`} aria-current={i === at ? 'step' : undefined}>
              {name}
            </span>
          </li>
        ))}
      </ol>
      {sub && <p className="mt-2 text-xs font-semibold text-[#8A4B0F]">Collector: {sub}</p>}
    </div>
  )
}
