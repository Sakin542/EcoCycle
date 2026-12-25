// STEP 20: shared pieces for the marketplace, reuse board and moderation pages. Kg and money are
// decimal strings, formatted as text only. Status is always text plus an icon, never colour alone.
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { reportContent } from '../../api'
import { useToast } from '../ui/Toast'
import { ActionDialog, bdt, firstError, inputCls, labelCls, useBusy } from '../wastebank/bankKit'

export * from '../wastebank/bankKit'

const GOOD = 'bg-[#E6F2E3] text-[#1F5C2E] ring-[#1F5C2E]/20'
const WAIT = 'bg-[#FDF3E1] text-[#7A4A05] ring-[#7A4A05]/20'
const BAD = 'bg-[#FDE8E4] text-[#8A2414] ring-[#8A2414]/20'
const GREY = 'bg-ink/5 text-ink/70 ring-ink/15'
const INFO = 'bg-sage-50 text-forest ring-forest/15'

export const LISTING_STATUS = {
  draft: { label: 'Draft', icon: '✎', tone: GREY },
  in_review: { label: 'Being checked', icon: '⏳', tone: WAIT },
  active: { label: 'Active', icon: '✓', tone: GOOD },
  paused: { label: 'Paused', icon: '⏸', tone: GREY },
  sold_out: { label: 'Sold out', icon: '★', tone: INFO },
  expired: { label: 'Expired', icon: '⌛', tone: GREY },
  removed: { label: 'Removed', icon: '✕', tone: BAD },
}
export const VERIFICATION_STATUS = {
  pending: { label: 'Waiting for a check', icon: '⏳', tone: WAIT },
  approved: { label: 'Verified', icon: '✓', tone: GOOD },
  rejected: { label: 'Not approved', icon: '✕', tone: BAD },
  expired: { label: 'Expired', icon: '⌛', tone: GREY },
  revoked: { label: 'Withdrawn', icon: '⊘', tone: GREY },
}
export const FLAG_STATUS = {
  open: { label: 'Open', icon: '●', tone: WAIT },
  confirmed: { label: 'Confirmed', icon: '✓', tone: BAD },
  dismissed: { label: 'Dismissed', icon: '⊘', tone: GREY },
}
export const REASONS = [
  ['unsafe', 'Unsafe item'],
  ['fake', 'Fake or misleading'],
  ['asks_money', 'Asks for money or a code'],
  ['not_allowed', 'Not allowed here'],
  ['spam', 'Spam'],
  ['offensive', 'Offensive'],
  ['other', 'Something else'],
]
export const reasonLabel = (r) => REASONS.find(([k]) => k === r)?.[1] ?? r
export const SOURCE_LABEL = { user: 'Report by a person', text_rules: 'Automatic text check', photo_check: 'Automatic photo check', model: 'Model' }

export function Chip({ meta, size = 'sm' }) {
  return (
    <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full font-semibold ring-1 ${meta.tone} ${size === 'lg' ? 'px-3 py-1.5 text-sm' : 'px-2.5 py-1 text-[11px]'}`}>
      <span aria-hidden="true">{meta.icon}</span>
      {meta.label}
    </span>
  )
}
const fallback = (label) => ({ label, icon: '•', tone: GREY })
export const ListingBadge = ({ status, size }) => <Chip meta={LISTING_STATUS[status] ?? fallback(status)} size={size} />
export const VerificationBadge = ({ status, size }) => <Chip meta={VERIFICATION_STATUS[status] ?? fallback(status)} size={size} />
export const FlagBadge = ({ status }) => <Chip meta={FLAG_STATUS[status] ?? fallback(status)} />

/** The calculated badge (never typed): shown only when the API says verified. */
export function VerifiedBadge({ party }) {
  if (!party?.verified) return null
  return (
    <span className="inline-flex items-center gap-1 rounded-full bg-[#1F5C2E] px-2.5 py-0.5 text-[11px] font-semibold text-white" title="Checked by EcoCycle">
      <span aria-hidden="true">✔</span>
      {party.badge}
    </span>
  )
}

export const kg = (v) => (v == null ? '–' : `${String(v).replace(/\.00$/, '')} kg`)
export const perKg = (v) => (v == null ? 'Open to offers' : `${bdt(v)}/kg`)

export function placeText(location) {
  if (!location) return ''
  return [location.area, location.upazila, location.district].filter(Boolean).join(', ')
}

/** A listing in a grid: photo, title, price, kg, area, badge. */
export function ListingCard({ l }) {
  return (
    <Link to={`/dashboard/marketplace/listings/${l.id}`} className="group flex h-full min-w-0 flex-col overflow-hidden rounded-2xl bg-[#FBFAF5] shadow-card ring-1 ring-ink/[0.06] transition hover:-translate-y-0.5 hover:shadow-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-forest">
      <div className="relative aspect-[4/3] bg-sage-50">
        {l.photos?.[0]?.url ? <img src={l.photos[0].url} alt="" className="h-full w-full object-cover" loading="lazy" /> : (
          <div className="grid h-full place-items-center text-4xl text-forest/40" aria-hidden="true">{l.kind === 'buy' ? '⇄' : '♻'}</div>
        )}
        <span className="absolute left-2 top-2 rounded-full bg-white/90 px-2 py-0.5 text-[11px] font-semibold text-forest">{l.kind_label}</span>
        {l.status !== 'active' && <span className="absolute right-2 top-2"><ListingBadge status={l.status} /></span>}
      </div>
      <div className="flex min-w-0 flex-1 flex-col gap-1 p-3">
        <p className="truncate font-semibold text-forest group-hover:underline">{l.title}</p>
        <p className="text-sm font-semibold">{perKg(l.price_per_kg)}<span className="ml-1 font-normal text-ink/60">· {kg(l.remaining_kg)} left</span></p>
        <p className="truncate text-xs text-ink/60">{l.category?.name}{l.item ? ` · ${l.item.name}` : ''}{l.expected_grade ? ` · grade ${l.expected_grade} (estimate)` : ''}</p>
        <p className="mt-auto truncate pt-1 text-xs text-ink/55"><span aria-hidden="true">📍 </span>{placeText(l.location)}{l.distance_km != null ? ` · about ${l.distance_km} km` : ''}</p>
        <div className="flex flex-wrap items-center gap-1"><VerifiedBadge party={l.party} /></div>
      </div>
    </Link>
  )
}

/** "Report" with a reason; the owner is never told who reported. */
export function ReportButton({ type, id, label = 'Report', className = 'text-xs text-ink/60 underline hover:text-[#8A2414]' }) {
  const toast = useToast()
  const [open, setOpen] = useState(false)
  const [reason, setReason] = useState('')
  const [busy, run] = useBusy()
  return (
    <>
      <button type="button" onClick={() => setOpen(true)} className={className}><span aria-hidden="true">⚑ </span>{label}</button>
      <ActionDialog
        open={open}
        title="Report this"
        confirmLabel="Send report"
        busy={busy}
        onCancel={() => (setOpen(false), setReason(''))}
        onConfirm={(detail, reset) => {
          if (!reason) return toast('Choose a reason.', 'error')
          run(() => reportContent(type, id, reason, detail).then(() => (toast('Thank you. Our team will check it.'), reset(), setOpen(false), setReason(''))).catch((e) => toast(firstError(e), 'error')))
        }}
        extra={
          <fieldset className="mt-3">
            <legend className={labelCls}>Reason</legend>
            <div className="mt-2 grid gap-1.5">
              {REASONS.map(([k, l]) => (
                <label key={k} className="flex items-center gap-2 text-sm"><input type="radio" name="report-reason" value={k} checked={reason === k} onChange={() => setReason(k)} />{l}</label>
              ))}
            </div>
            <p className="mt-2 text-xs text-ink/55">The owner is never told who reported it.</p>
          </fieldset>
        }
      >
        <p>Tell us what is wrong. You can add a note below.</p>
      </ActionDialog>
    </>
  )
}

export const SAFETY_NOTE = 'Meet in a public place, check the material before you pay, and never share codes or passwords. EcoCycle does not handle payments.'

export function SafetyNote({ className = '' }) {
  return <p className={`rounded-xl bg-[#FDF3E1] px-3 py-2 text-xs text-[#7A4A05] ring-1 ring-[#7A4A05]/15 ${className}`}><span aria-hidden="true">🛡 </span>{SAFETY_NOTE}</p>
}

export { inputCls, labelCls }
