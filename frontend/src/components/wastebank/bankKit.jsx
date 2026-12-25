// STEP 19: shared pieces for the waste bank pages. Money arrives as decimal strings ("1250.50")
// and is only ever formatted as text here, never turned into a JS number (no float money).
// Every status is text plus an icon, never colour alone.
import { useCallback, useReducer, useRef, useState } from 'react'
import ConfirmDialog from '../ui/ConfirmDialog'
import { useToast } from '../ui/Toast'

export { fmtDate, fmtDateTime, firstError, selectClass, Loading, Empty, TZ } from '../centers/centerKit'

/** "1250.5" -> "৳ 1,250.50" (string work only). */
export function bdt(value, { sign = false } = {}) {
  if (value == null || value === '') return '–'
  let s = String(value).trim()
  let neg = false
  if (s.startsWith('-')) {
    neg = true
    s = s.slice(1)
  }
  const [int, dec = ''] = s.split('.')
  const grouped = int.replace(/\B(?=(\d{3})+(?!\d))/g, ',')
  const out = `৳ ${grouped}.${(dec + '00').slice(0, 2)}`
  return neg ? `− ${out}` : sign ? `+ ${out}` : out
}

/** Compare two decimal strings with 2 decimals, without floats. */
export function cmpMoney(a, b) {
  const n = (v) => {
    const [i, d = ''] = String(v ?? '0').replace('-', '').split('.')
    const cents = BigInt(i || '0') * 100n + BigInt((d + '00').slice(0, 2))
    return String(v ?? '').trim().startsWith('-') ? -cents : cents
  }
  const x = n(a)
  const y = n(b)
  return x === y ? 0 : x > y ? 1 : -1
}

export const MONEY_RE = /^\d{1,8}(\.\d{1,2})?$/

function Chip({ meta, size = 'sm' }) {
  return (
    <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full font-semibold ring-1 ${meta.tone} ${size === 'lg' ? 'px-3 py-1.5 text-sm' : 'px-2.5 py-1 text-[11px]'}`}>
      <span aria-hidden="true">{meta.icon}</span>
      {meta.label}
    </span>
  )
}

const GOOD = 'bg-[#E6F2E3] text-[#1F5C2E] ring-[#1F5C2E]/20'
const WAIT = 'bg-[#FDF3E1] text-[#7A4A05] ring-[#7A4A05]/20'
const BAD = 'bg-[#FDE8E4] text-[#8A2414] ring-[#8A2414]/20'
const GREY = 'bg-ink/5 text-ink/70 ring-ink/15'
const INFO = 'bg-sage-50 text-forest ring-forest/15'

export const DEPOSIT_STATUS = {
  pending_price: { label: 'Waiting for a price', icon: '⏳', tone: WAIT },
  pending_review: { label: 'Waiting for review', icon: '⏳', tone: WAIT },
  credited: { label: 'Credited', icon: '✓', tone: GOOD },
  rejected: { label: 'Not credited', icon: '✕', tone: BAD },
  reversed: { label: 'Reversed', icon: '↺', tone: GREY },
}
export const REDEMPTION_STATUS = {
  pending: { label: 'Waiting for approval', icon: '⏳', tone: WAIT },
  approved: { label: 'Approved, not paid yet', icon: '✓', tone: INFO },
  paid: { label: 'Paid', icon: '৳', tone: GOOD },
  rejected: { label: 'Rejected', icon: '✕', tone: BAD },
  cancelled: { label: 'Cancelled', icon: '⊘', tone: GREY },
  expired: { label: 'Expired', icon: '⌛', tone: GREY },
}
export const PRICE_STATUS = {
  active: { label: 'Active', icon: '✓', tone: GOOD },
  suggested: { label: 'Waiting for approval', icon: '…', tone: WAIT },
  rejected: { label: 'Rejected', icon: '✕', tone: BAD },
  cancelled: { label: 'Cancelled', icon: '⊘', tone: GREY },
}
export const CORRECTION_STATUS = {
  applied: { label: 'Applied', icon: '✓', tone: GOOD },
  waiting: { label: 'Waiting for an admin', icon: '⏳', tone: WAIT },
  dismissed: { label: 'Not taken back', icon: '⊘', tone: GREY },
}
export const ADJUSTMENT_STATUS = {
  pending: { label: 'Needs a second admin', icon: '⏳', tone: WAIT },
  applied: { label: 'Applied', icon: '✓', tone: GOOD },
  rejected: { label: 'Rejected', icon: '✕', tone: BAD },
}
export const TREND = {
  up: { label: 'Up', icon: '▲', tone: GOOD },
  down: { label: 'Down', icon: '▼', tone: BAD },
  same: { label: 'Same', icon: '＝', tone: GREY },
  new: { label: 'New', icon: '✦', tone: INFO },
}
export const METHODS = [
  { value: 'cash_at_center', label: 'Cash at a recycling center', hint: 'Collect it at the counter with a 6-digit code.' },
  { value: 'mobile_wallet', label: 'Mobile wallet', hint: 'bKash, Nagad, Rocket or Upay. Staff send it by hand.' },
  { value: 'bank_transfer', label: 'Bank transfer', hint: 'Staff send it by hand to your bank account.' },
]
export const methodLabel = (m) => METHODS.find((x) => x.value === m)?.label ?? m

const badge = (map) =>
  function StatusBadge({ status, size }) {
    return <Chip meta={map[status] ?? { label: status, icon: '•', tone: GREY }} size={size} />
  }
export const DepositBadge = badge(DEPOSIT_STATUS)
export const RedemptionBadge = badge(REDEMPTION_STATUS)
export const PriceBadge = badge(PRICE_STATUS)
export const CorrectionBadge = badge(CORRECTION_STATUS)
export const AdjustmentBadge = badge(ADJUSTMENT_STATUS)
export const TrendBadge = badge(TREND)

/** A sample (example) price is marked so nobody mistakes it for a market price. */
export const SampleTag = () => (
  <span className="ml-1 rounded bg-[#FDF3E1] px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-[#7A4A05]" title="Example price for development, not a market price">
    Example
  </span>
)

/** Runs one action at a time: a second click while it runs does nothing. */
export function useBusy() {
  const [busy, setBusy] = useState(false)
  const running = useRef(false)
  const run = useCallback(async (fn) => {
    if (running.current) return undefined
    running.current = true
    setBusy(true)
    try {
      return await fn()
    } finally {
      running.current = false
      setBusy(false)
    }
  }, [])
  return [busy, run]
}

/**
 * A version number for a page's fetches: it goes up with every live update AND after the user's
 * own actions, so the page is right even when the WebSocket server is down.
 */
export function useVersion(live) {
  const [tick, bump] = useReducer((x) => x + 1, 0)
  return [`${live}:${tick}`, bump]
}

/** A toast that also refreshes the page after a successful action (`onChanged`). */
export function useNotify(onChanged) {
  const toast = useToast()
  return useCallback((message, type = 'success') => {
    toast(message, type)
    if (type !== 'error') onChanged?.()
  }, [toast, onChanged])
}

/** A random key so a retried request is the same request on the server. */
export const clientKey = () => (crypto?.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2)}`)

/**
 * Confirm a money or status action. `reason`: ask for a written reason (min 3 characters).
 * The amount and the person's name are in `children`, so nobody pays the wrong person.
 */
export function ActionDialog({ open, title, children, confirmLabel, onConfirm, onCancel, busy, danger, reason = false, reasonLabel = 'Reason', extra }) {
  const [text, setText] = useState('')
  const ok = !reason || text.trim().length >= 3
  return (
    <ConfirmDialog
      open={open}
      title={title}
      confirmLabel={confirmLabel}
      busy={busy}
      danger={danger}
      onCancel={() => {
        setText('')
        onCancel()
      }}
      onConfirm={() => ok && onConfirm(text.trim(), () => setText(''))}
    >
      {children}
      {extra}
      {reason && (
        <label className="mt-4 block text-sm">
          <span className="font-semibold text-ink/80">{reasonLabel}</span>
          <textarea value={text} onChange={(e) => setText(e.target.value)} rows={2} maxLength={255} className="mt-1 w-full rounded-xl border border-ink/15 bg-white px-3 py-2 text-sm" />
          {!ok && text.length > 0 && <span className="text-xs text-red-700">At least 3 characters.</span>}
        </label>
      )}
    </ConfirmDialog>
  )
}

export function Stat({ label, value, hint, strong = false }) {
  return (
    <div className={`rounded-2xl p-4 ring-1 ${strong ? 'bg-[#E6F2E3] ring-[#1F5C2E]/20' : 'bg-[#FBFAF5] ring-ink/[0.06]'}`}>
      <p className="text-xs font-medium text-ink/60">{label}</p>
      <p className={`mt-1 font-serif ${strong ? 'text-3xl text-forest' : 'text-2xl text-ink'}`}>{value}</p>
      {hint && <p className="mt-1 text-xs text-ink/55">{hint}</p>}
    </div>
  )
}

export function Tabs({ tabs, value, onChange }) {
  return (
    <div role="tablist" className="mb-5 flex flex-wrap gap-2">
      {tabs.map(([key, label, count]) => (
        <button
          key={key}
          role="tab"
          aria-selected={value === key}
          onClick={() => onChange(key)}
          className={`rounded-full px-4 py-2 text-sm font-semibold ring-1 transition ${value === key ? 'bg-forest text-white ring-forest' : 'bg-white text-ink/75 ring-ink/15 hover:bg-sage-50'}`}
        >
          {label}
          {count > 0 && <span className={`ml-2 rounded-full px-1.5 text-[11px] ${value === key ? 'bg-white/20' : 'bg-[#E9A23B] text-white'}`}>{count}</span>}
        </button>
      ))}
    </div>
  )
}

export const inputCls = 'w-full rounded-xl border border-ink/15 bg-white px-3 py-2 text-sm focus:border-forest focus:outline-none focus:ring-2 focus:ring-forest/20'
export const labelCls = 'block text-sm font-semibold text-ink/80'
