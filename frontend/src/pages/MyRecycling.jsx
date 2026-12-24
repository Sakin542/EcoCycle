import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { downloadMyRecycling, myRecyclingStats, mySubmissions, recyclingMaterials } from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { Empty, GradeBadge, Loading, SUBMISSION_STATUS, StageSteps, SubmissionBadge, fmtDate, fmtKg, materialName, selectClass } from '../components/recycling/recyclingKit'
import { useLiveVersion } from '../live'

/** STEP 18: the resident's recycling history: filters, kg by material, grades, CSV, and each submission's progress. Live. */
export default function MyRecycling() {
  const live = useLiveVersion(['recycling-submissions'])
  const [filters, setFilters] = useState({ from: '', to: '', waste_category_id: '', status: '' })
  const [page, setPage] = useState(1)
  const [res, setRes] = useState(null)
  const [stats, setStats] = useState(null)
  const [cats, setCats] = useState([])
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    recyclingMaterials()
      .then((m) => setCats(m.materials))
      .catch(() => {})
  }, [])
  useEffect(() => {
    mySubmissions({ ...filters, page, per_page: 10 })
      .then((r) => (setRes(r), setError('')))
      .catch((e) => setError(e.message))
    myRecyclingStats(filters)
      .then(setStats)
      .catch(() => {})
  }, [filters, page, live])
  const set = (k, v) => (setFilters((f) => ({ ...f, [k]: v })), setPage(1))
  const last = res?.meta?.pagination?.last_page ?? 1

  return (
    <DashboardShell active="My Recycling">
      <div className="space-y-4">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="font-serif text-3xl text-forest">My recycling</h1>
            <p className="text-sm text-ink/65">What you sent, what the center accepted, and what has been recycled.</p>
          </div>
          <div className="flex gap-2">
            <button type="button" disabled={busy} onClick={() => (setBusy(true), downloadMyRecycling(filters).catch((e) => setError(e.message)).finally(() => setBusy(false)))} className="btn-outline px-4 py-2 text-xs">
              {busy ? 'Preparing…' : '⇩ CSV'}
            </button>
            <Link to="/dashboard/recycling/new" className="btn-primary px-4 py-2 text-xs">
              + Submit recyclables
            </Link>
          </div>
        </header>

        {stats && (
          <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            {[
              ['Accepted', fmtKg(stats.accepted_kg)],
              ['Recycled', fmtKg(stats.recycled_kg)],
              ['In process', fmtKg(stats.in_process_kg)],
              ['Rejected', fmtKg(stats.rejected_kg)],
            ].map(([label, value]) => (
              <div key={label} className={`${panel} p-4`}>
                <dt className="text-xs font-semibold uppercase tracking-wide text-ink/50">{label}</dt>
                <dd className="mt-1 font-serif text-2xl text-forest tabular-nums">{value}</dd>
              </div>
            ))}
          </dl>
        )}
        {stats?.by_material?.length > 0 && (
          <section className={`${panel} overflow-x-auto p-4`} aria-labelledby="bymat">
            <h2 id="bymat" className="mb-2 font-serif text-lg text-forest">
              By material
            </h2>
            <table className="w-full min-w-[420px] text-sm">
              <thead className="text-left text-xs uppercase tracking-wide text-ink/50">
                <tr>
                  <th className="py-1.5">Material</th>
                  <th className="py-1.5 text-right">Accepted</th>
                  <th className="py-1.5 text-right">Rejected</th>
                  <th className="py-1.5 text-right">Grades</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-ink/10">
                {stats.by_material.map((m) => (
                  <tr key={m.material}>
                    <td className="py-1.5 font-medium">{m.material}</td>
                    <td className="py-1.5 text-right tabular-nums">{fmtKg(m.accepted_kg)}</td>
                    <td className="py-1.5 text-right tabular-nums">{fmtKg(m.rejected_kg)}</td>
                    <td className="py-1.5 text-right text-xs">{Object.entries(m.grades || {}).map(([g, n]) => `${g === 'rejected' ? '✕' : g}×${n}`).join('  ') || '–'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </section>
        )}

        <section className={`${panel} grid gap-3 p-4 sm:grid-cols-4`} aria-label="Filters">
          <label className="text-xs font-semibold text-ink/70">
            From
            <input type="date" value={filters.from} onChange={(e) => set('from', e.target.value)} className={`${inputClass()} mt-1`} />
          </label>
          <label className="text-xs font-semibold text-ink/70">
            To
            <input type="date" value={filters.to} onChange={(e) => set('to', e.target.value)} className={`${inputClass()} mt-1`} />
          </label>
          <label className="text-xs font-semibold text-ink/70">
            Material
            <select value={filters.waste_category_id} onChange={(e) => set('waste_category_id', e.target.value)} className={`${selectClass()} mt-1`}>
              <option value="">All</option>
              {cats.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </select>
          </label>
          <label className="text-xs font-semibold text-ink/70">
            Status
            <select value={filters.status} onChange={(e) => set('status', e.target.value)} className={`${selectClass()} mt-1`}>
              <option value="">All</option>
              {Object.entries(SUBMISSION_STATUS).map(([v, s]) => (
                <option key={v} value={v}>
                  {s.label}
                </option>
              ))}
            </select>
          </label>
        </section>

        <FormError message={error} />
        {!res && !error && [0, 1].map((i) => <Loading key={i} h="h-28" />)}
        {res?.data?.length === 0 && (
          <Empty title="No submissions yet">
            <Link to="/dashboard/recycling/new" className="font-semibold text-forest underline">
              Submit your first recyclables
            </Link>
          </Empty>
        )}
        <ul className="space-y-3">
          {res?.data?.map((s) => (
            <li key={s.id}>
              <Link to={`/dashboard/recycling/${s.id}`} className={`${panel} block p-4 transition hover:ring-forest/30`}>
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div>
                    <p className="font-mono text-sm font-semibold text-forest">{s.submission_code}</p>
                    <p className="text-xs text-ink/60">
                      {s.center?.name} · {fmtDate(s.planned_date)} · {s.method === 'pickup' ? 'Pickup' : 'Drop-off'}
                    </p>
                  </div>
                  <SubmissionBadge status={s.status} />
                </div>
                <div className="mt-2">
                  <StageSteps stage={s.stage} />
                </div>
                <p className="mt-2 flex flex-wrap gap-2 text-xs text-ink/70">
                  {s.items.map((i) => (
                    <span key={i.id} className="inline-flex items-center gap-1 rounded-full bg-sage-50 px-2 py-0.5">
                      {materialName(i)}
                      {i.accepted_weight_kg != null ? ` · ${fmtKg(i.accepted_weight_kg)}` : ''}
                      <GradeBadge grade={i.grade} />
                    </span>
                  ))}
                </p>
              </Link>
            </li>
          ))}
        </ul>
        {last > 1 && (
          <div className="flex items-center gap-2 text-sm">
            <button type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)} className="btn-outline px-3 py-1.5 text-xs">
              Previous
            </button>
            <span>
              Page {page} of {last}
            </span>
            <button type="button" disabled={page >= last} onClick={() => setPage((p) => p + 1)} className="btn-outline px-3 py-1.5 text-xs">
              Next
            </button>
          </div>
        )}
      </div>
    </DashboardShell>
  )
}
