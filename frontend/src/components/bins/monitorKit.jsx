// Shared pieces for bin monitoring (STEP 15). People and past readings only; no sensors.
// An estimate is NEVER a reading: it is always drawn with a dashed outline and the word
// "Estimated". States always carry an icon and text, never colour alone.
import { useEffect, useRef, useState } from 'react'
import { fmtWhen } from './binKit'

const TZ = 'Asia/Dhaka'

/** What residents may report (matches BinProblemType::residentTypes). */
export const RESIDENT_TYPES = [
  { value: 'full', label: 'Full', icon: '◕', photo: true, hint: 'No room for more' },
  { value: 'overflowing', label: 'Overflowing', icon: '⚠', photo: true, hint: 'Waste on the ground' },
  { value: 'damaged', label: 'Damaged', icon: '✕', photo: false, hint: 'Broken or cracked' },
  { value: 'blocked', label: 'Blocked', icon: '⛔', photo: false, hint: 'Cannot be reached' },
  { value: 'lid_broken', label: 'Lid broken', icon: '⌓', photo: false, hint: 'Lid missing or stuck' },
]

export const FRESHNESS = {
  up_to_date: { label: 'Up to date', icon: '●', tone: 'bg-[#E3EED8] text-[#2F6B2A]' },
  no_recent_update: { label: 'No recent update', icon: '◌', tone: 'bg-[#FCEFD9] text-[#6E3B08] ring-1 ring-dashed ring-[#C98A1F]' },
  never_updated: { label: 'Never updated', icon: '○', tone: 'bg-ink/[0.07] text-ink/70 ring-1 ring-ink/20' },
}

export const CHECKLIST = [
  ['body', 'Body'],
  ['lid', 'Lid'],
  ['lock', 'Lock'],
  ['cleanliness', 'Clean'],
  ['access', 'Access'],
  ['label', 'Label'],
]

export const RESULTS = [
  ['good', 'Good', '✓'],
  ['needs_cleaning', 'Needs cleaning', '🧽'],
  ['needs_repair', 'Needs repair', '🔧'],
]

export const ATTENTION = {
  overflowing: { label: 'Overflowing', icon: '⚠', tone: 'bg-red-50 text-red-800 ring-red-300' },
  confirmed_full: { label: 'Full', icon: '◕', tone: 'bg-[#F8E5CF] text-[#8A4B0F] ring-[#8A4B0F]/30' },
  reported_full: { label: 'Reported full', icon: '!', tone: 'bg-[#FDF3E1] text-[#7A4A05] ring-[#E9A23B]/60' },
  damaged: { label: 'Damaged', icon: '✕', tone: 'bg-[#F3E8F5] text-[#6B2E78] ring-[#6B2E78]/25' },
  no_recent_update: { label: 'No recent update', icon: '◌', tone: 'bg-ink/[0.06] text-ink/75 ring-ink/20' },
  expected_full: { label: 'Expected full', icon: '⏱', tone: 'bg-[#E4EEF3] text-[#1E5B6E] ring-[#1E5B6E]/25' },
}

export const firstError = (err) => Object.values(err?.fields || {})[0] || err?.message || 'Something went wrong.'

export function FreshnessBadge({ freshness }) {
  const f = FRESHNESS[freshness]
  if (!f) return null
  return (
    <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-semibold ${f.tone}`}>
      <span aria-hidden="true">{f.icon}</span>
      {f.label}
    </span>
  )
}

export function AttentionBadge({ reason }) {
  const a = ATTENTION[reason]
  if (!a) return null
  return (
    <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-semibold ring-1 ${a.tone}`}>
      <span aria-hidden="true">{a.icon}</span>
      {a.label}
    </span>
  )
}

/** "14:20, 5 Jan" in Dhaka time. */
export const fmtClock = (iso) => (iso ? new Date(iso).toLocaleString('en-GB', { hour: '2-digit', minute: '2-digit', day: 'numeric', month: 'short', timeZone: TZ }) : '–')

/**
 * The estimate, always apart from the real level: a dashed box, the word "Estimated", and
 * "Not enough data" (never a made-up number) when there is no estimate.
 */
export function EstimateNote({ estimate, compact = false }) {
  const level = useLiveEstimate(estimate)
  if (!estimate) return null
  if (estimate.state !== 'estimated') {
    return (
      <p className="rounded-lg border border-dashed border-ink/25 px-2 py-1 text-[11px] text-ink/60" title={estimate.reason || ''}>
        Estimated: {estimate.state === 'not_enough_data' ? 'Not enough data' : 'No estimate'}
        {!compact && estimate.reason ? ` · ${estimate.reason}` : ''}
      </p>
    )
  }
  const full = estimate.full_reached ? 'already full' : estimate.full_at ? `full around ${fmtClock(estimate.full_at)}` : 'not filling at the current rate'
  return (
    <p className="rounded-lg border border-dashed border-[#1E5B6E]/45 bg-[#F1F6F8] px-2 py-1 text-[11px] text-[#1E5B6E]" title={estimate.confidence_reason || ''}>
      <span className="font-semibold">Estimated ~{level}%</span> now · {full}
      {!compact && ` · ${estimate.confidence} confidence`}
    </p>
  )
}

/**
 * The estimated level right now, counted up every minute from the stored rate (the same rule as
 * the server: last real level + rate × hours, never below it, never above 100). Display only.
 */
export function useLiveEstimate(estimate) {
  const [, setTick] = useState(0)
  const live = estimate?.state === 'estimated' && estimate.rate_per_hour > 0 && estimate.based_on_reading_at
  useEffect(() => {
    if (!live) return undefined
    const t = setInterval(() => setTick((n) => n + 1), 60000)
    return () => clearInterval(t)
  }, [live])
  if (!live) return estimate?.estimated_level ?? null
  const hours = Math.max(0, (Date.now() - new Date(estimate.based_on_reading_at).getTime()) / 3600000)
  return Math.min(100, Math.max(estimate.based_on_level, Math.round(estimate.based_on_level + estimate.rate_per_hour * hours)))
}

/** The phone's location, or null (refused, unavailable or slow). Never required. */
export const getPosition = () =>
  new Promise((resolve) => {
    if (!navigator.geolocation) return resolve(null)
    navigator.geolocation.getCurrentPosition(
      (p) => resolve({ latitude: Number(p.coords.latitude.toFixed(7)), longitude: Number(p.coords.longitude.toFixed(7)) }),
      () => resolve(null),
      { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 },
    )
  })

/**
 * Calls `fn` every `ms` only while the tab is visible, and once when it becomes visible
 * again. Returns the time of the last call ("Last refreshed").
 */
export function useVisibleInterval(fn, ms) {
  const ref = useRef(fn)
  ref.current = fn
  const [last, setLast] = useState(null)
  useEffect(() => {
    let timer
    const run = () => {
      ref.current()
      setLast(new Date())
    }
    const start = () => {
      clearInterval(timer)
      if (document.visibilityState === 'visible') timer = setInterval(run, ms)
    }
    const onVisible = () => {
      if (document.visibilityState === 'visible') run()
      start()
    }
    start()
    document.addEventListener('visibilitychange', onVisible)
    return () => {
      clearInterval(timer)
      document.removeEventListener('visibilitychange', onVisible)
    }
  }, [ms])
  return [last, setLast]
}

/** A photo picker with a preview (camera on phones). */
export function PhotoInput({ file, onChange, required = false, label = 'Photo' }) {
  const [url, setUrl] = useState(null)
  useEffect(() => {
    if (!file) return setUrl(null)
    const u = URL.createObjectURL(file)
    setUrl(u)
    return () => URL.revokeObjectURL(u)
  }, [file])
  return (
    <div className="space-y-2">
      <label className="block text-xs font-semibold text-ink/70">
        {label}
        {required ? ' *' : ' (optional)'}
        <input type="file" accept="image/jpeg,image/png,image/webp" capture="environment" onChange={(e) => onChange(e.target.files?.[0] ?? null)} className="mt-1 block w-full text-sm" />
      </label>
      {url && (
        <div className="flex items-center gap-3">
          <img src={url} alt="Chosen photo" className="h-20 w-28 rounded-xl object-cover ring-1 ring-ink/10" />
          <button type="button" onClick={() => onChange(null)} className="text-xs font-semibold text-red-700 underline">
            Remove
          </button>
        </div>
      )}
    </div>
  )
}

/** "Last updated …" plus the freshness badge. */
export function UpdatedLine({ bin }) {
  return (
    <div className="flex flex-wrap items-center gap-2 text-[11px] text-ink/60">
      <span>{bin.last_reading_at ? `Last real reading ${fmtWhen(bin.last_reading_at)}` : 'No reading yet'}</span>
      <FreshnessBadge freshness={bin.freshness} />
    </div>
  )
}
