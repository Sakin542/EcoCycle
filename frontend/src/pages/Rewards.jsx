import { useEffect, useState } from 'react'
import { isDemoMode, myRewards } from '../api'
import { useAuth } from '../auth'
import { FormError } from '../components/AuthLayout'
import { GiftBox } from '../components/dashboard/DashArt'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'

const WAYS = [
  ['trash', 'Hand over waste at a pickup', 'Recycling with EcoCycle pickups.'],
  ['jar', 'Report waste in your area', 'Helping get dumped waste cleaned up.'],
  ['leaf', 'Join cleanup events', 'Taking part with your community.'],
]

const fmtDate = (iso) => new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })

/** /dashboard/rewards: your points balance, level, where the points came from and the full ledger. */
export default function Rewards() {
  const { user } = useAuth()
  const allowed = hasPermission(user, 'rewards.view-own') || hasPermission(user, 'reports.view')
  const [direction, setDirection] = useState('')
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => setPage(1), [direction])
  useEffect(() => {
    if (isDemoMode || !allowed) return undefined
    let live = true
    myRewards({ direction: direction || undefined, page, per_page: 10 })
      .then((r) => live && (setResult(r), setError('')))
      .catch((e) => live && setError(e.message))
    return () => {
      live = false
    }
  }, [direction, page, allowed])

  const r = result?.data
  if (!allowed) {
    return (
      <DashboardShell active="Rewards">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>Rewards are for residents who recycle with EcoCycle.</p>
      </DashboardShell>
    )
  }

  return (
    <DashboardShell active="Rewards">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Rewards</h1>
        <p className="mt-1 text-sm text-ink/70">Your points, your level, and where every point came from.</p>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Rewards need the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error} />
      ) : !r ? (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
          <div className={`${panel} h-56 animate-pulse lg:col-span-2`} />
          <div className={`${panel} h-56 animate-pulse`} />
        </div>
      ) : (
        <div className="space-y-5">
          <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
            {/* balance and level */}
            <section className="relative overflow-hidden rounded-2xl bg-[#FBF3D9] p-5 shadow-card ring-1 ring-amber-900/10 sm:p-6 lg:col-span-2" aria-label="Your points">
              <p className="text-sm font-medium text-[#6B5A1E]">Your balance</p>
              <p className="mt-1 font-serif text-5xl leading-none text-forest sm:text-6xl">
                {r.balance} <span className="text-3xl">pts</span>
              </p>
              <div className="mt-5 max-w-md">
                <div className="flex items-center justify-between text-xs text-[#6B5A1E]">
                  <span className="font-semibold">
                    Level {r.level.number}: {r.level.name}
                  </span>
                  <span>{r.level.next_at ? `${r.level.next_name} at ${r.level.next_at} pts` : 'Top level reached'}</span>
                </div>
                <div className="mt-2 h-3 overflow-hidden rounded-full bg-white/70" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={r.level.progress_percent} aria-label="Progress to the next level">
                  <div className="dash-fill h-full rounded-full bg-[#2F8A45]" style={{ width: `${r.level.progress_percent}%` }} />
                </div>
              </div>
              <dl className="mt-5 grid max-w-md grid-cols-3 gap-2 text-center">
                {[
                  ['Earned', r.earned_total],
                  ['Spent', r.spent_total],
                  ['Pending', r.pending],
                ].map(([k, v]) => (
                  <div key={k} className="rounded-xl bg-white/70 p-2.5">
                    <dd className="font-serif text-xl text-forest">{v}</dd>
                    <dt className="text-[11px] text-[#6B5A1E]">{k}</dt>
                  </div>
                ))}
              </dl>
              <GiftBox className="pointer-events-none absolute -bottom-2 right-2 hidden h-36 w-32 sm:block" />
            </section>

            {/* levels */}
            <section className={`${panel} p-5`} aria-labelledby="levels">
              <h2 id="levels" className="font-serif text-xl text-forest">
                Levels
              </h2>
              <ol className="mt-3 space-y-1.5">
                {r.levels.map((l, i) => {
                  const reached = r.earned_total >= l.points
                  const current = i + 1 === r.level.number
                  return (
                    <li key={l.name} className={`flex items-center justify-between rounded-lg px-3 py-2 text-sm ${current ? 'bg-forest text-white' : reached ? 'bg-sage-100 text-forest' : 'text-ink/60'}`}>
                      <span className="flex items-center gap-2">
                        <DIcon name={reached ? 'star' : 'leaf'} className="h-4 w-4" />
                        {l.name}
                      </span>
                      <span className="tabular-nums text-xs">{l.points} pts</span>
                    </li>
                  )
                })}
              </ol>
            </section>
          </div>

          <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
            {/* ledger */}
            <section className={`${panel} p-4 sm:p-5 lg:col-span-2`} aria-labelledby="ledger">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 id="ledger" className="font-serif text-xl text-forest">
                  Points history
                </h2>
                <div className="flex gap-1 rounded-full bg-ink/[0.04] p-1" role="tablist" aria-label="Show">
                  {[
                    ['', 'All'],
                    ['credit', 'Earned'],
                    ['debit', 'Spent'],
                  ].map(([v, l]) => (
                    <button key={v} type="button" role="tab" aria-selected={direction === v} onClick={() => setDirection(v)} className={`rounded-full px-3 py-1 text-xs font-semibold ${direction === v ? 'bg-forest text-white' : 'text-ink/70'}`}>
                      {l}
                    </button>
                  ))}
                </div>
              </div>
              {r.entries.length === 0 ? (
                <p className="mt-4 rounded-xl bg-sage-50 p-5 text-center text-sm text-ink/60">No points yet. Your first pickup will earn some.</p>
              ) : (
                <ul className="mt-3 divide-y divide-ink/[0.07]">
                  {r.entries.map((e) => (
                    <li key={e.id} className="flex items-center gap-3 py-3">
                      <span className={`grid h-10 w-10 shrink-0 place-items-center rounded-full ${e.direction === 'debit' ? 'bg-ink/[0.06] text-ink/60' : 'bg-amber-100 text-amber-600'}`}>
                        <DIcon name={e.direction === 'debit' ? 'bag' : 'star'} className="h-5 w-5" />
                      </span>
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-medium text-ink">{e.description || e.type_label}</p>
                        <p className="text-xs text-ink/55">
                          {e.type_label} · {fmtDate(e.awarded_at)}
                          {e.status !== 'approved' && ` · ${e.status}`}
                        </p>
                      </div>
                      <span className={`shrink-0 font-semibold tabular-nums ${e.direction === 'debit' ? 'text-ink/70' : 'text-[#2F8A45]'}`}>
                        {e.direction === 'debit' ? '−' : '+'}
                        {e.points}
                      </span>
                    </li>
                  ))}
                </ul>
              )}
              {result.meta?.pagination?.last_page > 1 && (
                <div className="mt-3">
                  <Pager pagination={result.meta.pagination} onPage={setPage} />
                </div>
              )}
            </section>

            <div className="space-y-5">
              {/* where points came from */}
              <section className={`${panel} p-5`} aria-labelledby="sources">
                <h2 id="sources" className="font-serif text-xl text-forest">
                  Where your points came from
                </h2>
                {r.by_type.length === 0 ? (
                  <p className="mt-3 text-sm text-ink/60">Nothing earned yet.</p>
                ) : (
                  <ul className="mt-3 space-y-2.5">
                    {r.by_type.map((t) => (
                      <li key={t.type}>
                        <div className="flex justify-between text-sm">
                          <span className="text-ink/80">{t.label}</span>
                          <span className="font-semibold tabular-nums text-forest">{t.points} pts</span>
                        </div>
                        <div className="mt-1 h-1.5 overflow-hidden rounded-full bg-ink/[0.07]">
                          <div className="h-full rounded-full bg-[#2F8A45]" style={{ width: `${(t.points / Math.max(1, r.earned_total)) * 100}%` }} />
                        </div>
                      </li>
                    ))}
                  </ul>
                )}
              </section>

              {/* how to earn */}
              <section className={`${panel} p-5`} aria-labelledby="earn">
                <h2 id="earn" className="font-serif text-xl text-forest">
                  How to earn
                </h2>
                <ul className="mt-3 space-y-3">
                  {WAYS.map(([icon, title, body]) => (
                    <li key={title} className="flex gap-3">
                      <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-sage-100 text-forest">
                        <DIcon name={icon} className="h-4 w-4" />
                      </span>
                      <span>
                        <span className="block text-sm font-medium text-ink">{title}</span>
                        <span className="block text-xs text-ink/60">{body}</span>
                      </span>
                    </li>
                  ))}
                </ul>
                <p className="mt-4 rounded-xl bg-sage-50 p-3 text-xs text-ink/65">Automatic points for these, and spending points on rewards, arrive with the full rewards programme.</p>
              </section>
            </div>
          </div>
        </div>
      )}
    </DashboardShell>
  )
}
