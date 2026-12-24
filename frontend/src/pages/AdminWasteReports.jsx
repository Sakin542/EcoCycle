import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { adminListReports, adminReportAssignees, adminReportSummary, isDemoMode, listWasteCategories } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import AdminReportDrawer from '../components/reports/AdminReportDrawer'
import ReportsMap from '../components/reports/ReportsMap'
import { formatDate, PRIORITIES, PriorityBadge, REPORT_TYPES, STATUSES, StatusBadge } from '../components/reports/reportKit'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'
import { Thumb } from './WasteReports'
import { useLiveVersion } from '../live'

const CARDS = [
  ['total', 'All reports', ''],
  ['submitted', 'Submitted', 'submitted'],
  ['under_review', 'Under review', 'under_review'],
  ['verified', 'Verified', 'verified'],
  ['assigned', 'Assigned', 'assigned'],
  ['in_progress', 'In progress', 'in_progress'],
  ['resolved', 'Resolved', 'resolved'],
  ['rejected', 'Rejected', 'rejected'],
]

export default function AdminWasteReports() {
  const { user } = useAuth()
  const canManage = hasPermission(user, 'waste-reports.manage')
  const [tab, setTab] = useState('all') // all | dumping
  const [view, setView] = useState('table') // table | map
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [filters, setFilters] = useState({ status: '', priority: '', report_type: '', waste_category_id: '' })
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [summary, setSummary] = useState(null)
  const [categories, setCategories] = useState([])
  const [assignees, setAssignees] = useState([])
  const [error, setError] = useState('')
  const [openId, setOpenId] = useState(null)

  useEffect(() => {
    const t = setTimeout(() => setTerm(search.trim()), 300)
    return () => clearTimeout(t)
  }, [search])

  useEffect(() => setPage(1), [term, filters, tab])

  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['waste-reports'], { staff: true })
  const loadSummary = useCallback(() => {
    adminReportSummary()
      .then(setSummary)
      .catch(() => {})
  }, [])

  const load = useCallback(async () => {
    try {
      const params = { search: term, ...filters, page, per_page: view === 'map' ? 100 : 15, sort: '-reported_at' }
      if (tab === 'dumping') params.report_type = 'illegal_dumping'
      setResult(await adminListReports(params))
      setError('')
    } catch (err) {
      setError(err.message)
    }
  }, [term, filters, page, tab, view])

  useEffect(() => {
    if (isDemoMode || !canManage) return
    loadSummary()
    listWasteCategories({ per_page: 50 })
      .then(({ data }) => setCategories(data))
      .catch(() => {})
    adminReportAssignees()
      .then(setAssignees)
      .catch(() => {})
  }, [canManage, loadSummary, liveV])

  useEffect(() => {
    if (!isDemoMode && canManage) load()
  }, [load, canManage, liveV])

  const changed = () => {
    load()
    loadSummary()
  }

  if (!canManage) {
    return (
      <DashboardShell active="Review Reports">
        <section className={`${panel} mx-auto max-w-lg p-8 text-center`}>
          <h1 className="font-serif text-3xl text-forest">Staff only</h1>
          <p className="mt-2 text-sm text-ink/70">Reviewing waste reports needs the waste report permission.</p>
          <Link to="/dashboard/waste-reports" className="btn-primary mt-6 px-6 py-2.5 text-sm">
            Go to my reports
          </Link>
        </section>
      </DashboardShell>
    )
  }

  const setFilter = (key) => (e) => setFilters((f) => ({ ...f, [key]: e.target.value }))
  const reports = result?.data
  const select = `${inputClass()} sm:w-auto`

  return (
    <DashboardShell active="Review Reports">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Waste reports</h1>
        <p className="mt-1 max-w-2xl text-sm text-ink/70">Review what residents report, set priorities, and send the right team.</p>
      </div>

      {summary && (
        <div className="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-9">
          {CARDS.map(([key, label, status]) => (
            <button
              key={key}
              type="button"
              onClick={() => {
                setTab('all')
                setFilters((f) => ({ ...f, status }))
              }}
              aria-pressed={tab === 'all' && filters.status === status}
              className={`${panel} p-3 text-left transition hover:ring-forest/30 ${tab === 'all' && filters.status === status ? 'ring-2 ring-forest' : ''}`}
            >
              <span className="block font-serif text-3xl leading-none text-forest tabular-nums">{summary[key]}</span>
              <span className="mt-1 block text-xs text-ink/60">{label}</span>
            </button>
          ))}
          <button
            type="button"
            onClick={() => setTab('dumping')}
            aria-pressed={tab === 'dumping'}
            className={`rounded-2xl bg-[#FCEFD9] p-3 text-left shadow-card ring-1 transition ${tab === 'dumping' ? 'ring-2 ring-[#8A4B0F]' : 'ring-[#E9A23B]/40 hover:ring-[#8A4B0F]/50'}`}
          >
            <span className="block font-serif text-3xl leading-none text-[#6E3B08] tabular-nums">{summary.illegal_dumping}</span>
            <span className="mt-1 block text-xs text-[#6E3B08]/80">Illegal dumping · {summary.illegal_dumping_open} open</span>
          </button>
        </div>
      )}

      <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div className="flex gap-1 rounded-full bg-ink/[0.04] p-1" role="tablist" aria-label="Report set">
          {[
            ['all', 'All reports'],
            ['dumping', 'Illegal dumping'],
          ].map(([value, label]) => (
            <button
              key={value}
              type="button"
              role="tab"
              aria-selected={tab === value}
              onClick={() => setTab(value)}
              className={`rounded-full px-4 py-1.5 text-xs font-semibold transition ${tab === value ? 'bg-forest text-white shadow' : 'text-ink/70 hover:text-forest'}`}
            >
              {label}
            </button>
          ))}
        </div>
        <div className="flex gap-1 rounded-full bg-ink/[0.04] p-1" role="group" aria-label="View">
          {[
            ['table', 'Table'],
            ['map', 'Map'],
          ].map(([value, label]) => (
            <button
              key={value}
              type="button"
              aria-pressed={view === value}
              onClick={() => setView(value)}
              className={`rounded-full px-4 py-1.5 text-xs font-semibold transition ${view === value ? 'bg-forest text-white shadow' : 'text-ink/70 hover:text-forest'}`}
            >
              {label}
            </button>
          ))}
        </div>
      </div>

      <div className={`${panel} mb-5 flex flex-col gap-3 p-4 lg:flex-row lg:flex-wrap lg:items-center`} role="search">
        <div className="relative flex-1 lg:min-w-[220px]">
          <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
          <label htmlFor="admin-report-search" className="sr-only">
            Search reports
          </label>
          <input
            id="admin-report-search"
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Reference, title, place or reporter"
            className={`${inputClass()} pl-9`}
          />
        </div>
        {[
          ['status', 'Any status', STATUSES],
          ['priority', 'Any priority', PRIORITIES],
          ...(tab === 'all' ? [['report_type', 'All types', REPORT_TYPES]] : []),
        ].map(([key, any, options]) => (
          <label key={key} className="contents">
            <span className="sr-only">{any}</span>
            <select value={filters[key]} onChange={setFilter(key)} className={select}>
              <option value="">{any}</option>
              {options.map(([v, l]) => (
                <option key={v} value={v}>
                  {l}
                </option>
              ))}
            </select>
          </label>
        ))}
        <label className="contents">
          <span className="sr-only">Waste category</span>
          <select value={filters.waste_category_id} onChange={setFilter('waste_category_id')} className={select}>
            <option value="">All categories</option>
            {categories.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name}
              </option>
            ))}
          </select>
        </label>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Reviewing reports needs the EcoCycle API.</p>
      ) : error ? (
        <FormError message={`We couldn't load the reports. ${error}`} />
      ) : !reports ? (
        <div className={`${panel} h-[420px] animate-pulse`} aria-busy="true" aria-label="Loading reports" />
      ) : reports.length === 0 ? (
        <section className={`${panel} p-8 text-center`}>
          <h2 className="font-serif text-2xl text-forest">No reports match</h2>
          <p className="mt-2 text-sm text-ink/70">Try another search or filter.</p>
        </section>
      ) : view === 'map' ? (
        <section className={`${panel} overflow-hidden`} aria-label="Reports on a map">
          <div className="h-[560px]">
            <ReportsMap reports={reports} onSelect={setOpenId} selectedId={openId} />
          </div>
          <p className="px-4 py-2 text-xs text-ink/60">
            Showing {reports.length} of {result.meta.pagination.total} matching reports. Dark pins are illegal dumping. Click a pin to review it.
          </p>
        </section>
      ) : (
        <>
          <div className={`${panel} overflow-x-auto`}>
            <table className="w-full min-w-[860px] text-left text-sm">
              <thead className="border-b border-ink/10 text-xs text-ink/55">
                <tr>
                  <th scope="col" className="px-5 py-3 font-semibold">
                    Report
                  </th>
                  <th scope="col" className="px-3 py-3 font-semibold">
                    Type
                  </th>
                  <th scope="col" className="px-3 py-3 font-semibold">
                    Reporter
                  </th>
                  <th scope="col" className="px-3 py-3 font-semibold">
                    Submitted
                  </th>
                  <th scope="col" className="px-3 py-3 font-semibold">
                    Priority
                  </th>
                  <th scope="col" className="px-5 py-3 font-semibold">
                    Status
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-ink/[0.07]">
                {reports.map((r) => (
                  <tr key={r.id} className="cursor-pointer transition hover:bg-sage-100/40" onClick={() => setOpenId(r.id)}>
                    <td className="px-5 py-3">
                      <div className="flex items-center gap-3">
                        <Thumb report={r} size="h-11 w-11" />
                        <div className="min-w-0">
                          <button
                            type="button"
                            onClick={(e) => {
                              e.stopPropagation()
                              setOpenId(r.id)
                            }}
                            className="block max-w-[260px] truncate text-left font-semibold text-ink hover:text-forest hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-leaf/40"
                          >
                            {r.title}
                          </button>
                          <p className="text-xs text-ink/50">
                            {r.reference_number}
                            {r.category ? ` · ${r.category.name}` : ''}
                          </p>
                        </div>
                      </div>
                    </td>
                    <td className="px-3 py-3 text-xs text-ink/75">{r.report_type_label}</td>
                    <td className="px-3 py-3 text-xs text-ink/75">{r.reporter?.name}</td>
                    <td className="px-3 py-3 text-xs text-ink/75">{formatDate(r.submitted_at)}</td>
                    <td className="px-3 py-3">
                      <PriorityBadge priority={r.priority} />
                    </td>
                    <td className="px-5 py-3">
                      <StatusBadge status={r.status} label={r.status_label} />
                      {r.assignee && <p className="mt-1 text-[11px] text-ink/55">{r.assignee.name}</p>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {result.meta?.pagination?.last_page > 1 && <Pager pagination={result.meta.pagination} onPage={setPage} />}
        </>
      )}

      <AdminReportDrawer reportId={openId} assignees={assignees} onClose={() => setOpenId(null)} onChanged={changed} />
    </DashboardShell>
  )
}
