import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { getWasteReportSummary, isDemoMode, listWasteCategories, listWasteReports } from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { formatDate, PriorityBadge, REPORT_TYPES, STATUSES, StatusBadge } from '../components/reports/reportKit'
import CategoryIcon, { iconTone } from '../components/waste/CategoryIcon'
import { Pager } from './WasteCategories'
import { useLiveVersion } from '../live'

const SUMMARY = [
  ['', 'All', 'total'],
  ['submitted', 'Submitted', 'submitted'],
  ['under_review', 'Under review', 'under_review'],
  ['verified', 'Verified', 'verified'],
  ['assigned', 'Assigned', 'assigned'],
  ['in_progress', 'In progress', 'in_progress'],
  ['resolved', 'Resolved', 'resolved'],
]

export function Thumb({ report, size = 'h-14 w-14' }) {
  if (report.thumbnail_url)
    return <img src={report.thumbnail_url} alt="" className={`${size} shrink-0 rounded-xl object-cover ring-1 ring-ink/10`} loading="lazy" />
  return (
    <span className={`grid ${size} shrink-0 place-items-center rounded-xl ${report.category ? iconTone(report.category.icon) : 'bg-ink/[0.05] text-ink/40'}`}>
      <CategoryIcon name={report.category?.icon ?? 'trash'} className="h-6 w-6" />
    </span>
  )
}

export default function WasteReports() {
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [filters, setFilters] = useState({ status: '', report_type: '', waste_category_id: '', from: '', to: '' })
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [summary, setSummary] = useState(null)
  const [categories, setCategories] = useState([])
  const [error, setError] = useState('')

  useEffect(() => {
    if (isDemoMode) return
    getWasteReportSummary()
      .then(setSummary)
      .catch(() => {})
    listWasteCategories({ per_page: 50 })
      .then(({ data }) => setCategories(data))
      .catch(() => {})
  }, [])

  useEffect(() => {
    const t = setTimeout(() => setTerm(search.trim()), 300)
    return () => clearTimeout(t)
  }, [search])

  useEffect(() => setPage(1), [term, filters])
  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['waste-reports'])

  useEffect(() => {
    if (isDemoMode) return
    let stale = false
    listWasteReports({ search: term, ...filters, page, per_page: 10 })
      .then((r) => !stale && (setResult(r), setError('')))
      .catch((e) => !stale && setError(e.message))
    return () => {
      stale = true
    }
  }, [term, filters, page, liveV])

  const setFilter = (key) => (e) => setFilters((f) => ({ ...f, [key]: e.target.value }))
  const reports = result?.data
  const filtered = term || Object.values(filters).some(Boolean)
  const select = `${inputClass()} sm:w-auto`

  return (
    <DashboardShell active="Waste Reports">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="font-serif text-4xl text-forest">My waste reports</h1>
          <p className="mt-1 max-w-2xl text-sm text-ink/70">Problems you’ve reported and where each one stands.</p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Link to="/dashboard/waste-reports/create?type=illegal_dumping" className="btn-outline px-5 py-2.5 text-sm">
            Report illegal dumping
          </Link>
          <Link to="/dashboard/waste-reports/create" className="btn-primary px-5 py-2.5 text-sm">
            New report
          </Link>
        </div>
      </div>

      {summary && summary.total > 0 && (
        <div className="mb-4 flex flex-wrap gap-2" role="group" aria-label="Filter by status">
          {SUMMARY.map(([value, label, key]) => (
            <button
              key={label}
              type="button"
              onClick={() => setFilters((f) => ({ ...f, status: value }))}
              aria-pressed={filters.status === value}
              className={`rounded-full px-3.5 py-1.5 text-xs font-semibold transition ${
                filters.status === value ? 'bg-forest text-white shadow' : 'bg-[#FBFAF5] text-ink/75 ring-1 ring-ink/10 hover:ring-forest/40'
              }`}
            >
              {label} <span className="ml-1 tabular-nums opacity-70">{summary[key]}</span>
            </button>
          ))}
        </div>
      )}

      <div className={`${panel} mb-5 flex flex-col gap-3 p-4 lg:flex-row lg:flex-wrap lg:items-center`} role="search">
        <div className="relative flex-1 lg:min-w-[220px]">
          <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
          <label htmlFor="report-search" className="sr-only">
            Search reports
          </label>
          <input
            id="report-search"
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Reference, title or place"
            className={`${inputClass()} pl-9`}
          />
        </div>
        <label htmlFor="f-type" className="sr-only">
          Report type
        </label>
        <select id="f-type" value={filters.report_type} onChange={setFilter('report_type')} className={select}>
          <option value="">All types</option>
          {REPORT_TYPES.map(([v, l]) => (
            <option key={v} value={v}>
              {l}
            </option>
          ))}
        </select>
        <label htmlFor="f-category" className="sr-only">
          Waste category
        </label>
        <select id="f-category" value={filters.waste_category_id} onChange={setFilter('waste_category_id')} className={select}>
          <option value="">All categories</option>
          {categories.map((c) => (
            <option key={c.id} value={c.id}>
              {c.name}
            </option>
          ))}
        </select>
        <label htmlFor="f-status" className="sr-only">
          Status
        </label>
        <select id="f-status" value={filters.status} onChange={setFilter('status')} className={select}>
          <option value="">Any status</option>
          {STATUSES.map(([v, l]) => (
            <option key={v} value={v}>
              {l}
            </option>
          ))}
        </select>
        <div className="flex items-center gap-2 text-xs text-ink/60">
          <label htmlFor="f-from">From</label>
          <input id="f-from" type="date" value={filters.from} onChange={setFilter('from')} className={`${inputClass()} min-w-0 flex-1 sm:w-auto sm:flex-none`} />
          <label htmlFor="f-to">to</label>
          <input id="f-to" type="date" value={filters.to} min={filters.from || undefined} onChange={setFilter('to')} className={`${inputClass()} min-w-0 flex-1 sm:w-auto sm:flex-none`} />
        </div>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Reports need the EcoCycle API.</p>
      ) : error ? (
        <FormError message={`We couldn't load your reports. ${error}`} />
      ) : !reports ? (
        <div className="space-y-3" aria-busy="true" aria-label="Loading reports">
          {[0, 1, 2].map((i) => (
            <div key={i} className={`${panel} h-[88px] animate-pulse`} />
          ))}
        </div>
      ) : reports.length === 0 ? (
        <section className={`${panel} mx-auto max-w-lg p-8 text-center`}>
          <h2 className="font-serif text-2xl text-forest">{filtered ? 'No reports match' : 'You haven’t reported anything yet'}</h2>
          <p className="mt-2 text-sm text-ink/70">
            {filtered ? 'Try different filters.' : 'Seen an overflowing bin or waste dumped somewhere it shouldn’t be? Let us know and we’ll follow it up.'}
          </p>
          {!filtered && (
            <Link to="/dashboard/waste-reports/create" className="btn-primary mt-6 px-6 py-2.5 text-sm">
              Report a waste problem
            </Link>
          )}
        </section>
      ) : (
        <>
          <ul className="space-y-3" aria-label="Your reports">
            {reports.map((r) => (
              <li key={r.id}>
                <Link
                  to={`/dashboard/waste-reports/${r.id}`}
                  className={`${panel} flex items-center gap-4 p-4 transition hover:ring-forest/30 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-leaf/30`}
                >
                  <Thumb report={r} />
                  <div className="min-w-0 flex-1">
                    <p className="text-xs font-semibold tracking-wide text-ink/50">{r.reference_number}</p>
                    <p className="truncate font-semibold text-ink">{r.title}</p>
                    <p className="mt-0.5 text-xs text-ink/60">
                      {r.report_type_label}
                      {r.category ? ` · ${r.category.name}` : ''} · {formatDate(r.submitted_at)}
                    </p>
                  </div>
                  <div className="hidden shrink-0 sm:block">
                    <PriorityBadge priority={r.priority} />
                  </div>
                  <StatusBadge status={r.status} label={r.status_label} />
                </Link>
              </li>
            ))}
          </ul>
          {result.meta?.pagination?.last_page > 1 && <Pager pagination={result.meta.pagination} onPage={setPage} />}
        </>
      )}
    </DashboardShell>
  )
}
