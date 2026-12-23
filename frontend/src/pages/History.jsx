import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { isDemoMode, myActivity } from '../api'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { Pager } from './WasteCategories'

const TYPES = [
  ['', 'Everything'],
  ['pickup', 'Pickups'],
  ['report', 'Waste reports'],
  ['reward', 'Points'],
]

const ICON = { pickup: 'trash', report: 'jar', reward: 'star' }

export function ActivityIcon({ type }) {
  return (
    <span className={`grid h-10 w-10 shrink-0 place-items-center rounded-full transition-transform group-hover:scale-110 ${type === 'reward' ? 'bg-amber-100 text-amber-600' : 'bg-sage-100 text-forest'}`}>
      <DIcon name={ICON[type] ?? 'clock'} className="h-5 w-5" />
    </span>
  )
}

/** The small pill next to an activity entry. */
export function activityTag(a) {
  if (a.type === 'reward') return a.title.startsWith('−') ? { label: 'Spent', style: 'bg-ink/[0.07] text-ink/70' } : { label: 'Earned', style: 'bg-amber-100 text-amber-800' }
  const done = ['collected', 'delivered', 'completed', 'resolved', 'closed', 'verified']
  const bad = ['missed', 'cancelled', 'rejected']
  if (done.includes(a.status)) return { label: 'Done', style: 'bg-sage-100 text-forest' }
  if (bad.includes(a.status)) return { label: 'Stopped', style: 'bg-red-50 text-red-800' }
  return { label: a.type === 'report' ? 'Report' : 'Pickup', style: 'bg-ink/[0.07] text-ink/70' }
}

const dayLabel = (iso) => {
  const d = new Date(iso)
  const today = new Date()
  const yesterday = new Date()
  yesterday.setDate(today.getDate() - 1)
  if (d.toDateString() === today.toDateString()) return 'Today'
  if (d.toDateString() === yesterday.toDateString()) return 'Yesterday'
  return d.toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long', year: d.getFullYear() === today.getFullYear() ? undefined : 'numeric' })
}

/** /dashboard/history: everything that happened to your pickups, reports and points. */
export default function History() {
  const [type, setType] = useState('')
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => setPage(1), [type])
  useEffect(() => {
    if (isDemoMode) return undefined
    let live = true
    setResult(null)
    myActivity({ type: type || undefined, page, per_page: 20 })
      .then((r) => live && (setResult(r), setError('')))
      .catch((e) => live && setError(e.message))
    return () => {
      live = false
    }
  }, [type, page])

  const rows = result?.data
  const groups = []
  for (const a of rows ?? []) {
    const label = dayLabel(a.at)
    if (groups.at(-1)?.label !== label) groups.push({ label, items: [] })
    groups.at(-1).items.push(a)
  }

  return (
    <DashboardShell active="History">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">History</h1>
          <p className="mt-1 text-sm text-ink/70">Everything that happened to your pickups, waste reports and points, newest first.</p>
        </div>
        <div className="flex max-w-full gap-1 overflow-x-auto rounded-full bg-ink/[0.04] p-1" role="tablist" aria-label="Show">
          {TYPES.map(([v, l]) => (
            <button key={v} type="button" role="tab" aria-selected={type === v} onClick={() => setType(v)} className={`shrink-0 rounded-full px-4 py-1.5 text-xs font-semibold ${type === v ? 'bg-forest text-white shadow' : 'text-ink/70'}`}>
              {l}
            </button>
          ))}
        </div>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>History needs the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error} />
      ) : !rows ? (
        <div className={`${panel} h-[320px] animate-pulse`} />
      ) : rows.length === 0 ? (
        <div className={`${panel} p-8 text-center text-sm text-ink/65`}>
          Nothing here yet.{' '}
          <Link to="/dashboard/request-collection" className="font-semibold text-forest hover:underline">
            Schedule a pickup
          </Link>{' '}
          or{' '}
          <Link to="/dashboard/waste-reports/create" className="font-semibold text-forest hover:underline">
            report waste
          </Link>{' '}
          to get started.
        </div>
      ) : (
        <div className="space-y-5">
          {groups.map((g) => (
            <section key={g.label} className={`${panel} p-2 sm:p-3`} aria-label={g.label}>
              <h2 className="px-3 pb-1 pt-2 text-xs font-semibold uppercase tracking-wide text-ink/50">{g.label}</h2>
              <ul className="divide-y divide-ink/[0.07]">
                {g.items.map((a) => {
                  const tag = activityTag(a)
                  return (
                    <li key={a.id}>
                      <Link to={a.path} className="group flex items-center gap-3 rounded-xl px-3 py-3 transition hover:bg-sage-50">
                        <ActivityIcon type={a.type} />
                        <div className="min-w-0 flex-1">
                          <p className="text-sm font-medium text-ink">{a.title}</p>
                          <p className="truncate text-xs text-ink/60">{a.detail}</p>
                        </div>
                        <div className="flex shrink-0 flex-col items-end gap-1">
                          <span className={`rounded-full px-2.5 py-1 text-[11px] font-medium ${tag.style}`}>{tag.label}</span>
                          <span className="text-[11px] text-ink/45">{new Date(a.at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</span>
                        </div>
                      </Link>
                    </li>
                  )
                })}
              </ul>
            </section>
          ))}
          {result.meta?.pagination?.last_page > 1 && <Pager pagination={result.meta.pagination} onPage={setPage} />}
        </div>
      )}
    </DashboardShell>
  )
}
