// Shared pieces for smart bin alerts and bin collection tasks (STEP 16). Severity and state
// always show an icon and a word, never colour alone. Everything updates live: alerts and
// tasks push `smart-bin.changed` (parts "alert", "task") on the private `smart-bins` channel.
import { useCallback, useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { binAlertSummary, binAlerts, isDemoMode } from '../../api'
import { useAuth } from '../../auth'
import { hasPermission } from '../waste/catalogue'
import { fmtWhen, useBinLive } from './binKit'

export const SEVERITY = {
  critical: { label: 'Critical', icon: '⚠', tone: 'bg-red-50 text-red-800 ring-red-300', bar: 'border-l-red-600' },
  warning: { label: 'Warning', icon: '!', tone: 'bg-[#FDF3E1] text-[#7A4A05] ring-[#E9A23B]/60', bar: 'border-l-[#C98A1F]' },
  info: { label: 'Info', icon: 'ℹ', tone: 'bg-[#E4EEF3] text-[#1E5B6E] ring-[#1E5B6E]/25', bar: 'border-l-[#1E5B6E]' },
}

export const ALERT_TYPES = [
  ['overflow', 'Overflow'],
  ['full', 'Full'],
  ['almost_full', 'Almost full'],
  ['damaged', 'Damaged'],
  ['no_recent_update', 'No recent update'],
]

export const TASK_STATUS = {
  pending: { label: 'Waiting for approval', icon: '⏳', tone: 'bg-ink/[0.06] text-ink/75' },
  approved: { label: 'Approved', icon: '✓', tone: 'bg-[#E3EED8] text-[#2F6B2A]' },
  planned: { label: 'Planned', icon: '📅', tone: 'bg-[#DCEBF0] text-[#1E5B6E]' },
  in_progress: { label: 'In progress', icon: '▶', tone: 'bg-[#FCEFD9] text-[#6E3B08]' },
  completed: { label: 'Completed', icon: '✓✓', tone: 'bg-[#E3EED8] text-[#2F6B2A]' },
  failed: { label: 'Failed', icon: '✕', tone: 'bg-red-50 text-red-800' },
  cancelled: { label: 'Cancelled', icon: '–', tone: 'bg-ink/[0.06] text-ink/55' },
}

export const PRIORITY = {
  urgent: { label: 'Urgent', icon: '⚠', tone: 'bg-red-50 text-red-800 ring-1 ring-red-300' },
  high: { label: 'High', icon: '!', tone: 'bg-[#FDF3E1] text-[#7A4A05] ring-1 ring-[#E9A23B]/60' },
  normal: { label: 'Normal', icon: '·', tone: 'bg-ink/[0.05] text-ink/70' },
}

export function SeverityBadge({ severity, size = 'sm' }) {
  const s = SEVERITY[severity] ?? SEVERITY.info
  return (
    <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full font-semibold ring-1 ${s.tone} ${size === 'lg' ? 'px-3 py-1 text-sm' : 'px-2.5 py-0.5 text-[11px]'}`}>
      <span aria-hidden="true">{s.icon}</span>
      {s.label}
    </span>
  )
}

export function TaskStatusBadge({ status, label }) {
  const s = TASK_STATUS[status] ?? TASK_STATUS.pending
  return (
    <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${s.tone}`}>
      <span aria-hidden="true">{s.icon}</span>
      {label ?? s.label}
    </span>
  )
}

export function PriorityBadge({ priority }) {
  const p = PRIORITY[priority] ?? PRIORITY.normal
  return (
    <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${p.tone}`}>
      <span aria-hidden="true">{p.icon}</span>
      {p.label}
    </span>
  )
}

/** Minutes → "35 min", "4 h", "2 d". */
export const fmtAge = (minutes) => (minutes == null ? '' : minutes < 60 ? `${minutes} min` : minutes < 1440 ? `${Math.floor(minutes / 60)} h` : `${Math.floor(minutes / 1440)} d`)

/** Calls `fn` (bunched, 800 ms) when an alert or task changes anywhere. */
export function useAlertLive(fn, parts = ['alert', 'task'], enabled = true) {
  const ref = useRef(fn)
  ref.current = fn
  const timer = useRef(null)
  const key = parts.join(',')
  useBinLive((e) => {
    if (!e.parts?.some((p) => key.split(',').includes(p))) return
    clearTimeout(timer.current)
    timer.current = setTimeout(() => ref.current(e), 800)
  }, enabled)
  useEffect(() => () => clearTimeout(timer.current), [])
}

/** The unresolved alert count for the sidebar (staff only), kept live. */
export function useBinAlertCount() {
  const { user } = useAuth()
  const can = hasPermission(user, 'smart-bins.manage')
  const [count, setCount] = useState(null)
  const load = useCallback(() => {
    if (!can || isDemoMode) return
    binAlertSummary()
      .then((s) => setCount(s.unresolved))
      .catch(() => {})
  }, [can])
  useEffect(() => {
    load()
  }, [load])
  // Only staff join the private smart-bins channel.
  useAlertLive(load, ['alert'], can && !isDemoMode)
  return can ? count : null
}

/** Unresolved alerts of one bin (the bin page and the monitoring dashboard), live. */
export function BinOpenAlerts({ binId, compact = false }) {
  const [rows, setRows] = useState(null)
  const [error, setError] = useState('')
  const load = useCallback(() => {
    binAlerts({ smart_bin_id: binId, status: 'unresolved', per_page: 20 })
      .then((r) => (setRows(r.data), setError('')))
      .catch((e) => setError(e.message))
  }, [binId])
  useEffect(() => {
    load()
  }, [load])
  useBinLive((e) => {
    if (e.bin_id === binId && e.parts?.includes('alert')) load()
  })
  if (error) return <p className="text-xs text-red-800">{error}</p>
  if (!rows) return <div className="h-10 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
  if (rows.length === 0) return <p className="text-xs text-ink/60">No open alerts. ✓</p>
  return (
    <ul className="space-y-1.5">
      {rows.map((a) => (
        <li key={a.id} className={`rounded-xl border-l-4 bg-white/80 px-3 py-2 text-xs ring-1 ring-ink/10 ${SEVERITY[a.severity]?.bar ?? ''}`}>
          <div className="flex flex-wrap items-center gap-2">
            <SeverityBadge severity={a.severity} />
            <span className="font-semibold text-ink">{a.title}</span>
            {a.status === 'acknowledged' && <span className="text-ink/55">· acknowledged</span>}
          </div>
          {!compact && <p className="mt-0.5 text-ink/60">Since {fmtWhen(a.opened_at)} · {a.details}</p>}
        </li>
      ))}
      <li>
        <Link to={`/admin/smart-bin-alerts?bin=${binId}`} className="text-xs font-semibold text-forest underline">
          Open in bin alerts
        </Link>
      </li>
    </ul>
  )
}
