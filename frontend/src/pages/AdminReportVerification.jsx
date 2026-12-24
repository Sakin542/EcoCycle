import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { adminVerificationQueue, adminVerificationStats, isDemoMode, listWasteCategories } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { StatCard, VERIFICATION_STATUSES, VerificationBadge } from '../components/cleanup/cleanupKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { formatDate, PRIORITIES, PriorityBadge, REPORT_TYPES } from '../components/reports/reportKit'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'
import { Thumb } from './WasteReports'
import { useLiveVersion } from '../live'

// [stats key, label, filter it applies]
const CARDS = [
  ['total', 'Total reports', { scope: 'all', verification_status: '' }],
  ['pending', 'Pending verification', { verification_status: 'pending' }],
  ['under_review', 'Under review', { verification_status: 'under_review' }],
  ['approved', 'Approved', { verification_status: 'approved' }],
  ['rejected', 'Rejected', { verification_status: 'rejected' }],
  ['duplicate', 'Duplicates', { verification_status: 'duplicate' }],
  ['awaiting_cleanup', 'Awaiting cleanup', null],
  ['cleanup_completed', 'Cleanups completed', null],
]

const EMPTY = { verification_status: '', priority: '', report_type: '', waste_category_id: '', from: '', to: '', district: '', scope: 'open' }

export default function AdminReportVerification() {
  const { user } = useAuth()
  const navigate = useNavigate()
  const canVerify = hasPermission(user, 'waste-reports.verify')
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [district, setDistrict] = useState('')
  const [filters, setFilters] = useState(EMPTY)
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [stats, setStats] = useState(null)
  const [categories, setCategories] = useState([])
  const [error, setError] = useState('')

  useEffect(() => {
    const t = setTimeout(() => {
      setTerm(search.trim())
      setFilters((f) => (f.district === district.trim() ? f : { ...f, district: district.trim() }))
    }, 300)
    return () => clearTimeout(t)
  }, [search, district])

  useEffect(() => setPage(1), [term, filters])

  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['waste-reports'], { staff: true })
  const load = useCallback(async () => {
    try {
      setResult(await adminVerificationQueue({ search: term, ...filters, page, per_page: 15, sort: '-reported_at' }))
      setError('')
    } catch (err) {
      setError(err.message)
    }
  }, [term, filters, page])

  useEffect(() => {
    if (isDemoMode || !canVerify) return
    adminVerificationStats()
      .then(setStats)
      .catch(() => {})
    listWasteCategories({ per_page: 50 })
      .then(({ data }) => setCategories(data))
      .catch(() => {})
  }, [canVerify])

  useEffect(() => {
    if (!isDemoMode && canVerify) load()
  }, [load, canVerify, liveV])

  if (!canVerify) {
    return (
      <DashboardShell active="Verify Reports">
        <section className={`${panel} mx-auto max-w-lg p-8 text-center`}>
          <h1 className="font-serif text-3xl text-forest">Administrators only</h1>
          <p className="mt-2 text-sm text-ink/70">Verifying waste reports needs the verification permission.</p>
          <Link to="/dashboard" className="btn-primary mt-6 px-6 py-2.5 text-sm">
            Back to the dashboard
          </Link>
        </section>
      </DashboardShell>
    )
  }

  const setFilter = (key) => (e) => setFilters((f) => ({ ...f, [key]: e.target.value }))
  const reports = result?.data
  const select = `${inputClass()} sm:w-auto`
  const cardActive = (filter) => filter && Object.entries(filter).every(([k, v]) => filters[k] === v)

  return (
    <DashboardShell active="Verify Reports">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Report verification</h1>
          <p className="mt-1 max-w-2xl text-sm text-ink/70">Check the evidence, spot duplicates, and decide which reports go forward to cleanup.</p>
        </div>
        <Link to="/admin/cleanup-assignments" className="btn-outline px-4 py-2 text-xs">
          Cleanup assignments →
        </Link>
      </div>

      <div className="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-8">
        {CARDS.map(([key, label, filter]) => (
          <StatCard
            key={key}
            value={stats?.[key]}
            label={label}
            active={cardActive(filter)}
            tone={key === 'awaiting_cleanup' ? 'warn' : 'default'}
            onClick={() => (filter ? setFilters((f) => ({ ...f, scope: 'open', ...filter })) : navigate('/admin/cleanup-assignments'))}
          />
        ))}
      </div>
      {stats && (stats.needs_more_evidence > 0 || stats.duplicate_suggestions > 0) && (
        <p className="mb-4 text-xs text-ink/60">
          {stats.needs_more_evidence} waiting for the reporter's evidence · {stats.duplicate_suggestions} possible duplicates to review ·{' '}
          {stats.awaiting_completion_review} cleanups awaiting completion review
        </p>
      )}

      <div className={`${panel} mb-5 flex flex-col gap-3 p-4 lg:flex-row lg:flex-wrap lg:items-center`} role="search">
        <div className="relative flex-1 lg:min-w-[220px]">
          <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
          <label htmlFor="verify-search" className="sr-only">
            Search by reference or title
          </label>
          <input
            id="verify-search"
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Reference, title or reporter"
            className={`${inputClass()} pl-9`}
          />
        </div>
        <label className="contents">
          <span className="sr-only">District or area</span>
          <input value={district} onChange={(e) => setDistrict(e.target.value)} placeholder="District or area" className={`${inputClass()} lg:w-44`} />
        </label>
        <label className="contents">
          <span className="sr-only">Verification status</span>
          <select
            value={filters.verification_status}
            onChange={(e) => setFilters((f) => ({ ...f, verification_status: e.target.value, scope: e.target.value ? 'open' : f.scope }))}
            className={select}
          >
            <option value="">{filters.scope === 'all' ? 'Every status' : 'Open (needs a decision)'}</option>
            {VERIFICATION_STATUSES.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
        </label>
        {[
          ['priority', 'Any priority', PRIORITIES],
          ['report_type', 'All types', REPORT_TYPES],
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
        <div className="flex items-center gap-2 text-xs text-ink/60">
          <label htmlFor="v-from">From</label>
          <input id="v-from" type="date" value={filters.from} onChange={setFilter('from')} className={`${inputClass()} min-w-0 flex-1 sm:w-auto sm:flex-none`} />
          <label htmlFor="v-to">to</label>
          <input id="v-to" type="date" value={filters.to} min={filters.from || undefined} onChange={setFilter('to')} className={`${inputClass()} min-w-0 flex-1 sm:w-auto sm:flex-none`} />
        </div>
        <label className="flex items-center gap-2 text-xs font-semibold text-ink/70">
          <input
            type="checkbox"
            checked={filters.scope === 'all'}
            onChange={(e) => setFilters((f) => ({ ...f, scope: e.target.checked ? 'all' : 'open', verification_status: '' }))}
            className="accent-[#1F4A2E]"
          />
          Include decided reports
        </label>
        {JSON.stringify({ ...filters, district: '' }) !== JSON.stringify({ ...EMPTY, district: '' }) || search || district ? (
          <button
            type="button"
            onClick={() => {
              setFilters(EMPTY)
              setSearch('')
              setDistrict('')
            }}
            className="text-xs font-semibold text-forest hover:underline"
          >
            Clear filters
          </button>
        ) : null}
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Verification needs the EcoCycle API.</p>
      ) : error ? (
        <FormError message={`We couldn't load the reports. ${error}`} />
      ) : !reports ? (
        <div className={`${panel} h-[420px] animate-pulse`} aria-busy="true" aria-label="Loading reports" />
      ) : reports.length === 0 ? (
        <section className={`${panel} p-8 text-center`}>
          <h2 className="font-serif text-2xl text-forest">Nothing to verify</h2>
          <p className="mt-2 text-sm text-ink/70">No reports match these filters.</p>
        </section>
      ) : (
        <>
          <div className={`${panel} overflow-x-auto`}>
            <table className="w-full min-w-[1080px] text-left text-sm">
              <thead className="border-b border-ink/10 text-xs text-ink/55">
                <tr>
                  {['Report', 'Reporter', 'Category', 'Type', 'Priority', 'Submitted', 'Location', 'Verification', 'Administrator'].map((h, i) => (
                    <th key={h} scope="col" className={`${i === 0 ? 'px-5' : 'px-3'} py-3 font-semibold`}>
                      {h}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-ink/[0.07]">
                {reports.map((r) => (
                  <tr key={r.id} className="cursor-pointer transition hover:bg-sage-100/40" onClick={() => navigate(`/admin/waste-report-verification/${r.id}`)}>
                    <td className="px-5 py-3">
                      <div className="flex items-center gap-3">
                        <Thumb report={r} size="h-11 w-11" />
                        <div className="min-w-0">
                          <Link
                            to={`/admin/waste-report-verification/${r.id}`}
                            onClick={(e) => e.stopPropagation()}
                            className="block max-w-[220px] truncate font-semibold text-ink hover:text-forest hover:underline"
                          >
                            {r.title}
                          </Link>
                          <p className="text-xs text-ink/50">{r.reference_number}</p>
                        </div>
                      </div>
                    </td>
                    <td className="px-3 py-3 text-xs text-ink/75">{r.reporter?.name}</td>
                    <td className="px-3 py-3 text-xs text-ink/75">{r.category?.name ?? '—'}</td>
                    <td className="px-3 py-3 text-xs text-ink/75">{r.report_type_label}</td>
                    <td className="px-3 py-3">
                      <PriorityBadge priority={r.priority} />
                    </td>
                    <td className="px-3 py-3 text-xs text-ink/75">{formatDate(r.submitted_at)}</td>
                    <td className="max-w-[180px] truncate px-3 py-3 text-xs text-ink/75" title={r.location_description || ''}>
                      {r.district || r.location_description || `${r.latitude?.toFixed(4)}, ${r.longitude?.toFixed(4)}`}
                    </td>
                    <td className="px-3 py-3">
                      <VerificationBadge status={r.verification_status} label={r.verification_status_label} />
                    </td>
                    <td className="px-3 py-3 text-xs text-ink/75">{r.verified_by?.name ?? '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <p className="mt-2 text-xs text-ink/55">{result.meta.pagination.total} matching reports</p>
          {result.meta?.pagination?.last_page > 1 && <Pager pagination={result.meta.pagination} onPage={setPage} />}
        </>
      )}
    </DashboardShell>
  )
}
