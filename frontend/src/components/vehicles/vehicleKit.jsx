import { useEffect, useRef } from 'react'
import { useAuth } from '../../auth'
import { useNotifications } from '../../notifications'

// Shared bits for the vehicle pages (STEP 12).

export const VEHICLE_TYPES = [
  ['van', 'Van'],
  ['truck', 'Truck'],
  ['pickup', 'Pickup'],
  ['rickshaw_van', 'Rickshaw van'],
  ['electric_cart', 'Electric cart'],
]
export const ENERGY_TYPES = [
  ['diesel', 'Diesel'],
  ['petrol', 'Petrol'],
  ['cng', 'CNG'],
  ['lpg', 'LPG'],
  ['electric', 'Electric'],
  ['manual', 'Manual'],
]
export const VEHICLE_STATUSES = [
  ['available', 'Available'],
  ['in_service', 'In service'],
  ['maintenance', 'Maintenance'],
  ['retired', 'Retired'],
]
export const DOCUMENT_TYPES = [
  ['registration', 'Registration'],
  ['insurance', 'Insurance'],
  ['fitness', 'Fitness certificate'],
  ['tax_token', 'Tax token'],
]
export const MAINTENANCE_TYPES = [
  ['service', 'Service'],
  ['repair', 'Repair'],
  ['tyre', 'Tyre'],
  ['inspection', 'Inspection'],
  ['cleaning', 'Cleaning'],
  ['other', 'Other'],
]
export const PURPOSES = [
  ['collection', 'Collection'],
  ['cleanup', 'Cleanup'],
  ['maintenance', 'Maintenance'],
  ['other', 'Other'],
]
export const label = (list, v) => list.find(([k]) => k === v)?.[1] ?? v ?? '—'

export const money = (v) => (v == null ? '—' : `৳${Number(v).toLocaleString('en-US', { maximumFractionDigits: 2 })}`)
export const km = (v) => (v == null ? '—' : `${Number(v).toLocaleString('en-US', { maximumFractionDigits: 1 })} km`)
export const fmtDate = (iso, time = false) =>
  iso ? new Date(iso.length === 10 ? `${iso}T00:00:00` : iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', ...(time ? { hour: '2-digit', minute: '2-digit' } : {}) }) : '—'
/** For <input type="datetime-local">: local time now. */
export const nowLocal = () => {
  const d = new Date()
  d.setMinutes(d.getMinutes() - d.getTimezoneOffset())
  return d.toISOString().slice(0, 16)
}
export const toIso = (local) => (local ? new Date(local).toISOString() : null)

const STATUS_TONE = {
  available: 'bg-[#E3EED8] text-[#2F6B2A]',
  in_service: 'bg-[#DCEBF0] text-[#1E5B6E]',
  maintenance: 'bg-[#FCEFD9] text-[#6E3B08]',
  retired: 'bg-ink/[0.08] text-ink/60',
}
export function StatusPill({ status, archived }) {
  if (archived) return <span className="inline-flex rounded-full bg-ink/[0.08] px-2.5 py-1 text-[11px] font-semibold text-ink/60">Archived</span>
  return <span className={`inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-semibold ${STATUS_TONE[status] ?? ''}`}>{label(VEHICLE_STATUSES, status)}</span>
}

// Document state: text + icon, never colour alone.
const DOC = {
  valid: ['bg-[#E3EED8] text-[#2F6B2A]', '✓', 'Valid'],
  expiring_soon: ['bg-[#FCEFD9] text-[#6E3B08]', '!', 'Expiring soon'],
  expired: ['bg-red-50 text-red-800 ring-1 ring-red-200', '✕', 'Expired'],
  missing: ['bg-ink/[0.07] text-ink/70', '?', 'Missing'],
  renewed: ['bg-ink/[0.05] text-ink/55', '↻', 'Renewed'],
  archived: ['bg-ink/[0.05] text-ink/55', '–', 'Archived'],
}
export function DocBadge({ state, title }) {
  const [tone, icon, text] = DOC[state] ?? DOC.missing
  return (
    <span title={title} className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-semibold ${tone}`}>
      <span aria-hidden="true" className="font-bold">
        {icon}
      </span>
      {text}
    </span>
  )
}

export const nextServiceText = (n) => {
  if (!n || n.state === 'unknown') return 'No service plan'
  const parts = [n.due_on && `${fmtDate(n.due_on)}${n.days_left != null ? ` (${n.days_left < 0 ? `${-n.days_left} days late` : `in ${n.days_left} days`})` : ''}`, n.due_km != null && `${km(n.due_km)}${n.km_left != null ? ` (${n.km_left < 0 ? `${km(-n.km_left)} over` : `${km(n.km_left)} left`})` : ''}`]
  return parts.filter(Boolean).join(' or ')
}

/**
 * Live updates (STEP 12): calls `onChange(event)` when a vehicle changes. Staff hear every
 * vehicle on the private `vehicles` channel; a collector hears their own vehicle on their
 * user channel. Calls are bunched (300 ms) so a burst of changes reloads once.
 */
export function useVehicleLive(onChange, { staff = true } = {}) {
  const { echo } = useNotifications()
  const { user } = useAuth()
  const ref = useRef(onChange)
  ref.current = onChange

  useEffect(() => {
    if (!echo || !user) return undefined
    let timer
    const handler = (e) => {
      clearTimeout(timer)
      timer = setTimeout(() => ref.current(e), 300)
    }
    const channel = echo.private(staff ? 'vehicles' : `users.${user.id}`)
    channel.listen('.vehicle.changed', handler)
    return () => {
      clearTimeout(timer)
      channel.stopListening('.vehicle.changed', handler)
    }
  }, [echo, user, staff])
}

/** A small confirmation dialog used for retire, archive, release and void. */
export function ConfirmBox({ title, children, confirmLabel = 'Confirm', danger = false, busy = false, onConfirm, onCancel }) {
  return (
    <div className="fixed inset-0 z-[60] grid place-items-center bg-ink/40 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-label={title}>
      <div className="w-full max-w-md space-y-3 rounded-2xl bg-[#FBFAF5] p-5 shadow-2xl">
        <h2 className="font-serif text-2xl text-forest">{title}</h2>
        <div className="space-y-2 text-sm text-ink/75">{children}</div>
        <div className="flex justify-end gap-2 pt-2">
          <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
            Cancel
          </button>
          <button
            type="button"
            disabled={busy}
            onClick={onConfirm}
            className={`rounded-full px-5 py-2 text-xs font-semibold text-white disabled:opacity-50 ${danger ? 'bg-red-700 hover:bg-red-800' : 'bg-forest hover:bg-forest-700'}`}
          >
            {busy ? 'Working…' : confirmLabel}
          </button>
        </div>
      </div>
    </div>
  )
}
